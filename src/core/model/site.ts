/** Loads verified source files into one in-memory site: documents, styles, routes, assets and behaviour. */
import path from 'node:path';
import * as csstree from 'css-tree';
import type { AssetRef, Finding, PageMeta, ProjectSettings, SourceFile } from '../../contracts/types.ts';
import { addressKey, collect, readRemoteMap, REMOTE_MAP, RemoteImages, shownAddress, useCopies, useCopiesInCss, type RemoteImage } from '../assets/remote.ts';
import { matchFile, resolveUrl, webAddress, type Resolved } from '../assets/urls.ts';
import { inventory, type BehaviorResult, type ScriptSource } from '../behavior/inventory.ts';
import { readSource, sha256 } from '../intake/intake.ts';
import { decodeText } from '../intake/sniff.ts';
import { breakpoints, Cascade, parseInline, Stylesheet, type SheetSource } from '../styles/css.ts';
import { routeContact, type Contact } from './contact.ts';
import { addStyle, attr, descendants, find, parseHtml, plain, squash, textOf, type Document, type Element } from './dom.ts';

export const TOKEN_HOST = 'https://liteforge.invalid';
/** Classes that carry an inline background. They do not count towards the identity of an element. */
export const INLINE_BACKGROUND = 'lf-bg-';

export interface SitePage { key: string; file: string; slug: string; parent: string | null; route: string; title: string; isHome: boolean; type: 'page' | 'post' | 'skip'; doc: Document; body: Element; meta: PageMeta }
export interface Site {
  dir: string; files: SourceFile[]; pages: SitePage[]; sheet: Stylesheet; sheets: SheetSource[]; breakpoints: number[]; behavior: BehaviorResult; assets: Map<string, AssetRef>; findings: Finding[]; redirects: { from: string; to: string }[]; favicon: string | null;
  /** Natural sizes by file, filled before mapping. Files that turn out to be used take theirs from here. */
  sizes: Map<string, { width: number; height: number }>;
  /** Pictures on other sites, with the local copy where there is one. */
  remote: RemoteImage[];
  /** Null when phone numbers and email addresses stay visible. */
  contact: Contact | null;
  /** CSS text of a source file with addresses of copied pictures replaced. */
  localCss(css: string, owner: string): string;
  cascade(page: SitePage, width: number): Cascade;
  link(raw: string, owner: string): { token: string; resolved: Resolved };
  asset(raw: string, owner: string, via: string, line?: number): AssetRef | null;
  /** Finds a file without counting it as used. */
  locate(raw: string, owner: string): AssetRef | null;
  page(key: string): SitePage;
  /** Puts files and findings back as they were on the first call, so the same site can be mapped again. */
  rewind(): void;
}

const slugify = (s: string): string => s.toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'page';

export function loadSite(dir: string, files: SourceFile[], settings: Pick<ProjectSettings, 'basePath' | 'homepage' | 'pages'> & Partial<Pick<ProjectSettings, 'hideContact'>>): Site {
  const findings: Finding[] = [];
  const fileSet = new Set(files.map((f) => f.path));
  const lower = new Map(files.map((f) => [f.path.toLowerCase(), f.path]));
  const byPath = new Map(files.map((f) => [f.path, f]));
  const assets = new Map<string, AssetRef>();
  const sizes: Site['sizes'] = new Map();
  const htmlFiles = files.filter((f) => f.kind === 'html').sort((a, b) => a.path.split('/').length - b.path.split('/').length || a.path.localeCompare(b.path));
  const home = settings.homepage ?? htmlFiles.find((f) => /^(.*\/)?index\.html?$/i.test(f.path))?.path ?? htmlFiles[0]!.path;
  const rootDir = settings.basePath ?? (path.posix.dirname(home) === '.' ? '' : path.posix.dirname(home));

  const docs = new Map<string, Document>();
  const origins = new Map<string, number>();
  for (const f of htmlFiles) {
    const doc = parseHtml(decodeText(readSource(dir, f.path)).text);
    docs.set(f.path, doc);
    const canon = find(doc, (e) => e.name === 'link' && attr(e, 'rel') === 'canonical');
    try { const o = canon && new URL(attr(canon, 'href') ?? '').origin; if (o) origins.set(o, (origins.get(o) ?? 0) + 1); } catch { /* relative canonical */ }
  }
  // Before titles and descriptions are read, because they can hold a number too.
  const contact = settings.hideContact === false ? null : routeContact(docs, (f) => settings.pages[f]?.type === 'skip', findings);
  const origin = [...origins].sort((a, b) => b[1] - a[1])[0]?.[0] ?? null;

  const pages: SitePage[] = [];
  for (const f of htmlFiles) {
    const doc = docs.get(f.path)!;
    const o = settings.pages[f.path] ?? {};
    const rel = rootDir && f.path.startsWith(`${rootDir}/`) ? f.path.slice(rootDir.length + 1) : f.path;
    const segs = rel.replace(/\.x?html?$/i, '').split('/');
    if (segs.at(-1)!.toLowerCase() === 'index') segs.pop();
    const isHome = f.path === home;
    const body = find(doc, (e) => e.name === 'body')!;
    const metaTag = (n: string): string | undefined => { const e = find(doc, (x) => x.name === 'meta' && (attr(x, 'name') ?? attr(x, 'property'))?.toLowerCase() === n); return e ? attr(e, 'content') : undefined; };
    const titleEl = find(doc, (e) => e.name === 'title');
    const h1 = find(doc, (e) => e.name === 'h1');
    const docTitle = titleEl ? plain(titleEl) : '';
    const lang = attr(find(doc, (e) => e.name === 'html')!, 'lang');
    const canonical = (() => { const e = find(doc, (x) => x.name === 'link' && attr(x, 'rel') === 'canonical'); return e ? attr(e, 'href') : undefined; })();
    const meta: PageMeta = {
      title: docTitle, social: {}, ...(metaTag('description') ? { description: metaTag('description')! } : {}), ...(metaTag('robots') ? { robots: metaTag('robots')! } : {}), ...(lang ? { lang } : {}), ...(canonical ? { canonical } : {}),
    };
    for (const [k, n] of [['title', 'og:title'], ['description', 'og:description'], ['image', 'og:image']] as const) { const v = metaTag(n); if (v) meta.social[k] = v; }
    const short = docTitle.split(/\s+[|\u2013\u2014-]\s+/)[0]!;
    pages.push({ key: isHome ? 'home' : slugify(segs.join('-') || 'index'), file: f.path, slug: o.slug ?? (isHome ? 'home' : slugify(segs.at(-1) ?? 'index')), parent: o.parent ?? null, route: '', title: o.title ?? (isHome ? 'Home' : (short || (h1 ? plain(h1) : segs.at(-1) ?? f.path))), isHome, type: o.type ?? 'page', doc, body, meta });
    if (!lang) findings.push({ id: `lang:${f.path}`, severity: 'warning', code: 'lang_missing', file: f.path, message: 'The page does not declare a language', fix: 'Set the site language in Import.' });
  }
  pages.sort((a, b) => Number(b.isHome) - Number(a.isHome));
  const keys = new Map<string, number>();
  for (const p of pages) { const n = keys.get(p.key) ?? 0; keys.set(p.key, n + 1); if (n) p.key += `-${n + 1}`; }
  // A page belongs to the index page of the nearest folder above it that has one.
  for (const p of pages) {
    if (p.isHome || p.parent !== null) continue;
    const d = path.posix.dirname(p.file);
    for (let up = /\/index\.x?html?$/i.test(p.file) ? path.posix.dirname(d) : d; up !== '.' && up !== rootDir; up = path.posix.dirname(up)) {
      const owner = pages.find((q) => q !== p && !q.isHome && path.posix.dirname(q.file) === up && /(^|\/)index\.x?html?$/i.test(q.file));
      if (owner) { p.parent = owner.key; break; }
    }
  }
  const routeOf = (p: SitePage, d = 0): string => (p.isHome ? '/' : `${p.parent && d < 8 ? routeOf(pages.find((q) => q.key === p.parent)!, d + 1) : '/'}${p.slug}/`);
  for (const p of pages) p.route = routeOf(p);
  const redirects = pages.flatMap((p) => { const from = `/${rootDir && p.file.startsWith(`${rootDir}/`) ? p.file.slice(rootDir.length + 1) : p.file}`; return from === p.route || p.type === 'skip' ? [] : [{ from, to: p.route }]; });

  const byFile = new Map(pages.map((p) => [p.file, p]));
  const register = (file: string, via: string, owner: string, line?: number): AssetRef => {
    const f = byPath.get(file)!;
    const key = f.sha256.slice(0, 12);
    let a = assets.get(key);
    if (!a) { a = { key, path: file, kind: f.kind, sha256: f.sha256, bytes: f.bytes, ...sizes.get(file), consumers: [] }; assets.set(key, a); }
    if (!a.consumers.some((c) => c.file === owner && c.line === line && c.via === via)) a.consumers.push({ file: owner, ...(line ? { line } : {}), via });
    return a;
  };
  /** The web address in a reference, unless a file of the project answers it. */
  const away = (raw: string, owner: string): URL | null => {
    const u = webAddress(raw); if (!u) return null;
    const r = resolveUrl(raw, owner, rootDir || null, origin); return r.type === 'local' && matchFile(r.path, fileSet, lower) ? null : u;
  };
  const remote = new RemoteImages(fileSet.has(REMOTE_MAP) ? readRemoteMap(readSource(dir, REMOTE_MAP).toString('utf8'), fileSet) : {});
  const told = new Set<string>();
  const missing = (raw: string, wanted: string, owner: string, via: string, line?: number): void => {
    const id = `missing:${raw}:${owner}`;
    if (told.has(id)) return; told.add(id);
    findings.push({ id, severity: 'error', code: 'asset_missing', url: wanted, file: owner, ...(line ? { line } : {}), message: `${via} refers to a file that was not imported: ${raw.slice(0, 120)}`, fix: 'Add the missing file in Import, or remove the reference.' });
  };
  const asset = (raw: string, owner: string, via: string, line?: number): AssetRef | null => {
    const web = away(raw, owner); const copy = web && remote.copy(web);
    if (copy) return register(copy.file, via, owner, line);
    const r = resolveUrl(raw, owner, rootDir || null, origin);
    if (r.type === 'external') { const id = `remote:${addressKey(web ?? r.url)}`; if (!told.has(id)) findings.push({ id, severity: 'error', code: 'asset_remote', file: owner, ...(line ? { line } : {}), message: `A ${web && remote.has(web) ? 'picture' : 'file'} on another site is not in the project: ${shownAddress(web ?? new URL(r.url))}`, fix: web && remote.has(web) ? 'Download it in Inspect, under Pictures on other sites, or remove it from the page.' : 'Download it yourself and add it in Import, or remove the reference.' }); told.add(id); return null; }
    if (r.type !== 'local') return null;
    const m = matchFile(r.path, fileSet, lower);
    if (!m) { missing(raw, r.path, owner, via, line); return null; }
    if (m.caseMismatch) findings.push({ id: `case:${raw}:${owner}`, severity: 'warning', code: 'case_mismatch', file: owner, message: `${raw} differs from the real file name in letter case`, fix: 'Corrected in the output.' });
    return register(m.file, via, owner, line);
  };
  const link = (raw: string, owner: string): { token: string; resolved: Resolved } => {
    const r = resolveUrl(raw, owner, rootDir || null, origin);
    if (r.type !== 'local') return { token: r.type === 'unsafe' ? '' : r.type === 'anchor' ? `#${r.hash}` : r.type === 'external' || r.type === 'scheme' ? r.url : '', resolved: r };
    const m = matchFile(r.path, fileSet, lower);
    if (!m) { missing(raw, r.path, owner, 'A link'); return { token: '', resolved: r }; }
    const p = byFile.get(m.file);
    if (p) return { token: `${TOKEN_HOST}/page/${p.key}${r.query}${r.hash ? `#${r.hash}` : ''}`, resolved: r };
    return { token: `${TOKEN_HOST}/media/${register(m.file, 'link', owner).key}`, resolved: r };
  };

  // Stylesheets: resolve imports in place and rewrite url() to asset tokens.
  const sheets = new Map<string, { css: string; media: string; pages: string[]; file: string; line: number }>();
  const loadCss = (file: string, css: string, stack: string[]): string => {
    const ast = csstree.parse(css, { parseCustomProperty: false, onParseError: () => {} });
    csstree.walk(ast, (n, item, list) => {
      if (n.type === 'Atrule' && n.name === 'import' && n.prelude && list && item) {
        let url = ''; let rest = '';
        csstree.walk(n.prelude, (x) => { if (!url && (x.type === 'String' || x.type === 'Url')) url = x.value; });
        rest = csstree.generate(n.prelude).replace(/^(url\([^)]*\)|"[^"]*"|'[^']*')\s*/, '');
        const a = asset(url, file, '@import');
        if (a && !stack.includes(a.path)) { const inner = loadCss(a.path, decodeText(readSource(dir, a.path)).text, [...stack, a.path]); list.replace(item, list.createItem(csstree.parse(rest ? `@media ${rest}{${inner}}` : `${inner}`, { context: 'stylesheet' }))); }
        else list.remove(item);
      }
    });
    csstree.walk(ast, function (n) { if (n.type === 'Url') { const v = n.value; const web = this.atrule?.name.toLowerCase() === 'font-face' ? null : away(v, file); if (web) remote.add([{ url: web, score: 1 }], { file, line: null, via: 'Background' }); if (/^(data:image\/(png|jpe?g|gif|webp|svg\+xml)|#)/i.test(v) || v.startsWith(TOKEN_HOST)) return; const a = asset(v, file, 'url()', n.loc?.start.line); n.value = a ? `${TOKEN_HOST}/media/${a.key}` : ''; } });
    return csstree.generate(ast);
  };
  // Blocks have no place for a style attribute, so inline background pictures become rules with a class.
  for (const p of pages) {
    if (p.type === 'skip') continue;
    collect(p.doc, p.file, away, remote); let css = '';
    for (const e of descendants(p.body)) {
      const style = attr(e, 'style'); if (!style || !/url\(/i.test(style)) continue;
      const all = parseInline(style); const look = all.filter((d) => d.prop.startsWith('background')); if (!look.some((d) => /url\(/i.test(d.value))) continue;
      const text = (l: typeof all): string => l.map((d) => `${d.prop}:${d.value}${d.important ? '!important' : ''}`).join(';'); const name = `${INLINE_BACKGROUND}${sha256(text(look)).slice(0, 8)}`;
      const rule = `.${name}.${name}.${name}{${text(look)}}\n`; if (!css.includes(rule)) css += rule;
      e.attribs.class = `${attr(e, 'class') ?? ''} ${name}`.trim(); const rest = text(all.filter((d) => !look.includes(d))); if (rest) e.attribs.style = rest; else delete e.attribs.style;
    }
    if (css) addStyle(p.doc, css);
  }
  const scripts: ScriptSource[] = [];
  const seenScripts = new Set<string>();
  let favicon: string | null = null;
  for (const p of pages) {
    if (p.type === 'skip') continue;
    for (const e of descendants(p.doc)) {
      const line = (e as any).sourceCodeLocation?.startLine as number | undefined;
      if (e.name === 'link') {
        const rel = (attr(e, 'rel') ?? '').toLowerCase().split(/\s+/);
        const href = attr(e, 'href') ?? '';
        if (rel.includes('stylesheet') && !rel.includes('alternate')) {
          const a = asset(href, p.file, 'stylesheet', line);
          if (a) { const k = `${a.path}|${attr(e, 'media') ?? ''}`; const s = sheets.get(k); if (s) s.pages.push(p.key); else sheets.set(k, { css: loadCss(a.path, decodeText(readSource(dir, a.path)).text, [a.path]), media: attr(e, 'media') ?? '', pages: [p.key], file: a.path, line: 0 }); }
        } else if (rel.some((r) => r === 'icon' || r === 'apple-touch-icon') && !favicon) favicon = asset(href, p.file, 'favicon', line)?.key ?? null;
      } else if (e.name === 'style') {
        const css = textOf({ children: e.children });
        const raw = (e.children[0] as unknown as { data?: string } | undefined)?.data ?? css;
        const k = `inline:${sha256(raw)}`;
        const s = sheets.get(k);
        if (s) s.pages.push(p.key); else sheets.set(k, { css: loadCss(p.file, raw, [p.file]), media: attr(e, 'media') ?? '', pages: [p.key], file: p.file, line: line ?? 0 });
        if (e.children[0]) (e.children[0] as unknown as { data: string }).data = useCopiesInCss(raw, p.file, away, remote);
      } else if (e.name === 'script') {
        const type = (attr(e, 'type') ?? '').toLowerCase();
        if (type && !/javascript|module|babel/.test(type)) continue;
        const src = attr(e, 'src');
        if (src) { const a = asset(src, p.file, 'script', line); if (a && !seenScripts.has(a.path)) { seenScripts.add(a.path); scripts.push({ file: a.path, code: decodeText(readSource(dir, a.path)).text, lineOffset: 0, module: type === 'module' }); } }
        else { const code = (e.children[0] as unknown as { data?: string } | undefined)?.data ?? ''; const h = sha256(code); if (squash(code) && !seenScripts.has(h)) { seenScripts.add(h); scripts.push({ file: p.file, code, lineOffset: (line ?? 1) - 1, module: type === 'module' }); } }
      }
    }
    if (p.meta.social.image) { const a = asset(p.meta.social.image, p.file, 'social image'); if (a) p.meta.social.image = `${TOKEN_HOST}/media/${a.key}`; else delete p.meta.social.image; }
    useCopies(p.doc, p.file, away, remote);
  }
  const active = pages.filter((p) => p.type !== 'skip');
  const sources: SheetSource[] = [...sheets.values()].map((s) => ({ file: s.file, css: s.css, media: s.media, scope: new Set(s.pages).size === active.length ? null : `|${[...new Set(s.pages)].join('|')}|`, lineOffset: s.line }));
  const sheet = new Stylesheet(sources);
  for (const x of sheet.problems) findings.push({ id: `css:${x.file}:${x.line}:${x.message}`, severity: 'warning', code: 'css_problem', file: x.file, line: x.line, message: x.message });
  const cascades = new Map<string, Cascade>();
  let first: { assets: AssetRef[]; findings: number; told: string[] } | null = null;
  const copyOf = (a: AssetRef): AssetRef => ({ ...a, consumers: [...a.consumers] });
  return {
    dir, files, pages: active, sheet, sheets: sources, breakpoints: breakpoints(sheet), behavior: inventory(scripts, active.map((p) => p.doc)), assets, findings, redirects, favicon, sizes, remote: remote.list(), contact,
    localCss: (css, owner) => useCopiesInCss(css, owner, away, remote),
    cascade(p, width) { const k = `${p.key}:${width}`; let c = cascades.get(k); if (!c) { c = new Cascade(sheet, width, p.key); cascades.set(k, c); } return c; },
    link, asset,
    locate(raw, owner) { const web = away(raw, owner); const r = resolveUrl(raw, owner, rootDir || null, origin); const file = (web && remote.copy(web)?.file) ?? (r.type === 'local' ? matchFile(r.path, fileSet, lower)?.file : null); return file ? assets.get(byPath.get(file)!.sha256.slice(0, 12)) ?? null : null; },
    page(key) { const p = pages.find((x) => x.key === key); if (!p) throw new Error(`Unknown page ${key}`); return p; },
    rewind() {
      if (!first) { first = { assets: [...assets.values()].map(copyOf), findings: findings.length, told: [...told] }; return; }
      assets.clear(); for (const a of first.assets) assets.set(a.key, copyOf(a));
      findings.length = first.findings; told.clear(); for (const id of first.told) told.add(id);
    },
  };
}
