/** Bounded image worker: normalises, converts to WebP when it helps and proves the result decodes. */
import fs from 'node:fs/promises';
import path from 'node:path';
import os from 'node:os';
import { createHash } from 'node:crypto';
import sharp, { type WebpOptions } from 'sharp';
import type { AssetRef, Finding } from '../../contracts/types.ts';
import { readSource } from '../intake/intake.ts';
import { LIMITS } from '../intake/limits.ts';
import type { Site } from '../model/site.ts';
import { CACHE_DIR } from '../../paths.ts';
import { fresh, pruneCache } from '../cache.ts';
import { layoutWidths } from './layout.ts';
import { flatness, smoothness, LIMIT, likeness, looksSame, luma, type Likeness, type Pixels } from './quality.ts';
import { sanitizeSvg, svgSize } from './svg.ts';

export interface ImageRecord {
  key: string; source: string; output: string; from: string; to: string; width: number; height: number; bytesBefore: number; bytesAfter: number; psnr: number | null; quality: number | 'lossless' | null; note: string;
}
export interface ImageOptions { quality: number; lossless: boolean; maxWidth: number; signal?: AbortSignal; onProgress?: (done: number, total: number) => void }

sharp.concurrency(1);
// The file cache would keep images open, which stops Windows from replacing or deleting them.
sharp.cache(false);

/** Runs a few at a time. After a failure nothing new is started. */
export async function pool<T, R>(items: T[], limit: number, fn: (t: T) => Promise<R>): Promise<R[]> {
  const out: R[] = [];
  let i = 0;
  await Promise.all(Array.from({ length: Math.min(limit, items.length) }, async () => { while (i < items.length) { const k = i++; try { out[k] = await fn(items[k]!); } catch (e) { i = items.length; throw e; } } }));
  return out;
}

/** Fills natural sizes before mapping so image blocks can compare declared and real dimensions. */
export async function probeImages(site: Site): Promise<void> {
  await pool(site.files.filter((f) => (f.kind === 'image' || f.kind === 'svg') && !site.sizes.has(f.path)), 4, async (f) => {
    if (f.kind === 'svg') { site.sizes.set(f.path, svgSize(readSource(site.dir, f.path).toString('utf8'))); return; }
    const m = await sharp(readSource(site.dir, f.path), { limitInputPixels: LIMITS.pixels }).metadata().catch(() => null);
    if (m?.width && m.height) { const turn = (m.orientation ?? 1) >= 5; site.sizes.set(f.path, { width: turn ? m.height : m.width, height: turn ? m.width : m.height }); }
  });
  for (const a of site.assets.values()) if (!a.width) Object.assign(a, site.sizes.get(a.path));
}

const safeName = (p: string): string => path.posix.basename(p).replace(/\.[^.]+$/, '').toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'image';

type Made = { bytes: Buffer | null; over: Partial<ImageRecord> };
interface CompressOptions extends ImageOptions { target: number; copied: boolean }

const FLOOR = 45; const VERSION = 2; const SMOOTH = 95;
const CACHE = path.join(CACHE_DIR, 'images');

/** The same picture with the same settings gives the same result, so previews and releases share the work. */
async function compress(a: AssetRef, src: Buffer, from: string, o: CompressOptions): Promise<Made> {
  const key = createHash('sha256').update(JSON.stringify([VERSION, sharp.versions, a.sha256, from, Math.min(o.target, a.width ?? o.target), o.quality, o.lossless, o.copied])).digest('hex');
  const file = path.join(CACHE, `${key}.webp`); const info = path.join(CACHE, `${key}.json`);
  try {
    const over = JSON.parse(await fs.readFile(info, 'utf8')) as Partial<ImageRecord> & { kept?: boolean; size?: number }; await fresh(info);
    if (over.kept) return { bytes: null, over: {} };
    const bytes = await fs.readFile(file); await fresh(file); const { size, ...rest } = over; if (bytes.length === size) return { bytes, over: rest };
  } catch { /* not made before */ }
  const made = await encode(a, src, from, o);
  try {
    await fs.mkdir(CACHE, { recursive: true }); const write = async (to: string, data: Buffer | string): Promise<void> => { const tmp = `${to}.${process.pid}.${Math.random().toString(36).slice(2)}`; await fs.writeFile(tmp, data); await fs.rename(tmp, to).catch(() => fs.rm(tmp, { force: true })); };
    if (made.bytes) await write(file, made.bytes); await write(info, JSON.stringify(made.bytes ? { ...made.over, size: made.bytes.length } : { kept: true }));
  } catch { /* a full disk only costs time */ }
  return made;
}

interface Raw { data: Buffer; raw: { width: number; height: number; channels: 1 | 2 | 3 | 4 } }
const unpack = async (s: ReturnType<typeof sharp>): Promise<Raw> => { const { data, info } = await s.toColourspace('srgb').raw().toBuffer({ resolveWithObject: true }); return { data, raw: { width: info.width, height: info.height, channels: info.channels as 1 | 2 | 3 | 4 } }; };
/** A smaller RGB copy to compare. Both pictures are unpacked first, because decoders shrink in different ways. */
async function sample(p: Raw): Promise<Pixels> {
  const { width: w, height: h } = p.raw; const k = Math.min(1, Math.sqrt(1e6 / (w * h))); const width = Math.max(1, Math.round(w * k)); const height = Math.max(1, Math.round(h * k));
  const { data, info } = await sharp(p.data, { raw: p.raw }).flatten({ background: '#808080' }).resize(width, height, { fit: 'fill' }).toColourspace('srgb').raw().toBuffer({ resolveWithObject: true });
  if (info.channels === 3) return { data, width, height };
  const out = Buffer.alloc(width * height * 3); for (let i = 0, j = 0; j < out.length; i += info.channels, j += 3) out.fill(data[i]!, j, j + 3); return { data: out, width, height };
}

/** Finds the smallest WebP that still looks like the original. */
async function encode(a: AssetRef, src: Buffer, from: string, o: CompressOptions): Promise<Made> {
  const meta = await sharp(src, { animated: true, limitInputPixels: LIMITS.pixels }).metadata(); const width = a.width ?? 0;
  const clean = !meta.exif && !meta.xmp && !meta.iptc && (meta.orientation ?? 1) === 1 && width <= o.target;
  // A copy from another site always ends as WebP. Other pictures may stay as they are when that is smaller.
  const keepable = clean && (o.copied ? ['webp'] : ['webp', 'png', 'jpg', 'jpeg', 'gif', 'avif']).includes(from);
  if ((meta.pages ?? 1) > 1) {
    const p = sharp(src, { animated: true, limitInputPixels: LIMITS.pixels }); const b = await (width > o.target ? p.resize({ width: o.target }) : p).toColourspace('srgb').webp({ quality: o.quality, alphaQuality: 100, effort: 5, smartSubsample: true, mixed: true }).toBuffer();
    if (b.length >= src.length && keepable) return { bytes: null, over: {} };
    const i = await sharp(b, { animated: true }).metadata(); return { bytes: b, over: { width: i.width!, height: i.pageHeight ?? i.height!, quality: o.quality, note: `Animated, ${meta.pages} frames` } };
  }
  const upright = sharp(src, { limitInputPixels: LIMITS.pixels }).rotate(); const full = await unpack(width > o.target ? upright.resize({ width: o.target, withoutEnlargement: true }) : upright);
  const graphic = ['png', 'gif', 'bmp'].includes(from); const small = full.raw.width * full.raw.height < 400_000; const ref = await sample(full); const light = luma(ref);
  type Try = { b: Buffer; q: number | 'lossless'; l: Likeness; note?: string };
  const pack = async (w: WebpOptions): Promise<{ b: Buffer; l: Likeness }> => { o.signal?.throwIfAborted(); const b = await sharp(full.data, { raw: full.raw }).webp(w).toBuffer(); return { b, l: likeness(ref, await sample(await unpack(sharp(b))), light) }; };
  const lossy = async (q: number, effort = 6): Promise<Try> => ({ q, ...(await pack({ quality: q, alphaQuality: 100, effort, smartSubsample: true })) });
  const exact = async (): Promise<Try> => ({ q: 'lossless', note: 'Lossless', ...(await pack({ lossless: true, effort: 6 })) });
  let best: Try;
  if (o.lossless && graphic) best = await exact();
  // A gradient stays small at high quality and shows squares below it.
  else if (smoothness({ data: full.data, ...full.raw }) > 0.5) best = await lossy(SMOOTH);
  else {
    let q = o.quality;
    if (!o.lossless) {
      // Halves the range each time. Large pictures use a quicker setting while searching and the thorough one at the end.
      let low = Math.min(FLOOR, o.quality); let high = o.quality; const effort = small ? 6 : 3; let first = true;
      while (high - low > 2) { const mid = first ? Math.round(low + (high - low) * 0.4) : Math.round((low + high) / 2); first = false; if (looksSame((await lossy(mid, effort)).l)) high = mid; else low = mid; }
      q = low <= FLOOR && high - low <= 2 ? low : high;
    }
    best = await lossy(q);
    for (; q < o.quality && !looksSame(best.l); best = await lossy(q)) q = Math.min(o.quality, q + 4);
    // Above the chosen quality only when the picture would be visibly damaged there.
    while (best.l.psnr < LIMIT.psnr && q < 98 && !(keepable && best.b.length >= src.length)) { q = Math.min(98, q + 5); best = await lossy(q); }
    if (!['jpg', 'jpeg'].includes(from) && (small || flatness({ data: full.data, ...full.raw }) > 0.3)) {
      const near = await pack({ nearLossless: true, quality: 40, effort: 6 }); if (near.b.length <= best.b.length && looksSame(near.l)) best = { q: 40, note: 'Nearly lossless', ...near };
      const l = await exact(); if (l.b.length <= best.b.length) best = l;
    }
  }
  if (best.b.length >= src.length && keepable) return { bytes: null, over: {} };
  return { bytes: best.b, over: { width: full.raw.width, height: full.raw.height, psnr: Math.round(best.l.psnr * 10) / 10, quality: best.q, note: best.note ?? '' } };
}

/** Writes every used image, icon and SVG to `outDir`, returning the record used by the manifest and reports. */
export async function processImages(site: Site, outDir: string, o: ImageOptions): Promise<{ records: ImageRecord[]; findings: Finding[] }> {
  await fs.mkdir(outDir, { recursive: true });
  const findings: Finding[] = [];
  const names = new Set<string>();
  const unique = (base: string, ext: string): string => { let n = `${base}.${ext}`; for (let i = 2; names.has(n); i++) n = `${base}-${i}.${ext}`; names.add(n); return n; };
  await probeImages(site);
  const list = [...site.assets.values()].filter((a) => a.kind === 'image' || a.kind === 'svg').sort((a, b) => a.path.localeCompare(b.path));
  const named = new Map(list.map((a) => [a.key, unique(safeName(a.path), a.kind === 'svg' ? 'svg' : a.path.toLowerCase().endsWith('.ico') ? 'ico' : 'webp')]));
  const widths = layoutWidths(site); const copied = new Set(site.remote.map((x) => x.file)); let done = 0; void pruneCache(CACHE);
  const one = async (a: AssetRef): Promise<ImageRecord> => {
    o.signal?.throwIfAborted();
    const src = readSource(site.dir, a.path);
    let name = named.get(a.key)!;
    const from = a.path.slice(a.path.lastIndexOf('.') + 1).toLowerCase();
    const rec = (over: Partial<ImageRecord>, bytes: Buffer): ImageRecord => ({ key: a.key, source: a.path, output: name, from, to: name.slice(name.lastIndexOf('.') + 1), width: a.width ?? 0, height: a.height ?? 0, bytesBefore: src.length, bytesAfter: bytes.length, psnr: null, quality: null, note: '', ...over });
    let out: Buffer; let r: ImageRecord;
    if (a.kind === 'svg') {
      const s = sanitizeSvg(src.toString('utf8'));
      if (s.removed) findings.push({ id: `svg:${a.path}`, severity: 'warning', code: 'svg_active', file: a.path, message: 'Active content was removed from an SVG', fix: 'Compare the drawing in the preview.' });
      out = Buffer.from(s.svg); r = rec({ note: 'Vector kept' }, out);
    } else if (from === 'ico') { out = src; r = rec({ note: 'Icon kept' }, out); }
    else {
      const best = await compress(a, src, from, { ...o, target: Math.min(o.maxWidth, Math.ceil((widths.get(a.key) ?? Infinity) * 2)), copied: copied.has(a.path) });
      if (best.bytes) { out = best.bytes; r = rec(best.over, out); }
      else { out = src; names.delete(name); name = unique(safeName(a.path), from === 'jpeg' ? 'jpg' : from); r = rec({ note: 'Original is smaller' }, out); }
    }
    await fs.writeFile(path.join(outDir, name), out);
    a.output = `assets/images/${name}`;
    if (r.width) { a.width = r.width; a.height = r.height; }
    o.onProgress?.(++done, list.length);
    return r;
  };
  const records = await pool(list, Math.max(2, Math.min(6, os.availableParallelism() >> 1)), one);
  return { records, findings };
}
