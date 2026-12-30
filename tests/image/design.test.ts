/** Pictures of real pages become editable pages: the words, the structure and the layout are compared with the page in the picture. */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import type { Browser } from 'playwright';
import { draftSite, type Draft } from '../../src/image/design.ts';
import { REPO_ROOT } from '../../src/paths.ts';
import { launchBrowser } from '../../src/verify/browser.ts';
import { convert, flat, tempDir } from '../helpers.ts';

let browser: Browser; let dir: string; before(async () => { browser = await launchBrowser(); dir = await tempDir(); }); after(() => browser.close());
const words = (s: string): string[] => s.toLowerCase().match(/[\p{L}\p{N}]+/gu) ?? [];
/** Takes the picture and returns the words that are visible in it. */
async function picture(file: string, to: string, o: { jpeg?: number; scale?: number } = {}): Promise<string[]> {
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: o.scale ?? 1 }); await page.goto(`file:///${file.replace(/\\/g, '/')}`); await page.waitForTimeout(300);
  await page.screenshot({ path: path.join(dir, to), fullPage: true, ...(o.jpeg ? { type: 'jpeg', quality: o.jpeg } : {}) }); const t = await page.evaluate(() => { for (const o of document.querySelectorAll('option')) if (!(o as HTMLOptionElement).selected) o.remove(); return document.body.innerText; }); await page.close(); return words(t);
}
const share = (want: string[], got: string): number => { const g = words(got); let hit = 0; for (const w of want) { const i = g.indexOf(w); if (i >= 0) { hit++; g.splice(i, 1); } } return hit / want.length; };
const strip = (html: string): string => html.replace(/<style[\s\S]*?<\/style>|<title>.*?<\/title>/g, '').replace(/<[^>]+>/g, ' ').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&');
const make = async (name: string, ...l: string[]): Promise<{ d: Draft; read: (f: string) => Promise<string>; out: string }> => { const out = path.join(dir, name); await fs.mkdir(out); const d = await draftSite(l.map((x) => path.join(dir, x)), out); return { d, out, read: (f) => fs.readFile(path.join(out, f), 'utf8') }; };
const count = (s: string, r: RegExp): number => (s.match(r) ?? []).length;

test('a compressed picture keeps its words, sections, cards and list', async () => {
  const want = await picture(path.join(REPO_ROOT, 'fixtures/designs/northwind.html'), 'home.jpg', { jpeg: 80 }); const { read, d } = await make('jpeg', 'home.jpg'); const html = await read('index.html');
  assert.ok(share(want, strip(html)) > 0.97, `${share(want, strip(html))} of the words`); assert.equal(count(html, /<h1/g), 1); assert.match(html, /<h1[^>]*>Interiors that feel like home from day one<\/h1>/); assert.match(html, /<nav aria-label="Main"><ul[^>]*><li><a href="#">Work/);
  assert.equal(count(html, /<h3[^>]*>(Mill kitchen|Garden room|Attic study|Harbour flat|Barn bath|Loft lounge)/g), 6); assert.match(html, /<ul class="list[^>]*><li>A measured plan of every room<\/li><li>Two rounds of samples<\/li><li>One fixed price<\/li>/); assert.match(html, /class="[^"]*button[^"]*"[^>]*>Book a call/); assert.match(html, /mailto:hello@northwind\.example/);
  assert.ok(d.findings.some((f) => f.code === 'design_links') && d.findings.some((f) => f.code === 'design_alt'), 'says what a picture cannot show');
});
test('several pages link to each other, and forms and tables are real', async () => {
  const f = path.join(REPO_ROOT, 'fixtures/fernhollow'); const want = { index: await picture(path.join(f, 'index.html'), 'home.png'), contact: await picture(path.join(f, 'contact.html'), 'contact.png'), services: await picture(path.join(f, 'services/index.html'), 'services.png') };
  const { read, out } = await make('pages', 'contact.png', 'home.png', 'services.png'); const home = await read('index.html'); const contact = await read('contact.html'); const services = await read('services.html');
  for (const [k, html] of [['index', home], ['contact', contact], ['services', services]] as const) assert.ok(share(want[k], strip(html)) > 0.94, `${k}: ${share(want[k], strip(html))}`);
  assert.match(home, /<li><a href="contact\.html">Contact<\/a><\/li>/); assert.match(home, /<li><a href="services\.html">Services<\/a><\/li>/); assert.match(contact, /<label for="field-2">Email<\/label><input id="field-2" name="email" type="email"/); assert.match(contact, /<select [^>]*><option>A repair<\/option>/); assert.match(contact, /<textarea/); assert.match(contact, /<button type="submit"[^>]*>Send request/);
  assert.match(services, /<th scope="col">Job<\/th><th scope="col">Time<\/th><th scope="col">Price<\/th>/); assert.equal(count(services, /<tr>/g), 4);
  // The draft renders as wide as the design, and does not scroll sideways on a phone.
  const page = await browser.newPage({ viewport: { width: 375, height: 800 } }); for (const x of ['index', 'contact', 'services']) { await page.goto(`file:///${path.join(out, `${x}.html`).replace(/\\/g, '/')}`); assert.ok((await page.evaluate(() => document.documentElement.scrollWidth)) <= 375, `${x} on a phone`); } await page.close();
  // And it converts to native blocks like any other website.
  const files: Record<string, string | Buffer> = {}; for (const e of await fs.readdir(out, { recursive: true, withFileTypes: true })) if (e.isFile()) { const p = path.join(e.parentPath, e.name); files[path.relative(out, p).split(path.sep).join('/')] = await fs.readFile(p); }
  const { mapping } = await convert(files); const blocks = mapping.pages.flatMap((p) => flat(p.blocks)); assert.ok(blocks.length > 60); assert.ok(!blocks.some((b) => ['core/html', 'core/freeform', 'core/shortcode'].includes(b.name)));
});
test('a high-resolution picture is read at the size of the design', async () => {
  await picture(path.join(REPO_ROOT, 'fixtures/fernhollow/contact.html'), 'double.png', { scale: 2 }); const { d, read } = await make('double', 'double.png'); assert.equal(d.pages[0]!.width, 1440); assert.match(await read('index.html'), /<h1[^>]*>Book a repair<\/h1>/);
});
test('code written in a picture stays text, and an empty picture gives an empty page', async () => {
  await fs.writeFile(path.join(dir, 'x.html'), '<body style="margin:0;font:28px Arial"><p style="margin:80px">Hello &lt;script&gt;alert(1)&lt;/script&gt; there</p><p style="margin:80px">Second line of the page</p>'); await picture(path.join(dir, 'x.html'), 'code.png'); const html = await (await make('code', 'code.png')).read('index.html'); assert.ok(!/<script/i.test(html)); assert.match(html, /&lt;script/);
  await fs.writeFile(path.join(dir, 'y.html'), '<body style="background:#eee">'); await picture(path.join(dir, 'y.html'), 'empty.png'); const e = await make('empty', 'empty.png'); assert.equal(e.d.pages[0]!.words, 0); assert.match(await e.read('index.html'), /<main>/);
});
