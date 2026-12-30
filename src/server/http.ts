/** Loopback web server for the app. Every request must name this server, and every change needs the session token. */
import { randomBytes, timingSafeEqual } from 'node:crypto';
import { createReadStream, createWriteStream } from 'node:fs';
import fs from 'node:fs/promises';
import http, { type IncomingMessage, type ServerResponse } from 'node:http';
import type { AddressInfo } from 'node:net';
import path from 'node:path';
import { Transform } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { IntakeError, safeRelativePath } from '../core/intake/archive.ts';
import { wrapFragment } from '../core/intake/intake.ts';
import { LIMITS } from '../core/intake/limits.ts';
import { isPalette, tidyPalette } from '../core/styles/palette.ts';
import { parseUpdateAddress } from '../core/update-address.ts';
import { REPO_ROOT } from '../paths.ts';
import { scrub } from '../release/gate.ts';
import { health } from './health.ts';
import { cancel, cancelAll, events, forgetJobs, getJob, jobsOf, start, type Job } from './jobs.ts';
import * as store from './store.ts';
import { ApiError } from './store.ts';
import * as work from './work.ts';

const UI = path.join(REPO_ROOT, 'dist/ui');
const MIME: Record<string, string> = { html: 'text/html; charset=utf-8', js: 'text/javascript; charset=utf-8', css: 'text/css; charset=utf-8', svg: 'image/svg+xml', webp: 'image/webp', json: 'application/json; charset=utf-8', zip: 'application/zip', woff2: 'font/woff2', txt: 'text/plain; charset=utf-8' };
const COOKIE = 'liteforge_session';
const same = (a: string, b: string): boolean => a.length === b.length && timingSafeEqual(Buffer.from(a), Buffer.from(b));

type Handler = (r: { req: IncomingMessage; res: ServerResponse; p: string[]; q: URLSearchParams; body: () => Promise<any> }) => Promise<unknown>;
const routes: [string, RegExp, Handler][] = [];
/** `:id` matches one part of the path and `*` matches the rest. */
const on = (method: string, pattern: string, h: Handler): void => { routes.push([method, new RegExp(`^${pattern.replace(/:\w+/g, '([\\w-]+)').replace('*', '(.+)')}$`), h]); };

async function readBody(req: IncomingMessage, max = 4 * 1024 * 1024): Promise<any> {
  if (!/^application\/json\b/.test(req.headers['content-type'] ?? '')) throw new ApiError(415, 'type', 'Send JSON');
  const parts: Buffer[] = []; let n = 0; for await (const c of req) { n += (c as Buffer).length; if (n > max) throw new ApiError(413, 'too_large', 'The request is too large'); parts.push(c as Buffer); }
  try { return JSON.parse(Buffer.concat(parts).toString('utf8') || '{}'); } catch { throw new ApiError(400, 'json', 'The request could not be read'); }
}
async function upload(req: IncomingMessage, dest: string): Promise<void> {
  await fs.mkdir(path.dirname(dest), { recursive: true }); let n = 0;
  const cap = new Transform({ transform(c: Buffer, _e, cb) { n += c.length; cb(n > LIMITS.fileBytes ? new ApiError(413, 'too_large', `A file can be at most ${LIMITS.fileBytes / 1048576} MB`) : null, c); } });
  await pipeline(req, cap, createWriteStream(dest)).catch(async (e) => { await fs.rm(dest, { force: true }); throw e; });
}
async function sendFile(res: ServerResponse, root: string, rel: string, name?: string): Promise<symbol> {
  const file = path.resolve(root, rel); if (!file.startsWith(path.resolve(root) + path.sep)) throw new ApiError(404, 'not_found', 'Not found');
  const s = await fs.lstat(file).catch(() => null); if (!s?.isFile()) throw new ApiError(404, 'not_found', 'Not found');
  const ext = path.extname(file).slice(1).toLowerCase();
  res.setHeader('Content-Type', MIME[ext] ?? 'application/octet-stream'); res.setHeader('Content-Length', s.size);
  if (name) res.setHeader('Content-Disposition', `attachment; filename="${name.replace(/[^\w.-]/g, '_')}"`);
  if (ext === 'html' && root !== UI) res.setHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; sandbox");
  await pipeline(createReadStream(file), res); return SENT;
}
const SENT = Symbol('sent');
const text = (v: unknown, max: number, what: string): string => { if (typeof v !== 'string' || !v.trim() || v.length > max) throw new ApiError(400, 'invalid', `${what} is missing or too long`); return v.trim(); };

/** An answer that is JSON already. */
class Ready { text: string; constructor(text: string) { this.text = text; } }
/** Everything about a project. The app names the versions of the large parts it already has, and those are not sent again. */
async function full(id: string, req: IncomingMessage): Promise<Ready> {
  const project = await store.load(id); const known = Object.fromEntries(String(req.headers['x-liteforge-has'] ?? '').split(',').map((x) => x.split('=') as [string, string]));
  const [history, snapshots, remote, waiting, exports, large] = await Promise.all([store.depth(id), store.snapshots(id), work.readRemote(id), work.pending(id), work.readExports(id), work.largeParts(id, known)]);
  let pending: unknown = null; if (waiting) { const { intake: _i, ...rest } = waiting; pending = rest; }
  const parts = Object.entries(large); const head = JSON.stringify({ project, history, snapshots, remote, pending, exports, jobs: jobsOf(id), versions: Object.fromEntries(parts.map(([k, x]) => [k, x.version])) });
  return new Ready(`${head.slice(0, -1)}${parts.filter(([, x]) => x.text !== null).map(([k, x]) => `,"${k}":${x.text}`).join('')}}`);
}

on('GET', '/api/health', async () => health());
on('GET', '/api/projects', async () => store.list());
on('POST', '/api/projects', async ({ body }) => store.create(text((await body()).name, 80, 'The name')));
on('GET', '/api/projects/:id', async ({ req, p }) => full(p[0]!, req));
on('DELETE', '/api/projects/:id', async ({ p }) => { for (const j of jobsOf(p[0]!)) if (['queued', 'running'].includes(j.status)) throw new ApiError(409, 'busy', 'Cancel the running step before deleting this project'); work.forget(p[0]!); await store.remove(p[0]!); work.forget(p[0]!); forgetJobs(p[0]!); return { ok: true }; });
on('PUT', '/api/projects/:id/incoming/*', async ({ req, p }) => { await store.load(p[0]!); const rel = safeRelativePath(decodeURIComponent(p[1]!)); await upload(req, path.join(store.projectDir(p[0]!), 'incoming', ...rel.split('/'))); return { path: rel }; });
on('DELETE', '/api/projects/:id/incoming', async ({ p }) => { await fs.rm(path.join(store.projectDir(p[0]!), 'incoming'), { recursive: true, force: true }); return { ok: true }; });
on('POST', '/api/projects/:id/paste', async ({ req, p }) => { const b = await readBody(req, LIMITS.textBytes + 65536); await store.load(p[0]!); const name = safeRelativePath(text(b.name, 120, 'The file name')); if (!/\.(html?|css|js|svg)$/i.test(name)) throw new ApiError(400, 'invalid', 'Use a name that ends in .html, .css, .js or .svg'); const t = text(b.text, LIMITS.textBytes, 'The code'); await store.writeAtomic(path.join(store.projectDir(p[0]!), 'incoming', ...name.split('/')), /\.html?$/i.test(name) ? wrapFragment(t) : t); return { path: name }; });
on('POST', '/api/projects/:id/import', async ({ p, body }) => { const b = await body(); const mode = b.mode === 'replace' || b.design === true ? 'replace' : 'add'; await store.load(p[0]!); return start(p[0]!, 'import', (c) => work.importIncoming(p[0]!, mode, c, undefined, b.design === true)); });
on('POST', '/api/projects/:id/remote', async ({ p, body }) => {
  // Only pictures that the pages use can be named here, never an address.
  const ids = (await body()).ids; if (!Array.isArray(ids) || !ids.length || ids.length > 5000 || !ids.every((x) => typeof x === 'string' && /^[a-f0-9]{12}$/.test(x))) throw new ApiError(400, 'invalid', 'Choose at least one picture');
  await store.load(p[0]!); return start(p[0]!, 'remote', (c) => work.fetchPictures(p[0]!, ids, c));
});
on('POST', '/api/projects/:id/reimport/accept', async ({ req, p, body }) => { await work.accept(p[0]!, (await body()).choices ?? {}); return full(p[0]!, req); });
on('POST', '/api/projects/:id/reimport/discard', async ({ req, p }) => { await work.discard(p[0]!); return full(p[0]!, req); });
on('PATCH', '/api/projects/:id', async ({ req, p, body }) => {
  const b = await body(); const label = text(b.label, 80, 'The change name');
  const r = await store.edit(p[0]!, Number(b.rev), label, (d) => {
    for (const [k, v] of Object.entries((b.settings ?? {}) as Record<string, unknown>)) { if (!Object.hasOwn(d.settings, k)) throw new ApiError(400, 'invalid', `There is no setting named ${k}`); (d.settings as unknown as Record<string, unknown>)[k] = checkSetting(k, v); }
    for (const [k, v] of Object.entries((b.overrides ?? {}) as Record<string, any>)) { if (!/^[\w:.-]{1,80}$/.test(k) || ['__proto__', 'constructor', 'prototype'].includes(k)) throw new ApiError(400, 'invalid', 'That item does not exist'); const now = { ...(d.overrides[k] ?? {}), ...(v ?? {}) } as Record<string, unknown>; if (d.overrides[k]?.locked && v !== null && !('locked' in v)) throw new ApiError(409, 'locked', 'This item is locked. Unlock it to change it.'); for (const x of Object.keys(now)) if (now[x] === null) delete now[x]; if (v === null || !Object.keys(now).length) delete d.overrides[k]; else d.overrides[k] = now; }
    if (Array.isArray(b.exceptions)) d.exceptions = b.exceptions.map((x: any) => ({ check: text(x.check, 60, 'The check'), finding: text(x.finding, 600, 'The finding'), reason: text(x.reason, 1000, 'The reason'), by: text(x.by, 80, 'Your name'), date: new Date().toISOString() }));
  });
  if (b.settings?.pages || b.settings?.homepage !== undefined || b.settings?.basePath !== undefined || b.overrides) await work.analyze(p[0]!).catch((e) => { if (r.intake) throw e; });
  return full(p[0]!, req);
});
on('POST', '/api/projects/:id/undo', async ({ req, p }) => { await store.travel(p[0]!, true); await work.analyze(p[0]!).catch(() => undefined); return full(p[0]!, req); });
on('POST', '/api/projects/:id/redo', async ({ req, p }) => { await store.travel(p[0]!, false); await work.analyze(p[0]!).catch(() => undefined); return full(p[0]!, req); });
on('POST', '/api/projects/:id/snapshots', async ({ req, p, body }) => { await store.snapshot(p[0]!, text((await body()).name, 80, 'The name')); return full(p[0]!, req); });
on('POST', '/api/projects/:id/snapshots/:sid/restore', async ({ req, p, body }) => { await store.restore(p[0]!, Number((await body()).rev), p[1]!); await work.analyze(p[0]!).catch(() => undefined); return full(p[0]!, req); });
on('DELETE', '/api/projects/:id/snapshots/:sid', async ({ req, p }) => { await store.removeSnapshot(p[0]!, p[1]!); return full(p[0]!, req); });
on('POST', '/api/projects/:id/preview', async ({ p, body }) => { const w = (await body()).widths; await store.load(p[0]!); return start(p[0]!, 'preview', (c) => work.preview(p[0]!, Array.isArray(w) ? w.map(Number).slice(0, 12) : [390, 1440], c)); });
on('POST', '/api/projects/:id/release', async ({ p }) => { await store.load(p[0]!); return start(p[0]!, 'release', (c) => work.runRelease(p[0]!, c)); });
const platformOf = (v: unknown): (typeof work.PLATFORMS)[number] => { const x = work.PLATFORMS.find((n) => n === v); if (!x) throw new ApiError(400, 'invalid', 'Choose Shopify, Squarespace or Wix'); return x; };
on('POST', '/api/projects/:id/convert', async ({ p, body }) => {
  const b = await body(); const platform = platformOf(b.platform); let site: string | null = null;
  if (b.siteUrl) { const raw = text(b.siteUrl, 300, 'The address'); try { const u = new URL(raw); if (!/^https?:$/.test(u.protocol) || u.username || u.password) throw new Error(); site = `${u.origin}${u.pathname}`; } catch { throw new ApiError(400, 'invalid', 'Enter the full address of your current site, starting with https://'); } }
  await store.load(p[0]!); return start(p[0]!, 'export', (c) => work.runExport(p[0]!, platform, site, c));
});
on('GET', '/api/projects/:id/exports/:platform', async ({ p, res }) => { const x = platformOf(p[1]); const r = (await work.readExports(p[0]!))[x]; if (!r) throw new ApiError(404, 'not_found', 'Create this export first'); return sendFile(res, path.join(store.projectDir(p[0]!), 'exports', x), r.file, r.file); });
on('GET', '/api/projects/:id/source-url', async ({ p }) => ({ url: await work.sourceUrl(p[0]!) }));
on('GET', '/api/projects/:id/live', async ({ p }) => { const [url, wp] = await Promise.all([work.sourceUrl(p[0]!), work.liveUrl(p[0]!)]); return { url, wp }; });
on('GET', '/api/projects/:id/compare/*', async ({ p, res }) => sendFile(res, path.join(store.projectDir(p[0]!), 'compare'), p[1]!));
on('GET', '/api/projects/:id/evidence/*', async ({ p, res }) => sendFile(res, path.join(store.projectDir(p[0]!), 'release-work', 'evidence'), p[1]!));
on('GET', '/api/projects/:id/download/*', async ({ p, res }) => sendFile(res, path.join(store.projectDir(p[0]!), 'release'), p[1]!, path.basename(p[1]!)));
on('GET', '/api/projects/:id/export', async ({ p, res }) => { const f = await store.exportProject(p[0]!); try { return await sendFile(res, path.dirname(f), path.basename(f), path.basename(f)); } finally { await fs.rm(path.dirname(f), { recursive: true, force: true }).catch(() => undefined); } });
on('PUT', '/api/import-project', async ({ req }) => { const tmp = path.join(store.projectDir('000000000000'), '..', `upload-${randomBytes(6).toString('hex')}.zip`); try { await upload(req, tmp); const { project, source } = await store.importProject(tmp); const j = start(project.id, 'import', async (c) => { const r = await work.importIncoming(project.id, 'replace', c, source); await fs.rm(path.join(store.projectDir(project.id), 'incoming'), { recursive: true, force: true }); return r; }); return { id: project.id, job: j }; } finally { await fs.rm(tmp, { force: true }); } });
on('POST', '/api/jobs/:id/cancel', async ({ p }) => ({ ok: cancel(p[0]!) }));
on('GET', '/api/jobs/:id', async ({ p }) => { const j = getJob(p[0]!); if (!j) throw new ApiError(404, 'not_found', 'That step does not exist'); return j; });
on('GET', '/api/events', async ({ req, res }) => {
  res.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-store' }); res.write(': connected\n\n');
  const send = (j: Job): void => { res.write(`data: ${JSON.stringify(j)}\n\n`); }; const beat = setInterval(() => res.write(': \n\n'), 20000); events.on('job', send);
  await new Promise<void>((r) => { req.on('close', r); res.on('close', r); }); clearInterval(beat); events.off('job', send); return SENT;
});

function checkSetting(k: string, v: unknown): unknown {
  const bad = (m: string): never => { throw new ApiError(400, 'invalid', m); };
  switch (k) {
    case 'slug': case 'textDomain': return /^[a-z][a-z0-9-]{1,48}[a-z0-9]$/.test(String(v)) ? v : bad('Use 3 to 50 lowercase letters, numbers and dashes, starting with a letter');
    case 'version': return /^\d+\.\d+(\.\d+)?$/.test(String(v)) ? v : bad('Use a version such as 1.0.0');
    case 'authorUri': return v === '' || /^https:\/\/[^\s"'<>]{3,200}$/.test(String(v)) ? v : bad('Use an address that starts with https://');
    case 'updateAddress': return v === '' || (typeof v === 'string' && parseUpdateAddress(v)) ? v : bad('Use an address that starts with https:// and ends with .json, or a GitHub address such as https://github.com/owner/name');
    case 'releaseNotes': return typeof v === 'string' && v.length <= 5000 ? v : bad('Use at most 5000 characters');
    case 'imageQuality': return Number.isInteger(v) && Number(v) >= 50 && Number(v) <= 100 ? v : bad('Choose a quality from 50 to 100');
    case 'lossless': case 'encryptPackage': case 'hideContact': return Boolean(v);
    case 'remoteImages': return v === true;
    case 'modules': return v === null || (Array.isArray(v) && v.every((x) => /^[a-z-]{2,30}$/.test(x))) ? v : bad('That feature list is not valid');
    case 'plugins': return Array.isArray(v) && v.length <= 30 && v.every((x) => x?.source === 'wordpress.org' && /^[a-z0-9-]{2,80}$/.test(x.slug) && !x.zip) ? v : bad('Use plugin names from WordPress.org, such as contact-form-7');
    case 'pages': {
      const pages = v as Record<string, { slug?: string; type?: string; parent?: string | null; title?: string }>; if (!pages || typeof pages !== 'object' || Array.isArray(pages)) return bad('The page list is not valid');
      for (const x of Object.values(pages)) if ((x.slug !== undefined && !/^[a-z0-9][a-z0-9-]{0,90}$/.test(x.slug)) || (x.type && !['page', 'post', 'skip'].includes(x.type))) return bad('Use lowercase letters, numbers and dashes in addresses'); return pages;
    }
    case 'palette': return v === null ? null : isPalette(v) ? tidyPalette(v) : bad('Give every color a name and a value such as #1a4f8b');
    case 'menus': return Array.isArray(v) ? v : bad('The menu list is not valid');
    case 'homepage': case 'basePath': return v === null || (typeof v === 'string' && v.length < 220 && !v.includes('..')) ? v : bad('That path is not valid');
    default: return typeof v === 'string' && v.length <= 500 && !/[\r\n]|\*\//.test(v) ? v : bad('That text is too long or has characters that cannot be used');
  }
}

export interface AppServer { url: string; port: number; token: string; close: () => Promise<void> }
export async function serve(port = 0, token = randomBytes(24).toString('base64url')): Promise<AppServer> {
  const cookie = randomBytes(24).toString('base64url'); let hosts = new Set<string>();
  const server = http.createServer((req, res) => { void handle(req, res); });
  async function handle(req: IncomingMessage, res: ServerResponse): Promise<void> {
    res.setHeader('X-Content-Type-Options', 'nosniff'); res.setHeader('Referrer-Policy', 'no-referrer'); res.setHeader('Cache-Control', 'no-store'); res.setHeader('Cross-Origin-Resource-Policy', 'same-origin'); res.setHeader('X-Frame-Options', 'DENY');
    try {
      const host = req.headers.host ?? ''; const origin = req.headers.origin;
      // A web page that points its own domain at this computer still sends that domain here.
      if (!hosts.has(host)) throw new ApiError(421, 'host', 'Open Liteforge at its own address');
      if (origin !== undefined && !hosts.has(origin.replace(/^http:\/\//, ''))) throw new ApiError(403, 'origin', 'Requests from other sites are refused');
      if (req.headers['sec-fetch-site'] && !['same-origin', 'none'].includes(String(req.headers['sec-fetch-site']))) throw new ApiError(403, 'origin', 'Requests from other sites are refused');
      const u = new URL(req.url ?? '/', `http://${host}`); const method = req.method ?? 'GET';
      if (!u.pathname.startsWith('/api/')) {
        if (method !== 'GET' && method !== 'HEAD') throw new ApiError(405, 'method', 'Not allowed');
        res.setHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-src http://127.0.0.1:*; form-action 'none'; base-uri 'none'; frame-ancestors 'none'");
        const rel = u.pathname.slice(1); if (/^assets\//.test(rel)) res.setHeader('Cache-Control', 'max-age=31536000, immutable');
        await sendFile(res, UI, /\.\w+$/.test(rel) ? rel : 'index.html'); return;
      }
      if (method === 'POST' && u.pathname === '/api/session') { if (!same(String((await readBody(req, 1024)).token ?? ''), token)) throw new ApiError(401, 'session', 'Open Liteforge again from its start command'); res.setHeader('Set-Cookie', `${COOKIE}=${cookie}; HttpOnly; SameSite=Strict; Path=/api/`); reply(res, 200, { ok: true }); return; }
      // Reading needs the session cookie. Changing anything also needs the token, which other pages cannot send.
      const has = new RegExp(`(?:^|; )${COOKIE}=([\\w-]+)`).exec(req.headers.cookie ?? '')?.[1] ?? '';
      if (!same(has, cookie) || (method !== 'GET' && !same(String(req.headers['x-liteforge-token'] ?? ''), token))) throw new ApiError(401, 'session', 'Open Liteforge again from its start command');
      for (const [m, re, h] of routes) { if (m !== method) continue; const x = re.exec(u.pathname); if (!x) continue; const out = await h({ req, res, p: x.slice(1), q: u.searchParams, body: () => readBody(req) }); if (out !== SENT) reply(res, 200, out); return; }
      throw new ApiError(404, 'not_found', 'Not found');
    } catch (e) {
      const x = e as Error & { status?: number; code?: string }; const known = e instanceof ApiError || e instanceof IntakeError || typeof x.status === 'number';
      if (!known) console.error(`${req.method} ${(req.url ?? '').replace(/[a-f0-9]{12}/g, '<project>').split('?')[0]}: ${scrub(x.message.slice(0, 200))}`);
      if (res.headersSent) { res.destroy(); return; }
      res.removeHeader('Content-Length'); reply(res, x.status ?? (e instanceof IntakeError ? 400 : 500), { code: known ? x.code : 'internal', message: known ? x.message : 'Something went wrong. Your project is saved. Try again.' });
    }
  }
  const reply = (res: ServerResponse, status: number, data: unknown): void => { res.statusCode = status; res.setHeader('Content-Type', 'application/json; charset=utf-8'); res.end(data instanceof Ready ? data.text : JSON.stringify(data)); };
  await work.tidy();
  await new Promise<void>((ok, no) => { server.once('error', no); server.listen(port, '127.0.0.1', ok); });
  const real = (server.address() as AddressInfo).port; hosts = new Set([`127.0.0.1:${real}`, `localhost:${real}`]);
  return { url: `http://127.0.0.1:${real}`, port: real, token, close: async () => { await cancelAll(); await work.closeSources(); server.closeAllConnections(); await new Promise<void>((r) => { server.close(() => r()); }); } };
}
