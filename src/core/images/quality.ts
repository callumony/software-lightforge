/** Measures how much a compressed picture differs from its original, the way a viewer would notice it. */
export interface Pixels { data: Buffer; width: number; height: number }
export interface Likeness { psnr: number; /** Structure over the whole picture, 1 is identical. */ ssim: number; /** The same for the worst twentieth of the picture, so one damaged area is not averaged away. */ worst: number }

const BLOCK = 8; const STEP = 4; const C1 = (0.01 * 255) ** 2; const C2 = (0.03 * 255) ** 2;

export function luma(p: Pixels): Float32Array { const out = new Float32Array(p.width * p.height); for (let i = 0, j = 0; i < out.length; i++, j += 3) out[i] = 0.299 * p.data[j]! + 0.587 * p.data[j + 1]! + 0.114 * p.data[j + 2]!; return out; }

/** Both pictures are RGB and have the same size. `known` is the brightness of the first one, when it is compared more than once. */
export function likeness(a: Pixels, b: Pixels, known = luma(a)): Likeness {
  let square = 0; for (let i = 0; i < a.data.length; i++) { const d = a.data[i]! - b.data[i]!; square += d * d; }
  const other = luma(b); const w = a.width; const h = a.height; const bw = Math.min(BLOCK, w); const bh = Math.min(BLOCK, h); const n = bw * bh; const all: number[] = [];
  for (let y = 0; y + bh <= h; y += STEP) for (let x = 0; x + bw <= w; x += STEP) {
    let sa = 0; let sb = 0; let aa = 0; let bb = 0; let ab = 0;
    for (let j = 0; j < bh; j++) for (let i = 0, at = (y + j) * w + x; i < bw; i++, at++) { const p = known[at]!; const q = other[at]!; sa += p; sb += q; aa += p * p; bb += q * q; ab += p * q; }
    const ma = sa / n; const mb = sb / n; const va = aa / n - ma * ma; const vb = bb / n - mb * mb; const cov = ab / n - ma * mb;
    all.push(((2 * ma * mb + C1) * (2 * cov + C2)) / ((ma * ma + mb * mb + C1) * (va + vb + C2)));
  }
  const sorted = Float64Array.from(all).sort(); const few = Math.max(1, Math.ceil(sorted.length / 20)); let low = 0; for (let i = 0; i < few; i++) low += sorted[i]!;
  return { psnr: square === 0 ? 99 : Math.min(99, 10 * Math.log10(65025 / (square / a.data.length))), ssim: all.reduce((s, v) => s + v, 0) / all.length, worst: low / few };
}

/** Close enough that the two look the same side by side. PSNR alone misses blur, and structure alone misses a colour shift. */
export const LIMIT = { psnr: 36, ssim: 0.978, worst: 0.91 } as const;
export const looksSame = (l: Likeness): boolean => l.psnr >= LIMIT.psnr && l.ssim >= LIMIT.ssim && l.worst >= LIMIT.worst;

/** The share of the picture that is a smooth change of colour. WebP turns these into visible squares long before the measures above notice. */
export function smoothness(p: { data: Buffer; width: number; height: number; channels: number }): number {
  const c = p.channels; const row = p.width * c; let soft = 0; let n = 0;
  for (let y = 0; y + BLOCK <= p.height; y += BLOCK) for (let x = 0; x + BLOCK <= p.width; x += BLOCK) {
    let most = 0; let moves = 0;
    for (let j = 0; j < BLOCK; j++) for (let i = 1; i < BLOCK; i++) { let d = 0; const at = (y + j) * row + (x + i) * c; for (let k = 0; k < c; k++) d = Math.max(d, Math.abs(p.data[at + k]! - p.data[at + k - c]!)); if (d) moves++; if (d > most) most = d; }
    n++; if (moves >= BLOCK && most <= 4) soft++;
  }
  return n ? soft / n : 0;
}

/** The share of neighbouring pixels that are identical. Drawings and screenshots have many, photos have few. */
export function flatness(p: { data: Buffer; width: number; height: number; channels: number }): number {
  let same = 0; let n = 0; const c = p.channels; const row = p.width * c; const step = Math.max(1, Math.floor(p.height / 400));
  for (let y = 0; y < p.height; y += step) for (let x = c, at = y * row + c; x < row; x += c, at += c) { let eq = true; for (let i = 0; i < c && eq; i++) eq = p.data[at + i] === p.data[at + i - c]; if (eq) same++; n++; }
  return n ? same / n : 1;
}
