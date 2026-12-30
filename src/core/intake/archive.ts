/** Streams a ZIP into an isolated directory. Every entry is judged before a byte is written. */
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { Transform } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import yauzl, { type Entry, type ZipFile } from 'yauzl';
import type { QuarantinedFile } from '../../contracts/types.ts';
import { LIMITS } from './limits.ts';
import { classify } from './sniff.ts';

export class IntakeError extends Error {
  code: string;
  constructor(code: string, message: string) { super(message); this.code = code; }
}

/** Normalises an untrusted relative path or throws. */
export function safeRelativePath(raw: string): string {
  if (raw.includes('\0')) throw new IntakeError('path_null', 'A file name contains a null byte');
  if (raw.includes('\\')) throw new IntakeError('path_backslash', `Unsafe path separator in ${JSON.stringify(raw.slice(0, 80))}`);
  if (/^([a-z]:|\/)/i.test(raw)) throw new IntakeError('path_absolute', `Absolute path in ${JSON.stringify(raw.slice(0, 80))}`);
  const parts = raw.split('/').filter((p) => p !== '' && p !== '.');
  if (parts.includes('..')) throw new IntakeError('path_traversal', `Path leaves the project folder: ${JSON.stringify(raw.slice(0, 80))}`);
  if (parts.length > LIMITS.depth) throw new IntakeError('path_depth', 'Folders are nested too deeply');
  for (const p of parts) {
    // Windows treats these specially even on a different file system.
    if (/[<>:"|?*\u0000-\u001f]/.test(p) || /[. ]$/.test(p) || /^(con|prn|aux|nul|com\d|lpt\d)(\.|$)/i.test(p)) throw new IntakeError('path_invalid', `Unsupported file name: ${JSON.stringify(p.slice(0, 80))}`);
  }
  const clean = parts.join('/').normalize('NFC');
  if (clean.length > LIMITS.pathLength) throw new IntakeError('path_length', 'A file path is too long');
  return clean;
}

const IGNORED = /(^|\/)(__MACOSX|\.git|\.svn|node_modules|\.DS_Store|Thumbs\.db|desktop\.ini|\.idea|\.vscode)(\/|$)/i;
export const isIgnored = (p: string): boolean => IGNORED.test(p);

export interface ExtractResult { files: string[]; skipped: QuarantinedFile[] }

export async function extractZip(zipPath: string, dest: string, signal?: AbortSignal, onProgress?: (done: number, total: number) => void): Promise<ExtractResult> {
  const zip = await new Promise<ZipFile>((res, rej) => yauzl.open(zipPath, { lazyEntries: true, autoClose: false, validateEntrySizes: true, strictFileNames: true }, (e, z) => (e ? rej(new IntakeError('zip_invalid', `The ZIP could not be read: ${e.message}`)) : res(z))));
  try {
    if (zip.entryCount > LIMITS.files) throw new IntakeError('zip_count', `The ZIP has ${zip.entryCount} entries. The limit is ${LIMITS.files}.`);
    const entries: { entry: Entry; rel: string }[] = [];
    const skipped: QuarantinedFile[] = [];
    const seen = new Map<string, string>();
    let total = 0;
    // First pass: reject the archive as a whole before extracting anything.
    await new Promise<void>((res, rej) => {
      zip.on('error', (e: Error) => rej(new IntakeError(/relative path|absolute path|invalid characters/.test(e.message) ? 'path_traversal' : 'zip_invalid', `Unsafe or damaged ZIP: ${e.message}`)));
      zip.on('end', () => res());
      zip.on('entry', (entry: Entry) => {
        try {
          const mode = entry.externalFileAttributes >>> 16;
          if ((mode & 0o170000) === 0o120000) throw new IntakeError('zip_symlink', `The ZIP contains a symbolic link: ${entry.fileName}`);
          if (entry.generalPurposeBitFlag & 1) throw new IntakeError('zip_encrypted', 'Password-protected ZIPs are not supported');
          if (!entry.fileName.endsWith('/')) {
            const rel = safeRelativePath(entry.fileName);
            const lower = rel.toLowerCase();
            if (seen.has(lower)) throw new IntakeError('zip_collision', `Two entries use the same path: ${rel}`);
            seen.set(lower, rel);
            total += entry.uncompressedSize;
            if (entry.uncompressedSize > LIMITS.fileBytes) throw new IntakeError('file_size', `${rel} is larger than ${LIMITS.fileBytes / 1048576} MB`);
            if (total > LIMITS.totalBytes) throw new IntakeError('zip_size', `The ZIP expands to more than ${LIMITS.totalBytes / 1048576} MB`);
            if (entry.uncompressedSize > 1_000_000 && entry.uncompressedSize / Math.max(1, entry.compressedSize) > LIMITS.ratio) throw new IntakeError('zip_ratio', `${rel} has a suspicious compression ratio`);
            if (!isIgnored(rel)) {
              const c = classify(rel);
              if (c.ok) entries.push({ entry, rel });
              else skipped.push({ path: rel, reason: c.reason });
            }
          }
          zip.readEntry();
        } catch (e) { rej(e as Error); }
      });
      zip.readEntry();
    });
    for (const lower of seen.keys()) for (let i = lower.indexOf('/'); i > 0; i = lower.indexOf('/', i + 1)) if (seen.has(lower.slice(0, i))) throw new IntakeError('zip_collision', `A file and a folder share a path: ${lower.slice(0, i)}`);
    let written = 0;
    const files: string[] = [];
    for (const { entry, rel } of entries) {
      signal?.throwIfAborted();
      const out = path.join(dest, ...rel.split('/'));
      if (!path.resolve(out).startsWith(path.resolve(dest) + path.sep)) throw new IntakeError('path_traversal', 'Path leaves the project folder');
      await fsp.mkdir(path.dirname(out), { recursive: true });
      const stream = await new Promise<NodeJS.ReadableStream>((res, rej) => zip.openReadStream(entry, (e, s) => (e ? rej(e) : res(s))));
      const cap = new Transform({ transform(chunk: Buffer, _enc, cb) { written += chunk.length; cb(written > LIMITS.totalBytes ? new IntakeError('zip_size', 'The ZIP expands past the size limit') : null, chunk); } });
      await pipeline(stream, cap, fs.createWriteStream(out, { flags: 'wx', mode: 0o600 }), { signal });
      files.push(rel);
      onProgress?.(files.length, entries.length);
    }
    return { files, skipped };
  } finally { zip.close(); }
}
