/** What every export to another platform shares: assets, styles, behaviors and safe HTML. Nothing here contacts a platform. */
import fs from 'node:fs/promises';
import path from 'node:path';
import * as csstree from 'css-tree';
import type { Finding, IntakeResult, Override, ProjectSettings } from '../contracts/types.ts';
import { copyFiles } from '../core/emit/theme.ts';
import { probeImages, processImages, type ImageRecord } from '../core/images/optimize.ts';
import { sanitizeSvg } from '../core/images/svg.ts';
import { mapSite, type Mapping } from '../core/mapping/map.ts';
import { attr, classesOf, descendants, elements, isTag, isText, outerHtml, plain, type ChildNode, type Element } from '../core/model/dom.ts';
import { loadSite, TOKEN_HOST, type Site, type SitePage } from '../core/model/site.ts';
import { extractTokens, type Tokens } from '../core/styles/tokens.ts';

export interface ExportInput { sourceDir: string; intake: IntakeResult; settings: ProjectSettings; overrides: Record<string, Override>; out: string; signal?: AbortSignal; /** Adds data-lf-node, so a test can compare elements with the source. */ marks?: boolean; /** Keeps the unpacked files next to the archive. */ keep?: boolean }
export interface ExportResult { platform: string; files: string[]; findings: Finding[] }
export interface Prepared { site: Site; mapping: Mapping; tokens: Tokens; images: ImageRecord[]; findings: Finding[]; css: { all: string; pages: Record<string, string> }; colors: { name: string; label: string; value: string }[]; js: string; attrs: Map<Element, Record<string, string>> }

export const esc = (s: string): string => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
export const gap = (code: string, message: string, fix: string, file?: string): Finding => ({ id: `${code}:${file ?? ''}:${message}`, severity: 'warning', code, message, fix, ...(file ? { file } : {}) });

/** Small replacements for the menu, accordion and tab scripts. The original scripts are never copied. */
const RUNTIME = `/* Menu, accordion and tab behavior. */
(function () {
  function panel(b) { return document.getElementById(b.getAttribute('aria-controls')); }
  function set(b, open) {
    var p = panel(b), names = (b.dataset.lfToggle || '').split(' ').filter(Boolean);
    b.setAttribute('aria-expanded', String(open));
    names.forEach(function (n) { (p || b.parentElement).classList.toggle(n, open); });
    if (p && b.dataset.lfBehavior === 'accordion') p.hidden = !open;
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-lf-behavior]'); if (!b) return;
    if (b.dataset.lfBehavior === 'tabs') { choose(b); return; }
    set(b, b.getAttribute('aria-expanded') !== 'true');
  });
  function choose(b) {
    var list = b.closest('[role="tablist"]') || b.parentElement;
    list.querySelectorAll('[role="tab"]').forEach(function (t) {
      var on = t === b, p = panel(t); t.setAttribute('aria-selected', String(on)); t.tabIndex = on ? 0 : -1; if (p) p.hidden = !on;
      (t.dataset.lfToggle || '').split(' ').filter(Boolean).forEach(function (n) { t.classList.toggle(n, on); });
    });
  }
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') document.querySelectorAll('[data-lf-behavior="nav-toggle"][aria-expanded="true"]').forEach(function (b) { set(b, false); b.focus(); });
    var t = e.target.closest('[role="tab"][data-lf-behavior]'); if (!t || !/^Arrow(Left|Right)$/.test(e.key)) return;
    var all = Array.from((t.closest('[role="tablist"]') || t.parentElement).querySelectorAll('[role="tab"]')); var next = all[(all.indexOf(t) + (e.key === 'ArrowRight' ? 1 : -1) + all.length) % all.length]; choose(next); next.focus();
  });
})();
`;

/** Loads the import once more and writes its images, fonts and downloads into one flat folder. */
export async function prepare(o: ExportInput, assetDir: string): Promise<Prepared> {
  const site = loadSite(o.sourceDir, o.intake.files, o.settings); await probeImages(site);
  const mapping = mapSite(site, o.overrides); const tokens = extractTokens(site, mapping, o.settings.palette); const findings: Finding[] = [];
  const work = `${assetDir}.part`; await fs.rm(work, { recursive: true, force: true }); await fs.mkdir(work, { recursive: true }); await fs.mkdir(assetDir, { recursive: true });
  await copyFiles(site, work);
  const done = await processImages(site, path.join(work, 'assets/images'), { quality: o.settings.imageQuality, lossless: o.settings.lossless, maxWidth: 2560, ...(o.signal ? { signal: o.signal } : {}) });
  findings.push(...done.findings);
  // Other platforms keep assets in one folder without subfolders.
  const names = new Set<string>();
  for (const a of site.assets.values()) if (a.output) {
    const from = path.join(work, ...a.output.split('/')); let n = path.posix.basename(a.output); for (let i = 2; names.has(n); i++) n = path.posix.basename(a.output).replace(/(\.\w+)$/, `-${i}$1`);
    names.add(n); await fs.rename(from, path.join(assetDir, n)); a.output = n;
  }
  await fs.rm(work, { recursive: true, force: true });

  const local = (css: string): string => css.replace(new RegExp(`${TOKEN_HOST.replace(/[.]/g, '\\.')}/media/([a-f0-9]+)`, 'g'), (_m, k: string) => site.assets.get(k)?.output ?? '');
  const css = { all: '', pages: {} as Record<string, string> };
  for (const s of site.sheets) {
    const own = tokens.repaint ? tokens.repaint(s.css) : s.css; const text = local(s.media && s.media !== 'all' ? `@media ${s.media}{${own}}` : own);
    if (!s.scope) css.all += `${text}\n`; else for (const p of site.pages) if (s.scope.includes(`|${p.key}|`)) css.pages[p.key] = `${css.pages[p.key] ?? ''}${text}\n`;
  }
  const colors: Prepared['colors'] = [];
  csstree.walk(csstree.parse(css.all), { visit: 'Rule', enter(r) { if (r.prelude.type !== 'SelectorList' || csstree.generate(r.prelude) !== ':root' || this.atrule) return; r.block.children.forEach((d) => { if (d.type !== 'Declaration' || !d.property.startsWith('--')) return; const v = csstree.generate(d.value).trim(); if (/^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test(v)) colors.push({ name: d.property, label: d.property.slice(2).replace(/[-_]+/g, ' ').replace(/^./, (c) => c.toUpperCase()), value: v.length === 4 ? `#${[...v.slice(1)].map((c) => c + c).join('')}` : v }); }); } });

  const attrs = new Map<Element, Record<string, string>>(); let used = false;
  for (const i of site.behavior.interactions) {
    if (!['nav-toggle', 'accordion', 'tabs'].includes(i.kind)) { if (i.kind !== 'form-submit' && i.kind !== 'details') findings.push(gap('behavior_unresolved', `${i.note ?? `A ${i.event} handler on ${i.selector ?? 'an unknown element'}`} is not part of this export`, 'Add the feature with an app or section on the platform.', i.file)); continue; }
    for (const e of site.behavior.triggers.get(i.id) ?? []) { used = true; attrs.set(e, { 'data-lf-behavior': i.kind, ...(i.states?.length ? { 'data-lf-toggle': i.states.join(' ') } : {}) }); }
  }
  if (o.marks) for (const [e, id] of mapping.nodeIds) attrs.set(e, { ...attrs.get(e), 'data-lf-node': id });
  return { site, mapping, tokens, images: done.records, findings, css, colors, js: used ? RUNTIME : '', attrs };
}

const DROP = new Set(['script', 'style', 'template', 'noscript', 'link', 'meta', 'base', 'object', 'embed', 'applet', 'frame', 'frameset']);
export const isDropped = (n: ChildNode): boolean => !isText(n) && (!isTag(n) || DROP.has(n.name));
/** Attributes that are safe to copy. Handlers, sources and links are written separately. */
export function safeAttrs(p: Prepared, e: Element): [string, string][] {
  return [...Object.entries(e.attribs).filter(([k, v]) => !/^on|^(src|srcset|sizes|href|action|method|poster|srcdoc|formaction|xmlns:.*|xlink:.*)$/i.test(k) && /^[a-z][\w:-]*$/i.test(k) && !/javascript:/i.test(v)), ...Object.entries(p.attrs.get(e) ?? {})];
}
/** Inline SVG without anything active. */
export const cleanSvg = (e: Element): string => sanitizeSvg(outerHtml(e)).svg;

const plainOrMedia = (e: Element): boolean => Boolean(plain(e)) || [...descendants({ children: [e] })].some((x) => ['img', 'video', 'iframe', 'svg', 'hr'].includes(x.name));
export interface Section { page: SitePage; element: Element; label: string }
/** The parts of a page between its header and footer. */
export function sectionsOf(p: Prepared, page: SitePage): { main: Element | null; list: Section[] } {
  const top = elements(page.body).filter((e) => !isDropped(e) && !isPart(e)); const main = top.find((e) => e.name === 'main') ?? null;
  const list = top.flatMap((e) => (e === main ? elements(e).filter((x) => !isDropped(x)) : [e])).filter((e) => p.mapping.nodeIds.has(e) || plainOrMedia(e));
  return { main, list: list.map((element) => ({ page, element, label: labelOf(element) })) };
}
export const isPart = (e: Element): boolean => ['header', 'footer'].includes(e.name) || ['banner', 'contentinfo'].includes(attr(e, 'role') ?? '');
export const partOf = (page: SitePage, which: 'header' | 'footer'): Element | null => elements(page.body).find((e) => e.name === which || attr(e, 'role') === (which === 'header' ? 'banner' : 'contentinfo')) ?? null;
export function labelOf(e: Element): string { const h = [...descendants({ children: [e] })].find((x) => /^h[1-6]$/.test(x.name)); return (h ? plain(h) : (attr(e, 'aria-label') ?? classesOf(e)[0] ?? 'Section').replace(/[-_]+/g, ' ').replace(/^./, (c) => c.toUpperCase())).slice(0, 60) || 'Section'; }
/** Resolves a link to a page key, a file, or an address. */
export function target(p: Prepared, page: SitePage, raw: string): { page?: SitePage; hash: string; query: string; file?: string; url?: string } {
  const { token, resolved } = p.site.link(raw, page.file); const m = /^https:\/\/liteforge\.invalid\/(page|media)\/([a-z0-9-]+)(\?[^#]*)?(?:#(.*))?$/.exec(token);
  if (!m) return { hash: '', query: '', url: token };
  void resolved;
  return m[1] === 'page' ? { page: p.site.page(m[2]!), hash: m[4] ?? '', query: m[3] ?? '' } : { file: p.site.assets.get(m[2]!)?.output ?? '', hash: '', query: '' };
}
export const csv = (rows: string[][]): string => `${rows.map((r) => r.map((c) => (/[",\r\n]/.test(c) ? `"${c.replace(/"/g, '""')}"` : c)).join(',')).join('\r\n')}\r\n`;
