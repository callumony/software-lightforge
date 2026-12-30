/** Projects on disk. Every write is atomic, and every change can be undone. */
import { randomBytes } from 'node:crypto';
import fs from 'node:fs/promises';
import path from 'node:path';
import type { IntakeResult, Override, ProjectSettings } from '../contracts/types.ts';
import { defaultSettings } from '../core/build.ts';
import { pool } from '../core/images/optimize.ts';
import { extractZip } from '../core/intake/archive.ts';
import { isPalette } from '../core/styles/palette.ts';
import { PROJECTS_DIR } from '../paths.ts';
import type { Exception } from '../release/gate.ts';
import { zipDir } from '../release/package.ts';

export const PROJECT_VERSION = 1;
/** The part of a project that the owner edits. Undo, snapshots and reimport all work on this. */
export interface Doc { settings: ProjectSettings; overrides: Record<string, Override>; exceptions: Exception[] }
export interface Project { version: number; id: string; createdAt: string; updatedAt: string; rev: number; doc: Doc; intake: IntakeResult | null; built: { rev: number; at: string } | null; released: { rev: number; at: string; ready: boolean } | null }
export interface Snapshot { id: string; name: string; at: string; automatic: boolean }
interface History { past: { label: string; doc: Doc }[]; future: { label: string; doc: Doc }[] }

export class ApiError extends Error { status: number; code: string; constructor(status: number, code: string, message: string) { super(message); this.status = status; this.code = code; } }
const ID = /^[a-z0-9]{12}$/;
export const projectDir = (id: string): string => { if (!ID.test(id)) throw new ApiError(404, 'not_found', 'That project does not exist'); return path.join(PROJECTS_DIR, id); };

export async function writeAtomic(file: string, data: string | Buffer): Promise<void> {
  await fs.mkdir(path.dirname(file), { recursive: true });
  const tmp = `${file}.${randomBytes(4).toString('hex')}.tmp`;
  await fs.writeFile(tmp, data);
  // Windows refuses a rename for a moment while a virus scanner holds the old file.
  for (let i = 0; ; i++) try { await fs.rename(tmp, file); return; } catch (e) { if (i > 8) { await fs.rm(tmp, { force: true }); throw e; } await new Promise((r) => { setTimeout(r, 25 * (i + 1)); }); }
}
const readJson = async <T>(file: string, fallback: T): Promise<T> => { try { return JSON.parse(await fs.readFile(file, 'utf8')) as T; } catch (e) { if ((e as NodeJS.ErrnoException).code === 'ENOENT') return fallback; throw e; } };

/** Runs changes to one project one after another. */
const queues = new Map<string, Promise<unknown>>();
export function locked<T>(id: string, fn: () => Promise<T>): Promise<T> {
  const next = (queues.get(id) ?? Promise.resolve()).catch(() => undefined).then(fn);
  queues.set(id, next); void next.catch(() => undefined).finally(() => { if (queues.get(id) === next) queues.delete(id); });
  return next;
}

const file = (id: string, n: string): string => path.join(projectDir(id), n);
export async function load(id: string): Promise<Project> {
  const p = await readJson<Project | null>(file(id, 'project.json'), null);
  if (!p) throw new ApiError(404, 'not_found', 'That project does not exist');
  if (p.version > PROJECT_VERSION) throw new ApiError(409, 'newer', 'This project was saved by a newer version of Liteforge');
  // Settings that were added since the project was saved start with their default.
  p.doc.settings = { ...defaultSettings(p.doc.settings.name), ...p.doc.settings };
  return p;
}
const store = async (p: Project): Promise<Project> => { p.updatedAt = new Date().toISOString(); await writeAtomic(file(p.id, 'project.json'), JSON.stringify(p)); return p; };
export const patch = (id: string, fn: (p: Project) => void): Promise<Project> => locked(id, async () => { const p = await load(id); fn(p); return store(p); });

export async function list(): Promise<{ id: string; name: string; updatedAt: string; pages: number; ready: boolean; imported: boolean }[]> {
  const out: Awaited<ReturnType<typeof list>> = [];
  await pool((await fs.readdir(PROJECTS_DIR).catch(() => [] as string[])).filter((d) => ID.test(d)), 8, async (d) => { const p = await load(d).catch(() => null); if (p) out.push({ id: p.id, name: p.doc.settings.name, updatedAt: p.updatedAt, pages: p.intake?.files.filter((f) => f.kind === 'html').length ?? 0, ready: Boolean(p.released?.ready && p.released.rev === p.rev), imported: Boolean(p.intake) }); });
  return out.sort((a, b) => b.updatedAt.localeCompare(a.updatedAt));
}
export async function create(name: string): Promise<Project> {
  const id = randomBytes(6).toString('hex'); const now = new Date().toISOString();
  return store({ version: PROJECT_VERSION, id, createdAt: now, updatedAt: now, rev: 1, doc: { settings: defaultSettings(name), overrides: {}, exceptions: [] }, intake: null, built: null, released: null });
}
export const remove = (id: string): Promise<void> => locked(id, async () => { await load(id); await fs.rm(projectDir(id), { recursive: true, force: true, maxRetries: 8, retryDelay: 150 }); });

const history = (id: string): Promise<History> => readJson<History>(file(id, 'history.json'), { past: [], future: [] });
/** Saves an edit. `rev` must be the version the edit was made on, so two tabs cannot overwrite each other. */
export const edit = (id: string, rev: number, label: string, fn: (d: Doc) => void): Promise<Project> => locked(id, async () => {
  const p = await load(id);
  if (p.rev !== rev) throw new ApiError(409, 'stale', 'This project was changed in another tab. It has been reloaded.');
  const h = await history(id); const before = structuredClone(p.doc);
  fn(p.doc);
  if (JSON.stringify(before) === JSON.stringify(p.doc)) return p;
  const last = h.past.at(-1);
  // Typing in one field makes one undo step, not one per letter.
  if (!(last?.label === label && label.startsWith('type:') && !h.future.length)) h.past.push({ label, doc: before });
  h.past = h.past.slice(-100); h.future = [];
  p.rev++; await writeAtomic(file(id, 'history.json'), JSON.stringify(h)); return store(p);
});
export const travel = (id: string, back: boolean): Promise<Project> => locked(id, async () => {
  const p = await load(id); const h = await history(id); const from = back ? h.past : h.future; const to = back ? h.future : h.past; const e = from.pop();
  if (!e) throw new ApiError(409, 'nothing', back ? 'There is nothing to undo' : 'There is nothing to redo');
  to.push({ label: e.label, doc: p.doc }); p.doc = e.doc; p.rev++; await writeAtomic(file(id, 'history.json'), JSON.stringify(h)); return store(p);
});
export const depth = async (id: string): Promise<{ undo: number; redo: number }> => { const h = await history(id); return { undo: h.past.length, redo: h.future.length }; };

const AUTOMATIC = 20;
const snapDir = (id: string): string => file(id, 'snapshots');
export async function snapshot(id: string, name: string, automatic = false): Promise<Snapshot> {
  return locked(id, async () => { const p = await load(id); const s: Snapshot = { id: randomBytes(5).toString('hex'), name: name.slice(0, 80) || 'Snapshot', at: new Date().toISOString(), automatic }; await writeAtomic(path.join(snapDir(id), `${s.id}.json`), JSON.stringify({ ...s, doc: p.doc }));
    // Copies the app makes by itself are limited. Yours are kept until you delete them.
    if (automatic) for (const old of (await snapshots(id)).filter((x) => x.automatic).slice(AUTOMATIC)) await removeSnapshot(id, old.id);
    return s; });
}
export async function snapshots(id: string): Promise<Snapshot[]> {
  const out: Snapshot[] = []; for (const f of await fs.readdir(snapDir(id)).catch(() => [] as string[])) if (f.endsWith('.json')) { const s = await readJson<Snapshot | null>(path.join(snapDir(id), f), null); if (s) out.push({ id: s.id, name: s.name, at: s.at, automatic: s.automatic }); }
  return out.sort((a, b) => b.at.localeCompare(a.at));
}
const snapFile = (id: string, sid: string): string => { if (!/^[a-f0-9]{10}$/.test(sid)) throw new ApiError(404, 'not_found', 'That snapshot does not exist'); return path.join(snapDir(id), `${sid}.json`); };
export async function restore(id: string, rev: number, sid: string): Promise<Project> {
  const s = await readJson<(Snapshot & { doc: Doc }) | null>(snapFile(id, sid), null); if (!s) throw new ApiError(404, 'not_found', 'That snapshot does not exist');
  return edit(id, rev, `Restore ${s.name}`, (d) => { Object.assign(d, structuredClone(s.doc)); });
}
export const removeSnapshot = (id: string, sid: string): Promise<void> => fs.rm(snapFile(id, sid), { force: true });

/** A portable copy: decisions, snapshots and source files. Builds and logs are left out. */
export async function exportProject(id: string): Promise<string> {
  const p = await load(id); const dir = file(id, 'export'); await fs.rm(dir, { recursive: true, force: true }); await fs.mkdir(path.join(dir, 'data'), { recursive: true });
  await fs.writeFile(path.join(dir, 'data', 'liteforge-project.json'), JSON.stringify({ version: PROJECT_VERSION, doc: p.doc }, null, 1));
  for (const n of ['source', 'snapshots']) await fs.cp(file(id, n), path.join(dir, 'data', n), { recursive: true }).catch(() => undefined);
  const out = path.join(dir, `${p.doc.settings.slug}-project.zip`); await zipDir(path.join(dir, 'data'), out, ''); await fs.rm(path.join(dir, 'data'), { recursive: true, force: true }); return out;
}
/** Reads a project copy as untrusted input. Source files go through the normal import afterwards. */
export async function importProject(zip: string): Promise<{ project: Project; source: string }> {
  const p = await create('Imported project'); const tmp = file(p.id, 'incoming');
  try {
    await extractZip(zip, tmp);
    const raw = JSON.parse(await fs.readFile(path.join(tmp, 'liteforge-project.json'), 'utf8')) as { version: number; doc: Doc };
    if (raw.version > PROJECT_VERSION) throw new ApiError(409, 'newer', 'This project was saved by a newer version of Liteforge');
    const base = defaultSettings(String(raw.doc.settings.name).slice(0, 80)); const s = raw.doc.settings as unknown as Record<string, unknown>;
    for (const k of Object.keys(base) as (keyof ProjectSettings)[]) if (k in s && (base[k] === null || typeof s[k] === typeof base[k])) (base as unknown as Record<string, unknown>)[k] = s[k];
    if (!isPalette(base.palette)) base.palette = null;
    // Whoever made the copy cannot allow downloads on this computer.
    base.remoteImages = false;
    // Plugin files are paths on another computer, so they have to be chosen again.
    base.plugins = base.plugins.filter((x) => x.source === 'wordpress.org');
    await patch(p.id, (x) => { x.doc = { settings: base, overrides: raw.doc.overrides ?? {}, exceptions: raw.doc.exceptions ?? [] }; });
    return { project: await load(p.id), source: path.join(tmp, 'source') };
  } catch (e) { await remove(p.id); throw e instanceof SyntaxError || (e as NodeJS.ErrnoException).code === 'ENOENT' ? new ApiError(400, 'not_a_project', 'This ZIP is not a Liteforge project') : e; }
}
