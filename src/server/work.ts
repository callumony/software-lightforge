/** What each job does: import, reimport, analysis, preview and release. */
import fs from 'node:fs/promises';
import path from 'node:path';
import type { Finding, IntakeResult, Interaction, QuarantinedFile, ScriptReport, SemNode } from '../contracts/types.ts';
import { draftSite } from '../image/design.ts';
import { buildTheme, defaultSettings } from '../core/build.ts';
import { pool, probeImages } from '../core/images/optimize.ts';
import { extractZip } from '../core/intake/archive.ts';
import { copyFolder, inspectSource } from '../core/intake/intake.ts';
import { downloadRemote, keepCopies, type RemoteResult } from '../core/intake/remote.ts';
import { REMOTE_MAP, type RemoteImage, type RemoteUse } from '../core/assets/remote.ts';
import { mapSite, type Mapping } from '../core/mapping/map.ts';
import { loadSite, type Site } from '../core/model/site.ts';
import { extractTokens, type Tokens } from '../core/styles/tokens.ts';
import { exportKit } from '../exporters/kit.ts';
import { exportShopify } from '../exporters/shopify.ts';
import { zipDir } from '../release/package.ts';
import { release, serializerSite, SITE_TOOLS, VERSIONS } from '../release/pipeline.ts';
import { adminContext, launchBrowser } from '../verify/browser.ts';
import { compare, WIDTHS } from '../verify/compare.ts';
import { createSite, getSite, resumeSite, wpOk } from '../verify/env.ts';
import { runSetup } from '../verify/install.ts';
import { serveSource, type SourceServer } from '../verify/source-server.ts';
import type { JobContext } from './jobs.ts';
import { PROJECTS_DIR } from '../paths.ts';
import { ApiError, edit, load, patch, projectDir, snapshot, writeAtomic, type Project } from './store.ts';

const at = (id: string, ...n: string[]): string => path.join(projectDir(id), ...n);
const exists = (f: string): Promise<boolean> => fs.stat(f).then(() => true, () => false);
const wipe = (f: string): Promise<void> => fs.rm(f, { recursive: true, force: true, maxRetries: 8, retryDelay: 150 });
const json = async <T>(f: string): Promise<T | null> => { try { return JSON.parse(await fs.readFile(f, 'utf8')) as T; } catch { return null; } };

export interface Analysis {
  inputHash: string;
  pages: { key: string; file: string; title: string; route: string; slug: string; parent: string | null; isHome: boolean; type: string; root: SemNode }[];
  parts: { slug: string; pages: string[]; root: SemNode }[]; patterns: { slug: string; title: string }[]; menus: Mapping['menus']; forms: Mapping['forms'];
  interactions: Interaction[]; scripts: ScriptReport[]; findings: Finding[]; breakpoints: number[]; redirects: Site['redirects'];
  assets: { key: string; path: string; kind: string; bytes: number; width: number | null; height: number | null }[];
  missing: { path: string; uses: { file: string; line: number | null }[] }[];
  tokens: { colors: { slug: string; name: string; color: string }[]; fonts: { slug: string; name: string; packaged: boolean }[]; sizes: { slug: string; name: string; size: string }[]; /** Missing in projects analysed by an older version. */ use?: Tokens['use'] };
  needsKadence: boolean;
  /** Pictures on other sites. `file` is the local copy, once there is one. */
  remote: { id: string; host: string; name: string; address: string; uses: RemoteUse[]; file: string | null; bytes: number }[];
}

/** Decides whether a site has to be read again. */
const siteKey = (p: Project): string => JSON.stringify([p.id, p.intake?.inputHash, p.doc.settings.pages, p.doc.settings.homepage, p.doc.settings.basePath, p.doc.settings.hideContact !== false]);
/** The site that was used last, so that a small change does not read every page again. It is let go when it is not used for a while. */
let recent: { id: string; key: string; site: Promise<Site>; timer: NodeJS.Timeout } | null = null;
const letGo = (id?: string): void => { if (recent && (!id || recent.id === id)) { clearTimeout(recent.timer); recent = null; } };
async function read(p: Project, dir: string, intake: IntakeResult): Promise<Site> { const site = loadSite(dir, intake.files, p.doc.settings); await probeImages(site); return site; }
function current(p: Project): Promise<Site> {
  if (!p.intake) throw new ApiError(409, 'no_import', 'Import a website first');
  const key = siteKey(p); if (recent?.key !== key) { letGo(); const site = read(p, at(p.id, 'source'), p.intake); recent = { id: p.id, key, site, timer: setTimeout(letGo, 600000).unref() }; site.catch(() => letGo(p.id)); }
  recent!.timer.refresh(); return recent!.site;
}
/** The last mapping of a site. It is made again only when the decisions change. */
const mappings = new WeakMap<Site, { key: string; mapping: Mapping }>();
function mapped(site: Site, p: Project): Mapping {
  const key = JSON.stringify(p.doc.overrides); const last = mappings.get(site); if (last?.key === key) return last.mapping;
  mappings.delete(site); site.rewind(); const mapping = mapSite(site, p.doc.overrides); mappings.set(site, { key, mapping }); return mapping;
}
function describe(site: Site, mapping: Mapping, intake: IntakeResult): Analysis {
  const t = extractTokens(site, mapping);
  return {
    inputHash: intake.inputHash, breakpoints: site.breakpoints, redirects: site.redirects, menus: mapping.menus, forms: mapping.forms, needsKadence: mapping.requires.kadence, interactions: mapping.interactions, scripts: site.behavior.scripts, findings: [...intake.findings, ...site.findings, ...mapping.findings],
    pages: site.pages.map((x) => ({ key: x.key, file: x.file, title: x.title, route: x.route, slug: x.slug, parent: x.parent, isHome: x.isHome, type: x.type, root: mapping.pages.find((m) => m.key === x.key)?.root ?? ({ id: x.key, children: [] } as unknown as SemNode) })),
    parts: mapping.parts.map((x) => ({ slug: x.slug, pages: x.pages, root: x.root })), patterns: mapping.patterns.map((x) => ({ slug: x.slug, title: x.title })),
    assets: [...site.assets.values()].map((a) => ({ key: a.key, path: a.path, kind: a.kind, bytes: a.bytes, width: a.width ?? null, height: a.height ?? null })),
    missing: [...Map.groupBy(site.findings.filter((f) => f.code === 'asset_missing' && f.url), (f) => f.url!)].map(([path, l]) => ({ path, uses: l.map((f) => ({ file: f.file!, line: f.line ?? null })) })),
    tokens: { colors: t.colors, fonts: t.fonts.map((f) => ({ slug: f.slug, name: f.name, packaged: f.faces.length > 0 })), sizes: t.sizes, use: t.use },
    remote: site.remote.map((x) => ({ id: x.id, host: x.host, name: x.name, address: x.address, uses: x.uses, file: x.file, bytes: intake.files.find((f) => f.path === x.file)?.bytes ?? 0 })),
  };
}
export async function analyze(id: string, c?: JobContext): Promise<Analysis> {
  c?.progress('analyze', 0, 1); const p = await load(id); const site = await current(p); const a = describe(site, mapped(site, p), p.intake!);
  // An unchanged file keeps its version, so the app does not have to load it again.
  const file = at(id, 'analysis.json'); const text = JSON.stringify(a); if ((await fs.readFile(file, 'utf8').catch(() => '')) !== text) await writeAtomic(file, text); return a;
}
const readAnalysis = (id: string): Promise<Analysis | null> => json<Analysis>(at(id, 'analysis.json'));

interface Flat { label: string; text: string; block: string | null; where: string }
function flatten(a: Analysis | null): Map<string, Flat> {
  const out = new Map<string, Flat>(); if (!a) return out;
  const walk = (n: SemNode, where: string): void => { out.set(n.id, { label: n.label, text: [n.text, n.alt, n.href, n.asset].filter(Boolean).join(' | '), block: n.candidate, where }); n.children?.forEach((x) => walk(x, where)); };
  a.pages.forEach((p) => walk(p.root, p.title)); a.parts.forEach((p) => walk(p.root, p.slug)); return out;
}
export interface Reimport { files: { added: string[]; removed: string[]; changed: string[] }; nodes: { added: number; removed: number; changed: number }; conflicts: { node: string; where: string; label: string; before: string; after: string | null; decision: unknown }[]; intake: IntakeResult }

/** Compares three versions: the source you decided on, your decisions, and the new source. */
function diff(before: Project, oldA: Analysis | null, nextIntake: IntakeResult, nextA: Analysis): Reimport {
  const a = new Map((before.intake?.files ?? []).map((f) => [f.path, f.sha256])); const b = new Map(nextIntake.files.map((f) => [f.path, f.sha256])); const x = flatten(oldA); const y = flatten(nextA);
  const same = (k: string): boolean => x.get(k)!.text === y.get(k)!.text;
  return {
    intake: nextIntake, files: { added: [...b.keys()].filter((k) => !a.has(k) && k !== REMOTE_MAP), removed: [...a.keys()].filter((k) => !b.has(k) && k !== REMOTE_MAP), changed: [...b].filter(([k, h]) => a.has(k) && a.get(k) !== h && k !== REMOTE_MAP).map(([k]) => k) },
    nodes: { added: [...y.keys()].filter((k) => !x.has(k)).length, removed: [...x.keys()].filter((k) => !y.has(k)).length, changed: [...y.keys()].filter((k) => x.has(k) && !same(k)).length },
    conflicts: Object.entries(before.doc.overrides).filter(([k]) => !y.has(k) || (x.has(k) && !same(k))).map(([k, d]) => ({ node: k, where: (y.get(k) ?? x.get(k))?.where ?? '', label: (y.get(k) ?? x.get(k))?.label ?? k, before: x.get(k)?.text ?? '', after: y.get(k)?.text ?? null, decision: d })),
  };
}

/** Moves what was uploaded into a new source folder. The first import is applied at once. Later ones wait for the owner to accept the changes. */
export async function importIncoming(id: string, mode: 'add' | 'replace', c: JobContext, from?: string, design = false): Promise<{ applied: boolean; reimport: Omit<Reimport, 'intake'> | null }> {
  const p = await load(id); const incoming = from ?? at(id, 'incoming'); const next = at(id, 'next'); const skipped: QuarantinedFile[] = [];
  if (!(await exists(incoming))) throw new ApiError(400, 'empty', 'Choose files to import first');
  await wipe(next); await fs.mkdir(path.join(next, 'source'), { recursive: true });
  try {
    if (mode === 'add' && p.intake) await fs.cp(at(id, 'source'), path.join(next, 'source'), { recursive: true });
    c.progress('unpack', 0, 1);
    for (const e of await fs.readdir(incoming, { withFileTypes: true })) {
      if (!e.isFile() || !/\.zip$/i.test(e.name)) continue;
      const tmp = path.join(next, 'zip'); await wipe(tmp); const r = await extractZip(path.join(incoming, e.name), tmp, c.signal, (d, t) => c.progress('unpack', d, t)); skipped.push(...r.skipped);
      // A ZIP of one folder is a folder of files, as most tools make it.
      const top = new Set(r.files.map((f) => f.split('/')[0]!)); const root = top.size === 1 && !r.files.some((f) => !f.includes('/')) ? path.join(tmp, [...top][0]!) : tmp;
      await fs.cp(root, path.join(next, 'source'), { recursive: true }); await wipe(tmp); await fs.rm(path.join(incoming, e.name));
    }
    skipped.push(...(await copyFolder(incoming, path.join(next, 'source'))).skipped);
    if (mode === 'replace' && p.intake && !design) await keepCopies(at(id, 'source'), p.intake.files, path.join(next, 'source'));
    let intake = await inspectSource(id, path.join(next, 'source'), path.join(next, 'quarantine'), skipped, { pictures: design, signal: c.signal, onProgress: c.progress }); const notes: Finding[] = [];
    if (design) {
      // The scan has passed by now. The pictures become pages, and the drafts take the place of the pictures.
      if (intake.scan.status !== 'clean') throw new ApiError(409, 'not_scanned', 'The malware scan has not passed, so the pictures were not opened. Try again when Microsoft Defender is available.');
      const pictures = intake.files.filter((f) => /\.(png|jpe?g|webp)$/i.test(f.path)); if (!pictures.length || intake.files.some((f) => /\.html?$/i.test(f.path))) throw new ApiError(400, 'not_pictures', 'To make pages from pictures, import only pictures of whole pages, without HTML files');
      if (pictures.length > 20) throw new ApiError(400, 'too_many', 'Import at most 20 pictures of pages at once'); const drafts = path.join(next, 'draft'); await fs.mkdir(drafts, { recursive: true });
      const d = await draftSite(pictures.map((f) => path.join(next, 'source', ...f.path.split('/'))), drafts, { signal: c.signal, onProgress: c.progress }); notes.push(...d.findings);
      await wipe(path.join(next, 'source')); await fs.rename(drafts, path.join(next, 'source')); await wipe(path.join(next, 'quarantine')); intake = await inspectSource(id, path.join(next, 'source'), path.join(next, 'quarantine'), skipped, { signal: c.signal, onProgress: c.progress }); intake.findings.push(...notes);
    }
    c.progress('analyze', 0, 1); const dir = path.join(next, 'source'); let site = await read(p, dir, intake);
    if (p.doc.settings.remoteImages) { const got = await copyPictures(id, dir, intake, await wanted(id, site), c); if (got !== intake) { intake = got; site = await read(p, dir, intake); } }
    const mapping = mapSite(site, p.doc.overrides); const a = describe(site, mapping, intake);
    if (!p.intake) {
      if (p.doc.settings.name === 'New project' && a.pages[0]) await patch(id, (x) => { x.doc.settings = { ...defaultSettings((mapping.siteTitle || a.pages.find((q) => q.isHome)!.title).slice(0, 60)), pages: x.doc.settings.pages, hideContact: x.doc.settings.hideContact !== false, remoteImages: x.doc.settings.remoteImages }; });
      await apply(id, intake, a); return { applied: true, reimport: null };
    }
    const r = diff(p, await readAnalysis(id), intake, a); await writeAtomic(path.join(next, 'reimport.json'), JSON.stringify(r)); await writeAtomic(path.join(next, 'analysis.json'), JSON.stringify(a)); const { intake: _i, ...changes } = r; return { applied: false, reimport: changes };
  } catch (e) { await wipe(next); throw e; } finally { await wipe(incoming); }
}

/** Remembers what happened to each picture, without its full address. */
export const readRemote = (id: string): Promise<RemoteResult[] | null> => json<RemoteResult[]>(at(id, 'remote.json'));
async function copyPictures(id: string, sourceDir: string, intake: IntakeResult, images: RemoteImage[], c: JobContext): Promise<IntakeResult> {
  if (!images.length) return intake;
  const r = await downloadRemote({ sourceDir, workDir: at(id, 'remote-work'), intake, images, signal: c.signal, onProgress: c.progress });
  const all = new Map([...((await readRemote(id)) ?? []), ...r.results].map((x) => [x.id, x])); await writeAtomic(at(id, 'remote.json'), JSON.stringify([...all.values()].slice(-2000))); return r.intake;
}
/** What the automatic setting fetches: everything that is not here yet, except pictures that failed for good. */
async function wanted(id: string, site: Site): Promise<RemoteImage[]> { const lost = new Set(((await readRemote(id)) ?? []).filter((x) => !x.ok && !x.again).map((x) => x.id)); return site.remote.filter((x) => !x.file && !lost.has(x.id)); }

/** Copies the pictures that the owner chose. Without a choice it runs only when the owner turned on the automatic setting. */
export async function fetchPictures(id: string, ids: string[] | null, c: JobContext): Promise<{ added: number; failed: number }> {
  const none = { added: 0, failed: 0 }; const p = await load(id); if (!p.intake || (!ids && !p.doc.settings.remoteImages)) return none;
  if (await exists(at(id, 'next', 'reimport.json'))) { if (!ids) return none; throw new ApiError(409, 'pending', 'Accept or discard the new import first'); }
  const site = await current(p); const images = ids ? site.remote.filter((x) => !x.file && ids.includes(x.id)) : await wanted(id, site); if (!images.length) return none;
  const intake = await copyPictures(id, at(id, 'source'), p.intake, images, c);
  if (intake !== p.intake) { await patch(id, (x) => { x.intake = intake; x.rev++; }); letGo(id); closeSource(id); await analyze(id, c); }
  const done = new Set(images.map((x) => x.id)); const results = ((await readRemote(id)) ?? []).filter((x) => done.has(x.id)); return { added: results.filter((x) => x.ok).length, failed: results.filter((x) => !x.ok).length };
}
const closeSource = (id: string): void => { sources.get(id)?.server.then((s) => s.close()).catch(() => undefined); sources.delete(id); };
/** Frees what is held in memory for a project. */
export const forget = (id: string): void => { letGo(id); closeSource(id); };

async function apply(id: string, intake: IntakeResult, a: Analysis): Promise<void> {
  const old = at(id, 'source'); const was = at(id, 'source-previous'); await wipe(was);
  if (await exists(old)) await fs.rename(old, was);
  await fs.rename(at(id, 'next', 'source'), old); await wipe(at(id, 'quarantine')); if (await exists(at(id, 'next', 'quarantine'))) await fs.rename(at(id, 'next', 'quarantine'), at(id, 'quarantine'));
  await patch(id, (p) => { p.intake = intake; p.rev++; }); await writeAtomic(at(id, 'analysis.json'), JSON.stringify(a)); await wipe(at(id, 'next')); forget(id); await wipe(was);
}
export const pending = (id: string): Promise<Reimport | null> => json<Reimport>(at(id, 'next', 'reimport.json'));
/** Accepts a reimport. Each conflict must be answered, so a decision is never dropped silently. */
export async function accept(id: string, choices: Record<string, 'keep' | 'source'>): Promise<Project> {
  const r = await pending(id); const a = await json<Analysis>(at(id, 'next', 'analysis.json')); if (!r || !a) throw new ApiError(409, 'nothing', 'There is no import waiting');
  const open = r.conflicts.filter((x) => !['keep', 'source'].includes(choices[x.node] ?? '')); if (open.length) throw new ApiError(409, 'conflicts', `Choose what to do with ${open.length} changed ${open.length === 1 ? 'item' : 'items'}`);
  await snapshot(id, 'Before new import', true); const p = await load(id);
  const drop = r.conflicts.filter((x) => choices[x.node] === 'source').map((x) => x.node); if (drop.length) await edit(id, p.rev, 'New import', (d) => { for (const n of drop) delete d.overrides[n]; });
  await apply(id, r.intake, a); await analyze(id); return load(id);
}
export const discard = (id: string): Promise<void> => wipe(at(id, 'next'));

/** Script-free source pages, one small server for each of the last projects that were opened. */
const sources = new Map<string, { key: string; server: Promise<SourceServer> }>(); const OPEN = 3;
export async function sourceUrl(id: string): Promise<string> {
  const p = await load(id); const key = JSON.stringify([siteKey(p), Object.entries(p.doc.overrides).filter(([, o]) => o.shared).map(([n]) => n)]); let s = sources.get(id);
  if (s?.key !== key) { closeSource(id); const made = { key, server: current(p).then((site) => serveSource(site, mapped(site, p))) }; s = made; made.server.catch(() => { if (sources.get(id) === made) sources.delete(id); }); }
  // The project used last goes to the end, and the oldest one is closed.
  sources.delete(id); sources.set(id, s); for (const old of [...sources.keys()].slice(0, -OPEN)) closeSource(old);
  return (await s.server).url;
}
/** The WordPress of the last comparison, started again when it was stopped. Null when it now belongs to another project. */
export async function liveUrl(id: string): Promise<string | null> {
  const p = await load(id); const s = getSite('preview'); if (!s || (await fs.readFile(path.join(s.dir, 'project'), 'utf8').catch(() => '')) !== `${id}:${p.doc.settings.slug}`) return null;
  return (await resumeSite('preview')).url;
}
export async function closeSources(): Promise<void> { letGo(); for (const s of sources.values()) await s.server.then((x) => x.close()).catch(() => undefined); sources.clear(); }

const LARGE = { analysis: 'analysis.json', compare: 'compare/results.json', report: 'release/report.json' } as const;
export type Large = keyof typeof LARGE;
/** The large files of a project as they are on disk, each with a version. The text is left out when the app says it has that version. */
export async function largeParts(id: string, known: Partial<Record<string, string>>): Promise<Record<Large, { version: string; text: string | null }>> {
  return Object.fromEntries(await Promise.all(Object.entries(LARGE).map(async ([k, f]) => {
    const s = await fs.stat(at(id, f)).catch(() => null); const version = s ? `${s.mtimeMs}-${s.size}` : 'none';
    return [k, { version, text: known[k] === version ? null : s ? await fs.readFile(at(id, f), 'utf8').catch(() => 'null') : 'null' }] as const;
  }))) as Record<Large, { version: string; text: string | null }>;
}

/** Removes what an earlier run left behind when it was stopped in the middle. */
export async function tidy(): Promise<void> {
  await pool(await fs.readdir(PROJECTS_DIR).catch(() => [] as string[]), 8, async (d) => {
    if (/^upload-[a-f0-9]{12}\.zip$/.test(d)) { await wipe(path.join(PROJECTS_DIR, d)).catch(() => undefined); return; }
    if (!/^[a-z0-9]{12}$/.test(d)) return;
    // An import that stopped halfway through the swap gets its old files back.
    if (await exists(at(d, 'source-previous')) && !(await exists(at(d, 'source')))) await fs.rename(at(d, 'source-previous'), at(d, 'source')).catch(() => undefined);
    for (const n of ['export-work', 'remote-work', 'source-previous', 'export', ...((await exists(at(d, 'next', 'reimport.json'))) ? [] : ['next'])]) await wipe(at(d, n)).catch(() => undefined);
    for (const f of await fs.readdir(at(d)).catch(() => [] as string[])) if (/\.[a-f0-9]{8}\.tmp$/.test(f)) await fs.rm(at(d, f), { force: true }).catch(() => undefined);
    // Only the evidence of a release is shown again.
    await keepEvidence(d).catch(() => undefined);
  });
}
async function keepEvidence(id: string): Promise<void> { for (const f of await fs.readdir(at(id, 'release-work')).catch(() => [] as string[])) if (f !== 'evidence') await wipe(at(id, 'release-work', f)); }

/** Makes a folder equal to another one. Files that are the same already stay, so WordPress and the virus scanner do not have to read them again. */
async function mirror(from: string, to: string): Promise<void> {
  const tree = async (d: string): Promise<Map<string, boolean>> => new Map((await fs.readdir(d, { withFileTypes: true, recursive: true }).catch(() => [])).map((e) => [path.relative(d, path.join(e.parentPath, e.name)), e.isFile()]));
  const [want, have] = [await tree(from), await tree(to)];
  for (const [f, isFile] of have) if (want.get(f) !== isFile) await wipe(path.join(to, f));
  await fs.mkdir(to, { recursive: true }); for (const [f, isFile] of want) if (!isFile) await fs.mkdir(path.join(to, f), { recursive: true });
  await pool([...want].filter(([, isFile]) => isFile).map(([f]) => f), 8, async (f) => {
    const [a, b] = await Promise.all([fs.readFile(path.join(from, f)), have.get(f) ? fs.readFile(path.join(to, f)).catch(() => null) : null]); if (!b?.equals(a)) await fs.writeFile(path.join(to, f), a);
  });
}

/** Converts, installs in a local WordPress and compares. */
export async function preview(id: string, widths: number[], c: JobContext): Promise<unknown> {
  await fetchPictures(id, null, c); const p = await load(id); if (!p.intake) throw new ApiError(409, 'no_import', 'Import a website first');
  const rev = p.rev; const slug = p.doc.settings.slug; const out = at(id, 'build', slug); c.progress('prepare', 0, 1);
  for (const f of await fs.readdir(at(id, 'build')).catch(() => [] as string[])) if (f !== slug) await wipe(at(id, 'build', f));
  const { site: serializer, hash } = await serializerSite(); const browser = await launchBrowser();
  try {
    const b = await buildTheme({ sourceDir: at(id, 'source'), intake: p.intake, settings: p.doc.settings, overrides: p.doc.overrides, outDir: out, siteTools: SITE_TOOLS, toolsHash: hash, serializer: { browser, site: serializer }, versions: VERSIONS, signal: c.signal, onProgress: c.progress });
    c.progress('install', 0, 1); let s = getSite('preview'); const mark = s ? path.join(s.dir, 'project') : ''; const owner = `${id}:${slug}`;
    s = s && (await fs.readFile(mark, 'utf8').catch(() => '')) === owner ? await resumeSite('preview') : await createSite({ id: 'preview' });
    const dir = path.join(s.root, 'wp-content/themes', slug); await mirror(out, dir); await wpOk(s, ['theme', 'activate', slug]);
    c.signal.throwIfAborted(); const admin = await adminContext(browser, s); const setup = await runSetup(admin, s, slug).finally(() => admin.close()); if (!setup.ok) throw new ApiError(500, 'setup', `Setup stopped: ${setup.error}`);
    await fs.writeFile(path.join(s.dir, 'project'), owner);
    c.progress('compare', 0, 1); const shots = at(id, 'compare'); await wipe(shots); const source = await serveSource(b.site, b.mapping, b.tokens.repaint);
    const use = widths.filter((w) => Number.isInteger(w) && w >= 320 && w <= 2560); let results;
    try { results = await compare(browser, b.site.pages.map((q) => ({ key: q.key, source: `${source.url}/${q.file}`, wp: `${s.url}${q.route}` })), use.length ? use : WIDTHS, shots, b.mapping.within, undefined, undefined, { signal: c.signal, onProgress: (d, t) => c.progress('compare', d, t) }); } finally { await source.close(); }
    const data = { rev, wp: s.url, notes: [...setup.notes, ...(b.tokens.repaint ? ['You changed colors in Customize. The original is shown with the same changes, so only other differences are marked.'] : [])], problems: b.serialized.problems, images: b.images, pages: b.site.pages.map((q) => ({ key: q.key, title: q.title, route: q.route, file: q.file })), results: results.map((r) => ({ ...r, files: Object.fromEntries(Object.entries(r.files).map(([k, v]) => [k, path.basename(v)])) })) };
    await writeAtomic(at(id, 'compare', 'results.json'), JSON.stringify(data)); await patch(id, (x) => { x.built = { rev, at: new Date().toISOString() }; }); return { compared: results.length, failed: results.filter((r) => r.status !== 'pass').length };
  } finally { await browser.close(); }
}

export async function runRelease(id: string, c: JobContext): Promise<unknown> {
  await fetchPictures(id, null, c); const p = await load(id); if (!p.intake) throw new ApiError(409, 'no_import', 'Import a website first'); const rev = p.rev; const out = at(id, 'release'); await wipe(out);
  const r = await release({ sourceDir: at(id, 'source'), intake: p.intake, settings: p.doc.settings, overrides: p.doc.overrides, exceptions: p.doc.exceptions, work: at(id, 'release-work'), out, signal: c.signal, onProgress: c.progress, onCheck: c.check }).finally(() => keepEvidence(id).catch(() => undefined));
  await fs.mkdir(out, { recursive: true }); if (!r.ready) for (const n of ['report.html', 'report.json']) await fs.copyFile(at(id, 'release-work', 'evidence', n), path.join(out, n));
  await patch(id, (x) => { x.released = { rev, at: r.finishedAt, ready: r.ready }; }); return { ready: r.ready };
}
export const PLATFORMS = ['shopify', 'squarespace', 'wix'] as const;
/** Builds the files for another platform. They are kept apart from the audited WordPress release. */
export async function runExport(id: string, platform: (typeof PLATFORMS)[number], siteUrl: string | null, c: JobContext): Promise<unknown> {
  await fetchPictures(id, null, c); const p = await load(id); if (!p.intake) throw new ApiError(409, 'no_import', 'Import a website first');
  if (p.intake.scan.status !== 'clean') throw new ApiError(409, 'not_scanned', 'The malware scan has not passed. Import the website again when Microsoft Defender is available.');
  const work = at(id, 'export-work'); const input = { sourceDir: at(id, 'source'), intake: p.intake, settings: p.doc.settings, overrides: p.doc.overrides, out: work, signal: c.signal }; c.progress(`Preparing ${platform}`, 0, 1);
  const r = platform === 'shopify' ? await exportShopify(input) : await exportKit({ ...input, siteUrl }, platform); const out = at(id, 'exports', platform); await wipe(out);
  const file = `${p.doc.settings.slug}-${platform}.zip`; const to = path.join(out, file); await fs.mkdir(out, { recursive: true });
  // A kit is already one archive. The Shopify set has the theme next to its instructions.
  if (r.files.length === 1) await fs.copyFile(path.join(work, r.files[0]!), to); else await zipDir(work, to, `${p.doc.settings.slug}-${platform}`);
  await wipe(work);
  const data = { rev: p.rev, at: new Date().toISOString(), file, bytes: (await fs.stat(to)).size, notes: r.findings.map((f) => ({ message: f.message, fix: f.fix ?? '' })) };
  await writeAtomic(path.join(out, 'result.json'), JSON.stringify(data)); return data;
}
export interface Exported { rev: number; at: string; file: string; bytes: number; notes: { message: string; fix: string }[] }
export async function readExports(id: string): Promise<Record<string, Exported>> { const out: Record<string, Exported> = {}; for (const x of PLATFORMS) { const r = (await json(at(id, 'exports', x, 'result.json'))) as Exported | null; if (r) out[x] = r; } return out; }
