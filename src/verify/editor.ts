/** Real editor checks: every page is opened, checked, edited the way an owner would, saved, reopened and compared. */
import type { BrowserContext, Page } from 'playwright';
import type { SiteState } from './env.ts';
import { openEditor } from './browser.ts';

export interface BlockProblem { where: string; block: string; message: string }
export interface OpenResult { id: number; title: string; blocks: number; problems: BlockProblem[]; unchanged: boolean }

const FORBIDDEN = ['core/html', 'core/freeform', 'core/missing', 'core/shortcode', 'core/block-invalid'];

/** Adds `lfRoot()`, the client ID that holds the page's own blocks. Pages open inside their template, so it is not always the top level. */
const addRoot = (page: Page): Promise<void> => page.evaluate(() => {
  (window as any).lfRoot = (): string => {
    const s = (window as any).wp.data.select('core/block-editor');
    return s.getBlocksByName('core/post-content')[0] ?? '';
  };
});

const ready = async (page: Page): Promise<void> => {
  await addRoot(page);
  await page.waitForFunction(() => {
    const { select } = (window as any).wp.data;
    return select('core/editor')?.getCurrentPostId() && (select('core/editor').getRenderingMode() === 'post-only' || (window as any).lfRoot()) && select('core/block-editor').getBlockCount((window as any).lfRoot()) > 0;
  }, undefined, { timeout: 60000 });
  // Typing before the header, menu and images arrive moves the page under the pointer.
  await page.waitForFunction(() => {
    const w = window as any; const doc = (document.querySelector('iframe[name="editor-canvas"]') as HTMLIFrameElement | null)?.contentDocument;
    const busy = !doc?.querySelector('[data-block]') || doc.querySelector('.components-spinner, .block-library-site-logo .components-placeholder') || [...doc.images].some((i) => !i.complete);
    if (busy) { w.lfCalm = 0; return false; }
    w.lfCalm = w.lfCalm || Date.now();
    return Date.now() - w.lfCalm > 800;
  }, undefined, { timeout: 45000, polling: 100 });
};

/** Lists validity problems, fallback blocks and repeated IDs in the open document. */
function inspect(page: Page, where: string): Promise<{ blocks: number; problems: BlockProblem[] }> {
  return page.evaluate(([label, forbidden]) => {
    const { select } = (window as any).wp.data;
    const problems: { where: string; block: string; message: string }[] = [];
    const seen = new Map<string, string>();
    let n = 0;
    const walk = (list: any[]): void => {
      for (const b of list) {
        n++;
        const add = (message: string): void => { problems.push({ where: label as string, block: b.name, message }); };
        if (b.isValid === false) add('Invalid block');
        if ((forbidden as string[]).includes(b.name)) add('Fallback block');
        const id = b.attributes.uniqueID;
        if (id) { if (seen.has(id)) add(`Repeated Kadence ID ${id}`); seen.set(id, b.name); }
        walk(b.innerBlocks);
      }
    };
    walk(select('core/block-editor').getBlocks((window as any).lfRoot()));
    return { blocks: n, problems };
  }, [where, FORBIDDEN] as const);
}

/** Opens a page without touching it. Opening must not change the saved content. */
export async function openAndCheck(ctx: BrowserContext, site: SiteState, id: number): Promise<OpenResult> {
  const page = await openEditor(ctx, site, `post.php?post=${id}&action=edit`);
  try {
    await ready(page);
    const frame = page.frameLocator('iframe[name="editor-canvas"]');
    await frame.locator('.block-editor-block-list__layout').first().waitFor({ timeout: 30000 });
    // Kadence normalises attributes shortly after mounting.
    await page.waitForTimeout(1500);
    const r = await inspect(page, `page ${id}`);
    const warnings = await frame.locator('.block-editor-warning').count();
    if (warnings) r.problems.push({ where: `page ${id}`, block: '', message: `${warnings} recovery warnings on screen` });
    const state = await page.evaluate(() => {
      const { select } = (window as any).wp.data; const { serialize } = (window as any).wp.blocks;
      // Kadence renumbers its own IDs when a page opens inside its template. It does not mark the page as changed.
      const plain = (t: string): string => { const ids: string[] = []; return t.trim().replace(/\d+_[0-9a-f]{6}-[0-9a-f]{2}/g, (m) => { if (!ids.includes(m)) ids.push(m); return `id${ids.indexOf(m)}`; }); };
      return { title: select('core/editor').getEditedPostAttribute('title'), same: plain(serialize(select('core/block-editor').getBlocks((window as any).lfRoot()))) === plain(select('core/editor').getCurrentPost().content), dirty: select('core/editor').isEditedPostDirty() };
    });
    return { id, title: state.title, ...r, unchanged: state.same && !state.dirty };
  } finally { await page.close({ runBeforeUnload: false }); }
}

const save = async (page: Page): Promise<void> => {
  await page.evaluate(async () => {
    const { dispatch, select } = (window as any).wp.data;
    await dispatch('core/editor').savePost();
    if (select('core/editor').didPostSaveRequestFail()) throw new Error('Save failed');
  });
};

export interface JourneyResult { steps: { step: string; ok: boolean; detail: string }[] }

/** The owner's journey from the brief, using visible controls wherever the editor has a stable one. */
export async function ownerJourney(ctx: BrowserContext, site: SiteState, id: number, newImageId: number, url: string, shots?: string, onStep?: (s: JourneyResult['steps'][number]) => void): Promise<JourneyResult> {
  const steps: JourneyResult['steps'] = [];
  let page: Page;
  const step = async (name: string, fn: (() => Promise<string>)): Promise<void> => { page.setDefaultTimeout(12000); try { steps.push({ step: name, ok: true, detail: await fn() }); } catch (e) { if (shots) await page.screenshot({ path: `${shots}/${name.toLowerCase().replace(/[^a-z]+/g, '-')}.png` }).catch(() => undefined); steps.push({ step: name, ok: false, detail: (e as Error).message.replace(/\x1b\[\d+m/g, '').split('\n').slice(0, 4).join(' ').slice(0, 300) }); if (await page.locator('.media-modal-close').isVisible().catch(() => false)) await page.locator('.media-modal-close').click().catch(() => undefined); } onStep?.(steps.at(-1)!); };
  const must = (c: unknown, m: string): void => { if (!c) throw new Error(m); };
  page = await openEditor(ctx, site, `post.php?post=${id}&action=edit`);
  try {
    await ready(page);
    let frame = page.frameLocator('iframe[name="editor-canvas"]');
    const find = (test: string): Promise<{ clientId: string; attributes: Record<string, any>; parent: string; count: number } | null> => page.evaluate((t) => {
      const s = (window as any).wp.data.select('core/block-editor');
      const match = new Function('b', `return ${t}`) as (b: any) => boolean;
      const walk = (l: any[]): any => { for (const b of l) { if (match(b)) return b; const f = walk(b.innerBlocks); if (f) return f; } return null; };
      const b = walk(s.getBlocks((window as any).lfRoot())); if (!b) return null;
      const parent = s.getBlockRootClientId(b.clientId);
      return { clientId: b.clientId, attributes: b.attributes, parent, count: s.getBlockCount(parent) };
    }, test);
    // A click near the edge lands on the block's own padding rather than on something inside it.
    const click = (clientId: string, edge = false): Promise<void> => frame.locator(`[data-block="${clientId}"]`).click(edge ? { position: { x: 4, y: 4 } } : {});
    const select = (clientId: string): Promise<void> => page.evaluate((c) => { void (window as any).wp.data.dispatch('core/block-editor').selectBlock(c); }, clientId);

    await step('Edit the headline by typing in it', async () => {
      const h = frame.locator('h1.wp-block-heading').first();
      await h.click(); await page.keyboard.press('Control+A'); await page.keyboard.type('Edited headline');
      must((await h.innerText()).trim() === 'Edited headline', 'The headline did not change'); return 'Typed directly on the page';
    });
    await step('Replace an image from the Media Library', async () => {
      const b = await find("b.name === 'core/image'"); must(b, 'No image block');
      await click(b!.clientId);
      // The toolbar stays hidden after typing until the pointer moves.
      await page.mouse.move(300, 700); await page.mouse.move(500, 600, { steps: 4 });
      await page.getByRole('toolbar', { name: 'Block tools' }).getByRole('button', { name: 'Replace', exact: true }).click({ timeout: 8000 });
      await page.getByRole('menuitem', { name: /Media Library/ }).click({ timeout: 8000 });
      const tab = page.locator('.media-modal #menu-item-browse');
      if (await tab.isVisible().catch(() => false)) await tab.click();
      await page.locator(`.media-modal li.attachment[data-id="${newImageId}"]`).click({ timeout: 15000 });
      await page.locator('.media-modal .media-button-select').click();
      await page.waitForFunction(([c, n]) => (window as any).wp.data.select('core/block-editor').getBlockAttributes(c).id === n, [b!.clientId, newImageId] as const);
      return `Image is now attachment ${newImageId}`;
    });
    await step('Change where a button links', async () => {
      const b = await find("b.name === 'core/button'"); must(b, 'No button block');
      await frame.locator(`[data-block="${b!.clientId}"] [contenteditable]`).click();
      await page.keyboard.press('Control+K');
      const input = page.getByRole('combobox', { name: /Link|Search or type URL/ }).last();
      const edit = page.getByRole('button', { name: 'Edit link' });
      if (await edit.isVisible().catch(() => false)) await edit.click();
      await input.fill(url); await page.keyboard.press('Enter');
      await page.waitForFunction(([c, u]) => String((window as any).wp.data.select('core/block-editor').getBlockAttributes(c).url).includes(u!), [b!.clientId, url] as const, { timeout: 8000 });
      return url;
    });
    await step('Duplicate a card', async () => {
      const b = await find("b.attributes.className === 'card' || (b.innerBlocks.some(x => x.name === 'core/heading') && b.innerBlocks.some(x => x.name === 'core/image') && b.name === 'core/group')"); must(b, 'No card');
      await click(b!.clientId, true);
      await page.getByRole('toolbar', { name: 'Block tools' }).getByRole('button', { name: 'Options' }).click({ timeout: 8000 });
      await page.getByRole('menuitem', { name: /^Duplicate/ }).click();
      await page.waitForFunction(([p, n]) => (window as any).wp.data.select('core/block-editor').getBlockCount(p) === (n as number) + 1, [b!.parent, b!.count] as const, { timeout: 8000 });
      return `${b!.count} to ${b!.count + 1} cards`;
    });
    await step('Duplicate a Kadence section and get new IDs', async () => {
      const b = await find("b.name === 'kadence/rowlayout' || b.name === 'kadence/accordion'"); if (!b) return 'The page has no Kadence block';
      await page.evaluate((c) => (window as any).wp.data.dispatch('core/block-editor').duplicateBlocks([c]), b.clientId);
      await page.waitForTimeout(1500);
      const r = await inspect(page, 'after duplicating'); must(!r.problems.length, r.problems.map((p) => p.message).join(', ')); return 'All IDs are different';
    });
    await step('Move a section', async () => {
      const move = await page.evaluate(() => { const o = (window as any).wp.data.select('core/block-editor').getBlockOrder((window as any).lfRoot()); return { id: o[1] }; });
      await select(move.id!);
      await page.getByRole('toolbar', { name: 'Block tools' }).getByRole('button', { name: 'Move up' }).click();
      await page.waitForFunction((c) => (window as any).wp.data.select('core/block-editor').getBlockOrder((window as any).lfRoot())[0] === c, move.id, { timeout: 8000 }); return 'Second section is now first';
    });
    let saved = '';
    await step('Save, reload and find every change', async () => {
      await save(page);
      saved = await page.evaluate(() => (window as any).wp.data.select('core/editor').getCurrentPost().content as string);
      await page.close({ runBeforeUnload: false });
      page = await openEditor(ctx, site, `post.php?post=${id}&action=edit`);
      await ready(page); await page.waitForTimeout(1500);
      frame = page.frameLocator('iframe[name="editor-canvas"]');
      const r = await inspect(page, 'after reopening'); must(!r.problems.length, r.problems.map((p) => `${p.block} ${p.message}`).join(', '));
      for (const t of ['Edited headline', `wp-image-${newImageId}`, url]) must(saved.includes(t), `${t} was not saved`);
      return `${r.blocks} blocks, none invalid`;
    });
    await step('See the changes on the public page', async () => {
      const link = await page.evaluate(() => (window as any).wp.data.select('core/editor').getPermalink() as string);
      const res = await ctx.request.get(link); const html = await res.text();
      must(res.ok() && html.includes('Edited headline') && html.includes(url), 'The public page does not show the edits'); return link;
    });
  } finally { await page.close({ runBeforeUnload: false }).catch(() => undefined); }
  return { steps };
}
