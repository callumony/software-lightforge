/** Gives every text its font, size, weight, letter spacing and line height, and works out the box a browser would give it. */
import { distanceOf } from './palette.ts';
import { closeFonts, type Face } from './fontset.ts';
import { forgetShapes, outline } from './shape.ts';
import type { Word, Words } from './read.ts';
import { bottom, near, right, type Block, type Box, type Rgb } from './segment.ts';
import type { Fit, Typing } from './typeface.ts';

export interface Look { family: string | null; size: number; weight: number; leading: number; tracking: number; color: Rgb; upper: boolean; /** The weight of words in another color. */ strong?: number }
export interface Leaf extends Block {
  words?: Words; children: Leaf[]; look?: Look; list?: { text: string; first: number }[]; pic?: { file: string; radius: number }; stroke?: Rgb;
  /** The height at which the letters of the first line stand. */
  base?: number;
  /** The widest line, and the width at which the first word of a next line would move up. */
  wrap?: { widest: number; limit: number };
}
export const each = (b: Leaf, f: (b: Leaf) => void): void => { f(b); b.children.forEach((c) => each(c, f)); };
/** Lines as one text. A line that ends with a hyphen goes on without a space. */
export const glue = (l: string[]): string => l.reduce((a, t) => `${a}${!a || /\p{L}-$/u.test(a) ? '' : ' '}${t}`, '');
export const textOf = (b: Leaf): string => glue(b.words?.lines.map((l) => l.text) ?? []);
const middle = (l: number[]): number => [...l].sort((a, b) => a - b)[l.length >> 1]!;
/** The value that splits the weight in half. */
const median = (l: { v: number; w: number }[]): number => { const s = [...l].sort((a, b) => a.v - b.v); const half = s.reduce((a, x) => a + x.w, 0) / 2; let n = 0; for (const x of s) { n += x.w; if (n >= half) return x.v; } return s.at(-1)?.v ?? 0; };
const nice = (v: number): number => (Math.abs(v - Math.round(v)) < v * 0.011 ? Math.round(v) : Math.round(v * 10) / 10);

/** Does a text have words in another color? */
export const mixed = (b: Leaf): boolean => b.words!.lines.some((l) => l.words.some((w) => w.color && distanceOf(w.color, b.words!.color) > 0.09));
interface Item { b: Leaf; w: Words; fits: Fit[]; chars: number; big: boolean; pick: Fit | null; size: number; strong?: number }
const other = (x: Item, w: Word): boolean => Boolean(w.color) && distanceOf(w.color!, x.w.color) > 0.09;
/** The words in another color can be heavier. Heavier letters are wider, so the widths of the words show the weight. The plain words give the size. */
function standOut(x: Item, used: Set<number>): void {
  const l = x.w.lines.flatMap((y) => y.words).filter((w) => w.text.length > 2 && !Number.isNaN(w.from) && w.color); const plain = l.filter((w) => !other(x, w)); const marked = l.filter((w) => other(x, w)); const letters = marked.reduce((a, w) => a + w.text.length, 0);
  const total = (q: Word[], f: Face): number => q.reduce((a, w) => a + (widthOf(f, w.text) ?? NaN), 0); const seen = (q: Word[]): number => q.reduce((a, w) => a + w.to - w.from, 0); if (letters < 5) return; const base = total(plain, x.pick!.face); if (!(base > 0)) return; const size = seen(plain) / base;
  let low = Infinity; for (const f of x.fits) { if (f.face.family !== x.pick!.face.family || f.face.weight < x.pick!.face.weight) continue; const v = Math.abs(total(marked, f.face) * size - seen(marked)) + (used.has(f.face.weight) ? 0 : seen(marked) * 0.012); if (v < low) { low = v; x.strong = f.face.weight; x.size = (seen(plain) + seen(marked)) / (base + total(marked, f.face)); } }
}
/** The recognition reads "rn" as "m" in some fonts. The width of the word, or the same word elsewhere, shows which one it is. */
function respell(items: Item[]): void {
  const known = new Set(items.flatMap((x) => textOf(x.b).toLowerCase().split(/[^\p{L}]+/u)).filter((t) => t.length > 4));
  for (const x of items) if (x.pick && !x.pick.tracking) for (const l of x.w.lines) for (const w of l.words) for (let i = w.text.indexOf('m'); i >= 0; i = w.text.indexOf('m', i + 1)) {
    const t = `${w.text.slice(0, i)}rn${w.text.slice(i + 1)}`; const a = widthOf(x.pick.face, w.text); const b = widthOf(x.pick.face, t); if (a === null || b === null || Number.isNaN(w.from) || b - a < 0.03) continue; const has = (w.to - w.from) / x.size; const met = known.has(`${/\p{L}*$/u.exec(w.text.slice(0, i))![0]}rn${/^\p{L}*/u.exec(w.text.slice(i + 1))![0]}`.toLowerCase()); const closer = Math.abs(b - has) - Math.abs(a - has);
    if (met ? closer < 0.055 : x.pick.cost < 0.035 && closer < -0.045 && Math.abs(b - has) < 0.02) { l.text = l.text.replace(w.text, t); for (const p of x.b.list ?? []) p.text = p.text.replace(w.text, t); w.text = t; }
  }
}
/** The width of the ink of a word at size 1. */
function widthOf(f: Face, t: string): number | null { if ([...t].some((c) => f.advance[c] === undefined)) return null; const w = outline(f.file, t).words[0]; return w ? w.to - w.from : null; }
/** How badly a font explains a text. Long texts are rarely bold. */
const judge = (x: Item, f: Fit, t: Typing): number => { const usual = t.usual?.get(f.face.family) ?? 1; const role = (x.big ? t.heading : t.body)?.family === f.face.family ? 0 : 0.008; return f.cost + Math.min(0.08, 0.12 * Math.abs(Math.log(Math.max(0.3, f.ink) / usual))) + role + (x.chars > 40 && f.face.weight > 500 ? (t.body?.sure ? 0.012 : 0.06) : 0); };

export function dress(leaves: Leaf[], t: Typing, body: number, face: (family: string, weight: number) => Face | null): void {
  const items: Item[] = leaves.filter((b) => b.words).map((b) => ({ b, w: b.words!, fits: t.fits.get(b.words!) ?? [], chars: textOf(b).length, big: b.words!.size > body * 1.15, pick: null, size: b.words!.size }));
  // When the real font is not in the set, the closest one can be lighter or heavier everywhere. Most of the running text is regular, so its strength is the measure.
  if (t.body && !t.body.sure) { const l = items.filter((x) => !x.big && x.chars > 24).map((x) => ({ v: x.fits.find((f) => f.face.family === t.body!.family && f.face.weight === 400)?.ink ?? NaN, w: x.chars })).filter((x) => x.v > 0.6 && x.v < 1.7); if (l.length > 1) t.usual = new Map([[t.body.family, median(l)]]); }
  for (const x of items) { const f = x.fits.reduce<Fit | null>((a, y) => (!a || judge(x, y, t) < judge(x, a, t) ? y : a), null); if (f && f.cost < 0.2 && f.size / x.w.size > 0.6 && f.size / x.w.size < 1.6) { x.pick = f; x.size = f.size; } }
  // Texts of one size, font and color share a weight, unless one of them clearly differs, such as a bold label.
  const groups: Item[][] = []; for (const x of [...items].sort((a, b) => b.chars * b.size - a.chars * a.size)) { const g = groups.find((q) => q[0]!.pick?.face.family === x.pick?.face.family && Math.abs(q[0]!.size / x.size - 1) < 0.035 && near(q[0]!.w.color, x.w.color, 40)); if (g) g.push(x); else groups.push([x]); }
  for (const g of groups) {
    if (!g[0]!.pick) continue; const family = g[0]!.pick.face.family; const votes = new Map<number, number>(); for (const x of g) votes.set(x.pick!.face.weight, (votes.get(x.pick!.face.weight) ?? 0) + Math.sqrt(x.chars)); const best = [...votes].sort((a, b) => b[1] - a[1])[0]![0];
    for (const x of g) { const f = x.fits.find((y) => y.face.family === family && y.face.weight === best); if (f && judge(x, f, t) < judge(x, x.pick!, t) + 0.014) { x.pick = f; x.size = f.size; } }
  }
  // A real design has few weights. One that is used little gives way to one that is used more, when the texts look nearly the same in it.
  for (const family of new Set(items.map((x) => x.pick?.face.family))) {
    if (!family) continue; const mine = items.filter((x) => x.pick?.face.family === family); const uses = new Map<number, Item[]>(); for (const x of mine) uses.set(x.pick!.face.weight, [...(uses.get(x.pick!.face.weight) ?? []), x]); const left = [...uses].sort((a, b) => a[1].length - b[1].length);
    for (const [w, l] of left) for (const [other] of left.filter(([o]) => o !== w && (uses.get(o)?.length ?? 0) > l.length).sort((a, b) => Math.abs(a[0] - w) - Math.abs(b[0] - w))) {
      const to = l.map((x) => x.fits.find((f) => f.face.family === family && f.face.weight === other)); if (to.some((f, i) => !f || judge(l[i]!, f, t) > judge(l[i]!, l[i]!.pick!, t) + 0.022)) continue; l.forEach((x, i) => { x.pick = to[i]!; x.size = to[i]!.size; }); uses.set(other, [...uses.get(other)!, ...l]); uses.delete(w); break;
    }
  }
  // A text with a few bold words looks heavier as a whole. It gets the weight of the other texts of its size.
  const common = (l: Item[]): number | undefined => { const n = new Map<number, number>(); for (const x of l) if (x.pick && !mixed(x.b)) n.set(x.pick.face.weight, (n.get(x.pick.face.weight) ?? 0) + x.chars); return [...n].sort((a, b) => b[1] - a[1])[0]?.[0]; };
  const used = new Set(items.filter((x) => x.pick && !mixed(x.b)).map((x) => x.pick!.face.weight));
  for (const x of items) if (x.pick && mixed(x.b)) { const w = common(items.filter((y) => y.pick?.face.family === x.pick!.face.family && !y.big === !x.big)); const f = x.fits.find((y) => y.face.family === x.pick!.face.family && y.face.weight === w); if (f) { x.pick = f; x.size = f.size; standOut(x, used); } }
  respell(items); forgetShapes(); closeFonts();
  // Close sizes are one size. A real design has few of them.
  const sizes: { family: string | null; v: number }[] = []; const measured = items.filter((x) => x.pick); const rest = new Set(measured);
  while (rest.size) { const l = [...rest]; const top = l.reduce((a, x) => (x.chars * x.size > a.chars * a.size ? x : a)); const own = l.filter((x) => x.pick!.face.family === top.pick!.face.family && Math.abs(x.size / top.size - 1) < 0.03); const v = nice(median(own.map((x) => ({ v: x.size, w: Math.sqrt(x.chars) * x.pick!.shape })))); for (const x of own) { x.size = v; rest.delete(x); } sizes.push({ family: top.pick!.face.family, v }); }
  for (const x of items) if (!x.pick) { const near2 = sizes.reduce<number | null>((a, s) => (Math.abs(s.v / x.size - 1) < 0.14 && (a === null || Math.abs(s.v - x.size) < Math.abs(a - x.size)) ? s.v : a), null); x.size = near2 ?? Math.round(x.size); }
  const pitch = new Map<string, number[]>(); const key = (x: Item): string => `${x.pick?.face.family}|${x.size}`;
  for (const x of items) { const l = x.pick?.lines ?? []; for (let i = 1; i < l.length; i++) { const v = (l[i]!.y - l[0]!.y) / (l[i]!.index - l[0]!.index) / x.size; if (i === l.length - 1 && v > 0.85 && v < 2.6) pitch.set(key(x), [...(pitch.get(key(x)) ?? []), v]); } }
  const round = (v: number, size: number): number => { const n = Math.round(v * 20) / 20; return Math.abs(n - v) * size < 0.45 ? n : Math.round(v * 100) / 100; }; const known = [...pitch].map(([k, l]) => ({ family: k.split('|')[0]!, size: Number(k.split('|')[1]), v: round(middle(l), Number(k.split('|')[1])) }));
  const leading = (x: Item): number => { const own = known.find((k) => `${k.family}|${k.size}` === key(x)); if (own) return own.v; const like = known.filter((k) => k.size > body * 1.15 === x.size > body * 1.15 && k.family === `${x.pick?.face.family}`).sort((a, b) => Math.abs(a.size - x.size) - Math.abs(b.size - x.size))[0]; return like?.v ?? (x.size > body * 1.15 ? 1.2 : 1.6); };
  for (const x of items) {
    const f = x.pick; const letters = textOf(x.b).replace(/[^\p{L}]/gu, ''); const track = f?.tracking ? Math.round((f.tracking / f.size) * 200) / 200 : 0;
    x.b.look = { family: f?.face.family ?? (x.big ? t.heading : t.body)?.family ?? null, size: x.size, weight: f?.face.weight ?? (x.w.bold ? 700 : 400), leading: leading(x), tracking: track, color: x.w.color, upper: letters.length > 3 && letters === letters.toUpperCase(), ...(x.strong && x.strong > (f?.face.weight ?? 0) ? { strong: x.strong } : {}) };
    seat(x.b, x.w, x.b.look, f, face(x.b.look.family ?? '', x.b.look.weight));
  }
}

/** Replaces the box around the letters with the box of the text in a browser, so that the spaces between texts are the real margins. */
function seat(b: Leaf, w: Words, k: Look, f: Fit | null, face: Face | null): void {
  const up = Math.round((face?.ascent ?? 0.93) * k.size); const down = Math.round((face?.descent ?? 0.24) * k.size); const pitch = k.leading * k.size; const n = w.lines.length; const first = f?.lines.length ? middle(f.lines.map((l) => l.y - l.index * pitch)) : middle(w.lines.map((l, i) => l.box.y + l.box.h - (/[gjpqy]/.test(l.text) ? k.size * 0.21 : 0) - i * pitch));
  const spans = w.lines.map((l, i) => { const m = f?.lines.find((x) => x.index === i); return m ? { x: m.x, w: m.width } : { x: l.words[0] && !Number.isNaN(l.words[0].from) ? l.words[0].from : l.box.x, w: l.box.w }; }); const x = Math.min(...spans.map((s) => s.x)); const top = first - up - Math.floor((pitch - up - down) / 2); b.base = Math.round(first);
  b.box = { x, y: Math.round(top), w: Math.max(...spans.map((s) => s.x + s.w)) - x, h: Math.round(top + pitch * n) - Math.round(top) };
  const widest = Math.max(...spans.map((s) => s.w)); let limit = Infinity; for (let i = 0; i < n - 1; i++) { const next = w.lines[i + 1]!.words[0]; if (next && !Number.isNaN(next.from)) limit = Math.min(limit, spans[i]!.w + k.size * 0.24 + next.to - next.from); } b.wrap = { widest, limit };
}
/** Boxes around several items follow the items after their texts were seated. */
export function refit(b: Leaf): void {
  b.children.forEach(refit); if (!b.children.length || b.kind === 'surface' || b.kind === 'image') return; const l = b.children.map((c) => c.box); const x = Math.min(...l.map((q) => q.x)); const y = Math.min(...l.map((q) => q.y)); b.box = { x, y, w: Math.max(...l.map(right)) - x, h: Math.max(...l.map(bottom)) - y };
}
export const joined = (a: Box, b: Box): Box => { const x = Math.min(a.x, b.x); const y = Math.min(a.y, b.y); return { x, y, w: Math.max(right(a), right(b)) - x, h: Math.max(bottom(a), bottom(b)) - y }; };
export { median };
