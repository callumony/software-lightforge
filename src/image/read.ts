/** Reads text from parts of a picture. The recognition runs on this computer and downloads nothing. */
import { createRequire } from 'node:module';
import fs from 'node:fs/promises';
import { availableParallelism } from 'node:os';
import path from 'node:path';
import sharp from 'sharp';
import { CACHE_DIR } from '../paths.ts';
import { bottom, mode, near, px, type Block, type Box, type Raster, type Rgb } from './segment.ts';

const require = createRequire(import.meta.url);
/** `from` and `to` are the edges of the word in the picture, to a part of a pixel. */
export interface Word { text: string; from: number; to: number; color?: Rgb }
export interface Line { text: string; box: Box; size: number; confidence: number; words: Word[] }
/** `sure` says that whole pixels of the letters have this color. Thin letters are paler than their color. */
export interface Words { lines: Line[]; color: Rgb; sure: boolean; bold: boolean; size: number; confidence: number; underline: boolean; ink: Ink }
/** How strongly each pixel around a text is covered by its letters, from 0 to 255, without any underline. */
export interface Ink { box: Box; data: Uint8Array }
interface OcrLine { text: string; confidence: number; words: { text: string; bbox: { x0: number; x1: number } }[]; bbox: { x0: number; y0: number; x1: number; y1: number }; baseline: { x0: number; y0: number; x1: number; y1: number } }
interface Worker { setParameters(p: Record<string, string>): Promise<unknown>; recognize(i: Buffer, o: object, out: Record<string, boolean>): Promise<{ data: { blocks: { paragraphs: { lines: OcrLine[] }[] }[] | null } }>; terminate(): Promise<unknown> }

export async function openReader(count = Math.min(3, Math.max(1, availableParallelism() >> 2))): Promise<{ read: (r: Raster, b: Block) => Promise<Words | null>; close: () => Promise<void> }> {
  const { createWorker } = require('tesseract.js') as { createWorker: (lang: string, oem: number, o: object) => Promise<Worker> };
  const data = path.join(path.dirname(require.resolve('@tesseract.js-data/eng/package.json')), '4.0.0_best_int'); const cache = path.join(CACHE_DIR, 'ocr'); await fs.mkdir(cache, { recursive: true });
  const free = await Promise.all(Array.from({ length: count }, () => createWorker('eng', 1, { langPath: data, cachePath: cache, gzip: true, workerBlobURL: false }))); const all = [...free]; const waiting: ((w: Worker) => void)[] = [];
  const take = (): Promise<Worker> => { const w = free.pop(); return w ? Promise.resolve(w) : new Promise((ok) => waiting.push(ok)); }; const give = (w: Worker): void => { const n = waiting.shift(); if (n) n(w); else free.push(w); };
  const read = async (r: Raster, b: Block): Promise<Words | null> => {
    const pad = 14; const { box } = b; const w = box.w + pad * 2; const h = box.h + pad * 2; const far = distance(b.bg, r, box); if (!far) return null;
    // Dark letters on white, whatever the design uses. Letters are drawn by how far they are from the background.
    const grey = Buffer.alloc(w * h, 255); for (let y = 0; y < box.h; y++) for (let x = 0; x < box.w; x++) grey[(y + pad) * w + x + pad] = 255 - Math.min(255, Math.round((delta(px(r, box.x + x, box.y + y), b.bg) / far.max) * 255));
    const dir = far.color.map((v, k) => v - b.bg[k]!); const len = dir.reduce((a, v) => a + v * v, 0) / 255; const cover = new Uint8Array(w * h);
    // Browsers draw light letters on a dark background with stronger edges. This takes that back, so that both kinds measure the same.
    const glow = light(far.color) > light(b.bg) ? 1.75 : 1; const haze = r.noisy ? 0.14 : 0; const lift = (v: number): number => Math.round(255 * Math.min(1, Math.max(0, (v / 255 - haze) / (1 - haze))) ** glow);
    const underline = strike(grey, w, h, pad, box); for (let y = 0; y < box.h; y++) for (let x = 0; x < box.w; x++) { const i = (y + pad) * w + x + pad; if (grey[i] === 255) continue; const p = px(r, box.x + x, box.y + y); cover[i] = lift(((p[0] - b.bg[0]) * dir[0]! + (p[1] - b.bg[1]) * dir[1]! + (p[2] - b.bg[2]) * dir[2]!) / len); } const first = box.h < 70 ? 3 : 2;
    let rows = 0; let gap = 9; let run = 0; for (let y = pad; y < pad + box.h; y++) { let full = false; for (let x = 0; x < w && !full; x++) full = grey[y * w + x]! < 190; if (full) { if (gap > 1) run = 0; if (++run === 7) rows++; gap = 0; } else gap++; }
    const attempt = async (scale: number): Promise<Line[]> => {
    const png = await sharp(grey, { raw: { width: w, height: h, channels: 1 } }).resize(w * scale, h * scale, { kernel: 'cubic' }).png({ compressionLevel: 1 }).toBuffer();
    const worker = await take(); let found: OcrLine[];
    try { await worker.setParameters({ tessedit_pageseg_mode: rows < 2 ? '7' : '6', user_defined_dpi: '200' }); const out = await worker.recognize(png, {}, { blocks: true, text: false }); found = (out.data.blocks ?? []).flatMap((x) => x.paragraphs).flatMap((p) => p.lines); } finally { give(worker); }
    const lines = found.map((l): Line => {
      const text = tidy(l.text); const q = { x: Math.round(l.bbox.x0 / scale) - pad + box.x, y: Math.round(l.bbox.y0 / scale) - pad + box.y, w: Math.round((l.bbox.x1 - l.bbox.x0) / scale), h: Math.round((l.bbox.y1 - l.bbox.y0) / scale) };
      // Capitals and tall letters are about 0.72 of the font size above the line, small ones about 0.52, and letters such as g reach 0.21 below it.
      const tall = /[A-Zbdfhklt0-9!?&]/.test(text); const low = /[gjpqy,;()@]/.test(text.replace(/[,;]/g, '')); const size = q.h / ((tall ? 0.73 : 0.52) + (low ? 0.21 : 0)); return { text, box: q, size, confidence: l.confidence, words: wordsOf(cover, w, h, q, l.words.map((x) => ({ text: tidy(x.text), from: x.bbox.x0 / scale, to: x.bbox.x1 / scale })), pad, box) };
    }).filter((l) => l.text && l.confidence > 20);
    // A dot or a part of a letter is sometimes reported a second time, as a line of its own.
    return lines.filter((l) => l.text.length > 2 || !lines.some((q) => q !== l && q.text.length > l.text.length + 3 && l.box.y + l.box.h / 2 > q.box.y && l.box.y + l.box.h / 2 < q.box.y + q.box.h)); };
    // Small or smeared letters are sometimes clearer at another size.
    const mean = (l: Line[]): number => (l.length ? l.reduce((a, x) => a + x.confidence, 0) / l.length : 0); let lines = await attempt(first); if (mean(lines) < 72) for (const s of [2, 4, 5].filter((x) => x !== first && w * x < 6000)) { const l = await attempt(s); if (mean(l) > mean(lines)) lines = l; if (mean(lines) > 85) break; }
    if (!lines.length) return null;
    for (const l of lines) for (const x of l.words) if (x.to - x.from > 6) { const own = distance(b.bg, r, { x: Math.floor(x.from), y: Math.max(box.y, l.box.y), w: Math.ceil(x.to - x.from), h: Math.min(l.box.h, bottom(box) - l.box.y) }); if (own) x.color = own.color; } const n = lines.reduce((a, l) => a + l.text.length, 0); const size = lines.reduce((a, l) => a + l.size * l.text.length, 0) / n;
    return { lines, color: far.color, sure: far.sure, bold: stroke(grey, w, h) / size > 0.112, size, confidence: lines.reduce((a, l) => a + l.confidence * l.text.length, 0) / n, underline: underline || Boolean(b.underline), ink: { box: { x: box.x - pad, y: box.y - pad, w, h }, data: cover } };
  };
  return { read, close: async () => { await Promise.all(all.map((w) => w.terminate())); } };
}
const light = (c: Rgb): number => c[0] * 0.3 + c[1] * 0.59 + c[2] * 0.11;
const delta = (a: Rgb, b: Rgb): number => Math.max(Math.abs(a[0] - b[0]), Math.abs(a[1] - b[1]), Math.abs(a[2] - b[2]));
const tidy = (s: string): string => s.trim().replace(/\s+/g, ' ').replace(/[‘’]/g, "'").replace(/[“”]/g, '"');
/** The color of the letters. Pixels with even neighbors have it exactly. Thin letters have none of those, and their edges can carry color fringes, so the average of all their pixels gives the shade and the darkest ones give the strength. */
export function distance(bg: Rgb, r: Raster, b: Box): { max: number; color: Rgb; sure: boolean } | null {
  const n = new Uint32Array(256); const sum = [0, 0, 0]; for (let y = b.y; y < bottom(b); y++) for (let x = b.x; x < b.x + b.w; x++) { const p = px(r, x, y); n[delta(p, bg)]!++; for (let k = 0; k < 3; k++) sum[k]! += p[k]! - bg[k]!; }
  let max = 255; let seen = 0; const want = Math.max(3, b.w * b.h * 0.004); while (max > 0 && (seen += n[max]!) < want) max--; if (max < 14) return null;
  const solid: Rgb[] = []; for (let y = b.y + 1; y < bottom(b) - 1; y++) for (let x = b.x + 1; x < b.x + b.w - 1; x++) { const p = px(r, x, y); if (delta(p, bg) >= max * 0.86 && near(p, px(r, x - 1, y), 3) && near(p, px(r, x + 1, y), 3) && near(p, px(r, x, y - 1), 3) && near(p, px(r, x, y + 1), 3)) solid.push(p); }
  if (solid.length > 5 && !r.noisy) { const m = mode(solid); if (m.share > 0.5) return { max, color: m.color, sure: true }; }
  const top = Math.max(...sum.map(Math.abs)); return { max, color: sum.map((v, k) => Math.min(255, Math.max(0, Math.round(bg[k]! + (top ? v / top : 0) * max)))) as Rgb, sure: false };
}
/** Finds the exact edges of each word: the recognition gives them roughly, and the empty columns between the words give them precisely. */
function wordsOf(g: Uint8Array, w: number, h: number, line: Box, found: Word[], pad: number, box: Box): Word[] {
  const y0 = Math.max(0, line.y - box.y + pad); const y1 = Math.min(h, y0 + line.h); const dark = new Float32Array(w); for (let x = 0; x < w; x++) { let m = 0; for (let y = y0; y < y1; y++) m = Math.max(m, g[y * w + x]!); dark[x] = m / 255; }
  const ink = (x: number): boolean => dark[x]! > 0.16; const l = found.filter((x) => x.text); const gaps: { at: number; w: number }[] = []; let open = -1; let sum = 0;
  for (let x = 0; x < w; x++) { if (ink(x)) { if (open >= 0 && x > open) gaps.push({ at: open + ((x - open) >> 1), w: sum }); open = x + 1; sum = 0; } else if (open >= 0) sum += 1 - dark[x]!; }
  // As many wide gaps as there are spaces, and clearly wider than the next one: those are the spaces. Otherwise each space is looked for where the recognition expects it.
  const wide = gaps.toSorted((a, b) => b.w - a.w); const n = l.length - 1; const clear = n > 0 && wide.length >= n && wide[n - 1]!.w > 2 && wide[n - 1]!.w > (wide[n]?.w ?? 0) * 1.25; const cuts = clear ? wide.slice(0, n).map((g_) => g_.at).sort((a, b) => a - b) : l.slice(1).map((n, i) => {
    let best = [0, 0]; let run = 0; for (let x = Math.max(0, Math.floor(Math.min(l[i]!.to, n.from)) - 4); x <= Math.min(w - 1, Math.ceil(Math.max(l[i]!.to, n.from)) + 4); x++) { run = ink(x) ? 0 : run + 1; if (run > best[0]!) best = [run, x - (run >> 1)]; } return best[0]! ? best[1]! : -1;
  });
  return l.map((x, i) => {
    let a = i ? cuts[i - 1]! : Math.max(0, Math.floor(x.from) - 6); let b = i < cuts.length ? cuts[i]! : Math.min(w - 1, Math.ceil(x.to) + 6); if (a < 0 || b < 0) return { ...x, from: NaN, to: NaN };
    while (a < b && !ink(a)) a++; while (b > a && !ink(b)) b--; return { text: x.text, from: a + 1 - Math.min(1, dark[a]! * 1.1) - pad + box.x, to: b + Math.min(1, dark[b]! * 1.1) - pad + box.x };
  });
}
/** Removes an underline, which would confuse the recognition, and says whether there was one. */
function strike(g: Buffer, w: number, h: number, pad: number, b: Box): boolean {
  let hit = false; for (let y = Math.round(h / 2); y < h - pad + 1; y++) { let run = 0; let best = 0; for (let x = pad; x < pad + b.w; x++) { run = g[y * w + x]! < 150 ? run + 1 : 0; if (run > best) best = run; } if (best > Math.max(b.w * 0.45, Math.min(b.h, 30) * 2)) { hit = true; for (let x = 0; x < w; x++) g[y * w + x] = 255; } } return hit;
}
/** Average thickness of the strokes: twice the area divided by the outline. */
function stroke(g: Buffer, w: number, h: number): number { let area = 0; let rim = 0; for (let y = 1; y < h - 1; y++) for (let x = 1; x < w - 1; x++) { const i = y * w + x; const v = 255 - g[i]!; area += v; rim += Math.abs(g[i]! - g[i + 1]!) + Math.abs(g[i]! - g[i + w]!); } return rim ? (2 * area) / (rim * 0.785) : 0; }
export { near };
