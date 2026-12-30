/** Extracts presets and global styles for theme.json and records which declarations they replace. */
import * as csstree from 'css-tree';
import type { PaletteChange } from '../../contracts/types.ts';
import { findRoles, format, parse, ROLES, sort, type ColorUse } from '../../../wp/site-tools/src/brand-admin/palette.js';
import type { Element } from '../model/dom.ts';
import { classesOf } from '../model/dom.ts';
import type { Site } from '../model/site.ts';
import type { Mapping } from '../mapping/map.ts';
import { expandBox, toPx, type Rule } from './css.ts';
import { applyPalette, isPalette } from './palette.ts';

export interface FontFace { family: string; weight: string; style: string; asset: string; unicodeRange?: string; stretch?: string }
export interface Tokens {
  colors: { slug: string; name: string; color: string }[]; gradients: { slug: string; name: string; gradient: string }[]; shadows: { slug: string; name: string; shadow: string }[];
  fonts: { slug: string; name: string; fontFamily: string; faces: FontFace[] }[]; sizes: { slug: string; name: string; size: string }[]; spacing: { slug: string; name: string; size: string }[];
  layout: { contentSize: string; wideSize: string }; aliases: Map<string, string>; styles: Record<string, unknown>;
  /** Declarations moved to theme.json, by rule id. */
  moved: Map<number, Set<string>>;
  /** Where the page uses its colours: a slug, or a colour that is not in the palette. */
  use: ColorUse;
  /** Rewrites literal values to preset variables. */
  value(prop: string, v: string): string;
  /** Makes the owner's colour changes in a stylesheet of the source, so both can still be compared. Null without changes. */
  repaint: ((css: string) => string) | null;
}

const NAMED = /^(#[0-9a-f]{3,8}|(?:rgb|hsl|hwb|lab|lch|oklab|oklch|color)a?\([^()]*\)|white|black|red|green|blue|gray|grey|silver|maroon|navy|teal|orange|purple|yellow|pink|brown|beige|ivory|gold|tomato|coral|salmon|crimson|indigo|violet)$/i;
/** WordPress splits letters from digits when it builds a preset's variable name, so slugs are stored already split. */
export const slug = (s: string): string => s.toLowerCase().replace(/^--/, '').replace(/^(color|colour|clr|c|font|ff|shadow)-/, '').replace(/[^a-z0-9]+/g, '-').replace(/([a-z])(\d)/g, '$1-$2').replace(/(\d)([a-z])/g, '$1-$2').replace(/^-|-$/g, '') || 'x';
const WORDS: Record<string, string> = { bg: 'background', fg: 'text', txt: 'text', btn: 'button', alt: 'alternate', clr: 'color' };
const title = (s: string): string => { const t = s.split('-').map((w) => WORDS[w] ?? w).join(' '); return t.charAt(0).toUpperCase() + t.slice(1); };
export function normColor(c: string): string {
  const x = c.trim().toLowerCase().replace(/\s*,\s*/g, ',').replace(/\s+/g, ' ');
  const h = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/.exec(x);
  return h ? `#${h[1]}${h[1]}${h[2]}${h[2]}${h[3]}${h[3]}` : x === 'white' ? '#ffffff' : x === 'black' ? '#000000' : x;
}
/** A plain name for a colour that the source left unnamed, such as "Pale green". */
export function describe(c: string): string {
  const rgb = parse(c); const h = rgb && /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/.exec(format(rgb));
  if (!h) return 'Color';
  const [r, g, b] = h.slice(1).map((x) => parseInt(x, 16) / 255) as [number, number, number];
  const max = Math.max(r, g, b); const min = Math.min(r, g, b); const l = (max + min) / 2; const d = max - min;
  if (l > 0.985) return 'White';
  if (l < 0.02) return 'Black';
  const sat = d === 0 ? 0 : d / (1 - Math.abs(2 * l - 1));
  const tone = l > 0.85 ? 'Pale' : l > 0.65 ? 'Light' : l < 0.25 ? 'Dark' : '';
  const hue = d === 0 ? 0 : ((max === r ? (g - b) / d : max === g ? (b - r) / d + 2 : (r - g) / d + 4) * 60 + 360) % 360;
  const name = sat < 0.08 ? 'grey' : ([[15, 'red'], [45, 'orange'], [70, 'yellow'], [165, 'green'], [195, 'teal'], [255, 'blue'], [290, 'purple'], [340, 'pink'], [361, 'red']] as [number, string][]).find(([m]) => hue < m)![1];
  const s = `${tone} ${name}`.trim();
  return s.charAt(0).toUpperCase() + s.slice(1);
}
const COLOR_IN = /#[0-9a-f]{3,8}\b|(?:rgb|hsl|hwb|oklch|oklab)a?\([^()]*\)|\b(?:white|black)\b/gi;
/** Colours up to three steps apart in every channel look the same. The comparison with the source allows as much. */
const same = (a: string, b: string): boolean => { const [x, y] = [parse(a), parse(b)]; return Boolean(x && y) && x!.every((v, i) => Math.abs(v - y![i]!) <= 3.5 / 255); };
/** When several roles have one colour, the property tells which of them is meant. */
const PREFER: [RegExp, string[]][] = [[/^(color|fill|text-decoration)/, ['text', 'muted', 'primary']], [/^background/, ['background', 'surface', 'primary']], [/border|outline|stroke|column-rule/, ['border', 'primary']]];
const colorVar = (s: string): string => `var(--wp--preset--color--${s})`;
const COLOR_PROPS = /color|background|border|outline|fill|stroke|shadow|text-decoration|column-rule/;

/** `palette` holds the owner's changes to the design's colours. Without it the result describes the design itself. */
export function extractTokens(site: Site, mapping: Mapping, palette: PaletteChange | null = null): Tokens {
  const sheet = site.sheet;
  const roots = sheet.rules.filter((r) => !r.media.length && r.selectors.every((s) => /^(:root|html|\*)$/.test(s.text)));
  const design: Tokens['colors'] = []; const shadows: Tokens['shadows'] = []; const gradients: Tokens['gradients'] = [];
  const aliases = new Map<string, string>();
  const byColor = new Map<string, string[]>();
  const slugOf = new Map<string, string>();
  /** Adds a colour, or finds the one that looks the same. Roles always keep a colour of their own, so each can be changed alone. */
  const addColor = (s: string, name: string, c: string): string => {
    const key = normColor(c); const role = (ROLES as string[]).includes(s); const at = design.find((x) => (role ? x.slug === s : true) && (normColor(x.color) === key || same(x.color, c)));
    let k = at?.slug ?? s;
    if (!at) { for (let i = 2; design.some((x) => x.slug === k); i++) k = `${s}-${i}`; let n = name; for (let i = 2; design.some((x) => x.name === n); i++) n = `${name} ${i}`; design.push({ slug: k, name: n, color: c }); }
    const list = byColor.get(key) ?? []; if (!list.includes(k)) byColor.set(key, [...list, k]);
    return k;
  };
  const vars = roots.flatMap((r) => r.decls.filter((d) => d.prop.startsWith('--')).map((d) => ({ ...d, slug: slug(d.prop) })));
  const isRole = (d: { slug: string }): boolean => (ROLES as string[]).includes(d.slug);
  for (const d of [...vars.filter(isRole), ...vars.filter((x) => !isRole(x))]) if (NAMED.test(d.value)) slugOf.set(d.prop, addColor(d.slug, /^(x|extra)?-?\d+$/.test(d.slug) ? describe(normColor(d.value)) : title(d.slug), d.value));
  for (const d of vars) {
    if (slugOf.has(d.prop)) continue;
    if (/gradient\(/.test(d.value)) { gradients.push({ slug: d.slug, name: title(d.slug), gradient: d.value }); aliases.set(d.prop, `var(--wp--preset--gradient--${d.slug})`); }
    else if (/^(inset\s+)?-?[\d.]+(px|rem|em)?\s+-?[\d.]+(px|rem|em)?.*(rgb|hsl|#|var)/i.test(d.value)) { shadows.push({ slug: d.slug, name: title(d.slug), shadow: d.value }); aliases.set(d.prop, `var(--wp--preset--shadow--${d.slug})`); }
  }
  const count = new Map<string, number>();
  for (const r of sheet.rules) for (const d of r.decls) if (!d.prop.startsWith('--') && COLOR_PROPS.test(d.prop)) for (const m of d.value.match(COLOR_IN) ?? []) { const n = normColor(m); count.set(n, (count.get(n) ?? 0) + 1); }
  for (const [c] of [...count].sort((a, b) => b[1] - a[1]).slice(0, 12)) if (!byColor.has(c) && !/,\s*0?\.\d|\/|^#[0-9a-f]{8}$/.test(c)) { const n = describe(c); addColor(slug(n), n, c); }
  // A project copy can come from anywhere, so the changes are checked here as well.
  const change = isPalette(palette) ? palette : null; const { colors, target } = applyPalette(design, change);
  for (const [prop, s] of slugOf) aliases.set(prop, colorVar(target(s)));

  // Fonts: every declared face plus every stack in use.
  const faces: FontFace[] = [];
  for (const a of sheet.atRules) if (a.name === 'font-face') {
    const g = (p: string): string | undefined => new RegExp(`(?:^|[;{])\\s*${p}\\s*:\\s*([^;}]+)`, 'i').exec(a.css)?.[1]?.trim();
    const src = [...(g('src') ?? '').matchAll(/url\(([^)]+)\)/g)].map((m) => m[1]!.replace(/["']/g, '')).filter((u) => u.startsWith('https://liteforge.invalid/media/')).map((u) => u.split('/').pop()!);
    const best = src.sort((x, y) => Number(/\.woff2$/.test(site.assets.get(y)?.path ?? '')) - Number(/\.woff2$/.test(site.assets.get(x)?.path ?? '')))[0];
    if (best && g('font-family')) faces.push({ family: g('font-family')!.replace(/["']/g, ''), weight: g('font-weight') ?? '400', style: g('font-style') ?? 'normal', asset: best, ...(g('unicode-range') ? { unicodeRange: g('unicode-range')! } : {}), ...(g('font-stretch') ? { stretch: g('font-stretch')! } : {}) });
  }
  const fonts: Tokens['fonts'] = [];
  const cascade = site.cascade(site.pages[0]!, 1440);
  const stackKey = (v: string): string => cascade.resolve(v).replace(/["']/g, '').replace(/\s*,\s*/g, ', ').trim();
  for (const r of sheet.rules) for (const d of r.decls) if (d.prop === 'font-family' && !/^(inherit|initial|unset)$/.test(d.value)) {
    const k = stackKey(d.value);
    if (!k || fonts.some((f) => f.name === k.split(',')[0]!.trim())) continue;
    const fam = k.split(',')[0]!.trim();
    fonts.push({ slug: slug(fam), name: fam, fontFamily: cascade.resolve(d.value).replace(/'/g, '"').replace(/,(?=\S)/g, ', '), faces: faces.filter((f) => f.family.toLowerCase() === fam.toLowerCase()) });
  }
  const fontVar = (v: string): string => { const f = fonts.find((x) => x.name === stackKey(v).split(',')[0]!.trim()); return f ? `var(--wp--preset--font-family--${f.slug})` : v; };
  for (const r of roots) for (const d of r.decls) if (d.prop.startsWith('--') && /font|family|ff/.test(d.prop) && fonts.some((f) => f.name === stackKey(d.value).split(',')[0]!.trim())) aliases.set(d.prop, fontVar(d.value));

  const sizes: Tokens['sizes'] = []; const spacing: Tokens['spacing'] = [];
  const addSize = (s: string, n: string, v: string): void => { if (toPx(cascade.resolve(v)) !== null && !sizes.some((x) => x.size === v || x.slug === s)) sizes.push({ slug: s, name: n, size: cascade.resolve(v) }); };
  for (const r of sheet.rules) if (!r.media.length) for (const d of r.decls) if (d.prop === 'font-size') for (const s of r.selectors) {
    if (s.text === 'body') addSize('body', 'Body', d.value); else if (/^h[1-6]$/.test(s.text)) addSize(`heading-${s.text[1]}`, `Heading ${s.text[1]}`, d.value); else if (/^\.[\w-]+$/.test(s.text)) addSize(slug(s.text.slice(1)), title(slug(s.text.slice(1))), d.value);
  }
  const steps = new Map<number, string>();
  for (const r of sheet.rules) for (const d of r.decls) if (/^(padding|margin|gap|row-gap|column-gap)/.test(d.prop)) for (const v of expandBox(cascade.resolve(d.value))) { const px = toPx(v); if (px && px >= 4 && px <= 160) steps.set(px, v); }
  const all = [...steps].sort((a, b) => a[0] - b[0]);
  const pick = all.length > 9 ? all.filter((_, i) => i % Math.ceil(all.length / 9) === 0) : all;
  for (const [px, v] of pick) spacing.push({ slug: String(Math.round(px)), name: `${Math.round(px)} px`, size: v });

  // Container width in use most often.
  const widths = new Map<string, { n: number; pad: number }>();
  for (const [e] of mapping.targets) { const w = cascade.get(e, 'max-width'); const px = toPx(w); if (px && px >= 700 && px <= 1800) { const c = widths.get(w!) ?? { n: 0, pad: (toPx(cascade.get(e, 'padding-left')) ?? 0) * 2 }; c.n++; widths.set(w!, c); } }
  const top = [...widths].sort((a, b) => b[1].n - a[1].n)[0];
  const wide = toPx(top?.[0]) ?? 1200;
  const layout = { contentSize: `${Math.min(760, wide)}px`, wideSize: `${wide - (top?.[1].pad ?? 0)}px` };

  const value = (prop: string, v: string): string => {
    if (prop === 'font-family') return /^(inherit|initial|unset)$/.test(v) ? v : fontVar(v);
    if (!COLOR_PROPS.test(prop)) return v;
    const wanted = PREFER.find(([p]) => p.test(prop))?.[1] ?? [];
    return v.replace(COLOR_IN, (m) => { const l = byColor.get(normColor(m)); return l ? colorVar(target(wanted.find((s) => l.includes(s)) ?? l[0]!)) : m; });
  };
  for (const g of gradients) g.gradient = value('background', g.gradient);

  // Global element styles.
  const moved = new Map<number, Set<string>>();
  const styles: Record<string, any> = { color: {}, typography: {}, spacing: { padding: '0' }, elements: {}, blocks: {} };
  const colorVal = (prop: string, v: string): string => { const al = /^var\((--[\w-]+)\)$/.exec(v); return al && aliases.has(al[1]!) ? aliases.get(al[1]!)! : value(prop, v); };
  const sizeVal = (v: string): string => { const s = sizes.find((x) => x.size === cascade.resolve(v)); return s ? `var(--wp--preset--font-size--${s.slug})` : v; };
  const TYPO: Record<string, [string, (v: string) => string]> = { 'font-family': ['fontFamily', fontVar], 'font-size': ['fontSize', sizeVal], 'font-weight': ['fontWeight', (v) => v], 'font-style': ['fontStyle', (v) => v], 'line-height': ['lineHeight', (v) => v], 'letter-spacing': ['letterSpacing', (v) => v], 'text-transform': ['textTransform', (v) => v], 'text-decoration': ['textDecoration', (v) => v] };
  const put = (o: Record<string, any>, prop: string, v: string): boolean => {
    if (TYPO[prop]) { (o.typography ??= {})[TYPO[prop]![0]] = TYPO[prop]![1](v); return true; }
    if (prop === 'color') { (o.color ??= {}).text = colorVal(prop, v); return true; }
    if ((prop === 'background-color' || prop === 'background') && !/url\(|gradient|\s/.test(v.replace(/\([^)]*\)/g, ''))) { (o.color ??= {}).background = colorVal(prop, v); return true; }
    return false;
  };
  const mark = (r: Rule, p: string): void => { const s = moved.get(r.id) ?? new Set(); s.add(p); moved.set(r.id, s); };
  for (const r of sheet.rules) {
    if (r.media.length || r.scope !== null) continue;
    const names = r.selectors.map((s) => s.text);
    if (names.every((n) => n === 'body' || n === 'html,body')) { for (const d of r.decls) { if (/inherit|unset/.test(d.value)) continue; if (put(styles, d.prop, d.value) || (d.prop === 'margin' && /^0/.test(d.value))) mark(r, d.prop); } }
    else if (names.every((n) => /^h[1-6]$/.test(n))) {
      const targets = names.length >= 3 ? ['heading'] : names;
      for (const d of r.decls) for (const t of targets) if (!/inherit|unset/.test(d.value) && put((styles.elements[t] ??= {}), d.prop, d.value)) mark(r, d.prop);
    } else if (names.every((n) => n === 'a')) { for (const d of r.decls) if (!/inherit/.test(d.value) && put((styles.elements.link ??= {}), d.prop, d.value)) mark(r, d.prop); }
    else if (names.every((n) => n === 'a:hover')) { for (const d of r.decls) if (put(((styles.elements.link ??= {})[':hover'] ??= {}), d.prop, d.value)) mark(r, d.prop); }
  }
  // New buttons should look like the site's main button.
  const buttons = [...mapping.targets].filter(([, t]) => t.outer.startsWith('.wp-block-button&')).map(([e]) => e);
  const best = mostCommon(buttons);
  if (best) {
    const b: Record<string, any> = {};
    const own = cascade.own(best);
    for (const p of ['color', 'background-color', 'font-family', 'font-size', 'font-weight', 'line-height', 'letter-spacing', 'text-transform', 'text-decoration']) { const w = own.get(p); if (w && !/inherit/.test(w.value)) put(b, p, w.value); }
    const bd = own.get('border'); const m = bd && /^([\d.]+\w*)\s+(\w+)\s+(.+)$/.exec(bd.value);
    b.border = { radius: cascade.get(best, 'border-radius') ?? '0', ...(m ? { width: m[1], style: m[2], color: colorVal('border', m[3]!) } : { width: '0' }) };
    b.spacing = { padding: Object.fromEntries((['top', 'right', 'bottom', 'left'] as const).map((s) => [s, cascade.get(best, `padding-${s}`) ?? '0'])) };
    styles.elements.button = b;
  }
  const use = usedColors(styles, colors);
  return { colors: sort(colors, findRoles(colors, use)), gradients, shadows, fonts, sizes, spacing, layout, aliases, styles, moved, use, value, repaint: change ? repainter({ colors, gradients, shadows, aliases, value }) : null };
}

/** Colours of the main parts of a page, from the global styles. */
function usedColors(styles: Record<string, any>, colors: Tokens['colors']): ColorUse {
  const read = (v: unknown): string => { const s = /^var\(--wp--preset--color--([\w-]+)\)$/.exec(String(v ?? ''))?.[1]; return s && colors.some((c) => c.slug === s) ? s : parse(String(v ?? '')) ? normColor(String(v)) : ''; };
  const e = styles.elements; const all = { text: styles.color.text, background: styles.color.background, heading: e.heading?.color?.text ?? e.h1?.color?.text ?? e.h2?.color?.text, link: e.link?.color?.text, buttonText: e.button?.color?.text, buttonBackground: e.button?.color?.background };
  return Object.fromEntries(Object.entries(all).map(([k, v]) => [k, read(v)]).filter(([, v]) => v));
}

function repainter(t: Pick<Tokens, 'colors' | 'gradients' | 'shadows' | 'aliases' | 'value'>): (css: string) => string {
  const presets = new Map<string, string>([...t.colors.map((c) => [`color--${c.slug}`, c.color] as const), ...t.gradients.map((g) => [`gradient--${g.slug}`, g.gradient] as const), ...t.shadows.map((s) => [`shadow--${s.slug}`, s.shadow] as const)]);
  const plain = (v: string, depth = 0): string => v.replace(/var\(--wp--preset--((?:color|gradient|shadow)--[\w-]+)\)/g, (m, k: string) => { const p = presets.get(k); return p === undefined ? m : depth < 3 ? plain(p, depth + 1) : p; });
  return (css) => {
    const edits: [number, number, string][] = [];
    csstree.walk(csstree.parse(css, { positions: true }), { visit: 'Declaration', enter(d) {
      const root = this.rule?.prelude.type === 'SelectorList' && this.rule.prelude.children.toArray().every((s) => /^(:root|html)$/.test(csstree.generate(s))) && (!this.atrule || this.atrule.name === 'layer');
      const v = csstree.generate(d.value).trim(); const alias = root ? t.aliases.get(d.property) : undefined; const next = plain(alias && /--preset--(color|gradient|shadow)--/.test(alias) ? alias : t.value(d.property, v));
      if (next !== v && d.value.loc && !/var\(--wp--/.test(next)) edits.push([d.value.loc.start.offset, d.value.loc.end.offset, next]);
    } });
    return edits.sort((a, b) => b[0] - a[0]).reduce((s, [from, to, v]) => `${s.slice(0, from)}${v}${s.slice(to)}`, css);
  };
}

function mostCommon(els: Element[]): Element | null {
  const n = new Map<string, Element[]>();
  for (const e of els) { const k = classesOf(e).join('.'); n.set(k, [...(n.get(k) ?? []), e]); }
  return [...n.values()].sort((a, b) => b.length - a.length)[0]?.[0] ?? null;
}
