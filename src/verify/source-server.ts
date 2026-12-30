/** Serves the untrusted source for comparison: loopback only, scripts blocked by CSP and removed from the markup. */
import fs from 'node:fs/promises';
import http from 'node:http';
import type { AddressInfo } from 'node:net';
import path from 'node:path';
import { readSource } from '../core/intake/intake.ts';
import { decodeText } from '../core/intake/sniff.ts';
import type { Mapping } from '../core/mapping/map.ts';
import { descendants, outerHtml } from '../core/model/dom.ts';
import type { Site } from '../core/model/site.ts';

const TYPES: Record<string, string> = { css: 'text/css; charset=utf-8', svg: 'image/svg+xml', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif', webp: 'image/webp', avif: 'image/avif', woff2: 'font/woff2', woff: 'font/woff', ttf: 'font/ttf', otf: 'font/otf', ico: 'image/x-icon', mp4: 'video/mp4', webm: 'video/webm', mp3: 'audio/mpeg', pdf: 'application/pdf' };
const CSP = "default-src 'self' data:; script-src 'none'; object-src 'none'; frame-src 'none'; connect-src 'none'; form-action 'none'; base-uri 'none'; style-src 'self' 'unsafe-inline'";

/** Outlines one element and gives it a place to scroll to, without scripts. */
const mark = (html: string, id: string): string => html.replace(`data-lf-node="${id}"`, `data-lf-node="${id}" data-lf-show`).replace(/<([a-z][\w-]*)([^>]*?)\sid="[^"]*"([^>]*data-lf-show)/i, '<$1$2$3').replace('data-lf-show', 'id="lf-show"').replace('</head>', '<style>#lf-show{outline:4px solid #d0267a!important;outline-offset:3px!important;scroll-margin:120px!important}</style></head>');

export interface SourceServer { url: string; close: () => Promise<void> }

/** `repaint` makes the owner's colour changes in the stylesheets, so a comparison shows other differences only. */
export async function serveSource(site: Site, mapping: Pick<Mapping, 'nodeIds'>, repaint: ((css: string) => string) | null = null): Promise<SourceServer> {
  const html = new Map<string, string>();
  for (const p of site.pages) {
    const marked: { attribs: Record<string, string> }[] = [];
    for (const e of descendants(p.doc)) { const id = mapping.nodeIds.get(e); if (id) { e.attribs['data-lf-node'] = id; marked.push(e); } }
    const page = outerHtml(p.doc.children).replace(/<script\b[^>]*>[\s\S]*?<\/script\s*>/gi, '');
    html.set(p.file, repaint ? page.replace(/(<style\b[^>]*>)([\s\S]*?)(<\/style\s*>)/gi, (_m, a: string, css: string, b: string) => `${a}${repaint(css)}${b}`) : page);
    for (const e of marked) delete e.attribs['data-lf-node'];
  }
  const known = new Set(site.files.map((f) => f.path));
  const server = http.createServer((req, res) => {
    void (async () => {
      const u = new URL(req.url ?? '/', 'http://x'); const rel = decodeURIComponent(u.pathname).slice(1); const show = u.searchParams.get('show');
      res.setHeader('Content-Security-Policy', CSP); res.setHeader('X-Content-Type-Options', 'nosniff'); res.setHeader('Cache-Control', 'no-store');
      const page = html.get(rel);
      if (page !== undefined) { res.setHeader('Content-Type', 'text/html; charset=utf-8'); res.end(show && /^[\w:.-]+$/.test(show) ? mark(page, show) : page); return; }
      if (!known.has(rel)) { res.statusCode = 404; res.end(); return; }
      res.setHeader('Content-Type', TYPES[rel.slice(rel.lastIndexOf('.') + 1).toLowerCase()] ?? 'application/octet-stream');
      if (/\.css$/i.test(rel) && (repaint || site.remote.some((x) => x.file))) { const css = site.localCss(decodeText(readSource(site.dir, rel)).text, rel); res.end(repaint ? repaint(css) : css); return; }
      res.end(await fs.readFile(path.join(site.dir, ...rel.split('/'))));
    })().catch(() => { res.statusCode = 400; res.end(); });
  });
  await new Promise<void>((r) => server.listen(0, '127.0.0.1', r));
  return { url: `http://127.0.0.1:${(server.address() as AddressInfo).port}`, close: () => new Promise((r) => { server.closeAllConnections(); server.close(() => r()); }) };
}
