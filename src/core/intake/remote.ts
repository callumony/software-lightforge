/** Copies pictures from other sites into the source folder. Callers must have the owner's approval. */
import fs from 'node:fs/promises';
import path from 'node:path';
import type { IntakeResult, ProjectSettings, SourceFile } from '../../contracts/types.ts';
import { addressKey, readRemoteMap, REMOTE_DIR, REMOTE_MAP, writeRemoteMap, type RemoteImage, type RemoteMap } from '../assets/remote.ts';
import { loadSite } from '../model/site.ts';
import { FetchError, fetchPicture, type Budget, type Network, type Picture } from './fetch.ts';
import { inspectSource, sha256 } from './intake.ts';
import { LIMITS } from './limits.ts';

const AT_ONCE = 6; const PER_HOST = 2;

export interface RemoteResult { id: string; host: string; name: string; ok: boolean; bytes: number; reason: string | null; /** Trying later could work. */ again: boolean }
export interface RemoteOptions { sourceDir: string; workDir: string; intake: IntakeResult; images: RemoteImage[]; signal?: AbortSignal; onProgress?: (stage: string, done: number, total: number) => void; network?: Network }

/** A folder name for a host. Windows reserves some names, also in front of a dot. */
const folder = (host: string): string => { const h = host.toLowerCase().replace(/[^a-z0-9.-]+/g, '-').replace(/^[.-]+|[.-]+$/g, '').slice(0, 80).replace(/[.-]+$/, '') || 'site'; return /^(con|prn|aux|nul|com\d|lpt\d)(\.|$)/.test(h) ? `site-${h}` : h; };
const fileName = (name: string): string => name.replace(/\.[^.]*$/, '').normalize('NFKD').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 50).replace(/-$/, '') || 'picture';

/** Runs work for every picture, a few at once and only two from the same site. */
async function spread(list: RemoteImage[], fn: (r: RemoteImage) => Promise<void>): Promise<void> {
  const waiting = [...list]; const hosts = new Map<string, number>(); const running = new Set<Promise<void>>();
  try { while (waiting.length || running.size) {
    const i = running.size < AT_ONCE ? waiting.findIndex((x) => (hosts.get(x.host) ?? 0) < PER_HOST) : -1;
    if (i < 0) { await Promise.race(running); continue; }
    const [x] = waiting.splice(i, 1); hosts.set(x!.host, (hosts.get(x!.host) ?? 0) + 1);
    const p: Promise<void> = fn(x!).finally(() => { hosts.set(x!.host, hosts.get(x!.host)! - 1); running.delete(p); }); running.add(p); p.catch(() => undefined);
  } } finally { await Promise.allSettled(running); }
}

/** Downloads, checks and scans in a separate folder, and adds only what passed. The import record that comes back includes the new files. */
export async function downloadRemote(o: RemoteOptions): Promise<{ intake: IntakeResult; results: RemoteResult[] }> {
  const { intake } = o; const list = o.images.filter((x) => !x.file).slice(0, LIMITS.remoteFiles); const results = new Map<string, RemoteResult>();
  const say = (x: RemoteImage, over: Partial<RemoteResult>): void => { results.set(x.id, { id: x.id, host: x.host, name: x.name, ok: false, bytes: 0, reason: null, again: false, ...over }); };
  if (!list.length) return { intake, results: [] };
  const staged = path.join(o.workDir, 'source'); const wipe = (): Promise<void> => fs.rm(o.workDir, { recursive: true, force: true, maxRetries: 8, retryDelay: 150 }); await wipe(); await fs.mkdir(staged, { recursive: true });
  const mapFile = path.join(o.sourceDir, ...REMOTE_MAP.split('/')); const files = new Set(intake.files.map((f) => f.path)); const map: RemoteMap = files.has(REMOTE_MAP) ? readRemoteMap(await fs.readFile(mapFile, 'utf8'), files) : {};
  const copied = new Set(Object.values(map).map((c) => c.file)); const sum = (l: SourceFile[]): number => l.reduce((n, f) => n + f.bytes, 0);
  const budget: Budget = { left: Math.min(LIMITS.remoteTotalBytes - sum(intake.files.filter((f) => copied.has(f.path))), LIMITS.totalBytes - sum(intake.files)) };
  const got = new Map<string, { image: RemoteImage; pick: string; picture: Omit<Picture, 'bytes'> }>(); let done = 0;
  try {
    await spread(list, async (x) => {
      o.signal?.throwIfAborted(); let last: FetchError | null = null;
      // Another size of the same picture is better than none.
      for (const address of x.candidates.slice(0, 3)) try {
        const { bytes, ...picture } = await fetchPicture(address, { budget, ...(o.signal ? { signal: o.signal } : {}), ...(o.network ? { network: o.network } : {}) });
        const pick = addressKey(address); const rel = `${REMOTE_DIR}/${folder(x.host)}/${pick.slice(0, 10)}/${fileName(x.name)}.${picture.type}`; const to = path.join(staged, ...rel.split('/'));
        await fs.mkdir(path.dirname(to), { recursive: true }); await fs.writeFile(to, bytes, { mode: 0o600 }); got.set(rel, { image: x, pick, picture }); last = null; break;
      } catch (e) { o.signal?.throwIfAborted(); last = e instanceof FetchError ? e : new FetchError('The picture could not be saved on this computer', true); }
      if (last) say(x, { reason: last.message, again: last.again });
      o.onProgress?.('download', ++done, list.length);
    });
    o.signal?.throwIfAborted(); if (!got.size) return { intake, results: [...results.values()] };
    // The same scan and content checks as for files that the owner adds.
    let refused: string | null = null; let checked: IntakeResult | null = null;
    try { checked = await inspectSource(intake.id, staged, path.join(o.workDir, 'quarantine'), [], { pictures: true, ...(o.signal ? { signal: o.signal } : {}), ...(o.onProgress ? { onProgress: o.onProgress } : {}) }); }
    catch (e) { o.signal?.throwIfAborted(); refused = (e as { code?: string }).code === 'malware' ? `${(e as Error).message.replace(/ The import was stopped\.$/, '')} None of these pictures were added.` : 'The pictures could not be checked, so none were added'; }
    if (checked?.scan.status !== 'clean' && intake.scan.status === 'clean') refused ??= 'The malware scan did not run, so none of the pictures were added';
    if (refused || !checked) { for (const g of got.values()) say(g.image, { reason: refused, again: true }); return { intake, results: [...results.values()] }; }
    const added: SourceFile[] = [];
    for (const [rel, g] of got) {
      const f = checked.files.find((y) => y.path === rel); if (!f) { say(g.image, { reason: checked.quarantined.find((q) => q.path === rel)?.reason ?? 'The picture did not pass the checks' }); continue; }
      const to = path.join(o.sourceDir, ...rel.split('/')); await fs.mkdir(path.dirname(to), { recursive: true }); await fs.copyFile(path.join(staged, ...rel.split('/')), to);
      for (const c of g.image.candidates) map[addressKey(c)] = { file: rel, width: g.picture.width, height: g.picture.height, pick: g.pick };
      added.push(f); say(g.image, { ok: true, bytes: f.bytes });
    }
    if (!added.length) return { intake, results: [...results.values()] };
    const text = writeRemoteMap(map); await fs.writeFile(`${mapFile}.tmp`, text); await fs.rename(`${mapFile}.tmp`, mapFile);
    added.push({ path: REMOTE_MAP, kind: 'data', bytes: Buffer.byteLength(text), sha256: sha256(text), mime: 'application/json' });
    return { intake: extend(intake, added, checked), results: [...results.values()] };
  } finally { await wipe(); }
}

/** Adds checked files to an import record. The scan result is only as good as the weaker of the two. */
function extend(a: IntakeResult, added: SourceFile[], b: IntakeResult): IntakeResult {
  const now = new Set(added.map((f) => f.path)); const files = [...a.files.filter((f) => !now.has(f.path)), ...added].sort((x, y) => (x.path < y.path ? -1 : 1));
  const scan = { ...(a.scan.status === 'clean' ? b.scan : a.scan), scannedAt: b.scan.scannedAt, coverage: { files: a.scan.coverage.files + b.scan.coverage.files, bytes: a.scan.coverage.bytes + b.scan.coverage.bytes } };
  return { ...a, files, scan, inputHash: sha256(files.map((f) => `${f.path}:${f.sha256}`).join('\n')) };
}

/** Keeps earlier copies when a complete new version of the site is imported. */
export async function keepCopies(from: string, files: SourceFile[], to: string): Promise<void> {
  const known = new Set(files.map((f) => f.path)); if (!known.has(REMOTE_MAP)) return;
  const map = readRemoteMap(await fs.readFile(path.join(from, ...REMOTE_MAP.split('/')), 'utf8'), known);
  for (const rel of new Set([REMOTE_MAP, ...Object.values(map).map((c) => c.file)])) { const out = path.join(to, ...rel.split('/')); await fs.mkdir(path.dirname(out), { recursive: true }); await fs.copyFile(path.join(from, ...rel.split('/')), out, fs.constants.COPYFILE_EXCL).catch((e: NodeJS.ErrnoException) => { if (e.code !== 'EEXIST') throw e; }); }
}

/** For the command line. Without `approved` nothing is fetched, and the pictures are only counted. */
export async function remoteFromFlag(approved: boolean, sourceDir: string, workDir: string, intake: IntakeResult, settings: ProjectSettings): Promise<IntakeResult> {
  const images = loadSite(sourceDir, intake.files, settings).remote.filter((x) => !x.file); if (!images.length) return intake;
  if (!approved) { console.log(`${images.length} pictures are on other sites and were not downloaded. Add ${REMOTE_FLAG} to copy them, if you have the right to use them.`); return intake; }
  const r = await downloadRemote({ sourceDir, workDir, intake, images }); const ok = r.results.filter((x) => x.ok);
  console.log(`Downloaded ${ok.length} of ${images.length} pictures from other sites, ${(ok.reduce((n, x) => n + x.bytes, 0) / 1024).toFixed(0)} KB`);
  for (const x of r.results) if (!x.ok) console.log(`check: ${x.host} ${x.name}: ${x.reason}`);
  return r.intake;
}
export const REMOTE_FLAG = '--download-pictures';
