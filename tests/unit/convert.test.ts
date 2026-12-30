/** Regression sources: the awkward sites that real owners have. */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import sharp from 'sharp';
import { processImages } from '../../src/core/images/optimize.ts';
import { withDependencies } from '../../src/core/emit/theme.ts';
import { rewriteStyles } from '../../src/core/styles/rewrite.ts';
import { extractTokens } from '../../src/core/styles/tokens.ts';
import { SITE_TOOLS } from '../../src/release/pipeline.ts';
import { convert, flat, gif, page, png } from '../helpers.ts';

const content = (r: Awaited<ReturnType<typeof convert>>, key = 'home') => flat(r.mapping.pages.find((p) => p.key === key)!.blocks);
const has = (r: Awaited<ReturnType<typeof convert>>, code: string): boolean => [...r.intake.findings, ...r.site.findings, ...r.mapping.findings].some((f) => f.code === code);

test('malformed markup keeps all its text in native blocks', async () => {
  const r = await convert({ 'index.html': '<div><h1>Open <b>heading<p>First<p>Second <a href=x.html>link</a><ul><li>One<li>Two</div><table><tr><td>Cell' });
  const t = JSON.stringify(content(r)); for (const w of ['Open', 'heading', 'First', 'Second', 'One', 'Two', 'Cell']) assert.ok(t.includes(w), w); assert.ok(content(r).every((b) => !['core/html', 'core/freeform', 'core/shortcode'].includes(b.name))); await r.clean();
});
test('missing files are reported with the place that uses them', async () => {
  const r = await convert({ 'index.html': page('<main><h1>Hi</h1><img src="img/gone.png" alt="Gone"></main>') }); const f = r.site.findings.find((x) => x.code === 'asset_missing'); assert.ok(f); assert.match(f.message, /gone\.png/); assert.equal(f.file, 'index.html'); assert.equal(f.url, 'img/gone.png'); await r.clean();
});
test('files with one name in different folders stay apart', async () => {
  const [a, b] = await Promise.all([png(60, 40), png(80, 30)]); const r = await convert({ 'index.html': page('<main><h1>Hi</h1><img src="a/pic.png" alt="A"><img src="b/pic.png" alt="B"></main>'), 'a/pic.png': a, 'b/pic.png': b });
  const { records } = await processImages(r.site, path.join(r.work, 'img'), { quality: 82, lossless: false, maxWidth: 2560 }); assert.equal(new Set(records.map((x) => x.output)).size, 2); assert.equal((await fs.readdir(path.join(r.work, 'img'))).length, 2); await r.clean();
});
test('nested pages become child pages and their links resolve', async () => {
  const r = await convert({ 'index.html': page('<main><h1>Hi</h1><p><a href="services/web/design.html#price">Design</a></p></main>'), 'services/index.html': page('<main><h1>Services</h1></main>'), 'services/web/design.html': page('<main><h1>Design</h1><p id="price">Price</p><p><a href="../../index.html">Home</a></p></main>') });
  assert.match(JSON.stringify(content(r)), /liteforge\.invalid\/page\/[a-z0-9-]*design[a-z0-9-]*#price/); assert.match(r.site.pages.find((p) => p.file.endsWith('design.html'))!.route, /^\/services\/.*design\/$/); assert.ok(!has(r, 'asset_missing')); await r.clean();
});
test('transparent and animated images survive conversion', async () => {
  const r = await convert({ 'index.html': page('<main><h1>Hi</h1><img src="t.png" alt="T"><img src="m.gif" alt="M"></main>'), 't.png': await png(64, 64, true), 'm.gif': await gif() }); const out = path.join(r.work, 'img'); const { records } = await processImages(r.site, out, { quality: 82, lossless: false, maxWidth: 2560 });
  for (const x of records) { const m = await sharp(path.join(out, path.basename(x.output)), { animated: true }).metadata(); if (x.source.endsWith('t.png')) assert.ok(m.hasAlpha, 'transparency'); else assert.equal(m.pages, 2, 'animation'); assert.ok(x.bytesAfter <= x.bytesBefore, 'never larger'); } assert.equal(records.length, 2); await r.clean();
});
test('images are never enlarged and exact mode is exact', async () => {
  const src = await png(50, 33); const r = await convert({ 'index.html': page('<main><h1>Hi</h1><img src="p.png" alt="P"></main>'), 'p.png': src }); const out = path.join(r.work, 'img'); const { records } = await processImages(r.site, out, { quality: 82, lossless: true, maxWidth: 2560 }); const f = path.join(out, path.basename(records[0]!.output)); assert.equal((await sharp(f).metadata()).width, 50); assert.deepEqual(await sharp(f).removeAlpha().raw().toBuffer(), await sharp(src).removeAlpha().raw().toBuffer()); await r.clean();
});
test('conflicting styles resolve as a browser resolves them, page by page', async () => {
  const r = await convert({ 'index.html': page('<main><h1 class="t" id="x">Hi</h1></main>', '<link rel="stylesheet" href="a.css"><link rel="stylesheet" href="b.css"><style>.t{color:green}</style>'), 'other.html': page('<main><h1 class="t">Other</h1></main>', '<link rel="stylesheet" href="b.css">'), 'a.css': '.t{color:red;margin:0}#x{color:#123456}', 'b.css': '.t{color:blue!important}' });
  const home = r.site.page('home'); const h1 = (p: typeof home) => [...p.body.children].flatMap(function walk(n: any): any[] { return [n, ...(n.children ?? []).flatMap(walk)]; }).find((n) => n.name === 'h1'); assert.equal(r.site.cascade(home, 1280).get(h1(home), 'color'), 'blue');
  const css = rewriteStyles(r.site, r.mapping, extractTokens(r.site, r.mapping)); assert.ok(!css.css.includes('color:green') && !css.css.includes('color: green'), 'a rule of one page stays on that page'); await r.clean();
});
test('scripts are never run and unknown behavior blocks the release', async () => {
  const r = await convert({ 'index.html': page('<main><h1>Hi</h1><canvas id="c"></canvas><button id="b">Draw</button></main><script>globalThis.PWNED=1;document.getElementById("b").addEventListener("click",()=>{document.getElementById("c").getContext("2d").fillRect(0,0,1,1)})</script>') }); assert.equal((globalThis as any).PWNED, undefined); assert.ok(r.mapping.interactions.some((i) => i.status === 'unresolved')); assert.ok(r.mapping.findings.some((f) => f.severity === 'error' && /behavior_unresolved|unsupported_element/.test(f.code))); await r.clean();
});
test('IDs stay the same when the same site is imported again', async () => {
  const files = { 'index.html': page('<header><nav><a href="index.html">Home</a></nav></header><main><h1>Hi</h1><p>Text</p></main>') }; const a = await convert(files); const b = await convert(files); assert.equal(a.intake.inputHash, b.intake.inputHash); assert.deepEqual(a.mapping.pages, b.mapping.pages); await a.clean(); await b.clean();
});
test('owner choices are applied, cleaned and can leave parts out', async () => {
  const files = { 'index.html': page('<main><h1>Hi</h1><p>Keep</p><p>Drop</p></main>') }; const first = await convert(files); const id = (t: string): string => flat(first.mapping.pages[0]!.blocks).find((b) => b.attributes.content === t)!.node!; const r = await convert(files, { [id('Keep')]: { content: 'New <img src=x onerror=y><b>text</b>' }, [id('Drop')]: { block: 'skip' } }); const t = JSON.stringify(content(r)); assert.ok(t.includes('New <b>text</b>')); assert.ok(!t.includes('Drop')); await first.clean(); await r.clean();
});
test('a feature brings the features it depends on', async () => { assert.deepEqual(await withDependencies(SITE_TOOLS, ['social'], ['forms']).then((l) => ['social', 'seo', 'forms'].every((x) => l.includes(x))), true); assert.ok((await withDependencies(SITE_TOOLS, ['gtm'], [])).includes('consent')); });
test('sections can be split, grouped and shared between pages', async () => {
  const cta = '<section class="cta"><h2>Call us</h2><p>Any time</p></section>'; const files = { 'index.html': page(`<main><section class="a"><h1>One</h1><p>Two</p><p>Three</p></section>${cta}</main>`), 'about.html': page(`<main><section><h1>About</h1></section>${cta}</main>`) };
  const first = await convert(files); const id = (t: string, k = 'home'): string => content(first, k).find((b) => b.attributes.content === t)!.node!; const section = (t: string): string => first.mapping.pages[0]!.blocks.find((b) => JSON.stringify(b).includes(t))!.node!;
  const split = await convert(files, { [id('Three')]: { split: true } }); const home = split.mapping.pages[0]!.blocks; assert.equal(home.length, 3); assert.match(String(home[0]!.attributes.className), /a.*lf-cut-bottom/); assert.match(String(home[1]!.attributes.className), /a.*lf-cut-top/); assert.equal((home[1]!.attributes.metadata as any).lfNode, undefined, 'one owner per source element');
  const merged = await convert(files, { [section('Call us')]: { merge: true } }); assert.equal(merged.mapping.pages[0]!.blocks.length, 1); assert.equal(merged.mapping.pages[0]!.blocks[0]!.innerBlocks.length, 2);
  const shared = await convert(files, { [section('Call us')]: { shared: true } }); assert.equal(shared.mapping.shared.length, 1); assert.deepEqual(shared.mapping.shared[0]!.pages, ['home', 'about']); for (const p of shared.mapping.pages) { assert.equal(p.blocks[1]!.name, 'core/block'); assert.equal(p.blocks[1]!.attributes.ref, shared.mapping.shared[0]!.id); } assert.ok(shared.mapping.patterns.some((p) => JSON.stringify(p.blocks).includes('Call us')), 'the section is still a pattern');
  for (const r of [first, split, merged, shared]) await r.clean();
});
