/** The one release command. The app, the command line and CI all call `release()`. */
import { createHash } from 'node:crypto';
import fs from 'node:fs/promises';
import path from 'node:path';
import sharp from 'sharp';
import { buildTheme, toolsHash } from '../core/build.ts';
import { copyTools } from '../core/emit/theme.ts';
import { pool } from '../core/images/optimize.ts';
import type { CheckResult, IntakeResult, Override, ProjectSettings, ReleaseReport } from '../contracts/types.ts';
import { CACHE_DIR, REPO_ROOT } from '../paths.ts';
import { adminContext, launchBrowser } from '../verify/browser.ts';
import { createSite, destroySite, getSite, PINS, resumeSite, wpOk, type SiteState } from '../verify/env.ts';
import { runSetup } from '../verify/install.ts';
import { themeDocs } from './docs.ts';
import { runGate, scrub, type Exception, type Gate, type GateContext } from './gate.ts';
import { archiveGates, php, runtimeGates } from './gates-runtime.ts';
import { staticGates } from './gates-static.ts';
import { lighthouseGate } from './lighthouse.ts';
import { encryptedZip, hashFile, listFiles, passphrase, seal, zipDir } from './package.ts';
import { functionReference } from './reference.ts';
import { reportHtml } from './report.ts';
import { HOW_TO, howToUpdate, MANIFEST, rememberRelease, updateManifest, updateProblem, type UpdateInput } from './update.ts';

export const SITE_TOOLS = path.join(REPO_ROOT, 'wp/site-tools');
const v = (k: string): string => PINS.tools[k].version as string;
const { primary, minimum } = PINS.matrix;
export const VERSIONS = { requiresWp: v(minimum.wp).split('.').slice(0, 2).join('.'), testedWp: v(primary.wp), requiresPhp: v(minimum.php).split('.').slice(0, 2).join('.'), testedPhp: v(primary.php), kadenceMin: v(minimum.kadence), kadenceTested: v(primary.kadence) };

/** The features whose blocks appear in converted content. The editor that writes the markup needs no others. */
export const CONVERSION_MODULES = ['forms', 'layout'];
/** The long-lived local WordPress that writes block markup. */
export async function serializerSite(): Promise<{ site: SiteState; hash: string }> {
  const id = 'serializer'; const hash = await toolsHash(SITE_TOOLS);
  let site = getSite(id);
  const stale = !site || site.versions.wp !== v(primary.wp) || site.versions.php !== v(primary.php) || site.versions.kadence !== v(primary.kadence);
  site = stale ? await createSite({ id, workers: 3 }) : await resumeSite(id);
  const plugin = path.join(site.root, 'wp-content/plugins/liteforge-site-tools'); const mark = path.join(site.dir, 'tools-hash');
  if ((await fs.readFile(mark, 'utf8').catch(() => '')) !== hash) {
    await fs.rm(plugin, { recursive: true, force: true }); await copyTools(SITE_TOOLS, plugin, CONVERSION_MODULES);
    await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']); await fs.writeFile(mark, hash);
  }
  return { site, hash };
}

export interface ReleaseInput {
  sourceDir: string; intake: IntakeResult; settings: ProjectSettings; overrides: Record<string, Override>; exceptions: Exception[]; work: string; out: string;
  signal?: AbortSignal; onProgress?: (stage: string, done: number, total: number) => void; onCheck?: (c: CheckResult) => void; /** Stops early, for work on a single gate. Such a run is never ready. */ only?: string[]; keepSites?: boolean;
}

async function fontLicences(sourceDir: string, build: Awaited<ReturnType<typeof buildTheme>>, staged: string): Promise<{ name: string; licence: string; known: boolean }[]> {
  const out: { name: string; licence: string; known: boolean }[] = [];
  for (const f of build.tokens.fonts.filter((x) => x.faces.length)) {
    const src = build.site.assets.get(f.faces[0]!.asset); if (!src) continue;
    const dir = path.join(sourceDir, path.posix.dirname(src.path)); const slug = f.name.toLowerCase().replace(/[^a-z0-9]+/g, '-');
    const files = (await fs.readdir(dir)).filter((n) => /licen[sc]e|OFL|copying/i.test(n)); const file = files.find((n) => n.toLowerCase().includes(slug)) ?? (files.length === 1 ? files[0] : undefined);
    const text = file ? await fs.readFile(path.join(dir, file), 'utf8') : '';
    const licence = /SIL OPEN FONT LICENSE/i.test(text) ? 'SIL Open Font License 1.1' : /Apache License/i.test(text) ? 'Apache License 2.0' : /MIT License|Permission is hereby granted, free of charge/i.test(text) ? 'MIT License' : '';
    if (file && licence) { const name = `LICENSE-${slug}.txt`; await fs.writeFile(path.join(staged, 'assets/fonts', name), text.replace(/\r\n/g, '\n')); out.push({ name: f.name, licence: `${licence}, see assets/fonts/${name}`, known: true }); }
    else out.push({ name: f.name, licence: 'Licence not found', known: false });
  }
  return out;
}

const treeHash = async (dir: string): Promise<string> => { const h = createHash('sha256'); for (const f of await listFiles(dir)) h.update(`${f}\n${await hashFile(path.join(dir, ...f.split('/')))}\n`); return h.digest('hex'); };

/** The standalone plugin, for owners who later change theme. */
async function stagePlugin(dir: string): Promise<void> {
  await fs.cp(SITE_TOOLS, dir, { recursive: true, filter: (s) => !['src', 'node_modules', 'tests', 'ARCHITECTURE.md'].includes(path.relative(SITE_TOOLS, s).split(path.sep)[0]!) });
  await fs.mkdir(path.join(dir, 'docs'), { recursive: true });
  const ref = await functionReference(dir, 'Liteforge Site Tools', []);
  await fs.writeFile(path.join(dir, 'docs/FUNCTION-REFERENCE.md'), ref.markdown);
  await fs.writeFile(path.join(dir, 'README.md'), `# Liteforge Site Tools

The site features from your theme as a separate plugin. You only need it if you switch to another theme and want to keep forms, search details, redirects and the other features.

1. Open Plugins, Add New Plugin, Upload Plugin and choose \`liteforge-site-tools.zip\`.
2. Activate it. It uses the settings and data your theme already saved.

While this plugin is active, the theme's own copy stays off. Requires WordPress ${VERSIONS.requiresWp} and PHP ${VERSIONS.requiresPhp} or newer. Licensed under the GPL, version 2 or later.
`);
}

export async function release(o: ReleaseInput): Promise<ReleaseReport> {
  const startedAt = new Date().toISOString(); const { settings } = o; const slug = settings.slug;
  const staged = path.join(o.work, 'staged', slug); const evidence = path.join(o.work, 'evidence'); const checks: CheckResult[] = [];
  const step = (s: string, d = 0, t = 1): void => { o.signal?.throwIfAborted(); o.onProgress?.(s, d, t); };
  await fs.rm(o.work, { recursive: true, force: true }); await fs.mkdir(evidence, { recursive: true });
  const prefix = `rel-${createHash('sha256').update(o.work).digest('hex').slice(0, 6)}`; const ids = { staged: `${prefix}-a`, clean: `${prefix}-b`, minimum: `${prefix}-c` };
  const browser = await launchBrowser(); const artifacts: ReleaseReport['artifacts'] = []; let making: Promise<unknown> | null = null;
  const finish = async (ready: boolean): Promise<ReleaseReport> => {
    const report: ReleaseReport = { version: 1, project: settings.name, inputHash: o.intake.inputHash, startedAt, finishedAt: new Date().toISOString(), ready, checks, artifacts, tools: { WordPress: `${v(minimum.wp)} and ${v(primary.wp)}`, PHP: `${v(minimum.php)} and ${v(primary.php)}`, 'Kadence Blocks': `${v(minimum.kadence)} and ${v(primary.kadence)}`, 'Theme Check': v('themecheck'), Chromium: browser.version(), Node: process.versions.node } };
    await fs.writeFile(path.join(evidence, 'report.json'), JSON.stringify(report, null, 1)); await fs.writeFile(path.join(evidence, 'report.html'), reportHtml(report)); return report;
  };
  try {
    step('prepare');
    const problem = o.only ? '' : await updateProblem(settings);
    if (problem) { const r: CheckResult = { id: 'update', gate: 1, title: 'Sites can update to this version', status: 'fail', summary: problem, evidence: [], findings: [], durationMs: 0, mandatory: true }; checks.push(r); o.onCheck?.(r); return await finish(false); }
    const { site: serializer, hash } = await serializerSite();
    const stagedSite = createSite({ id: ids.staged }); making = stagedSite.catch(() => undefined);
    const build = await buildTheme({ sourceDir: o.sourceDir, intake: o.intake, settings, overrides: o.overrides, outDir: staged, siteTools: SITE_TOOLS, toolsHash: hash, serializer: { browser, site: serializer }, versions: VERSIONS, ...(o.signal ? { signal: o.signal } : {}), ...(o.onProgress ? { onProgress: o.onProgress } : {}) });
    const shared = new Map<string, unknown>(); const ctx: GateContext = { staged, build, intake: o.intake, settings, evidence, browser, sites: {}, shared, ...(o.signal ? { signal: o.signal } : {}) };

    // A first install supplies the real screenshot and the feature list for the documentation.
    step('documentation');
    const a = await stagedSite; ctx.sites.staged = a; const target = path.join(a.root, 'wp-content/themes', slug);
    await fs.cp(staged, target, { recursive: true }); await wpOk(a, ['theme', 'activate', slug]);
    const admin = await adminContext(browser, a); try { shared.set('setup', await runSetup(admin, a, slug)); } finally { await admin.close(); }
    const shot = await browser.newContext({ viewport: { width: 1200, height: 900 }, reducedMotion: 'reduce' });
    try { const p = await shot.newPage(); await p.goto(`${a.url}/`); await p.evaluate(() => document.fonts.ready.then(() => undefined)); await p.waitForTimeout(500); await fs.writeFile(path.join(staged, 'screenshot.png'), await sharp(await p.screenshot()).png({ palette: true, quality: 90, compressionLevel: 9 }).toBuffer()); } finally { await shot.close(); }
    const modules = await php<{ id: string; title: string; description: string }[]>(a, "return class_exists( '\\\\Liteforge\\\\SiteTools\\\\Plugin' ) ? \\Liteforge\\SiteTools\\Plugin::describe() : array();");
    const fonts = await fontLicences(o.sourceDir, build, staged); shared.set('fonts', fonts);
    const docs = themeDocs({ build, settings, versions: VERSIONS, modules, date: startedAt.slice(0, 10), fonts });
    for (const [f, t] of Object.entries(docs)) { const file = path.join(staged, ...f.split('/')); await fs.mkdir(path.dirname(file), { recursive: true }); await fs.writeFile(file, t); }
    const js = (await listFiles(staged)).filter((f) => /^assets\/js\/.*\.js$/.test(f));
    const ref = await functionReference(staged, settings.name, js); shared.set('gaps', ref.gaps); shared.set('symbols', ref.count);
    await fs.writeFile(path.join(staged, 'docs/FUNCTION-REFERENCE.md'), ref.markdown);
    await seal(staged, settings.version);
    const sealed = await treeHash(staged); await fs.rm(target, { recursive: true, force: true }); await fs.cp(staged, target, { recursive: true });

    const all: Gate[] = [...staticGates, ...runtimeGates, lighthouseGate]; const total = all.length + 3; const want = (g: Gate): boolean => !o.only || o.only.includes(g.id);
    const gate = async (g: Gate): Promise<CheckResult> => { step(`check:${g.title}`, checks.length, total); const r = await runGate(g, ctx, o.exceptions); checks.push(r); o.onCheck?.(r); return r; };
    await pool(staticGates.filter(want), 3, gate);
    // Gates that change the test site run one at a time, and speed is measured with nothing else running.
    const quiet = new Set(['visual', 'links', 'accessibility', 'editor']); const rt = runtimeGates.filter(want);
    for (const g of rt.filter((x) => ['install-staged', 'theme-check'].includes(x.id))) await gate(g);
    await pool(rt.filter((g) => quiet.has(g.id)), 2, gate);
    if (want(lighthouseGate)) await gate(lighthouseGate);
    for (const g of rt.filter((x) => !quiet.has(x.id) && !['install-staged', 'theme-check'].includes(x.id))) await gate(g);
    checks.sort((x, y) => x.gate - y.gate);
    const bad = (): boolean => checks.some((c) => c.mandatory && !['pass', 'reviewed'].includes(c.status));
    if (o.only || bad()) return await finish(false);
    if ((await treeHash(staged)) !== sealed) throw new Error('The staged theme changed while it was being checked');

    // Only now is anything packaged. The archive that passes the next checks is the archive that is delivered.
    step('package');
    const candidate = path.join(o.work, 'candidate', `${slug}.zip`); const made = await zipDir(staged, candidate, slug);
    const plugin = path.join(o.work, 'plugin', 'liteforge-site-tools'); await stagePlugin(plugin); const pluginZip = path.join(o.work, 'candidate', 'liteforge-site-tools.zip'); await zipDir(plugin, pluginZip, 'liteforge-site-tools');
    if (!o.keepSites) await destroySite(ids.staged);
    [ctx.sites.clean, ctx.sites.minimum] = [await createSite({ id: ids.clean, base: '/shop', kadence: false }), await createSite({ id: ids.minimum, combo: 'minimum' })];
    for (const g of archiveGates(candidate)) await gate(g);
    await gate({
      id: 'archive-plugin', gate: 7, title: 'The optional plugin keeps features working with another theme',
      run: async (c) => {
        const s = c.sites.clean!; await wpOk(s, ['plugin', 'install', pluginZip, '--activate']);
        const other = (JSON.parse(await wpOk(s, ['theme', 'list', '--status=inactive', '--field=name', '--format=json'])) as string[]).find((t) => t.startsWith('twenty'))!; const both = await fetch(`${s.url}/`); await wpOk(s, ['theme', 'activate', other]);
        const n = await php<number>(s, "return count( \\Liteforge\\SiteTools\\Plugin::modules() );"); const alone = await fetch(`${s.url}/`); await wpOk(s, ['theme', 'activate', slug]);
        return both.ok && alone.ok && n > 0 ? { status: 'pass', summary: `${n} features load from the plugin with ${other}, and the theme and plugin work together` } : { status: 'fail', summary: `The site returned ${both.status} with the theme and ${alone.status} without it` };
      },
    });
    if (bad() || (await hashFile(candidate)) !== made.sha256) return await finish(false);

    step('deliver');
    await fs.mkdir(o.out, { recursive: true });
    const deliver = async (from: string, name: string): Promise<void> => { const to = path.join(o.out, name); await fs.copyFile(from, to); artifacts.push({ file: name, sha256: await hashFile(to), bytes: (await fs.stat(to)).size }); };
    await deliver(candidate, `${slug}.zip`); await deliver(pluginZip, 'liteforge-site-tools.zip');
    if (artifacts[0]!.sha256 !== made.sha256) throw new Error('The delivered ZIP is not the ZIP that was tested');
    if (settings.encryptPackage) { const pass = passphrase(); const enc = path.join(o.work, 'candidate', `${slug}-encrypted.zip`); await encryptedZip(candidate, enc, pass); await deliver(enc, `${slug}-encrypted.zip`); await fs.writeFile(path.join(o.out, `${slug}-encrypted-password.txt`), `${pass}\n`, { mode: 0o600 }); }
    const update: UpdateInput = { settings, zip: { file: `${slug}.zip`, sha256: made.sha256, bytes: made.bytes }, versions: VERSIONS, date: startedAt };
    for (const [name, text] of [[MANIFEST, updateManifest(update)], [HOW_TO, howToUpdate(settings)]] as const) { const f = path.join(o.work, 'candidate', name); await fs.writeFile(f, text); await deliver(f, name); }
    const report = await finish(true);
    const bundle = path.join(o.work, 'bundle'); await fs.mkdir(bundle, { recursive: true });
    for (const n of [`${slug}.zip`, 'liteforge-site-tools.zip', MANIFEST, HOW_TO]) await fs.copyFile(path.join(o.out, n), path.join(bundle, n));
    await fs.cp(evidence, path.join(bundle, 'audit'), { recursive: true }); await fs.cp(path.join(staged, 'docs'), path.join(bundle, 'guides'), { recursive: true });
    await fs.writeFile(path.join(bundle, 'READ-ME-FIRST.txt'), `${settings.name}: full delivery bundle\n\nDo not upload this bundle to WordPress. Upload ${slug}.zip from inside it.\n\n${slug}.zip                 The theme. Appearance, Themes, Add New Theme, Upload Theme.\nliteforge-site-tools.zip  Optional. Only for keeping site features after changing theme.\nupdate.json               For sites that already have the theme. See HOW-TO-UPDATE.txt.\nHOW-TO-UPDATE.txt         How to release new versions.\nguides/                   Setup, editing and undo guides.\naudit/report.html         What was checked and the results.\nchecksums.txt             SHA-256 of each file.\n\nKeep this bundle private. The audit folder has pictures of the original site.\n`);
    await fs.writeFile(path.join(bundle, 'checksums.txt'), artifacts.map((x) => `${x.sha256}  ${x.file}\n`).join(''));
    const full = `${slug}-full-delivery-DO-NOT-UPLOAD.zip`; await zipDir(bundle, path.join(o.work, 'candidate', full), ''); await deliver(path.join(o.work, 'candidate', full), full);
    await fs.writeFile(path.join(o.out, 'report.html'), reportHtml(report)); await fs.writeFile(path.join(o.out, 'report.json'), JSON.stringify(report, null, 1));
    await rememberRelease(update);
    return report;
  } catch (e) {
    if (o.signal?.aborted) throw e;
    const r: CheckResult = { id: 'pipeline', gate: 1, title: 'Release steps', status: 'blocked', summary: scrub((e as Error).message.split('\n')[0]!.slice(0, 300)), evidence: [], findings: [], durationMs: 0, mandatory: true };
    checks.push(r); o.onCheck?.(r); return await finish(false);
  } finally {
    await browser.close();
    // A site that is still being made would be left behind.
    await making;
    if (!o.keepSites) for (const id of Object.values(ids)) await destroySite(id).catch(() => undefined);
  }
}
export const releaseWork = (name: string): string => path.join(CACHE_DIR, 'release', name);
