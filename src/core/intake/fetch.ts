/** Fetches one picture from an address that an untrusted page supplied. Only public addresses are reached, and only pictures are kept. */
import dns from 'node:dns/promises';
import http, { type IncomingMessage } from 'node:http';
import https from 'node:https';
import { BlockList, isIP } from 'node:net';
import sharp from 'sharp';
import { sanitizeSvg, svgSize } from '../images/svg.ts';
import { LIMITS } from './limits.ts';
import { pictureType } from './sniff.ts';

const CONNECT_MS = 8000; const IDLE_MS = 10000; const TOTAL_MS = 45000; const REDIRECTS = 3;

/** `again` is set when a later attempt could work. */
export class FetchError extends Error { again: boolean; constructor(message: string, again = false) { super(message); this.again = again; } }

const v4 = new BlockList();
for (const [net, bits] of [['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['168.63.129.16', 32], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.31.196.0', 24], ['192.52.193.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16], ['192.175.48.0', 24], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4]] as const) v4.addSubnet(net, bits, 'ipv4');
// Only 2000::/3 is public. Everything else, such as local, mapped and NAT64 addresses, is refused as a whole.
const v6Public = new BlockList(); v6Public.addSubnet('2000::', 3, 'ipv6');
const v6 = new BlockList(); for (const [net, bits] of [['2001::', 23], ['2001:db8::', 32], ['2002::', 16], ['2620:4f:8000::', 48], ['3fff::', 20]] as const) v6.addSubnet(net, bits, 'ipv6');
export function isPublicAddress(ip: string): boolean {
  const kind = isIP(ip); if (kind === 4) return !v4.check(ip, 'ipv4');
  return kind === 6 && !ip.includes('%') && v6Public.check(ip, 'ipv6') && !v6.check(ip, 'ipv6');
}

/** How names are resolved and which addresses are allowed. The app never changes these. */
export interface Network { resolve: (host: string) => Promise<string[]>; allowed: (ip: string) => boolean }
const NETWORK: Network = { resolve: async (h) => (await dns.lookup(h, { all: true })).map((a) => a.address), allowed: isPublicAddress };

/** Bytes that are still free, shared by all downloads of a run. */
export interface Budget { left: number }
export interface Picture { bytes: Buffer; type: 'png' | 'jpg' | 'gif' | 'webp' | 'avif' | 'ico' | 'svg'; width: number; height: number }
export interface FetchOptions { signal?: AbortSignal; budget?: Budget; network?: Network }

async function open(u: URL, plain: boolean, net: Network, signal: AbortSignal): Promise<IncomingMessage> {
  if (u.protocol !== 'https:' && !(plain && u.protocol === 'http:')) throw new FetchError('The site sent an unsafe redirect, so it was not followed');
  if (u.username || u.password) throw new FetchError('The address contains a sign-in name, so it was not opened');
  if (!['', '80', '443'].includes(u.port)) throw new FetchError('The address uses an unusual port, so it was not opened');
  const host = u.hostname.replace(/^\[|\]$/g, ''); const literal = isIP(host) !== 0;
  const gone = new Promise<never>((_ok, no) => { const stop = (): void => no(signal.reason as Error); if (signal.aborted) stop(); else signal.addEventListener('abort', stop, { once: true }); }); gone.catch(() => undefined);
  const found = literal ? [host] : await Promise.race([net.resolve(host).catch(() => { throw new FetchError('The site could not be found', true); }), gone]);
  // Some networks add a translated form next to each IPv4 address. It is never used.
  const list = found.some((x) => isIP(x) === 4) ? found.filter((x) => !/^64:ff9b:/i.test(x)) : found;
  if (!list.length) throw new FetchError('The site could not be found', true);
  if (!list.every((ip) => net.allowed(ip))) throw new FetchError('The address leads to a private network, so it was not opened');
  const ip = list.find((x) => isIP(x) === 4) ?? list[0]!;
  return new Promise<IncomingMessage>((ok, no) => {
    // The connection goes to the address that was checked. The name is only used for the certificate and the Host header.
    const req = (u.protocol === 'https:' ? https : http).request({
      host: ip, port: u.port || (u.protocol === 'https:' ? 443 : 80), path: `${u.pathname}${u.search}`, method: 'GET', agent: false, signal, rejectUnauthorized: true, servername: literal ? '' : host,
      headers: { Host: u.host, 'User-Agent': 'Mozilla/5.0 (compatible)', Accept: 'image/webp,image/png,image/jpeg,image/svg+xml,image/*;q=0.8', 'Accept-Encoding': 'identity' },
    });
    const slow = setTimeout(() => req.destroy(new FetchError('The site did not answer in time', true)), CONNECT_MS + IDLE_MS);
    req.setTimeout(IDLE_MS, () => req.destroy(new FetchError('The site did not answer in time', true)));
    req.once('error', (e) => { clearTimeout(slow); no(e); }); req.once('response', (r) => { clearTimeout(slow); ok(r); }); req.end();
  });
}

/** Tells early whether the start of a file can be a picture, so that other files are not downloaded in full. */
const maybeText = (b: Buffer): boolean => /^(?:\xef\xbb\xbf)?\s*</.test(b.subarray(0, 256).toString('latin1'));

async function read(r: IncomingMessage, budget: Budget): Promise<Buffer> {
  const said = Number(r.headers['content-length']); const tooBig = (max: number): FetchError => new FetchError(`The file is larger than ${Math.round(max / 1048576)} MB`);
  if (said > LIMITS.remoteFileBytes) throw tooBig(LIMITS.remoteFileBytes);
  const parts: Buffer[] = []; let n = 0; let max: number = LIMITS.remoteFileBytes; let checked = false;
  try {
    for await (const c of r) {
      const b = c as Buffer; n += b.length; budget.left -= b.length; parts.push(b);
      if (budget.left < 0) throw new FetchError('The project has reached its limit for downloaded pictures');
      if (!checked && n >= 1024) { checked = true; const head = Buffer.concat(parts); if (maybeText(head)) max = LIMITS.remoteSvgBytes; else if (!pictureStart(head)) throw new FetchError('The address does not lead to a picture that can be used'); }
      if (n > max) throw tooBig(max);
    }
    if (!r.complete) throw new FetchError('The download stopped early', true);
  } catch (e) { budget.left += n; throw e; }
  return Buffer.concat(parts);
}
/** An icon file is judged as a whole, because its index points past the start. */
const pictureStart = (b: Buffer): boolean => pictureType(b) !== null || b.readUInt32BE(0) === 0x100;

/** Proves that the bytes are a picture by decoding them, and cleans drawings. */
async function judge(bytes: Buffer): Promise<Picture> {
  const type = pictureType(bytes); if (!type) throw new FetchError('The address does not lead to a picture that can be used');
  if (type === 'ico') return { bytes, type, width: 0, height: 0 };
  if (type === 'svg') {
    if (bytes.length > LIMITS.remoteSvgBytes) throw new FetchError('The drawing is too large');
    const { svg } = sanitizeSvg(bytes.toString('utf8')); if (!/^<svg[\s>]/.test(svg)) throw new FetchError('The drawing could not be read');
    return { bytes: Buffer.from(svg), type, ...svgSize(svg) };
  }
  try {
    const o = { limitInputPixels: LIMITS.pixels, animated: true }; const m = await sharp(bytes, o).metadata(); if (!m.width || !m.height) throw new Error();
    await sharp(bytes, o).resize({ width: 16 }).timeout({ seconds: 30 }).raw().toBuffer();
    const h = m.pageHeight ?? m.height; return (m.orientation ?? 1) >= 5 ? { bytes, type, width: h, height: m.width } : { bytes, type, width: m.width, height: h };
  } catch { throw new FetchError('The picture is damaged or too large to open'); }
}

/** Turns technical errors into something an owner can act on. No address is included. */
function explain(e: unknown): FetchError {
  if (e instanceof FetchError) return e; const code = (e as NodeJS.ErrnoException).code ?? '';
  if ((e as Error).name === 'TimeoutError') return new FetchError('The download took too long', true);
  if (/CERT|SSL|TLS|SELF_SIGNED|UNABLE_TO/.test(code)) return new FetchError('The site has no valid security certificate');
  return new FetchError('The connection to the site failed', true);
}

async function follow(start: URL, plain: boolean, net: Network, budget: Budget, signal: AbortSignal): Promise<Picture> {
  let u = start;
  for (let hops = 0; ; hops++) {
    const r = await open(u, plain, net, signal); const s = r.statusCode ?? 0;
    try {
      if ([301, 302, 303, 307, 308].includes(s) && r.headers.location) {
        if (hops >= REDIRECTS) throw new FetchError('The address redirects too many times');
        try { u = new URL(r.headers.location, u); } catch { throw new FetchError('The site sent an unsafe redirect, so it was not followed'); }
        continue;
      }
      if (s !== 200) throw new FetchError(s === 404 || s === 410 ? 'The picture is no longer there' : s === 401 || s === 403 ? 'The site does not allow this picture to be downloaded' : `The site answered with error ${s}`, s === 429 || s >= 500);
      const bytes = await read(r, budget); const p = await judge(bytes).catch((e) => { budget.left += bytes.length; throw e; }); return p;
    } finally { r.destroy(); }
  }
}

/** Uses https. Plain http is tried afterwards, and only for addresses that the page itself wrote that way. */
export async function fetchPicture(address: string, o: FetchOptions = {}): Promise<Picture> {
  const u = new URL(address); const net = o.network ?? NETWORK; const budget = o.budget ?? { left: LIMITS.remoteFileBytes };
  const plain = u.protocol === 'http:'; const tries = [u]; if (plain && (u.port === '' || u.port === '80')) { const s = new URL(u); s.protocol = 'https:'; s.port = ''; tries.unshift(s); }
  let last: FetchError | null = null; const end = Date.now() + TOTAL_MS; tries.push(u);
  for (const [i, t] of tries.entries()) {
    // A dropped connection gets one more chance. Other failures do not.
    if (i === tries.length - 1) { if (!last?.again || Date.now() > end - 15000) break; await new Promise((r) => { setTimeout(r, 700); }); o.signal?.throwIfAborted(); }
    const limit = AbortSignal.timeout(TOTAL_MS); const signal = o.signal ? AbortSignal.any([o.signal, limit]) : limit;
    try { return await follow(t, plain, net, budget, signal); } catch (e) {
      o.signal?.throwIfAborted(); last = explain(limit.aborted ? limit.reason : e);
    }
  }
  throw last!;
}
