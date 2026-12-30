/** Source directory to staged theme. The caller supplies a running WordPress used only as the block serializer. */
import { createHash } from 'node:crypto';
import fs from 'node:fs/promises';
import path from 'node:path';
import type { Browser, BrowserContext } from 'playwright';
import type { Finding, IntakeResult, Override, ProjectSettings } from '../contracts/types.ts';
import { adminContext, blockExternal } from '../verify/browser.ts';
import type { SiteState } from '../verify/env.ts';
import { serveSource } from '../verify/source-server.ts';
import { serializeTrees, type SerializeResult } from '../verify/serialize.ts';
import { buildTrees, copyFiles, emitTheme, mediaItems, type EmitResult, type MediaItem, type ThemeInput } from './emit/theme.ts';
import { processImages, probeImages, type ImageRecord } from './images/optimize.ts';
import { mapSite, type Mapping } from './mapping/map.ts';
import { descendants } from './model/dom.ts';
import { contactLeft } from './model/contact.ts';
import { loadSite, type Site } from './model/site.ts';
import { rewriteStyles, type RewriteResult } from './styles/rewrite.ts';
import { extractTokens, type Tokens } from './styles/tokens.ts';

export interface BuildInput {
  sourceDir: string; intake: IntakeResult; settings: ProjectSettings; overrides: Record<string, Override>; outDir: string; siteTools: string | null; toolsHash: string; skipToolsCopy?: boolean;
  serializer: { browser: Browser; site: SiteState }; versions: { requiresWp: string; testedWp: string; requiresPhp: string; kadenceMin: string }; signal?: AbortSignal; onProgress?: (stage: string, done: number, total: number) => void;
}
export interface BuildResult { site: Site; mapping: Mapping; tokens: Tokens; styles: RewriteResult; images: ImageRecord[]; media: MediaItem[]; serialized: SerializeResult; emitted: EmitResult; findings: Finding[] }

export async function buildTheme(o: BuildInput): Promise<BuildResult> {
  const step = (s: string, d = 0, t = 1): void => { o.signal?.throwIfAborted(); o.onProgress?.(s, d, t); };
  step('model');
  const site = loadSite(o.sourceDir, o.intake.files, o.settings);
  await probeImages(site);
  step('map');
  const mapping = mapSite(site, o.overrides);
  const tokens = extractTokens(site, mapping, o.settings.palette);
  await fs.rm(o.outDir, { recursive: true, force: true });
  await fs.mkdir(o.outDir, { recursive: true });
  await copyFiles(site, o.outDir);
  const { records: images, findings } = await processImages(site, path.join(o.outDir, 'assets', 'images'), { quality: o.settings.imageQuality, lossless: o.settings.lossless, maxWidth: 2560, ...(o.signal ? { signal: o.signal } : {}), onProgress: (d, t) => step('images', d, t) });
  step('styles');
  mapping.adapterCss.push(...(await measureFit(site, mapping, o.serializer.browser, o.signal)));
  const styles = rewriteStyles(site, mapping, tokens);
  const input: ThemeInput = { site, mapping, tokens, styles, images, settings: o.settings, outDir: o.outDir, siteTools: o.siteTools, ...(o.skipToolsCopy ? { skipToolsCopy: true } : {}), ...o.versions };
  const media = mediaItems(input);
  const { trees, custom } = buildTrees(input, media);
  for (const p of mapping.parts) trees[`ref:${p.slug}`] = [{ name: 'core/pattern', attributes: { slug: `${o.settings.slug}/${p.slug}` }, innerBlocks: [] }];
  step('serialize');
  const serialized = await serializeTrees(() => adminContext(o.serializer.browser, o.serializer.site), o.serializer.site, trees, o.toolsHash, o.signal, (d, t) => step('serialize', d, t));
  step('emit');
  const plugins = [...o.settings.plugins];
  if (mapping.requires.kadence && !plugins.some((p) => p.slug === 'kadence-blocks')) plugins.unshift({ source: 'wordpress.org', slug: 'kadence-blocks', name: 'Kadence Blocks', version: o.versions.kadenceMin, required: true, activate: true, purpose: 'Rows, columns and accordions on your pages.' } as (typeof plugins)[number]);
  const emitted = await emitTheme(input, serialized.markup, media, custom, plugins);
  const left = site.contact ? await contactLeft(o.outDir, site.contact) : [];
  return { site, mapping, tokens, styles, images, media, serialized, emitted, findings: [...o.intake.findings, ...site.findings, ...mapping.findings, ...findings, ...left] };
}

/** A button's own padding does not take part in flex shrinking, but its block wrapper has none. Copy the source's effective ratio. */
async function measureFit(site: Site, mapping: Mapping, browser: Browser, signal?: AbortSignal): Promise<string[]> {
  if (!mapping.fit.length) return [];
  const server = await serveSource(site, mapping);
  let ctx: BrowserContext | null = null;
  const out: string[] = []; const found = new Set<string>();
  try {
    ctx = await browser.newContext({ viewport: { width: 1920, height: 900 } });
    await blockExternal(ctx);
    const page = await ctx.newPage();
    for (const p of site.pages) {
      signal?.throwIfAborted();
      // The first page that has the element decides. Pages without one that is still open are not loaded.
      const here = new Set([...descendants(p.doc)].map((e) => mapping.nodeIds.get(e))); const open = mapping.fit.filter((f) => !found.has(f.marker) && here.has(f.node));
      if (!open.length) continue;
      await page.goto(`${server.url}/${p.file}`);
      await page.evaluate(() => document.fonts.ready.then(() => undefined));
      const ratios = await page.evaluate((ids) => ids.map((id) => { const e = document.querySelector(`[data-lf-node="${id}"]`); if (!e) return null; const c = getComputedStyle(e); const w = e.getBoundingClientRect().width; const pad = ['paddingLeft', 'paddingRight', 'borderLeftWidth', 'borderRightWidth'].reduce((n, k) => n + parseFloat(c[k as 'paddingLeft']), 0); return { v: Number(c.flexShrink) * ((w - pad) / w) }; }), open.map((f) => f.node));
      for (const [i, f] of open.entries()) { const ratio = ratios[i]; if (ratio && !found.has(f.marker)) { found.add(f.marker); out.push(`:root .${f.marker}{flex-shrink:${ratio.v.toFixed(4)}}`); } }
    }
  } finally { await ctx?.close(); await server.close(); }
  return out;
}

export function defaultSettings(name: string): ProjectSettings {
  const slug = name.toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'converted-site';
  return { name, slug, version: '1.0.0', author: 'Site owner', authorUri: '', description: `${name} as an editable WordPress block theme.`, textDomain: slug, language: 'en', basePath: null, homepage: null, imageQuality: 82, lossless: false, remoteImages: false, modules: null, plugins: [], menus: [], hideContact: true, encryptPackage: false, updateAddress: '', releaseNotes: '', palette: null, pages: {} };
}

/** Changes when a block that Site Tools registers changes, because saved markup may change with it. */
export async function toolsHash(dir: string): Promise<string> {
  const files = (await fs.readdir(path.join(dir, 'src'), { recursive: true })).filter((f) => f.endsWith('block.json')).flatMap((f) => [f, f.replace('block.json', 'index.jsx')]).sort();
  const h = createHash('sha256');
  for (const f of files) h.update(f).update(await fs.readFile(path.join(dir, 'src', f)).catch(() => ''));
  return h.digest('hex');
}
