/** Upkeep of the caches on disk. What was not used for a while is removed. */
import fs from 'node:fs/promises';
import path from 'node:path';

const KEEP_DAYS = 45;

/** Marks a file as used just now. */
export const fresh = (file: string): Promise<void> => { const now = new Date(); return fs.utimes(file, now, now).catch(() => undefined); };

const done = new Set<string>();
/** Runs once for each folder while the app is open. */
export async function pruneCache(dir: string): Promise<void> {
  if (done.has(dir)) return; done.add(dir); const old = Date.now() - KEEP_DAYS * 864e5;
  for (const f of await fs.readdir(dir).catch(() => [] as string[])) { const p = path.join(dir, f); const s = await fs.stat(p).catch(() => null); if (s?.isFile() && s.mtimeMs < old) await fs.rm(p, { force: true }).catch(() => undefined); }
}
