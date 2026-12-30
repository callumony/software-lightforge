/** Builds a small brand palette from the colors in use. Colors are compared in OKLab, where equal distances look equally different. */
import type { Block, Box, Raster, Rgb } from './segment.ts';
import { px } from './segment.ts';

export type Kind = 'page' | 'surface' | 'text' | 'heading' | 'button' | 'label' | 'link' | 'border';
/** One color that was measured. `weight` is an area in pixels for fills and a number of letters for text. `on` is the color behind it. */
export interface Use { rgb: Rgb; kind: Kind; weight: number; sure: boolean; on?: Rgb }
type Lab = [number, number, number];

export const hex = (c: Rgb): string => `#${c.map((v) => v.toString(16).padStart(2, '0')).join('')}`;
const linear = (v: number): number => { const x = v / 255; return x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; };
export function lab(c: Rgb): Lab {
  const [r, g, b] = c.map(linear) as Lab; const l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b); const m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b); const s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
  return [0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s, 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s, 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s];
}
export const distanceOf = (a: Rgb, b: Rgb): number => { const x = lab(a); const y = lab(b); return Math.hypot(x[0] - y[0], x[1] - y[1], x[2] - y[2]); };
const chroma = (c: Rgb): number => { const [, a, b] = lab(c); return Math.hypot(a, b); };
const light = (c: Rgb): number => lab(c)[0];
const luminance = (c: Rgb): number => { const [r, g, b] = c.map(linear) as Lab; return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
export const contrast = (a: Rgb, b: Rgb): number => { const x = luminance(a); const y = luminance(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
export const mix = (a: Rgb, b: Rgb, t: number): Rgb => a.map((v, k) => Math.round(v + (b[k]! - v) * t)) as Rgb;

/** The main colors of an area, found by grouping similar pixels. The largest group comes first. */
export function dominant(r: Raster, boxes: Box[]): { rgb: Rgb; weight: number }[] {
  const bins = new Map<number, [number, number, number, number]>(); const area = boxes.reduce((n, b) => n + b.w * b.h, 0); const step = Math.max(1, Math.round(Math.sqrt(area / 60000)));
  for (const b of boxes) for (let y = b.y; y < Math.min(r.h, b.y + b.h); y += step) for (let x = b.x; x < Math.min(r.w, b.x + b.w); x += step) { const c = px(r, x, y); const k = ((c[0] >> 3) << 10) | ((c[1] >> 3) << 5) | (c[2] >> 3); const n = bins.get(k); if (n) { n[0] += c[0]; n[1] += c[1]; n[2] += c[2]; n[3]++; } else bins.set(k, [...c, 1]); }
  const groups: { rgb: Rgb; at: Lab; weight: number }[] = [];
  for (const [a, b, c, n] of [...bins.values()].sort((x, y) => y[3] - x[3])) { const rgb = [a, b, c].map((v) => Math.round(v / n)) as Rgb; const at = lab(rgb); const g = groups.find((q) => Math.hypot(q.at[0] - at[0], q.at[1] - at[1], q.at[2] - at[2]) < 0.09); if (g) g.weight += n; else if (groups.length < 40) groups.push({ rgb, at, weight: n }); }
  return groups.map((g) => ({ rgb: g.rgb, weight: g.weight * step * step })).sort((a, b) => b.weight - a.weight);
}

const ROLES = ['primary', 'secondary', 'accent', 'background', 'surface', 'text', 'muted', 'border'] as const;
interface Tone { rgb: Rgb; sure: boolean; uses: Use[]; total: number }
export class Palette {
  /** Variable names and colors, in the order in which they are shown. */
  readonly vars: [string, Rgb][] = [];
  /** Roles that the picture has no color for. */
  readonly derived: string[] = []; private readonly tones: Tone[] = [];

  constructor(uses: Use[], photos: { rgb: Rgb; weight: number }[]) {
    // A color that was measured on whole pixels is exact. Thin letters are close to it, so they take the exact one.
    const rank = (u: Use): number => (u.sure ? 1e9 : 0) + u.weight; for (const u of [...uses].sort((a, b) => rank(b) - rank(a))) { const t = this.near(u.rgb, u.sure ? 0.012 : 0.06); if (t) { t.uses.push(u); t.total += u.weight; } else this.tones.push({ rgb: u.rgb, sure: u.sure, uses: [u], total: u.weight }); }
    const sum = (t: Tone, ...k: Kind[]): number => t.uses.reduce((a, u) => a + (k.includes(u.kind) ? u.weight : 0), 0); const taken: Rgb[] = []; const set = new Map<string, Rgb>();
    const best = (score: (t: Tone) => number): Rgb | null => { let top: Tone | null = null; let v = 0; for (const t of this.tones) { const s = score(t); if (s > v && !taken.includes(t.rgb)) { top = t; v = s; } } return top?.rgb ?? null; };
    const put = (role: string, c: Rgb | null, or: () => Rgb): void => { let v = c; if (!v) { v = or(); this.derived.push(role); while ([...taken, ...this.tones.map((t) => t.rgb)].some((x) => hex(x) === hex(v!))) { const k = v.findIndex((x) => x > 0); v = v.map((x, i) => (i === Math.max(0, k) ? (x ? x - 1 : 1) : x)) as Rgb; } } taken.push(v); set.set(role, v); };
    const apart = (c: Rgb, d: number, l: Rgb[] = taken): boolean => l.every((x) => distanceOf(x, c) > d); const strong = (c: Rgb): boolean => chroma(c) > 0.045 && light(c) < 0.93; const photo = (d: number): Rgb | null => photos.find((p) => chroma(p.rgb) > 0.07 && light(p.rgb) > 0.3 && light(p.rgb) < 0.88 && apart(p.rgb, d))?.rgb ?? null;

    // A strong color behind one large section is rarely the background of the whole site.
    put('background', best((t) => sum(t, 'page') / (1 + 8 * chroma(t.rgb))), () => [255, 255, 255]); const back = set.get('background')!; const same = (u: Use): boolean => !u.on || luminance(u.on) > 0.2 === luminance(back) > 0.2;
    put('text', best((t) => t.uses.reduce((a, u) => a + (same(u) && contrast(t.rgb, back) > 3 ? (u.kind === 'text' ? u.weight : u.kind === 'heading' ? u.weight * 0.5 : 0) : 0), 0)), () => (luminance(back) > 0.2 ? [34, 34, 34] : [240, 240, 240])); const text = set.get('text')!;
    const page = uses.reduce((a, u) => a + (u.kind === 'page' ? u.weight : 0), 1); const presence = (t: Tone): number => (sum(t, 'button') > 0 ? 6 + sum(t, 'button') / 2e4 : 0) + (sum(t, 'link') > 0 ? 2 : 0) + (sum(t, 'page') / page) * (strong(t.rgb) ? 14 : 4) + (sum(t, 'surface') / page) * 3 + (sum(t, 'heading') > 0 ? 1 : 0) + Math.min(1.5, sum(t, 'text') / 200) + (sum(t, 'border') > 0 ? 0.3 : 0);
    put('primary', best((t) => (strong(t.rgb) ? presence(t) : 0)) ?? best((t) => (sum(t, 'button') > 0 && apart(t.rgb, 0.05) ? presence(t) : 0)), () => photo(0.1) ?? mix(text, [60, 90, 200], 0.6)); const main = set.get('primary')!;
    put('muted', best((t) => (chroma(t.rgb) < 0.08 && contrast(t.rgb, back) < contrast(text, back) && contrast(t.rgb, back) > 2 ? t.uses.reduce((a, u) => a + ((u.kind === 'text' || u.kind === 'heading') && same(u) ? u.weight : 0), 0) : 0)), () => mix(text, back, 0.32));
    put('accent', best((t) => (strong(t.rgb) && chroma(t.rgb) > 0.06 && apart(t.rgb, 0.1) ? presence(t) : 0)) ?? photo(0.12), () => mix(main, light(main) > 0.6 ? [0, 0, 0] : [255, 255, 255], 0.35));
    put('secondary', best((t) => (light(t.rgb) < 0.9 && apart(t.rgb, 0.06) && (sum(t, 'page', 'surface', 'button', 'link') > 0 || (sum(t, 'heading') > 0 && strong(t.rgb))) ? presence(t) : 0)) ?? photo(0.12), () => mix(main, text, 0.45));
    put('surface', best((t) => (apart(t.rgb, 0.002) && luminance(t.rgb) > 0.2 === luminance(back) > 0.2 ? sum(t, 'surface') * 1.5 + sum(t, 'page') : 0)), () => mix(back, main, 0.05));
    put('border', best((t) => sum(t, 'border')), () => mix(back, text, 0.14));
    for (const r of ROLES) this.vars.push([`--color-${r}`, set.get(r)!]);
    const extra: Rgb[] = this.tones.filter((t) => !taken.includes(t.rgb)).sort((a, b) => presence(b) + sum(b, 'label') / 50 - presence(a) - sum(a, 'label') / 50).map((t) => t.rgb).slice(0, 4); for (const p of photos) if (extra.length < 4 && p.weight > (photos[0]?.weight ?? 0) * 0.12 && apart(p.rgb, 0.1, [...taken, ...extra])) extra.push(p.rgb); extra.forEach((c, i) => this.vars.push([`--color-extra-${i + 1}`, c]));
  }
  private near(c: Rgb, d: number): Tone | null { let best: Tone | null = null; let v = d; for (const t of this.tones) { const x = distanceOf(t.rgb, c); if (x < v) { best = t; v = x; } } return best; }
  /** The color of the design that a measured color belongs to. */
  exact(c: Rgb): Rgb { return this.near(c, 0.06)?.rgb ?? c; }
  css(c: Rgb): string { const e = hex(this.exact(c)); const v = this.vars.find(([, x]) => hex(x) === e); return v ? `var(${v[0]})` : e; }
}
/** Pictures inside a design, whose colors do not belong to the design itself. */
export function photosIn(b: Block, out: Box[] = []): Box[] { if (b.kind === 'image' && b.box.w * b.box.h > 6000) out.push(b.box); for (const c of b.children) photosIn(c, out); return out; }
