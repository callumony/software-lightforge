/** CSS loading and a small static cascade, used for mapping decisions when no browser is running. */
import * as csstree from 'css-tree';
import { compile, type Options } from 'css-select';
import type { Element } from '../model/dom.ts';
import { attr, classesOf } from '../model/dom.ts';

export interface Decl { prop: string; value: string; important: boolean }
export interface Rule {
  id: number; file: string; line: number; selector: string; selectors: { text: string; ast: csstree.CssNode; spec: number; match: ((e: Element) => boolean) | null; dynamic: boolean; pseudoElement: boolean; keys: (string | null)[] }[];
  decls: Decl[]; media: string[]; order: number; scope: string | null;
}
export interface AtRule { file: string; name: string; prelude: string; css: string; media: string[]; scope: string | null }
export interface SheetSource { file: string; css: string; media: string; scope: string | null; lineOffset?: number }

const DYNAMIC = new Set(['hover', 'focus', 'focus-visible', 'focus-within', 'active', 'visited', 'target', 'checked', 'disabled', 'enabled', 'invalid', 'valid', 'placeholder-shown', 'autofill', '-webkit-autofill', 'user-invalid', 'user-valid', 'open', 'popover-open', 'fullscreen', 'required', 'optional', 'read-only', 'default', 'indeterminate']);

export function specificity(ast: csstree.CssNode): number {
  let a = 0; let b = 0; let c = 0;
  const visit = (n: csstree.CssNode): void => {
    if (n.type === 'IdSelector') a++;
    else if (n.type === 'ClassSelector' || n.type === 'AttributeSelector') b++;
    else if (n.type === 'TypeSelector') { if (n.name !== '*') c++; }
    else if (n.type === 'PseudoElementSelector') c++;
    else if (n.type === 'PseudoClassSelector') {
      if (n.name === 'where') return;
      if (['is', 'not', 'has'].includes(n.name) && n.children) {
        let best = 0;
        n.children.forEach((l) => { if (l.type === 'SelectorList') l.children.forEach((s) => { best = Math.max(best, specificity(s)); }); else if (l.type === 'Selector') best = Math.max(best, specificity(l)); });
        a += Math.floor(best / 1e6); b += Math.floor(best / 1e3) % 1e3; c += best % 1e3; return;
      }
      if (['before', 'after', 'first-line', 'first-letter'].includes(n.name)) c++; else b++;
      return;
    }
    if ('children' in n && n.children) (n.children as csstree.List<csstree.CssNode>).forEach(visit);
  };
  visit(ast);
  return a * 1e6 + b * 1e3 + c;
}

/** Removes states and pseudo-elements so a selector can be tested against a static tree. */
export function staticSelector(ast: csstree.CssNode): { css: string; dynamic: boolean; pseudoElement: boolean } {
  const copy = csstree.clone(ast) as csstree.Selector;
  let dynamic = false; let pseudoElement = false;
  csstree.walk(copy, (n, item, list) => {
    if (n.type === 'PseudoElementSelector' || (n.type === 'PseudoClassSelector' && ['before', 'after', 'first-line', 'first-letter'].includes(n.name))) { pseudoElement = true; if (list && item) list.remove(item); }
    else if (n.type === 'PseudoClassSelector' && DYNAMIC.has(n.name)) { dynamic = true; if (list && item) list.remove(item); }
  });
  let css = csstree.generate(copy).replace(/(^|[\s>+~,(])(?=$|[>+~,)]|\s)/g, (m, p1: string) => (p1 === '' && m === '' ? '*' : p1 && !/\s/.test(p1) ? `${p1}*` : m));
  if (!css.trim()) css = '*';
  css = css.replace(/([>+~])\s*$/, '$1*').replace(/:not\(\)/g, '').replace(/\s$/, ' *');
  return { css, dynamic, pseudoElement };
}

/** The id, class or tag that each part of a selector asks for. The last one is for the element itself. Null when any element will do. */
function keysIn(ast: csstree.CssNode): (string | null)[] {
  const out: (string | null)[] = []; let id: string | null = null; let name: string | null = null; let tag: string | null = null;
  (ast as csstree.Selector).children.forEach((n) => {
    if (n.type === 'Combinator') { out.push(id ?? name ?? tag); id = name = tag = null; }
    else if (!('name' in n) || typeof n.name !== 'string' || /[\\|*]/.test(n.name)) return;
    else if (n.type === 'IdSelector') id = `#${n.name}`; else if (n.type === 'ClassSelector') name = `.${n.name}`; else if (n.type === 'TypeSelector') tag = n.name.toLowerCase();
  });
  return [...out, id ?? name ?? tag];
}
/** Every key that finds an element. */
export const keysOf = (e: Element): string[] => [...(attr(e, 'id') ? [`#${attr(e, 'id')}`] : []), ...new Set(classesOf(e).map((c) => `.${c}`)), e.name];

const options: Options<any, any> = { xmlMode: false };

export class Stylesheet {
  rules: Rule[] = [];
  atRules: AtRule[] = [];
  problems: { file: string; line: number; message: string }[] = [];
  private n = 0;
  private keyed = new Map<string | null, { rule: Rule; sel: Rule['selectors'][number] }[]>();
  private found = new WeakMap<Element, { rule: Rule; spec: number }[]>();
  private widths = new Map<number, Set<Rule>>();
  /** Rules that set custom properties for the whole page. */
  readonly roots: Rule[];

  constructor(sources: SheetSource[]) {
    for (const s of sources) this.add(s);
    this.roots = this.rules.filter((r) => r.decls.some((d) => d.prop.startsWith('--')) && r.selectors.some((s) => /^(:root|html|body|\*)$/.test(s.text)));
    for (const rule of this.rules) for (const sel of rule.selectors) if (sel.match && !sel.dynamic && !sel.pseudoElement) { const k = sel.keys.at(-1)!; const l = this.keyed.get(k); if (l) l.push({ rule, sel }); else this.keyed.set(k, [{ rule, sel }]); }
  }

  /** The rules that match an element without states, in source order, each with its strongest selector. */
  matches(e: Element): { rule: Rule; spec: number }[] {
    const hit = this.found.get(e); if (hit) return hit;
    const best = new Map<Rule, number>();
    for (const k of [...keysOf(e), null]) for (const { rule, sel } of this.keyed.get(k) ?? []) if (sel.spec > (best.get(rule) ?? -1) && sel.match!(e)) best.set(rule, sel.spec);
    const out = [...best].map(([rule, spec]) => ({ rule, spec })).sort((a, b) => a.rule.order - b.rule.order);
    this.found.set(e, out);
    return out;
  }

  /** The rules whose conditions hold at a width. */
  at(width: number): Set<Rule> {
    let hit = this.widths.get(width);
    if (!hit) { const known = new Map<string, boolean>(); hit = new Set(this.rules.filter((r) => { const k = r.media.join('\n'); let ok = known.get(k); if (ok === undefined) known.set(k, ok = mediaMatches(r.media, width)); return ok; })); this.widths.set(width, hit); }
    return hit;
  }

  private add(s: SheetSource): void {
    const ast = csstree.parse(s.css, { positions: true, filename: s.file, line: (s.lineOffset ?? 0) + 1, parseCustomProperty: false, onParseError: (e) => this.problems.push({ file: s.file, line: (e as unknown as { line?: number }).line ?? 0, message: e.message }) });
    const visit = (list: csstree.List<csstree.CssNode> | null | undefined, media: string[]): void => list?.forEach((n) => {
      if (n.type === 'Rule' && n.prelude.type === 'SelectorList') {
        const decls: Decl[] = [];
        n.block.children.forEach((d) => {
          if (d.type === 'Declaration') decls.push({ prop: d.property.startsWith('--') ? d.property : d.property.toLowerCase(), value: csstree.generate(d.value).trim(), important: Boolean(d.important) });
          else if (d.type === 'Rule' || d.type === 'Atrule') this.problems.push({ file: s.file, line: d.loc?.start.line ?? 0, message: 'Nested CSS is not supported yet. Flatten this rule.' });
        });
        const selectors = n.prelude.children.toArray().map((ast2) => {
          const st = staticSelector(ast2);
          let match: ((e: Element) => boolean) | null = null;
          try { const f = compile<any, any>(st.css, options); match = (e) => f(e); } catch { this.problems.push({ file: s.file, line: n.loc?.start.line ?? 0, message: `Selector could not be analysed: ${csstree.generate(ast2)}` }); }
          return { text: csstree.generate(ast2), ast: ast2, spec: specificity(ast2), match, dynamic: st.dynamic, pseudoElement: st.pseudoElement, keys: keysIn(ast2) };
        });
        this.rules.push({ id: this.n, file: s.file, line: n.loc?.start.line ?? 0, selector: csstree.generate(n.prelude), selectors, decls, media, order: this.n++, scope: s.scope });
      } else if (n.type === 'Atrule') {
        const prelude = n.prelude ? csstree.generate(n.prelude) : '';
        if (n.name === 'media' || n.name === 'supports' || n.name === 'layer' && n.block) visit(n.block?.children, n.name === 'layer' ? media : [...media, `@${n.name} ${prelude}`]);
        else if (!['charset', 'import'].includes(n.name)) this.atRules.push({ file: s.file, name: n.name, prelude, css: csstree.generate(n), media, scope: s.scope });
      }
    });
    if (ast.type === 'StyleSheet') visit(ast.children, s.media && s.media !== 'all' ? [`@media ${s.media}`] : []);
  }
}

/** Evaluates width conditions; anything else in a media query is treated by `other`. */
export function mediaMatches(media: string[], width: number, other = false): boolean {
  return media.every((m) => {
    if (m.startsWith('@supports')) return true;
    return m.replace(/^@media\s*/, '').split(',').some((q) => {
      const neg = /^\s*not\s/.test(q);
      let ok = true; let known = false;
      if (/\bprint\b/.test(q)) ok = false;
      for (const f of q.matchAll(/\(\s*(min|max)-width\s*:\s*([\d.]+)(px|em|rem)\s*\)/g)) { known = true; const v = Number(f[2]) * (f[3] === 'px' ? 1 : 16); if (f[1] === 'min' ? width < v : width > v) ok = false; }
      for (const f of q.matchAll(/\(\s*width\s*(<=|>=|<|>)\s*([\d.]+)(px|em|rem)\s*\)/g)) { known = true; const v = Number(f[2]) * (f[3] === 'px' ? 1 : 16); if (!(f[1] === '<=' ? width <= v : f[1] === '>=' ? width >= v : f[1] === '<' ? width < v : width > v)) ok = false; }
      if (/prefers-|orientation|hover|pointer|resolution|forced-colors/.test(q)) ok = ok && other;
      else if (!known && !/^\s*(only\s+)?(screen|all)\s*$/.test(q) && !/\bprint\b/.test(q)) ok = ok && other;
      return neg ? !ok : ok;
    });
  });
}

export function breakpoints(sheet: Stylesheet): number[] {
  const out = new Set<number>();
  for (const r of sheet.rules) for (const m of r.media) for (const f of m.matchAll(/(min|max)-width\s*:\s*([\d.]+)(px|em|rem)/g)) out.add(Math.round(Number(f[2]) * (f[3] === 'px' ? 1 : 16)) + (f[1] === 'min' ? -1 : 0));
  return [...out].sort((a, b) => a - b);
}

const SIDES = ['top', 'right', 'bottom', 'left'] as const;
export function expandBox(value: string): string[] {
  const v = csstree.generate(csstree.parse(value, { context: 'value' })).match(/(?:[^\s(]+\([^)]*(?:\([^)]*\)[^)]*)*\)|\S+)/g) ?? [value];
  return [v[0]!, v[1] ?? v[0]!, v[2] ?? v[0]!, v[3] ?? v[1] ?? v[0]!];
}
const expanded = new WeakMap<Decl, [string, string][]>();
function expand(d: Decl): [string, string][] {
  let out = expanded.get(d); if (!out) expanded.set(d, out = longhands(d));
  return out;
}
function longhands(d: Decl): [string, string][] {
  if (d.prop === 'padding' || d.prop === 'margin') return expandBox(d.value).map((v, i) => [`${d.prop}-${SIDES[i]}`, v]);
  if (d.prop === 'gap') { const [r, c] = d.value.split(/\s+(?![^(]*\))/); return [['row-gap', r!], ['column-gap', c ?? r!]]; }
  if (d.prop === 'background' && !/url\(|gradient/.test(d.value) && !/\s/.test(d.value.replace(/\([^)]*\)/g, ''))) return [['background', d.value], ['background-color', d.value === 'none' ? 'transparent' : d.value]];
  return [[d.prop, d.value]];
}

const INHERITED = new Set(['color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'text-align', 'letter-spacing', 'text-transform', 'list-style', 'list-style-type', 'cursor']);

export interface Winner { value: string; spec: number; order: number; important: boolean; rule: Rule | null }

/** Declared values for one element at one width, without states. Custom properties are resolved. */
export class Cascade {
  private cache = new Map<Element, Map<string, Winner>>();
  private sheet: Stylesheet;
  private active: Set<Rule>;
  private scopes = new Map<string | null, boolean>();
  private page: string | null;
  readonly width: number;
  readonly vars = new Map<string, string>();
  constructor(sheet: Stylesheet, width: number, scope: string | null) {
    this.width = width; this.sheet = sheet; this.active = sheet.at(width); this.page = scope;
    for (const r of sheet.roots) if (this.applies(r)) for (const d of r.decls) if (d.prop.startsWith('--')) this.vars.set(d.prop, d.value);
  }
  private applies(r: Rule): boolean {
    if (!this.active.has(r)) return false;
    let ok = this.scopes.get(r.scope); if (ok === undefined) this.scopes.set(r.scope, ok = inScope(r.scope, this.page));
    return ok;
  }
  own(e: Element): Map<string, Winner> {
    const hit = this.cache.get(e);
    if (hit) return hit;
    const out = new Map<string, Winner>();
    const put = (d: Decl, spec: number, order: number, rule: Rule | null): void => { for (const [p, v] of expand(d)) { const w = out.get(p); if (!w || Number(d.important) > Number(w.important) || (d.important === w.important && (spec > w.spec || (spec === w.spec && order >= w.order)))) out.set(p, { value: v, spec, order, important: d.important, rule }); } };
    for (const { rule: r, spec } of this.sheet.matches(e)) if (this.applies(r)) for (const d of r.decls) put(d, spec, r.order, r);
    if (e.attribs.style) for (const d of parseInline(e.attribs.style)) put(d, 1e9, 1e9, null);
    this.cache.set(e, out);
    return out;
  }
  resolve(v: string, depth = 0): string {
    return depth > 8 || !v.includes('var(') ? v : v.replace(/var\(\s*(--[\w-]+)\s*(?:,\s*([^()]*(?:\([^()]*\)[^()]*)*))?\)/g, (_m, n: string, fb?: string) => this.resolve(this.vars.get(n) ?? fb ?? '', depth + 1));
  }
  get(e: Element, prop: string): string | undefined {
    const w = this.own(e).get(prop);
    if (w && !['inherit', 'unset'].includes(w.value)) return this.resolve(w.value);
    if ((INHERITED.has(prop) || w?.value === 'inherit') && e.parent && 'attribs' in e.parent) return this.get(e.parent as Element, prop);
    return undefined;
  }
}

export function parseInline(style: string): Decl[] {
  const out: Decl[] = [];
  const ast = csstree.parse(style, { context: 'declarationList', parseCustomProperty: false, onParseError: () => {} });
  csstree.walk(ast, (n) => { if (n.type === 'Declaration') out.push({ prop: n.property.toLowerCase(), value: csstree.generate(n.value).trim(), important: Boolean(n.important) }); });
  return out;
}

/** Scopes are `|page|page|` lists; null means every page. */
export const inScope = (ruleScope: string | null, page: string | null): boolean => ruleScope === null || (page !== null && ruleScope.includes(`|${page}|`));

/** Converts a length to px using a 16px root. Percentages and viewport units return null. */
export function toPx(v: string | undefined, em = 16): number | null {
  if (v === undefined) return null;
  const m = /^(-?[\d.]+)(px|rem|em)?$/.exec(v.trim());
  if (!m) return null;
  if (!m[2]) return Number(m[1]) === 0 ? 0 : null;
  return Number(m[1]) * (m[2] === 'px' ? 1 : m[2] === 'rem' ? 16 : em);
}
