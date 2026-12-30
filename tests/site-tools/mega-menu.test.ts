/** Mega menu module: rendering, disclosure behaviour, core overlay, no-script fallback and the editor. */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, test } from 'node:test';
import type { Browser, BrowserContext, Locator, Page } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, blockExternal, launchBrowser, openEditor } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wpOk, type SiteState } from '../../src/verify/env.ts';

const ID = 't-mega-menu';
const PLUGIN = path.join(REPO_ROOT, 'wp/site-tools');
const PARTS = ['liteforge-site-tools.php', 'includes', 'modules/mega-menu', 'build/admin', 'build/mega-menu-item', 'build/mega-menu-links'];

let site: SiteState;
let browser: Browser;
let navId = 0;
let pageId = 0;
let plainId = 0;

const links = (...labels: string[]) => `<!-- wp:liteforge/mega-menu-links -->${labels.map((l) => `<!-- wp:navigation-link ${JSON.stringify({ label: l, url: '#', kind: 'custom' })} /-->`).join('')}<!-- /wp:liteforge/mega-menu-links -->`;
const item = (attrs: object, inner: string) => `<!-- wp:liteforge/mega-menu-item ${JSON.stringify(attrs).replaceAll('<', '\\u003c').replaceAll('>', '\\u003e')} -->${inner}<!-- /wp:liteforge/mega-menu-item -->`;
const group = (inner: string) => `<!-- wp:group {"layout":{"type":"default"}} --><div class="wp-block-group">${inner}</div><!-- /wp:group -->`;

const NAV = [
  '<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->',
  item({ label: 'Products', url: '/shop/', panelWidth: 'custom', customWidth: '500px', columns: 2 }, group(links('Red', 'Green')) + group(links('Blue'))),
  item({ label: 'Company', mode: 'dropdown' }, links('Team', 'Jobs')),
  item({ label: '<strong>Bad</strong><script>window.hacked=1</script>', url: 'javascript:window.hacked=1', panelWidth: 'custom', customWidth: '1px;background:url(//evil.test)' }, links('Safe')),
  item({ label: 'Last', panelWidth: 'custom', customWidth: '420px', columns: 1 }, links('Alpha', 'Omega')),
].join('');

async function create(type: string, title: string, content: string): Promise<number> {
  return Number(await wpOk(site, ['post', 'create', '-', `--post_type=${type}`, '--post_status=publish', `--post_title=${title}`, '--porcelain'], content));
}

before(async () => {
  site = await createSite({ id: ID });
  const dest = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  for (const part of PARTS) fs.cpSync(path.join(PLUGIN, part), path.join(dest, part), { recursive: true });
  // Application passwords need HTTPS outside local environments; the test site is plain HTTP on 127.0.0.1.
  fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins/test-auth.php'), "<?php add_filter( 'wp_is_application_passwords_available', '__return_true' );");
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  // WP-CLI runs without a user, so kses would strip the hostile fixture before the renderer sees it.
  navId = await create('wp_navigation', 'Main', NAV);
  await wpOk(site, ['eval', `kses_remove_filters(); wp_update_post( wp_slash( array( 'ID' => ${navId}, 'post_content' => file_get_contents( 'php://stdin' ) ) ) );`], NAV);
  pageId = await create('page', 'Menu', `<!-- wp:navigation {"ref":${navId},"layout":{"type":"flex","justifyContent":"right"}} /--><!-- wp:paragraph --><p id="outside">Outside text</p><!-- /wp:paragraph -->`);
  // The theme header would otherwise show the same menu everywhere as its fallback.
  const plain = await create('wp_navigation', 'Plain', '<!-- wp:navigation-link {"label":"Home","url":"/","kind":"custom"} /-->');
  assert.ok(plain > navId);
  plainId = await create('page', 'Plain', '<!-- wp:paragraph --><p>No menu here</p><!-- /wp:paragraph -->');
  browser = await launchBrowser();
}, { timeout: 400000 });

after(async () => {
  await browser?.close();
  await destroySite(ID);
});

async function visit(options: Parameters<Browser['newContext']>[0] = {}, id = pageId): Promise<{ page: Page; ctx: BrowserContext; errors: string[] }> {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, ...options });
  ctx.setDefaultTimeout(60000);
  await blockExternal(ctx);
  const page = await ctx.newPage();
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto(`${site.url}/?page_id=${id}`, { waitUntil: 'domcontentloaded' });
  return { page, ctx, errors };
}
/** Signs in, trying again when a busy machine makes the first dashboard request time out. */
const signIn = () => adminContext(browser, site).catch(() => adminContext(browser, site));
const itemAt = (page: Page, label: string) => page.locator('.wp-block-post-content .lfst-mega').filter({ has: page.locator('.lfst-mega__bar', { hasText: label }) });
const toggle = (el: Locator) => el.locator('.lfst-mega__toggle');
const panel = (el: Locator) => el.locator('.lfst-mega__panel');
async function expectOpen(el: Locator, open: boolean): Promise<void> {
  await panel(el).waitFor({ state: open ? 'visible' : 'hidden', timeout: 5000 });
  assert.equal(await toggle(el).getAttribute('aria-expanded'), String(open));
}
const focusedText = (page: Page) => page.evaluate(() => document.activeElement?.textContent?.trim() || document.activeElement?.getAttribute('aria-label') || document.activeElement?.tagName);

test('markup separates the link from the disclosure button and neutralises hostile values', async () => {
  const { page, ctx, errors } = await visit();
  const products = itemAt(page, 'Products');
  assert.match((await products.locator('.lfst-mega__link').getAttribute('href'))!, /\/shop\/$/);
  assert.equal(await toggle(products).getAttribute('aria-label'), 'Products submenu');
  assert.equal(await toggle(products).getAttribute('aria-controls'), await panel(products).getAttribute('id'));
  const company = itemAt(page, 'Company');
  assert.equal(await company.locator('.lfst-mega__link').count(), 0);
  assert.equal((await toggle(company).textContent())!.trim(), 'Company');

  const bad = itemAt(page, 'Bad');
  assert.equal(await bad.locator('.lfst-mega__link').count(), 0, 'a javascript: URL must not produce a link');
  assert.equal(await bad.locator('strong').count(), 1);
  assert.equal(await bad.locator('script').count(), 0);
  assert.doesNotMatch((await panel(bad).getAttribute('style'))!, /evil/);
  assert.equal(await page.evaluate(() => (window as any).hacked), undefined);
  assert.equal(await page.locator('.wp-block-post-content nav ul > :not(li)').count(), 0, 'lists contain only list items');
  assert.deepEqual(errors, []);
  await ctx.close();
});

test('mouse: click toggles, one panel at a time, outside click closes', async () => {
  const { page, ctx } = await visit();
  const products = itemAt(page, 'Products');
  const last = itemAt(page, 'Last');
  await expectOpen(products, false);
  await toggle(products).click();
  await expectOpen(products, true);
  await toggle(last).click();
  await expectOpen(last, true);
  await expectOpen(products, false);
  await toggle(last).click();
  await expectOpen(last, false);
  await toggle(last).click();
  await page.locator('#outside').click({ position: { x: 2, y: 2 } });
  await expectOpen(last, false);
  await ctx.close();
});

test('hover opens after a delay, a quick pass does not, and leaving closes unless clicked', async () => {
  const { page, ctx } = await visit();
  const products = itemAt(page, 'Products');
  const box = (await products.locator('.lfst-mega__link').boundingBox())!;
  await page.evaluate(() => {
    (window as any).opened = 0;
    new MutationObserver((l) => l.forEach((m) => { if ((m.target as Element).getAttribute('aria-expanded') === 'true') (window as any).opened++; })).observe(document.body, { subtree: true, attributes: true, attributeFilter: ['aria-expanded'] });
  });
  await page.mouse.move(box.x + 5, box.y + 5);
  await page.mouse.move(box.x + 5, box.y + 400);
  await page.waitForTimeout(400);
  assert.equal(await page.evaluate(() => (window as any).opened), 0);

  await page.mouse.move(box.x + 5, box.y + 5);
  await expectOpen(products, true);
  await panel(products).hover();
  await page.waitForTimeout(500);
  await expectOpen(products, true);
  await page.mouse.move(5, 800);
  await expectOpen(products, false);

  await page.mouse.move(box.x + 5, box.y + 5);
  await expectOpen(products, true);
  await toggle(products).click();
  await expectOpen(products, true);
  await page.mouse.move(5, 800);
  await page.waitForTimeout(500);
  await expectOpen(products, true);
  await page.keyboard.press('Escape');
  await expectOpen(products, false);
  await ctx.close();
});

test('keyboard: Tab, Enter, Escape with focus return, arrows, and focus leaving', async () => {
  const { page, ctx } = await visit();
  const products = itemAt(page, 'Products');
  await products.locator('.lfst-mega__link').focus();
  await page.keyboard.press('Tab');
  assert.equal(await focusedText(page), 'Products submenu');
  await expectOpen(products, false);
  await page.keyboard.press('Enter');
  await expectOpen(products, true);
  await page.keyboard.press('Tab');
  assert.equal(await focusedText(page), 'Red');
  await page.keyboard.press('Escape');
  await expectOpen(products, false);
  assert.equal(await focusedText(page), 'Products submenu');

  await page.keyboard.press('ArrowDown');
  await expectOpen(products, true);
  assert.equal(await focusedText(page), 'Red');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  assert.equal(await focusedText(page), 'Blue');
  await page.keyboard.press('Tab');
  assert.equal(await focusedText(page), 'Company');
  await expectOpen(products, false);
  await page.keyboard.press('Space');
  await expectOpen(itemAt(page, 'Company'), true);
  const ring = await toggle(itemAt(page, 'Company')).evaluate((e) => getComputedStyle(e).outlineStyle);
  assert.notEqual(ring, 'none');
  await ctx.close();
});

test('panels stay inside the viewport and follow it when it is resized', async () => {
  const { page, ctx } = await visit({ viewport: { width: 1000, height: 700 } });
  for (const label of ['Products', 'Last']) {
    const el = itemAt(page, label);
    await toggle(el).click();
    await expectOpen(el, true);
    const box = (await panel(el).boundingBox())!;
    assert.ok(box.x >= 0 && box.x + box.width <= 1000, `${label}: ${JSON.stringify(box)}`);
  }
  const last = itemAt(page, 'Last');
  const natural = await last.evaluate((e) => e.getBoundingClientRect().left + 420);
  assert.ok(natural > 1000, 'the fixture must need collision handling');
  await page.setViewportSize({ width: 700, height: 700 });
  await page.waitForFunction(() => document.querySelector('.wp-block-post-content .is-open .lfst-mega__panel')!.getBoundingClientRect().right <= 700);
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
  await ctx.close();
});

test('touch on a wide screen: tap toggles and never opens by hover', async () => {
  const { page, ctx } = await visit({ hasTouch: true, viewport: { width: 1024, height: 768 } });
  const products = itemAt(page, 'Products');
  await toggle(products).tap();
  await expectOpen(products, true);
  await page.locator('#outside').tap({ position: { x: 2, y: 2 } });
  await expectOpen(products, false);
  await toggle(products).tap();
  await expectOpen(products, true);
  await toggle(products).tap();
  await expectOpen(products, false);
  await ctx.close();
});

test('mobile: items are accordions inside the core overlay menu', async () => {
  const { page, ctx, errors } = await visit({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });
  const content = page.locator('.wp-block-post-content');
  await content.locator('.wp-block-navigation__responsive-container-open').tap();
  await content.locator('.is-menu-open').waitFor();
  const last = itemAt(page, 'Last');
  const products = itemAt(page, 'Products');
  await toggle(products).tap();
  await toggle(last).tap();
  await expectOpen(products, true);
  await expectOpen(last, true);
  const box = (await panel(last).boundingBox())!;
  assert.ok(box.x >= 0 && box.x + box.width <= 390);
  assert.equal(await panel(last).evaluate((e) => getComputedStyle(e).position), 'static');
  assert.ok((await toggle(last).boundingBox())!.height >= 44);

  await toggle(last).focus();
  await page.keyboard.press('Tab');
  assert.equal(await focusedText(page), 'Alpha', 'links revealed after the overlay opened are reachable');
  await page.keyboard.press('Tab');
  assert.equal(await focusedText(page), 'Omega');
  await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(() => !!document.activeElement?.closest('.is-menu-open')), true, 'focus stays in the overlay');
  await page.keyboard.press('Escape');
  await content.locator('.is-menu-open').waitFor({ state: 'detached' });
  assert.deepEqual(errors, []);
  await ctx.close();
});

test('without JavaScript panels open on hover and focus and are not cut off', async () => {
  const { page, ctx } = await visit({ javaScriptEnabled: false });
  const last = itemAt(page, 'Last');
  assert.equal(await panel(last).isVisible(), false);
  await toggle(last).focus();
  assert.equal(await panel(last).isVisible(), true);
  const box = (await panel(last).boundingBox())!;
  assert.ok(box.x >= 0 && box.x + box.width <= 1280);
  const row = (await toggle(last).boundingBox())!;
  assert.ok(box.y >= row.y + row.height - 1, 'the panel sits below its button');
  await page.keyboard.press('Tab');
  assert.equal(await panel(last).isVisible(), true, 'the panel stays open while focus is inside');
  await itemAt(page, 'Products').locator('.lfst-mega__link').hover();
  assert.equal(await panel(itemAt(page, 'Products')).isVisible(), true);
  await ctx.close();
});

test('reduced motion removes the opening animation', async () => {
  for (const [reducedMotion, expected] of [['reduce', 'none'], ['no-preference', 'lfst-mega-in']] as const) {
    const { page, ctx } = await visit({ reducedMotion });
    const el = itemAt(page, 'Products');
    await toggle(el).click();
    assert.equal(await panel(el).evaluate((e) => getComputedStyle(e).animationName), expected);
    await ctx.close();
  }
});

test('assets load only where the block is used', async () => {
  const has = async (id: number) => /mega-menu-item\/(view\.js|style\.css)|lfst-mega/.test(await (await fetch(`${site.url}/?page_id=${id}`)).text());
  assert.equal(await has(pageId), true);
  assert.equal(await has(plainId), false);
});

test('editor: insert from the block library, type, save, reopen without invalid blocks', async () => {
  const ctx = await signIn();
  ctx.setDefaultTimeout(60000);
  const page = await openEditor(ctx, site, `post.php?post=${pageId}&action=edit`);
  const ready = () => page.waitForFunction(() => {
    const s = (window as any).wp.data.select('core/block-editor');
    const nav = s.getBlocks().find((b: any) => b.name === 'core/navigation');
    return nav && s.getBlocks(nav.clientId).length >= 5 && s.getBlockListSettings(nav.clientId);
  }, undefined, { timeout: 60000 });
  await ready();
  const allowed = await page.evaluate(() => {
    const s = (window as any).wp.data.select('core/block-editor');
    const nav = s.getBlocks().find((b: any) => b.name === 'core/navigation');
    (window as any).wp.data.dispatch('core/block-editor').selectBlock(s.getBlocks(nav.clientId)[0].clientId);
    return [s.canInsertBlockType('liteforge/mega-menu-item', nav.clientId), s.canInsertBlockType('liteforge/mega-menu-item'), s.canInsertBlockType('core/navigation-link', nav.clientId)];
  });
  assert.deepEqual(allowed, [true, false, true]);

  const canvas = page.frameLocator('iframe[name="editor-canvas"]');
  await page.getByRole('button', { name: 'Block Inserter' }).click();
  await page.getByRole('searchbox').first().fill('Mega menu');
  await page.getByRole('option', { name: /icon grid/ }).click();
  await page.waitForFunction(() => (window as any).wp.data.select('core/block-editor').getSelectedBlock()?.name === 'liteforge/mega-menu-item');
  // The library's hover preview would cover the canvas.
  await page.getByRole('button', { name: 'Close Block Inserter' }).click();
  await page.mouse.move(700, 900);
  await canvas.locator('.lfst-mega.is-editing .wp-block-navigation-item__label').first().click();
  await page.keyboard.type('Typed label');
  await page.evaluate(() => {
    const { blocks, data } = (window as any).wp;
    const s = data.select('core/block-editor');
    const nav = s.getBlocks().find((b: any) => b.name === 'core/navigation');
    for (const v of blocks.getBlockVariations('liteforge/mega-menu-item')) {
      data.dispatch('core/block-editor').insertBlock(blocks.createBlock('liteforge/mega-menu-item', { ...v.attributes, label: `Starter ${v.name}` }, blocks.createBlocksFromInnerBlocksTemplate(v.innerBlocks)), undefined, nav.clientId);
    }
  });
  await page.waitForTimeout(500);
  const saved = await page.evaluate(async (id) => (await (window as any).wp.data.dispatch('core').saveEditedEntityRecord('postType', 'wp_navigation', id))?.content?.raw, navId);
  assert.match(saved, /Typed label/);
  assert.match(saved, /Starter featured/);

  await page.reload();
  await ready();
  const result = await page.evaluate(() => {
    const s = (window as any).wp.data.select('core/block-editor');
    const names: string[] = [];
    const bad: string[] = [];
    const walk = (list: any[]) => list.forEach((b) => { names.push(b.name); if (!b.isValid || b.name === 'core/missing') bad.push(b.name); walk(s.getBlocks(b.clientId)); });
    walk(s.getBlocks());
    return { bad, items: names.filter((n) => n === 'liteforge/mega-menu-item').length, icons: names.filter((n) => n === 'core/icon').length };
  });
  assert.deepEqual(result, { bad: [], items: 9, icons: 8 });
  await ctx.close();
});

test('settings: visitors cannot change them, and hover can be turned off', async () => {
  const url = `${site.url}/wp-json/liteforge/v1/settings/mega-menu`;
  const send = (headers: Record<string, string>, body: unknown) => fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(body) });
  assert.equal((await send({}, { openOnHover: false })).status, 401);
  const password = await wpOk(site, ['user', 'application-password', 'create', site.adminUser, 'test', '--porcelain']);
  const auth = { Authorization: `Basic ${Buffer.from(`${site.adminUser}:${password}`).toString('base64')}` };
  assert.equal((await send(auth, { hoverDelay: -5 })).status, 400);
  assert.equal((await send(auth, { openOnHover: false })).status, 200);
  const { page, ctx } = await visit();
  const products = itemAt(page, 'Products');
  await products.locator('.lfst-mega__link').hover();
  await page.waitForTimeout(400);
  await expectOpen(products, false);
  await ctx.close();
});

test('works the same when a theme carries the code', async () => {
  await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
  const theme = path.join(site.root, 'wp-content/themes', (await wpOk(site, ['theme', 'list', '--status=active', '--field=name'])).trim());
  for (const part of PARTS) fs.cpSync(path.join(PLUGIN, part), path.join(theme, 'site-tools', part), { recursive: true });
  fs.appendFileSync(path.join(theme, 'functions.php'), "\nrequire get_template_directory() . '/site-tools/includes/embed.php';\n");
  const { page, ctx } = await visit();
  assert.match((await page.locator('script[src*="mega-menu-item/view.js"]').getAttribute('src'))!, /\/themes\/[^/]+\/site-tools\/build\//);
  const products = itemAt(page, 'Products');
  await toggle(products).click();
  await expectOpen(products, true);
  await ctx.close();
});

test('no PHP notices from the module', () => {
  assert.deepEqual(debugIssues(site).filter((l) => /liteforge-site-tools|lfst_/i.test(l)), []);
});
