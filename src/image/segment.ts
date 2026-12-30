/** Splits a picture of a page into sections, columns, cards, pictures and lines of text. Only pixels are measured, so the same picture always gives the same result. */
export type Rgb = [number, number, number];
export interface Box { x: number; y: number; w: number; h: number }
export interface Raster { data: Uint8Array; w: number; h: number; /** A compressed picture, whose colors are not exact. */ noisy?: boolean }
export interface Block {
  kind: 'stack' | 'row' | 'grid' | 'surface' | 'text' | 'image' | 'line'; box: Box; bg: Rgb; children: Block[];
  border?: Rgb; thick?: number; radius?: number; columns?: number; shadow?: Shadow; underline?: Box;
}
/** A soft shadow under a card, as CSS describes it. */
export interface Shadow { y: number; blur: number; color: Rgb; alpha: number }
export interface Section { box: Box; bg: Rgb; photo: boolean; content: Block | null }

/** How far a color must be from the background to count as content. Compressed pictures have noise, clean ones do not. */
let TOLERANCE = 14; let NOISY = false;
export const near = (a: Rgb, b: Rgb, t = 10): boolean => Math.abs(a[0] - b[0]) <= t && Math.abs(a[1] - b[1]) <= t && Math.abs(a[2] - b[2]) <= t;
export const px = (r: Raster, x: number, y: number): Rgb => { const i = (y * r.w + x) * 3; return [r.data[i]!, r.data[i + 1]!, r.data[i + 2]!]; };
export const right = (b: Box): number => b.x + b.w;
export const bottom = (b: Box): number => b.y + b.h;
const around = (l: Box[]): Box => { const x = Math.min(...l.map((b) => b.x)); const y = Math.min(...l.map((b) => b.y)); return { x, y, w: Math.max(...l.map(right)) - x, h: Math.max(...l.map(bottom)) - y }; };

/** The most common color and the share of samples that match it. */
export function mode(l: Rgb[]): { color: Rgb; share: number } {
  const n = new Map<number, Rgb[]>(); for (const c of l) { const k = ((c[0] >> 3) << 10) | ((c[1] >> 3) << 5) | (c[2] >> 3); const g = n.get(k); if (g) g.push(c); else n.set(k, [c]); }
  let best: Rgb[] = []; for (const g of n.values()) if (g.length > best.length) best = g;
  if (!best.length) return { color: [255, 255, 255], share: 0 };
  const color = [0, 1, 2].map((k) => best.map((c) => c[k]!).sort((a, b) => a - b)[best.length >> 1]!) as Rgb;
  return { color, share: l.filter((c) => near(c, color)).length / l.length };
}

/** Counts the pixels that differ from the background in each row and column. */
function ink(r: Raster, b: Box, bg: Rgb, tolerance = TOLERANCE): { rows: Uint32Array; cols: Uint32Array; total: number } {
  const rows = new Uint32Array(b.h); const cols = new Uint32Array(b.w); let total = 0; const [R, G, B] = bg; const d = r.data;
  for (let y = 0; y < b.h; y++) { let i = ((b.y + y) * r.w + b.x) * 3; for (let x = 0; x < b.w; x++, i += 3) if (Math.abs(d[i]! - R) > tolerance || Math.abs(d[i + 1]! - G) > tolerance || Math.abs(d[i + 2]! - B) > tolerance) { rows[y]!++; cols[x]!++; total++; } }
  return { rows, cols, total };
}
/** Runs of filled positions, with gaps smaller than `gap` closed. */
function runs(n: Uint32Array, gap: number): [number, number][] {
  const out: [number, number][] = [];
  for (let i = 0; i < n.length; i++) { if (!n[i]) continue; const last = out.at(-1); if (last && i - last[1] <= gap) last[1] = i + 1; else out.push([i, i + 1]); }
  return out;
}
function tight(r: Raster, b: Box, bg: Rgb): { box: Box; rows: Uint32Array; cols: Uint32Array; density: number } | null {
  const n = ink(r, b, bg); const v = runs(n.rows, b.h); const h = runs(n.cols, b.w); if (!v.length || !h.length) return null;
  const box = { x: b.x + h[0]![0], y: b.y + v[0]![0], w: h[0]![1] - h[0]![0], h: v[0]![1] - v[0]![0] };
  return { box, rows: n.rows.slice(v[0]![0], v[0]![1]), cols: n.cols.slice(h[0]![0], h[0]![1]), density: n.total / (box.w * box.h) };
}

/** Colors along the edge of a box, away from its corners, which may be round. */
function edge(r: Raster, b: Box, inset: number): Record<'top' | 'right' | 'bottom' | 'left', Rgb[]> {
  const out = { top: [] as Rgb[], right: [] as Rgb[], bottom: [] as Rgb[], left: [] as Rgb[] }; const cut = Math.min(28, Math.min(b.w, b.h) * 0.3);
  for (let i = 0; i <= 60; i++) {
    const x = Math.round(b.x + cut + ((b.w - 1 - 2 * cut) * i) / 60); const y = Math.round(b.y + cut + ((b.h - 1 - 2 * cut) * i) / 60);
    out.top.push(px(r, x, b.y + inset)); out.bottom.push(px(r, x, bottom(b) - 1 - inset)); out.left.push(px(r, b.x + inset, y)); out.right.push(px(r, right(b) - 1 - inset, y));
  }
  return out;
}
const between = (c: Rgb, a: Rgb, b: Rgb): boolean => { const t = [0, 1, 2].filter((k) => Math.abs(a[k]! - b[k]!) > 12).map((k) => (c[k]! - a[k]!) / (b[k]! - a[k]!)); return t.length > 0 && t.every((x) => x > 0.02 && x < 0.98) && Math.max(...t) - Math.min(...t) < 0.12 && [0, 1, 2].every((k) => c[k]! >= Math.min(a[k]!, b[k]!) - 6 && c[k]! <= Math.max(a[k]!, b[k]!) + 6); };

interface Found { box: Box; shadow?: Shadow; fill: Rgb; border?: Rgb; thick?: number; radius: number; inner: Box; media: Box | null }
/** The radius of round corners, from the area that is missing in each corner. A square with a round corner misses 0.2146 of the radius squared. */
export function cornerRadius(r: Raster, b: Box, bg: Rgb, solid: Rgb | null, lowOnly = false, line = false): number {
  const limit = Math.min(b.w, b.h) / 2; const reach = Math.floor(Math.min(limit, 80)); const span = solid ? Math.max(1, ...solid.map((v, k) => Math.abs(v - bg[k]!))) : 0; const found: number[] = []; if (reach < 2 || (solid && span < 4)) return 0;
  for (const [right_, low] of lowOnly ? [[0, 1], [1, 1]] : [[0, 0], [1, 0], [0, 1], [1, 1]]) {
    let area = 0; let last = -1; for (let y = 0; y < reach; y++) { let row = 0; for (let x = 0; x < reach; x++) { const p = px(r, right_ ? right(b) - 1 - x : b.x + x, low ? bottom(b) - 1 - y : b.y + y); const far = Math.max(Math.abs(p[0] - bg[0]), Math.abs(p[1] - bg[1]), Math.abs(p[2] - bg[2])); const cover = solid ? Math.min(1, far / span) : far > 14 ? 1 : 0; if (line && cover > 0.35) { row += 1 - Math.min(1, cover * 1.5); break; } row += 1 - cover; if (cover > 0.55) break; } 
      // A picture can start between two pixels. Then every row begins with a pale pixel that is not part of the corner.
      if (row < 0.12 || (y > 0 && !solid && row <= 1) || (y > 2 && Math.abs(row - last) < 0.02)) { area += solid ? 0 : 1.5; break; } area += row; last = row; }
    found.push(Math.sqrt(area / 0.232));
  }
  const m = found.sort((x, y) => x - y)[found.length >> 1]!; return m < 1.6 ? 0 : m >= limit * 0.93 ? 999 : Math.round(m);
}
/** Finds a card by its soft shadow: colors fade towards the card, then jump to an even fill. */
function shadowed(r: Raster, b: Box, bg: Rgb): Box | null {
  if (b.w < 90 || b.h < 50) return null; const reach = Math.min(48, Math.floor(Math.min(b.w, b.h) / 3));
  const find = (at: (i: number, t: number) => Rgb): number | null => {
    const l = [0.35, 0.5, 0.65].map((t) => { for (let i = 1; i < reach; i++) { const c = at(i, t); if (near(c, at(i - 1, t), 2) || near(at(i - 1, t), bg, 2)) continue; if ([1, 2, 3, 4, 5].every((k) => near(at(i + k, t), c, 1))) return i; } return null; });
    return l.some((x) => x === null) || Math.max(...(l as number[])) - Math.min(...(l as number[])) > 1 ? null : l[1]!;
  };
  const X = (t: number): number => Math.round(b.x + (b.w - 1) * t); const Y = (t: number): number => Math.round(b.y + (b.h - 1) * t);
  const left = find((i, t) => px(r, b.x + i, Y(t))); const rightSide = find((i, t) => px(r, right(b) - 1 - i, Y(t))); const low = find((i, t) => px(r, X(t), bottom(b) - 1 - i)); if (left === null || rightSide === null || low === null || Math.min(left, rightSide) < 2) return null; if (!near(px(r, b.x + left - 1, Y(0.5)), bg, 70)) return null;
  const high = find((i, t) => px(r, X(t), b.y + i)) ?? 0; return { x: b.x + left, y: b.y + high, w: b.w - left - rightSide, h: b.h - high - low };
}
/** Reads the size and strength of a shadow from how far it reaches on each side and how dark it is at the edge. */
function shadowOf(r: Raster, wide: Box, card: Box, bg: Rgb): Shadow {
  const y = card.y + (card.h >> 1); const at = px(r, Math.max(0, card.x - 1), y); const d = at.map((v, k) => bg[k]! - v); const full = Math.max(...d) * 2; const share = Math.min(0.45, 2.5 / Math.max(6, full)); const t = Math.sqrt(-2 * Math.log(share)); const reach = t - (2.30753 + 0.27061 * t) / (1 + 0.99229 * t + 0.04481 * t * t);
  const low = bottom(wide) - bottom(card); const high = card.y - wide.y; const side = card.x - wide.x; const color: Rgb = Math.max(...d) - Math.min(...d) < 2 ? [0, 0, 0] : (bg.map((v, k) => Math.max(0, Math.round(v - (d[k]! / Math.max(...d)) * 225))) as Rgb);
  return { y: Math.max(0, Math.round((low - high) / 2)), blur: Math.max(2, Math.round((side / Math.max(0.6, reach)) * 2)), color, alpha: Math.round(Math.min(0.6, full / Math.max(40, 255 - Math.min(...color))) * 100) / 100 };
}
/** Cards that are only told apart from the page by a soft shadow. The shadows are too faint for the normal search, so the area is searched again with a finer measure. */
function shadowCards(r: Raster, area: Box, bg: Rgb, depth: number): Block | null {
  if (NOISY || area.h < 60 || area.w < 120) return null; const n = ink(r, area, bg, 2); const bands = runs(n.rows, 1); if (!bands.length || bands.length > 60) return null; const out: { band: [number, number]; cards: Box[] }[] = []; let any = false;
  for (const band of bands) {
    if (band[1] - band[0] < 50) { out.push({ band, cards: [] }); continue; } const strip = inside(area, [0, area.w], band); const pieces = runs(ink(r, strip, bg, 2).cols, 1); if (!pieces.length || pieces.length > 8) { out.push({ band, cards: [] }); continue; }
    const cards = pieces.map((c) => { const b = inside(strip, c, [0, strip.h]); const v = runs(ink(r, b, bg, 2).rows, b.h)[0]!; const own = inside(b, [0, b.w], v); const card = shadowed(r, own, bg); return card && card.w > 60 && card.h > 40 ? own : null; });
    if (cards.every((c) => c !== null)) { any = true; out.push({ band, cards }); } else out.push({ band, cards: [] });
  }
  if (!any) return null; const box = around(out.filter((x) => x.cards.length).flatMap((x) => x.cards)); const whole: Block[] = []; let rest: [number, number] | null = null; const flush = (): void => { if (rest) { const b = parse(r, inside(area, [0, area.w], rest), bg, depth + 1); if (b) whole.push(...(b.kind === 'stack' ? b.children : [b])); } rest = null; };
  const made = out.map((x) => x.cards.map((c) => { const f = boxed(r, c, bg, true); return f ? asBlock(r, f, bg, depth) : null; })); if (made.flat().some((x) => x === null)) return null;
  out.forEach((x, i) => { if (!x.cards.length) { rest = rest ? [(rest as [number, number])[0], x.band[1]] : [...x.band]; return; } flush(); const children = made[i] as Block[]; const last = whole.at(-1); const b = around(children.map((c) => c.box));
    // Rows of cards under each other are one grid.
    if (last && (last.kind === 'grid' || last.kind === 'row') && last.children.every((c) => c.shadow) && (last.columns ?? last.children.length) >= children.length && Math.abs(last.children[0]!.box.x - children[0]!.box.x) < 4) { last.kind = 'grid'; last.columns = last.columns ?? last.children.length; last.children.push(...children); last.box = around([last.box, b]); return; }
    whole.push(children.length > 1 ? { kind: 'row', box: b, bg, children } : children[0]!); }); flush();
  return whole.length > 1 ? { kind: 'stack', box: around([box, ...whole.map((x) => x.box)]), bg, children: whole } : whole[0] ?? null;
}
const asBlock = (r: Raster, s: Found, bg: Rgb, depth: number): Block => {
  const { box } = s; const child = parse(r, shrink(s.inner, (s.border ? 3 : 1) + (NOISY ? 2 : 0) + Math.round(Math.min(s.radius, Math.min(box.w, box.h) / 2) * 0.35)), s.fill, depth + 1); const children: Block[] = [];
  if (s.media) children.push({ kind: 'image', box: s.media, bg, children: [] }); if (child) children.push(child);
  return { kind: 'surface', box: s.box, bg: s.fill, children, radius: s.radius, ...(s.shadow ? { shadow: s.shadow } : {}), ...(s.border ? { border: s.border, thick: s.thick ?? 1 } : {}) };
};
/** A card, button or field: a box with its own even color or outline. It may start with a picture. */
function surface(r: Raster, b: Box, bg: Rgb): Found | null {
  // Compression smears a few pixels around a box, so its real edge can be a little further in.
  if (NOISY) { const c = crisp(r, b); if (c) for (let i = 0; i < 3; i++) { const f = boxed(r, shrink(c, i), bg); if (f) return f; } }
  for (let i = 0; i <= (NOISY ? 4 : 0); i++) { const f = boxed(r, shrink(b, i), bg); if (f) return f; } return null;
}
function boxed(r: Raster, b: Box, bg: Rgb, soft = false): Found | null {
  if (b.w < 24 || b.h < 18) return null; const own = soft ? null : ink(r, b, bg); if (own && (runs(own.rows, 3).length > 1 || runs(own.cols, 3).length > 1)) return null;
  const outer = edge(r, b, 0); const rim = mode([...outer.top, ...outer.right, ...outer.bottom, ...outer.left]); const inset = Math.min(4, Math.floor(b.h / 6));
  const deep = edge(r, b, inset); const all = [...deep.top, ...deep.right, ...deep.bottom, ...deep.left]; const fill = mode(all);
  const sides4 = [outer.top, outer.right, outer.bottom, outer.left].map(mode); // One side may fall between two pixels and look paler.
  const outlined = (rim.share > 0.9 || (rim.share > 0.4 && sides4.every((x) => x.share > 0.9 && !near(x.color, bg, 12)))) && !near(rim.color, bg, 8) && !near(rim.color, fill.color, 8) && fill.share > 0.45 && !(between(rim.color, bg, fill.color) && !near(bg, fill.color, 8));
  if (soft || (!outlined && (near(fill.color, bg, 7) || fill.share < 0.45))) {
    const card = shadowed(r, b, bg); if (!card) return null; const e = edge(r, card, 3); const m = mode([...e.top, ...e.right, ...e.bottom, ...e.left]); if (m.share < 0.5) return null;
    let missing = 0; const at = Math.floor(Math.min(40, card.w / 2, card.h / 2)); for (let y = 0; y < at; y++) { let x = 0; while (x < at && !near(px(r, card.x + x, bottom(card) - 1 - y), m.color, 1)) x++; if (!x) break; missing += x - 0.6; } const radius = Math.round(Math.sqrt(missing / 0.232));
    return { box: card, fill: m.color, radius: radius < 2 ? 0 : Math.min(radius, at), inner: card, media: null, shadow: shadowOf(r, b, card, bg) };
  }
  const same = (l: Rgb[]): number => l.filter((c) => near(c, fill.color, 12)).length / l.length;
  const sides = { top: same(deep.top), right: same(deep.right), bottom: same(deep.bottom), left: same(deep.left) };
  let media: Box | null = null; const w = outlined ? 1 : 0; const inner = { x: b.x + w, y: b.y + w, w: b.w - 2 * w, h: b.h - 2 * w };
  if ((b.h > 90 || !outlined) && Object.values(sides).some((s) => s < 0.9)) {
    // A picture that fills one side of the card. The other sides keep the color of the card.
    if (sides.bottom > 0.9 && sides.top < 0.6 && b.h > 120) {
      let y = bottom(b) - 1 - inset; const step = (at: number): boolean => near(px(r, b.x + inset, at), fill.color, 12) && near(px(r, right(b) - 1 - inset, at), fill.color, 12);
      while (y > b.y && step(y)) y--;
      if (bottom(b) - y < b.h * 0.15) return null; media = { x: inner.x, y: inner.y, w: inner.w, h: y + 1 - inner.y };
      inner.h -= media.h; inner.y += media.h;
    } else if (b.w > 240 && sides.left !== sides.right && Math.max(sides.left, sides.right) > 0.9 && Math.min(sides.left, sides.right) < 0.6) {
      const leftMedia = sides.left < sides.right; let x = leftMedia ? right(b) - 1 - inset : b.x + inset; const step = (at: number): boolean => near(px(r, at, b.y + inset), fill.color, 12) && near(px(r, at, bottom(b) - 1 - inset), fill.color, 12);
      while (x > b.x && x < right(b) - 1 && step(x)) x += leftMedia ? -1 : 1;
      media = leftMedia ? { x: inner.x, y: inner.y, w: x + 1 - inner.x, h: inner.h } : { x, y: inner.y, w: right(inner) - x, h: inner.h };
      if (leftMedia) inner.x += media.w; inner.w -= media.w; if (inner.w < b.w * 0.15) return null;
    } else return null;
  }
  const solid = outlined ? rim.color : fill.color; const radius = cornerRadius(r, b, bg, solid, Boolean(media), outlined);
  let thick = 1; if (outlined) while (thick < 12 && near(px(r, b.x + thick, b.y + (b.h >> 1)), rim.color, 12)) thick++;
  return { box: b, fill: fill.color, ...(outlined ? { border: rim.color, thick } : {}), radius, inner, media };
}

const inside = (o: Box, x: [number, number], y: [number, number]): Box => ({ x: o.x + x[0], y: o.y + y[0], w: x[1] - x[0], h: y[1] - y[0] });
const isLine = (b: Block): boolean => b.kind === 'text';
/** Two lines of one paragraph: close together, the same height, and aligned at the left or in the middle. */
function continues(a: Block, lastHeight: number, b: Block): boolean {
  if (!isLine(a) || !isLine(b)) return false; const gap = b.box.y - bottom(a.box); const big = Math.max(lastHeight, b.box.h); const small = Math.min(lastHeight, b.box.h);
  const aligned = Math.abs(a.box.x - b.box.x) <= Math.max(4, big * 0.25) || Math.abs(a.box.x + a.box.w / 2 - b.box.x - b.box.w / 2) <= Math.max(4, big * 0.3);
  return aligned && gap < big * 1.05 && small > big * 0.6;
}

function parse(r: Raster, area: Box, bg: Rgb, depth = 0): Block | null {
  const soft = depth < 6 ? shadowCards(r, area, bg, depth) : null; if (soft) return soft; const t = tight(r, area, bg); if (!t) return null; const { box } = t; const leaf = (kind: Block['kind']): Block => ({ kind, box, bg, children: [] });
  if (box.w * box.h < 12) return null;
  // The soft edge of a shadow is not a dividing line.
  if (box.h <= 6 && box.w > 40) return Math.max(...px(r, box.x + (box.w >> 1), box.y + (box.h >> 1)).map((c, k) => Math.abs(c - bg[k]!))) < 20 && box.w < r.w * 0.95 ? null : leaf('line'); if (box.w <= 4 && box.h > 30) return leaf('line');
  if (depth > 14) return leaf('image');
  // Two buttons can be so close that only a sliver of background is between them.
  const pieces = runs(t.cols, 1); if (pieces.length > 1 && pieces.length < 9 && runs(t.rows, 5).length > 1) { const grid = asGrid(r, box, bg, t.rows, pieces, depth); if (grid && grid.children.every((c) => c.kind === 'surface')) return grid; }
  if (pieces.length > 1 && pieces.length < 7) { const l = pieces.map((c) => inside(box, c, [0, box.h])); if (l.every((c) => surface(r, c, bg))) return { kind: 'row', box, bg, children: l.map((c) => parse(r, c, bg, depth + 1)).filter((x) => x !== null) }; }
  const s = surface(r, box, bg); if (s) return asBlock(r, s, bg, depth);
  const card = pictureCard(r, box, bg, t.rows, depth); if (card) return card;
  if (t.density > 0.78 && Math.min(box.w, box.h) >= 36) return leaf('image');
  // Words are closer together than columns are. The space between words grows with the letters.
  const lines = runs(t.rows, 1); const single = lines.length === 1 || Math.max(...lines.map((l) => l[1] - l[0])) > box.h * 0.8;
  const letters = (): number => { const l = runs(t.cols, 5).map((c) => tight(r, inside(box, c, [0, box.h]), bg)?.box.h ?? 0).sort((a, b) => a - b); return l[l.length >> 1]!; };
  const wide = single && box.h < 90 ? Math.max(18, letters() * 0.72) : box.h > 150 ? 13 : 18; const columns = runs(t.cols, wide);
  // A heading above a set of cards: the cards show more columns than the whole does, so rows come first.
  const count = (l: [number, number]): number => runs(ink(r, inside(box, [0, box.w], l), bg).cols, wide).length; const chunks = runs(t.rows, 15).filter((l) => l[1] - l[0] > 4);
  const lead = (l: [number, number]): boolean => { const x = tight(r, inside(box, [0, box.w], l), bg)?.box; return Boolean(x) && (Math.abs(x!.x + x!.w / 2 - box.x - box.w / 2) < box.w * 0.02 || (columns.length > 2 && x!.x - box.x < 6)); };
  if (chunks.length > 1 && box.h > 90 && (chunks.some((l) => l[1] - l[0] >= 60 && count(l) > columns.length) || (columns.length > 1 && count(chunks[0]!) < columns.length && lead(chunks[0]!) && chunks.slice(1).some((l) => l[1] - l[0] >= 60 && count(l) === columns.length)))) {
    const groups: [number, number][] = []; let n = 0;
    for (const l of chunks) { const g = groups.at(-1); const own = count(l); const joint = g ? count([g[0], l[1]]) : 0; if (g && joint > 1 && n >= own && joint >= n) g[1] = l[1]; else { groups.push([...l]); n = own; } }
    if (groups.length > 1) { const children = groups.map((l) => parse(r, inside(box, [0, box.w], l), bg, depth + 1)).filter((x) => x !== null); return { kind: 'stack', box, bg, children: children.flatMap((c) => (c.kind === 'stack' ? c.children : [c])) }; }
  }
  if (columns.length > 1) {
    const grid = asGrid(r, box, bg, t.rows, columns, depth); if (grid) return grid;
    const children = columns.map((c) => parse(r, inside(box, c, [0, box.h]), bg, depth + 1)).filter((x) => x !== null);
    return children.length > 1 ? { kind: 'row', box, bg, children } : children[0] ?? null;
  }
  if (lines.length > 1) {
    const out: Block[] = []; const last = new Map<Block, number>();
    // The dot of an "i" is a row of its own in short words.
    const merged: [number, number][] = []; for (const l of lines) { const p = merged.at(-1); if (p && (l[1] - l[0] < 5 || p[1] - p[0] < 5) && l[0] - p[1] < 5 && l[1] - p[0] < 60) p[1] = l[1]; else merged.push([...l]); }
    if (merged.length === 1) return leaf('text');
    for (const l of merged) {
      const b = parse(r, inside(box, [0, box.w], l), bg, depth + 1); if (!b) continue; const p = out.at(-1);
      if (p && continues(p, last.get(p)!, b)) { p.box = around([p.box, b.box]); last.set(p, b.box.h); } else { out.push(b); last.set(b, b.box.h); }
    }
    return out.length > 1 ? { kind: 'stack', box, bg, children: out } : out[0] ?? null;
  }
  if (box.h > 130) return leaf('image');
  // A symbol in front of words is taller than the letters and stands apart.
  const first = runs(t.cols, Math.max(5, Math.round(box.h * 0.18)))[0]!; const rest = first[1] < box.w ? tight(r, inside(box, [first[1], box.w], [0, box.h]), bg) : null; const w = first[1] - first[0];
  if (rest && rest.box.w > box.h * 1.5 && w > box.h * 0.7 && w < box.h * 1.6 && box.h > rest.box.h * 1.3) return { kind: 'row', box, bg, children: [{ kind: 'image', box: inside(box, first, [0, box.h]), bg, children: [] }, { kind: 'text', box: rest.box, bg, children: [] }] };
  return leaf('text');
}
const shrink = (b: Box, n: number): Box => ({ x: b.x + n, y: b.y + n, w: Math.max(1, b.w - 2 * n), h: Math.max(1, b.h - 2 * n) });
/** A card whose outline is too faint to follow all around: a picture as wide as the card, with text below it. */
function pictureCard(r: Raster, box: Box, bg: Rgb, rows: Uint32Array, depth: number): Block | null {
  if (box.h < 110 || box.w < 120) return null; let y = 3; while (y < box.h && rows[y]! > box.w * 0.85) y++; if (y < 40 || box.h - y < 24) return null;
  let rest = 0; for (let i = y; i < box.h; i++) rest += rows[i]!; if (rest / ((box.h - y) * box.w) > 0.45) return null;
  const line: Rgb[] = []; for (let i = y + 6; i < box.h - 8; i++) { let best = px(r, box.x, box.y + i); for (let x = 1; x < 3; x++) { const c = px(r, box.x + x, box.y + i); if (Math.abs(c[1] - bg[1]) > Math.abs(best[1] - bg[1])) best = c; } line.push(best); }
  const rim = mode(line); const outlined = line.length > 12 && rim.share > 0.8 && !near(rim.color, bg, 9); const side = outlined ? 4 : 0; const low = { x: box.x + side, y: box.y + y + 2, w: box.w - 2 * side, h: box.h - y - 2 - side / 2 }; const child = parse(r, low, bg, depth + 1); if (!child) return null; const edge1 = outlined ? 1 : 0; const media: Block = { kind: 'image', box: { x: box.x + edge1, y: box.y + edge1, w: box.w - 2 * edge1, h: y - edge1 }, bg, children: [] };
  return outlined ? { kind: 'surface', box, bg, border: rim.color, thick: 1, radius: cornerRadius(r, box, bg, rim.color, true, true), children: [media, child] } : { kind: 'stack', box, bg, children: [media, ...(child.kind === 'stack' ? child.children : [child])] };
}
/** Several rows of the same columns, such as six cards in two rows. */
function asGrid(r: Raster, box: Box, bg: Rgb, rows: Uint32Array, columns: [number, number][], depth: number): Block | null {
  const lines = runs(rows, 9).filter((l) => l[1] - l[0] >= 80); if (lines.length < 2 || lines.length !== runs(rows, 9).length) return null;
  const heights = lines.map((l) => l[1] - l[0]); if (Math.max(...heights) > Math.min(...heights) * 1.6) return null;
  const children = lines.flatMap((l) => columns.map((c) => parse(r, inside(box, c, l), bg, depth + 1))).filter((x) => x !== null);
  return children.every((c) => c.kind === 'surface' || c.kind === 'image' || c.kind === 'stack') ? { kind: 'grid', box, bg, children, columns: columns.length } : null;
}

/** The edges of a card or button without the smear that compression leaves around them: the place where the color becomes even. */
function crisp(r: Raster, b: Box): Box | null {
  if (b.w < 50 || b.h < 26) return null; const T = [0.3, 0.5, 0.7]; const X = (t: number): number => Math.round(b.x + (b.w - 1) * t); const Y = (t: number): number => Math.round(b.y + (b.h - 1) * t);
  const find = (at: (i: number, t: number) => Rgb): number => { const l = T.map((t) => { for (let i = 0; i < 16; i++) if ([1, 2, 3].every((k) => near(at(i + k, t), at(i, t), 9)) && i + 3 < Math.min(b.w, b.h) / 2) return i; return 99; }); return l.sort((a, c) => a - c)[1]!; };
  const [x, w, y, h] = [find((i, t) => px(r, b.x + i, Y(t))), find((i, t) => px(r, right(b) - 1 - i, Y(t))), find((i, t) => px(r, X(t), b.y + i)), find((i, t) => px(r, X(t), bottom(b) - 1 - i))]; return Math.max(x, w, y, h) > 90 ? null : { x: b.x + x, y: b.y + y, w: b.w - x - w, h: b.h - y - h };
}
/** The background of a band in a compressed picture. Nearly white and nearly grey are taken as white and grey. */
function clean(r: Raster, b: Box): Rgb {
  const l: Rgb[] = []; for (let y = b.y + 4; y < bottom(b) - 4; y += 3) for (const x of [2, 5, 9, 13]) l.push(px(r, x, y), px(r, r.w - 1 - x, y)); const c = mode(l).color; if (Math.max(...c) - Math.min(...c) > 6) return c;
  const v = Math.round((c[0] + c[1] + c[2]) / 3); return v > 251 ? [255, 255, 255] : [v, v, v];
}
/** Bands of the page that reach from one edge to the other. */
export function sections(r: Raster, noisy = false): Section[] {
  NOISY = noisy; TOLERANCE = noisy ? 15 : 14;
  const side = Math.max(2, Math.round(r.w * 0.004)); const row: (Rgb | null)[] = [];
  for (let y = 0; y < r.h; y++) { const l: Rgb[] = []; for (let x = 0; x < side; x++) l.push(px(r, x, y), px(r, r.w - 1 - x, y)); const m = mode(l); row.push(m.share > 0.95 ? m.color : null); }
  const cuts: { from: number; to: number; color: Rgb | null }[] = [];
  for (let y = 0; y < r.h; y++) { const p = cuts.at(-1); const c = row[y]!; if (p && ((c === null && p.color === null) || (c && p.color && near(c, p.color, 5)))) p.to = y + 1; else cuts.push({ from: y, to: y + 1, color: c }); }
  // A thin line, or a few uneven rows inside a photo, is not a section.
  const bands: typeof cuts = [];
  for (const c of cuts) { const p = bands.at(-1); if (p && (c.to - c.from < 24 || (p.color && c.color && near(p.color, c.color, 5)) || (p.color === null && c.color === null))) p.to = c.to; else bands.push({ ...c }); }
  // The first row of a section can be a mix of two colors.
  for (const b of bands) { const c = row[(b.from + b.to) >> 1]; if (b.color && c && near(c, b.color, 5)) b.color = c; }
  const out: Section[] = [];
  for (const [i, b] of bands.entries()) {
    const box = { x: 0, y: b.from, w: r.w, h: b.to - b.from }; if (!b.color) { out.push({ box, bg: [255, 255, 255], photo: true, content: null }); continue; }
    if (NOISY) b.color = clean(r, box);
    // Sections with the same background are told apart by the wide space between them. Compression smears the edge of a section into the next one.
    const n = ink(r, box, b.color); if (NOISY) for (const [from, to] of runs(n.rows, 1)) if (to <= 9 || from >= box.h - 9) n.rows.fill(0, from, to); const parts = runs(n.rows, 88); if (!parts.length) { const p = out.at(-1); if (p && (i < bands.length - 1 || near(p.bg, b.color, 5))) p.box.h += box.h; continue; }
    let from = 0; parts.forEach((p, k) => { const next = parts[k + 1]; const to = next ? Math.round((p[1] + next[0]) / 2) : box.h; const part = { x: 0, y: box.y + from, w: r.w, h: to - from }; from = to; out.push({ box: part, bg: b.color!, photo: false, content: parse(r, NOISY ? { ...part, y: box.y + p[0], h: p[1] - p[0] } : part, b.color!) }); });
  }
  return out;
}

/** Pieces of one drawing are put back together when no text is among them. */
export function joinPictures(b: Block): Block {
  const [a, l] = b.children; if (b.kind === 'stack' && b.children.length === 2 && a!.kind === 'text' && l!.kind === 'line' && Math.abs(a!.box.w - l!.box.w) < 12 && l!.box.y - bottom(a!.box) < 18) return { ...a!, underline: l!.box };
  b.children = b.children.map(joinPictures); if (b.kind !== 'stack' && b.kind !== 'row') return b;
  const small = b.children.every((c) => c.kind === 'image' || c.kind === 'line'); if (!small || b.children.length < 2) return b;
  const gap = Math.max(...b.children.slice(1).map((c, i) => (b.kind === 'row' ? c.box.x - right(b.children[i]!.box) : c.box.y - bottom(b.children[i]!.box))));
  return gap < 14 ? { ...b, kind: 'image', children: [] } : b;
}
