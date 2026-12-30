/** The Shopify theme is checked by Shopify's own checker and rendered with stand-ins for Shopify's objects, then compared with the source. */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import type { AddressInfo } from 'node:net';
import path from 'node:path';
import { Liquid, Tag, TypeGuards, evalToken, type Context, type Emitter, type TagToken, type Template, type TopLevelToken } from 'liquidjs';
import { defaultSettings } from '../../src/core/build.ts';
import { copyFolder, inspectSource } from '../../src/core/intake/intake.ts';
import { exportShopify } from '../../src/exporters/shopify.ts';
import { REPO_ROOT } from '../../src/paths.ts';
import { launchBrowser } from '../../src/verify/browser.ts';
import { compare } from '../../src/verify/compare.ts';
import { serveSource } from '../../src/verify/source-server.ts';
import { loadSite } from '../../src/core/model/site.ts';
import { mapSite } from '../../src/core/mapping/map.ts';
import { tempDir } from '../helpers.ts';

void TypeGuards; void evalToken;
let work: string; let source: string; let intake: Awaited<ReturnType<typeof inspectSource>>; const settings = defaultSettings('Fernhollow');
before(async () => { work = await tempDir(); source = path.join(work, 'source'); const { skipped } = await copyFolder(path.join(REPO_ROOT, 'fixtures/fernhollow'), source); intake = await inspectSource('x', source, path.join(work, 'q'), skipped); });
after(() => fs.rm(work, { recursive: true, force: true, maxRetries: 5 }));

/** Enough of Shopify to render these templates. Anything unknown fails the test. */
function engine(theme: string): Liquid {
  const l = new Liquid({ root: [path.join(theme, 'snippets')], extname: '.liquid', strictFilters: true, relativeReference: false });
  const f = (n: string, fn: (...a: any[]) => unknown): void => { l.registerFilter(n, fn as never); };
  f('asset_url', (v) => `/assets/${v}`); f('stylesheet_tag', (v) => `<link rel="stylesheet" href="${v}">`); f('t', (v) => v); f('default_errors', () => ''); f('image_url', (v) => v); f('image_tag', (v) => `<img src="${v}">`); f('money', (v) => v);
  const strip = async (file: string): Promise<{ body: string; schema: any }> => { const t = await fs.readFile(path.join(theme, file), 'utf8'); const m = /\{% schema %\}([\s\S]*?)\{% endschema %\}/.exec(t); return { body: t.replace(/\{% schema %\}[\s\S]*?\{% endschema %\}/, ''), schema: m ? JSON.parse(m[1]!) : {} }; };
  const renderSection = async (id: string, s: any, globals: object, group = ''): Promise<string> => {
    const { body, schema } = await strip(`sections/${s.type}.liquid`); const blocks = (s.block_order ?? []).map((b: string) => ({ id: b, shopify_attributes: '', ...s.blocks[b] })); const tag = schema.tag ?? 'div';
    const html = await l.parseAndRender(body, { ...globals, section: { id, settings: s.settings, blocks } }); return `<${tag} id="shopify-section-${id}" class="shopify-section${group} ${schema.class ?? ''}">${html}</${tag}>`;
  };
  const all = async (file: string, globals: object, group = ''): Promise<string> => { const j = JSON.parse(await fs.readFile(path.join(theme, file), 'utf8')); let out = ''; for (const k of j.order) out += await renderSection(group ? `group__${file.split('/')[1]!.split('-')[0]}_${k}` : k, j.sections[k], globals, group); return out; };
  class Sections extends Tag { name: string; constructor(t: TagToken, r: TopLevelToken[], q: Liquid) { super(t, r, q); this.name = t.args.replace(/['"\s]/g, ''); } * render(c: Context, e: Emitter): Generator<unknown, void, string> { e.write(yield all(`sections/${this.name}.json`, c.getAll(), ' shopify-section-group')); } }
  class Form extends Tag { tpl: Template[] = []; attrs: string; constructor(t: TagToken, r: TopLevelToken[], q: Liquid) { super(t, r, q); this.attrs = [...t.args.matchAll(/([\w-]+): '([^']*)'/g)].map((m) => ` ${m[1]}="${m[2]}"`).join(''); while (r.length) { const x = r.shift()!; if ((x as any).name === 'endform') return; this.tpl.push(q.parser.parseToken(x, r)); } throw new Error('form is not closed'); } * render(c: Context, e: Emitter): Generator<unknown, void, never> { e.write(`<form method="post" action="/contact"${this.attrs}>`); c.push({ form: {} } as never); yield this.liquid.renderer.renderTemplates(this.tpl, c, e); c.pop(); e.write('</form>'); } }
  l.registerTag('sections', Sections as never); l.registerTag('form', Form as never); (l as any).page = all; return l;
}

test('Shopify\'s own checker finds no errors', async () => {
  const out = path.join(work, 'checked'); await exportShopify({ sourceDir: source, intake, settings, overrides: {}, out, marks: true }); const { themeCheckRun } = await import('@shopify/theme-check-node');
  const { offenses } = await themeCheckRun(path.join(out, 'theme')); const list = offenses.map((o: any) => `${o.severity === 0 ? 'error' : 'note'} ${o.check} ${o.uri.split('/theme/')[1]}:${o.start.index} ${o.message}`); await fs.writeFile(path.join(REPO_ROOT, '.cache/shopify-check.txt'), list.join('\n'));
  assert.deepEqual(list.filter((x) => x.startsWith('error')), []);
});

// The first run follows single elements. The second is the package as it ships, compared by its pixels.
for (const marks of [true, false]) test(`every page renders like the source, ${marks ? 'element by element' : 'as shipped'}`, async () => {
  const out = path.join(work, `shown-${marks}`); const r = await exportShopify({ sourceDir: source, intake, settings, overrides: {}, out, marks, keep: true }); const theme = path.join(out, 'theme'); const l = engine(theme); const site = loadSite(source, intake.files, settings); const mapping = mapSite(site, {}); assert.deepEqual(r.findings.map((x) => x.message), []);
  const layout = await fs.readFile(path.join(theme, 'layout/theme.liquid'), 'utf8'); const colors = JSON.parse(await fs.readFile(path.join(theme, 'config/settings_data.json'), 'utf8')).current;
  const server = http.createServer((q, s) => { void (async () => { const u = new URL(q.url!, 'http://x').pathname; if (u.startsWith('/assets/')) { const b = await fs.readFile(path.join(theme, u)); s.setHeader('content-type', ({ css: 'text/css', js: 'text/javascript', svg: 'image/svg+xml', webp: 'image/webp', woff2: 'font/woff2' } as Record<string, string>)[u.split('.').at(-1)!] ?? 'application/octet-stream'); s.end(b); return; } const h = u.replace('/pages/', '').replace(/^\//, ''); const globals = { settings: colors, template: h ? { name: 'page', suffix: h } : { name: 'index' }, request: { locale: { iso_code: 'en' } }, routes: {}, page_title: 'x', shop: { name: 'x' } }; s.setHeader('content-type', 'text/html; charset=utf-8'); s.end(await l.parseAndRender(layout, { ...globals, content_for_header: '', content_for_layout: await (l as any).page(h ? `templates/page.${h}.json` : 'templates/index.json', globals) })); })().catch((e) => { s.statusCode = 500; s.end(String(e)); }); });
  await new Promise<void>((ok) => server.listen(0, '127.0.0.1', ok)); const url = `http://127.0.0.1:${(server.address() as AddressInfo).port}`; const src = await serveSource(site, mapping); const browser = await launchBrowser();
  try {
    const res = await compare(browser, site.pages.map((p) => ({ key: p.key, source: `${src.url}/${p.file}`, wp: p.isHome ? `${url}/` : `${url}/pages/${p.slug}` })), [390, 1440], path.join(work, 'shots'), new Map()); const bad = res.filter((x) => (marks ? x.status !== 'pass' : x.changed > 0.005 || Math.abs(x.heights[0] - x.heights[1]) > 2)).map((x) => `${x.page} ${x.width} ${(x.changed * 100).toFixed(2)}% ${x.heights.join('/')} ${x.issues.slice(0, 5).map((i) => `${i.node} ${i.kind} ${i.detail}`).join('; ')}`); if (bad.length) await fs.cp(path.join(work, 'shots'), path.join(REPO_ROOT, '.cache/shopify-shots'), { recursive: true }); assert.deepEqual(bad, []);
    const p = await browser.newPage({ viewport: { width: 390, height: 800 } }); await p.goto(url); const b = p.locator('.nav-toggle'); await b.click(); assert.equal(await b.getAttribute('aria-expanded'), 'true'); assert.ok(await p.locator('#site-nav a').first().isVisible()); await p.keyboard.press('Escape'); assert.equal(await b.getAttribute('aria-expanded'), 'false');
    const a = p.locator('[data-lf-behavior="accordion"]').nth(1); const was = await a.getAttribute('aria-expanded'); await a.click(); assert.notEqual(await a.getAttribute('aria-expanded'), was); const id = await a.getAttribute('aria-controls'); assert.equal(await p.locator(`[id="${id}"]`).isVisible(), was !== 'true');
    await p.goto(`${url}/pages/contact`); const names = await p.locator('form [name]').evaluateAll((e) => e.map((x) => (x as HTMLInputElement).name)); assert.ok(names.includes('contact[email]') && names.includes('contact[body]'), names.join()); assert.equal(new Set(await p.locator('[id]').evaluateAll((e) => e.map((x) => x.id))).size, await p.locator('[id]').count(), 'no ID is used twice');
  } finally { await browser.close(); await src.close(); server.close(); server.closeAllConnections(); }
});

test('sections are editable and the package holds only theme folders', async () => {
  const out = path.join(work, 'final'); await exportShopify({ sourceDir: source, intake, settings, overrides: {}, out }); const files = await fs.readdir(out); assert.deepEqual(files.sort(), ['SETUP.md', `${settings.slug}-shopify-theme.zip`, 'redirects.csv'].sort());
  const { extractZip } = await import('../../src/core/intake/archive.ts'); void extractZip; const yauzl = await import('yauzl'); const names = await new Promise<string[]>((ok, no) => { yauzl.default.open(path.join(out, `${settings.slug}-shopify-theme.zip`), { lazyEntries: false }, (e, z) => { if (e) { no(e); return; } const l: string[] = []; z.on('entry', (x) => l.push(x.fileName)); z.on('end', () => ok(l)); }); }); assert.ok(names.every((n) => /^(assets|config|layout|locales|sections|snippets|templates)\/[^/]+$/.test(n)), names.filter((n) => !/^(assets|config|layout|locales|sections|snippets|templates)\/[^/]+$/.test(n)).join());
});
