/**
 * Import kits for Squarespace and Wix. Neither platform accepts a finished theme from outside, so a kit holds what each one
 * can import, plus a page-by-page sheet for rebuilding the design in its editor.
 */
import fs from 'node:fs/promises';
import path from 'node:path';
import sharp from 'sharp';
import type { Tokens } from '../core/styles/tokens.ts';
import { attr, byTag, descendants, elements, isInlineOnly, isTag, isText, plain, type ChildNode, type Element } from '../core/model/dom.ts';
import { inlineHtml } from '../core/model/inline.ts';
import type { SitePage } from '../core/model/site.ts';
import { zipDir } from '../release/package.ts';
import { launchBrowser } from '../verify/browser.ts';
import { serveSource } from '../verify/source-server.ts';
import { csv, esc, gap, isDropped, partOf, prepare, sectionsOf, target, type ExportInput, type ExportResult, type Prepared } from './common.ts';

export type KitPlatform = 'squarespace' | 'wix';
export interface KitInput extends ExportInput { /** Public address of the current site. Squarespace fetches pictures from it. */ siteUrl?: string | null; /** False leaves out the screenshots. */ screens?: boolean }

type Item = { kind: 'heading'; level: number; html: string; text: string } | { kind: 'text'; html: string; text: string } | { kind: 'list'; ordered: boolean; items: string[] } | { kind: 'image'; file: string; source: string; alt: string } | { kind: 'button'; label: string; to: string } | { kind: 'quote'; html: string; text: string } | { kind: 'table'; rows: string[][] } | { kind: 'video'; url: string } | { kind: 'form'; fields: { label: string; type: string; required: boolean }[]; success: string } | { kind: 'question'; title: string; text: string };

const NAME: Record<KitPlatform, string> = { squarespace: 'Squarespace', wix: 'Wix' };

/** Page addresses on the platform. Both use one level of short addresses. */
function slugs(p: Prepared): Map<string, string> {
  const out = new Map<string, string>(); const used = new Set<string>();
  for (const x of p.site.pages) { let s = x.isHome ? '' : x.slug; if (used.has(s)) s = x.route.split('/').filter(Boolean).join('-'); used.add(s); out.set(x.key, `/${s}`); }
  return out;
}

/** Reads a section as plain content in reading order. Layout is left to the platform's editor. */
function read(p: Prepared, page: SitePage, at: Map<string, string>, root: Element, skip: Set<string>): Item[] {
  const out: Item[] = [];
  const to = (raw: string): string => { const t = target(p, page, raw); return t.file ? `images/${t.file}` : t.url ?? `${at.get(t.page!.key)!}${t.query}${t.hash ? `#${t.hash}` : ''}`; };
  const html = (e: Element): string => inlineHtml((e.children as ChildNode[]).filter((c) => !isDropped(c)), { href: to, src: () => null });
  const picture = (e: Element): void => { const a = p.site.asset(attr(e, 'src') ?? '', page.file, 'img'); if (a?.output) out.push({ kind: 'image', file: a.output, source: a.path, alt: attr(e, 'alt') ?? '' }); };
  const visit = (e: Element): void => {
    const id = p.mapping.nodeIds.get(e); if (isDropped(e) || (id && skip.has(id))) return; const t = e.name; const text = plain(e);
    const opens = p.attrs.get(e)?.['data-lf-behavior']; if (opens === 'nav-toggle') return;
    if (opens === 'accordion' || opens === 'tabs') { const panel = attr(e, 'aria-controls'); const body = panel ? [...descendants(page.body)].find((x) => attr(x, 'id') === panel) : null; out.push({ kind: 'question', title: text, text: body ? plain(body) : '' }); if (body) done.add(body); return; }
    if (done.has(e)) return;
    if (/^h[1-6]$/.test(t)) { if (byTag(e, 'button').length) { elements(e).forEach(visit); return; } if (text) out.push({ kind: 'heading', level: Number(t[1]), html: html(e), text }); return; }
    if (t === 'img') { picture(e); return; }
    if (t === 'ul' || t === 'ol') { const items = elements(e).filter((x) => x.name === 'li'); if (items.every(isInlineOnly) && !byTag(e, 'img').length) out.push({ kind: 'list', ordered: t === 'ol', items: items.map(html) }); else items.forEach((x) => elements(x).forEach(visit)); return; }
    if (t === 'blockquote') { if (text) out.push({ kind: 'quote', html: esc(text), text }); return; }
    if (t === 'table') { out.push({ kind: 'table', rows: byTag(e, 'tr').map((r) => elements(r).map((c) => plain(c))) }); return; }
    if (t === 'iframe') { const y = /youtube(?:-nocookie)?\.com\/embed\/([\w-]+)|player\.vimeo\.com\/video\/(\d+)/.exec(attr(e, 'src') ?? ''); if (y) out.push({ kind: 'video', url: y[1] ? `https://www.youtube.com/watch?v=${y[1]}` : `https://vimeo.com/${y[2]}` }); else p.findings.push(gap('embed', 'A frame from another site was left out', `Add it with an embed element in ${page.title}.`, page.file)); return; }
    if (t === 'form') { out.push({ kind: 'form', success: attr(e, 'data-success') ?? 'Thank you. Your message has been sent.', fields: [...descendants(e)].filter((f) => ['input', 'textarea', 'select'].includes(f.name) && !/^(submit|hidden|button|reset)$/.test(attr(f, 'type') ?? '')).map((f) => { const l = byTag(e, 'label').find((x) => attr(x, 'for') === attr(f, 'id') || [...descendants(x)].includes(f)); return { label: l ? plain(l) : (attr(f, 'name') ?? 'Field'), type: f.name === 'select' ? `choice of ${byTag(f, 'option').map((o) => plain(o)).join(', ')}` : f.name === 'textarea' ? 'long text' : (attr(f, 'type') ?? 'text'), required: attr(f, 'required') !== undefined }; }) }); return; }
    if (t === 'a' && text && !byTag(e, 'img').length && isInlineOnly(e)) { out.push({ kind: 'button', label: text, to: to(attr(e, 'href') ?? '') }); return; }
    if (['canvas', 'object', 'embed', 'svg'].includes(t)) return;
    const links = elements(e).filter((x) => x.name === 'a');
    // A paragraph that holds nothing but links is a row of buttons.
    if (text && isInlineOnly(e) && !byTag(e, 'img').length && !(links.length && squashOf(links) === text.replace(/\s+/g, ''))) { out.push({ kind: 'text', html: html(e), text }); return; }
    for (const c of e.children as ChildNode[]) if (isTag(c)) visit(c); else if (isText(c) && c.data.trim()) out.push({ kind: 'text', html: esc(c.data.trim()), text: c.data.trim() });
  };
  const done = new Set<Element>(); visit(root); return out;
}
const squashOf = (l: Element[]): string => l.map((x) => plain(x)).join('').replace(/\s+/g, '');

interface Sheet { page: SitePage; slug: string; sections: { label: string; items: Item[] }[] }

export async function exportKit(o: KitInput, platform: KitPlatform): Promise<ExportResult> {
  const kit = path.join(o.out, 'kit'); await fs.rm(o.out, { recursive: true, force: true }); const p = await prepare(o, path.join(kit, 'files')); const at = slugs(p); const skip = new Set(Object.entries(o.overrides).filter(([, v]) => v.block === 'skip').map(([k]) => k));
  const sheets: Sheet[] = p.site.pages.map((page) => ({ page, slug: at.get(page.key)!, sections: sectionsOf(p, page).list.map((s) => ({ label: s.label, items: read(p, page, at, s.element, skip) })).filter((s) => s.items.length) }));
  const lead = p.mapping.parts.map((x) => { const page = p.site.page(x.pages[0]!); const e = partOf(page, x.slug); return { slug: x.slug, items: e ? read(p, page, at, e, skip) : [] }; });
  // Neither platform takes stylesheets, scripts or font files with an import, so only pictures, downloads and fonts are kept, in named folders.
  const kinds: Record<string, string> = { image: 'images', svg: 'images', font: 'fonts', document: 'downloads', video: 'media', audio: 'media' };
  for (const a of p.site.assets.values()) if (a.output) { const d = kinds[a.kind]; const from = path.join(kit, 'files', a.output); if (!d) { await fs.rm(from, { force: true }); continue; } await fs.mkdir(path.join(kit, d), { recursive: true }); await fs.rename(from, path.join(kit, d, a.output)); }
  await fs.rm(path.join(kit, 'files'), { recursive: true, force: true });

  const { tokens } = p; const shots = o.screens === false ? {} : await screenshots(p, path.join(kit, 'screens'), o.signal);
  const moved = p.site.redirects.map((r) => { const x = p.site.pages.find((y) => y.route === r.to); return [r.from, x ? at.get(x.key)! : r.to] as const; }).filter(([a, b]) => a !== b);
  let xml = false; let images = 0;
  if (platform === 'squarespace') {
    await fs.writeFile(path.join(kit, 'url-mappings.txt'), `${moved.filter(([a]) => !/[?&#]/.test(a)).map(([a, b]) => `${a} -> ${b} 301`).join('\n')}\n`);
    const made = wxr(o, sheets, p); images = made.images; xml = true; await fs.writeFile(path.join(kit, 'wordpress-import.xml'), made.xml);
    await fs.writeFile(path.join(kit, 'custom.css'), squarespaceCss(p, tokens));
  } else {
    // Wix reads at most 500 redirects from one file.
    for (let i = 0; i * 500 < moved.length; i++) await fs.writeFile(path.join(kit, `redirects${i ? `-${i + 1}` : ''}.csv`), csv([['Old URL', 'New URL'], ...moved.slice(i * 500, (i + 1) * 500).map((r) => [...r])]));
    for (const c of collections(p, at, skip)) { await fs.mkdir(path.join(kit, 'collections'), { recursive: true }); await fs.writeFile(path.join(kit, 'collections', `${c.name}.csv`), csv(c.rows)); }
    if (moved.length > 5000) p.findings.push(gap('too_many_redirects', `Wix allows 5,000 redirects and this site has ${moved.length}`, 'Import the most visited ones first.'));
  }
  await fs.writeFile(path.join(kit, 'content.html'), sheetHtml(o, platform, sheets, lead, tokens, shots));
  await fs.writeFile(path.join(kit, 'START-HERE.md'), startHere(o, platform, p, sheets, moved.length, xml, images));
  const name = `${o.settings.slug}-${platform}-kit.zip`; await zipDir(kit, path.join(o.out, name), `${o.settings.slug}-${platform}-kit`); if (!o.keep) await fs.rm(kit, { recursive: true, force: true });
  return { platform, files: o.keep ? [name, 'kit'] : [name], findings: p.findings };
}

/** Full-page pictures of the original, taken with scripts blocked. */
async function screenshots(p: Prepared, dir: string, signal?: AbortSignal): Promise<Record<string, string[]>> {
  await fs.mkdir(dir, { recursive: true }); const out: Record<string, string[]> = {}; const browser = await launchBrowser(); const server = await serveSource(p.site, p.mapping, p.tokens.repaint).catch(async (e) => { await browser.close(); throw e; });
  try {
    for (const page of p.site.pages) for (const width of [1440, 390]) {
      signal?.throwIfAborted(); const ctx = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: 'reduce', javaScriptEnabled: true }); const t = await ctx.newPage(); await t.goto(`${server.url}/${page.file.split('/').map(encodeURIComponent).join('/')}`);
      await t.evaluate(async () => { for (let y = 0; y < document.body.scrollHeight; y += innerHeight) { scrollTo(0, y); await new Promise((r) => { setTimeout(r, 30); }); } scrollTo(0, 0); await document.fonts.ready; });
      const name = `${page.key}-${width}.webp`; const shot = await t.screenshot({ fullPage: true }); const m = await sharp(shot).metadata(); await sharp(shot).resize({ height: Math.min(m.height ?? 16000, 16000), withoutEnlargement: true }).webp({ quality: 80 }).toFile(path.join(dir, name)); (out[page.key] ??= []).push(name); await ctx.close();
    }
  } finally { await browser.close(); await server.close(); }
  return out;
}

const itemHtml = (i: Item, image: (file: string) => string | null): string => {
  switch (i.kind) {
    case 'heading': return `<h${i.level}>${i.html}</h${i.level}>`;
    case 'text': return `<p>${i.html}</p>`;
    case 'list': return `<${i.ordered ? 'ol' : 'ul'}>${i.items.map((x) => `<li>${x}</li>`).join('')}</${i.ordered ? 'ol' : 'ul'}>`;
    case 'quote': return `<blockquote><p>${i.html}</p></blockquote>`;
    case 'image': { const u = image(i.file); return u ? `<img src="${esc(u)}" alt="${esc(i.alt)}" />` : ''; }
    case 'button': return `<p><a href="${esc(i.to)}">${esc(i.label)}</a></p>`;
    case 'table': return `<table>${i.rows.map((r) => `<tr>${r.map((c) => `<td>${esc(c)}</td>`).join('')}</tr>`).join('')}</table>`;
    case 'video': return `<p><a href="${esc(i.url)}">${esc(i.url)}</a></p>`;
    case 'question': return `<h3>${esc(i.title)}</h3><p>${esc(i.text)}</p>`;
    case 'form': return '';
  }
};

/** A WordPress export file, the one page format that Squarespace imports. */
function wxr(o: KitInput, sheets: Sheet[], p: Prepared): { xml: string; images: number } {
  const cdata = (s: string): string => `<![CDATA[${s.replace(/]]>/g, ']]]]><![CDATA[>').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g, '')}]]>`; const site = o.siteUrl ? o.siteUrl.replace(/\/+$/, '') : null; const link = site ?? 'https://example.com'; const items: string[] = []; const seen = new Map<string, number>(); let id = 0;
  const when = '2026-01-01 09:00:00'; const byFile = new Map([...p.site.assets.values()].map((a) => [a.output, a.path]));
  // Copies of pictures from other sites are not on the owner's own site, so those keep their first address.
  const away = new Map(p.site.remote.flatMap((x) => (x.file ? [[x.file, x.candidates[0]!] as const] : []))); const online = (src: string): string => away.get(src) ?? `${site}/${src.split('/').map(encodeURIComponent).join('/')}`;
  for (const s of sheets) {
    const page = ++id; const files: string[] = [];
    const body = s.sections.flatMap((x) => x.items).map((i) => itemHtml(i, (f) => { const src = byFile.get(f); if (!site || !src) return null; files.push(f); return online(src); })).filter(Boolean).join('\n');
    const item = (n: number, title: string, type: string, text: string, extra: string, name: string): string => `<item><title>${cdata(title)}</title><link>${esc(`${link}/${name}`)}</link><pubDate>Thu, 01 Jan 2026 09:00:00 +0000</pubDate><dc:creator>${cdata('owner')}</dc:creator><guid isPermaLink="false">${esc(`${link}/?p=${n}`)}</guid><description></description><content:encoded>${cdata(text)}</content:encoded><excerpt:encoded>${cdata('')}</excerpt:encoded><wp:post_id>${n}</wp:post_id><wp:post_date>${cdata(when)}</wp:post_date><wp:post_date_gmt>${cdata(when)}</wp:post_date_gmt><wp:comment_status>${cdata('closed')}</wp:comment_status><wp:ping_status>${cdata('closed')}</wp:ping_status><wp:post_name>${cdata(name)}</wp:post_name><wp:status>${cdata(type === 'attachment' ? 'inherit' : 'publish')}</wp:status><wp:post_parent>${type === 'attachment' ? page : 0}</wp:post_parent><wp:menu_order>${n}</wp:menu_order><wp:post_type>${cdata(type)}</wp:post_type><wp:post_password>${cdata('')}</wp:post_password><wp:is_sticky>0</wp:is_sticky>${extra}</item>`;
    items.push(item(page, s.page.title, 'page', body, '', s.slug.slice(1) || 'home'));
    for (const f of new Set(files)) if (!seen.has(f)) { seen.set(f, ++id); items.push(item(id, f, 'attachment', '', `<wp:attachment_url>${cdata(online(byFile.get(f)!))}</wp:attachment_url>`, f.replace(/\.\w+$/, ''))); }
  }
  return { images: seen.size, xml: `<?xml version="1.0" encoding="UTF-8" ?>\n<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wfw="http://wellformedweb.org/CommentAPI/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">\n<channel><title>${esc(o.settings.name)}</title><link>${esc(link)}</link><description></description><pubDate>Thu, 01 Jan 2026 09:00:00 +0000</pubDate><language>${esc(o.settings.language || 'en')}</language><wp:wxr_version>1.2</wp:wxr_version><wp:base_site_url>${esc(link)}</wp:base_site_url><wp:base_blog_url>${esc(link)}</wp:base_blog_url><wp:author><wp:author_id>1</wp:author_id><wp:author_login>${cdata('owner')}</wp:author_login><wp:author_email>${cdata('owner@example.com')}</wp:author_email><wp:author_display_name>${cdata('Owner')}</wp:author_display_name></wp:author><generator>https://wordpress.org/?v=7.2</generator>\n${items.join('\n')}\n</channel></rss>\n` };
}

/** Rows of repeated cards, ready for a Wix collection. */
function collections(p: Prepared, at: Map<string, string>, skip: Set<string>): { name: string; rows: string[][] }[] {
  const out: { name: string; rows: string[][] }[] = [];
  for (const page of p.site.pages) {
    const grids = p.mapping.pages.find((m) => m.key === page.key)!.root; const byId = new Map([...p.mapping.nodeIds].filter(([e]) => [...descendants(page.body)].includes(e)).map(([e, id]) => [id, e]));
    const walk = (n: typeof grids): void => {
      const e = n.role === 'grid' ? byId.get(n.id) : undefined;
      if (e) {
        const cards = elements(e).map((c) => read(p, page, at, c, skip)).filter((c) => c.length);
        if (cards.length > 1) { const first = (c: Item[], k: Item['kind']): any => c.find((i) => i.kind === k); let name = `${page.key}-${n.label.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'cards'}`; while (out.some((x) => x.name === name)) name += '-2'; out.push({ name, rows: [['Title', 'Text', 'Link label', 'Link', 'Image file', 'Image description'], ...cards.map((c) => [first(c, 'heading')?.text ?? '', c.filter((i) => i.kind === 'text').map((i) => (i as { text: string }).text).join('\n'), first(c, 'button')?.label ?? '', first(c, 'button')?.to ?? '', first(c, 'image')?.file ?? '', first(c, 'image')?.alt ?? ''])] }); }
      }
      n.children.forEach(walk);
    };
    walk(grids);
  }
  return out;
}

function squarespaceCss(p: Prepared, t: Tokens): string {
  const page = p.site.pages[0]!; const c = p.site.cascade(page, 1280); const first = (n: string): Element | undefined => p.site.pages.flatMap((x) => byTag(x.body, n))[0]; const get = (e: Element | undefined, k: string): string | undefined => (e ? c.get(e, k) : undefined);
  const button = p.site.pages.flatMap((x) => byTag(x.body, 'a')).find((e) => /\b(btn|button|cta)\b/i.test(attr(e, 'class') ?? '')); const rule = (sel: string, e: Element | undefined, props: string[]): string => { const d = props.map((k) => [k, get(e, k)] as const).filter(([, v]) => v && !/liteforge\.invalid|var\(/.test(v)); return d.length ? `${sel} {\n${d.map(([k, v]) => `  ${k}: ${v};`).join('\n')}\n}\n` : ''; };
  return `/* Paste into Website, Pages, Website tools, Custom CSS. Fonts and colors are better set in Site styles. */\n${t.fonts.filter((f) => f.faces.length).map((f) => `/* ${f.name}: upload its files from the fonts folder under Custom CSS, Manage custom files, and place the address in url(). */\n${f.faces.map((x) => `/* @font-face { font-family: "${x.family}"; font-weight: ${x.weight}; font-style: ${x.style}; src: url("ADDRESS OF ${p.site.assets.get(x.asset)?.output ?? ''}"); } */`).join('\n')}\n`).join('')}${['h1', 'h2', 'h3'].map((h) => rule(h, first(h), ['font-weight', 'letter-spacing', 'line-height', 'text-transform'])).join('')}${rule('.sqs-block-button-element, .sqs-button-element--primary', button, ['border-radius', 'font-weight', 'letter-spacing', 'text-transform'])}`;
}

function sheetHtml(o: KitInput, platform: KitPlatform, sheets: Sheet[], parts: { slug: string; items: Item[] }[], t: Tokens, shots: Record<string, string[]>): string {
  let n = 0; const copy = (text: string): string => `<button type="button" data-copy="c${++n}">Copy</button><span id="c${n}">${esc(text)}</span>`;
  const item = (i: Item): string => {
    switch (i.kind) {
      case 'heading': return `<li><b>Heading ${i.level}</b> ${copy(i.text)}</li>`;
      case 'text': case 'quote': return `<li><b>${i.kind === 'text' ? 'Text' : 'Quote'}</b> ${copy(i.text)}</li>`;
      case 'list': return `<li><b>${i.ordered ? 'Numbered list' : 'List'}</b> ${copy(i.items.map((x) => x.replace(/<[^>]+>/g, '').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"')).join('\n'))}</li>`;
      case 'image': return `<li><b>Image</b> <img src="images/${encodeURIComponent(i.file)}" alt="" loading="lazy"> <code>images/${esc(i.file)}</code>${i.alt ? `<br>Description: ${copy(i.alt)}` : '<br>Decorative. No description needed.'}</li>`;
      case 'button': return `<li><b>Link or button</b> ${copy(i.label)} <span class="to">goes to ${esc(i.to.replace(/^images\//, 'the file '))}</span></li>`;
      case 'video': return `<li><b>Video</b> ${copy(i.url)}</li>`;
      case 'question': return `<li><b>Accordion or tab</b> ${copy(i.title)}<br>${copy(i.text)}</li>`;
      case 'table': return `<li><b>Table</b><table>${i.rows.map((r) => `<tr>${r.map((c) => `<td>${esc(c)}</td>`).join('')}</tr>`).join('')}</table></li>`;
      case 'form': return `<li><b>Form</b><ul>${i.fields.map((f) => `<li>${esc(f.label)}, ${esc(f.type)}${f.required ? ', required' : ''}</li>`).join('')}</ul>Message after sending: ${copy(i.success)}</li>`;
    }
  };
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${esc(o.settings.name)}: content for ${NAME[platform]}</title><style>
body{font:1rem/1.55 system-ui,sans-serif;margin:0;color:#1c2426;background:#fff}main,header{max-width:62rem;margin:auto;padding:1.5rem}h1{font-size:1.7rem;margin:0}h2{border-top:3px solid;padding-top:1.25rem;margin-top:3rem}h3{margin-bottom:.25rem}ol,ul{padding-left:1.25rem}li{margin:.6rem 0;white-space:pre-line}b{font-weight:600;margin-right:.35rem}button{font:inherit;font-size:.85rem;padding:.2rem .6rem;margin-right:.5rem;border:1px solid #5b6a6e;border-radius:4px;background:#fff;color:inherit;cursor:pointer}button:focus-visible,a:focus-visible,summary:focus-visible{outline:3px solid #1a6fb5;outline-offset:2px}img{max-width:9rem;max-height:7rem;vertical-align:middle;border:1px solid #ccd3d5}.screens img{max-width:100%;max-height:none}.to{color:#4c595c}.swatch{display:inline-block;width:1.2rem;height:1.2rem;border:1px solid #888;vertical-align:middle;margin-right:.4rem}td{border:1px solid #ccd3d5;padding:.3rem .5rem}table{border-collapse:collapse}
</style></head><body><header><h1>${esc(o.settings.name)}</h1><p>Everything on the original site in reading order. Open the screenshot of a page next to the ${NAME[platform]} editor and copy each part across.</p><nav aria-label="Pages"><ul>${sheets.map((s) => `<li><a href="#p-${s.page.key}">${esc(s.page.title)}</a></li>`).join('')}</ul></nav></header><main>
<h2>Colors and fonts</h2><ul>${t.colors.map((c) => `<li><span class="swatch" style="background:${esc(c.color)}"></span>${esc(c.name)} ${copy(c.color)}</li>`).join('')}</ul><ul>${t.fonts.map((f) => `<li>${esc(f.name)}${f.faces.length ? ', files in the fonts folder' : ', already on most devices'}</li>`).join('')}</ul>
${parts.map((x) => `<h2>${x.slug === 'header' ? 'Header' : 'Footer'}, on every page</h2><ol>${x.items.map(item).join('')}</ol>`).join('')}
${sheets.map((s) => `<h2 id="p-${s.page.key}">${esc(s.page.title)}</h2><p>Address: ${copy(s.slug)}</p><p>Search title: ${copy(s.page.meta.title)}</p>${s.page.meta.description ? `<p>Search description: ${copy(s.page.meta.description)}</p>` : ''}<details class="screens"><summary>Screenshots of the original</summary>${(shots[s.page.key] ?? []).map((f) => `<p>${f.includes('-390') ? 'Phone' : 'Computer'}</p><img src="screens/${esc(f)}" alt="${esc(s.page.title)} on a ${f.includes('-390') ? 'phone' : 'computer'}" loading="lazy">`).join('')}</details>${s.sections.map((x, i) => `<h3>Section ${i + 1}: ${esc(x.label)}</h3><ol>${x.items.map(item).join('')}</ol>`).join('')}`).join('\n')}
</main><script>document.addEventListener('click',function(e){var b=e.target.closest('[data-copy]');if(!b)return;var s=document.getElementById(b.dataset.copy),done=function(){b.textContent='Copied';setTimeout(function(){b.textContent='Copy'},1500)};var pick=function(){var r=document.createRange();r.selectNodeContents(s);var g=getSelection();g.removeAllRanges();g.addRange(r);if(document.execCommand('copy'))done()};if(navigator.clipboard)navigator.clipboard.writeText(s.textContent).then(done,pick);else pick()});</script></body></html>\n`;
}

function startHere(o: KitInput, platform: KitPlatform, p: Prepared, sheets: Sheet[], moved: number, xml: boolean, images: number): string {
  const notes = p.findings.map((f) => `- ${f.message}. ${f.fix ?? ''}`).join('\n'); const list = sheets.map((s) => `| ${s.page.title.replace(/\|/g, '/')} | ${s.slug} | ${s.sections.length} |`).join('\n'); const downloads = [...p.site.assets.values()].some((a) => a.kind === 'document');
  if (platform === 'squarespace') return `# Move ${o.settings.name} to Squarespace

Squarespace does not accept themes or layouts from outside. This kit imports the text${images ? ' and pictures' : ''}, and gives you everything else ready to copy.

1. **Pick a template** on Squarespace that is close to the screenshots in \`content.html\`.
2. **Set colors and fonts** in Site styles. The values are at the top of \`content.html\`.
3. **Import the pages.** Open Settings, Import & export content, Import, WordPress. Keep the processor on Standard WordPress and add \`wordpress-import.xml\`. Squarespace supports files that WordPress itself exported. This file uses the same format but was not made by WordPress, so check the import report. If it is refused, copy the text from \`content.html\`.
4. ${images ? `**Keep your current site online** until the import ends. Squarespace fetches ${images} pictures from ${o.siteUrl}.` : '**Upload the pictures** from the images folder. They are not in the import, because Squarespace can only fetch pictures from a public address and none was given.'}
5. **Arrange each page.** Open \`content.html\` next to the editor and use the screenshots as your guide. Forms, accordions and buttons need Squarespace's own blocks.
6. **Optional:** paste \`custom.css\` under Custom CSS.
${moved ? '7. **Keep old links working.** Open Settings, Developer tools, URL mappings and paste `url-mappings.txt`.\n' : ''}
| Page | Address | Sections |
|---|---|---|
${list}

What you can only do by hand: layout, animation and forms.${downloads ? ' Upload the files in the downloads folder and link them again.' : ''}
${notes ? `\n## Check these\n\n${notes}\n` : ''}`;
  void xml;
  return `# Move ${o.settings.name} to Wix

Wix does not accept themes, layouts or HTML pages from outside. This kit imports lists and old addresses, and gives you everything else ready to copy.

1. **Start with a blank site or a close template** in the Wix editor.
2. **Set colors and fonts** in Site design. The values are at the top of \`content.html\`.
3. **Upload the images folder** to the Media Manager first.
4. **Build each page.** Open \`content.html\` next to the editor. It lists every section, text, picture and link in order, with screenshots and copy buttons.
5. **Optional: import cards as a collection.** Open CMS, create a collection and import a file from the collections folder. Wix cannot import pictures from a CSV file, so choose each picture in the collection afterwards. The file name is in its own column.
6. **Add the search titles and descriptions** from \`content.html\` under each page's SEO settings.
${moved ? '7. **Keep old links working.** Open SEO, URL redirect manager, Import and choose the redirects file. Wix reads up to 500 rows from one file.\n' : ''}
| Page | Address | Sections |
|---|---|---|
${list}

What you can only do by hand: layout, animation and forms.${downloads ? ' Upload the files in the downloads folder and link them again.' : ''}
${notes ? `\n## Check these\n\n${notes}\n` : ''}`;
}
