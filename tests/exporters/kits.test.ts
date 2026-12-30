import { after, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
import { defaultSettings } from '../../src/core/build.ts';
import { copyFolder, inspectSource } from '../../src/core/intake/intake.ts';
import { loadSite } from '../../src/core/model/site.ts';
import { exportKit } from '../../src/exporters/kit.ts';
import { REPO_ROOT } from '../../src/paths.ts';
import { launchBrowser } from '../../src/verify/browser.ts';
import { tempDir } from '../helpers.ts';

const work = await tempDir(); after(() => fs.rm(work, { recursive: true, force: true, maxRetries: 5 }));
const source = path.join(work, 'source'); const { skipped } = await copyFolder(path.join(REPO_ROOT, 'fixtures/fernhollow'), source); const intake = await inspectSource('x', source, path.join(work, 'q'), skipped); const settings = defaultSettings('Fernhollow'); const base = { sourceDir: source, intake, settings, overrides: {}, keep: true };
/** Every word that a visitor can read on the source pages, apart from the header, footer and the menu button. */
const words = (): string[] => { const out: string[] = []; const walk = (n: any): void => { if (n.type === 'text') { const t = n.data.replace(/\s+/g, ' ').trim(); if (t) out.push(t); } else if (!['script', 'style', 'header', 'footer', 'button', 'option'].includes(n.name)) for (const k of n.children ?? []) walk(k); }; for (const p of loadSite(source, intake.files, settings).pages) walk(p.body); return out; };

test('the Squarespace kit has a well-formed import, address rules and all the text', async () => {
  const out = path.join(work, 'sq'); const r = await exportKit({ ...base, out, screens: false }, 'squarespace'); assert.deepEqual(r.files, ['fernhollow-squarespace-kit.zip', 'kit']); const kit = path.join(out, 'kit'); const xml = await fs.readFile(path.join(kit, 'wordpress-import.xml'), 'utf8');
  for (const l of (await fs.readFile(path.join(kit, 'url-mappings.txt'), 'utf8')).trim().split('\n')) assert.match(l, /^\/[^\s?&#]* -> \/[^\s]* 301$/); assert.doesNotMatch(xml, /attachment_url|liteforge\.invalid|<script/);
  const b = await launchBrowser(); try { const p = await b.newPage(); const seen = await p.evaluate((x) => { const d = new DOMParser().parseFromString(x, 'application/xml'); return { bad: d.querySelector('parsererror')?.textContent ?? '', pages: [...d.querySelectorAll('item')].map((i) => i.getElementsByTagName('content:encoded')[0]!.textContent!) }; }, xml); assert.equal(seen.bad, ''); assert.equal(seen.pages.length, 4); const text = await p.evaluate((h) => { const d = new DOMParser().parseFromString(h, 'text/html'); return d.body.textContent!.replace(/\s+/g, ' '); }, seen.pages.join(' ')); const lost = words().filter((w) => !text.includes(w)); assert.ok(lost.every((w) => /^(Name|Email|What|Send)/.test(w)), lost.join(' | ')); } finally { await b.close(); }
  const second = path.join(work, 'sq2'); await exportKit({ ...base, out: second, screens: false, siteUrl: 'https://fernhollow.example/' }, 'squarespace'); assert.match(await fs.readFile(path.join(second, 'kit/wordpress-import.xml'), 'utf8'), /<wp:attachment_url><!\[CDATA\[https:\/\/fernhollow\.example\/images\/[\w.-]+\]\]>/);
});

test('the Wix kit has collections, redirects in Wix\'s two columns and a usable content sheet', async () => {
  const out = path.join(work, 'wix'); await exportKit({ ...base, out }, 'wix'); const kit = path.join(out, 'kit'); const lists = await fs.readdir(path.join(kit, 'collections')); assert.ok(lists.length); const cards = (await fs.readFile(path.join(kit, 'collections', lists[0]!), 'utf8')).trim().split('\r\n'); assert.equal(cards.length, 4); assert.match(cards[1]!, /^Wheel building,/);
  const rows = (await fs.readFile(path.join(kit, 'redirects.csv'), 'utf8')).trim().split('\r\n'); assert.ok(rows.every((x) => x.split(',').length === 2)); assert.ok(rows.length > 1); assert.equal((await fs.readdir(path.join(kit, 'screens'))).length, 8);
  const b = await launchBrowser(); try {
    const p = await b.newPage(); await p.goto(pathToFileURL(path.join(kit, 'content.html')).href); const text = (await p.evaluate(() => { document.querySelectorAll('button').forEach((x) => { x.textContent = ''; }); return document.body.textContent!; })).replace(/\s+/g, ' '); await p.reload(); const lost = words().filter((w) => !text.includes(w)); assert.deepEqual(lost.filter((w) => !/^Send/.test(w)), []);
    assert.deepEqual(await p.evaluate(async () => { document.querySelectorAll('details').forEach((d) => { d.open = true; }); document.images; for (const i of document.images) i.loading = 'eager'; await new Promise((r) => { setTimeout(r, 1500); }); return [...document.images].filter((i) => !i.naturalWidth).map((i) => i.src); }), []);
    await p.locator('[data-copy]').first().click(); await p.getByText('Copied').first().waitFor({ timeout: 3000 });
    await p.addScriptTag({ path: createRequire(import.meta.url).resolve('axe-core/axe.min.js') }); assert.deepEqual(await p.evaluate(async () => (await (window as any).axe.run()).violations.map((v: any) => `${v.id}: ${v.nodes[0].html.slice(0, 120)}`)), []);
  } finally { await b.close(); }
});
