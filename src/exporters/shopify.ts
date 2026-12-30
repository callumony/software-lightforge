/** Shopify theme (Online Store 2.0). Sections keep the original HTML, and text, images, links and cards become theme editor settings. */
import fs from 'node:fs/promises';
import path from 'node:path';
import { sha256 } from '../core/intake/intake.ts';
import { attr, byTag, classesOf, descendants, elements, isInlineOnly, isTag, isText, plain, textOf, type ChildNode, type Element } from '../core/model/dom.ts';
import { inlineHtml } from '../core/model/inline.ts';
import type { SitePage } from '../core/model/site.ts';
import { zipDir } from '../release/package.ts';
import { cleanSvg, csv, esc, gap, isDropped, partOf, prepare, safeAttrs, sectionsOf, target, type ExportInput, type ExportResult, type Prepared } from './common.ts';
import { storeCss, storeTemplates } from './shopify-store.ts';

type Value = string | boolean | number;
interface Setting { type: string; id: string; label: string; info?: string }
interface Piece { liquid: string; settings: Setting[]; values: Record<string, Value>; blocks?: { type: string; name: string; settings: Setting[]; items: Record<string, Value>[] } }

const SIMPLE = new Set(['b', 'strong', 'i', 'em', 'u', 'a', 'br']);
const liquidSafe = (s: string): string => s.replace(/\{(?=[{%])/g, '&#123;');
const json = (v: unknown): string => JSON.stringify(v, null, 2);
/** Setting values are stored as plain text, where a double brace would start a dynamic source. */
const value = (s: string): string => s.replace(/\{\{/g, '{ {').replace(/\{%/g, '{ %');

export function route(p: SitePage | undefined, hash: string, query: string): string { return `${!p || p.isHome ? '/' : `/pages/${handle(p)}`}${query}${hash ? `#${hash}` : ''}`; }
/** Shopify pages have one level, so a child page carries its parent's name when the short one is taken. */
const taken = new WeakMap<Prepared, Map<string, string>>(); let current: Prepared;
function handle(p: SitePage): string {
  let m = taken.get(current);
  if (!m) { m = new Map(); taken.set(current, m); for (const x of current.site.pages) { let h = x.slug; if ([...m.values()].includes(h)) h = x.route.split('/').filter(Boolean).join('-'); m.set(x.key, h); } }
  return m.get(p.key)!;
}

class Writer {
  settings: Setting[] = []; values: Record<string, Value> = {}; n: Record<string, number> = {}; blocks: Piece['blocks'];
  prefix = 'section'; ids = new Map<string, string>(); p: Prepared; page: SitePage;
  constructor(p: Prepared, page: SitePage) { this.p = p; this.page = page; }
  add(type: string, base: string, label: string, v: Value, info?: string): string {
    this.n[base] = (this.n[base] ?? 0) + 1; const id = `${base}_${this.n[base]}`; const text = this.n[base]! > 1 ? `${label} ${this.n[base]}` : label;
    this.settings.push({ type, id, label: text, ...(info ? { info } : {}) }); if (v !== '') this.values[id] = typeof v === 'string' ? value(v) : v; return `${this.prefix}.settings.${id}`;
  }
  attributes(e: Element, extra: [string, string][] = [], drop: string[] = []): string {
    const all = [...safeAttrs(this.p, e).filter(([k]) => !drop.includes(k)), ...extra];
    // A card's panel starts open or closed as its own setting says.
    const panel = Boolean(this.open && this.panel && attr(e, 'id') === this.panel);
    return `${panel ? `{% unless ${this.open} %} hidden{% endunless %}` : ''}${all.filter(([k]) => !(panel && k === 'hidden')).map(([k, v]) => {
      if (k === 'aria-expanded' && this.open) return ` aria-expanded="{{ ${this.open} }}"`;
      if (['id', 'for', 'aria-controls', 'aria-labelledby', 'aria-describedby'].includes(k)) { const own = v.split(/\s+/).map((x) => this.ids.get(x) ?? liquidSafe(esc(x))).join(' '); return ` ${k}="${own}"`; }
      return v === '' ? ` ${k}` : ` ${k}="${liquidSafe(esc(v))}"`;
    }).join('')}`;
  }
  href(raw: string): string { const t = target(this.p, this.page, raw); return t.file ? `asset:${t.file}` : t.url ?? route(t.page, t.hash, t.query); }
  children(e: { children: unknown[] }): string { return (e.children as ChildNode[]).map((c) => this.node(c)).join(''); }

  /** One editable text. Simple formatting stays editable; anything richer is split into its parts. */
  text(e: Element, label: string): string {
    const o = this.p.mapping.nodeIds.get(e); void o;
    const only = [...descendants(e)].every((x) => SIMPLE.has(x.name) && !classesOf(x).length);
    if (!elements(e).length) { const t = plain(e); return `{{ ${this.add(t.length > 90 ? 'textarea' : 'text', base(label), label, t)} | escape }}`; }
    // A link on its own gets a text field and an address field, which are easier to edit than formatted text.
    if (!only || !plain(e) || (elements(e).length === 1 && elements(e)[0]!.name === 'a' && plain(elements(e)[0]!) === plain(e))) return this.children(e);
    const html = inlineHtml(e.children as ChildNode[], { href: (r) => this.href(r).replace(/^asset:/, '/'), src: () => null });
    if ([...descendants(e)].some((x) => x.name === 'a' && this.href(attr(x, 'href') ?? '').startsWith('asset:'))) return this.children(e);
    return `{{ ${this.add('inline_richtext', base(label), label, html)} }}`;
  }

  node(n: ChildNode): string {
    if (isText(n)) return textOf(n).trim() ? (parentIsText(n) ? this.bare(n.data) : liquidSafe(esc(n.data))) : n.data.replace(/\s+/g, ' ');
    if (isDropped(n) || !isTag(n)) return '';
    const e = n; const t = e.name; const o = this.p.mapping.nodeIds.get(e);
    if (o && this.skip?.has(o)) return '';
    if (t === 'svg') return liquidSafe(cleanSvg(e));
    if (t === 'img') return this.image(e);
    if (t === 'picture') { const i = byTag(e, 'img')[0]; return i ? this.image(i) : ''; }
    if (t === 'form') return this.form(e);
    if (t === 'iframe') {
      const src = attr(e, 'src') ?? ''; const yt = /youtube(?:-nocookie)?\.com\/embed\/([\w-]+)/.exec(src); const vm = /player\.vimeo\.com\/video\/(\d+)/.exec(src);
      if (!yt && !vm) { this.p.findings.push(gap('embed', `The frame from ${src.slice(0, 80) || 'an unknown address'} was left out`, 'Add it in the theme editor with a Custom liquid section or an app.', this.page.file)); return ''; }
      const s = this.add('video_url', 'video', 'Video', yt ? `https://www.youtube.com/watch?v=${yt[1]}` : `https://vimeo.com/${vm![1]}`);
      return `{% if ${s} %}<iframe${this.attributes(e, [], ['loading', 'title'])} loading="lazy" title="${liquidSafe(esc(attr(e, 'title') ?? 'Video'))}" src="{% if ${s}.type == 'youtube' %}https://www.youtube-nocookie.com/embed/{{ ${s}.id }}{% else %}https://player.vimeo.com/video/{{ ${s}.id }}{% endif %}" allowfullscreen></iframe>{% endif %}`;
    }
    if (t === 'canvas') { this.p.findings.push(gap('unsupported_element', 'A drawing made by a script was left out', 'Replace it with an image.', this.page.file)); return ''; }
    if (t === 'video' || t === 'audio' || t === 'source') {
      const a = attr(e, 'src') ? this.p.site.asset(attr(e, 'src')!, this.page.file, t) : null; const poster = attr(e, 'poster') ? this.p.site.asset(attr(e, 'poster')!, this.page.file, 'poster') : null;
      return `<${t}${this.attributes(e)}${a?.output ? ` src="{{ '${a.output}' | asset_url }}"` : ''}${poster?.output ? ` poster="{{ '${poster.output}' | asset_url }}"` : ''}>${t === 'source' ? '' : `${this.children(e)}</${t}>`}`;
    }
    if (t === 'nav' && this.menus) { const m = this.menu(e); if (m) return m; }
    if (t === 'a') {
      const to = this.href(attr(e, 'href') ?? ''); const asset = /^asset:(.+)$/.exec(to); const label = labelText(e) ? `${labelText(e).slice(0, 30)} link` : 'Link';
      let url: string;
      if (/^(mailto|tel):/i.test(to) || to.startsWith('#')) { const s = this.add('text', 'link', label, to); url = `{{ ${s} | escape }}`; }
      else { const s = this.add('url', 'link', label, asset ? '' : to, asset ? 'Leave empty to use the file that came with the design.' : undefined); url = asset ? `{% if ${s} != blank %}{{ ${s} }}{% else %}${this.file(asset[1]!, 'File that came with the design')}{% endif %}` : `{{ ${s} | default: '#' }}`; }
      return `<a${this.attributes(e)} href="${url}">${this.inner(e, 'Button text')}</a>`;
    }
    if (VOID.has(t)) return `<${t}${this.attributes(e)}>`;
    const cards = this.repeat(e); if (cards) return cards;
    return `<${t}${this.attributes(e)}>${this.inner(e, NAME[t] ?? 'Text')}</${t}>`;
  }
  inner(e: Element, label: string): string { return plain(e) && isInlineOnly(e) && !byTag(e, 'img').length && !byTag(e, 'svg').length ? this.text(e, label) : this.children(e); }
  bare(raw: string): string { const [, a, t, b] = /^(\s*)([\s\S]*?)(\s*)$/.exec(raw)!; return `${a ? ' ' : ''}{{ ${this.add('text', 'text', 'Text', t!.replace(/\s+/g, ' '))} | escape }}${b ? ' ' : ''}`; }

  /** The address of a packaged file. Cards share one template, so each card stores its own file name. */
  file(name: string, label: string): string {
    if (this.prefix === 'section') return `{{ '${name}' | asset_url }}`;
    return `{{ ${this.add('text', 'file', label, name, 'A file name in the theme. It is used while the setting above is empty.')} | asset_url }}`;
  }
  image(e: Element): string {
    const a = this.p.site.asset(attr(e, 'src') ?? '', this.page.file, 'img'); const alt = attr(e, 'alt') ?? ''; const s = this.add('image_picker', 'image', 'Image', '', 'Leave empty to use the picture that came with the design.');
    const text = alt ? `{{ ${this.add('text', 'image_alt', 'Image description', alt)} | escape }}` : ''; const width = Number(attr(e, 'width')) || a?.width || 1200; const height = Number(attr(e, 'height')) || a?.height || 0;
    const rest = this.attributes(e, [], ['alt', 'width', 'height', 'loading', 'fetchpriority']); const load = this.hero ? ' fetchpriority="high"' : ' loading="lazy"'; this.hero = false;
    const full = Math.min(3840, Math.max(width, a?.width ?? width)); const sizes = [360, 540, 720, 960, 1200, 1600, 2000].filter((w) => w < full * 2);
    return `{% if ${s} != blank %}<img${rest} src="{{ ${s} | image_url: width: ${full} }}" srcset="${sizes.map((w) => `{{ ${s} | image_url: width: ${w} }} ${w}w`).join(', ')}" sizes="(min-width: ${width}px) ${width}px, 100vw" alt="{{ ${s}.alt | default: ${text ? text.replace(/^\{\{ (.*?) \| escape \}\}$/, '$1') : "''"} | escape }}" width="${width}" height="{{ ${width} | divided_by: ${s}.aspect_ratio | round }}"${load}>{% else %}${a?.output ? `<img${rest} src="${this.file(a.output, 'Picture that came with the design')}" alt="${text}"${width ? ` width="${width}"` : ''}${height ? ` height="${height}"` : ''}${load}>` : ''}{% endif %}`;
  }

  /** The first list of links can be driven by a Shopify menu. Until one is chosen, the original links are shown. */
  menu(e: Element): string | null {
    const list = byTag(e, 'ul')[0]; const items = list ? elements(list).filter((x) => x.name === 'li') : []; const link = items[0] && byTag(items[0], 'a')[0]; if (!list || items.length < 2 || !link) return null;
    this.menus = false; const s = this.add('link_list', 'menu', 'Menu', '', 'Choose a menu from Content, Menus. Leave empty to use the links that came with the design.');
    const cls = (x: Element): string => { const c = classesOf(x).filter((y) => !/^(active|current|is-active|is-current)$/.test(y)).join(' '); return c ? ` class="${liquidSafe(esc(c))}"` : ''; };
    const one = (v: string): string => `<a${cls(link)} href="{{ ${v}.url }}"{% if ${v}.current %} aria-current="page"{% endif %}>{{ ${v}.title | escape }}</a>`;
    const sub = byTag(items.find((i) => byTag(i, 'ul').length) ?? list, 'ul')[0];
    const loop = `{% for link in ${s}.links %}<li${cls(items[0]!)}>${one('link')}{% if link.links != blank %}<ul${sub && sub !== list ? cls(sub) : ''}>{% for child in link.links %}<li>${one('child')}</li>{% endfor %}</ul>{% endif %}</li>{% endfor %}`;
    const old = this.children(list); const open = `<ul${this.attributes(list)}>`;
    const render = (x: Element): string => (x === list ? `${open}{% if ${s} != blank %}${loop}{% else %}${old}{% endif %}</ul>` : `<${x.name}${this.attributes(x)}>${(x.children as ChildNode[]).map((c) => (isTag(c) && (c === list || byTag(c, 'ul').includes(list)) ? render(c) : this.node(c))).join('')}</${x.name}>`);
    return render(e);
  }

  form(e: Element): string {
    const note = attr(e, 'data-success') ?? 'Thank you. Your message has been sent.'; const taken = new Map<Element, [string, string][]>(); let body = false; let mail = false;
    for (const f of [...descendants(e)].filter((x) => ['input', 'textarea', 'select'].includes(x.name))) {
      const type = (attr(f, 'type') ?? '').toLowerCase(); if (['submit', 'button', 'reset', 'image'].includes(type)) continue;
      if (type === 'file') { this.p.findings.push(gap('form_file', 'Shopify contact forms cannot take files, so a file field was left out', 'Use a form app if visitors need to send files.', this.page.file)); this.drop.add(f); continue; }
      const id = attr(f, 'id'); const lab = byTag(e, 'label').find((l) => (id && attr(l, 'for') === id) || byTag(l, f.name).includes(f)); const name = lab ? plain(lab) : (attr(f, 'name') ?? 'Field');
      let key = name.replace(/[[\]"]/g, '').slice(0, 60); if (type === 'email' && !mail) { key = 'email'; mail = true; } else if (f.name === 'textarea' && !body) { key = 'body'; body = true; }
      taken.set(f, [['name', `contact[${key}]`]]);
    }
    if (!mail) this.p.findings.push(gap('form_email', 'This form has no email field. Shopify needs one to let you reply', 'Add an email field to the form in the section file.', this.page.file));
    const kids = (x: Element): string => (x.children as ChildNode[]).map((c) => (isTag(c) ? field(c) : this.node(c))).join('');
    const ok = this.add('text', 'success', 'Message after sending', note); const status = [...descendants(e)].find((x) => attr(x, 'role') === 'status' && !plain(x)); const sent = `{% if form.posted_successfully? %}{{ ${ok} | escape }}{% endif %}`;
    const field = (x: Element): string => {
      if (this.drop.has(x)) return '';
      if (x === status) return `<${x.name}${this.attributes(x)}>${sent}</${x.name}>`;
      const n = taken.get(x);
      if (x.name === 'select') return `<select${this.attributes(x, n, ['name'])}>${byTag(x, 'option').map((q) => `<option${this.attributes(q)}>${liquidSafe(esc(plain(q)))}</option>`).join('')}</select>`;
      if (n) return x.name === 'textarea' ? `<textarea${this.attributes(x, n, ['name'])}>{{ form.body | escape }}</textarea>` : `<input${this.attributes(x, n, ['name'])}${['', 'text', 'email', 'tel', 'url'].includes(attr(x, 'type') ?? '') && n[0]![1] === 'contact[email]' ? ' value="{{ form.email | escape }}"' : ''}>`;
      return [...descendants(x)].some((y) => taken.has(y) || this.drop.has(y) || y === status) ? `<${x.name}${this.attributes(x)}>${kids(x)}</${x.name}>` : this.node(x);
    };
    const plainAttrs = safeAttrs(this.p, e).filter(([k]) => !/^(novalidate|data-success.*|enctype|target)$/i.test(k)).map(([k, v]) => `${k}: '${v.replace(/['{}%]/g, '')}'`).join(', ');
    return `{% form 'contact'${plainAttrs ? `, ${plainAttrs}` : ''} %}${status ? '' : `{% if form.posted_successfully? %}<p class="lf-form-ok" role="status">{{ ${ok} | escape }}</p>{% endif %}`}{% if form.errors %}<div class="lf-form-errors" role="alert">{{ form.errors | default_errors }}</div>{% endif %}${kids(e)}{% endform %}`;
  }

  /** Repeated siblings with one structure, such as cards, become blocks that can be added, removed and reordered. */
  repeat(e: Element): string | null {
    if (this.prefix !== 'section' || this.blocks || this.page === undefined || ['ul', 'ol', 'dl', 'table', 'tbody', 'thead', 'tr', 'select', 'form', 'nav', 'p'].includes(e.name)) return null;
    const items = elements(e).filter((x) => !isDropped(x)); if (items.length < 2 || items.length > 50 || items.some((x) => !elements(x).length || x.name === 'form' || byTag(x, 'form').length)) return null;
    if (new Set(items.map(skeleton)).size !== 1 || (e.children as ChildNode[]).some((c) => isText(c) && c.data.trim())) return null;
    const aimed = new Set(items.flatMap((x) => [...descendants({ children: [x] })]).flatMap((x) => (attr(x, 'id') ? [attr(x, 'id')!] : [])));
    const out: { liquid: string; w: Writer }[] = items.map((x) => {
      const w = new Writer(this.p, this.page); w.prefix = 'block'; w.skip = this.skip;
      const inside = [...descendants({ children: [x] })]; const refs = new Set(inside.flatMap((y) => ['for', 'aria-controls', 'aria-labelledby', 'aria-describedby'].flatMap((k) => (attr(y, k) ?? '').split(/\s+/).filter(Boolean)))); let k = 0;
      for (const y of inside) { const id = attr(y, 'id'); if (!id || !aimed.has(id)) continue; k++; w.ids.set(id, refs.has(id) ? `part-${k}-{{ block.id }}` : `{{ ${w.add('text', 'anchor', 'Link name', id, 'Links that end in # and this name jump here.')} | default: block.id | escape }}`); }
      const open = inside.find((y) => attr(y, 'aria-expanded') !== undefined); if (open) { w.panel = attr(open, 'aria-controls') ?? null; w.open = w.add('checkbox', 'open', 'Open at first', attr(open, 'aria-expanded') === 'true'); }
      return { liquid: w.node(x), w };
    });
    const shape = (w: Writer): string => json(w.settings.map((s) => [s.type === 'textarea' ? 'text' : s.type, s.id]));
    if (out.some((x) => shape(x.w) !== shape(out[0]!.w))) return null;
    // Anything that differs between cards must be a setting, or every card would show the first one's version.
    const same = (f: (x: string) => string): boolean => new Set(out.map((x) => f(x.liquid.replace(/data-lf-node="[^"]*"/g, '')))).size === 1; const noSize = (x: string): string => x.replace(/(<img[^>]*?asset_url \}\}"[^>]*?) width="\d+"(?: height="\d+")?/g, '$1').replace(/width: \d+ \}\}|srcset="[^"]*" sizes="[^"]*"|width="\d+" height="\{\{ \d+/g, '');
    if (!same((x) => x) && !same(noSize)) return null;
    // The longest form of a setting decides its field, and labels stay general because they describe every card.
    const settings = out[0]!.w.settings.map((s, i) => ({ ...s, type: out.some((x) => x.w.settings[i]!.type === 'textarea') ? 'textarea' : s.type, label: s.label.endsWith(' link') ? 'Link' : s.label })); const seen: Record<string, number> = {};
    for (const s of settings) { const c = (seen[s.label] = (seen[s.label] ?? 0) + 1); if (c > 1) s.label = `${s.label} ${c}`; }
    const name = labelText(e, true) ?? 'Item'; const drawn = same((x) => x) ? out[0]!.liquid : out[0]!.liquid.replace(/(<img[^>]*?asset_url \}\}"[^>]*?) width="\d+"(?: height="\d+")?/g, '$1'); const first = drawn.replace(/^(<[\w-]+)/, '$1 {{ block.shopify_attributes }}');
    this.blocks = { type: 'item', name, settings, items: out.map((x) => x.w.values) };
    return `<${e.name}${this.attributes(e)}>{% for block in section.blocks %}${unmark(first, out.map((x) => x.liquid), this.p)}{% endfor %}</${e.name}>`;
  }
  skip: Set<string> | undefined; drop = new Set<Element>(); menus = false; hero = false; open: string | null = null; panel: string | null = null;
}

/** In test mode each card carries its own source marker, chosen by position. */
function unmark(first: string, all: string[], p: Prepared): string {
  if (![...p.attrs.values()].some((a) => 'data-lf-node' in a)) return first;
  const ids = all.map((l) => [...l.matchAll(/data-lf-node="([^"]+)"/g)].map((m) => m[1]!)); let i = 0;
  return first.replace(/data-lf-node="[^"]+"/g, () => { const k = i++; return `data-lf-node="{% case forloop.index0 %}${ids.map((x, n) => `{% when ${n} %}${x[k] ?? ''}`).join('')}{% endcase %}"`; });
}

const VOID = new Set(['br', 'hr', 'wbr', 'input', 'col', 'area', 'track']);
const NAME: Record<string, string> = { h1: 'Heading', h2: 'Heading', h3: 'Heading', h4: 'Heading', h5: 'Heading', h6: 'Heading', p: 'Text', li: 'List item', button: 'Button text', figcaption: 'Caption', blockquote: 'Quote', cite: 'Source', label: 'Label', td: 'Cell', th: 'Column heading', summary: 'Question', legend: 'Label' };
const base = (label: string): string => label.toLowerCase().replace(/[^a-z]+/g, '_');
const labelText = ((e: Element, card = false): string | null => { if (!card) return plain(e); const c = classesOf(elements(e)[0]!)[0]; return c ? c.replace(/[-_]+/g, ' ').replace(/^./, (x) => x.toUpperCase()).slice(0, 25) : null; }) as { (e: Element): string; (e: Element, card: true): string | null };
const parentIsText = (n: ChildNode): boolean => { const p = n.parent as Element | null; return Boolean(p && isTag(p as ChildNode) && (p.children as ChildNode[]).some((c) => isTag(c))); };
/** Structure without content. Two elements with one skeleton can share a template. */
function skeleton(e: Element): string {
  const free = /^(id|for|alt|src|srcset|sizes|href|width|height|title|datetime|hidden|loading|fetchpriority|aria-(controls|labelledby|describedby|expanded|label))$/;
  return `<${e.name} ${Object.entries(e.attribs).filter(([k]) => !free.test(k)).map(([k, v]) => `${k}=${v}`).sort().join(' ')}>${(e.children as ChildNode[]).filter((c) => (isText(c) ? c.data.trim() : isTag(c))).map((c) => (isTag(c) ? (isInlineOnly(c) && plain(c) && [...descendants(c)].every((x) => SIMPLE.has(x.name)) ? `<${c.name} ${attr(c, 'class') ?? ''}~${elements(c).length ? 'r' : 't'}>` : skeleton(c)) : '#')).join('')}</>`;
}

export async function exportShopify(o: ExportInput): Promise<ExportResult> {
  const slug = o.settings.slug; const theme = path.join(o.out, 'theme'); await fs.rm(o.out, { recursive: true, force: true });
  const p = await prepare(o, path.join(theme, 'assets')); current = p; const { site } = p; const files = new Map<string, string>();
  const skip = new Set(Object.entries(o.overrides).filter(([, v]) => v.block === 'skip').map(([k]) => k));
  const cssIds = new Set([...Object.values(p.css.pages), p.css.all].join('\n').match(/#[a-z][\w-]*(?=[^{}]*\{)/gi) ?? []);

  // Section files, shared by every place with the same structure.
  const known = new Map<string, { type: string; ids: string }>(); const used = new Set<string>(); let count = 0;
  const section = (page: SitePage, e: Element, label: string, kind: 'section' | 'header' | 'footer', hero: boolean): { type: string; settings: Record<string, Value>; blocks?: Record<string, { type: string; settings: Record<string, Value> }>; block_order?: string[] } => {
    const w = new Writer(p, page); w.skip = skip; w.menus = kind !== 'section'; w.hero = hero;
    // The wrapper that Shopify adds takes the place of the original element, so child selectors still match.
    const id = attr(e, 'id'); const own = ['section', 'div', 'article', 'aside', 'header', 'footer'].includes(e.name) && !Object.keys(e.attribs).some((k) => !['class', 'id'].includes(k)) && !(id && cssIds.has(`#${id}`)) && !o.marks;
    const inner = own ? `${id ? `<span id="${liquidSafe(esc(id))}" class="lf-anchor"></span>` : ''}${w.repeat(e) ? '' : ''}` : '';
    let liquid: string;
    if (own) { const w2 = new Writer(p, page); w2.skip = skip; w2.menus = w.menus; w2.hero = hero; const full = w2.repeat(e); liquid = `${inner}${full ? full.replace(/^<[^>]+>/, '').replace(/<\/[\w-]+>$/, '') : w2.inner(e, NAME[e.name] ?? 'Text')}`; Object.assign(w, { settings: w2.settings, values: w2.values, blocks: w2.blocks }); }
    else liquid = w.node(e);
    const schema = { name: label.slice(0, 25), tag: own ? e.name : 'div', class: own ? (attr(e, 'class') ?? '') : 'lf-plain', settings: w.settings, ...(w.blocks ? { blocks: [{ type: w.blocks.type, name: w.blocks.name, settings: w.blocks.settings }], max_blocks: 50 } : {}) };
    const key = sha256(`${liquid}|${json({ ...schema, name: '', settings: w.settings.map((s) => [s.type, s.id]) })}|${kind}`); let hit = known.get(key);
    const blocks = w.blocks ? Object.fromEntries(w.blocks.items.map((v, i) => [`item_${i + 1}`, { type: w.blocks!.type, settings: v }])) : undefined;
    if (!hit) {
      let type = kind === 'section' ? `lf-${label.toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 40) || 'section'}` : `lf-${kind}`; while (used.has(type)) type = `lf-section-${++count}`; used.add(type); hit = { type, ids: key }; known.set(key, hit);
      if (!schema.class) delete (schema as { class?: string }).class;
      const preset = kind === 'section' ? { presets: [{ name: schema.name, category: 'From your design', settings: w.values, ...(w.blocks ? { blocks: w.blocks.items.map((v) => ({ type: 'item', settings: v })) } : {}) }], disabled_on: { groups: ['header', 'footer'] } } : { enabled_on: { groups: [kind] } };
      files.set(`sections/${type}.liquid`, `${liquid.trim()}\n\n{% schema %}\n${json({ ...schema, ...preset })}\n{% endschema %}\n`);
    }
    return { type: hit.type, settings: w.values, ...(blocks ? { blocks, block_order: Object.keys(blocks) } : {}) };
  };

  for (const page of site.pages) {
    const { list } = sectionsOf(p, page); const sections: Record<string, unknown> = {}; const order: string[] = [];
    for (const s of list) { const id = p.mapping.nodeIds.get(s.element); if (id && skip.has(id)) continue; const key = `section_${order.length + 1}`; sections[key] = section(page, s.element, s.label, 'section', order.length === 0); order.push(key); }
    if (order.length > 25) p.findings.push(gap('too_many_sections', `${page.title} has ${order.length} sections. Shopify allows 25`, 'Group sections in Map, then export again.', page.file));
    files.set(page.isHome ? 'templates/index.json' : `templates/page.${handle(page)}.json`, json({ sections, order }));
  }
  for (const which of ['header', 'footer'] as const) {
    const part = p.mapping.parts.find((x) => x.slug === which); const page = part ? site.page(part.pages[0]!) : null; const e = page ? partOf(page, which) : null;
    files.set(`sections/${which}-group.json`, json({ type: which, name: which === 'header' ? 'Header' : 'Footer', sections: page && e ? { main: section(page, e, which === 'header' ? 'Header' : 'Footer', which, false) } : {}, order: page && e ? ['main'] : [] }));
  }

  // Layout and styles.
  const mainOf = (x: SitePage): Element | null => sectionsOf(p, x).main; const attrsOf = (e: Element | null): string => (e ? safeAttrs(p, e).filter(([k]) => k !== 'id').map(([k, v]) => ` ${k}="${liquidSafe(esc(v))}"`).join('') : '');
  const byTemplate = (f: (x: SitePage) => string): string => { const v = site.pages.map((x) => [x.isHome ? 'index' : `page.${handle(x)}`, f(x)] as const).filter(([, y]) => y); if (!v.length) return ''; return `{%- case lf_template -%}${v.map(([t, y]) => `{%- when '${t}' -%}${y}`).join('')}{%- endcase -%}`; };
  const colors = p.colors.slice(0, 40).map((c) => ({ type: 'color', id: `color${c.name.replace(/-+/g, '_').toLowerCase()}`, label: c.label, default: c.value, name: c.name }));
  await fs.writeFile(path.join(theme, 'assets/site.css'), `${p.css.all}\n${storeCss(p)}`);
  for (const [k, css] of Object.entries(p.css.pages)) await fs.writeFile(path.join(theme, `assets/page-${k}.css`), css);
  if (p.js) await fs.writeFile(path.join(theme, 'assets/behavior.js'), p.js);
  const icon = site.favicon ? site.assets.get(site.favicon)?.output : null;
  files.set('layout/theme.liquid', `<!doctype html>
<html lang="{{ request.locale.iso_code }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
{%- liquid
  assign lf_template = template.name
  if template.suffix != blank
    assign lf_template = template.name | append: '.' | append: template.suffix
  endif
-%}
<title>{{ page_title }}{% if current_tags %} &ndash; {{ current_tags | join: ', ' }}{% endif %}{% if current_page != 1 %} &ndash; {{ current_page }}{% endif %}{% unless page_title contains shop.name %} &ndash; {{ shop.name }}{% endunless %}</title>
{% if page_description %}<meta name="description" content="{{ page_description | escape }}">{% endif %}
<link rel="canonical" href="{{ canonical_url }}">
{% render 'social-meta' %}
{% if settings.favicon != blank %}<link rel="icon" href="{{ settings.favicon | image_url: width: 96, height: 96 }}">${icon ? `{% else %}<link rel="icon" href="{{ '${icon}' | asset_url }}">` : ''}{% endif %}
{{ 'site.css' | asset_url | stylesheet_tag: preload: true }}
${byTemplate((x) => (p.css.pages[x.key] ? `{{ 'page-${x.key}.css' | asset_url | stylesheet_tag }}` : ''))}
${colors.length ? `<style>:root{${colors.map((c) => `${c.name}:{{ settings.${c.id} }};`).join('')}}</style>` : ''}
{{ content_for_header }}
</head>
<body class="${byTemplate((x) => liquidSafe(esc(classesOf(x.body).join(' '))))}">
<a class="lf-skip" href="#main-content">{{ 'accessibility.skip_to_content' | t }}</a>
{% sections 'header-group' %}
{%- capture lf_main -%}${byTemplate((x) => (mainOf(x) ? attrsOf(mainOf(x)) : ''))}{%- endcapture -%}
<main id="main-content" tabindex="-1" {{ lf_main }}>
{{ content_for_layout }}
</main>
{% sections 'footer-group' %}
${p.js ? `<script src="{{ 'behavior.js' | asset_url }}" defer></script>` : ''}
</body>
</html>
`);
  files.set('config/settings_schema.json', json([
    { name: 'theme_info', theme_name: o.settings.name.slice(0, 25), theme_version: o.settings.version, theme_author: o.settings.author || 'Site owner', theme_documentation_url: 'https://help.shopify.com/manual/online-store/themes', theme_support_url: 'https://help.shopify.com/' },
    ...(colors.length ? [{ name: 'Colors', settings: colors.map(({ name: _n, ...c }) => c) }] : []),
    { name: 'Brand', settings: [{ type: 'image_picker', id: 'favicon', label: 'Browser icon', info: 'Square, at least 96 by 96 pixels.' }, { type: 'image_picker', id: 'share_image', label: 'Picture for shared links', info: '1200 by 630 pixels works best.' }] },
  ]));
  files.set('config/settings_data.json', json({ current: Object.fromEntries(colors.map((c) => [c.id, c.default])) }));
  for (const [f, t] of Object.entries(storeTemplates())) files.set(f, t);
  for (const [f, t] of files) { const to = path.join(theme, ...f.split('/')); await fs.mkdir(path.dirname(to), { recursive: true }); await fs.writeFile(to, `${t.trimEnd()}\n`); }

  // The set: theme, address changes and instructions.
  const pages = site.pages.filter((x) => !x.isHome); const moved = p.site.redirects.map((r) => { const x = site.pages.find((y) => y.route === r.to); return [r.from, x ? route(x, '', '') : r.to]; }).filter(([a, b]) => a !== b && a !== '/');
  await zipDir(theme, path.join(o.out, `${slug}-shopify-theme.zip`), '');
  await fs.writeFile(path.join(o.out, 'redirects.csv'), csv([['Redirect from', 'Redirect to'], ...moved as string[][]]));
  await fs.writeFile(path.join(o.out, 'SETUP.md'), guide(o, p, pages, moved.length));
  if (!o.marks && !o.keep) await fs.rm(theme, { recursive: true, force: true });
  return { platform: 'shopify', files: (await fs.readdir(o.out)).sort(), findings: p.findings };
}

function guide(o: ExportInput, p: Prepared, pages: SitePage[], moved: number): string {
  return `# Set up ${o.settings.name} on Shopify

## 1. Upload the theme

In your Shopify admin open **Online Store, Themes**. Choose **Add theme, Upload zip file** and pick \`${o.settings.slug}-shopify-theme.zip\`. It appears in your theme library. Nothing on your live store changes yet.

## 2. Create the pages

Shopify keeps pages apart from themes, so create each one under **Online Store, Pages**. Set the title, choose the template on the right, and check the address under **Search engine listing**. Leave the content box empty: the text is already in the template.

| Page title | Theme template | Address | Search description |
|---|---|---|---|
${pages.map((x) => `| ${x.title.replace(/\|/g, '/')} | ${handle(x)} | /pages/${handle(x)} | ${(x.meta.description ?? '').replace(/\|/g, '/')} |`).join('\n') || '| None | | | |'}

The template list shows the templates of your published theme. If a template is missing, publish the theme first or edit the page through **Customize** on this theme.

Home page title: ${p.site.pages.find((x) => x.isHome)?.meta.title ?? ''}. Description: ${p.site.pages.find((x) => x.isHome)?.meta.description ?? ''}. Enter both under **Online Store, Preferences**.

## 3. Check and edit

Open **Customize** on the theme. Each section of your design is a section you can move, hide or duplicate. Click text, pictures and buttons to change them. Cards are blocks you can add and reorder. Colors are under **Theme settings**. The header can use a Shopify menu: select it and choose one.

## 4. Keep old links working

${moved ? `Open **Content, Menus, URL redirects**, choose **Import** and pick \`redirects.csv\`. It has ${moved} old addresses.` : 'No addresses changed.'} Shopify only redirects addresses that no longer exist.

## 5. Publish

Preview the theme on a phone and a computer, send yourself a test message from the contact form, then choose **Publish**.

## Good to know

- Product, collection, cart, search and blog pages use your colors and fonts. They have a plain layout because your design had no store pages.
- Contact form messages go to the store's sender email in **Settings, Notifications**.
${p.findings.map((f) => `- ${f.message}. ${f.fix ?? ''}`).join('\n')}
`;
}
