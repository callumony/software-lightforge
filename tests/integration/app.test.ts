/** The app in a real browser, from an empty project list to an edited mapping, plus the server's own protections. */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import type { Browser, Page } from 'playwright';

const projects = await fs.mkdtemp(path.join(os.tmpdir(), 'liteforge-test-'));
process.env.LITEFORGE_PROJECTS_DIR = projects;
const { serve } = await import('../../src/server/http.ts');
const { launchBrowser } = await import('../../src/verify/browser.ts');
const { REPO_ROOT } = await import('../../src/paths.ts');
const fixture = path.join(REPO_ROOT, 'fixtures/fernhollow');
let app: Awaited<ReturnType<typeof serve>>; let browser: Browser; let page: Page; const errors: string[] = [];

before(async () => { app = await serve(0); browser = await launchBrowser(); page = await browser.newPage({ viewport: { width: 1440, height: 1000 } }); page.on('pageerror', (e) => errors.push(e.message)); page.on('console', (m) => { if (m.type() === 'error' && !/409|400/.test(m.text())) errors.push(m.text()); }); });
after(async () => { await browser.close(); await app.close(); await fs.rm(projects, { recursive: true, force: true, maxRetries: 5 }); });

/** Sends a request with exact headers, which fetch does not allow. */
const raw = (method: string, p: string, headers: Record<string, string> = {}, body?: string): Promise<{ status: number; body: string; headers: http.IncomingHttpHeaders }> => new Promise((ok, no) => { const r = http.request({ host: '127.0.0.1', port: app.port, path: p, method, headers }, (res) => { let b = ''; res.on('data', (c) => { b += c; }); res.on('end', () => ok({ status: res.statusCode!, body: b, headers: res.headers })); }); r.on('error', no); r.end(body); });
const host = (): string => `127.0.0.1:${app.port}`; const json = { 'Content-Type': 'application/json' };
const session = async (): Promise<string> => (await raw('POST', '/api/session', { Host: host(), ...json }, JSON.stringify({ token: app.token }))).headers['set-cookie']![0]!.split(';')[0]!;

test('refuses other hosts, other sites and requests without a session', async () => {
  assert.equal((await raw('GET', '/', { Host: 'evil.example' })).status, 421, 'a rebound domain');
  assert.equal((await raw('GET', '/api/projects', { Host: host() })).status, 401, 'no cookie');
  const cookie = await session();
  assert.equal((await raw('GET', '/api/projects', { Host: host(), Cookie: cookie })).status, 200);
  assert.equal((await raw('POST', '/api/projects', { Host: host(), Cookie: cookie, ...json }, '{"name":"x"}')).status, 401, 'no token');
  assert.equal((await raw('POST', '/api/projects', { Host: host(), Cookie: cookie, Origin: 'https://evil.example', 'X-Liteforge-Token': app.token, ...json }, '{"name":"x"}')).status, 403, 'another origin');
  assert.equal((await raw('GET', '/api/projects', { Host: host(), Cookie: cookie, 'Sec-Fetch-Site': 'cross-site' })).status, 403);
  assert.equal((await raw('POST', '/api/session', { Host: host(), ...json }, '{"token":"wrong"}')).status, 401);
  const r = await raw('OPTIONS', '/api/projects', { Host: host(), Origin: 'https://evil.example' });
  assert.equal(r.headers['access-control-allow-origin'], undefined, 'no CORS'); assert.match((await raw('GET', '/', { Host: host() })).headers['content-security-policy'] as string, /script-src 'self';/);
});
test('refuses paths outside a project', async () => {
  const cookie = await session(); const h = { Host: host(), Cookie: cookie, 'X-Liteforge-Token': app.token };
  const { id } = JSON.parse((await raw('POST', '/api/projects', { ...h, ...json }, '{"name":"Paths"}')).body);
  for (const p of ['..%2F..%2Fevil.html', 'a%2F..%2F..%2Fevil.html', 'C%3A%5Cevil.html', 'CON.html', '%2Fetc%2Fx.html']) assert.equal((await raw('PUT', `/api/projects/${id}/incoming/${p}`, { ...h, 'Content-Length': '1' }, 'x')).status, 400, p);
  for (const p of [`/api/projects/${id}/compare/..%2F..%2Fproject.json`, `/api/projects/${id}/download/%2e%2e/project.json`, `/api/projects/${id}/compare/../project.json`, '/assets/..%2f..%2fpackage.json']) assert.notEqual((await raw('GET', p, h)).status, 200, p);
  assert.equal((await raw('GET', '/api/projects/..%2f..%2f', h)).status, 404);
  await raw('DELETE', `/api/projects/${id}`, h); await assert.rejects(fs.stat(path.join(projects, id)));
});
test('imports a folder through the interface', async () => {
  await page.goto(`${app.url}/#token=${app.token}`); assert.ok(!page.url().includes('token') || !(await page.evaluate(() => location.hash)).includes('token'), 'the token leaves the address bar');
  await page.getByRole('button', { name: 'New project' }).click(); await page.getByRole('heading', { name: 'Import a website' }).waitFor();
  await page.locator('input[webkitdirectory]').setInputFiles(fixture); await page.getByRole('button', { name: 'Import', exact: true }).click();
  await page.getByText(/files imported/).waitFor({ timeout: 60000 }); await page.getByRole('button', { name: 'Continue to Inspect' }).click();
  await page.getByRole('heading', { level: 1, name: /looks complete|to fix/ }).waitFor(); for (const b of ['Menu button', 'Accordion', 'Form']) assert.ok(await page.getByRole('cell', { name: new RegExp(`^${b}`) }).count(), b);
  assert.equal(await page.locator('.name').innerText(), 'Fernhollow Cycle Works');
});
test('edits a mapping, undoes it, and keeps it after a reload', async () => {
  await page.getByRole('link', { name: /^Map/ }).click(); await page.locator('.tree .node').first().waitFor();
  for (let i = 0; i < 30 && (await page.locator('.twist[aria-expanded=false]').count()); i++) await page.locator('.twist[aria-expanded=false]').first().click(); await page.locator('.tree .node', { hasText: 'Heading' }).first().click();
  const box = page.getByLabel('Text', { exact: true }); const was = await box.inputValue(); await box.fill('A new <b>headline</b>'); await box.blur(); await page.getByText('All changes saved').waitFor();
  await page.waitForFunction(() => !(document.querySelector('aside .row .btn') as HTMLButtonElement).disabled);
  const id = /#\/([a-f0-9]{12})/.exec(page.url())![1]!; const read = async (): Promise<any> => JSON.parse(await fs.readFile(path.join(projects, id, 'project.json'), 'utf8'));
  assert.equal((Object.values((await read()).doc.overrides)[0] as any).content, 'A new &lt;b&gt;headline&lt;/b&gt;', 'typed markup stays text');
  await page.reload(); await page.locator('.tree .node').first().waitFor(); await page.getByRole('button', { name: 'Undo' }).click(); await page.waitForFunction(() => (document.querySelector('aside .row .btn') as HTMLButtonElement).disabled); assert.deepEqual((await read()).doc.overrides, {}); assert.ok(was);
  await page.getByRole('button', { name: 'Redo' }).click(); await page.waitForFunction(() => !(document.querySelector('aside .row .btn') as HTMLButtonElement).disabled); assert.equal(Object.keys((await read()).doc.overrides).length, 1);
});
test('shows a conflict when new files change an edited item, and waits for a decision', async () => {
  const id = /#\/([a-f0-9]{12})/.exec(page.url())![1]!; const node = Object.keys(JSON.parse(await fs.readFile(path.join(projects, id, 'project.json'), 'utf8')).doc.overrides)[0]!;
  await page.getByRole('link', { name: /^Import/ }).click(); const html = await fs.readFile(path.join(fixture, 'index.html'), 'utf8');
  await page.locator('input[type=file]:not([webkitdirectory])').first().setInputFiles({ name: 'index.html', mimeType: 'text/html', buffer: Buffer.from(html.replace(/(<h1[^>]*>)[^<]+/, '$1Changed in the source ')) });
  await page.getByRole('button', { name: 'Import', exact: true }).click(); await page.getByRole('heading', { name: 'Review the new import' }).waitFor({ timeout: 60000 });
  assert.equal(await page.locator('.conflict').count(), 1, node); assert.ok(await page.getByRole('button', { name: '1 choice left' }).isDisabled());
  await page.getByLabel('Keep my change').check(); await page.getByRole('button', { name: 'Accept the new import' }).click(); await page.getByText(/files imported/).waitFor(); assert.equal(Object.keys(JSON.parse(await fs.readFile(path.join(projects, id, 'project.json'), 'utf8')).doc.overrides).length, 1);
});
test('keeps a project copy that opens again', async () => {
  const id = /#\/([a-f0-9]{12})/.exec(page.url())![1]!; await page.getByRole('link', { name: /^Export/ }).click(); const [d] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: 'Download project' }).click()]); const file = path.join(projects, 'copy.zip'); await d.saveAs(file);
  await page.getByRole('link', { name: 'All projects' }).click(); await page.locator('input[accept=".zip"]').setInputFiles(file); await page.waitForURL((u) => /#\/[a-f0-9]{12}\/import/.test(u.hash) && !u.hash.includes(id)); await page.getByText(/files imported/).waitFor({ timeout: 60000 });
  const other = /#\/([a-f0-9]{12})/.exec(page.url())![1]!; const read = async (x: string): Promise<any> => JSON.parse(await fs.readFile(path.join(projects, x, 'project.json'), 'utf8')); assert.deepEqual((await read(other)).doc.overrides, (await read(id)).doc.overrides); assert.equal((await read(other)).intake.inputHash, (await read(id)).intake.inputHash);
});
test('arranges sections and makes a Shopify theme', async () => {
  const id = /#\/([a-f0-9]{12})/.exec(page.url())![1]!; const read = async (): Promise<any> => JSON.parse(await fs.readFile(path.join(projects, id, 'project.json'), 'utf8')); 
  // The box shows what is saved, so it changes once the server has answered.
  const toggle = async (name: string, on: boolean): Promise<void> => { const box = page.getByLabel(name); await box.click(); for (let i = 0; i < 100 && ((await box.isChecked()) !== on || (await box.isDisabled())); i++) await page.waitForTimeout(100); assert.equal(await box.isChecked(), on, name); };
  await page.getByRole('link', { name: /^Map/ }).click(); await page.locator('.tree .node').nth(1).waitFor(); const tops = page.locator('.tree > ul > li > .line .node, .tree > li > .line .node'); await tops.nth(1).click();
  await toggle('Group with the section above', true); await toggle('Share one copy across pages', true); const set = Object.values((await read()).doc.overrides).find((o: any) => o.merge) as any; assert.deepEqual([set.merge, set.shared], [true, true]);
  await toggle('Group with the section above', false);
  await page.getByRole('link', { name: /^Export/ }).click(); await page.getByRole('button', { name: 'Create for Shopify' }).click(); const get = page.getByRole('link', { name: 'Download for Shopify' }); await get.waitFor({ timeout: 90000 }); const [d] = await Promise.all([page.waitForEvent('download'), get.click()]); assert.match(d.suggestedFilename(), /-shopify\.zip$/); assert.ok((await fs.stat(await d.path())).size > 50000);
});
test('makes pages from pictures of a design', async () => {
  const design = await browser.newPage({ viewport: { width: 1440, height: 900 } }); await design.goto(`file:///${path.join(fixture, 'contact.html').replace(/\\/g, '/')}`); await design.waitForTimeout(300); const shot = await design.screenshot({ fullPage: true }); await design.close();
  const other = await browser.newPage({ viewport: { width: 1440, height: 1000 } }); await other.goto(`${app.url}/#token=${app.token}`); await other.getByRole('button', { name: 'New project' }).click(); await other.getByRole('heading', { name: 'Import a website' }).waitFor();
  await other.locator('input[type=file]:not([webkitdirectory])').first().setInputFiles({ name: 'home.png', mimeType: 'image/png', buffer: shot }); assert.ok(await other.getByLabel(/Make editable pages from them/).isChecked());
  await other.getByRole('button', { name: 'Import', exact: true }).click(); await other.getByText(/files imported/).waitFor({ timeout: 90000 }).catch(async (e) => { throw new Error((await other.locator('main').innerText()).slice(0, 900), { cause: e }); }); await other.getByRole('button', { name: 'Continue to Inspect' }).click();
  await other.getByText(/no destination, because a picture does not show it/).waitFor(); await other.getByRole('link', { name: /^Map/ }).click(); await other.locator('.tree .node').first().waitFor(); await other.close();
});
test('every step is accessible and fits a phone', async () => {
  const axe = await fs.readFile(path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js'), 'utf8'); const bad: string[] = []; const shots = process.env.SHOTS;
  for (const s of ['Import', 'Inspect', 'Map', 'Customize', 'Compare', 'Audit', 'Export']) {
    await page.getByRole('navigation', { name: 'Steps' }).getByRole('link', { name: new RegExp(`^${s}`) }).click(); await page.waitForTimeout(400); await page.evaluate(axe);
    const r = await page.evaluate(() => (window as any).axe.run(document, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'], iframes: false })) as { violations: { id: string; nodes: { target: string[] }[] }[] }; bad.push(...r.violations.map((v) => `${s}: ${v.id} ${v.nodes.map((n) => n.target).slice(0, 3).join(' ')}`));
    if (shots) await page.screenshot({ path: path.join(shots, `${s.toLowerCase()}.png`) });
    await page.setViewportSize({ width: 375, height: 800 }); const w = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth); if (w > 0) bad.push(`${s}: scrolls sideways by ${w}px on a phone`); if (shots) await page.screenshot({ path: path.join(shots, `${s.toLowerCase()}-phone.png`) }); await page.setViewportSize({ width: 1440, height: 1000 });
  }
  assert.deepEqual(bad, []); assert.deepEqual(errors, []);
});
