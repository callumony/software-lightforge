/** Checks in disposable WordPress sites. Each site is created for the release and removed afterwards. */
import fs from 'node:fs/promises';
import path from 'node:path';
import type { BrowserContext, Page } from 'playwright';
import type { Finding, InteractionKind } from '../contracts/types.ts';
import { pool } from '../core/images/optimize.ts';
import { REPO_ROOT, toolDir } from '../paths.ts';
import { adminContext, blockExternal, openEditor } from '../verify/browser.ts';
import { compare, THRESHOLD, WIDTHS, type CompareResult } from '../verify/compare.ts';
import { openAndCheck, ownerJourney } from '../verify/editor.ts';
import { debugIssues, wp, wpOk, type SiteState } from '../verify/env.ts';
import { runSetup, uploadTheme } from '../verify/install.ts';
import { serveSource } from '../verify/source-server.ts';
import { finding, judge, scrub, type Gate, type GateContext, type Outcome } from './gate.ts';
import { hashFile, listFiles } from './package.ts';

const site = (c: GateContext, id: string): SiteState => { const s = c.sites[id]; if (!s) throw new Error(`The ${id} test site is not running`); return s; };
const themeDir = (c: GateContext, s: SiteState): string => path.join(s.root, 'wp-content/themes', c.settings.slug);
const pageUrl = (c: GateContext, s: SiteState, key: string): string => `${s.url}${c.build.site.page(key).route}`;
const metaKey = (c: GateContext): string => `_${c.settings.slug.replace(/-/g, '_')}_source`;

/** Runs PHP inside a test site and returns its JSON output. */
export async function php<T>(s: SiteState, code: string): Promise<T> {
  const file = path.join(s.dir, 'tmp', `lf-${Math.random().toString(36).slice(2)}.php`);
  await fs.writeFile(file, `<?php\n$out = ( static function () { ${code} } )();\necho "\\n@@LF@@" . wp_json_encode( $out );\n`);
  try { const r = await wpOk(s, ['eval-file', file]); return JSON.parse(r.slice(r.lastIndexOf('@@LF@@') + 6)) as T; } finally { await fs.rm(file, { force: true }); }
}
interface Created { ID: number; title: string; source: string; type: string; status: string; hash: string }
const created = (c: GateContext, s: SiteState): Promise<Created[]> => php<Created[]>(s, `
  $posts = get_posts( array( 'post_type' => array( 'page', 'post', 'attachment', 'wp_navigation', 'wp_template_part' ), 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '${metaKey(c)}' ) );
  return array_map( static fn( $p ) => array( 'ID' => $p->ID, 'title' => $p->post_title, 'source' => get_post_meta( $p->ID, '${metaKey(c)}', true ), 'type' => $p->post_type, 'status' => $p->post_status, 'hash' => md5( $p->post_content . $p->post_title . $p->post_name . $p->post_status ) ), $posts );`);
const pagesOf = async (c: GateContext, s: SiteState): Promise<Created[]> => (await created(c, s)).filter((p) => p.type === 'page' || p.type === 'post');

/** Opens a visitor page and collects everything that went wrong while it loaded. */
async function visit(c: GateContext, url: string, opts: Parameters<GateContext['browser']['newContext']>[0] = {}): Promise<{ page: Page; ctx: BrowserContext; external: string[]; errors: string[]; failed: string[] }> {
  const ctx = await c.browser.newContext({ viewport: { width: 1280, height: 900 }, ...opts });
  const external = await blockExternal(ctx);
  const page = await ctx.newPage();
  const errors: string[] = []; const failed: string[] = [];
  page.on('pageerror', (e) => errors.push(e.message)); page.on('console', (m) => { if (m.type() === 'error' && !/net::ERR_FAILED/.test(m.text())) errors.push(m.text()); });
  page.on('response', (r) => { if (r.status() >= 400) failed.push(`${r.status()} ${r.url()}`); });
  await page.goto(url, { waitUntil: 'load' });
  return { page, ctx, external, errors, failed };
}

async function editorFindings(c: GateContext, s: SiteState): Promise<{ out: Finding[]; blocks: number; pages: number }> {
  const out: Finding[] = []; let blocks = 0;
  const list = await pagesOf(c, s);
  if (list.length !== c.build.site.pages.length) out.push(finding('page_count', `Setup made ${list.length} pages. The source has ${c.build.site.pages.length}`));
  const ctx = await adminContext(c.browser, s);
  try {
    await pool(list, 2, async (p) => {
      // A crashed browser tab says nothing about the page, so it gets one more try, and the retry is reported.
      const r = await openAndCheck(ctx, s, p.ID).catch(async (e) => { out.push(finding('editor_retry', `${p.title} was opened twice: ${(e as Error).message.split('\n')[0]}`, { severity: 'warning' })); return openAndCheck(ctx, s, p.ID); });
      blocks += r.blocks;
      for (const x of r.problems) out.push(finding('editor_block', `${p.title}: ${x.block} ${x.message}`));
      if (!r.unchanged) out.push(finding('editor_changed', `${p.title} changes when it is opened`));
    });
    // Templates, parts and patterns go through the same parser that the editor uses.
    const page = await openEditor(ctx, s, 'post-new.php?post_type=page');
    const rest = await page.evaluate(async (slug) => {
      const w = (window as any).wp; const bad: string[] = []; let n = 0;
      const walk = (where: string, l: any[]): void => { for (const b of l) { n++; if (b.isValid === false) bad.push(`${where}: ${b.name} is invalid`); if (['core/html', 'core/freeform', 'core/missing', 'core/shortcode'].includes(b.name) && (b.name !== 'core/freeform' || b.attributes.content?.trim())) bad.push(`${where}: ${b.name} is a fallback block`); walk(where, b.innerBlocks); } };
      const [t, p, pat] = await Promise.all([w.apiFetch({ path: '/wp/v2/templates?context=edit&per_page=100' }), w.apiFetch({ path: '/wp/v2/template-parts?context=edit&per_page=100' }), w.apiFetch({ path: '/wp/v2/block-patterns/patterns' })]);
      const mine = pat.filter((x: any) => x.name.startsWith(`${slug}/`));
      for (const x of [...t, ...p].filter((y: any) => y.theme === slug)) walk(x.slug, w.blocks.parse(x.content.raw));
      for (const x of mine) walk(x.name, w.blocks.parse(x.content));
      return { bad, n, templates: t.length, parts: p.length, patterns: mine.length };
    }, c.settings.slug);
    await page.close({ runBeforeUnload: false });
    blocks += rest.n;
    for (const b of rest.bad) out.push(finding('template_block', b));
    if (!rest.templates || !rest.parts) out.push(finding('template_missing', 'WordPress did not list the templates or parts'));
  } finally { await ctx.close(); }
  return { out, blocks, pages: list.length };
}

/** Loads every page as a visitor and follows every internal link and file. */
async function linkFindings(c: GateContext, s: SiteState): Promise<{ out: Finding[]; links: number }> {
  const out: Finding[] = []; const anchors = new Map<string, Set<string>>(); const targets = new Map<string, string>();
  for (const p of c.build.site.pages) {
    const v = await visit(c, pageUrl(c, s, p.key));
    try {
      for (const e of v.errors) out.push(finding('console_error', `${p.title}: ${e.slice(0, 200)}`));
      for (const f of v.failed) out.push(finding('request_failed', `${p.title}: ${f}`));
      for (const u of new Set(v.external)) out.push(finding('external_request', `${p.title} contacts ${new URL(u).host}`, { url: u }));
      const d = await v.page.evaluate(() => ({ ids: [...document.querySelectorAll('[id]')].map((e) => e.id), hrefs: [...document.querySelectorAll('a[href]')].map((a) => (a as HTMLAnchorElement).href), dup: [...document.querySelectorAll('[id]')].map((e) => e.id).filter((x, i, a) => a.indexOf(x) !== i) }));
      anchors.set(new URL(pageUrl(c, s, p.key)).pathname, new Set(d.ids));
      for (const x of new Set(d.dup)) out.push(finding('duplicate_id', `${p.title} uses the ID "${x}" more than once`));
      for (const h of d.hrefs) if (h.startsWith(`${s.url}/`) || h === s.url) targets.set(h, p.title); else if (/^https?:\/\/127\.0\.0\.1/.test(h)) out.push(finding('wrong_base', `${p.title} links outside the site's folder: ${new URL(h).pathname}`));
    } finally { await v.ctx.close(); }
  }
  await pool([...new Set([...targets.keys()].map((h) => h.split('#')[0]!))].filter((h) => !h.includes('/wp-admin') && !h.includes('/wp-login')), 4, async (h) => { const r = await fetch(h, { signal: AbortSignal.timeout(30000) }); await r.arrayBuffer(); if (!r.ok) out.push(finding('broken_link', `${targets.get(h) ?? 'A page'} links to ${new URL(h).pathname}, which returns ${r.status}`)); });
  for (const [h, from] of targets) { const u = new URL(h); const ids = anchors.get(u.pathname); if (u.hash.length > 1 && ids && !ids.has(decodeURIComponent(u.hash.slice(1)))) out.push(finding('broken_anchor', `${from} links to ${u.hash}, which is not on ${u.pathname}`)); }
  return { out, links: targets.size };
}

async function visual(c: GateContext, s: SiteState, widths: number[], name: string): Promise<Outcome> {
  const dir = path.join(c.evidence, name);
  const source = await serveSource(c.build.site, c.build.mapping, c.build.tokens.repaint);
  let results: CompareResult[];
  try { results = await compare(c.browser, c.build.site.pages.map((p) => ({ key: p.key, source: `${source.url}/${p.file}`, wp: pageUrl(c, s, p.key) })), widths, dir, c.build.mapping.within, undefined, undefined, c.signal ? { signal: c.signal } : {}); } finally { await source.close(); }
  const file = path.join(dir, 'results.json');
  await fs.writeFile(file, JSON.stringify(results.map((r) => ({ ...r, files: Object.fromEntries(Object.entries(r.files).map(([k, v]) => [k, path.basename(v)])) })), null, 1));
  const out = results.flatMap((r) => [
    ...r.issues.map((i) => finding(`visual_${i.kind}`, `${r.page} at ${r.width}: ${i.detail}`, { node: `${r.page}-${r.width}-${i.node}` })),
    ...(r.changed > THRESHOLD ? [finding('visual_pixels', `${r.page} at ${r.width}: ${(r.changed * 100).toFixed(2)}% of pixels differ. The limit is ${THRESHOLD * 100}%`, { node: `${r.page}-${r.width}` })] : []),
    ...(r.overflow[1] > Math.max(0, r.overflow[0]) ? [finding('visual_overflow', `${r.page} at ${r.width} scrolls sideways by ${r.overflow[1]}px`, { node: `${r.page}-${r.width}` })] : []),
  ]);
  const worst = Math.max(...results.map((r) => r.changed));
  return judge(`${results.length} comparisons at ${widths.length} widths. Largest difference ${(worst * 100).toFixed(2)}% of pixels, no geometry, text or colour differences`, 'Differences', out, [file]);
}

/** The behaviors a source script can have, each with a real test of its WordPress replacement. */
const BEHAVIOR: Partial<Record<InteractionKind, (c: GateContext, s: SiteState, url: string) => Promise<string>>> = {
  'nav-toggle': async (c, _s, url) => {
    const { page, ctx } = await visit(c, url, { viewport: { width: 390, height: 800 } });
    try {
      const open = page.locator('.wp-block-navigation__responsive-container-open').first(); const menu = page.locator('.wp-block-navigation__responsive-container').first();
      await open.focus(); await page.keyboard.press('Enter'); await page.waitForFunction(() => document.querySelector('.wp-block-navigation__responsive-container')?.classList.contains('is-menu-open'), undefined, { timeout: 8000 });
      const links = await menu.locator('a:visible').count(); if (!links) throw new Error('The open menu shows no links');
      await page.keyboard.press('Escape'); await page.waitForFunction(() => !document.querySelector('.wp-block-navigation__responsive-container')?.classList.contains('is-menu-open'), undefined, { timeout: 8000 });
      if (!(await open.evaluate((e) => e === document.activeElement))) throw new Error('Focus does not return to the menu button');
      await open.click(); await menu.locator('a:visible').first().waitFor(); return `opens by keyboard and pointer, shows ${links} links, closes with Escape and returns focus`;
    } finally { await ctx.close(); }
  },
  accordion: async (c, _s, url) => {
    const { page, ctx } = await visit(c, url);
    try {
      const b = page.locator('.kt-blocks-accordion-header, .wp-block-accordion-heading button').first(); if (!(await b.count())) return '';
      const state = (): Promise<string | null> => b.getAttribute('aria-expanded'); const before = await state();
      const flip = async (how: () => Promise<void>, from: string | null): Promise<string | null> => { await how(); await page.waitForFunction(([v]) => document.querySelector('.kt-blocks-accordion-header, .wp-block-accordion-heading button')?.getAttribute('aria-expanded') !== v, [from] as const, { timeout: 5000 }); await page.waitForTimeout(500); return state(); };
      const one = await flip(() => b.click(), before); await b.focus(); const two = await flip(() => page.keyboard.press('Enter'), one);
      if (two !== before) throw new Error('The panel does not return to its first state');
      const panel = await b.getAttribute('aria-controls'); if (!panel) throw new Error('The button does not name its panel');
      return 'panels open and close by pointer and keyboard, and report their state';
    } finally { await ctx.close(); }
  },
  details: async (c, _s, url) => {
    const { page, ctx } = await visit(c, url);
    try { const d = page.locator('details').first(); if (!(await d.count())) return ''; const was = await d.evaluate((e: HTMLDetailsElement) => e.open); await d.locator('summary').focus(); await page.keyboard.press('Enter'); if ((await d.evaluate((e: HTMLDetailsElement) => e.open)) === was) throw new Error('The panel does not open'); return 'opens by keyboard'; } finally { await ctx.close(); }
  },
  tabs: async (c, _s, url) => {
    const { page, ctx } = await visit(c, url);
    try { const t = page.locator('.kt-tabs-title-list [role="tab"], .kt-tabs-title-list a'); if ((await t.count()) < 2) return ''; await t.nth(1).click(); await page.waitForFunction(() => document.querySelectorAll('.kt-tabs-title-list .kt-tab-title-active, .kt-tabs-title-list [aria-selected="true"]').length === 1, undefined, { timeout: 5000 }); if ((await t.nth(1).getAttribute('aria-selected')) !== 'true') throw new Error('The second tab does not become active'); return 'the second tab opens'; } finally { await ctx.close(); }
  },
  'form-submit': async (c, s, url) => {
    const { page, ctx } = await visit(c, url);
    try {
      const form = page.locator('form[data-lfst-form]').first(); if (!(await form.count())) return '';
      const sink = path.join(s.dir, 'mail.jsonl'); const count = async (): Promise<number> => (await fs.readFile(sink, 'utf8').catch(() => '')).split('\n').filter(Boolean).length;
      const before = await count(); const submit = form.locator('button[type="submit"], input[type="submit"]').first();
      await submit.click(); await page.waitForTimeout(600);
      if (!(await form.evaluate((f: HTMLFormElement) => Boolean(f.querySelector('[aria-invalid="true"], :invalid'))))) throw new Error('An empty form is accepted');
      if ((await count()) !== before) throw new Error('An empty form sends mail');
      for (const f of await form.locator('input:visible, textarea:visible, select:visible').all()) {
        const t = await f.evaluate((e: any) => ({ tag: e.tagName, type: e.type, trap: e.tabIndex < 0 }));
        // The spam trap sits off screen, where no visitor sees or reaches it.
        if (t.trap) continue;
        if (t.tag === 'SELECT') await f.evaluate((e: HTMLSelectElement) => { const o = [...e.options].find((x) => x.value && !x.disabled); if (o) { e.value = o.value; e.dispatchEvent(new Event('change', { bubbles: true })); } });
        else if (['checkbox', 'radio'].includes(t.type)) await f.check(); else if (t.type === 'file' || t.type === 'submit') continue;
        else await f.fill(({ email: 'visitor@example.test', tel: '01632960123', url: 'https://example.test/', number: '2', date: '2027-03-04', time: '10:30' } as Record<string, string>)[t.type] ?? 'Test message from the release check');
      }
      // The form refuses replies that come back faster than a person can type.
      await page.waitForTimeout(3500); await submit.click();
      const until = Date.now() + 15000; while ((await count()) === before && Date.now() < until) await page.waitForTimeout(200);
      if ((await count()) === before) throw new Error(`No message was sent. The form says: ${(await form.innerText()).slice(-160).replace(/\s+/g, ' ')}`);
      return 'refuses an empty form and delivers a complete one';
    } finally { await ctx.close(); }
  },
};

/** These check rights for each item, which the gate below tries to get around. */
const PER_ITEM = /^\/liteforge\/v1\/trash\/(restore|delete|empty)$/;
/** Visitors use these: sending a form, and the speed of their visit, which is checked for size, origin and rate and says nothing about the visitor. */
const REST_PUBLIC = /^\/liteforge\/v1\/(forms\/(submit|token)|performance\/visit)$/;

/**
 * Theme Check findings that a person has read in the code and accepted, by file. They stay visible in the report.
 * Anything in a file that is not listed here still fails.
 */
const THEME_CHECK_REVIEWED: { file: RegExp; finding: RegExp; why: string }[] = [
  { file: /style\.css/, finding: /Update URI/, why: 'Only themes from WordPress.org must not have this line. Here it keeps WordPress.org from offering another theme with the same folder name, and names the source of updates.' },
  { file: /modules\/updates\/class-copies\.php/, finding: /file_put_contents/, why: 'Writes the files that keep the private folder with earlier versions closed.' },
  { file: /modules\/forms\/class-token\.php/, finding: /base64_(en|de)code/, why: 'URL-safe encoding of a signed form token. The signature is checked before decoding, and the result is only read as JSON.' },
  { file: /modules\/(forms|redirects|connections|indexing|shortcodes|translate|performance)\//, finding: /sanitize_url\(\)/, why: 'WordPress brought sanitize_url() back in 5.9; Theme Check has not caught up.' },
  { file: /modules\/forms\/class-admin-api\.php/, finding: /\b(fopen|fwrite|readfile)\b/, why: 'Streams a download to the browser. Nothing is written to disk.' },
  { file: /modules\/forms\/class-uploads\.php/, finding: /file_put_contents/, why: 'Writes the files that keep the private upload folder closed.' },
  { file: /modules\/connections\/class-(google|services)\.php/, finding: /base64_encode/, why: 'Encodes a signed Google token and an HTTP basic login, as both formats require. Nothing is decoded.' },
  { file: /modules\/connections\/class-vault\.php/, finding: /base64_(en|de)code/, why: 'Stores an encrypted connection key as text. The result is a password, never code.' },
  { file: /modules\/connections\/class-http\.php/, finding: /curl/, why: 'Set through the WordPress request hook, so a checked address cannot change before the connection opens.' },
  { file: /modules\/redirects\/class-(store|database-source)\.php/, finding: /base64_(en|de)code/, why: 'Keeps a lookup table of bits in a text column. The result is only compared with addresses.' },
  { file: /modules\/redirects\/class-path\.php/, finding: /get_option\( 'home' \)/, why: 'Translation plugins change home_url() per visitor, but redirects need the one real address.' },
  { file: /modules\/redirects\/class-csv\.php/, finding: /\b(fopen|fwrite|fputcsv|fclose)\b/, why: 'Reads a list in memory and streams a download to the browser. Nothing is written to disk.' },
  { file: /modules\/media\/class-image-file\.php/, finding: /\b(fopen|fread|fclose|file_get_contents|file_put_contents)\b/, why: 'Reads an uploaded picture on this server, and puts its color profile back into the WebP copy.' },
  { file: /modules\/checklist\/class-csv\.php/, finding: /\b(fopen|fwrite|fclose|fputcsv)\b/, why: 'Streams the log to the browser. Nothing is written to disk.' },
  { file: /modules\/checklist\/class-gate\.php/, finding: /\bfwrite\b/, why: 'Shows a warning in the command line. Nothing is written to disk.' },
  { file: /modules\/trash\/class-files\.php/, finding: /file_put_contents/, why: 'Writes the files that keep the private trash folder closed.' },
  { file: /modules\/backups\/class-(archive|builder|download|job|lines|reader|s3)\.php/, finding: /\b(fopen|fread|fwrite|fclose|file_get_contents|file_put_contents|ini_set)\b/, why: 'Backups are too large for the WordPress file functions, which load a whole file. These read and write in pieces, only inside the private backup folder.' },
  { file: /modules\/backups\/class-(maintenance|restorer)\.php/, finding: /file_(get|put)_contents/, why: "Puts up WordPress's own maintenance file during a restore, and checks that it is ours before removing it." },
  { file: /modules\/backups\/class-storage\.php/, finding: /file_(get|put)_contents|base64_encode/, why: "Keeps the records of the private backup folder. The encoding repeats the site's own password prompt, as Site Health does." },
  { file: /modules\/security\/class-(files|server)\.php/, finding: /file_get_contents/, why: 'Reads files on this server to scan them, and the server rules this feature manages. No address is opened.' },
  { file: /modules\/inspector\/class-tree\.php/, finding: /file_get_contents/, why: 'Reads a template file of the active theme to find line numbers. No address is opened.' },
  { file: /modules\/library\/class-(delivery|storage|unpacker|uploads)\.php/, finding: /\b(fopen|fread|fwrite|fclose|readfile|file_get_contents|file_put_contents|ini_set)\b/, why: 'Library files are too large for the WordPress file functions, which load a whole file. These read and write in pieces, only inside the private library folder.' },
  { file: /modules\/brand\/class-font-file\.php/, finding: /file_get_contents/, why: 'Reads the first bytes of an uploaded font to check that it is one.' },
  { file: /modules\/performance\/class-probe\.php/, finding: /hide the admin bar/, why: 'Only while an administrator measures a page, so that the measurement shows what a visitor gets. Nobody loses the bar.' },
  { file: /domains found are [a-z0-9-]+, liteforge-site-tools\./, finding: /More than one text-domain/, why: 'The site features keep their own name for translations, because the same code is also a plugin. Language packs only exist for themes on WordPress.org.' },
  { file: /modules\/ai\/class-transport\.php/, finding: /curl/, why: 'Set through the WordPress request hook, so a checked address cannot change before the connection opens.' },
];

export const runtimeGates: Gate[] = [
  {
    id: 'install-staged', gate: 1, title: 'Installs and sets up in a clean WordPress',
    run: async (c) => {
      const s = site(c, 'staged'); const out: Finding[] = [];
      const setup = c.shared.get('setup') as { ok: boolean; error: string; notes: string[]; ms: number };
      if (!setup.ok) out.push(finding('setup', setup.error)); for (const n of setup.notes) out.push(finding('setup_note', n));
      for (const l of debugIssues(s)) out.push(finding('php_log', scrub(l.slice(0, 300))));
      const list = await created(c, s); const want = { media: c.build.media.length, pages: c.build.site.pages.length };
      if (list.filter((x) => x.type === 'attachment').length < want.media) out.push(finding('media_count', 'Some media files were not added'));
      return judge(`${list.length} items created in ${(setup.ms / 1000).toFixed(0)} seconds with an empty PHP log`, 'Problems', out);
    },
  },
  {
    id: 'theme-check', gate: 1, title: 'Theme Check', waivable: true,
    run: async (c) => {
      const s = site(c, 'staged'); const dir = path.join(s.root, 'wp-content/plugins/theme-check');
      await fs.cp(path.join(toolDir('themecheck'), 'theme-check'), dir, { recursive: true });
      try {
        await wpOk(s, ['plugin', 'activate', 'theme-check']);
        const r = await wp(s, ['theme-check', 'run', c.settings.slug, '--format=json']); const at = r.stdout.indexOf('[');
        if (at < 0) throw new Error((r.stderr || r.stdout).slice(-300));
        const rows = JSON.parse(r.stdout.slice(at, r.stdout.lastIndexOf(']') + 1)) as { type: string; value: string }[];
        // The owner chose to carry site features in the theme. WordPress.org reserves these for plugins, which only matters for a listing there.
        const owned = /plugin.?territory|add_shortcode|register_post_type|register_taxonomy|wp_mail|add_meta_box|add_menu_page|add_submenu_page|register_block_type/i;
        // Theme Check names no file for this one. It is a host name in the list of services that the policy scan recognises; anywhere else it is a finding.
        const hosts = (await Promise.all((await listFiles(c.staged)).filter((f) => /\.(php|css)$/.test(f)).map(async (f) => ((await fs.readFile(path.join(c.staged, f), 'utf8')).includes('cloudflare.com') ? f : '')))).filter(Boolean);
        const known = hosts.every((f) => f.endsWith('modules/policies/class-embed-scan.php'));
        const out = rows.map((x) => {
          const bad = /required|warning/i.test(x.type); const text = x.value.replace(/<[^>]+>/g, '').slice(0, 300); const why = known && /URL of a CDN in the code: cloudflare\.com/.test(text) ? 'A host name in the list of services that the policy scan recognises. Nothing is loaded from it.' : THEME_CHECK_REVIEWED.find((r) => r.file.test(text) && r.finding.test(text))?.why;
          return finding('theme_check', `${x.type}: ${text}${why ? ` | Reviewed: ${why}` : ''}`, { severity: bad ? (why || owned.test(text) ? 'warning' : 'error') : 'info', node: text.slice(0, 120) });
        });
        const notes = out.filter((f) => f.severity === 'warning').length;
        return judge(notes ? `Passes, with ${notes} reviewed notes about the site features that the owner wants inside the theme` : 'Passes', 'Findings', out);
      } finally { await wp(s, ['plugin', 'deactivate', 'theme-check']); await fs.rm(dir, { recursive: true, force: true }); }
    },
  },
  { id: 'visual', gate: 4, title: 'Looks the same as the source', waivable: true, run: (c) => visual(c, site(c, 'staged'), [...new Set([...WIDTHS, ...c.build.site.breakpoints.flatMap((b) => [b, b + 1])])].filter((w) => w >= 320 && w <= 2560).sort((a, b) => a - b), 'visual') },
  { id: 'editor', gate: 5, title: 'Every page, template and pattern opens as valid blocks', run: async (c) => { const r = await editorFindings(c, site(c, 'staged')); return judge(`${r.blocks} blocks on ${r.pages} pages and in all templates, parts and patterns. None are invalid, and opening a page changes nothing`, 'Block problems', r.out); } },
  {
    id: 'journey', gate: 5, title: 'An owner can edit the homepage',
    run: async (c) => {
      const s = site(c, 'staged'); const home = await wpOk(s, ['option', 'get', 'page_on_front']);
      const copy = Number(await wpOk(s, ['post', 'create', '-', '--post_type=page', '--post_status=publish', '--post_title=Journey copy', '--page_template=page-full-width', '--porcelain'], await wpOk(s, ['post', 'get', home, '--field=post_content'])));
      const images = JSON.parse(await wpOk(s, ['post', 'list', '--post_type=attachment', '--post_mime_type=image/webp', '--fields=ID', '--format=json'])) as { ID: number }[];
      if (!images.length) throw new Error('The import has no photo to swap in');
      const shots = path.join(c.evidence, 'journey'); await fs.mkdir(shots, { recursive: true });
      const ctx = await adminContext(c.browser, s);
      try { const j = await ownerJourney(ctx, s, copy, images[0]!.ID, 'https://example.com/booking', shots); await fs.writeFile(path.join(shots, 'steps.json'), JSON.stringify(j.steps, null, 1)); return judge(`${j.steps.length} steps: ${j.steps.map((x) => x.step.toLowerCase()).join(', ')}`, 'Steps that failed', j.steps.filter((x) => !x.ok).map((x) => finding('journey', `${x.step}: ${x.detail}`)), [path.join(shots, 'steps.json')]); } finally { await ctx.close(); await wp(s, ['post', 'delete', String(copy), '--force']); }
    },
  },
  {
    id: 'sitewide', gate: 5, title: 'Header, typography and patterns work across the site',
    run: async (c) => {
      const s = site(c, 'staged'); const out: Finding[] = []; const urls = c.build.site.pages.map((p) => pageUrl(c, s, p.key));
      const ctx = await adminContext(c.browser, s);
      try {
        const page = await openEditor(ctx, s, 'post-new.php?post_type=page'); const slug = c.settings.slug;
        const undo = await page.evaluate(async (theme) => {
          const w = (window as any).wp; const api = w.apiFetch;
          const part = await api({ path: `/wp/v2/template-parts/${theme}//header?context=edit` }).catch(() => null);
          if (part) await api({ path: `/wp/v2/template-parts/${theme}//header`, method: 'POST', data: { content: `${part.content.raw}\n<!-- wp:paragraph --><p>Shared header check</p><!-- /wp:paragraph -->` } });
          const id = w.data.select('core').__experimentalGetCurrentGlobalStylesId?.() ?? (await w.data.resolveSelect('core').__experimentalGetCurrentGlobalStylesId());
          const gs = await api({ path: `/wp/v2/global-styles/${id}?context=edit` });
          const styles = Array.isArray(gs.styles) ? {} : gs.styles;
          await api({ path: `/wp/v2/global-styles/${id}`, method: 'POST', data: { styles: { ...styles, typography: { ...styles.typography, lineHeight: '2.35' } } } });
          return { id, styles, part: part ? { raw: part.content.raw, source: part.source } : null };
        }, slug);
        for (const u of urls) { const v = await visit(c, u); const r = await v.page.evaluate(() => ({ header: document.body.innerText.includes('Shared header check'), line: getComputedStyle(document.body).lineHeight, size: getComputedStyle(document.body).fontSize })); if (undo.part && !r.header) out.push(finding('header_shared', `A header change does not appear on ${new URL(u).pathname}`)); if (Math.abs(parseFloat(r.line) / parseFloat(r.size) - 2.35) > 0.02) out.push(finding('typography', `A typography change does not reach ${new URL(u).pathname}`)); await v.ctx.close(); }
        await page.evaluate(async ([theme, u]) => {
          const api = (window as any).wp.apiFetch;
          if (u.part) await api(u.part.source === 'custom' ? { path: `/wp/v2/template-parts/${theme}//header`, method: 'POST', data: { content: u.part.raw } } : { path: `/wp/v2/template-parts/${theme}//header?force=true`, method: 'DELETE' });
          await api({ path: `/wp/v2/global-styles/${u.id}`, method: 'POST', data: { styles: u.styles } });
        }, [slug, undo] as const);
        const made = await page.evaluate(async (theme) => {
          const w = (window as any).wp; const list = (await w.apiFetch({ path: '/wp/v2/block-patterns/patterns' })).filter((p: any) => p.name.startsWith(`${theme}/`) && p.inserter !== false);
          if (!list.length) return null; const blocks = w.blocks.parse(list[0].content);
          const p = await w.apiFetch({ path: '/wp/v2/pages', method: 'POST', data: { title: 'Pattern check', status: 'publish', content: w.blocks.serialize(blocks) } });
          return { id: p.id, link: p.link, count: list.length };
        }, slug);
        await page.close({ runBeforeUnload: false });
        if (!made) out.push(finding('patterns', 'No patterns can be inserted')); else {
          const r = await openAndCheck(ctx, s, made.id); for (const x of r.problems) out.push(finding('pattern_block', `${x.block} ${x.message}`));
          const v = await visit(c, made.link); if (!(await v.page.locator('main').innerText()).trim()) out.push(finding('pattern_empty', 'A page made from a pattern is empty')); await v.ctx.close(); await wpOk(s, ['post', 'delete', String(made.id), '--force']);
        }
        return judge(`One header edit and one typography edit reached all ${urls.length} pages. ${made?.count ?? 0} patterns can be inserted`, 'Problems', out);
      } finally { await ctx.close(); }
    },
  },
  { id: 'links', gate: 6, title: 'Links, files and console', run: async (c) => { const r = await linkFindings(c, site(c, 'staged')); return judge(`${r.links} links work. No failed requests, script errors or outside connections`, 'Problems', r.out); } },
  {
    id: 'interactions', gate: 6, title: 'Interactive parts work',
    run: async (c) => {
      const s = site(c, 'staged'); const out: Finding[] = []; const done: string[] = [];
      const kinds = new Set(c.build.mapping.interactions.filter((i) => i.status === 'replaced').map((i) => i.kind)); if (c.build.mapping.forms.length) kinds.add('form-submit');
      if (kinds.has('form-submit')) await wpOk(s, ['eval', "update_option( 'lfst_forms', array( 'recipients' => array( array( 'key' => 'default', 'label' => 'Owner', 'email' => 'owner@example.test' ) ) ) + (array) get_option( 'lfst_forms', array() ) );"]);
      for (const k of kinds) {
        const test = BEHAVIOR[k]; if (!test) { out.push(finding('untested', `There is no test for "${k}" behavior yet`)); continue; }
        let detail = ''; try { for (const p of c.build.site.pages) { detail = await test(c, s, pageUrl(c, s, p.key)); if (detail) break; } if (!detail) out.push(finding('not_found', `No page has a working "${k}"`)); else done.push(`${k}: ${detail}`); } catch (e) { out.push(finding('interaction', `${k}: ${(e as Error).message.split('\n')[0]}`)); }
      }
      const file = path.join(c.evidence, 'interactions.json'); await fs.writeFile(file, JSON.stringify(done, null, 1));
      return judge(done.length ? done.join('. ') : 'The source has no interactive parts', 'Interactions that failed', out, [file]);
    },
  },
  {
    id: 'accessibility', gate: 6, title: 'Accessibility', waivable: true,
    run: async (c) => {
      const s = site(c, 'staged'); const out: Finding[] = []; const axe = await fs.readFile(path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js'), 'utf8'); let rules = 0;
      await pool(c.build.site.pages.flatMap((p) => [390, 1440].map((w) => ({ p, w }))), 3, async ({ p, w }) => {
        const v = await visit(c, pageUrl(c, s, p.key), { viewport: { width: w, height: 900 }, reducedMotion: 'reduce' });
        try {
          await v.page.evaluate(axe);
          const r = await v.page.evaluate(() => (window as any).axe.run(document, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })) as { passes: unknown[]; violations: { id: string; impact: string; help: string; tags: string[]; nodes: { target: string[] }[] }[] };
          rules = Math.max(rules, r.passes.length + r.violations.length);
          for (const x of r.violations) for (const n of x.nodes.slice(0, 5)) out.push(finding(`axe_${x.id}`, `${p.title} at ${w}: ${x.help}`, { severity: x.tags.includes('best-practice') ? 'warning' : 'error', node: `${p.key}-${w}-${n.target.join(' ').slice(0, 160)}` }));
          // Every control must be reachable, visible when focused and in a sensible order.
          const seen = new Set<string>(); let hidden = 0; for (let i = 0; i < 60; i++) { await v.page.keyboard.press('Tab'); const f = await v.page.evaluate(() => { const e = document.activeElement as HTMLElement | null; if (!e || e === document.body) return null; const r2 = e.getBoundingClientRect(); const k = `${e.tagName}${e.id}${e.textContent?.slice(0, 20)}${Math.round(r2.x)},${Math.round(r2.y + scrollY)}`; const cs = getComputedStyle(e); return { k, ok: r2.width > 0 && r2.height > 0 && (cs.outlineStyle !== 'none' || cs.boxShadow !== 'none' || e.matches(':focus-visible')) }; }); if (!f || seen.has(f.k)) break; seen.add(f.k); if (!f.ok) hidden++; }
          if (!seen.size) out.push(finding('keyboard', `${p.title} at ${w}: the Tab key reaches nothing`)); if (hidden) out.push(finding('focus_hidden', `${p.title} at ${w}: ${hidden} controls are not visible when focused`));
        } finally { await v.ctx.close(); }
      });
      return judge(`No WCAG 2.2 A or AA failures in ${rules} automated rules at phone and desktop widths`, 'Accessibility failures', out);
    },
  },
  {
    id: 'resilience', gate: 6, title: 'Survives long text, missing images, zoom, right-to-left and the admin bar',
    run: async (c) => {
      const s = site(c, 'staged'); const out: Finding[] = [];
      const wide = (p: Page): Promise<number> => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      const cases: [string, number, (p: Page) => Promise<void>][] = [
        ['at 320 px, which is 400% zoom', 320, async () => undefined],
        ['with long text', 390, async (p) => { await p.evaluate(() => { for (const e of document.querySelectorAll('main h1, main h2, main h3, main p, main li, main a')) if (!e.children.length && e.textContent!.trim()) e.textContent = `${e.textContent} Donaudampfschifffahrtsgesellschaft and a much longer sentence than the design had`; }); }],
        ['with missing images', 768, async (p) => { await p.evaluate(() => { for (const i of document.images) { i.removeAttribute('srcset'); i.src = '/missing.webp'; } }); await p.waitForTimeout(300); }],
        ['right to left', 1024, async (p) => { await p.evaluate(() => { document.documentElement.dir = 'rtl'; }); }],
      ];
      for (const p of c.build.site.pages) for (const [name, width, change] of cases) { const v = await visit(c, pageUrl(c, s, p.key), { viewport: { width, height: 900 } }); try { await change(v.page); const n = await wide(v.page); if (n > 1) out.push(finding('overflow', `${p.title} ${name} scrolls sideways by ${n}px`)); } finally { await v.ctx.close(); } }
      const admin = await adminContext(c.browser, s);
      try { for (const w of [390, 1280]) { const p = await admin.newPage(); await p.setViewportSize({ width: w, height: 900 }); await p.goto(pageUrl(c, s, c.build.site.pages[0]!.key)); const r = await p.evaluate(() => { const bar = document.querySelector('#wpadminbar')?.getBoundingClientRect(); const head = document.querySelector('header')?.getBoundingClientRect(); return { bar: bar?.bottom ?? 0, head: head?.top ?? 0 }; }); if (!r.bar) out.push(finding('admin_bar', 'The admin bar is missing for administrators')); else if (r.head < r.bar - 1) out.push(finding('admin_bar', `At ${w}px the admin bar covers the header`)); await p.close(); } } finally { await admin.close(); }
      return judge(`${c.build.site.pages.length * cases.length + 2} cases without overflow or overlap`, 'Problems', out);
    },
  },
  {
    id: 'permissions', gate: 6, title: 'Only the right people can change things',
    run: async (c) => {
      const s = site(c, 'staged');
      const r = await php<{ checked: number; open: string[]; abuse: string[] }>(s, `
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $sub = wp_insert_user( array( 'user_login' => 'lfsub', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
        $con = wp_insert_user( array( 'user_login' => 'lfcon', 'user_pass' => wp_generate_password(), 'role' => 'contributor' ) );
        $open = array(); $n = 0;
        foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
          if ( ! preg_match( '#^/(lf-|liteforge|${c.settings.slug})#', $route ) || ! str_contains( substr( $route, 1 ), '/' ) ) { continue; }
          foreach ( $handlers as $h ) {
            if ( empty( $h['callback'] ) || preg_match( '#^/[^/]+/v\\d+$#', $route ) ) { continue; }
            foreach ( array( 'a visitor' => 0, 'a subscriber' => $sub, 'a contributor' => $con ) as $who => $id ) {
              wp_set_current_user( $id ); ++$n; $method = implode( ',', array_keys( $h['methods'] ) );
              if ( empty( $h['permission_callback'] ) ) { $open[] = "$method $route has no permission check"; break; }
              try { $ok = call_user_func( $h['permission_callback'], new WP_REST_Request( $method, $route ) ); } catch ( Throwable $e ) { $ok = false; }
              if ( true === $ok ) { $open[] = "$method|$route|$who"; }
            }
          }
        }
        // The trash decides per item, as WordPress does for drafts. A contributor tries to use it on someone else's page.
        $abuse = array();
        if ( rest_get_server()->get_routes()['/liteforge/v1/trash'] ?? null ) {
          wp_set_current_user( 1 );
          $post = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Private plan', 'post_status' => 'publish', 'post_author' => 1 ) ); wp_trash_post( $post );
          $send = static function ( $method, $path, $args ) { $q = new WP_REST_Request( $method, '/liteforge/v1/trash' . $path ); foreach ( $args as $k => $v ) { $q->set_param( $k, $v ); } return rest_do_request( $q ); };
          $key = ''; foreach ( $send( 'GET', '', array( 'search' => 'Private plan' ) )->get_data()['items'] ?? array() as $i ) { if ( 'Private plan' === $i['name'] ) { $key = $i['id']; } }
          if ( ! $key ) { $abuse[] = 'The trash check could not find its own test page'; }
          wp_set_current_user( $con );
          if ( str_contains( wp_json_encode( $send( 'GET', '', array() )->get_data() ), 'Private plan' ) ) { $abuse[] = 'A contributor can see the page of another person in the trash'; }
          foreach ( array( '/restore' => array( 'items' => array( $key ) ), '/delete' => array( 'items' => array( $key ) ), '/empty' => array( 'before' => time() + 60 ) ) as $path => $args ) { $send( 'POST', $path, $args ); clean_post_cache( $post ); if ( 'trash' !== get_post_status( $post ) ) { $abuse[] = "A contributor can use $path on another person's page"; } }
          wp_set_current_user( 1 ); wp_delete_post( $post, true );
        }
        wp_set_current_user( 1 ); wp_delete_user( $sub ); wp_delete_user( $con );
        return array( 'checked' => $n, 'open' => $open, 'abuse' => $abuse );`);
      const out: Finding[] = [];
      for (const o of r.open) { const [m, route, who] = o.split('|'); if (route && REST_PUBLIC.test(route)) continue; if (who === 'a contributor' && PER_ITEM.test(route!)) continue; if (route && who === 'a contributor' && m === 'GET') continue; out.push(finding('open_route', route ? `${who} can use ${m} ${route}` : o)); }
      for (const x of r.abuse) out.push(finding('open_item', x));
      if (!r.checked) throw new Error('No routes were found');
      // The same rules over HTTP: no session, and a session without the nonce.
      const start = `${s.url}/wp-json/${c.settings.textDomain}/v1/setup/start`;
      const anon = await fetch(start, { method: 'POST' }); if (![401, 403].includes(anon.status)) out.push(finding('anonymous_setup', `Setup answers a visitor with ${anon.status}`));
      const ctx = await adminContext(c.browser, s); try { const x = await ctx.request.post(start); if (![401, 403].includes(x.status())) out.push(finding('missing_nonce', `Setup accepts a request without a nonce (${x.status()})`)); } finally { await ctx.close(); }
      return judge(`${r.checked} route and role combinations checked`, 'Open routes', out);
    },
  },
  {
    id: 'dependency-loss', gate: 6, title: 'Stays readable without its plugins',
    run: async (c) => {
      const s = site(c, 'staged'); const slugs = (c.build.emitted.manifest.plugins as { slug: string }[]).map((p) => p.slug); if (!slugs.length) return { status: 'pass', summary: 'The theme needs no plugins' };
      const out: Finding[] = []; const words = async (): Promise<Record<string, string[]>> => { const r: Record<string, string[]> = {}; for (const p of c.build.site.pages) { const v = await visit(c, pageUrl(c, s, p.key)); r[p.key] = (await v.page.evaluate(() => { const clone = document.body.cloneNode(true) as HTMLElement; clone.querySelectorAll('script,style').forEach((e) => { e.remove(); }); return clone.textContent!; })).split(/\s+/).filter(Boolean); for (const e of v.failed) out.push(finding('failed', `${p.title}: ${e}`)); await v.ctx.close(); } return r; };
      const before = await words(); await wpOk(s, ['plugin', 'deactivate', ...slugs]);
      try {
        const after = await words(); for (const p of c.build.site.pages) { const have = new Set(after[p.key]); const lost = [...new Set(before[p.key])].filter((w) => !have.has(w)); if (lost.length) out.push(finding('text_lost', `${p.title} loses text: ${lost.slice(0, 8).join(' ')}`)); }
        const ctx = await adminContext(c.browser, s); try { const p = await ctx.newPage(); const r = await p.goto(`${s.url}/wp-admin/themes.php?page=${c.settings.slug}-setup`); if (!r?.ok()) out.push(finding('admin', 'The setup screen fails without the plugin')); await p.goto(`${s.url}/wp-admin/`); if (!(await p.locator('.notice', { hasText: /Kadence|plugin/i }).count())) out.push(finding('no_notice', 'WordPress does not tell the owner that a plugin is missing')); } finally { await ctx.close(); }
      } finally { await wpOk(s, ['plugin', 'activate', ...slugs]); }
      for (const l of debugIssues(s)) out.push(finding('php_log', scrub(l.slice(0, 300))));
      return judge(`All text stays on every page with ${slugs.join(', ')} switched off, and the owner is told`, 'Problems', out);
    },
  },
  {
    id: 'repeat-setup', gate: 6, title: 'Running setup again adds nothing and keeps edits',
    run: async (c) => {
      const s = site(c, 'staged'); const out: Finding[] = []; const list = await pagesOf(c, s); const edited = list.at(-1)!;
      await wpOk(s, ['post', 'update', String(edited.ID), '-'], `${await wpOk(s, ['post', 'get', String(edited.ID), '--field=post_content'])}\n<!-- wp:paragraph --><p>Owner edit</p><!-- /wp:paragraph -->`);
      const before = await created(c, s); const ctx = await adminContext(c.browser, s);
      try { const r = await runSetup(ctx, s, c.settings.slug); if (!r.ok) out.push(finding('setup', r.error)); } finally { await ctx.close(); }
      const after = await created(c, s); if (after.length !== before.length) out.push(finding('duplicates', `${before.length} items became ${after.length}`));
      for (const b of before) { const a = after.find((x) => x.ID === b.ID); if (!a) out.push(finding('replaced', `${b.title} was replaced`)); else if (a.hash !== b.hash) out.push(finding('changed', `${b.title} changed`)); }
      if (!(await wpOk(s, ['post', 'get', String(edited.ID), '--field=post_content'])).includes('Owner edit')) out.push(finding('edit_lost', 'An owner edit was overwritten'));
      return judge(`${after.length} items unchanged, including a page edited by the owner`, 'Problems', out);
    },
  },
  {
    id: 'theme-switch', gate: 6, title: 'Switching themes and back',
    run: async (c) => {
      const s = site(c, 'staged'); const out: Finding[] = []; const other = (JSON.parse(await wpOk(s, ['theme', 'list', '--status=inactive', '--field=name', '--format=json'])) as string[]).find((t) => t.startsWith('twenty')); if (!other) throw new Error('WordPress has no other theme to switch to');
      const before = await created(c, s); await wpOk(s, ['theme', 'activate', other]);
      try { for (const p of c.build.site.pages) { const r = await fetch(pageUrl(c, s, p.key)); const t = await r.text(); if (!r.ok || !t.includes('</html>')) out.push(finding('other_theme', `${p.title} fails with ${other}`)); } } finally { await wpOk(s, ['theme', 'activate', c.settings.slug]); }
      const after = await created(c, s); if (JSON.stringify(after.map((x) => x.hash).sort()) !== JSON.stringify(before.map((x) => x.hash).sort())) out.push(finding('content_changed', 'Content changed while another theme was active'));
      for (const p of c.build.site.pages) { const r = await fetch(pageUrl(c, s, p.key)); await r.arrayBuffer(); if (!r.ok) out.push(finding('return', `${p.title} returns ${r.status} after switching back`)); }
      return judge(`Pages work with ${other}, and nothing changes after switching back`, 'Problems', out);
    },
  },
  {
    id: 'rollback', gate: 6, title: 'Undo removes only what setup added',
    run: async (c) => {
      const s = site(c, 'staged'); const out: Finding[] = []; const own = Number(await wpOk(s, ['post', 'create', '--post_type=page', '--post_status=publish', '--post_title=Owner page', '--post_content=<!-- wp:paragraph --><p>Mine</p><!-- /wp:paragraph -->', '--porcelain']));
      const edited = (await pagesOf(c, s)).at(-1)!; if (!(await wpOk(s, ['post', 'get', String(edited.ID), '--field=post_content'])).includes('Owner edit')) await wpOk(s, ['post', 'update', String(edited.ID), '-'], '<!-- wp:paragraph --><p>Owner edit</p><!-- /wp:paragraph -->');
      const ctx = await adminContext(c.browser, s); const page = await ctx.newPage(); page.on('dialog', (d) => void d.accept());
      try { await page.goto(`${s.url}/wp-admin/themes.php?page=${c.settings.slug}-setup`); await page.waitForSelector('#lf-setup:not([aria-busy])'); const wait = page.waitForResponse((r) => r.url().includes('setup/undo') || r.url().includes('setup%2Fundo'), { timeout: 60000 }); await page.getByRole('button', { name: 'Undo setup' }).click(); const sure = page.getByRole('button', { name: /^(Yes, undo|Undo|Remove)/ }).last(); if (await sure.isVisible({ timeout: 1500 }).catch(() => false)) await sure.click().catch(() => undefined); const r = await wait; if (!r.ok()) out.push(finding('undo', `Undo returned ${r.status()}`)); } finally { await ctx.close(); }
      const left = await created(c, s); const pages = left.filter((x) => x.type === 'page');
      if (!pages.some((x) => x.ID === edited.ID)) out.push(finding('edit_removed', 'Undo removed a page the owner had edited')); if (pages.length > 1) out.push(finding('left_behind', `${pages.length - 1} unedited pages were left behind`));
      if ((await wpOk(s, ['post', 'get', String(own), '--field=post_status'])) !== 'publish') out.push(finding('own_removed', 'Undo touched a page that setup did not make'));
      if ((await wpOk(s, ['option', 'get', 'show_on_front'])) !== 'posts') out.push(finding('homepage', 'The homepage setting was not restored'));
      const home = await fetch(`${s.url}/`); await home.arrayBuffer(); if (!home.ok) out.push(finding('home', `The site returns ${home.status} after undo`));
      return judge('Setup content is gone. The edited page, the owner\'s own page and earlier settings remain', 'Problems', out);
    },
  },
];

/** Checks of the finished ZIP in a second clean site and on the oldest supported versions. */
export const archiveGates = (zip: string): Gate[] => (['clean', 'minimum'] as const).map((id) => ({
  id: `archive-${id}`, gate: 7, title: id === 'clean' ? 'The ZIP installs through WordPress in a folder, on a site with content, without Kadence' : 'The ZIP works on the oldest supported versions',
  run: async (c) => {
    const s = site(c, id); const out: Finding[] = []; const slug = c.settings.slug;
    if (id === 'clean') { await wpOk(s, ['post', 'create', '--post_type=page', '--post_status=publish', '--post_name=about', '--post_title=Existing about', '--post_content=<!-- wp:paragraph --><p>Existing</p><!-- /wp:paragraph -->']); }
    const own = await wpOk(s, ['post', 'list', '--post_type=page', '--post_status=any', '--fields=ID,post_title,post_name', '--format=json']);
    const ctx = await adminContext(c.browser, s);
    try {
      await uploadTheme(ctx, s, zip, slug); if ((await wpOk(s, ['option', 'get', 'stylesheet'])) !== slug) throw new Error('The uploaded theme is not active');
      if ((await created(c, s)).length) out.push(finding('silent_change', 'Activating the theme added content before setup was run'));
      if (id === 'clean') {
        // Stop after the first step, as a closed browser would, then continue from the screen.
        const page = await ctx.newPage(); await page.goto(`${s.url}/wp-admin/themes.php?page=${slug}-setup`); await page.waitForSelector('#lf-setup form');
        await page.evaluate(async (ns) => { const api = (window as any).wp.apiFetch; await api({ path: `/${ns}/v1/setup/start`, method: 'POST', data: { publish: true, homepage: true, identity: true, permalinks: true, plugins: ['kadence-blocks'] } }); await api({ path: `/${ns}/v1/setup/step`, method: 'POST' }); }, c.settings.textDomain).catch((e) => { throw new Error(`The first setup step failed: ${(e as Error).message}`); });
        await page.close(); const again = await ctx.newPage(); await again.goto(`${s.url}/wp-admin/themes.php?page=${slug}-setup`); await again.getByRole('button', { name: 'Continue' }).click(); await again.waitForSelector('#lf-setup .notice-error, #lf-setup button:has-text("Undo setup")', { timeout: 180000 }); const err = again.locator('#lf-setup .notice-error'); if (await err.count()) throw new Error(await err.first().innerText()); await again.close();
      } else { const r = await runSetup(ctx, s, slug); if (!r.ok) throw new Error(r.error); }
    } finally { await ctx.close(); }
    const dir = themeDir(c, s); const files = await listFiles(dir); const want = await listFiles(c.staged);
    if (files.join() !== want.join()) out.push(finding('files', 'The installed files are not the files that were checked')); else for (const f of want) if ((await hashFile(path.join(dir, f))) !== (await hashFile(path.join(c.staged, f)))) out.push(finding('bytes', 'An installed file differs from the checked file', { file: f }));
    for (const o of JSON.parse(own) as { ID: number; post_title: string; post_name: string }[]) { const now = await wp(s, ['post', 'get', String(o.ID), '--field=post_name']); if (now.stdout.trim() !== o.post_name) out.push(finding('existing_changed', `Setup changed the existing page "${o.post_title}"`)); }
    const v = id === 'minimum' ? await visual(c, s, [390, 1440], `visual-${id}`) : null; if (v) out.push(...(v.findings ?? []));
    out.push(...(await editorFindings(c, s)).out); if (id === 'minimum') out.push(...(await linkFindings(c, s)).out);
    if (id === 'clean') for (const p of await pagesOf(c, s)) { const u = await wpOk(s, ['post', 'list', `--post__in=${p.ID}`, '--post_type=page', '--field=url']); const x = await visit(c, u); for (const f of [...x.failed, ...x.errors]) out.push(finding('page_error', `${p.title}: ${f.slice(0, 200)}`)); const wrong = await x.page.evaluate((base) => [...document.querySelectorAll('a[href],img[src]')].map((e) => (e as HTMLAnchorElement).href || (e as HTMLImageElement).src).filter((h) => h.startsWith(location.origin) && !h.startsWith(`${base}/`) && h !== base), s.url); for (const w of new Set(wrong)) out.push(finding('wrong_base', `${p.title} points outside the site's folder: ${w}`)); await x.ctx.close(); }
    for (const l of debugIssues(s)) out.push(finding('php_log', scrub(l.slice(0, 300))));
    return judge(`WordPress ${s.versions.wp}, PHP ${s.versions.php}, Kadence Blocks ${s.versions.kadence ?? 'installed by setup'}: uploaded, set up, opened and compared. Installed bytes match`, 'Problems', out);
  },
}));
