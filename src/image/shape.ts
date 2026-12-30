/** Draws letters from their outlines, so a font can be compared with the letters in a picture. */
import { fontOf } from './fontset.ts';

type Point = [number, number];
/** `words` holds the left and right edge of the ink of each word, `top` and `low` the reach of the ink above and below the baseline, `at` the number of letters before each piece, for letter spacing. */
export interface Outline { lines: Float32Array; at: Uint16Array; words: { from: number; to: number; first: number; last: number }[]; top: number; low: number; width: number }

/** The outline of a text as straight pieces, in parts of the font size, with the kerning of the font. */
function outlineOf(file: string, text: string): Outline {
  const font = fontOf(file); const em = font.unitsPerEm; const run = font.layout(text); const out: number[] = []; const at0: number[] = []; const words: Outline['words'] = []; let word: Outline['words'][number] | null = null; let top = -Infinity; let low = -Infinity; let x = 0;
  run.glyphs.forEach((g, i) => {
    const p = run.positions[i]!; const ox = x + p.xOffset; const oy = p.yOffset; let at: Point = [0, 0]; let start: Point = [0, 0]; const to = (q: Point): void => { at0.push(i); out.push((at[0] + ox) / em, -(at[1] + oy) / em, (q[0] + ox) / em, -(q[1] + oy) / em); at = q; };
    for (const c of g.path.commands) {
      const a = c.args as number[]; if (c.command === 'moveTo') { at = [a[0]!, a[1]!]; start = at; } else if (c.command === 'lineTo') to([a[0]!, a[1]!]); else if (c.command === 'closePath') to(start);
      else { const p0 = at; const n = 5; for (let k = 1; k <= n; k++) { const t = k / n; const u = 1 - t; to(c.command === 'quadraticCurveTo' ? [u * u * p0[0] + 2 * u * t * a[0]! + t * t * a[2]!, u * u * p0[1] + 2 * u * t * a[1]! + t * t * a[3]!] : [u ** 3 * p0[0] + 3 * u * u * t * a[0]! + 3 * u * t * t * a[2]! + t ** 3 * a[4]!, u ** 3 * p0[1] + 3 * u * u * t * a[1]! + 3 * u * t * t * a[3]! + t ** 3 * a[5]!]); } }
    }
    const b = g.path.bbox; if (g.codePoints.includes(32)) word = null; else if (Number.isFinite(b.minX) && b.maxX > b.minX) { const l = (ox + b.minX) / em; const r = (ox + b.maxX) / em; if (word) { word.from = Math.min(word.from, l); if (r > word.to) { word.to = r; word.last = i; } } else { word = { from: l, to: r, first: i, last: i }; words.push(word); } top = Math.max(top, (oy + b.maxY) / em); low = Math.max(low, -(oy + b.minY) / em); }
    x += p.xAdvance;
  });
  return { lines: Float32Array.from(out), at: Uint16Array.from(at0), words, top, low, width: x / em };
}
const outlines = new Map<string, Outline>();
export function outline(file: string, text: string): Outline { const k = `${file}|${text}`; let o = outlines.get(k); if (!o) { o = outlineOf(file, text); outlines.set(k, o); } return o; }
export const forgetShapes = (): void => outlines.clear();

/** Draws a text and says how much of each pixel is covered, from 0 to 1. Its baseline starts at (x, y). `tracking` is the extra space after each letter in pixels. */
export function draw(o: Outline, size: number, tracking: number, x: number, y: number, w: number, h: number): Float32Array {
  const acc = new Float32Array(w * h + 2); const l = o.lines; const lim = w - 1.01;
  for (let i = 0; i < l.length; i += 4) {
    const move = x + tracking * o.at[i >> 2]!; let x0 = l[i]! * size + move; let y0 = l[i + 1]! * size + y; let x1 = l[i + 2]! * size + move; let y1 = l[i + 3]! * size + y; if (y0 === y1) continue; let dir = 1; if (y0 > y1) { [x0, y0, x1, y1] = [x1, y1, x0, y0]; dir = -1; }
    if (y1 <= 0 || y0 >= h) continue; const slope = (x1 - x0) / (y1 - y0); let at = x0; if (y0 < 0) { at -= y0 * slope; y0 = 0; }
    for (let r = Math.floor(y0); r < Math.min(h, Math.ceil(y1)); r++) {
      const dy = Math.min(r + 1, y1) - Math.max(r, y0); const next = at + slope * dy; const d = dy * dir; const lo = Math.min(lim, Math.max(0, Math.min(at, next))); const hi = Math.min(lim, Math.max(0, Math.max(at, next))); at = next; const f = Math.floor(lo); const c = Math.ceil(hi); const p = r * w + f;
      if (c <= f + 1) { const m = (lo + hi) / 2 - f; acc[p]! += d - d * m; acc[p + 1]! += d * m; continue; }
      const s = 1 / (hi - lo); const a0 = 0.5 * s * (1 - (lo - f)) ** 2; const am = 0.5 * s * (hi - c + 1) ** 2; acc[p]! += d * a0;
      if (c === f + 2) acc[p + 1]! += d * (1 - a0 - am); else { const a1 = s * (1.5 - (lo - f)); acc[p + 1]! += d * (a1 - a0); for (let k = f + 2; k < c - 1; k++) acc[r * w + k]! += d * s; const a2 = a1 + (c - f - 3) * s; acc[r * w + c - 1]! += d * (1 - a2 - am); }
      acc[r * w + c]! += d * am;
    }
  }
  const out = new Float32Array(w * h); for (let r = 0; r < h; r++) { let sum = 0; for (let k = 0; k < w; k++) { sum += acc[r * w + k]!; out[r * w + k] = Math.min(1, Math.abs(sum)); } } return out;
}
