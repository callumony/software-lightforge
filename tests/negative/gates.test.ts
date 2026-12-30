/** Each test plants one defect in a good theme and expects its gate to refuse it. The untouched theme must pass the same gates. */
import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import type { Browser } from 'playwright';
import { buildTheme, defaultSettings } from '../../src/core/build.ts';
import { copyFolder, inspectSource } from '../../src/core/intake/intake.ts';
import { REPO_ROOT } from '../../src/paths.ts';
import { runGate, type Exception, type GateContext } from '../../src/release/gate.ts';
import { staticGates } from '../../src/release/gates-static.ts';
import { release, serializerSite, VERSIONS } from '../../src/release/pipeline.ts';
import { seal, zipDir } from '../../src/release/package.ts';
import { adminContext, launchBrowser } from '../../src/verify/browser.ts';
import { openAndCheck } from '../../src/verify/editor.ts';
import { wpOk } from '../../src/verify/env.ts';
import { tempDir } from '../helpers.ts';

let work: string; let good: string; let ctx: GateContext; let browser: Browser; let source: string;
before(async () => {
  work = await tempDir(); source = path.join(work, 'source'); const { skipped } = await copyFolder(path.join(REPO_ROOT, 'fixtures/fernhollow'), source); const intake = await inspectSource('neg', source, path.join(work, 'q'), skipped);
  browser = await launchBrowser(); const { site, hash } = await serializerSite(); good = path.join(work, 'good/fernhollow'); const settings = defaultSettings('Fernhollow');
  const build = await buildTheme({ sourceDir: source, intake, settings, overrides: {}, outDir: good, siteTools: null, toolsHash: hash, serializer: { browser, site }, versions: VERSIONS });
  ctx = { staged: good, build, intake, settings, evidence: path.join(work, 'evidence'), browser, sites: { serializer: site }, shared: new Map() };
});
after(async () => { await browser?.close(); await fs.rm(work, { recursive: true, force: true, maxRetries: 5 }); });

const gate = (id: string) => staticGates.find((g) => g.id === id)!; let n = 0;
/** Copies the good theme, changes it, and runs one gate. */
async function plant(id: string, change: (dir: string) => Promise<void>, exceptions: Exception[] = []) { const staged = path.join(work, `bad${n++}/fernhollow`); await fs.cp(good, staged, { recursive: true }); await change(staged); return runGate(gate(id), { ...ctx, staged }, exceptions); }
const edit = (f: string, fn: (s: string) => string) => async (dir: string): Promise<void> => { const p = path.join(dir, ...f.split('/')); const s = await fs.readFile(p, 'utf8'); const t = fn(s); assert.notEqual(s, t, 'the defect was planted'); await fs.writeFile(p, t); };
const HOME = 'content/pages/home.html';

test('the untouched theme passes every gate used here', async () => { for (const id of ['native-content', 'content-complete', 'dependency-graph', 'secrets', 'behavior', 'media', 'php-lint-primary']) { const r = await runGate(gate(id), ctx, []); assert.equal(r.status, 'pass', `${id}: ${r.summary} ${r.findings.filter((f) => f.severity === 'error').map((f) => f.message).join('; ')}`); } });
test('raw HTML that looks right is refused', async () => {
  const body = /<main[\s\S]*<\/main>/.exec(await fs.readFile(path.join(source, 'index.html'), 'utf8'))![0]; const r = await plant('native-content', async (d) => { await fs.writeFile(path.join(d, HOME), `<!-- wp:html -->\n${body}\n<!-- /wp:html -->\n`); }); assert.equal(r.status, 'fail'); assert.ok(r.findings.some((f) => f.code === 'raw_block'));
  for (const s of ['<!-- wp:shortcode -->[page]<!-- /wp:shortcode -->', '<!-- wp:freeform --><div>x</div><!-- /wp:freeform -->', '<div>No block</div>', '<!-- wp:paragraph --><p><iframe src="x"></iframe></p><!-- /wp:paragraph -->', '<!-- wp:paragraph {"html":"\\u003cdiv class=\\u0022a\\u0022\\u003ex\\u003c/div\\u003e"} --><p>x</p><!-- /wp:paragraph -->']) assert.equal((await plant('native-content', async (d) => { await fs.appendFile(path.join(d, HOME), s); })).status, 'fail', s);
});
test('page markup hidden in PHP is refused', async () => { const r = await plant('native-content', async (d) => { await fs.appendFile(path.join(d, 'functions.php'), `\nadd_filter('the_content', fn() => <<<'HTML'\n<section>${'<p>words</p>'.repeat(200)}</section>\nHTML);\n`); }); assert.equal(r.status, 'fail'); assert.ok(r.findings.some((f) => f.code === 'page_in_php')); });
test('a button that leads nowhere is refused', async () => {
  const r = await plant('dependency-graph', edit(HOME, (s) => s.replace(/liteforge\.invalid\/page\/contact/, 'liteforge.invalid/page/gone'))); assert.equal(r.status, 'fail'); assert.ok(r.findings.some((f) => f.code === 'broken_link'));
  assert.equal((await plant('dependency-graph', edit(HOME, (s) => s.replace(/href="https:\/\/liteforge\.invalid\/page\/contact[^"]*"/, 'href=""')))).status, 'fail', 'an empty address'); assert.equal((await plant('dependency-graph', edit(HOME, (s) => s.replace(/(liteforge\.invalid\/page\/contact)[^"]*"/, '$1#no-such-place"')))).status, 'fail', 'a missing anchor');
});
test('missing text and images are refused', async () => { const r = await plant('content-complete', edit(HOME, (s) => s.replace(/(<h2[^>]*>)[^<]+/, '$1Other words'))); assert.equal(r.status, 'fail'); assert.ok(r.findings.some((f) => f.code === 'missing_text')); });
test('unused and unlisted files are refused', async () => { assert.equal((await plant('dependency-graph', async (d) => { await fs.writeFile(path.join(d, 'assets/images/left-over.webp'), 'x'); })).status, 'fail'); assert.equal((await plant('dependency-graph', async (d) => { const m = JSON.parse(await fs.readFile(path.join(d, 'content/manifest.json'), 'utf8')); await fs.rm(path.join(d, m.media[0].file)); })).status, 'fail'); });
test('secrets and private paths are refused', async () => { for (const s of [`$k = 'AKIA${'A'.repeat(16)}';`, "// C:\\Users\\someone\\site", `define( 'API_KEY', 'q8Zr${'x9'.repeat(8)}' ); $api_key = 'abcd1234efgh5678';`]) assert.equal((await plant('secrets', async (d) => { await fs.appendFile(path.join(d, 'functions.php'), `\n${s}\n`); })).status, 'fail', s); });
test('broken PHP is refused', async () => { const r = await plant('php-lint-primary', async (d) => { await fs.appendFile(path.join(d, 'inc/theme.php'), '\nfunction ( {'); }); assert.equal(r.status, 'fail'); assert.equal(r.findings[0]!.file, 'inc/theme.php'); });
test('Kadence markup that the editor would not accept is refused', async () => {
  const s = ctx.sites.serializer!;
  const id = Number(await wpOk(s, ['post', 'create', '-', '--post_type=page', '--post_status=draft', '--post_title=Damaged', '--porcelain'], (await fs.readFile(path.join(good, HOME), 'utf8')).replace(/class="wp-block-kadence-column[^"]*"/, 'class="hand-written"'))); const admin = await adminContext(browser, s);
  try { const r = await openAndCheck(admin, s, id); assert.ok(r.problems.some((p) => p.message === 'Invalid block'), JSON.stringify(r)); } finally { await admin.close(); await wpOk(s, ['post', 'delete', String(id), '--force']); }
});
test('a scan that did not run blocks the release and makes no ZIP', async () => {
  const dir = path.join(work, 'scan'); process.env.LITEFORGE_DISABLE_SCAN = '1';
  try { const intake = await inspectSource('scan', source, path.join(work, 'q2'), []); assert.equal(intake.scan.status, 'unverified'); const c = await runGate(gate('scan-input'), { ...ctx, intake }, [{ check: 'scan-input', finding: 'x', reason: 'I promise it is safe', by: 'Someone', date: '' }]); assert.equal(c.status, 'blocked'); assert.equal((await runGate(gate('scan-staged'), ctx, [])).status, 'blocked');
    const r = await release({ sourceDir: source, intake, settings: { ...ctx.settings, modules: ['forms'] }, overrides: {}, exceptions: [], work: path.join(dir, 'work'), out: path.join(dir, 'out'), only: ['scan-input'] }); assert.equal(r.ready, false); assert.equal(r.artifacts.length, 0); await assert.rejects(fs.stat(path.join(dir, 'out')));
  } finally { delete process.env.LITEFORGE_DISABLE_SCAN; }
});
test('safety findings cannot be waived, and a waiver needs a reason', async () => {
  const defect = edit(HOME, (s) => s.replace(/liteforge\.invalid\/page\/contact/, 'liteforge.invalid/page/gone')); const f = (await plant('dependency-graph', defect)).findings.filter((x) => x.severity === 'error'); const by = { by: 'Owner', date: '2026-01-01' }; assert.equal((await plant('dependency-graph', defect, f.map((x) => ({ check: 'dependency-graph', finding: x.id, reason: 'A long enough reason', ...by })))).status, 'fail');
  const w = { id: 'w', gate: 4, title: 'w', waivable: true, run: async () => ({ status: 'fail' as const, summary: 'x', findings: [{ id: 'one', severity: 'error' as const, code: 'c', message: 'm' }] }) }; assert.equal((await runGate(w, ctx, [{ check: 'w', finding: 'one', reason: 'ok', ...by }])).status, 'fail'); assert.equal((await runGate(w, ctx, [{ check: 'w', finding: 'one', reason: 'Checked with the owner', ...by }])).status, 'reviewed');
});
test('a changed file no longer matches the seal, and equal input gives equal ZIPs', async () => {
  const d = path.join(work, 'seal'); await fs.cp(good, d, { recursive: true }); await seal(d, '1.0.0'); const j = JSON.parse(await fs.readFile(path.join(d, 'integrity.json'), 'utf8')); const { verifyText, hashFile } = await import('../../src/release/package.ts'); assert.ok(verifyText(`1.0.0\n${JSON.stringify(j.files)}`, j.signature, j.publicKey)); await fs.appendFile(path.join(d, 'style.css'), ' '); assert.notEqual(await hashFile(path.join(d, 'style.css')), j.files['style.css']);
  const a = await zipDir(good, path.join(work, 'a.zip'), 'fernhollow'); const b = await zipDir(good, path.join(work, 'b.zip'), 'fernhollow'); assert.equal(a.sha256, b.sha256);
});
