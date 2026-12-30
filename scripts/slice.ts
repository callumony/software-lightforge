/** Developer loop: node scripts/slice.ts <source folder> <env id> [theme name] [widths] [--fast] [--download-pictures]. Builds, installs and sets up the theme in that environment.
 * --download-pictures copies pictures that the pages load from other sites. Use it only for pictures you have the right to use. */
import fs from 'node:fs/promises';
import path from 'node:path';
import { buildTheme, defaultSettings, toolsHash } from '../src/core/build.ts';
import { copyTools } from '../src/core/emit/theme.ts';
import { CONVERSION_MODULES } from '../src/release/pipeline.ts';
import { copyFolder, inspectSource } from '../src/core/intake/intake.ts';
import { REMOTE_FLAG, remoteFromFlag } from '../src/core/intake/remote.ts';
import { CACHE_DIR, REPO_ROOT } from '../src/paths.ts';
import { compare, WIDTHS } from '../src/verify/compare.ts';
import { runSetup } from '../src/verify/install.ts';
import { serveSource } from '../src/verify/source-server.ts';
import { adminContext, launchBrowser } from '../src/verify/browser.ts';
import { debugIssues, getSite, PINS, wpOk } from '../src/verify/env.ts';

const [src, envId, name = 'Fernhollow', widths = WIDTHS.join()] = process.argv.slice(2).filter((a) => !a.startsWith('--'));
// Reuses the last setup. Only valid when page content has not changed.
const fast = process.argv.includes('--fast');
const site = getSite(envId!);
if (!src || !site) throw new Error('Usage: node scripts/slice.ts <source folder> <env id> [theme name] [widths] [--fast] [--download-pictures]');
const work = path.join(CACHE_DIR, `slice-${envId}`);
await fs.rm(work, { recursive: true, force: true });
const { skipped } = await copyFolder(path.resolve(src), path.join(work, 'source'));
let intake = await inspectSource('slice', path.join(work, 'source'), path.join(work, 'quarantine'), skipped);
const tools = path.join(REPO_ROOT, 'wp/site-tools');
const plugin = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
if (!fast) {
  await fs.rm(plugin, { recursive: true, force: true });
  await copyTools(tools, plugin, CONVERSION_MODULES);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
}
const browser = await launchBrowser();
const settings = defaultSettings(name);
// MODULES=seo,forms limits the site features, for example while another one is being built.
if (process.env.MODULES) settings.modules = process.env.MODULES.split(',');
intake = await remoteFromFlag(process.argv.includes(REMOTE_FLAG), path.join(work, 'source'), path.join(work, 'remote'), intake, settings);
const out = path.join(work, settings.slug);
let last = Date.now(); let stage = '';
const mark = (l: string): void => { console.log(`${l} ${Date.now() - last} ms`); last = Date.now(); };
try {
  const r = await buildTheme({ sourceDir: path.join(work, 'source'), intake, settings, overrides: process.env.OVERRIDES ? JSON.parse(await fs.readFile(process.env.OVERRIDES, 'utf8')) : {}, outDir: out, siteTools: tools, skipToolsCopy: fast, toolsHash: await toolsHash(tools), serializer: { browser, site }, versions: { requiresWp: '7.0', testedWp: PINS.tools[PINS.matrix.primary.wp]!.version, requiresPhp: '8.1', kadenceMin: '3.9.0' }, onProgress: (s) => { if (s !== stage) { if (stage) mark(stage); stage = s; } } });
  mark('emit');
  if (r.serialized.problems.length) console.log(r.serialized.problems);
  for (const f of r.findings) console.log(`${f.severity} ${f.code} ${f.message}`);
  const theme = path.join(site.root, 'wp-content/themes', settings.slug);
  if (fast) await fs.cp(out, theme, { recursive: true });
  else {
    await fs.rm(theme, { recursive: true, force: true });
    await fs.cp(out, theme, { recursive: true });
    await wpOk(site, ['plugin', 'deactivate', 'liteforge-site-tools']);
    await fs.rm(plugin, { recursive: true, force: true });
    await wpOk(site, ['theme', 'activate', settings.slug]);
  }
  mark('install');
  const setup = fast ? { ok: true } : await adminContext(browser, site).then(async (ctx) => { try { return await runSetup(ctx, site, settings.slug); } finally { await ctx.close(); } });
  mark('setup'); console.log(setup);
  if (!setup.ok) { process.exitCode = 1; } else {
    const source = await serveSource(r.site, r.mapping);
    const results = await compare(browser, r.site.pages.map((p) => ({ key: p.key, source: `${source.url}/${p.file}`, wp: `${site.url}${p.route}` })), widths.split(',').map(Number), path.join(work, 'compare'), r.mapping.within);
    await source.close();
    mark('compare');
    await fs.writeFile(path.join(work, 'compare.json'), JSON.stringify(results, null, 1));
    for (const c of results) console.log(`${c.status.padEnd(6)} ${c.page.padEnd(9)} ${String(c.width).padEnd(5)} ${(c.changed * 100).toFixed(2)}% height ${c.heights.join('/')} overflow ${c.overflow.join('/')} issues ${c.issues.length}`);
    const seen = new Set<string>();
    for (const c of results) for (const i of c.issues) if (!seen.has(`${i.node}${i.kind}`) && seen.size < 40) { seen.add(`${i.node}${i.kind}`); console.log(`  ${c.page} ${c.width} ${i.node} ${i.kind} ${i.detail}`); }
  }
  const log = debugIssues(site);
  if (log.length) console.log('PHP log:', log.slice(0, 10));
} finally { await browser.close(); }
