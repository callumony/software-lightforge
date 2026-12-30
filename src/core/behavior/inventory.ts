/** Static JavaScript inventory. It describes behaviour; it never runs or certifies a script. */
import * as acorn from 'acorn';
import * as walk from 'acorn-walk';
import type { Interaction, InteractionKind, ScriptReport } from '../../contracts/types.ts';
import { attr, byTag, descendants, type Document, type Element } from '../model/dom.ts';
import { compile } from 'css-select';

// ESTree nodes are read structurally; the parser guarantees the shapes tested below.
type N = any;
export interface ScriptSource { file: string; code: string; lineOffset: number; module: boolean }
export interface BehaviorResult { scripts: ScriptReport[]; interactions: Interaction[]; triggers: Map<string, Element[]> }

const TRACKERS = /googletagmanager|google-analytics|gtag\(|\bdataLayer\b|fbq\(|connect\.facebook|hotjar|clarity\.ms|segment\.(com|io)|mixpanel|matomo|plausible|_paq\b/;
const LIBRARY = /(^|\/)(jquery|bootstrap|popper|swiper|slick|gsap|aos|lodash|react|vue|alpine|three)[\w.-]*\.m?js$/i;

function selectorOf(node: N | null | undefined, vars: Map<string, string>): string | null {
  if (!node) return null;
  if (node.type === 'Identifier') return node.name === 'document' || node.name === 'window' ? node.name : (vars.get(node.name) ?? null);
  if (node.type === 'CallExpression') {
    const c = node.callee as N;
    const arg = node.arguments?.[0] as N | undefined;
    const lit = arg?.type === 'Literal' && typeof arg.value === 'string' ? (arg.value as string) : null;
    if (c.type === 'Identifier' && (c.name === '$' || c.name === 'jQuery')) return lit ?? selectorOf(arg, vars);
    if (c.type === 'MemberExpression') {
      const name = (c.property as N).name as string;
      if (['querySelector', 'querySelectorAll'].includes(name) && lit) { const p = selectorOf(c.object as N, vars); return p && p !== 'document' ? `${p} ${lit}` : lit; }
      if (name === 'getElementById' && lit) return `#${lit}`;
      if (name === 'getElementsByClassName' && lit) return `.${lit.trim().replace(/\s+/g, '.')}`;
      if (name === 'getElementsByTagName' && lit) return lit;
      if (['from', 'filter', 'slice', 'call'].includes(name)) return selectorOf(arg, vars) ?? selectorOf(c.object as N, vars);
    }
  }
  if (node.type === 'MemberExpression' && node.computed) return selectorOf(node.object as N, vars);
  if (node.type === 'ArrayExpression' && node.elements[0]?.type === 'SpreadElement') return selectorOf(node.elements[0].argument as N, vars);
  return null;
}

/** All pages, listed once and searched by selector or id. */
class Pages {
  readonly docs: Document[]; readonly all: Element[];
  private chosen = new Map<string, Element[]>(); private ids = new Map<string, Element>();
  constructor(docs: Document[]) { this.docs = docs; this.all = docs.flatMap((d) => [...descendants(d)]); for (const e of this.all) { const id = attr(e, 'id'); if (id && !this.ids.has(id)) this.ids.set(id, e); } }
  byId(id: string | undefined): Element | undefined { return id ? this.ids.get(id) : undefined; }
  select(selector: string | null): Element[] {
    if (!selector || selector === 'document' || selector === 'window') return [];
    let hit = this.chosen.get(selector);
    if (!hit) { try { const f = compile<any, any>(selector.replace(/:hover|:focus/g, '')); hit = this.all.filter((e) => f(e)); } catch { hit = []; } this.chosen.set(selector, hit); }
    return hit;
  }
}

function classifyHandler(event: string, body: string, els: Element[], pages: Pages): InteractionKind {
  if (event === 'submit' && els.some((e) => e.name === 'form')) return 'form-submit';
  if (event === 'click' && els.length) {
    if (els.some((e) => attr(e, 'role') === 'tab')) return 'tabs';
    const targets = els.map((e) => pages.byId(attr(e, 'aria-controls')));
    const isNav = (e: Element | undefined): boolean => Boolean(e && (e.name === 'nav' || byTag(e, 'nav').length || attr(e, 'role') === 'navigation'));
    if (targets.some(isNav) || (els.length <= pages.docs.length && /classList\s*\.\s*toggle/.test(body) && /nav|menu/i.test(`${attr(els[0]!, 'class')} ${attr(els[0]!, 'id')}`) && els.every((e) => e.name === 'button' || attr(e, 'role') === 'button' || e.name === 'a'))) return 'nav-toggle';
    if (els.some((e) => attr(e, 'aria-expanded') !== undefined) || (/hidden|aria-expanded|nextElementSibling|maxHeight|classList\s*\.\s*toggle/.test(body) && /accordion|faq|collapse|toggle/i.test(els.map((e) => `${attr(e, 'class')} ${attr(e.parent as Element, 'class')}`).join(' ')))) return 'accordion';
    if (/clipboard/.test(body)) return 'copy';
  }
  return 'unknown';
}

const EXPECT: Record<InteractionKind, string> = {
  'nav-toggle': 'The button shows or hides the menu and updates aria-expanded', accordion: 'The button shows or hides its panel and updates aria-expanded', tabs: 'Choosing a tab shows its panel and hides the others',
  'form-submit': 'Submitting validates, sends the form and reports the result', copy: 'The button copies text to the clipboard', scroll: 'The page reacts to scrolling', details: 'The summary opens its content', unknown: 'Not recognised. Review the original script.',
};

export function inventory(sources: ScriptSource[], docs: Document[]): BehaviorResult {
  const scripts: ScriptReport[] = [];
  const interactions: Interaction[] = [];
  const triggers = new Map<string, Element[]>();
  const pages = new Pages(docs);
  const add = (kind: InteractionKind, src: ScriptSource, line: number, selector: string | null, event: string, note?: string, body = ''): string => {
    const states = [...new Set([...body.matchAll(/classList\s*\.\s*(?:toggle|add)\(\s*['"]([\w-]+)['"]/g)].map((m) => m[1]!))];
    const id = `i${interactions.length + 1}`;
    interactions.push({ id, kind, file: src.file, line: line + src.lineOffset, selector, event, expected: EXPECT[kind], replacement: null, status: 'unresolved', ...(states.length ? { states } : {}), ...(note ? { note } : {}) });
    triggers.set(id, pages.select(selector));
    return id;
  };
  for (const src of sources) {
    const report: ScriptReport = { file: src.file, bytes: Buffer.byteLength(src.code), interactions: [], network: [], storage: [], timers: 0, dynamicCode: [], tracking: [], opaque: false };
    scripts.push(report);
    const tr = TRACKERS.exec(src.code) ?? TRACKERS.exec(src.file);
    if (tr) { report.tracking.push(tr[0]); report.interactions.push(add('unknown', src, 1, null, 'load', 'Tracking script. Set up Google Tag Manager in Site Tools instead of copying it.')); }
    let ast: acorn.Program;
    try { ast = acorn.parse(src.code, { ecmaVersion: 'latest', sourceType: src.module ? 'module' : 'script', locations: true, allowHashBang: true, allowReturnOutsideFunction: true }); }
    catch (e) { report.parseError = (e as Error).message; report.opaque = true; report.interactions.push(add('unknown', src, 1, null, 'load', `The script could not be parsed: ${(e as Error).message}`)); continue; }
    const longLine = src.code.split('\n').some((l) => l.length > 2000);
    const escapes = (src.code.match(/\\x[0-9a-f]{2}|\\u[0-9a-f]{4}/gi) ?? []).length;
    report.opaque = escapes > 200 || (longLine && !LIBRARY.test(src.file) && src.code.length > 20000) || /\b_0x[0-9a-f]{4,}/.test(src.code);
    if (LIBRARY.test(src.file)) { report.interactions.push(add('unknown', src, 1, null, 'load', 'Third-party library. Confirm which features use it, then replace or waive them.')); continue; }
    if (report.opaque) { report.interactions.push(add('unknown', src, 1, null, 'load', 'Minified or obfuscated script. Supply readable source or replace the feature.')); continue; }
    const vars = new Map<string, string>();
    const text = (n: N): string => src.code.slice(n.start, n.end);
    const inHandlers: [number, number][] = [];
    walk.full(ast, (n: N) => {
      if (n.type === 'VariableDeclarator' && n.id.type === 'Identifier') { const s = selectorOf(n.init, vars); if (s) vars.set(n.id.name, s); }
      if (n.type === 'ForOfStatement' && n.left.type === 'VariableDeclaration') { const s = selectorOf(n.right, vars); if (s && n.left.declarations[0].id.type === 'Identifier') vars.set(n.left.declarations[0].id.name, s); }
    });
    // forEach callbacks bind their parameter to the collection's selector.
    walk.full(ast, (n: N) => {
      if (n.type === 'CallExpression' && n.callee.type === 'MemberExpression' && ['forEach', 'map', 'each'].includes(n.callee.property.name)) {
        const s = selectorOf(n.callee.object, vars);
        const p = n.arguments[0]?.params?.[0];
        if (s && p?.type === 'Identifier') vars.set(p.name, s);
      }
    });
    walk.full(ast, (n: N) => {
      const line = n.loc!.start.line;
      if (n.type === 'CallExpression') {
        const c = n.callee as N;
        const prop = c.type === 'MemberExpression' ? (c.property.name as string) : null;
        const id = c.type === 'Identifier' ? (c.name as string) : null;
        if (prop === 'addEventListener' || (prop === 'on' && n.arguments.length >= 2)) {
          const ev = n.arguments[0]?.type === 'Literal' ? String(n.arguments[0].value) : '?';
          if (!['DOMContentLoaded', 'load', 'readystatechange'].includes(ev)) {
            const sel = selectorOf(c.object, vars);
            const fn = n.arguments[1] as N;
            let body = fn ? text(fn) : '';
            if (fn?.type === 'Identifier') { const m = new RegExp(`function\\s+${fn.name}\\s*\\(`).exec(src.code); if (m) body = src.code.slice(m.index, m.index + 2000); }
            report.interactions.push(add(ev === 'scroll' ? 'scroll' : classifyHandler(ev, body, pages.select(sel), pages), src, line, sel, ev, undefined, body));
            inHandlers.push([n.start, n.end]);
          }
        }
        if (id === 'fetch' || prop === 'sendBeacon' || (prop === 'ajax' || prop === 'getJSON') && c.object?.name === '$') report.network.push(`${id ?? prop} (line ${line + src.lineOffset})`);
        if (id === 'eval') report.dynamicCode.push(`eval (line ${line})`);
        if ((id === 'setTimeout' || id === 'setInterval') && ++report.timers && n.arguments[0]?.type === 'Literal') report.dynamicCode.push(`${id} with a string (line ${line})`);
        if (prop === 'write' && c.object?.name === 'document') report.dynamicCode.push(`document.write (line ${line})`);
        if (id === 'requestAnimationFrame') report.timers++;
      }
      if (n.type === 'NewExpression' && n.callee.type === 'Identifier') {
        if (['XMLHttpRequest', 'WebSocket', 'EventSource'].includes(n.callee.name)) report.network.push(`${n.callee.name} (line ${line})`);
        if (n.callee.name === 'Function') report.dynamicCode.push(`new Function (line ${line})`);
        if (['IntersectionObserver', 'MutationObserver', 'ResizeObserver'].includes(n.callee.name)) report.interactions.push(add('scroll', src, line, null, n.callee.name));
      }
      if (n.type === 'ImportExpression') report.network.push(`import() (line ${line})`);
      if (n.type === 'MemberExpression' && (n.object.name === 'localStorage' || n.object.name === 'sessionStorage' || (n.object.name === 'document' && n.property.name === 'cookie'))) report.storage.push(`${n.object.name}.${n.property.name ?? ''} (line ${line})`);
      if (n.type === 'AssignmentExpression' && n.left.type === 'MemberExpression' && /^on[a-z]+$/.test(n.left.property.name ?? '') && n.left.property.name !== 'onload') {
        const sel = selectorOf(n.left.object, vars);
        const ev = (n.left.property.name as string).slice(2);
        report.interactions.push(add(classifyHandler(ev, text(n.right), pages.select(sel), pages), src, line, sel, ev, undefined, text(n.right)));
        inHandlers.push([n.start, n.end]);
      }
    });
    // Content built by script outside a recognised handler would be lost without a trace.
    walk.full(ast, (n: N) => {
      const inside = inHandlers.some(([a, b]) => n.start >= a && n.end <= b);
      if (inside) return;
      const dom = (n.type === 'AssignmentExpression' && n.left.type === 'MemberExpression' && ['innerHTML', 'outerHTML', 'textContent'].includes(n.left.property.name)) || (n.type === 'CallExpression' && n.callee.type === 'MemberExpression' && ['appendChild', 'insertAdjacentHTML', 'append', 'prepend'].includes(n.callee.property.name));
      if (dom) report.interactions.push(add('unknown', src, n.loc!.start.line, null, 'load', 'The script changes page content when it loads.'));
    });
    if (report.dynamicCode.length) report.interactions.push(add('unknown', src, 1, null, 'load', `Runs generated code: ${report.dynamicCode.join(', ')}`));
  }
  for (const e of pages.all) for (const a of Object.keys(e.attribs)) if (/^on[a-z]+$/.test(a)) {
    const src: ScriptSource = { file: 'inline attribute', code: '', lineOffset: 0, module: false };
    const id = add(classifyHandler(a.slice(2), e.attribs[a]!, [e], pages), src, (e as any).sourceCodeLocation?.startLine ?? 0, null, a.slice(2), `Inline ${a} handler on <${e.name}>`);
    triggers.set(id, [e]);
  }
  return { scripts, interactions, triggers };
}
