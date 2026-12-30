/** Writes the measured pages as HTML with one shared stylesheet. The wide layout follows the picture. The narrow layouts are derived from it. */
import { stackOf, type Face } from './fontset.ts';
import { isEmail, isPhone, placeOf, stems, type Place } from './links.ts';
import { each, glue, joined, median, textOf, type Leaf, type Look } from './looks.ts';
import { distanceOf, hex, type Palette } from './palette.ts';
import { bottom, right, type Box, type Rgb, type Section } from './segment.ts';

export interface Page { file: string; name: string; from: string; width: number; height: number; sections: (Omit<Section, 'content'> & { content: Leaf | null; pic?: { file: string; radius: number } })[] }
type Part = Page['sections'][number];
type Tag = 'p' | 'h1' | 'h2' | 'h3' | 'h4';

const esc = (s: string): string => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const slugOf = (s: string): string => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 40).replace(/-$/, '') || 'section';
const round = (n: number, to = 1): number => Math.round(n / to) * to;
const num = (n: number): string => String(Math.round(n * 10) / 10);
const classes = (...l: (string | false | undefined)[]): string => { const v = l.filter(Boolean).join(' '); return v ? ` class="${v}"` : ''; };
/** Writes a text that is in capitals in the picture as a normal sentence. The stylesheet makes the capitals. */
const lower = (s: string): string => s.toLowerCase().replace(/(^|[.!?]\s+)(\p{L})/gu, (m) => m.toUpperCase());

export const isEmpty = (b: Leaf): boolean => b.kind === 'surface' && Boolean(b.border) && b.box.w >= 120 && b.box.h >= 30 && b.box.h <= 320 && b.box.w / b.box.h > 1.6 && !b.children.some((c) => c.kind === 'surface') && (!b.children.length || (b.box.h < 72 && b.box.w > 180 && b.children.every((c) => c.kind === 'image')));
/** A field that shows a value or a hint: outlined, wide, with one short text at its left. */
const filled = (b: Leaf): boolean => { const l: Leaf[] = []; each(b, (x) => { if (x.words) l.push(x); }); return b.kind === 'surface' && Boolean(b.border) && b.box.h >= 30 && b.box.h <= 72 && b.box.w >= 200 && l.length === 1 && l[0]!.words!.lines.length === 1 && l[0]!.box.x - b.box.x < 40 && l[0]!.box.w < b.box.w * 0.75 && right(b.box) - right(l[0]!.box) > 60; };
const isField = (b: Leaf): boolean => isEmpty(b) || filled(b);
const isButton = (b: Leaf): boolean => { if (b.kind !== 'surface' || b.box.h < 24 || b.box.h > 84 || b.box.w >= 460 || filled(b)) return false; const l: Leaf[] = []; each(b, (x) => { if (x.words) l.push(x); }); return l.length === 1 && l[0]!.words!.lines.length === 1 && textOf(l[0]!).length <= 42; };
const first = (b: Leaf): Leaf => { let w: Leaf | null = null; each(b, (x) => { if (x.words && !w) w = x; }); return w!; };

interface ButtonLook { fill: Rgb; border: Rgb | null; thick: number; radius: number; y: number; x: number; look: Look }
/** Every rule of the stylesheet. Repeated styles are written once. */
export class Sheet {
  readonly palette: Palette; private readonly set: Face[]; private readonly guess: number; private rules = new Map<string, string>(); private names = new Map<string, number>(); private looks = new Map<Tag, { look: Look; n: number }[]>(); private buttons: ButtonLook[] = []; private linkColors: { rgb: Rgb; n: number }[] = []; private used = new Map<string, Set<number>>();
  base: Look; heads: Look | null = null; tags = new Map<Tag, Look>(); button: ButtonLook | null = null; link: Rgb | null = null; ready = false; wide = 0; page: Rgb = [255, 255, 255]; width = 1440;
  readonly places: Place[] = []; private readonly asks: { page: string; text: string; far: boolean }[] = []; private readonly to = new Map<string, string>(); private readonly marks = new Set<string>(); private readonly fits = new Set<number>(); private readonly cells = new Set<string>(); private labels: { look: Look; drop: number }[] = [];
  /** The font of the headings, when it differs from the running text. */
  readonly titles: string | null; /** The footer does not decide how the headings of the pages look. */ aside = false; private readonly known: number[] = [];
  constructor(palette: Palette, set: Face[], size: number, titles: string | null) { this.titles = titles; this.palette = palette; this.set = set; this.guess = size; this.base = { family: null, size, weight: 400, leading: 1.6, tracking: 0, color: [34, 34, 34], upper: false }; this.page = palette.vars.find(([n]) => n === '--color-background')![1]; this.base.color = palette.vars.find(([n]) => n === '--color-text')![1]; }

  color(c: Rgb): string { return this.palette.css(c); }
  of(kind: string, decl: string): string { if (!decl) return ''; const key = `${kind}|${decl}`; let n = this.rules.get(key); if (!n) { const i = (this.names.get(kind) ?? 0) + 1; this.names.set(kind, i); n = `${kind}-${i}`; this.rules.set(key, n); } return n; }
  /** Large text gets smaller on narrow screens and has the size of the picture at the width of the picture. */
  size(v: number): string { if (v < 23) return `${num(v)}px`; const min = Math.round(Math.max(21, 16 + (v - 16) * (v > 40 ? 0.5 : 0.62))); const full = Math.min(this.width, 1200); const slope = (v - min) / (full - 360); return `clamp(${min}px,calc(${num(min - slope * 360)}px + ${(slope * 100).toFixed(2)}vw),${num(v)}px)`; }
  space(v: number): string { return v < 44 ? `${round(v)}px` : `clamp(${round(v * 0.6)}px,${((v / this.width) * 100).toFixed(2)}vw,${round(v)}px)`; }
  /** The footer has to be the same on every page, so a difference of one pixel in the measurement is left out. */
  snap(v: number): number { if (!this.aside) return v; const k = this.known.find((x) => Math.abs(x - v) <= 1); if (k === undefined) this.known.push(v); return k ?? v; }
  private mark(l: Look): void { if (l.family) this.used.set(l.family, (this.used.get(l.family) ?? new Set()).add(l.weight)); }
  private stack(l: Look): string { const f = this.set.find((x) => x.family === l.family); return f ? stackOf(f) : 'system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif'; }

  /** The declarations that a text needs beyond what it has already. */
  private differ(l: Look, from: Look, ink: Rgb): string[] {
    const d: string[] = []; if (l.family !== from.family) d.push(`font-family:${this.stack(l)}`); if (l.size !== from.size) d.push(`font-size:${this.size(l.size)}`); if (l.weight !== from.weight) d.push(`font-weight:${l.weight}`); if (l.leading !== from.leading) d.push(`line-height:${l.leading}`);
    if (l.tracking !== from.tracking) d.push(`letter-spacing:${l.tracking ? `${l.tracking}em` : 'normal'}`); if (l.upper !== from.upper) d.push(`text-transform:${l.upper ? 'uppercase' : 'none'}`); if (hex(l.color) !== hex(ink)) d.push(`color:${this.color(l.color)}`); return d;
  }
  text(l: Look, tag: Tag, ink: Rgb, extra = ''): string {
    if (!this.ready) { const list = this.looks.get(tag) ?? []; const k = list.find((x) => !this.differ(x.look, l, l.color).length && hex(x.look.color) === hex(l.color)); const n = this.aside && tag !== 'p' ? 0.01 : 1; if (k) k.n += n; else list.push({ look: l, n }); this.looks.set(tag, list); return ''; }
    this.mark(l); const from = tag === 'p' ? this.base : this.tags.get(tag)!; const own = tag !== 'p' && hex(from.color) !== hex(this.base.color) ? from.color : ink; const d = this.differ(l, from, own); if (extra) d.push(extra); return this.of(tag === 'p' ? (l.size > this.base.size * 1.08 ? 'lead' : l.size < this.base.size * 0.94 ? 'small' : 'text') : 'title', d.join(';'));
  }
  /** On tablets, columns take the width of what is in them. */
  fit(n: number): string { this.fits.add(n); return `fit-${n}`; }
  cell(rule: string): void { this.cells.add(rule); }
  /** Labels look alike in most forms, so the usual look belongs to the element and only a different one gets a class. */
  label(l: Look, drop: number): string {
    if (!this.ready) { this.labels.push({ look: l, drop }); return ''; } this.mark(l); const top = this.labels[0]; const own = this.labelDecl({ look: l, drop: top && Math.abs(top.drop - drop) < 2 ? top.drop : drop }); const usual = top ? this.labelDecl(top) : []; return this.of('label', own.filter((x) => !usual.includes(x)).join(';'));
  }
  private labelDecl(x: { look: Look; drop: number }): string[] { return ['display:block', `margin-bottom:${x.drop}px`, `font-weight:${x.look.weight}`, ...this.differ(x.look, { ...this.base, weight: x.look.weight }, this.base.color)]; }
  /** The weight for words that stand out inside a text. */
  bold(l: Look): number { const weight = l.strong ?? l.weight; if (this.ready) this.mark({ ...l, weight }); return weight; }
  noteLink(c: Rgb): void { const k = this.linkColors.find((x) => hex(x.rgb) === hex(c)); if (k) k.n++; else this.linkColors.push({ rgb: c, n: 1 }); }
  buttonClass(b: ButtonLook): string {
    if (!this.button) { this.buttons.push(b); return 'button'; } this.mark(b.look); const a = this.buttonDecl(this.button); const own = this.buttonDecl(b); return ['button', this.of('button', own.filter((x) => !a.includes(x)).join(';'))].filter(Boolean).join(' ');
  }
  private buttonDecl(b: ButtonLook): string[] {
    const l = b.look; return [`padding:${num(b.y)}px ${num(b.x)}px`, `background:${this.color(b.fill)}`, `color:${this.color(l.color)}`, `border:${b.border ? b.thick : 0}px solid ${this.color(b.border ?? b.fill)}`, `border-radius:${b.radius}px`, ...(l.family === this.base.family ? [] : [`font-family:${this.stack(l)}`]), `font-size:${num(l.size)}px`, `font-weight:${l.weight}`, `line-height:${l.leading}`, ...(l.tracking ? [`letter-spacing:${l.tracking}em`] : []), ...(l.upper ? ['text-transform:uppercase'] : [])];
  }

  ask(page: string, text: string, far: boolean): string | null { if (!this.ready) { this.asks.push({ page, text, far }); return null; } return this.to.get(`${page}|${text}|${far}`) ?? null; }
  isTarget(page: string, id: string): boolean { return this.marks.has(`${page}#${id}`); }

  /** Chooses the common styles once all pages were seen. */
  decide(): void {
    const top = (l: { look: Look; n: number }[], score = (x: { look: Look; n: number }): number => x.n): Look | null => l.reduce<{ look: Look; n: number } | null>((a, x) => (!a || score(x) > score(a) ? x : a), null)?.look ?? null;
    const p = this.looks.get('p') ?? []; const main = top(p.filter((x) => !x.look.upper), (x) => x.n * (Math.abs(x.look.size - this.guess) < 1.6 ? 3 : 1) * (x.look.weight < 500 ? 2 : 1)); if (main) this.base = { ...main, color: this.base.color, upper: false };
    const heads = (['h1', 'h2', 'h3', 'h4'] as const).flatMap((t) => (this.looks.get(t) ?? []).map((x) => ({ ...x, n: x.n }))); const shared = top(heads); this.heads = shared ? { ...shared } : null;
    if (this.heads) { const c = new Map<string, { rgb: Rgb; n: number }>(); for (const x of heads) { const k = hex(x.look.color); c.set(k, { rgb: x.look.color, n: (c.get(k)?.n ?? 0) + x.n }); } const best = [...c.values()].sort((a, b) => b.n - a.n)[0]!; this.heads.color = best.rgb; const light = heads.find((x) => hex(x.look.color) === hex(this.base.color)); if (light) this.heads.color = this.base.color; }
    let last = 0; for (const t of ['h4', 'h3', 'h2', 'h1'] as const) { const own = top(this.looks.get(t) ?? []); const h = this.heads ?? { ...this.base, weight: 700, leading: 1.2 }; const size = own?.size ?? (last ? Math.round(last * 1.25) : Math.round(this.base.size * 1.15)); last = size; this.tags.set(t, own ? { ...own, color: h.color, upper: own.upper } : { ...h, size, upper: false }); }
    const key = (b: ButtonLook): string => this.buttonDecl(b).join(); const count = new Map<string, number>(); for (const b of this.buttons) count.set(key(b), (count.get(key(b)) ?? 0) + (b.border ? 1 : 1.5)); this.button = this.buttons.reduce<ButtonLook | null>((a, b) => (!a || count.get(key(b))! > count.get(key(a))! ? b : a), null);
    this.link = this.linkColors.sort((a, b) => b.n - a.n)[0]?.rgb ?? null; for (const a of this.asks) { const x = placeOf(a.text, this.places, a.page); if (!x) continue; if (x.id) this.marks.add(`${x.page}#${x.id}`); this.to.set(`${a.page}|${a.text}|${a.far}`, `${x.page === a.page && x.id && !a.far ? '' : x.page}${x.id ? `#${x.id}` : ''}`); }
    const same = (x: { look: Look; drop: number }): number => this.labels.filter((y) => this.labelDecl(y).join() === this.labelDecl(x).join()).length; this.labels = this.labels.toSorted((a, b) => same(b) - same(a)).slice(0, 1); this.rules.clear(); this.names.clear(); this.cells.clear(); this.ready = true;
  }
  fonts(): Face[] { this.mark(this.base); if (this.heads) for (const t of this.tags.values()) if ((this.looks.get([...this.tags].find(([, v]) => v === t)![0]) ?? []).length) this.mark(t); if (this.button) this.mark(this.button.look); return [...this.used].flatMap(([n, w]) => [...w].map((x) => this.set.find((f) => f.family === n && f.weight === x))).filter((f) => f !== undefined).sort((a, b) => a.family.localeCompare(b.family) || a.weight - b.weight); }

  css(fonts: Face[]): string {
    const b = this.base; const h = this.heads ?? { ...b, weight: 700, leading: 1.2 }; const rule = ([k, n]: [string, string]): string => `.${n}{${k.slice(k.indexOf('|') + 1)}}`; const list = [...this.rules].filter(([k]) => !k.startsWith('hold|')).map(rule); const hold = [...this.rules].filter(([k]) => k.startsWith('hold|')).map(rule); const face = fonts.map((f) => `@font-face{font-family:"${f.family}";font-style:normal;font-weight:${f.weight};font-display:swap;src:url("fonts/${slugOf(f.family)}-${f.weight}.woff2") format("woff2")}`);
    const shared = this.differ({ ...h, size: b.size, color: h.color }, b, b.color); if (!shared.some((x) => x.startsWith('font-weight'))) shared.push(`font-weight:${h.weight}`); const tag = (t: Tag): string => { const l = this.tags.get(t)!; return `${t}{${[`font-size:${this.size(l.size)}`, ...this.differ({ ...l, size: h.size }, h, l.color)].join(';')}}`; };
    return `${face.join('\n')}${face.length ? '\n' : ''}:root{${this.palette.vars.map(([n, c]) => `${n}:${hex(c)}`).join(';')}}
*,*::before,*::after{box-sizing:border-box}
body{margin:0;font-family:${this.stack(b)};font-size:${num(b.size)}px;font-weight:${b.weight};line-height:${b.leading};${b.tracking ? `letter-spacing:${b.tracking}em;` : ''}color:${this.color(b.color)};background:${this.color(this.page)};overflow-wrap:break-word;-webkit-text-size-adjust:100%}
h1,h2,h3,h4,h5,h6{${shared.join(';')}}
${(['h1', 'h2', 'h3', 'h4'] as const).map(tag).join('\n')}
h5{font-size:${num(b.size)}px}
h6{font-size:${num(b.size * 0.9)}px}
h1,h2,h3,h4,h5,h6,p,ul{margin:0}
a{color:${this.link ? this.color(this.link) : this.color(this.palette.vars[0]![1])}}
img{display:block;max-width:100%;height:auto}
hr{width:100%;margin-bottom:0;border:0;border-top:1px solid ${this.color(this.palette.vars.find(([n]) => n === '--color-border')![1])}}
.wrap{width:calc(100% - 40px);max-width:${this.wide || 1120}px;margin-inline:auto}
.full img,.fill{width:100%}
.bar{display:flex;flex-wrap:wrap;align-items:center;gap:12px 24px}
.bar nav{margin-left:auto}
.brand{display:flex;align-items:center;gap:12px;color:inherit;text-decoration:none}
nav ul{display:flex;padding:0;list-style:none}
nav a{color:inherit;text-decoration:none}
nav a[aria-current]{text-decoration:var(--mark,none) var(--line,currentColor);text-decoration-thickness:var(--thick,2px);text-underline-offset:var(--drop,6px)}
.flex{display:flex;flex-wrap:wrap;align-items:center}
.columns{display:grid}
.card{min-width:0;overflow:hidden}
.button{display:inline-flex;align-items:center;justify-content:center;${this.button ? `${this.buttonDecl(this.button).join(';')};` : ''}text-align:center;text-decoration:none;cursor:pointer}
button.button{font-family:inherit}
.center{margin-inline:auto;text-align:center}
.middle{display:flex;width:fit-content;margin-inline:auto}
img.middle{display:block}
table{width:100%;border-collapse:collapse;text-align:left}
th{font-weight:var(--head,700)}
th,td{height:var(--row);padding:4px var(--side);border-bottom:1px solid var(--rule)}
.list{padding-left:20px}
${this.labels[0] ? `label{${this.labelDecl(this.labels[0]).join(';')}}\n` : ''}input,textarea,select{display:block;width:100%;font:inherit;color:inherit}
a:focus-visible,button:focus-visible,input:focus-visible,textarea:focus-visible,select:focus-visible{outline:3px solid currentColor;outline-offset:2px}
${[...list, ...this.cells].join('\n')}${hold.length ? `\n@media (min-width:901px){\n${hold.join('\n')}\n}` : ''}
@media (max-width:900px){
.columns.by-two{grid-template-columns:repeat(2,minmax(0,1fr))}
${[...this.fits].map((n) => `.columns.fit-${n}{grid-template-columns:repeat(${n},auto)}\n`).join('')}}
@media (max-width:760px){
.columns${[...this.fits].map((n) => `,.columns.fit-${n}`).join('')}{grid-template-columns:minmax(0,1fr);row-gap:32px}
.bar nav{order:1;width:100%;margin-left:0}
nav ul{flex-wrap:wrap}
nav a{display:flex;align-items:center;min-height:44px}
.links a{display:inline-flex;align-items:center;min-height:44px}
.button,input,select{min-height:44px}
}
@media (max-width:560px){
.columns.by-two{grid-template-columns:minmax(0,1fr)}
}
`;
  }
}

interface Counts { links: string[]; images: number; photos: number; fields: number; choices: number; unsure: string[] }
export class Writer {
  readonly counts: Counts = { links: [], images: 0, photos: 0, fields: 0, choices: 0, unsure: [] }; title = ''; readonly escaped = esc;
  private h1 = false; private level = 1; private readonly body: number; private heads: number[] = []; private readonly edges: { x: number; w: number }; private readonly page_: Page; private readonly pages: Page[]; private readonly s: Sheet; private ink: Rgb; private ids = new Set<string>(); private firstHead: string | null = null; private inFooter = false; private pads = new Map<Leaf, number[]>();

  constructor(page: Page, pages: Page[], s: Sheet) {
    this.page_ = page; this.pages = pages; this.s = s; this.body = s.base.size; this.ink = s.base.color; s.width = page.width; const wide = page.width;
    // The content column: the widest block that does not touch the edges of the page.
    const l = page.sections.flatMap((x) => (x.content ? [x.content, ...(x.content.kind === 'stack' ? x.content.children : [])] : [])).map((b) => b.box).filter((b) => b.w < wide * 0.97); const x = l.length ? Math.min(...l.map((b) => b.x)) : 24; const r = l.length ? Math.max(...l.map(right)) : wide - 24; const side = Math.round(Math.max(16, Math.min(x, wide - r))); this.edges = { x: side, w: wide - side * 2 }; s.wide = Math.max(s.wide, this.edges.w);
    if (!s.ready) s.places.push({ page: page.file, words: stems(page.name), id: null });
  }

  page(): string {
    const { sections: list } = this.page_; const out: string[] = []; const sizes = new Set<number>(); for (const s of list) if (s.content) each(s.content, (b) => { if (b.words && this.heading(b)) sizes.add(b.look!.size); }); this.heads = [...sizes].sort((a, b) => b - a);
    const top = list[0]; const header = top && !top.photo && top.box.h < 170 && list.length > 1 ? top : null; const last = list.at(-1); const footer = last && last !== header && list.length > 2 && !last.photo && last.box.h < 720 && bottom(last.box) > this.page_.height - 40 ? last : null; const main: string[] = [];
    for (const s of list) {
      if (s === header) out.push(this.header(s));
      else if (s === footer) { this.inFooter = this.s.aside = true; const { cls, inner } = this.inside(s, 'footer', () => this.block(s.content!, { ...s.content!.box, x: this.edges.x, w: this.edges.w })); this.s.aside = false; out.push(`<main>\n${main.join('\n')}\n</main>`, `<footer${classes(cls)}>\n<div class="wrap">\n${inner}\n</div>\n</footer>`); }
      else main.push(this.section(s));
    }
    if (!footer) out.push(`<main>\n${main.join('\n')}\n</main>`); return out.join('\n');
  }

  /** The color of most of the text in a part of the page, without the cards in it. */
  private inkOf(b: Leaf): Rgb | null { const n = new Map<string, { rgb: Rgb; n: number }>(); const walk = (x: Leaf): void => { if (x !== b && x.kind === 'surface') return; if (x.look && !this.heading(x)) { const k = hex(x.look.color); n.set(k, { rgb: x.look.color, n: (n.get(k)?.n ?? 0) + textOf(x).length }); } x.children.forEach(walk); }; walk(b); return [...n.values()].sort((a, c) => c.n - a.n)[0]?.rgb ?? null; }
  /** Writes the inside of a part with its own text color, when that differs from the text around it. */
  private tinted<T>(b: Leaf, dark: boolean, f: () => T): { color: string; inner: T } { const old = this.ink; const own = dark ? this.inkOf(b) : null; if (own) this.ink = own; const inner = f(); const color = own && hex(own) !== hex(old) ? `color:${this.s.color(own)}` : ''; this.ink = old; return { color, inner }; }
  private inside(s: Part, kind: string, f: () => string): { cls: string; inner: string } {
    const c = s.content!.box; const plain = hex(s.bg) === hex(this.s.page); const { color, inner } = this.tinted(s.content!, !plain, f);
    return { cls: this.s.of(kind, [plain ? '' : `background:${this.s.color(s.bg)}`, color, `padding-top:${this.s.space(this.s.snap(Math.max(0, c.y - s.box.y)))}`, `padding-bottom:${this.s.space(this.s.snap(Math.max(0, bottom(s.box) - bottom(c))))}`].filter(Boolean).join(';')), inner };
  }
  private section(s: Part): string {
    if (s.photo) { this.counts.photos++; return `<section class="full"><img src="${s.pic!.file}" width="${s.box.w}" height="${s.box.h}" alt=""></section>`; }
    const c = s.content!; const kids = c.kind === 'stack' ? c.children : [c]; const mids = kids.map((x) => x.box.x + x.box.w / 2); const all = Math.max(...mids) - Math.min(...mids) < 8 && (kids.length === 1 ? kids[0]!.kind !== 'surface' : Math.max(...kids.map((x) => x.box.x)) - Math.min(...kids.map((x) => x.box.x)) > 12);
    const narrow = !all && c.box.w < this.edges.w * 0.86 && Math.abs(c.box.x + c.box.w / 2 - this.page_.width / 2) < 14 && c.box.x > this.edges.x + 40 ? this.s.of('narrow', `max-width:${round(c.box.w)}px`) : '';
    this.firstHead = null; const area = narrow || (!all && c.box.w < this.edges.w * 0.86 && Math.abs(c.box.x + c.box.w / 2 - this.page_.width / 2) < 14 && c.box.x > this.edges.x + 40) ? c.box : { ...c.box, x: this.edges.x, w: this.edges.w }; const { cls, inner } = this.inside(s, 'section', () => this.block(c, area)); const id = this.firstHead as string | null;
    return `<section${id && this.s.isTarget(this.page_.file, id) ? ` id="${id}"` : ''}${classes(cls)}>\n<div class="wrap${narrow ? ` ${narrow}` : ''}">\n${inner}\n</div>\n</section>`;
  }

  private header(s: Part): string {
    let c = s.content!; let line: Leaf | null = null; if (c.kind === 'stack') { line = c.children.find((x) => x.kind === 'line' && x.box.w > this.page_.width * 0.9) ?? null; if (line) { const rest = c.children.filter((x) => x !== line); c = rest.length === 1 ? rest[0]! : { ...c, children: rest, box: rest.map((x) => x.box).reduce(joined) }; } }
    const plain = hex(s.bg) === hex(this.s.page); const wrap = (inner: string, color: string): string => `<header${classes(this.s.of('header', [plain ? '' : `background:${this.s.color(s.bg)}`, color, `padding-top:${round(Math.max(6, c.box.y - s.box.y))}px`, `padding-bottom:${round(Math.max(6, bottom(s.box) - bottom(c.box) - (line?.box.h ?? 0)))}px`, line ? `border-bottom:${line.box.h}px solid ${this.s.color(line.stroke!)}` : ''].filter(Boolean).join(';')))}>\n${inner}\n</header>`;
    if (c.kind !== 'row') { const t = this.tinted(c, !plain, () => this.block(c, { ...c.box, x: this.edges.x, w: this.edges.w })); return wrap(`<div class="wrap">\n${t.inner}\n</div>`, t.color); }
    const t = this.tinted(c, !plain, () => {
      // Logo first, then the menu, then any button.
      const flat = c.children.flatMap((x) => (x.kind === 'row' && x !== c.children[0] ? x.children : [x])); const [logo, ...rest] = flat as [Leaf, ...Leaf[]]; const menu = rest.filter((x) => x.words); const other = rest.filter((x) => !x.words); let brand = ''; let name = '';
      each(logo, (b) => { if (b.words) name += `${name ? ' ' : ''}${textOf(b)}`; }); for (const b of logo.kind === 'row' ? logo.children : [logo]) brand += b.words ? `<span${classes(this.s.text(b.look!, 'p', this.ink, b.box.w > 60 ? 'white-space:nowrap' : ''))}>${esc(this.said(b))}</span>` : b.pic ? this.image(b, name ? '' : 'Logo') : '';
      const inner = logo.kind === 'row' && logo.children.length > 1 ? this.s.of('gap', `gap:${round(Math.max(0, logo.children[1]!.box.x - right(logo.children[0]!.box)))}px`) : ''; this.title ||= this.page_ === this.pages[0] ? name : `${this.page_.name}${name ? ` | ${name}` : ''}`;
      const lead = menu.find((m) => !m.words!.underline) ?? menu[0]; const style = lead ? this.s.text(lead.look!, 'p', this.ink) : ''; const items = menu.map((m) => { const text = textOf(m); const to = this.link(text, true); return `<li><a href="${to}"${to === this.page_.file ? ' aria-current="page"' : ''}>${esc(this.said(m))}</a></li>`; });
      const gaps = menu.slice(1).map((m, i) => m.box.x - right(menu[i]!.box)); const gap = gaps.length ? round(median(gaps.map((v) => ({ v, w: 1 })))) : 24; let end = ''; for (const b of other) end += this.block(b, b.box);
      // The menu sits next to the logo, next to the button, or in the middle between them.
      const before = menu[0] ? menu[0].box.x - right(logo.box) : 0; const after = other[0] && menu.length ? other[0].box.x - right(menu.at(-1)!.box) : 0; const near = before < 90 && other.length > 0; const between = !near && other.length > 0 && after > 90; const bar = this.s.of('bar', `column-gap:${round(Math.max(12, near ? before : other.length ? (between ? 24 : after) : 24))}px`); const side = near ? this.s.of('menu-side', 'margin-inline:0 auto') : between ? this.s.of('menu-side', 'margin-inline:auto') : '';
      const mark = menu.find((m) => m.underline); const current = mark ? this.s.of('current', `--mark:underline;--line:${this.s.color(mark.stroke!)};--drop:${round(Math.max(2, mark.underline!.y - (mark.base ?? bottom(mark.box))))}px;--thick:${mark.underline!.h}px`) : '';
      return `<div class="wrap bar ${bar}">\n<a class="${['brand', inner].filter(Boolean).join(' ')}" href="index.html">${brand}</a>\n${items.length ? `<nav aria-label="Main"${classes(side, current)}><ul class="${[this.s.of('menu', `gap:8px ${gap}px`), style].filter(Boolean).join(' ')}">${items.join('')}</ul></nav>` : ''}${end}\n</div>`;
    }); return wrap(t.inner, t.color);
  }

  private heading(b: Leaf): boolean {
    const k = b.look; if (!k || b.list) return false; const t = textOf(b); const n = b.words!.lines.length; if (t.length >= 140 || isEmail(t) || isPhone(t) || b.words!.underline) return false; const fancy = this.s.titles !== null && k.family === this.s.titles; const prose = /[.,;:]$/.test(t) && !(t.endsWith('.') && t.split(' ').length < 9 && k.size >= this.body * 1.3);
    return !prose && !k.upper && (k.size >= this.body * 1.45 || (k.size >= this.body * 1.08 && (k.weight >= 600 || fancy) && n < 4));
  }
  private said(b: Leaf): string { return b.look?.upper ? lower(textOf(b)) : textOf(b); }
  private word(b: Leaf): void { for (const l of b.words!.lines) if (l.confidence < 78) this.counts.unsure.push(l.text); }
  /** Phone numbers and email addresses inside a sentence become links that look like the sentence. */
  private reach(t: string, k: Look): string { return esc(t).replace(/[\w.+-]+@[\w-]+(?:\.[\w-]+)+|\+?\(?\d[\d ()/.-]{7,}\d/g, (m) => (isEmail(m) || isPhone(m) ? `<a href="${this.link(m)}"${classes(this.s.of('links', `color:${this.s.color(k.color)}`), this.s.of('quiet', 'text-decoration:none'))}>${m}</a>` : m)); }
  /** The words of a text, with other colors marked. */
  private inline(b: Leaf, breaks: boolean): string {
    const k = b.look!; const lines = b.words!.lines.map((l) => {
      if (k.upper) return this.reach(lower(l.text), k); if (!l.words.some((w) => w.color && distanceOf(w.color, k.color) > 0.09 && distanceOf(this.s.palette.exact(w.color), k.color) > 0.09)) return this.reach(l.text, k); const out: { text: string[]; rgb: Rgb | null }[] = [];
      for (const w of l.words) { const own = w.color && w.text.length > 2 ? this.s.palette.exact(w.color) : null; const last = out.at(-1); const rgb = own ? (distanceOf(own, k.color) > 0.09 ? own : null) : (last?.rgb ?? null); if (last && (last.rgb ? rgb && hex(last.rgb) === hex(rgb) : !rgb)) last.text.push(w.text); else out.push({ text: [w.text], rgb }); }
      return out.map((x) => { const t = x.text.join(' '); if (!x.rgb) return this.reach(t, k); const m = /^(.*?)([.,;:]*)$/.exec(t)!; return `<strong class="${this.s.of('mark', `color:${this.s.color(x.rgb)};font-weight:${this.s.bold(k)}`)}">${esc(m[1]!)}</strong>${m[2]}`; }).join(' ');
    }); return breaks ? lines.join('<br>') : glue(lines);
  }
  /** Do the lines end where they do because the writer wanted it? Then the next word would have fitted. */
  private broken(b: Leaf, area: Box): boolean { const w = b.wrap; const l = b.words!.lines; if (!w || l.length < 2) return false; return w.limit < w.widest * 0.94 || l.some((x) => isEmail(x.text) || isPhone(x.text)) || (l.length === 2 && textOf(b).length < 46 && w.limit < area.w && !this.heading(b)); }
  /** The width that makes the lines of a text end where they end in the picture. */
  private measure(b: Leaf, area: Box): string { const w = b.wrap; if (!w || b.words!.lines.length < 2 || (area.w >= w.widest - 0.5 && area.w < w.limit)) return ''; const low = w.widest + 1; const high = Math.max(low, Math.min(w.limit - 1, low * 1.35)); for (const n of [100, 50, 20, 10, 4]) { const v = Math.floor(high / n) * n; if (v >= low) return `max-width:${v}px`; } return `max-width:${Math.ceil(low)}px`; }

  private block(b: Leaf, area: Box, extra = ''): string {
    if (b.words) return this.copy(b, area, extra);
    if (b.kind === 'line') return b.box.w > b.box.h ? `<hr${classes(this.s.of('rule', `border-top:${b.box.h}px solid ${this.s.color(b.stroke!)}`), extra)}>` : '';
    if (b.kind === 'image') { this.counts.images++; return this.image(b, '', [extra, b.box.w > area.w * 0.95 ? 'fill' : this.middle(b.box, area) ? 'middle' : ''].filter(Boolean).join(' ')); }
    if (isButton(b)) { let label = ''; each(b, (x) => { if (x.words) { label += `${label ? ' ' : ''}${this.said(x)}`; this.word(x); } }); return `<a href="${this.link(label)}"${classes(this.s.buttonClass(this.buttonLook(b)), this.middle(b.box, area) ? 'middle' : '', extra)}>${esc(label)}</a>`; }
    if (b.kind === 'surface') return this.card(b, extra);
    if (b.kind === 'grid') return this.columns(b, area, b.columns!, extra);
    if (b.kind === 'row') return this.row(b, area, extra);
    return this.stack(b, area, extra);
  }
  private buttonLook(b: Leaf): ButtonLook { const w = first(b); const t = b.border ? (b.thick ?? 1) : 0; const line = w.look!.leading * w.look!.size; return { fill: b.bg, border: b.border ?? null, thick: t, radius: b.radius ?? 0, y: Math.max(0, (b.box.h - 2 * t - line) / 2), x: Math.max(0, Math.round(b.box.w - 2 * t - w.box.w) / 2), look: w.look! }; }

  private copy(b: Leaf, area: Box, extra: string): string {
    this.word(b); const k = b.look!; const mid = this.centered(b, area) ? 'center' : ''; const t = textOf(b);
    if (b.list) { const side = round(Math.max(12, b.box.x - area.x)); return `<ul${classes('list', this.s.text(k, 'p', this.ink), side === 20 ? '' : this.s.of('list-side', `padding-left:${side}px`), extra)}>${b.list.map((x) => `<li>${esc(x.text)}</li>`).join('')}</ul>`; }
    const breaks = this.broken(b, area); const held = breaks ? '' : this.measure(b, area); // In a narrow column the lines only have to end in the same place while the columns are side by side.
    const beside = held !== '' && area.w < this.edges.w * 0.6; const wide = beside ? '' : held; if (beside) extra = [this.s.of('hold', held), extra].filter(Boolean).join(' ');
    if (this.heading(b)) {
      let n = this.heads.indexOf(k.size) + 1 || 3; if (!this.h1) { n = 1; this.h1 = true; } else n = this.inFooter ? 2 : Math.min(Math.max(2, n), this.level + 1, 4); this.level = n; if (!this.title) this.title = t; let id = slugOf(t); for (let i = 2; this.ids.has(id); i++) id = `${slugOf(t)}-${i}`; this.ids.add(id); if (!this.s.ready) this.s.places.push(n === 1 ? { page: this.page_.file, words: stems(t), id: null } : { page: this.page_.file, words: stems(t), id });
      const own = this.inFooter || this.firstHead !== null; if (!own) this.firstHead = id; const tag = `h${n}` as Tag; return `<${tag}${own && this.s.isTarget(this.page_.file, id) ? ` id="${id}"` : ''}${classes(this.s.text(k, tag, this.ink, wide), mid, extra)}>${this.inline(b, breaks)}</${tag}>`;
    }
    const link = b.words!.underline && t.length < 60; const lines = b.words!.lines.map((l) => l.text); const reach = lines.some((x) => isEmail(x) || isPhone(x));
    if (link || reach) { if (!isEmail(t) && !isPhone(t)) this.s.noteLink(k.color); const l = lines.length > 1 && (reach || breaks) ? lines : [t]; const color = this.s.link ?? this.s.palette.vars[0]![1]; const own = this.s.ready && hex(k.color) !== hex(color) ? this.s.of('links', `color:${this.s.color(k.color)}`) : ''; return `<p${classes('links', this.s.text({ ...k, color: this.ink }, 'p', this.ink), mid, extra)}>${l.map((x) => (link || isEmail(x) || isPhone(x) ? `<a href="${this.link(x)}"${classes(own, link ? '' : this.s.of('quiet', 'text-decoration:none'))}>${esc(x)}</a>` : esc(x))).join('<br>')}</p>`; }
    return `<p${classes(this.s.text(k, 'p', this.ink, wide), mid, extra)}>${this.inline(b, breaks)}</p>`;
  }

  /** The space inside a card. Cards next to each other have the same. */
  private padding(b: Leaf): number[] {
    const flush = b.children.filter((x) => x.kind === 'image' && x.box.w > b.box.w * 0.96); const rest = b.children.filter((x) => !flush.includes(x)).map((x) => x.box); if (!rest.length) return [0, 0, 0, 0]; const t = b.border ? (b.thick ?? 1) : 0; const inner = rest.reduce(joined); const above = flush.filter((x) => x.box.y <= inner.y).map((x) => bottom(x.box)); const low = above.length ? Math.max(...above) : b.box.y + t; const left = Math.max(0, inner.x - b.box.x - t); const after = Math.max(0, right(b.box) - t - right(inner)); const side = Math.abs(left - after) < 3 ? Math.round(left + after) / 2 : Math.min(left, after);
    return [Math.max(0, inner.y - low), side, Math.max(0, bottom(b.box) - t - bottom(inner)), side];
  }
  private card(b: Leaf, extra: string): string {
    if (isField(b)) return this.field(b, 'Your answer', extra); const flush = b.children.filter((x) => x.kind === 'image' && x.box.w > b.box.w * 0.96); const rest = b.children.filter((x) => !flush.includes(x)); const p = (this.pads.get(b) ?? this.padding(b)).map((v, i) => (i % 2 ? Math.round(v * 2) / 2 : round(v))); const pad = `padding:${p[0] === p[2] && p[1] === p[3] ? (p[0] === p[1] ? `${p[0]}px` : `${p[0]}px ${p[1]}px`) : `${p[0]}px ${p[1]}px ${p[2]}px${p[1] === p[3] ? '' : ` ${p[3]}px`}`}`; const t = b.border ? (b.thick ?? 1) : 0;
    const all = rest.length === 1 ? rest[0]! : ({ ...b, kind: 'stack', words: undefined, children: rest, box: rest.length ? rest.map((x) => x.box).reduce(joined) : b.box } as unknown as Leaf); const area = { ...all.box, x: b.box.x + t + p[3]!, w: b.box.w - 2 * t - p[1]! - p[3]! }; const { color, inner } = this.tinted(b, true, () => (rest.length ? this.block(all, area) : ''));
    const sh = b.shadow; const look = [`background:${this.s.color(b.bg)}`, color, `border-radius:${Math.min(b.radius ?? 0, 60)}px`, t ? `border:${t}px solid ${this.s.color(b.border!)}` : '', sh ? `box-shadow:0 ${sh.y}px ${sh.blur}px rgb(${sh.color.join(' ')} / ${sh.alpha})` : ''].filter(Boolean);
    if (!flush.length) return `<div${classes('card', this.s.of('card', [...look, pad].join(';')), extra)}>\n${inner}\n</div>`; this.counts.images += flush.length; const pics = (up: boolean): string => flush.filter((x) => (rest.length ? x.box.y <= all.box.y : true) === up).map((f) => this.image({ ...f, pic: { ...f.pic!, radius: 0 } }, '', 'fill')).join('');
    return `<div${classes('card', this.s.of('card', look.join(';')), extra)}>${pics(true)}${rest.length ? `<div${classes(this.s.of('inside', pad))}>\n${inner}\n</div>` : ''}${pics(false)}</div>`;
  }

  private stack(b: Leaf, area: Box, extra: string): string {
    if (this.isForm(b)) return this.form(b, area, extra); const out: string[] = []; let end = b.box.y;
    for (let at = 0; at < b.children.length; at++) {
      const x = b.children[at]!; const gap = this.s.snap(round(Math.max(0, x.box.y - end))); const space = at && gap ? this.s.of('space', `margin-top:${gap > 60 ? this.s.space(gap) : `${gap}px`}`) : ''; const table = this.table(b.children.slice(at)); if (table) { const top = round(Math.max(0, table.top - end)); out.push(`<div${classes(at && top ? this.s.of('space', `margin-top:${top}px`) : '')}>${table.html}</div>`); at += table.used - 1; end = table.end; continue; }
      const html = this.block(x, area, space); if (html) { out.push(html); end = bottom(x.box); }
    }
    return extra ? `<div class="${extra}">\n${out.join('\n')}\n</div>` : out.join('\n');
  }
  private row(b: Leaf, area: Box, extra: string): string {
    const kids = b.children; const small = (x: Leaf): boolean => isButton(x) || (x.words?.lines.length === 1 && x.box.w < 320) || (x.kind === 'image' && x.box.w < 90 && x.box.h < 90); const gaps = kids.slice(1).map((x, i) => x.box.x - right(kids[i]!.box));
    if (kids.every(small) || (small(kids[0]!) && kids[0]!.kind === 'image' && kids.length === 2 && gaps[0]! < 40)) {
      const max = Math.max(...gaps); const wide = max > 90 && (kids.length === 2 || max > Math.min(...gaps) * 3 || right(b.box) > right(area) - 24); const mid = !wide && this.middle(b.box, area); const line = kids.length === 2 && kids[0]!.kind === 'image' && Boolean(kids[1]!.words) && !kids[1]!.words!.lines[1];
      return `<div class="${['flex', this.s.of('gap', `gap:12px ${wide ? 24 : round(Math.max(4, Math.min(...gaps)))}px${wide ? ';justify-content:space-between' : ''}${line ? ';flex-wrap:nowrap' : ''}`), mid ? 'middle' : '', extra].filter(Boolean).join(' ')}">${kids.map((x) => this.block(x, x.box)).join('')}</div>`;
    }
    return this.columns(b, area, kids.length, extra);
  }

  /** Works out the columns and the space between them from where the items start. */
  private tracks(top: Leaf[], area: Box): { cols: string; gap: number; at: { x: number; w: number }[]; even: boolean } {
    const n = top.length; const x = top.map((c) => c.box.x); const mids = top.map((c) => c.box.x + c.box.w / 2); const end = Math.max(right(area), ...top.map((c) => right(c.box))); const W = end - Math.min(area.x, x[0]!); const start = Math.min(area.x, x[0]!); const step = (l: number[]): number | null => { const d = l.slice(1).map((v, i) => v - l[i]!); const m = d.reduce((a, v) => a + v, 0) / d.length; return d.every((v) => Math.abs(v - m) < Math.max(3, m * 0.012)) ? m : null; };
    for (const [l, centered] of [[x, false], [mids, true]] as const) { const p = step([...l]); if (p === null) continue; const gap = Math.round(n * p - W); const w = (W - gap * (n - 1)) / n; if (gap < 0 || gap > 140 || (centered ? Math.abs(l[0]! - start - w / 2) > 6 : Math.abs(l[0]! - start) > 6) || top.some((c) => c.box.w > w + 3)) continue; return { cols: `repeat(${n},minmax(0,1fr))`, gap, at: top.map((_, i) => ({ x: start + i * (w + gap), w })), even: true }; }
    const pitch = x.slice(1).map((v, i) => v - x[i]!); const last = end - x.at(-1)!; let gap = n > 2 ? pitch.at(-1)! - last : -1;
    if (gap < 8 || gap > 120 || top.some((c, i) => i < n - 1 && right(c.box) > x[i + 1]! - gap + 2)) {
      // Any space is possible that leaves the lines of the text as they are.
      let low = 0; let high = Math.min(...top.slice(1).map((c, i) => c.box.x - right(top[i]!.box))); top.slice(0, -1).forEach((c, i) => each(c, (y) => { if (y.wrap && y.words && y.words.lines.length > 1 && y.box.x < c.box.x + 4) low = Math.max(low, pitch[i]! - y.wrap.limit + 1); })); high = Math.max(8, high); gap = Math.round(Math.min(high, Math.max(low, Math.min(48, high))));
    }
    const w = [...pitch.map((p) => p - gap), last]; const min = Math.min(...w); return { cols: w.map((v) => `minmax(0,${Math.round((v / min) * 1000) / 1000}fr)`).join(' '), gap: Math.round(gap), at: w.map((v, i) => ({ x: x[i]!, w: v })), even: false };
  }
  private columns(b: Leaf, area: Box, n: number, extra: string): string {
    const top = b.children.slice(0, n); const t = this.tracks(top, area); const mids = top.map((x) => x.box.y + x.box.h / 2); const highs = top.map((x) => x.box.h); const ends = top.map((x) => bottom(x.box)); const differ = Math.max(...highs) - Math.min(...highs) > 12; const tops = top.map((x) => x.box.y); const apart = (l: number[]): number => Math.max(...l) - Math.min(...l); const mid = apart(mids) < 8 || (apart(mids) < 16 && apart(tops) > 30 && apart(ends) > 30); const align = !differ ? '' : mid ? ';align-items:center' : Math.max(...ends) - Math.min(...ends) < 3 ? ';align-items:end' : top.every((x) => x.kind === 'surface') ? ';align-items:start' : '';
    // Cards in a row share their space. The tallest one shows the space at the bottom.
    for (let i = 0; i < b.children.length; i += n) { const l = b.children.slice(i, i + n).filter((x) => x.kind === 'surface' && !isButton(x) && !isField(x)); if (l.length > 1) { const all = l.map((x) => this.padding(x)); const p = [0, 1, 2, 3].map((k) => Math.min(...all.map((q) => q[k]!))); const up = this.pads.get(b.children[0]!); const own = i && up && up.every((v, k) => Math.abs(v - p[k]!) < 3) ? up : p; for (const x of l) if (!this.pads.has(x)) this.pads.set(x, own); } }
    // Text next to a picture is often a little above or below the exact middle, because of an empty margin.
    const tall = top.reduce((a, x) => (x.box.h > a.box.h ? x : a)); const low = (x: Leaf): string => { const off = mid && differ && n === b.children.length ? round(2 * (tall.box.y + tall.box.h / 2 - x.box.y - x.box.h / 2)) : 0; return Math.abs(off) > 3 ? this.s.of('cell', `padding-${off > 0 ? 'bottom' : 'top'}:${Math.abs(off)}px`) : ''; };
    const parts: string[] = []; const level = this.level; b.children.forEach((x, i) => { this.level = level; const cell = t.at[i % n]!; const box = { ...x.box, x: cell.x, w: cell.w }; const html = this.block(x, box); parts.push(x.kind === 'surface' && !isButton(x) && !isField(x) ? html : `<div${classes(low(x))}>\n${html}\n</div>`); });
    const down = b.children.length > n ? Math.max(0, b.children[n]!.box.y - Math.max(...top.map((x) => bottom(x.box)))) : t.gap; const two = (t.even ? n === 4 || n === 6 || (n === 3 && b.children.length % 2 === 0) : n > 2 && b.children.length % 2 === 0) || n === 4;
    // A button keeps its own width. On tablets, a column with a long word such as an email address takes the space it needs.
    const end = n === b.children.length && isButton(top.at(-1)!) && Math.abs(right(top.at(-1)!.box) - right(area)) < 4; const cols = end ? [...t.at.slice(0, -1).map((c) => (n === 2 ? 'minmax(0,1fr)' : `minmax(0,${Math.round(c.w)}fr)`)), 'auto'].join(' ') : t.cols; const share = t.at.reduce((a, c) => a + c.w, 0);
    const tight = !two && !end && n === b.children.length && top.some((x, i) => { let need = 0; each(x, (y) => { for (const l of y.words?.lines ?? []) for (const w of l.words) if (w.to - w.from > need) need = w.to - w.from; }); return need > ((720 - t.gap * (n - 1)) * t.at[i]!.w) / share - 2; });
    return `<div class="${['columns', two ? 'by-two' : tight ? this.s.fit(n) : '', this.s.of('columns', `grid-template-columns:${cols};gap:${round(down)}px ${t.gap}px${align}`), extra].filter(Boolean).join(' ')}">\n${parts.join('\n')}\n</div>`;
  }

  private middle(b: Box, area: Box): boolean { return b.x - area.x > 24 && Math.abs(b.x + b.w / 2 - area.x - area.w / 2) < 8; }
  private centered(b: Leaf, area: Box): boolean { const l = b.words!.lines; const mid = area.x + area.w / 2; const gap = b.box.x - area.x; if (l.length > 1) { const lefts = l.map((x) => x.box.x); if (Math.max(...lefts) - Math.min(...lefts) < 4) return false; } return gap > 10 && Math.abs(b.box.x + b.box.w / 2 - mid) < Math.max(5, area.w * 0.012); }
  /** Where a link leads. Texts without a visible destination are listed for the owner. */
  private link(t: string, far = false): string { if (isEmail(t)) return `mailto:${t}`; if (isPhone(t)) return `tel:${t.replace(/[^\d+]/g, '')}`; const to = this.s.ask(this.page_.file, t, far); if (!to) this.counts.links.push(t); return to ?? '#'; }
  private image(b: Leaf, alt = '', extra = ''): string { const p = b.pic!; const r = p.radius === 999 ? (Math.abs(b.box.w - b.box.h) < 4 ? '50%' : `${Math.round(b.box.h / 2)}px`) : `${Math.min(p.radius, 60)}px`; return `<img src="${p.file}" width="${b.box.w}" height="${b.box.h}" alt="${esc(alt)}"${classes(p.radius ? this.s.of('round', `border-radius:${r}`) : '', extra)}>`; }

  /** Rows of short texts under the same column edges, with lines between them. */
  private table(l: Leaf[]): { html: string; used: number; top: number; end: number } | null {
    const cells = (x: Leaf | undefined): Leaf[] | null => (x?.kind === 'row' && x.children.length > 1 && x.children.every((y) => y.words?.lines.length === 1) ? x.children : null); const head = cells(l[0]); if (!head) return null; const rows = [head]; const lines: Leaf[] = []; let i = 1;
    for (; i < l.length; i++) { if (l[i]!.kind === 'line') { lines.push(l[i]!); continue; } const r = cells(l[i]); if (!r || r.length !== head.length || r.some((x, k) => Math.abs(x.box.x - head[k]!.box.x) > 8 && Math.abs(right(x.box) - right(head[k]!.box)) > 8)) break; rows.push(r); }
    if (rows.length < 3 || lines.length < 2) return null; for (const x of rows.flat()) this.word(x); const rule = lines[0]!; const bold = head.every((x) => x.look!.weight >= 600) && !rows[1]!.every((x) => x.look!.weight >= 600); const pitch = round((rows.at(-1)![0]!.box.y - rows[0]![0]!.box.y) / (rows.length - 1)); const side = round(Math.min(24, Math.max(0, head[0]!.box.x - rule.box.x))); const top = rule.box.y + rule.box.h - pitch; const end = lines.length >= rows.length ? bottom(lines.at(-1)!.box) : rows.at(-1)![0]!.box.y + pitch;
    const width = head.map((x, k) => Math.round((((head[k + 1]?.box.x ?? right(rule.box) + side) - x.box.x) / rule.box.w) * 1000) / 10); const td = (x: Leaf, tag: string): string => `<${tag}>${esc(textOf(x))}</${tag.split(' ')[0]}>`; const style = this.s.text(rows[1]![0]!.look!, 'p', this.ink); if (bold) this.s.text({ ...head[0]!.look! }, 'p', this.ink);
    const name = this.s.of('table', `--rule:${this.s.color(rule.stroke!)};--row:${pitch}px;--side:${side}px${bold ? `;--head:${head[0]!.look!.weight}` : ''}`); width.forEach((w, k) => this.s.cell(`.${name} ${bold ? 'th' : 'td'}:nth-child(${k + 1}){width:${w}%}`));
    return { used: i, top, end, html: `<table class="${[name, style].filter(Boolean).join(' ')}">${bold ? `<thead><tr>${head.map((x) => td(x, 'th scope="col"')).join('')}</tr></thead>` : ''}<tbody>${rows.slice(bold ? 1 : 0).map((r) => `<tr>${r.map((x) => td(x, 'td')).join('')}</tr>`).join('')}</tbody></table>` };
  }

  private isForm(b: Leaf): boolean { return b.children.filter(isField).length >= 2 || (b.children.some(isField) && b.children.some(isButton)); }
  private field(b: Leaf, label: string, extra = '', look: Look | null = null, drop = 6): string {
    this.counts.fields++; const id = `field-${this.counts.fields}`; const name = slugOf(label.replace(/\(.*\)|\*/g, '')).replace(/-/g, '_') || `field_${this.counts.fields}`; const type = /mail/i.test(label) ? 'email' : /phone|tel|mobile/i.test(label) ? 'tel' : /date/i.test(label) ? 'date' : 'text'; const inner = filled(b) ? first(b) : null; const side = inner ? round(Math.max(4, inner.box.x - b.box.x - (b.thick ?? 1))) : 12;
    const style = this.s.of('field', `padding:8px ${side}px;border:${b.thick ?? 1}px solid ${this.s.color(b.border ?? b.bg)};border-radius:${b.radius ?? 0}px;background:${this.s.color(b.bg)};min-height:${b.box.h}px`); const tag = this.s.label(look ?? this.s.base, round(Math.max(0, drop)));
    return `<p${classes(extra)}><label for="${id}"${classes(tag)}>${esc(label)}</label>${inner ? this.value(b, inner, id, name, style) : b.box.h > 80 ? `<textarea id="${id}" name="${name}" class="${style}"></textarea>` : `<input id="${id}" name="${name}" type="${type}" class="${style}">`}</p>`;
  }
  /** A field with text in it. An arrow at its end makes it a choice list. The other choices are not visible in a picture. */
  private value(b: Leaf, inner: Leaf, id: string, name: string, style: string): string { const t = inner.words!.lines[0]!.text; let arrow = false; each(b, (x) => { if (!x.words && x.kind === 'image' && x.box.x > b.box.x + b.box.w * 0.8) arrow = true; }); if (arrow) { this.counts.choices++; return `<select id="${id}" name="${name}" class="${style}"><option>${esc(t)}</option></select>`; } return `<input id="${id}" name="${name}" type="text" placeholder="${esc(t)}" class="${style}">`; }
  private form(b: Leaf, area: Box, extra: string): string {
    const out: string[] = []; const start = b.children.findIndex((x, i) => isField(x) || (x.words && b.children[i + 1] && isField(b.children[i + 1]!))); const before = b.children.slice(0, start); const rest = b.children.slice(start); let end = before.length ? bottom(before.at(-1)!.box) : b.box.y;
    for (let i = 0; i < rest.length; i++) {
      const x = rest[i]!; const next = rest[i + 1]; const space = round(Math.max(0, x.box.y - end)); const gap = space && (i || before.length) ? this.s.of('space', `margin-top:${space}px`) : ''; end = bottom(x.box);
      if (x.words && next && isField(next)) { this.word(x); out.push(this.field(next, textOf(x), gap, x.look!, next.box.y - bottom(x.box))); end = bottom(next.box); i++; } else if (isField(x)) out.push(this.field(x, `Field ${this.counts.fields + 1}`, gap)); else if (isButton(x)) { const w = first(x); this.word(w); out.push(`<button type="submit"${classes(this.s.buttonClass(this.buttonLook(x)), gap)}>${esc(this.said(w))}</button>`); } else out.push(this.block(x, area, gap));
    }
    const lead = before.length ? this.stack({ ...b, children: before }, area, '') : ''; return `${extra ? `<div class="${extra}">` : ''}${lead}\n<form method="post" action="#">\n${out.join('\n')}\n</form>${extra ? '</div>' : ''}`;
  }
}
