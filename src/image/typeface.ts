/** Finds the bundled fonts that look most like the text in a picture, by comparing where words start and end, how tall and heavy the letters are, and their shapes. */
import type { Words } from './read.ts';
import { closeFonts, faces, type Face } from './fontset.ts';
import { draw, forgetShapes, outline } from './shape.ts';

/** How a text looks in one font: size, letter spacing, where each line starts, and how far all of it is from the picture. */
export interface Fit { face: Face; size: number; tracking: number; lines: { index: number; x: number; y: number; width: number }[]; cost: number; shape: number; ink: number }
export interface Choice { family: string; kind: Face['kind']; match: number; sure: boolean; next: { family: string; match: number }[] }
export interface Typing { body: Choice | null; heading: Choice | null; fits: Map<Words, Fit[]>; /** How strong regular text is in the picture, compared with the chosen font. */ usual?: Map<string, number> }

interface Seen { text: string; from: number[]; to: number[]; top: number; bottom: number; chars: number; index: number }
interface Edge { at: number; letters: number }
interface Line { size: number; tracking: number; starts: number[]; off: number }

/** The lines of a text that were read well enough to be measured. */
function linesOf(w: Words): Seen[] {
  const { box, data } = w.ink; const out: Seen[] = [];
  w.lines.forEach((l, index) => {
    if (l.confidence < 60 || !l.words.length || l.words.some((x) => Number.isNaN(x.from) || x.to - x.from < 1 || /[^\x21-\x7e£€©®°·•–—…é]/.test(x.text))) return; const prev = w.lines[index - 1]; const next = w.lines[index + 1];
    const from = Math.max(0, Math.round((prev ? Math.max(l.box.y - 3, (prev.box.y + prev.box.h + l.box.y) / 2) : l.box.y - 3) - box.y)); const to = Math.min(box.h, Math.round((next ? Math.min(l.box.y + l.box.h + 3, (l.box.y + l.box.h + next.box.y) / 2) : l.box.y + l.box.h + 3) - box.y));
    const x0 = Math.max(0, Math.floor(l.words[0]!.from - box.x)); const x1 = Math.min(box.w, Math.ceil(l.words.at(-1)!.to - box.x)); const rows: number[] = []; for (let y = from; y < to; y++) { let m = 0; for (let x = x0; x < x1; x++) m = Math.max(m, data[y * box.w + x]!); rows.push(m / 255); }
    const a = rows.findIndex((v) => v > 0.16); let b = rows.length - 1; while (b > a && rows[b]! <= 0.16) b--; if (a < 0 || b - a < 4) return;
    out.push({ text: l.words.map((x) => x.text).join(' '), from: l.words.map((x) => x.from), to: l.words.map((x) => x.to), top: from + a + 1 - Math.min(1, rows[a]! * 1.1) + box.y, bottom: from + b + Math.min(1, rows[b]! * 1.1) + box.y, chars: l.text.length, index });
  });
  return out;
}

/** The size, letter spacing and line starts that put the edges of the words closest to where they are. The height of the letters counts too. */
function regress(l: Seen[], edges: Edge[][], tall: number[]): Line | null {
  let pp = 0; let pc = 0; let cc = 0; let pm = 0; let cm = 0; let mm = 0; let n = 0; let hpp = 0; let hpm = 0; let hmm = 0; const means: [number, number, number][] = [];
  l.forEach((x, i) => {
    const e = edges[i]!; const m = x.from.flatMap((v, j) => [v, x.to[j]!]); const k = e.length; const p = e.reduce((a, v) => a + v.at, 0) / k; const c = e.reduce((a, v) => a + v.letters, 0) / k; const q = m.reduce((a, v) => a + v, 0) / k; means.push([p, c, q]);
    e.forEach((v, j) => { const dp = v.at - p; const dc = v.letters - c; const dm = m[j]! - q; pp += dp * dp; pc += dp * dc; cc += dc * dc; pm += dp * dm; cm += dc * dm; mm += dm * dm; n++; }); const h = x.bottom - x.top; hpp += tall[i]! ** 2; hpm += tall[i]! * h; hmm += h * h;
  });
  if (!pp) return null; const H = 0.5; let size = (pm + H * hpm) / (pp + H * hpp); let tracking = 0; const wide = (s: number, t: number): number => Math.max(0, mm - 2 * s * pm - 2 * t * cm + s * s * pp + 2 * s * t * pc + t * t * cc); const high = (s: number): number => Math.max(0, hmm - 2 * s * hpm + s * s * hpp); let sum = wide(size, 0);
  // Letter spacing is only believed when the words end clearly closer to where they are, and the letters do not get a wrong height for it.
  const a = pp + H * hpp; const det = a * cc - pc * pc; if (n > 5 && det > a * cc * 1e-4) { const b = pm + H * hpm; const s = (b * cc - cm * pc) / det; const t = (cm * a - b * pc) / det; const left = wide(s, t); if (left < sum * 0.4 && Math.sqrt(sum / n) > 0.02 * size && Math.abs(t) > s * 0.0075 && Math.abs(t) < s * 0.35 && high(s) <= high(size) * 1.2 + 0.3 * l.length) { size = s; tracking = t; sum = left; } }
  return { size, tracking, off: Math.sqrt(sum / n), starts: means.map(([p, c, q]) => q - size * p - tracking * c) };
}
const penalty = (r: Line): number => r.off / r.size + (r.tracking ? 0.004 : 0);

/** A quick estimate from the widths of single letters, for every font in the set. */
function quick(f: Face, l: Seen[]): number {
  const tall: number[] = []; const edges: Edge[][] = [];
  for (const x of l) {
    const out: Edge[] = []; let at = 0; let n = 0; let top = 0; let low = 0;
    for (const w of x.text.split(' ')) { let a: Edge | null = null; let b: Edge | null = null; for (const c of w) { const i = f.ink[c]; if (!i) return 1; a ??= { at: at + i[0], letters: n }; b = { at: at + i[1], letters: n }; top = Math.max(top, i[3]); low = Math.min(low, i[2]); at += f.advance[c]!; n++; } out.push(a!, b!); at += f.advance[' '] ?? 0.25; n++; }
    edges.push(out); tall.push(top - low);
  }
  const r = regress(l, edges, tall); return r && r.size > 5 ? penalty(r) : 1;
}

const blur = (d: Float32Array, w: number): Float32Array => { const o = new Float32Array(d.length); for (let i = 1; i < d.length - 1; i++) o[i] = i % w === 0 || i % w === w - 1 ? d[i]! : (d[i - 1]! + 2 * d[i]! + d[i + 1]!) / 4; return o; };
/** Compares a text with the same words drawn in a font. `dark` says that light letters are on a dark background, where they look heavier. */
function compare(w: Words, l: Seen[], f: Face, deep: number): Fit | null {
  const o = l.map((x) => outline(f.file, x.text)); if (o.some((x, i) => x.words.length !== l[i]!.from.length)) return null;
  const r = regress(l, o.map((x) => x.words.flatMap((v) => [{ at: v.from, letters: v.first }, { at: v.to, letters: v.last }])), o.map((x) => x.top + x.low)); if (!r || r.size < 5 || r.size > 400) return null;
  const { box, data } = w.ink; let good = 0; let total = 0; let seen = 0; let drawn = 0; const lines: Fit['lines'] = [];
  l.forEach((x, i) => {
    const line = o[i]!; const guess = (x.top + line.top * r.size + x.bottom - line.low * r.size) / 2; const base = Math.round(guess); const out = { index: x.index, x: r.starts[i]!, y: base, width: line.width * r.size + r.tracking * x.text.length }; lines.push(out); if (i >= deep) return;
    const x0 = Math.max(0, Math.floor(x.from[0]! - box.x) - 3); const y0 = Math.max(0, Math.floor(x.top - box.y) - 3); const wide = Math.min(box.w - x0, Math.ceil(x.to.at(-1)! - x.from[0]!) + 7, 420); const high = Math.min(box.h - y0, Math.ceil(x.bottom - x.top) + 7); if (wide < 8 || high < 6) return;
    const pic = new Float32Array(wide * high); let sum = 0; for (let y = 0; y < high; y++) for (let k = 0; k < wide; k++) { const v = data[(y + y0) * box.w + k + x0]! / 255; pic[y * wide + k] = v; sum += v; } const a = blur(pic, wide); let aa = 0; for (const v of a) aa += v * v;
    let best = { v: -1, dx: 0, dy: 0, sum: 1 }; const at = (dx: number, dy: number): void => { const s = draw(line, r.size, r.tracking, r.starts[i]! - box.x - x0 + dx, base + dy - box.y - y0, wide, high); const b = blur(s, wide); let ab = 0; let bb = 0; let all = 0; for (let k = 0; k < a.length; k++) { ab += a[k]! * b[k]!; bb += b[k]! ** 2; all += s[k]!; } const v = aa && bb ? ab / Math.sqrt(aa * bb) : 0; if (v > best.v) best = { v, dx, dy, sum: all }; };
    for (const dy of [0, -1, 1]) at(0, dy); if (best.dy) at(0, best.dy * 2); const { dy } = best; for (const dx of [-0.35, 0.35]) at(dx, dy);
    out.y = base + dy; out.x += best.dx; good += best.v * x.chars; total += x.chars; seen += sum; drawn += best.sum;
  });
  if (!total) return null; const shape = good / total; const ink = drawn ? seen / drawn : 1; return { face: f, size: r.size, tracking: r.tracking, lines, shape, ink, cost: penalty(r) + (1 - shape) * 0.6 };
}

const FAMILY_GAIN = 0.8;
interface Sample { w: Words; seen: Seen[]; big: boolean; weight: number }
/** Chooses at most two families for all texts together, one for the running text and one for the headings, and then measures every text in them. */
export async function matchFonts(texts: Words[], body: number, tick: (done: number, total: number) => Promise<void> | void = () => undefined): Promise<Typing> {
  const all = await faces(); const fits = new Map<Words, Fit[]>(); const byFamily = Map.groupBy(all, (f) => f.family); const read = texts.map((w) => ({ w, seen: linesOf(w) })).filter((x) => x.seen.length); if (!all.length || !read.length) return { body: null, heading: null, fits };
  const seenText = new Set<string>(); const samples: Sample[] = []; const count = { true: 0, false: 0 };
  for (const x of read.map((y) => ({ ...y, big: y.w.size > body * 1.15, chars: y.seen.reduce((a, l) => a + l.chars, 0) })).sort((a, b) => b.chars - a.chars)) { const k = `${x.big}`as 'true' | 'false'; const t = x.seen[0]!.text; if (count[k] >= 9 || x.chars < 4 || seenText.has(t)) continue; seenText.add(t); count[k]++; samples.push({ w: x.w, seen: x.seen.slice(0, 3), big: x.big, weight: Math.sqrt(Math.min(x.chars, 60)) }); }
  if (!samples.length) samples.push(...read.slice(0, 6).map((x) => ({ ...x, big: false, weight: 1 })));
  // First the letter widths alone, which rules out most families, and then the shapes.
  const rough = samples.map((s) => new Map(all.map((f) => [f, Math.min(0.2, quick(f, s.seen))]))); const names = [...byFamily.keys()]; const short = new Set<string>();
  // A page can mix two fonts at every size. So a family is kept when it is close to the best one in some texts, even if it is far off in others.
  const near = (cost: (i: number) => number[], own: number[], keep: number): number[] => { const v: number[] = []; for (const i of own) { const c = cost(i); const best = Math.min(...c); if (best < 0.19) c.forEach((x, j) => { v[j] = (v[j] ?? 0) + samples[i]!.weight * Math.exp((best - x) / 0.012); }); } return [...v.entries()].sort((x, y) => (y[1] ?? 0) - (x[1] ?? 0)).slice(0, keep).map(([j]) => j); };
  for (const big of [true, false]) for (const j of near((i) => names.map((n) => Math.min(...byFamily.get(n)!.map((f) => rough[i]!.get(f)!))), [...samples.keys()].filter((i) => samples[i]!.big === big), 12)) short.add(names[j]!);
  let list = [...short]; const cost: number[][] = []; let step = 0; const measure = async (i: number): Promise<void> => { const s = samples[i]!; await tick(step++, samples.length + read.length); cost[i] = list.map((n) => Math.min(0.3, ...byFamily.get(n)!.toSorted((a, b) => rough[i]!.get(a)! - rough[i]!.get(b)!).slice(0, 2).map((f) => compare(s.w, s.seen, f, 1)?.cost ?? 0.3))); };
  // The longest texts are compared first. Families that are far off in them are left out of the rest.
  const lead = [true, false].map((big) => samples.flatMap((s, i) => (s.big === big ? [i] : [])).slice(0, big ? 4 : 3)); for (const i of lead.flat()) await measure(i);
  const keep = new Set(lead.flatMap((l) => near((i) => cost[i]!, l, 5))); for (const i of lead.flat()) cost[i] = cost[i]!.filter((_, j) => keep.has(j)); list = list.filter((_, j) => keep.has(j)); for (const i of samples.keys()) if (!cost[i]) await measure(i);
  const of = (k: number[]): number => samples.reduce((a, s, i) => a + s.weight * Math.min(...k.map((j) => cost[i]![j]!)), 0); const weights = samples.reduce((a, s) => a + s.weight, 0);
  let pick = [list.map((_, j) => j).reduce((a, j) => (of([j]) < of([a]) ? j : a))]; const one = of(pick); let two: number[] | null = null; for (let a = 0; a < list.length; a++) for (let b = a + 1; b < list.length; b++) if (!two || of([a, b]) < of(two)) two = [a, b];
  // A second family has to explain clearly more than one family does, or a small error of measurement would add a font.
  const serif = (j: number): boolean => /serif|slab/.test(byFamily.get(list[j]!)![0]!.kind) && !/sans/.test(byFamily.get(list[j]!)![0]!.kind);
  if (two && of(two) < one * (serif(two[0]!) === serif(two[1]!) ? FAMILY_GAIN : 0.93) && (one - of(two)) / weights > 0.006) pick = two;
  const mine = (j: number): Sample[] => samples.filter((_, i) => pick.every((k) => cost[i]![j]! <= cost[i]![k]!)); const small = (j: number): number => mine(j).reduce((a, s) => a + s.weight * (s.big ? -1 : 1), 0); if (pick.length > 1 && small(pick[1]!) > small(pick[0]!)) pick.reverse();
  const choice = (j: number): Choice => {
    const own = samples.map((s, i) => ({ s, i })).filter(({ i }) => pick.every((k) => cost[i]![j]! <= cost[i]![k]!)); const base = own.length ? own : samples.map((s, i) => ({ s, i })); const w = base.reduce((a, x) => a + x.s.weight, 0); const mean = list.map((name, k) => ({ name, k, v: base.reduce((a, x) => a + x.s.weight * cost[x.i]![k]!, 0) / w })).sort((a, b) => a.v - b.v); const match = (v: number): number => Math.max(0, Math.round(100 - v * 330)); const self = mean.find((x) => x.k === j)!; const next = mean.filter((x) => x.k !== j);
    return { family: list[j]!, kind: byFamily.get(list[j]!)![0]!.kind, match: match(self.v), sure: self.v < 0.075 && (next[0]?.v ?? 1) - self.v > 0.012, next: next.slice(0, 3).map((x) => ({ family: x.name, match: match(x.v) })) };
  };
  const chosen = pick.map(choice); const use = chosen.flatMap((c) => byFamily.get(c.family)!);
  for (const [i, x] of read.entries()) {
    if (i % 4 === 0) await tick(samples.length + i, samples.length + read.length);
    const own = chosen.flatMap((c) => byFamily.get(c.family)!.map((f) => ({ f, q: quick(f, x.seen) })).sort((a, b) => a.q - b.q).filter((y, k) => k < 4 || y.f.weight === 400 || y.f.weight === 700).map((y) => y.f)); const list2 = use.length <= 5 ? use : own; const out = list2.map((f) => compare(x.w, x.seen, f, 2)).filter((y) => y !== null); if (out.length) fits.set(x.w, out);
  }
  forgetShapes(); closeFonts(); return { body: chosen[0]!, heading: chosen[1] ?? chosen[0]!, fits };
}
