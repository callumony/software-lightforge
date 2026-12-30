/**
 * Rewrites source selectors for block markup. Classes stay on block wrappers, so most rules survive unchanged. Parts
 * added for WordPress structure sit inside :where(), which keeps every rule's specificity relative to the others.
 */
import * as csstree from 'css-tree';
import { compile } from 'css-select';
import type { Site } from '../model/site.ts';
import type { BlockSpec } from '../../contracts/types.ts';
import type { Mapping, Target } from '../mapping/map.ts';
import { attr, descendants, elements, parentEl, type Element } from '../model/dom.ts';
import { inScope, keysOf, staticSelector, type Decl, type Rule } from './css.ts';
import type { Tokens } from './tokens.ts';

interface Compound { tag: string | null; ids: string[]; classes: string[]; attrs: string[]; outerPseudo: string[]; state: string[]; pseudoEl: string; match(e: Element): boolean }
export interface RewriteResult { css: string; scoped: Record<string, string>; unused: { file: string; line: number; selector: string }[]; dropped: { file: string; line: number; selector: string; reason: string }[] }

const STATE = /^(hover|focus|focus-visible|focus-within|active|visited|target|checked|disabled|enabled|invalid|valid|placeholder-shown|user-invalid|user-valid)$/;

function split(ast: csstree.CssNode): { compounds: Compound[]; combinators: string[] } {
  const compounds: Compound[] = []; const combinators: string[] = [];
  let nodes: csstree.CssNode[] = [];
  const flush = (): void => {
    const c: Compound = { tag: null, ids: [], classes: [], attrs: [], outerPseudo: [], state: [], pseudoEl: '', match: () => false };
    for (const n of nodes) {
      const t = csstree.generate(n);
      if (n.type === 'TypeSelector') c.tag = n.name; else if (n.type === 'IdSelector') c.ids.push(n.name); else if (n.type === 'ClassSelector') c.classes.push(n.name); else if (n.type === 'AttributeSelector') c.attrs.push(t);
      else if (n.type === 'PseudoElementSelector') c.pseudoEl += t; else if (n.type === 'PseudoClassSelector') { if (/^(before|after|first-line|first-letter)$/.test(n.name)) c.pseudoEl += `:${t}`; else if (STATE.test(n.name) || (n.name === 'not' && /:(hover|focus|disabled|checked)/.test(t))) c.state.push(t); else c.outerPseudo.push(t); }
    }
    const sel = csstree.fromPlainObject({ type: 'Selector', children: nodes.map((n) => csstree.toPlainObject(csstree.clone(n))) } as never);
    // Most selectors never get this far, so they are compiled when first needed.
    c.match = (e) => { const css = staticSelector(sel).css; try { const f = compile<any, any>(css); c.match = (x) => f(x); } catch { c.match = () => false; } return c.match(e); };
    compounds.push(c); nodes = [];
  };
  (ast as csstree.Selector).children.forEach((n) => { if (n.type === 'Combinator') { flush(); combinators.push(n.name); } else nodes.push(n); });
  flush();
  return { compounds, combinators };
}

/** Finds one ancestor chain that satisfies a complex selector ending at `e`. */
function bind(cs: Compound[], combs: string[], i: number, e: Element): Element[] | null {
  if (!cs[i]!.match(e)) return null;
  if (i === 0) return [e];
  const up = (x: Element): Element[] | null => { const r = bind(cs, combs, i - 1, x); return r ? [...r, e] : null; };
  const comb = combs[i - 1]!;
  if (comb === '>') { const p = parentEl(e); return p ? up(p) : null; }
  if (comb === '+' || comb === '~') { const s = parentEl(e) ? elements(parentEl(e)!) : []; const at = s.indexOf(e); for (let k = at - 1; k >= 0; k--) { const r = up(s[k]!); if (r) return r; if (comb === '+') break; } return null; }
  for (let p = parentEl(e); p; p = parentEl(p)) { const r = up(p); if (r) return r; }
  return null;
}

const DEFAULT: Target = { outer: '&', tag: true };

function emit(c: Compound, e: Element, t: Target, last: boolean): string {
  const w = (s: string): string => (s ? `:where(${s})` : '');
  const pseudo = c.outerPseudo.join('');
  const tail = c.state.join('') + (last ? c.pseudoEl : '');
  const anchored = Boolean(attr(e, 'id'));
  const nav = t.outer.startsWith('.wp-block-navigation&');
  const own = [...c.ids.map((i) => (nav || !anchored ? `.lf-id-${i}` : `#${i}`)), ...c.classes.map((k) => `.${t.prefix ?? ''}${k}`)].join('');
  const isRoot = e.name === 'html' || e.name === 'body';
  if (isRoot) return `${c.tag ?? (e.name === 'body' && own ? 'body' : (c.tag ?? ''))}${own}${c.attrs.join('')}${pseudo}${tail}` || ':root';
  if (t.outer.includes('&')) {
    const struct = t.outer.replace('&', '').trim();
    if (t.inner !== undefined) {
      const m = /^(\s*>?\s*)(.+)$/.exec(t.inner)!;
      const box = m[2]!;
      const plainTag = /^[a-z]+$/.test(box);
      const inner = `${plainTag ? (c.tag ? box : w(box)) : `${c.tag ? (box === '.wp-block-button__link' ? 'a' : '') : ''}${w(box)}`}${c.attrs.join('')}${tail}`;
      const outer = own || pseudo ? `${own}${struct ? w(struct) : ''}${pseudo}` : struct && !plainTag ? w(struct) : '';
      return outer ? `${outer}${m[1]!.includes('>') ? ' > ' : ' '}${inner}` : inner;
    }
    const tag = c.tag && c.tag !== '*' ? (t.tag ? c.tag : '') : (c.tag ?? '');
    const needStruct = !t.tag && !own && !c.attrs.length;
    // A source tag that no longer exists keeps its weight through a type-level stand-in.
    const stand = c.tag && c.tag !== '*' && !t.tag ? tagFor(t, e) : '';
    return `${stand || tag}${own}${c.attrs.filter(() => t.tag || !own).join('')}${struct && (needStruct || !t.tag || !c.tag) ? w(struct) : ''}${pseudo}${tail}` || '*';
  }
  if (!t.outer) return `${c.tag && c.tag !== '*' ? c.tag : e.name}${c.ids.map((i) => `#${i}`).join('')}${c.attrs.filter((a) => !/^\[(data-|class)/.test(a)).join('')}${pseudo}${tail}`;
  const weight = own || c.attrs.length ? t.outer : w(t.outer);
  return `${c.tag && c.tag !== '*' ? tagFor(t, e) : ''}${weight}${t.outer.startsWith('.wp-block-navigation-item__content') ? c.attrs.filter((a) => /aria-current/.test(a)).join('') : ''}${pseudo}${tail}`;
}

/** Element name the block really renders, used only to preserve type specificity. */
function tagFor(t: Target, e: Element): string {
  if (t.outer.includes('wp-block-button') || t.outer.includes('kt-accordion-panel') || t.outer.includes('kt-tab-inner') || t.outer.includes('kadence-column') || t.outer.includes('lf-brand') || t.outer.includes('lf-part') || t.prefix) return t.outer.includes('buttons') || !t.outer.includes('__link') ? 'div' : 'a';
  if (t.outer.includes('kt-blocks-accordion-header') || t.outer.includes('container-open')) return 'button';
  if (t.outer.includes('navigation-item__content')) return 'a';
  if (t.outer.includes('site-title') || t.outer.includes('form-status')) return 'p';
  if (t.outer.includes('__container') || t.outer.includes('title-list')) return 'ul';
  if (t.outer === 'cite') return '';
  return e.name === 'div' ? 'div' : ':where(*)';
}

/** Columns that are all the same. Uneven ones may rely on their content to set the width. */
const EQUAL = /^(repeat\(\s*\d+\s*,\s*1fr\s*\)|1fr(\s+1fr)*)$/;
const NOT_LOOSE = ':where(:not(.lf-line,.lf-box))';
const BOOST = ':not(._):not(._)';

export function rewriteStyles(site: Site, mapping: Mapping, tokens: Tokens): RewriteResult {
  const unused: RewriteResult['unused'] = []; const dropped: RewriteResult['dropped'] = [];
  const global: string[] = []; const scoped: Record<string, string[]> = {};
  // Elements by page and by id, class or tag, so that a selector is tested only where it can match.
  const all = new Map(site.pages.map((p) => { const by = new Map<string | null, Element[]>([[null, []]]); for (const e of descendants(p.doc)) for (const k of [null, ...keysOf(e)]) { const l = by.get(k); if (l) l.push(e); else by.set(k, [e]); } return [p.key, by]; }));
  const under = (page: string, s: Rule['selectors'][number]): Element[] => { const by = all.get(page)!; return s.keys.every((k) => by.has(k)) ? by.get(s.keys.at(-1)!)! : []; };
  const spread = new Map<Rule, boolean>();
  /** Whether a page-only rule would also change a page it does not belong to. */
  const leaks = (r: Rule): boolean => {
    let hit = spread.get(r);
    if (hit === undefined) spread.set(r, hit = site.pages.some((p) => !inScope(r.scope, p.key) && r.selectors.some((s) => s.match && under(p.key, s).some((e) => s.match!(e)))));
    return hit;
  };

  // Text that had no paragraph element in the source must not pick up the source's paragraph rules.
  const loose = (bs: BlockSpec[]): boolean => bs.some((b) => /\blf-(line|box)\b/.test(String(b.attributes.className ?? '')) || loose(b.innerBlocks));
  const skipLoose = [...mapping.pages, ...mapping.parts, ...mapping.shared].some((p) => loose(p.blocks));

  const out = (r: Rule, selectors: string[], decls: Decl[]): void => {
    if (!selectors.length || !decls.length) return;
    // Core trims the first and last margin in a container with two-class weight, so margins carry one step more.
    const margins = decls.filter((d) => /^margin/.test(d.prop));
    if (margins.length && selectors.some((s) => s.startsWith(':root '))) {
      out(r, selectors.map((s) => s.replace(/^:root /, ':root:root ')), margins);
      out(r, selectors, decls.filter((d) => !/^margin/.test(d.prop)));
      return;
    }
    let css = `${selectors.join(',')}{${decls.map((d) => `${d.prop}:${tokens.value(d.prop, d.value)}${d.important ? '!important' : ''}`).join(';')}}`;
    // A long word would widen its grid column and push the page sideways. Without a minimum width the word wraps, and nothing else changes.
    const grids = decls.some((d) => (d.prop === 'grid-template-columns' && EQUAL.test(d.value)) || (d.prop === 'display' && /^(inline-)?grid$/.test(d.value))) ? selectors.filter((x) => !x.includes('::')) : []; if (grids.length) css += `:where(${grids.join(',')})>*{min-width:0}`;
    for (const m of [...r.media].reverse()) css = `${m}{${css}}`;
    // Page-only rules go global unless they would also change another page.
    let keys: string[] | null = null;
    if (r.scope !== null && leaks(r)) keys = site.pages.filter((p) => inScope(r.scope, p.key)).map((p) => p.key);
    if (keys) for (const k of keys) (scoped[k] ??= []).push(css); else global.push(css);
  };

  for (const r of site.sheet.rules) {
    const gone = tokens.moved.get(r.id);
    let decls = r.decls.filter((d) => !gone?.has(d.prop));
    const isRoot = r.selectors.every((s) => /^(:root|html)$/.test(s.text));
    if (isRoot) decls = decls.map((d) => (tokens.aliases.has(d.prop) && !r.media.length ? { ...d, value: tokens.aliases.get(d.prop)! } : d));
    if (!decls.length) continue;
    if (isRoot) { out(r, [':root'], decls); continue; }
    const groups = new Map<string, { sel: Set<string>; decls: Decl[] }>();
    const push = (sel: string, ds: Decl[]): void => { if (!ds.length) return; const k = ds.map((d) => `${d.prop}:${d.value}`).join(';'); const g = groups.get(k) ?? { sel: new Set(), decls: ds }; g.sel.add(sel); groups.set(k, g); };
    let hit = false; let skipped = false;
    for (const s of r.selectors) {
      const { compounds, combinators } = split(s.ast);
      const universal = s.text === '*' || /^\*?::?(before|after|selection|marker|placeholder)$/.test(s.text) || /^:focus(-visible)?$/.test(s.text);
      const simple = compounds.length === 1 && compounds[0]!.tag && !compounds[0]!.classes.length && !compounds[0]!.ids.length && !compounds[0]!.attrs.length;
      if (universal) { push(`:root ${s.text}`, decls); hit = true; continue; }
      const seen = new Set<string>();
      const subjects: Element[] = [];
      for (const p of site.pages) if (inScope(r.scope, p.key) && s.match) for (const e of under(p.key, s)) if (s.match(e)) subjects.push(e);
      if (simple && compounds[0]!.tag !== 'body') { push(`:root ${s.text === 'p' && skipLoose ? `p${NOT_LOOSE}` : s.text}`, decls); hit = true; }
      if (compounds.length === 1 && compounds[0]!.tag === 'body' && !compounds[0]!.classes.length) { push('body', decls); hit = true; continue; }
      for (const e of subjects) {
        const t = mapping.targets.get(e) ?? DEFAULT;
        if (t.skip) { skipped = true; continue; }
        const chain = bind(compounds, combinators, compounds.length - 1, e);
        if (!chain) continue;
        const ts = chain.map((x) => mapping.targets.get(x) ?? DEFAULT);
        if (simple && ts[0]!.tag && ts[0]!.inner === undefined && ts[0]!.outer === '&') { hit = true; continue; }
        let sel = '';
        for (let i = 0; i < chain.length; i++) {
          const last = i === chain.length - 1;
          const raw = emit(compounds[i]!, chain[i]!, ts[i]!, last);
          const piece = last && skipLoose && compounds[i]!.tag === 'p' && /^p(?![\w-])/.test(raw) ? raw.replace(/^p/, `p${NOT_LOOSE}`) : raw;
          if (i === 0) { sel = piece; continue; }
          const prevT = ts[i - 1]!;
          const comb = combinators[i - 1]!;
          // An inner box merged into its host shares the host's element.
          if (ts[i]!.host && ts[i]!.host === chain[i - 1]) { sel += piece.startsWith('.') || piece.startsWith('#') ? piece : ` ${piece}`; continue; }
          if (comb === '>') sel += path(prevT.child ?? (prevT.inner !== undefined ? ' ' : ' > '), ts[i]!) + piece;
          else if (comb === '+' || comb === '~') sel += ` ${comb} ${piece}`;
          else sel += ` ${piece}`;
        }
        const nav = t.outer.startsWith('.wp-block-navigation-item');
        if (nav) sel = sel.replace(/(::?(before|after)[^,]*)?$/, `${BOOST}$1`);
        const ds = decls.filter((d) => !t.never?.has(d.prop) && !(r.media.length && t.neverMedia?.has(d.prop)) && !(t.owned?.has(d.prop) && !r.media.length && !s.dynamic && !s.pseudoElement));
        const full = /^(html|body|:root)/.test(sel) ? sel : `:root ${sel}`;
        hit = true;
        if (!seen.has(full)) { seen.add(full); push(full, ds); }
      }
      if (!subjects.length && !simple) continue;
    }
    for (const g of groups.values()) out(r, [...g.sel], g.decls);
    if (!hit) { if (skipped) dropped.push({ file: r.file, line: r.line, selector: r.selector, reason: 'Applied to content that was left out' }); else unused.push({ file: r.file, line: r.line, selector: r.selector }); }
  }
  for (const a of site.sheet.atRules) if (!['font-face', 'charset'].includes(a.name)) global.push(a.css);
  return { css: [...global, ...mapping.adapterCss].join('\n'), scoped: Object.fromEntries(Object.entries(scoped).map(([k, v]) => [k, v.join('\n')])), unused, dropped };
}

/** Buttons sit inside an extra wrapper, so a direct-child path to one has to be loosened. */
const path = (p: string, child: Target): string => (child.outer.startsWith('.wp-block-button&') ? ' ' : p);
