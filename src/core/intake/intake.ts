/** Turns an upload into a verified, scanned source directory plus an inventory. */
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { createHash } from 'node:crypto';
import sharp from 'sharp';
import { CONTRACT_VERSION, type Finding, type IntakeResult, type QuarantinedFile, type SourceFile } from '../../contracts/types.ts';
import { IntakeError, isIgnored, safeRelativePath } from './archive.ts';
import { LIMITS } from './limits.ts';
import { scanDirectory } from './scan.ts';
import { classify, verifyContent } from './sniff.ts';

/** `pictures` accepts a folder without pages, because the pages are still to be made from its pictures. */
export interface IntakeOptions { pictures?: boolean; signal?: AbortSignal; onProgress?: (stage: string, done: number, total: number) => void }

export const sha256 = (b: Buffer | string): string => createHash('sha256').update(b).digest('hex');

/** Copies a local folder into the job, applying the same path rules as an archive. */
export async function copyFolder(src: string, dest: string): Promise<{ files: string[]; skipped: QuarantinedFile[] }> {
  const files: string[] = [];
  const skipped: QuarantinedFile[] = [];
  const seen = new Set<string>();
  let total = 0;
  for (const e of await fsp.readdir(src, { withFileTypes: true, recursive: true })) {
    const full = path.join(e.parentPath, e.name);
    const rel = path.relative(src, full).split(path.sep).join('/');
    if (e.isSymbolicLink()) throw new IntakeError('zip_symlink', `The folder contains a symbolic link: ${rel}`);
    if (!e.isFile() || isIgnored(rel)) continue;
    const clean = safeRelativePath(rel);
    if (seen.has(clean.toLowerCase())) throw new IntakeError('zip_collision', `Two files use the same path: ${clean}`);
    seen.add(clean.toLowerCase());
    const c = classify(clean);
    if (!c.ok) { skipped.push({ path: clean, reason: c.reason }); continue; }
    const size = (await fsp.stat(full)).size;
    total += size;
    if (size > LIMITS.fileBytes) throw new IntakeError('file_size', `${clean} is larger than ${LIMITS.fileBytes / 1048576} MB`);
    if (files.length >= LIMITS.files || total > LIMITS.totalBytes) throw new IntakeError('zip_size', 'The folder is larger than the import limit');
    const out = path.join(dest, ...clean.split('/'));
    await fsp.mkdir(path.dirname(out), { recursive: true });
    await fsp.copyFile(full, out);
    files.push(clean);
  }
  return { files, skipped };
}

/** Wraps a pasted fragment in a document so the parser sees a complete page. */
export function wrapFragment(html: string): string {
  return /<html[\s>]|<!doctype/i.test(html) ? html : `<!doctype html>\n<html lang="en">\n<head><meta charset="utf-8"><title>Pasted page</title></head>\n<body>\n${html}\n</body>\n</html>\n`;
}

/** Verifies content, quarantines mismatches, scans and inventories a source directory in place. */
export async function inspectSource(id: string, sourceDir: string, quarantineDir: string, preSkipped: QuarantinedFile[], o: IntakeOptions = {}): Promise<IntakeResult> {
  o.onProgress?.('scan', 0, 1);
  const scan = await scanDirectory(sourceDir, o.signal);
  const findings: Finding[] = [];
  const quarantined: QuarantinedFile[] = [...preSkipped];
  if (scan.status === 'infected') throw new IntakeError('malware', `The malware scan found: ${scan.threats.join(', ')}. The import was stopped.`);
  if (scan.status === 'unverified') findings.push({ id: 'scan', severity: 'error', code: 'scan_missing', message: `Malware scan is unverified. ${scan.error ?? ''}`.trim(), fix: 'Turn on Microsoft Defender or install ClamAV, then import again. Release stays blocked until the scan passes.' });
  const all = (await fsp.readdir(sourceDir, { withFileTypes: true, recursive: true })).filter((e) => e.isFile()).map((e) => path.relative(sourceDir, path.join(e.parentPath, e.name)).split(path.sep).join('/')).sort();
  const files: SourceFile[] = [];
  let done = 0;
  for (const rel of all) {
    o.signal?.throwIfAborted();
    const full = path.join(sourceDir, ...rel.split('/'));
    const bytes = await fsp.readFile(full);
    let reason = verifyContent(rel, bytes);
    const c = classify(rel);
    if (!reason && c.ok) {
      if (['html', 'css', 'js'].includes(c.rule.kind) && bytes.length > LIMITS.textBytes) reason = 'The text file is larger than 8 MB';
      if (c.rule.kind === 'image' && !rel.endsWith('.ico')) {
        try {
          const m = await sharp(bytes, { limitInputPixels: LIMITS.pixels, animated: true }).metadata();
          if (!m.width || !m.height) reason = 'The image has no readable dimensions';
        } catch (e) { reason = `The image could not be decoded (${(e as Error).message.split('\n')[0]})`; }
      }
    }
    if (reason || !c.ok) {
      const q = path.join(quarantineDir, `${sha256(rel).slice(0, 16)}.bin`);
      await fsp.mkdir(quarantineDir, { recursive: true });
      await fsp.rename(full, q);
      quarantined.push({ path: rel, reason: reason ?? 'Unsupported', sha256: sha256(bytes) });
    } else files.push({ path: rel, kind: c.rule.kind, bytes: bytes.length, sha256: sha256(bytes), mime: c.rule.mime });
    o.onProgress?.('verify', ++done, all.length);
  }
  for (const q of quarantined) findings.push({ id: `q:${q.path}`, severity: /PHP|Server code/.test(q.reason) ? 'error' : 'warning', code: 'quarantined', file: q.path, message: `${q.path} was set aside. ${q.reason}.`, fix: 'Replace the file or confirm that the site does not need it.' });
  if (!o.pictures && !files.some((f) => f.kind === 'html')) throw new IntakeError('no_html', 'No HTML page was found. Add at least one .html file, or import pictures of the pages.');
  return { version: CONTRACT_VERSION, id, inputHash: sha256(files.map((f) => `${f.path}:${f.sha256}`).join('\n')), files, quarantined, findings, scan };
}

export const readSource = (dir: string, rel: string): Buffer => fs.readFileSync(path.join(dir, ...rel.split('/')));
