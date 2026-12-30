/** Maps source elements to block specs, semantic nodes and CSS targets in one pass so the three can never disagree. */
import { createHash } from 'node:crypto';
import type { BlockSpec, Finding, Interaction, InteractionKind, Override, Role, SemNode } from '../../contracts/types.ts';
import { attr, byTag, classesOf, descendants, elements, find, isInlineOnly, isTag, isText, locOf, parentEl, plain, squash, type ChildNode, type Element } from '../model/dom.ts';
import { cleanInline, inlineHtml, type InlineCtx } from '../model/inline.ts';
import { INLINE_BACKGROUND, TOKEN_HOST, type Site, type SitePage } from '../model/site.ts';
import { toPx, type Cascade } from '../styles/css.ts';
import * as kb from './kadence.ts';

/** How an element's selector must be rewritten to reach the same box in block markup. */
export interface Target {
  /** Selector for the element's outer box, given its own classes; `&` stands for the class part. */
  outer: string;
  /** Path from the outer box to the box that owns states and most declarations. */
  inner?: string;
  /** Path from this box to its children, replacing a `>` combinator. */
  child?: string;
  /** Classes live on an ancestor under this prefix. */
  prefix?: string;
  /** Element whose block carries this element's classes when merged. */
  host?: Element;
  /** Keep the source tag in compounds. */
  tag: boolean;
  /** Declarations owned by block attributes, dropped from unconditional rules. */
  owned?: Set<string>;
  /** Always dropped, including inside media queries. */
  never?: Set<string>;
  /** Dropped inside media queries only, because an adapter reproduces the responsive state. */
  neverMedia?: Set<string>;
  skip?: boolean;
}
export interface Within { block: string; selector: string; index: number }
export interface MappedPage { key: string; blocks: BlockSpec[]; root: SemNode; css: string[] }
export interface MappedPart { slug: 'header' | 'footer'; tag: string; blocks: BlockSpec[]; root: SemNode; sticky: string | null; pages: string[]; className: string }
/** A section used by several pages, saved once as a synced pattern. `id` stands in for its post ID until setup creates it. */
export interface MappedShared { slug: string; title: string; id: number; pages: string[]; blocks: BlockSpec[] }
export interface MappedPattern { slug: string; title: string; categories: string[]; blocks: BlockSpec[] }
export interface MenuItem { label: string; url: string; children: MenuItem[] }
export interface MappedForm { formId: string; page: string; action: string | null; fields: string[] }
export interface Mapping {
  pages: MappedPage[]; parts: MappedPart[]; shared: MappedShared[]; patterns: MappedPattern[]; menus: { slug: string; name: string; items: MenuItem[] }[];
  /** Every source element that a block accounts for, on every page. */
  nodeIds: Map<Element, string>;
  /** Elements that render inside another element's block, with the way to find them there. */
  within: Map<string, Within>;
  /** Lone buttons in a shrinking flex row, whose wrapper needs a measured shrink factor. */
  fit: { node: string; marker: string }[];
  targets: Map<Element, Target>; interactions: Interaction[]; findings: Finding[]; adapterCss: string[]; forms: MappedForm[];
  requires: { kadence: boolean; siteTools: string[] }; siteTitle: string | null; logo: string | null;
}

const cls = (...c: (string | undefined | false)[]): string => c.filter(Boolean).join(' ').trim();
const CONTAINERS = new Set(['div', 'section', 'article', 'aside', 'main', 'header', 'footer', 'hgroup', 'address', 'fieldset', 'body', 'center']);
const GROUP_TAGS = new Set(['section', 'article', 'aside', 'main', 'header', 'footer']);
const LAYOUT = new Set(['display', 'flex-direction', 'flex-wrap', 'justify-content', 'align-items', 'gap', 'row-gap', 'column-gap']);
const ROW_OWNED = new Set([...LAYOUT, 'grid-template-columns', 'max-width', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'margin', 'margin-left', 'margin-right', 'justify-items', 'align-content', 'width']);

const NAV_PANEL = new Set(['display', 'position', 'left', 'right', 'top', 'bottom', 'inset', 'width', 'height', 'background', 'background-color', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border', 'border-top', 'border-bottom', 'box-shadow', 'transform', 'visibility', 'opacity', 'overflow', 'max-height', 'z-index', 'flex-direction']);

/** The classes that tell elements apart. */
const named = (e: Element): string => classesOf(e).filter((c) => !c.startsWith(INLINE_BACKGROUND)).sort().join('.');

/** First stand-in post ID for shared sections. */
export const SHARED_ID = 95000001;

export function mapSite(site: Site, overrides: Record<string, Override> = {}): Mapping {
  const targets = new Map<Element, Target>();
  const interactions: Interaction[] = site.behavior.interactions.map((i) => ({ ...i }));
  const findings: Finding[] = [];
  const adapterCss: string[] = [];
  const forms: MappedForm[] = [];
  const menus: Mapping['menus'] = [];
  const requires = { kadence: false, siteTools: new Set<string>() };
  const usedIds = new Set<string>();
  const nodeIds = new Map<Element, string>();
  const within = new Map<string, Within>();
  const fit: Mapping['fit'] = [];
  let siteTitle: string | null = null;
  let logo: string | null = null;
  const claimed = new Map<Element, string>();

  /** What scripts attach to each element, in the order they were found. */
  const watched = new Map<Element, Interaction[]>();
  for (const i of interactions) for (const e of new Set(site.behavior.triggers.get(i.id))) { const l = watched.get(e); if (l) l.push(i); else watched.set(e, [i]); }
  const watching = (e: Element, kind: InteractionKind): Interaction[] => (watched.get(e) ?? []).filter((i) => i.kind === kind);
  const claim = (e: Element, kind: InteractionKind, replacement: string): void => { for (const i of watching(e, kind)) { i.status = 'replaced'; i.replacement = replacement; claimed.set(e, i.id); } };

  class PageMapper {
    readonly page: SitePage; readonly scope: string; readonly c: Cascade; readonly ctx: InlineCtx; readonly nodeOf = new Map<Element, string>();
    readonly css: string[] = [];
    inPart = false;
    private paths = new Map<Element, string>();
    constructor(page: SitePage, scope: string) {
      this.page = page; this.scope = scope; this.c = site.cascade(page, 1440);
      this.ctx = { href: (r) => site.link(r, page.file).token, src: (r) => { const a = site.asset(r, page.file, 'img'); return a ? `${TOKEN_HOST}/media/${a.key}` : null; } };
    }
    /** Where an element sits in its page: names, and places among siblings with the same name. Siblings are worked out together. */
    path(e: Element): string {
      if (e === this.page.body) return '';
      const hit = this.paths.get(e);
      if (hit !== undefined) return hit;
      const up = parentEl(e); const above = up ? this.path(up) : ''; const count = new Map<string, number>();
      for (const x of up ? elements(up) : [e]) {
        const sig = attr(x, 'id') ? `#${attr(x, 'id')}` : `${x.name}.${named(x)}`; const n = count.get(sig) ?? 0; count.set(sig, n + 1);
        this.paths.set(x, `${above}${above ? '/' : ''}${sig}[${n}]`);
      }
      return this.paths.get(e)!;
    }
    id(e: Element): string {
      const hit = this.nodeOf.get(e);
      if (hit) return hit;
      let id = `n${createHash('sha256').update(`${this.scope}/${this.path(e)}`).digest('hex').slice(0, 10)}`;
      while (usedIds.has(id)) id += 'x';
      usedIds.add(id);
      this.nodeOf.set(e, id);
      nodeIds.set(e, id);
      return id;
    }
    /** Records where an element without a block of its own appears. An empty block means the whole page. */
    inside(e: Element, block: Element | '', selector: string, index = 0): void { within.set(this.id(e), { block: block ? this.id(block) : '', selector, index }); }
    sem(e: Element, role: Role, label: string, candidate: string | null, confidence: number, reason: string, children: SemNode[] = []): SemNode {
      const a11y: Record<string, string> = {};
      for (const [k, v] of Object.entries(e.attribs)) if (k === 'role' || k.startsWith('aria-') || k === 'tabindex') a11y[k] = v;
      const n: SemNode = { id: this.id(e), loc: locOf(e, this.page.file), tag: e.name, role, label: squash(label).slice(0, 60) || e.name, classes: classesOf(e), a11y, children, candidate, confidence, reason, interactions: claimed.has(e) ? [claimed.get(e)!] : [] };
      if (attr(e, 'id')) n.domId = attr(e, 'id')!;
      if (confidence < 0.7 && !overrides[n.id]?.approved) findings.push({ id: `low:${n.id}`, severity: 'warning', code: 'low_confidence', node: n.id, file: this.page.file, ...(n.loc ? { line: n.loc.line } : {}), message: `Check how "${n.label}" was converted. ${reason}`, fix: 'Open it in Map and choose the right block.' });
      return n;
    }
    /** Common attributes: className, anchor and the source node ID. */
    base(e: Element, name?: string, extra: string[] = []): Record<string, unknown> {
      const o = overrides[this.id(e)];
      const c = cls(...classesOf(e), ...extra);
      return { ...(c ? { className: c } : {}), ...(attr(e, 'id') ? { anchor: attr(e, 'id') } : {}), metadata: { ...(o?.label ?? name ? { name: o?.label ?? name } : {}), lfNode: this.id(e) } };
    }
    done(e: Element, b: BlockSpec): BlockSpec {
      const o = overrides[this.id(e)];
      if (o?.attributes) Object.assign(b.attributes, o.attributes);
      if (o?.content !== undefined && 'content' in b.attributes) b.attributes.content = cleanInline(o.content);
      return { ...b, node: this.id(e) };
    }
    set(e: Element, t: Target): void { targets.set(e, t); }
    same(e: Element, extra: Partial<Target> = {}): void { this.set(e, { outer: '&', tag: true, ...extra }); }
    inlineSame(e: Element): void { for (const d of descendants(e)) if (!targets.has(d)) this.same(d); }
    rich(e: Element): string { this.inlineSame(e); return inlineHtml(e.children as ChildNode[], this.ctx); }

    label(e: Element): string {
      const h = find(e, (x) => /^h[1-6]$/.test(x.name));
      return h ? plain(h) : (attr(e, 'aria-label') ?? (classesOf(e)[0] ? classesOf(e)[0]!.replace(/[-_]+/g, ' ').replace(/^./, (m) => m.toUpperCase()) : e.name));
    }
    isButton(e: Element): boolean {
      if (e.name === 'button' || (e.name === 'input' && /submit|button/.test(attr(e, 'type') ?? ''))) return true;
      if (e.name !== 'a' || !isInlineOnly(e) || byTag(e, 'img').length) return false;
      if (classesOf(e).some((c) => /^(btn|button|cta)([-_]|$)|[-_](btn|button)$/i.test(c))) return true;
      const pad = toPx(this.c.get(e, 'padding-left')) ?? 0;
      const own = this.c.own(e);
      const bg = this.c.get(e, 'background-color');
      return /inline-block|inline-flex|flex|block/.test(this.c.get(e, 'display') ?? '') && pad >= 8 && Boolean((bg && !/transparent|none/.test(bg)) || own.has('border') || own.has('border-width'));
    }

    /** Maps mixed children, grouping loose text and inline elements into paragraphs. */
    children(e: { children: unknown[] }, sems: SemNode[]): BlockSpec[] {
      const out: BlockSpec[] = [];
      let run: ChildNode[] = [];
      const flush = (): void => {
        const nodes = run; run = [];
        if (!nodes.some((n) => (isText(n) ? n.data.trim() : isTag(n) && n.name !== 'br'))) return;
        const els = nodes.filter(isTag);
        if (els.length && els.every((x) => this.isButton(x)) && !nodes.some((n) => isText(n) && n.data.trim())) {
          const b = this.buttons(null, els, sems);
          if (els.length === 1 && 'name' in e && /flex/.test(this.c.get(e as Element, 'display') ?? '')) { const marker = `lf-fit-${this.id(els[0]!).slice(1, 7)}`; b.attributes.className += ` ${marker}`; fit.push({ node: this.id(els[0]!), marker }); }
          out.push(b); return;
        }
        if (els.length === 1 && els[0]!.name === 'img' && !nodes.some((n) => isText(n) && n.data.trim())) { out.push(...this.map(els[0]!, sems)); return; }
        const content = inlineHtml(nodes, this.ctx);
        if (!content) return;
        const first = els[0];
        for (const [i, x] of els.entries()) { this.same(x); this.inlineSame(x); this.inside(x, first!, ':scope > :not(br)', i); sems.push(this.sem(x, 'inline', plain(x), 'core/paragraph', 0.95, 'Loose inline content becomes its own paragraph')); }
        out.push({ name: 'core/paragraph', attributes: { content, className: 'lf-line', ...(first ? { metadata: { lfNode: this.id(first) } } : {}) }, innerBlocks: [], ...(first ? { node: this.id(first) } : {}) });
      };
      for (const n of e.children as ChildNode[]) {
        if (isText(n) || (isTag(n) && ['a', 'abbr', 'b', 'br', 'cite', 'code', 'em', 'i', 'kbd', 'mark', 'q', 's', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var'].includes(n.name) && isInlineOnly(n) && !(byTag(n, 'img').length))) { run.push(n); continue; }
        if (isTag(n)) { if (n.name === 'button' && this.isButton(n) && !claimed.has(n) && !watched.has(n)) { run.push(n); continue; } flush(); out.push(...this.map(n, sems)); }
      }
      flush();
      return out;
    }

    buttons(wrapper: Element | null, els: Element[], sems: SemNode[]): BlockSpec {
      const inner: BlockSpec[] = [];
      const ss: SemNode[] = [];
      for (const b of els) {
        this.set(b, { outer: '.wp-block-button&', inner: ' > .wp-block-button__link', tag: false });
        this.inside(b, b, ':scope > .wp-block-button__link');
        const text = this.rich(b) || plain(b);
        const l = b.name === 'a' ? site.link(attr(b, 'href') ?? '', this.page.file) : null;
        const id = this.id(b);
        const conf = b.name === 'a' ? 0.95 : 0.4;
        ss.push({ ...this.sem(b, 'button', plain(b), 'core/button', conf, b.name === 'a' ? 'Styled link' : 'A button with no recognised action'), ...(l ? { href: l.token } : {}) });
        const rel = attr(b, 'target') === '_blank' ? cls(attr(b, 'rel'), !/noopener/.test(attr(b, 'rel') ?? '') && 'noopener') : attr(b, 'rel');
        inner.push(this.done(b, { name: 'core/button', attributes: { text, ...(l?.token ? { url: l.token } : {}), ...(attr(b, 'target') ? { linkTarget: attr(b, 'target') } : {}), ...(rel ? { rel } : {}), ...(attr(b, 'title') ? { title: attr(b, 'title') } : {}), ...this.base(b, plain(b)) }, innerBlocks: [], node: id }));
        if (attr(b, 'download') !== undefined) (inner.at(-1)!.attributes.metadata as Record<string, unknown>).lfDownload = attr(b, 'download') || true;
      }
      if (wrapper) {
        this.set(wrapper, { outer: '.wp-block-buttons&', child: ' > ', tag: false });
        sems.push(this.sem(wrapper, 'buttons', els.map(plain).join(', '), 'core/buttons', 0.95, 'Contains only buttons', ss));
        return this.done(wrapper, { name: 'core/buttons', attributes: { ...this.base(wrapper, 'Buttons', ['lf-inline-buttons']) }, innerBlocks: inner });
      }
      sems.push(...ss);
      return { name: 'core/buttons', attributes: { className: 'lf-inline-buttons lf-bare-buttons', ...this.justify(els) }, innerBlocks: inner };
    }

    /** A button that is centred or pushed right by its own margins sits in a row of blocks, so the row takes over the alignment. */
    justify(els: Element[]): Record<string, unknown> {
      const b = els[0]!; if (els.length > 1 || !/^(flex|block|grid|table)$/.test(this.c.get(b, 'display') ?? '')) return {};
      const auto = (side: 'left' | 'right'): boolean => (this.c.get(b, `margin-${side}`) ?? this.c.get(b, 'margin-inline')) === 'auto';
      return auto('left') ? { layout: { type: 'flex', justifyContent: auto('right') ? 'center' : 'right' } } : {};
    }

    image(img: Element, sems: SemNode[], figure: Element | null, link: Element | null): BlockSpec[] {
      const a = site.asset(attr(img, 'src') ?? '', this.page.file, 'img', locOf(img, '')?.line);
      const node = figure ?? img;
      const pic = parentEl(img)?.name === 'picture' ? parentEl(img)! : null;
      if (pic) for (const s of byTag(pic, 'source')) { this.set(s, { outer: '', tag: false, skip: true }); findings.push({ id: `pic:${this.id(img)}`, severity: 'info', code: 'art_direction', node: this.id(img), message: 'The picture element offers alternative sources. WordPress generates its own responsive sizes from the main image.', fix: 'Check the image on small screens in Compare.' }); }
      if (!a) { sems.push(this.sem(node, 'image', attr(img, 'alt') ?? 'Missing image', 'core/image', 0.3, 'The image file is missing')); if (figure) this.same(figure); this.set(img, { outer: '', tag: true, skip: false }); return []; }
      const cap = figure ? find(figure, (x) => x.name === 'figcaption') : null;
      const natural = a;
      const w = Number(attr(img, 'width')) || undefined;
      const extra = figure ? classesOf(img).map((c) => `lf-in-${c}`) : ['lf-img'];
      if (figure) { this.same(figure, { child: ' ' }); this.set(img, { outer: '&', prefix: 'lf-in-', host: figure, inner: ' img', tag: true }); if (cap) { this.same(cap); this.inlineSame(cap); } }
      else this.set(img, { outer: '&', inner: ' img', tag: true });
      this.inside(img, node, 'img');
      if (cap) this.inside(cap, node, 'figcaption');
      const l = link ? site.link(attr(link, 'href') ?? '', this.page.file).token : '';
      if (link) this.same(link);
      const attributes: Record<string, unknown> = {
        url: `${TOKEN_HOST}/media/${a.key}`, alt: attr(img, 'alt') ?? '', sizeSlug: 'full', linkDestination: l ? 'custom' : 'none', ...(l ? { href: l, ...(attr(link!, 'target') ? { linkTarget: attr(link!, 'target') } : {}) } : {}),
        ...(cap ? { caption: this.rich(cap) } : {}), ...(attr(img, 'title') ? { title: attr(img, 'title') } : {}), ...this.base(node, attr(img, 'alt') || 'Image', extra),
      };
      (attributes.metadata as Record<string, unknown>).lfAsset = natural.key;
      // A width in the stylesheet wins over the attribute, as it does in a browser.
      if (w && natural.width && w !== natural.width && /^(auto)?$/.test(this.c.get(img, 'width') ?? '')) attributes.width = `${w}px`;
      if (attr(img, 'alt') === undefined) findings.push({ id: `alt:${this.id(img)}`, severity: 'error', code: 'alt_missing', node: this.id(img), file: this.page.file, message: 'An image has no alt attribute', fix: 'Describe the image, or set empty alt text if it is decorative.' });
      sems.push({ ...this.sem(node, 'image', attr(img, 'alt') || a.path, 'core/image', 0.98, figure ? 'Figure with an image' : 'Image'), asset: a.key, alt: attr(img, 'alt') ?? '' });
      return [this.done(node, { name: 'core/image', attributes, innerBlocks: [] })];
    }

    listItems(list: Element, sems: SemNode[]): BlockSpec[] {
      return elements(list).filter((x) => x.name === 'li').map((li) => {
        this.same(li);
        const nested = elements(li).filter((x) => x.name === 'ul' || x.name === 'ol');
        const own = (li.children as ChildNode[]).filter((n) => !nested.includes(n as Element));
        for (const n of own) if (isTag(n)) { this.same(n); this.inlineSame(n); }
        const kids: SemNode[] = [];
        const inner = nested.flatMap((n) => this.map(n, kids));
        const complex = own.some((n) => isTag(n) && !isInlineOnly(n) && n.name !== 'p');
        sems.push(this.sem(li, 'list-item', plain(li), 'core/list-item', complex ? 0.5 : 0.98, complex ? 'The item contains block content that a list item flattens' : 'List item', kids));
        return this.done(li, { name: 'core/list-item', attributes: { content: inlineHtml(own.flatMap((n) => (isTag(n) && n.name === 'p' ? (n.children as ChildNode[]) : [n])), this.ctx), ...this.base(li) }, innerBlocks: inner });
      });
    }

    table(t: Element, sems: SemNode[], figure: Element | null): BlockSpec {
      this.set(t, figure ? { outer: '&', prefix: 'lf-in-', host: figure, inner: ' > table', tag: true } : { outer: '&', inner: ' > table', tag: true });
      for (const d of descendants(t)) if (!targets.has(d)) this.same(d);
      this.inside(t, figure ?? t, 'table');
      [...descendants(t)].filter((d) => d.name === 'td' || d.name === 'th').forEach((d, i) => this.inside(d, figure ?? t, 'td,th', i));
      const cells = (tr: Element): unknown => ({ cells: elements(tr).map((td) => { const id = attr(td, 'id'); const html = inlineHtml(td.children as ChildNode[], this.ctx); return { content: id ? `<span id="${id}">${html}</span>` : html, tag: td.name, ...(attr(td, 'colspan') ? { colspan: attr(td, 'colspan') } : {}), ...(attr(td, 'rowspan') ? { rowspan: attr(td, 'rowspan') } : {}), ...(attr(td, 'scope') ? { scope: attr(td, 'scope') } : {}) }; }) });
      const rows = (tag: string): unknown[] => byTag(t, tag).flatMap((s) => elements(s).filter((x) => x.name === 'tr').map(cells));
      const caption = find(t, (x) => x.name === 'caption') ?? (figure ? find(figure, (x) => x.name === 'figcaption') : null);
      const node = figure ?? t;
      if (figure) this.same(figure);
      sems.push(this.sem(node, 'table', caption ? plain(caption) : 'Table', 'core/table', 0.95, 'Data table'));
      return this.done(node, { name: 'core/table', attributes: { hasFixedLayout: false, head: rows('thead'), body: rows('tbody'), foot: rows('tfoot'), ...(caption ? { caption: this.rich(caption) } : {}), ...this.base(node, 'Table', figure ? classesOf(t).map((c) => `lf-in-${c}`) : []) }, innerBlocks: [] });
    }

    accordionOf(e: Element): { items: { item: Element; head: Element | null; btn: Element; panel: Element }[] } | null {
      const btns = [...descendants(e)].filter((b) => (b.name === 'button' || attr(b, 'role') === 'button') && watching(b, 'accordion').length);
      if (!btns.length) return null;
      const items = btns.map((btn) => {
        const byId = attr(btn, 'aria-controls') ? find(this.page.doc, (x) => attr(x, 'id') === attr(btn, 'aria-controls')) : null;
        let head: Element | null = parentEl(btn);
        if (!head || !/^h[1-6]$/.test(head.name)) head = null;
        const start = head ?? btn;
        const sib = elements(parentEl(start)!);
        const panel = byId ?? sib[sib.indexOf(start) + 1] ?? null;
        return panel ? { item: parentEl(start)!, head, btn, panel } : null;
      });
      if (items.some((i) => !i)) return null;
      const ok = items as { item: Element; head: Element | null; btn: Element; panel: Element }[];
      // Each item must be a direct child of the accordion, which must contain nothing else.
      return elements(e).length === ok.length && ok.every((i) => parentEl(i.item) === e && elements(i.item).length === 2) ? { items: ok } : null;
    }

    accordion(e: Element, a: NonNullable<ReturnType<PageMapper['accordionOf']>>, sems: SemNode[]): BlockSpec {
      requires.kadence = true;
      const first = a.items[0]!;
      const g = (x: Element, p: string): string => this.c.get(x, p) ?? '';
      const pads = (x: Element): string[] => (['top', 'right', 'bottom', 'left'] as const).map((s) => g(x, `padding-${s}`) || '0');
      const open = a.items.findIndex((i) => attr(i.btn, 'aria-expanded') === 'true' && attr(i.panel, 'hidden') === undefined);
      const colour = this.token(first.btn, 'color') || 'inherit';
      const bg = this.token(first.btn, 'background-color') || 'transparent';
      const kids: SemNode[] = [];
      const panes = a.items.map((it, n) => {
        this.same(it.item);
        if (it.head) this.set(it.head, { outer: '.kt-accordion-header-wrap', tag: true });
        this.set(it.btn, { outer: '.kt-blocks-accordion-header', tag: false, owned: new Set(['padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'color', 'background', 'background-color', 'width']) });
        this.set(it.panel, { outer: '.kt-accordion-panel-inner', tag: false });
        claim(it.btn, 'accordion', 'kadence/accordion');
        this.inside(it.btn, it.item, '.kt-blocks-accordion-header');
        this.inside(it.panel, it.item, '.kt-accordion-panel-inner');
        if (it.head) this.inside(it.head, it.item, '.kt-accordion-header-wrap');
        const ps: SemNode[] = [];
        const inner = this.children(it.panel, ps);
        const title = inlineHtml(it.btn.children as ChildNode[], this.ctx);
        for (const d of descendants(it.btn)) this.same(d);
        kids.push(this.sem(it.item, 'accordion-item', plain(it.btn), 'kadence/pane', 0.95, 'Button that controls a panel', ps));
        return this.done(it.item, kb.pane(n + 1, title, it.head?.name ?? 'div', classesOf(it.item).join(' '), inner));
      });
      for (const p of panes) p.attributes.metadata = { lfNode: p.node };
      this.same(e, { child: ' ' });
      const multiple = true;
      sems.push(this.sem(e, 'accordion', this.label(e), 'kadence/accordion', 0.95, 'Expandable panels controlled by buttons', kids));
      const b = kb.accordion({ className: classesOf(e).join(' '), ...(attr(e, 'id') ? { anchor: attr(e, 'id')! } : {}), openPane: open < 0 ? null : open, multiple, look: { padding: pads(first.btn), color: colour, background: bg, activeColor: colour, activeBackground: bg, contentPadding: pads(first.panel), gap: '0' } }, panes);
      b.attributes.metadata = { name: 'Accordion', lfNode: this.id(e) };
      return this.done(e, b);
    }

    /** Raw declared value that still refers to a custom property, for presets to pick up later. */
    token(e: Element, prop: string): string { const w = this.c.own(e).get(prop); return w && !['inherit', 'none', 'unset'].includes(w.value) ? w.value : ''; }

    tabs(e: Element, sems: SemNode[]): BlockSpec | null {
      const list = find(e, (x) => attr(x, 'role') === 'tablist');
      if (!list) return null;
      const ts = [...descendants(list)].filter((x) => attr(x, 'role') === 'tab');
      const panels = ts.map((t) => find(this.page.doc, (x) => attr(x, 'id') === attr(t, 'aria-controls')));
      if (!ts.length || panels.some((p) => !p)) return null;
      requires.kadence = true;
      const kids: SemNode[] = [];
      const start = Math.max(0, ts.findIndex((t) => attr(t, 'aria-selected') === 'true'));
      const blocks = panels.map((p, i) => { this.set(p!, { outer: '.kt-tab-inner-content-inner', tag: false }); const ps: SemNode[] = []; const inner = this.children(p!, ps); kids.push(this.sem(p!, 'tab', plain(ts[i]!), 'kadence/tab', 0.9, 'Tab panel', ps)); return inner; });
      for (const t of ts) { this.set(t, { outer: '.kt-tab-title', tag: false }); this.inlineSame(t); claim(t, 'tabs', 'kadence/tabs'); }
      this.set(list, { outer: '.kt-tabs-title-list', tag: false, child: ' ' });
      this.same(e, { child: ' ' });
      sems.push(this.sem(e, 'tabs', 'Tabs', 'kadence/tabs', 0.85, 'Tab list with panels', kids));
      const b = kb.tabs(ts.map((t) => ({ text: inlineHtml(t.children as ChildNode[], this.ctx), ...(attr(t, 'id') ? { anchor: attr(t, 'id')! } : {}) })), blocks, { className: classesOf(e).join(' '), start: start + 1 });
      b.attributes.metadata = { name: 'Tabs', lfNode: this.id(e) };
      return this.done(e, b);
    }

    form(f: Element, sems: SemNode[]): BlockSpec {
      requires.siteTools.add('forms');
      const formId = attr(f, 'id') ?? (`${this.page.key}-${attr(f, 'name') ?? 'form'}`).toLowerCase().replace(/[^a-z0-9-]+/g, '-');
      const fields: string[] = [];
      const kids: SemNode[] = [];
      const CONTROL = new Set(['input', 'select', 'textarea']);
      const labelFor = (c: Element): Element | null => find(f, (l) => l.name === 'label' && (attr(l, 'for') === attr(c, 'id') && Boolean(attr(c, 'id')))) ?? (parentEl(c)?.name === 'label' ? parentEl(c) : null);
      const field = (c: Element, wrap: Element | null): BlockSpec | null => {
        const type = c.name === 'input' ? (attr(c, 'type') ?? 'text').toLowerCase() : c.name;
        const label = labelFor(c);
        const name = attr(c, 'name') ?? attr(c, 'id') ?? `field-${fields.length + 1}`;
        const known = ['text', 'email', 'tel', 'url', 'number', 'date', 'time', 'textarea', 'select', 'radio', 'checkbox', 'hidden', 'file'];
        if (!known.includes(type)) findings.push({ id: `field:${this.id(c)}`, severity: 'warning', code: 'field_type', node: this.id(c), file: this.page.file, message: `The ${type} field was converted to a text field`, fix: 'Choose a supported field type in Map.' });
        this.set(c, { outer: c.name === 'input' && ['radio', 'checkbox'].includes(type) ? `input[type="${type}"]` : '', tag: true });
        if (label) { this.set(label, { outer: '', tag: true }); this.inlineSame(label); }
        if (wrap) this.same(wrap);
        fields.push(name);
        this.inside(c, wrap ?? c, 'input,select,textarea');
        if (label && label !== wrap) this.inside(label, wrap ?? c, 'label');
        const num = (k: string): Record<string, unknown> => (attr(c, k) !== undefined && attr(c, k) !== '' ? { [k === 'minlength' ? 'minLength' : k === 'maxlength' ? 'maxLength' : k]: Number(attr(c, k)) } : {});
        const node = wrap ?? c;
        kids.push(this.sem(node, 'field', label ? plain(label) : name, 'liteforge/form-field', label || type === 'hidden' ? 0.95 : 0.6, label ? 'Labelled form control' : 'The control has no label'));
        const span = label ? (label.children as ChildNode[]).filter((n) => !(isTag(n) && CONTROL.has(n.name))) : [];
        return this.done(node, {
          name: 'liteforge/form-field', innerBlocks: [],
          attributes: {
            fieldType: known.includes(type) ? type : 'text', name, label: label ? inlineHtml(span, this.ctx) : (attr(c, 'aria-label') ?? attr(c, 'placeholder') ?? name), hideLabel: !label, ...(attr(c, 'id') ? { fieldId: attr(c, 'id') } : {}), required: attr(c, 'required') !== undefined,
            ...(attr(c, 'placeholder') ? { placeholder: attr(c, 'placeholder') } : {}), ...(attr(c, 'autocomplete') ? { autocomplete: attr(c, 'autocomplete') } : {}), ...(attr(c, 'pattern') ? { pattern: attr(c, 'pattern') } : {}), ...(attr(c, 'accept') ? { accept: attr(c, 'accept') } : {}), ...(attr(c, 'value') && c.name === 'input' ? { defaultValue: attr(c, 'value') } : {}),
            ...(attr(c, 'min') ? { min: attr(c, 'min') } : {}), ...(attr(c, 'max') ? { max: attr(c, 'max') } : {}), ...(attr(c, 'step') ? { step: attr(c, 'step') } : {}), ...num('minlength'), ...num('maxlength'), ...num('rows'),
            ...(c.name === 'select' ? { options: byTag(c, 'option').map((o) => ({ label: plain(o), value: attr(o, 'value') ?? plain(o), selected: attr(o, 'selected') !== undefined })) } : {}), ...this.base(node, label ? plain(label) : name),
          },
        });
      };
      const walk = (e: Element): BlockSpec[] => {
        const out: BlockSpec[] = [];
        for (const c of elements(e)) {
          const controls = [...descendants(c)].filter((x) => CONTROL.has(x.name) && !/submit|button|reset|image/.test(attr(x, 'type') ?? ''));
          if ((c.name === 'button' && (attr(c, 'type') ?? 'submit') === 'submit') || (c.name === 'input' && attr(c, 'type') === 'submit')) {
            this.set(c, { outer: 'button&', tag: true });
            kids.push(this.sem(c, 'submit', plain(c) || (attr(c, 'value') ?? 'Submit'), 'liteforge/form-submit', 0.95, 'Submit button'));
            out.push(this.done(c, { name: 'liteforge/form-submit', attributes: { text: c.name === 'input' ? (attr(c, 'value') ?? 'Submit') : this.rich(c), ...this.base(c, 'Submit') }, innerBlocks: [] }));
          } else if (CONTROL.has(c.name)) { const b = field(c, null); if (b) out.push(b); }
          else if (attr(c, 'aria-live') || attr(c, 'role') === 'status' || attr(c, 'role') === 'alert') { this.set(c, { outer: '.lfst-form-status', tag: false }); kids.push({ ...this.sem(c, 'status', 'Status message', null, 0.95, 'Provided by the form block'), consolidatedInto: this.id(f) }); }
          else if (c.name === 'label' && controls.length === 0) { if (!targets.has(c)) this.set(c, { outer: '', tag: true }); }
          else if (controls.length === 1 && [...descendants(c)].every((x) => ['label', 'input', 'select', 'textarea', 'option', 'optgroup', 'span', 'small', 'em', 'strong', 'abbr'].includes(x.name))) { const b = field(controls[0]!, c); if (b) out.push(b); }
          else if (controls.length || [...descendants(c)].some((x) => x.name === 'button' || attr(x, 'type') === 'submit')) { this.same(c); const inner = walk(c); kids.push(this.sem(c, 'container', this.label(c), 'core/group', 0.85, 'Groups form fields')); out.push(this.done(c, { name: 'core/group', attributes: { ...this.base(c, 'Fields'), layout: { type: 'default' } }, innerBlocks: inner })); }
          else out.push(...this.map(c, kids));
        }
        return out;
      };
      const inner = walk(f);
      this.same(f);
      claim(f, 'form-submit', 'liteforge/form');
      const success = attr(f, 'data-success') ?? attr(f, 'data-success-message');
      forms.push({ formId, page: this.page.key, action: attr(f, 'action') ?? null, fields });
      findings.push({ id: `form:${this.id(f)}`, severity: 'info', code: 'form_delivery', node: this.id(f), file: this.page.file, message: 'This form will send to an address the owner sets in Site Tools', fix: 'Set the recipient after setup, then send a test.' });
      sems.push(this.sem(f, 'form', 'Form', 'liteforge/form', success ? 0.95 : 0.8, success ? 'Form with fields and a success message' : 'Form found. Check the success message.', kids));
      return this.done(f, { name: 'liteforge/form', attributes: { formId, successMessage: success ?? 'Thank you. Your message has been sent.', errorMessage: 'We could not send that. Please try again.', recipient: 'default', subject: `${this.page.title} form`, ...this.base(f, 'Form') }, innerBlocks: inner });
    }

    nav(n: Element, sems: SemNode[]): BlockSpec | null {
      const lists = elements(n).filter((x) => x.name === 'ul' || x.name === 'ol');
      const list = lists[0] ?? find(n, (x) => x.name === 'ul') ?? null;
      const items = (ul: Element): MenuItem[] => elements(ul).filter((x) => x.name === 'li').map((li) => {
        this.set(li, { outer: '.wp-block-navigation-item', tag: true });
        const a = find(li, (x) => x.name === 'a');
        const sub = find(li, (x) => x.name === 'ul');
        if (a) { this.set(a, { outer: '.wp-block-navigation-item__content', tag: true }); this.inlineSame(a); }
        if (sub) this.set(sub, { outer: '.wp-block-navigation__submenu-container', tag: true, child: ' ' });
        return { label: a ? inlineHtml(a.children as ChildNode[], this.ctx) : plain(li), url: a ? site.link(attr(a, 'href') ?? '', this.page.file).token : '', children: sub ? items(sub) : [] };
      });
      let menu: MenuItem[];
      if (list) { menu = items(list); this.set(list, { outer: '.wp-block-navigation__container', tag: true, child: ' ', owned: new Set([...LAYOUT, 'list-style', 'list-style-type']) }); }
      else { menu = byTag(n, 'a').map((a) => { this.set(a, { outer: '.wp-block-navigation-item__content', tag: true }); this.inlineSame(a); return { label: inlineHtml(a.children as ChildNode[], this.ctx), url: site.link(attr(a, 'href') ?? '', this.page.file).token, children: [] }; }); }
      if (!menu.length) return null;
      const box = list ?? n;
      const gap = this.c.get(box, 'column-gap');
      this.inside(n, n, '.wp-block-navigation__container');
      if (list) { this.inside(list, n, '.wp-block-navigation__container'); byTag(list, 'li').forEach((x, i) => this.inside(x, n, '.wp-block-navigation-item', i)); }
      byTag(n, 'a').forEach((x, i) => this.inside(x, n, '.wp-block-navigation-item__content', i));
      const vertical = /column/.test(this.c.get(box, 'flex-direction') ?? '') || !/flex|grid/.test(this.c.get(box, 'display') ?? '');
      const trig = interactions.find((i) => i.kind === 'nav-toggle' && (site.behavior.triggers.get(i.id) ?? []).some((b) => attr(b, 'aria-controls') === attr(n, 'id') || this.page.doc));
      const btn = trig ? (site.behavior.triggers.get(trig.id) ?? []).find((b) => { let top: { parent: unknown } = b; while (top.parent) top = top.parent as typeof top; return top === (this.page.doc as unknown); }) ?? null : null;
      const slug = this.inPart ? 'primary' : `menu-${menus.length + 1}`;
      const name = attr(n, 'aria-label') ?? 'Menu';
      if (!menus.some((m) => m.slug === slug)) menus.push({ slug, name: name === 'Main' ? 'Main menu' : name, items: menu });
      const id = attr(n, 'id');
      this.set(n, { outer: '.wp-block-navigation&', tag: true, child: ' ' });
      const toggles = Boolean(btn);
      if (btn) {
        this.set(btn, { outer: '.wp-block-navigation__responsive-container-open', tag: false, never: new Set(['display']) });
        this.inside(btn, n, '.wp-block-navigation__responsive-container-open');
        for (const b of site.behavior.triggers.get(trig!.id) ?? []) claim(b, 'nav-toggle', 'core/navigation overlay');
        adapterCss.push(...this.navOverlay(n, list, btn));
        targets.get(n)!.neverMedia = NAV_PANEL;
      }
      // Core lays items out as flex rows of blocks. Restore the source's own box types.
      const li = list ? elements(list).find((x) => x.name === 'li') : undefined;
      const a0 = byTag(n, 'a')[0];
      // One step stronger than core and weaker than every rule of the source, so the source can still change the box on small screens.
      const nsel = `:root :where(.wp-block-navigation${classesOf(n).map((c) => `.${c}`).join('')})`;
      if (li) adapterCss.push(`${nsel} .wp-block-navigation-item.wp-block-navigation-item:where(:not(.has-child)){display:${this.c.get(li, 'display') ?? 'list-item'}}`);
      if (a0) adapterCss.push(`${nsel} :where(.wp-block-navigation-item:not(.has-child)) > .wp-block-navigation-item__content.wp-block-navigation-item__content{display:${this.c.get(a0, 'display') ?? 'inline'}}`);
      sems.push(this.sem(n, 'nav', name, 'core/navigation', 0.95, toggles ? 'Navigation with a small-screen toggle' : 'Navigation list'));
      const link = (m: MenuItem): BlockSpec => (m.children.length ? { name: 'core/navigation-submenu', attributes: { label: m.label, url: m.url, kind: 'custom' }, innerBlocks: m.children.map(link) } : { name: 'core/navigation-link', attributes: { label: m.label, url: m.url, kind: 'custom' }, innerBlocks: [] });
      const base = this.base(n, 'Menu', id ? [`lf-id-${id}`] : []);
      delete base.anchor;
      (base.metadata as Record<string, unknown>).lfMenu = slug;
      return this.done(n, { name: 'core/navigation', attributes: { ...base, ariaLabel: name, overlayMenu: toggles ? 'mobile' : 'never', hasIcon: !(btn && plain(btn)), style: { spacing: { blockGap: gap || '0' } }, layout: { type: 'flex', ...(vertical ? { orientation: 'vertical' } : { flexWrap: 'nowrap' }) } }, innerBlocks: menu.map(link) });
    }

    /** Reproduces the source's own breakpoint and drop-down panel on top of the core overlay. */
    navOverlay(n: Element, list: Element | null, btn: Element): string[] {
      const sel = `.wp-block-navigation${classesOf(n).map((c) => `.${c}`).join('')}`;
      const shown = (w: number): boolean => { const d = site.cascade(this.page, w).get(btn, 'display'); return d !== 'none'; };
      const edges = [...site.breakpoints, 1440];
      const bp = edges.filter((w) => shown(w)).at(-1) ?? 600;
      const c = site.cascade(this.page, Math.min(bp, 390));
      // States such as `.is-open` are applied by the script, so read them straight from the rules.
      const panel: Record<string, string> = {};
      for (const p of ['position', 'left', 'right', 'top', 'background', 'background-color', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border-bottom', 'border-top', 'box-shadow']) { const w = c.own(n).get(p); if (w) panel[p] = w.value; }
      if (panel.background && panel['background-color']) delete panel['background-color'];
      const absolute = /absolute|fixed/.test(panel.position ?? '');
      const o = `${sel} .wp-block-navigation__responsive-container`;
      const lc = list ? c.own(list) : null;
      const dir = lc?.get('flex-direction')?.value ?? 'column';
      const gap = lc?.get('row-gap')?.value ?? '0.5rem';
      const openBtn = `:root ${sel} .wp-block-navigation__responsive-container-open:not(.always-shown)`;
      const decl = (d: Record<string, string>): string => Object.entries(d).map(([k, v]) => `${k}:${v}`).join(';');
      return [
        `@media (max-width:${bp}px){${openBtn}{display:block}:root ${sel}{position:static}:root ${o}:not(.is-menu-open){display:none}` +
        (absolute ? `:root ${o}.is-menu-open:not(.disable-default-overlay){animation:none;bottom:auto;overflow:visible;z-index:20;${decl(panel)};color:inherit}:root ${o}.is-menu-open .wp-block-navigation__responsive-container-content.wp-block-navigation__responsive-container-content{padding-top:0;align-items:stretch}:root ${o} .wp-block-navigation__responsive-close{max-width:none}` : '') +
        `:root ${o}.is-menu-open .wp-block-navigation__container{flex-direction:${dir};align-items:${lc?.get('align-items')?.value ?? 'stretch'};gap:${gap}}html.has-modal-open:has(${sel} .is-menu-open){overflow:visible}}`,
        `@media (min-width:${bp + 1}px){${openBtn}{display:none}:root ${o}:not(.is-menu-open){display:block;position:relative;width:auto;z-index:auto;background-color:inherit}:root ${o}:not(.is-menu-open) .wp-block-navigation__responsive-container-close{display:none}}`,
        `:root ${sel} .wp-block-navigation__responsive-container-close{font:inherit;color:inherit}`,
      ];
    }

    brand(a: Element, sems: SemNode[]): BlockSpec {
      const img = find(a, (x) => x.name === 'img');
      const text = plain(a);
      const blocks: BlockSpec[] = [];
      const kids: SemNode[] = [];
      this.set(a, { outer: '&.lf-brand', tag: false, child: ' ' });
      if (img) {
        const as = site.asset(attr(img, 'src') ?? '', this.page.file, 'logo');
        if (as) { logo ??= as.key; this.set(img, { outer: '&', prefix: 'lf-logo-', inner: ' img', tag: true }); this.inside(img, img, 'img'); kids.push(this.sem(img, 'image', 'Logo', 'core/site-logo', 0.95, 'Logo beside the site name')); blocks.push({ name: 'core/site-logo', attributes: { width: Number(attr(img, 'width')) || Math.round(toPx(this.c.get(img, 'width')) ?? 120), shouldSyncIcon: false, metadata: { lfNode: this.id(img) } }, innerBlocks: [], node: this.id(img) }); }
      }
      if (text) {
        siteTitle ??= text;
        const span = elements(a).find((x) => x.name !== 'img');
        if (span) this.set(span, { outer: '.wp-block-site-title', tag: false });
        blocks.push({ name: 'core/site-title', attributes: { level: 0, ...(span ? { metadata: { lfNode: this.id(span) } } : {}) }, innerBlocks: [], ...(span ? { node: this.id(span) } : {}) });
        if (span) kids.push(this.sem(span, 'brand', text, 'core/site-title', 0.95, 'Site name'));
      }
      sems.push(this.sem(a, 'brand', text || 'Logo', 'core/group', 0.95, 'Link to the homepage in the header', kids));
      return this.done(a, { name: 'core/group', attributes: { ...this.base(a, 'Site identity', ['lf-brand']), ...this.layout(a) }, innerBlocks: blocks });
    }

    /** Core layout attributes for flex and grid containers, plus the declarations they take over. */
    layout(e: Element): Record<string, unknown> {
      const d = this.c.get(e, 'display') ?? '';
      const gap = this.c.get(e, 'row-gap');
      const cgap = this.c.get(e, 'column-gap');
      const spacing = { style: { spacing: { blockGap: gap === cgap ? gap || '0' : { top: gap || '0', left: cgap || '0' } } } };
      const t = targets.get(e);
      if (/flex/.test(d)) {
        const j = ({ 'space-between': 'space-between', center: 'center', 'flex-end': 'right', end: 'right', 'flex-start': 'left', start: 'left', normal: 'left' } as Record<string, string>)[this.c.get(e, 'justify-content') ?? 'normal'];
        const a = ({ center: 'center', 'flex-start': 'top', start: 'top', 'flex-end': 'bottom', end: 'bottom', stretch: 'stretch', normal: 'stretch' } as Record<string, string>)[this.c.get(e, 'align-items') ?? 'normal'];
        const column = /column/.test(this.c.get(e, 'flex-direction') ?? '');
        if (!j || !a || (column && (a === 'top' || a === 'bottom'))) return { layout: { type: 'default' } };
        if (t) t.owned = new Set([...(t.owned ?? []), ...LAYOUT]);
        const wrap = /wrap(?!-)/.test((this.c.get(e, 'flex-wrap') ?? 'nowrap').replace('nowrap', ''));
        return { layout: { type: 'flex', flexWrap: wrap ? 'wrap' : 'nowrap', ...(column ? { orientation: 'vertical', justifyContent: a === 'stretch' ? 'stretch' : a } : { justifyContent: j, verticalAlignment: a }) }, ...spacing };
      }
      if (/grid/.test(d)) {
        const tr = kb.tracks(this.c.get(e, 'grid-template-columns'));
        const equal = tr.length > 1 && new Set(tr).size === 1 && /^(minmax\(0(px)?,\s*)?1fr\)?$/.test(tr[0]!);
        const autofit = /repeat\(\s*auto-(?:fit|fill)\s*,\s*minmax\(\s*([^,]+),\s*1fr\s*\)\s*\)/.exec(this.c.get(e, 'grid-template-columns') ?? '');
        if (t) t.owned = new Set([...(t.owned ?? []), 'display', 'gap', 'row-gap', 'column-gap', ...(equal ? ['grid-template-columns'] : [])]);
        return { layout: autofit ? { type: 'grid', minimumColumnWidth: autofit[1]!.trim() } : { type: 'grid', columnCount: tr.length || 1 }, ...spacing };
      }
      return { layout: { type: 'default' } };
    }

    /** A grid or flex container whose children are distinct columns. */
    asRow(outer: Element, inner: Element, sems: SemNode[]): BlockSpec | null {
      const kids = elements(inner);
      const c = this.c;
      if (!/grid/.test(c.get(inner, 'display') ?? '')) return null;
      const cols = kb.tracks(c.get(inner, 'grid-template-columns'));
      if (kids.length < 2 || kids.length > 6 || cols.length !== kids.length) return null;
      const sig = kids.map((k) => `${k.name}.${classesOf(k).join('.')}`);
      if (kids.length > 2 && new Set(sig).size === 1) return null;
      if ((inner.children as ChildNode[]).some((n) => isText(n) && n.data.trim())) return null;
      const widths = [...new Set([...site.breakpoints, 767, 1024, 1440])];
      const looks = new Map(widths.map((w) => [w, kb.rowLook(site.cascade(this.page, w), inner, inner !== outer)]));
      const plan = kb.planRow(looks, site.breakpoints, c.get(inner, 'max-width'));
      if (!plan) return null;
      requires.kadence = true;
      const marker = `lf-row-${this.id(outer).slice(1, 7)}`;
      const inClasses = inner === outer ? [] : classesOf(inner).map((x) => `lf-in-${x}`);
      for (const r of plan.css) {
        const cond = [r.min !== null ? `(min-width:${r.min}px)` : '', r.max !== null ? `(max-width:${r.max}px)` : ''].filter(Boolean).join(' and ');
        const rule = `:root .${marker} > .kt-row-column-wrap{${Object.entries(r.decls).map(([k, v]) => `${k}:${v}`).join(';')}}`;
        adapterCss.push(cond ? `@media ${cond}{${rule}}` : rule);
      }
      if (inner === outer) this.set(outer, { outer: '&', child: ' > .kt-row-column-wrap > ', tag: true, owned: new Set([...LAYOUT, 'grid-template-columns']), never: new Set(['display', 'grid-template-columns', 'gap', 'row-gap', 'column-gap', 'align-items']) });
      else {
        this.set(outer, { outer: '&', child: ' > .kt-row-column-wrap > ', tag: true });
        this.set(inner, { outer: '&', prefix: 'lf-in-', host: outer, inner: ' > .kt-row-column-wrap', child: ' > ', tag: false, never: ROW_OWNED });
      }
      const ss: SemNode[] = [];
      const columns = kids.map((k) => {
        const plainBox = k.name === 'div' && !/flex|grid/.test(c.get(k, 'display') ?? '');
        if (!plainBox) {
          const inner2 = this.map(k, ss);
          const b = kb.column({ metadata: { name: 'Column' } }, inner2);
          return b;
        }
        this.set(k, { outer: '&', child: ' > .kt-inside-inner-col > ', tag: false, ...(classesOf(k).length ? {} : { outer: '.wp-block-kadence-column&' }) });
        const cs: SemNode[] = [];
        const blocks = this.children(k, cs);
        ss.push(this.sem(k, 'column', this.label(k), 'kadence/column', 0.95, 'Column of a responsive row', cs));
        return this.done(k, kb.column(this.base(k, this.label(k)), blocks));
      });
      if (inner !== outer) this.inside(inner, outer, ':scope > .kt-row-column-wrap');
      if (inner !== outer) ss.unshift({ ...this.sem(inner, 'container', 'Row container', null, 0.95, 'Merged into the row, which has its own inner wrapper'), consolidatedInto: this.id(outer) });
      sems.push(this.sem(outer, 'columns', this.label(outer), 'kadence/rowlayout', 0.95, `${kids.length} columns from a CSS grid`, ss));
      const base = this.base(outer, this.label(outer), [marker, ...inClasses]);
      if (inner !== outer && attr(inner, 'id') && !base.anchor) base.anchor = attr(inner, 'id');
      return this.done(outer, kb.row({ ...plan.attributes, htmlTag: GROUP_TAGS.has(outer.name) ? outer.name : 'div', align: '', ...base }, columns));
    }

    container(e: Element, sems: SemNode[]): BlockSpec[] {
      const forced = overrides[this.id(e)]?.block;
      const kids = elements(e);
      const loose = (e.children as ChildNode[]).some((n) => isText(n) && n.data.trim());
      if (!forced || forced === 'kadence/accordion') { const acc = this.accordionOf(e); if (acc) return [this.accordion(e, acc, sems)]; }
      if (!forced && find(e, (x) => attr(x, 'role') === 'tablist' && (parentEl(x) === e))) { const t = this.tabs(e, sems); if (t) return [t]; }
      if (!this.inPart && (!forced || forced === 'kadence/rowlayout')) {
        // Merge `section > .wrap.grid` into one row; the row supplies its own inner wrapper.
        const only = kids.length === 1 && !loose && kids[0]!.name === 'div' ? kids[0]! : null;
        const r = this.asRow(e, e, sems) ?? (only && !/flex|grid/.test(this.c.get(e, 'display') ?? '') ? this.asRow(e, only, sems) : null);
        if (r) return [r];
      }
      if (!kids.length && !loose) {
        const own = this.c.own(e);
        const visible = own.has('background') || own.has('background-image') || own.has('border') || own.has('height') || own.has('min-height') || attr(e, 'id');
        this.same(e);
        sems.push(this.sem(e, 'container', this.label(e), visible ? 'core/group' : null, visible ? 0.6 : 0.9, visible ? 'Empty element used for decoration' : 'Empty element with no visible effect'));
        return visible ? [this.done(e, { name: 'core/group', attributes: { ...this.base(e, 'Decoration'), layout: { type: 'default' } }, innerBlocks: [] })] : [];
      }
      if (loose && isInlineOnly(e)) {
        this.set(e, { outer: '&', tag: false });
        sems.push(this.sem(e, 'paragraph', plain(e), 'core/paragraph', 0.9, 'Text in a generic container'));
        return [this.done(e, { name: 'core/paragraph', attributes: { content: this.rich(e), ...this.base(e, undefined, ['lf-box']) }, innerBlocks: [] })];
      }
      this.same(e);
      const ss: SemNode[] = [];
      const lay = this.layout(e);
      const inner = this.children(e, ss);
      const isCards = kids.length >= 2 && new Set(kids.map((k) => `${k.name}.${classesOf(k).join('.')}`)).size === 1 && classesOf(kids[0]!).length > 0 && kids.every((k) => find(k, (x) => /^h[1-6]$/.test(x.name)));
      const role: Role = isCards ? 'grid' : GROUP_TAGS.has(e.name) ? 'section' : 'container';
      if (isCards) for (const s of ss) s.role = 'card';
      sems.push(this.sem(e, role, this.label(e), 'core/group', 0.95, isCards ? 'Repeated cards, each its own group' : 'Layout container', ss));
      return [this.done(e, { name: 'core/group', attributes: { ...(GROUP_TAGS.has(e.name) ? { tagName: e.name } : {}), ...this.base(e, this.label(e)), ...lay }, innerBlocks: inner })];
    }

    map(e: Element, sems: SemNode[]): BlockSpec[] {
      if (targets.get(e)?.skip) return [];
      const o = overrides[this.id(e)];
      if (o?.block === 'skip') { this.set(e, { outer: '', tag: false, skip: true }); for (const d of descendants(e)) this.set(d, { outer: '', tag: false, skip: true }); sems.push({ ...this.sem(e, 'unsupported', this.label(e), null, 1, 'Left out by choice') }); return []; }
      const n = e.name;
      if (['script', 'style', 'template', 'noscript', 'link', 'meta', 'base'].includes(n)) return [];
      if (/^h[1-6]$/.test(n)) {
        this.same(e);
        sems.push({ ...this.sem(e, 'heading', plain(e), 'core/heading', 0.99, `Heading level ${n[1]}`), text: plain(e) });
        return [this.done(e, { name: 'core/heading', attributes: { level: Number(n[1]), content: this.rich(e), ...this.base(e) }, innerBlocks: [] })];
      }
      if (n === 'p') {
        const els = elements(e);
        const text = (e.children as ChildNode[]).some((x) => isText(x) && x.data.trim());
        if (els.length && !text && els.every((x) => this.isButton(x))) return [this.buttons(e, els, sems)];
        if (els.length === 1 && !text && (els[0]!.name === 'img' || (els[0]!.name === 'a' && elements(els[0]!).length === 1 && elements(els[0]!)[0]!.name === 'img' && !plain(els[0]!)))) { this.same(e); return this.map(els[0]!, sems); }
        if (!els.length && !text) return [];
        this.same(e);
        sems.push({ ...this.sem(e, 'paragraph', plain(e), 'core/paragraph', 0.99, 'Paragraph'), text: plain(e) });
        return [this.done(e, { name: 'core/paragraph', attributes: { content: this.rich(e), ...this.base(e) }, innerBlocks: [] })];
      }
      if (n === 'ul' || n === 'ol') {
        this.same(e);
        const kids: SemNode[] = [];
        const inner = this.listItems(e, kids);
        sems.push(this.sem(e, 'list', `${inner.length} items`, 'core/list', 0.98, 'List', kids));
        return [this.done(e, { name: 'core/list', attributes: { ordered: n === 'ol', ...(attr(e, 'start') ? { start: Number(attr(e, 'start')) } : {}), ...(attr(e, 'reversed') !== undefined ? { reversed: true } : {}), ...this.base(e) }, innerBlocks: inner })];
      }
      if (n === 'dl') { this.same(e); const inner = elements(e).map((d) => { this.same(d); return this.done(d, { name: 'core/paragraph', attributes: { content: d.name === 'dt' ? `<strong>${this.rich(d)}</strong>` : this.rich(d), ...this.base(d) }, innerBlocks: [] }); }); sems.push(this.sem(e, 'list', 'Description list', 'core/group', 0.55, 'WordPress has no description list block. Terms became bold paragraphs.')); return [this.done(e, { name: 'core/group', attributes: { ...this.base(e, 'Details'), layout: { type: 'default' } }, innerBlocks: inner })]; }
      if (n === 'blockquote') {
        this.same(e);
        const cite = elements(e).find((x) => x.name === 'cite' || x.name === 'footer');
        const kids: SemNode[] = [];
        const inner = this.children({ children: (e.children as ChildNode[]).filter((x) => x !== cite) }, kids);
        const c = cite ? (cite.name === 'footer' ? (find(cite, (x) => x.name === 'cite') ?? cite) : cite) : null;
        if (cite) { this.set(cite, { outer: 'cite', tag: false }); this.inside(cite, e, 'cite'); }
        sems.push(this.sem(e, 'quote', plain(e), 'core/quote', 0.95, 'Quotation', kids));
        return [this.done(e, { name: 'core/quote', attributes: { ...(c ? { citation: this.rich(c) } : {}), ...this.base(e, 'Quote') }, innerBlocks: inner })];
      }
      if (n === 'img') return this.image(e, sems, null, null);
      if (n === 'picture') { const i = find(e, (x) => x.name === 'img'); this.set(e, { outer: '.lf-img', tag: false }); return i ? this.image(i, sems, null, null) : []; }
      if (n === 'a') {
        const im = byTag(e, 'img');
        if (im.length === 1 && !plain(e)) return this.image(im[0]!, sems, null, e);
        if (this.inPart && (site.link(attr(e, 'href') ?? '', this.page.file).token.startsWith(`${TOKEN_HOST}/page/home`)) && !siteTitle && im.length <= 1) return [this.brand(e, sems)];
        if (this.inPart && /brand|logo/i.test(classesOf(e).join(' '))) return [this.brand(e, sems)];
        this.set(e, { outer: '&', tag: false, child: ' ' });
        const kids: SemNode[] = [];
        const inner = this.children(e, kids);
        sems.push(this.sem(e, 'container', plain(e), 'core/group', 0.5, 'A link wraps block content. The group keeps the content, and the link needs a place.', kids));
        const l = site.link(attr(e, 'href') ?? '', this.page.file).token;
        const h = inner.flatMap(function f(b): BlockSpec[] { return [b, ...b.innerBlocks.flatMap(f)]; }).find((b) => b.name === 'core/heading') ?? inner.find((b) => b.name === 'core/paragraph');
        if (h && l) h.attributes.content = `<a href="${l}">${h.attributes.content as string}</a>`;
        return [this.done(e, { name: 'core/group', attributes: { ...this.base(e, 'Linked card', ['lf-linked']), ...this.layout(e) }, innerBlocks: inner })];
      }
      if (n === 'figure') {
        const im = byTag(e, 'img'); const tb = byTag(e, 'table'); const vd = byTag(e, 'video'); const bq = byTag(e, 'blockquote');
        if (im.length === 1) return this.image(im[0]!, sems, e, parentEl(im[0]!)?.name === 'a' ? parentEl(im[0]!) : null);
        if (tb.length === 1) return [this.table(tb[0]!, sems, e)];
        if (vd.length === 1) return this.media(vd[0]!, sems, e);
        if (bq.length === 1) { this.same(e); return this.children(e, sems); }
        return this.container(e, sems);
      }
      if (n === 'table') return [this.table(e, sems, null)];
      if (n === 'video' || n === 'audio') return this.media(e, sems, null);
      if (n === 'hr') { this.same(e); sems.push(this.sem(e, 'separator', 'Line', 'core/separator', 0.95, 'Horizontal rule')); return [this.done(e, { name: 'core/separator', attributes: this.base(e), innerBlocks: [] })]; }
      if (n === 'pre') { this.same(e); const code = elements(e).length === 1 && elements(e)[0]!.name === 'code'; if (code) this.same(elements(e)[0]!); const raw = ((code ? elements(e)[0]! : e).children as ChildNode[]).map((x) => (isText(x) ? x.data : plain(x))).join('').replace(/&/g, '&amp;').replace(/</g, '&lt;'); sems.push(this.sem(e, code ? 'code' : 'preformatted', 'Code', code ? 'core/code' : 'core/preformatted', 0.95, 'Preformatted text')); return [this.done(e, { name: code ? 'core/code' : 'core/preformatted', attributes: { content: raw, ...this.base(e) }, innerBlocks: [] })]; }
      if (n === 'details') { this.same(e); const s = elements(e).find((x) => x.name === 'summary'); if (s) this.same(s); const kids: SemNode[] = []; const inner = this.children({ children: (e.children as ChildNode[]).filter((x) => x !== s) }, kids); sems.push(this.sem(e, 'details', s ? plain(s) : 'Details', 'core/details', 0.97, 'Disclosure', kids)); return [this.done(e, { name: 'core/details', attributes: { summary: s ? this.rich(s) : '', showContent: attr(e, 'open') !== undefined, ...this.base(e, s ? plain(s) : 'Details') }, innerBlocks: inner })]; }
      if (n === 'nav') { const b = this.nav(e, sems); return b ? [b] : this.container(e, sems); }
      if (n === 'form') return [this.form(e, sems)];
      if (n === 'button') {
        const it = watched.get(e)?.[0];
        if (it?.kind === 'nav-toggle') { sems.push({ ...this.sem(e, 'button', plain(e) || 'Menu button', null, 0.95, 'Supplied by the Navigation block'), consolidatedInto: 'core/navigation', interactions: [it.id] }); if (!targets.has(e)) this.set(e, { outer: '.wp-block-navigation__responsive-container-open', tag: false, never: new Set(['display']) }); return []; }
        return [this.buttons(null, [e], sems)];
      }
      if (n === 'iframe') {
        const src = attr(e, 'src') ?? '';
        const provider = /youtube(-nocookie)?\.com\/embed\/([\w-]+)/.exec(src) ? ['youtube', `https://www.youtube.com/watch?v=${/embed\/([\w-]+)/.exec(src)![1]}`] : /player\.vimeo\.com\/video\/(\d+)/.exec(src) ? ['vimeo', `https://vimeo.com/${/video\/(\d+)/.exec(src)![1]}`] : null;
        this.same(e);
        if (provider) { sems.push(this.sem(e, 'embed', provider[0]!, 'core/embed', 0.9, 'Video embed')); return [this.done(e, { name: 'core/embed', attributes: { url: provider[1], type: 'video', providerNameSlug: provider[0], responsive: true, ...this.base(e, 'Video') }, innerBlocks: [] })]; }
      }
      if (n === 'svg' || n === 'iframe' || n === 'canvas' || n === 'object' || n === 'embed' || n === 'marquee' || n === 'dialog' || n === 'map') {
        this.same(e);
        const s = this.sem(e, 'unsupported', attr(e, 'title') ?? n, null, 0.2, n === 'svg' ? 'Inline SVG. Save it as an image file so it can be edited.' : `<${n}> has no safe block equivalent`);
        sems.push(s);
        findings.push({ id: `gap:${s.id}`, severity: o?.waiver ? 'info' : 'error', code: 'unsupported_element', node: s.id, file: this.page.file, ...(s.loc ? { line: s.loc.line } : {}), message: `<${n}> could not be converted`, fix: n === 'svg' ? 'Add the drawing as an .svg file and point an image at it.' : 'Replace it in the source, choose another block, or record why it can be left out.' });
        return [];
      }
      if (CONTAINERS.has(n) || !isInlineOnly(e)) return this.container(e, sems);
      return this.children({ children: [e] }, sems);
    }

    media(v: Element, sems: SemNode[], figure: Element | null): BlockSpec[] {
      const src = attr(v, 'src') ?? attr(byTag(v, 'source')[0] ?? v, 'src') ?? '';
      const a = site.asset(src, this.page.file, v.name);
      const node = figure ?? v;
      this.set(v, { outer: '&', inner: ` ${v.name}`, tag: true });
      if (figure) this.same(figure);
      sems.push(this.sem(node, v.name === 'video' ? 'video' : 'audio', a?.path ?? src, `core/${v.name}`, a ? 0.95 : 0.3, a ? 'Media file' : 'The media file is missing'));
      if (!a) return [];
      const poster = attr(v, 'poster') ? site.asset(attr(v, 'poster')!, this.page.file, 'poster') : null;
      const has = (k: string): boolean => attr(v, k) !== undefined;
      const cap = figure ? find(figure, (x) => x.name === 'figcaption') : null;
      const attributes: Record<string, unknown> = { src: `${TOKEN_HOST}/media/${a.key}`, autoplay: has('autoplay'), loop: has('loop'), preload: attr(v, 'preload') ?? 'metadata', ...(cap ? { caption: this.rich(cap) } : {}), ...this.base(node, v.name === 'video' ? 'Video' : 'Audio') };
      if (v.name === 'video') Object.assign(attributes, { muted: has('muted'), controls: has('controls'), playsInline: has('playsinline'), ...(poster ? { poster: `${TOKEN_HOST}/media/${poster.key}` } : {}) });
      (attributes.metadata as Record<string, unknown>).lfAsset = a.key;
      return [this.done(node, { name: `core/${v.name}`, attributes, innerBlocks: [] })];
    }
  }

  // Shared header and footer: identical after links resolve and the current-page marker is ignored.
  const norm = (p: SitePage, e: Element): string => {
    const walk = (x: ChildNode): string => { if (isText(x)) return squash(x.data); if (!isTag(x)) return ''; const at = Object.entries(x.attribs).filter(([k]) => k !== 'aria-current').map(([k, v]) => `${k}=${k === 'href' || k === 'src' ? (k === 'href' ? site.link(v, p.file).token : (site.asset(v, p.file, 'img')?.key ?? '')) : k === 'class' ? v.split(/\s+/).filter((c) => !/^(active|current|is-active|is-current)$/.test(c)).join(' ') : v}`); return `<${x.name} ${at.join(' ')}>${(x.children as ChildNode[]).map(walk).join('')}</>`; };
    return walk(e);
  };
  /** Points a repeated element and its contents at the block made for the first copy. */
  const reuse = (first: Element, copy: Element): Element[] => {
    const a = [first, ...descendants(first)]; const b = [copy, ...descendants(copy)];
    b.forEach((x, i) => { const same = a[i]?.name === x.name; const n = same ? nodeIds.get(a[i]!) : undefined; if (n) nodeIds.set(x, n); const t = same ? targets.get(a[i]!) : undefined; targets.set(x, t ? { ...t, ...(t.host ? { host: b[a.indexOf(t.host)] ?? t.host } : {}) } : { outer: '&', tag: true }); });
    return b;
  };
  const parts: MappedPart[] = [];
  const consumed = new Set<Element>();
  const mappers = new Map(site.pages.map((p) => [p.key, new PageMapper(p, p.key)]));
  for (const slug of ['header', 'footer'] as const) {
    const found = site.pages.map((p) => ({ p, e: elements(p.body).find((x) => x.name === slug || attr(x, 'role') === (slug === 'header' ? 'banner' : 'contentinfo')) ?? null }));
    const groups = new Map<string, { p: SitePage; e: Element }[]>();
    for (const f of found) if (f.e) { const k = norm(f.p, f.e); const g = groups.get(k); if (g) g.push({ p: f.p, e: f.e }); else groups.set(k, [{ p: f.p, e: f.e }]); }
    const best = [...groups.values()].sort((a, b) => b.length - a.length)[0];
    if (!best) continue;
    if (best.length < found.filter((f) => f.e).length) for (const [, g] of groups) if (g !== best) for (const { p } of g) findings.push({ id: `part:${slug}:${p.key}`, severity: 'warning', code: 'part_differs', file: p.file, message: `The ${slug} on ${p.title} differs from the shared ${slug}`, fix: 'Keep the shared version, or make this one part of the page in Map.' });
    const lead = best[0]!; const alike = new Set(best.map((b) => b.e));
    const m = new PageMapper(lead.p, `part:${slug}`);
    m.inPart = true;
    const sems: SemNode[] = [];
    const inner = m.children(lead.e, sems);
    const sticky = /sticky|fixed/.test(m.c.get(lead.e, 'position') ?? '');
    const T: Target = { outer: `&.lf-part-${slug}`, tag: false, ...(sticky ? { never: new Set(['position', 'top', 'z-index']) } : {}) };
    m.set(lead.e, T);
    const root = m.sem(lead.e, slug, slug === 'header' ? 'Header' : 'Footer', 'core/template-part', 0.98, `Shared by ${best.length} pages`, sems);
    parts.push({ slug, tag: slug, root, pages: best.map((b) => b.p.key), className: classesOf(lead.e).join(' '), sticky: sticky ? `position:${m.c.get(lead.e, 'position')};top:${m.c.get(lead.e, 'top') ?? '0'};z-index:${m.c.get(lead.e, 'z-index') ?? '10'}` : null, blocks: [m.done(lead.e, { name: 'core/group', attributes: { ...m.base(lead.e, slug === 'header' ? 'Header' : 'Footer', [`lf-part-${slug}`]), layout: { type: 'default' } }, innerBlocks: inner })] });
    // Copies on other pages reuse the same targets so page-specific rules still resolve.
    for (const f of found) if (f.e) {
      consumed.add(f.e);
      if (f.e === lead.e) continue;
      const b = reuse(lead.e, f.e);
      if (alike.has(f.e)) for (const x of b) for (const i of watching(x, 'nav-toggle')) i.status = 'replaced';
    }
  }

  /** Moves chosen sections into synced patterns, on every page that has an identical copy. */
  const shareSections = (): MappedShared[] => {
    const out: MappedShared[] = []; const elementOf = new Map([...nodeIds].map(([e, id]) => [id, e])); const taken = new Set<string>();
    for (const lead of pages) for (const b of lead.blocks) {
      const e = b.node && overrides[b.node]?.shared ? elementOf.get(b.node) : undefined;
      if (!e || !b.node || taken.has(b.node)) continue;
      const key = norm(site.page(lead.key), e); const id = SHARED_ID + out.length; const users: string[] = []; const node = b.node;
      for (const p of pages) p.blocks = p.blocks.map((x) => {
        const own = x.node ? elementOf.get(x.node) : undefined;
        if (!own || x.name === 'core/block' || (own !== e && norm(site.page(p.key), own) !== key)) return x;
        users.push(p.key); taken.add(x.node!);
        if (own !== e) reuse(e, own);
        return { name: 'core/block', attributes: { ref: id }, innerBlocks: [], node };
      });
      let slug = nameOf(b).toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 48) || 'section'; while (out.some((s) => s.slug === slug)) slug += '-2';
      out.push({ slug, title: nameOf(b), id, pages: users, blocks: [b] });
    }
    return out;
  };
  const pages: MappedPage[] = [];
  const merges = Object.values(overrides).some((o) => o.merge);
  for (const p of site.pages) {
    const m = mappers.get(p.key)!;
    const sems: SemNode[] = [];
    m.set(p.body, { outer: 'body&', tag: false, child: ' ' });
    const mains = byTag(p.body, 'main');
    const main = mains.length === 1 && elements(p.body).includes(mains[0]!) ? mains[0]! : null;
    let blocks: BlockSpec[] = [];
    for (const top of elements(p.body)) {
      if (consumed.has(top)) continue;
      if (top === main) { m.inside(main, '', 'main'); m.set(main, { outer: '&', child: merges ? ' :is(.wp-block-post-content,.lf-merged) > ' : ' > .wp-block-post-content > ', tag: true }); blocks = blocks.concat(m.children(main, sems)); }
      else blocks = blocks.concat(m.map(top, sems));
    }
    if (main && classesOf(main).length) findings.push({ id: `main:${p.key}`, severity: 'info', code: 'main_class', file: p.file, message: 'Classes on <main> are applied through the page template' });
    const root: SemNode = { id: `page-${p.key}`, loc: locOf(p.body, p.file), tag: 'body', role: 'root', label: p.title, classes: classesOf(p.body), a11y: {}, children: sems, candidate: 'core/post-content', confidence: 1, reason: 'Page', interactions: [] };
    pages.push({ key: p.key, blocks, root, css: m.css });
  }

  for (const p of pages) p.blocks = splitSections(p.blocks, overrides);

  // Repeated cards and page sections become unsynced patterns.
  const patterns: MappedPattern[] = [];
  const strip = (b: BlockSpec): BlockSpec => { const { lfNode: _n, ...meta } = (b.attributes.metadata ?? {}) as Record<string, unknown>; const a: Record<string, unknown> = { ...b.attributes, metadata: meta }; delete a.anchor; if (!Object.keys(meta).length) delete a.metadata; if (a.fieldId) delete a.fieldId; return { name: b.name, attributes: a, innerBlocks: b.innerBlocks.map(strip) }; };
  const seen = new Set<string>();
  const addPattern = (title: string, blocks: BlockSpec[], categories: string[]): void => { let slug = title.toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 48) || 'section'; while (seen.has(slug)) slug += '-2'; seen.add(slug); patterns.push({ slug, title, categories, blocks: blocks.map(strip) }); };
  for (const p of pages) {
    const page = site.page(p.key);
    const visit = (nodes: SemNode[], blocks: BlockSpec[]): void => {
      for (const n of nodes) if (n.role === 'grid') { const g = findBlock(blocks, n.id); if (g?.innerBlocks[0]) addPattern(`${n.label === 'Card grid' ? 'Card' : n.label} card`, [g.innerBlocks[0]], ['liteforge-cards']); }
      for (const n of nodes) visit(n.children, blocks);
    };
    visit(p.root.children, p.blocks);
    for (const b of p.blocks) if (['core/group', 'kadence/rowlayout'].includes(b.name)) addPattern(`${page.title}: ${((b.attributes.metadata as Record<string, string>)?.name ?? 'Section')}`, [b], ['liteforge-sections']);
  }
  const shared = shareSections();
  for (const p of pages) p.blocks = mergeSections(p.blocks, overrides);
  for (const i of interactions) if (i.status === 'unresolved') findings.push({ id: `beh:${i.id}`, severity: 'error', code: 'behavior_unresolved', file: i.file, line: i.line, message: `${i.note ?? `A ${i.event} handler on ${i.selector ?? 'an unknown element'} has no replacement`}`, fix: 'Choose a replacement in Map, or record why the behaviour is not needed.' });
  return { pages, parts, shared, patterns, menus, nodeIds, within, fit, targets, interactions, findings, adapterCss: [...new Set(adapterCss)], forms, requires: { kadence: requires.kadence, siteTools: [...requires.siteTools] }, siteTitle, logo };
}

const nameOf = (b: BlockSpec): string => (b.attributes.metadata as Record<string, string> | undefined)?.name ?? 'Section';
const addClass = (b: BlockSpec, c: string): Record<string, unknown> => ({ ...b.attributes, className: cls(b.attributes.className as string | undefined, c) });

/** Cuts a section in two before a chosen item. Both halves keep the section's look, without a gap between them. */
function splitSections(blocks: BlockSpec[], overrides: Record<string, Override>): BlockSpec[] {
  const cut = (b: BlockSpec): BlockSpec[] => {
    if (b.name !== 'core/group') return [b];
    const kids = b.innerBlocks.flatMap((k) => { const halves = cut(k); return halves.map((h, i) => ({ h, start: i > 0 || Boolean(k.node && overrides[k.node]?.split) })); });
    const groups: BlockSpec[][] = [];
    for (const { h, start } of kids) if (start || !groups.length) groups.push([h]); else groups.at(-1)!.push(h);
    if (groups.length < 2) return [{ ...b, innerBlocks: kids.map((k) => k.h) }];
    return groups.map((g, i) => {
      const attributes = addClass(b, cls(i > 0 && 'lf-cut-top', i < groups.length - 1 && 'lf-cut-bottom'));
      if (!i) return { ...b, attributes, innerBlocks: g };
      // Only the first half stays connected to the source element, so its ID and anchor appear once.
      const { lfNode: _n, ...meta } = attributes.metadata as Record<string, unknown>; delete attributes.anchor;
      return { name: b.name, attributes: { ...attributes, metadata: { ...meta, name: `${nameOf(b)} ${i + 1}` } }, innerBlocks: g };
    });
  };
  return blocks.flatMap(cut);
}

/** Puts sections marked `merge` into one group with the section above them. */
function mergeSections(blocks: BlockSpec[], overrides: Record<string, Override>): BlockSpec[] {
  const out: BlockSpec[] = [];
  for (const b of blocks) {
    const up = out.at(-1);
    if (!up || !b.node || !overrides[b.node]?.merge) out.push(b);
    else if (up.attributes.className === 'lf-merged') up.innerBlocks.push(b);
    else out[out.length - 1] = { name: 'core/group', attributes: { className: 'lf-merged', metadata: { name: nameOf(up) }, layout: { type: 'default' } }, innerBlocks: [up, b] };
  }
  return out;
}

export function findBlock(blocks: BlockSpec[], node: string): BlockSpec | null {
  for (const b of blocks) { if (b.node === node) return b; const f = findBlock(b.innerBlocks, node); if (f) return f; }
  return null;
}
