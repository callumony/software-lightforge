/** Deterministic archives, integrity sealing and an encrypted copy. */
import { createCipheriv, createHash, createHmac, generateKeyPairSync, pbkdf2Sync, randomBytes, randomInt, createPrivateKey, createPublicKey, sign, verify } from 'node:crypto';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import { pipeline } from 'node:stream/promises';
import { ZipFile } from 'yazl';
import { HOME } from '../paths.ts';

export const listFiles = async (dir: string): Promise<string[]> => (await fsp.readdir(dir, { withFileTypes: true, recursive: true })).filter((e) => e.isFile()).map((e) => path.relative(dir, path.join(e.parentPath, e.name)).split(path.sep).join('/')).sort();

export async function hashFile(file: string): Promise<string> { const h = createHash('sha256'); await pipeline(fs.createReadStream(file), h); return h.digest('hex'); }

/** Sorted entries, fixed dates and modes: the same input always gives the same bytes. */
export async function zipDir(dir: string, out: string, root: string): Promise<{ sha256: string; bytes: number; files: number }> {
  const zip = new ZipFile();
  const files = await listFiles(dir);
  const mtime = new Date(1980, 0, 1);
  const already = /\.(webp|png|jpe?g|gif|avif|woff2?|zip|mp4|webm|mp3|pdf)$/i;
  for (const f of files) zip.addFile(path.join(dir, ...f.split('/')), root ? `${root}/${f}` : f, { mtime, mode: 0o100644, compress: !already.test(f), forceDosTimestamp: true });
  zip.end();
  await fsp.mkdir(path.dirname(out), { recursive: true });
  await pipeline(zip.outputStream, fs.createWriteStream(out));
  return { sha256: await hashFile(out), bytes: (await fsp.stat(out)).size, files: files.length };
}

export const KEY_FILE = path.join(HOME, 'keys', 'signing.pem');
/** One signing key per Liteforge install. It only leaves this computer as an encrypted copy that the owner asks for. */
function signingKey(): { privateKey: string; publicKey: string } {
  const file = KEY_FILE;
  if (!fs.existsSync(file)) {
    fs.mkdirSync(path.dirname(file), { recursive: true, mode: 0o700 });
    fs.writeFileSync(file, generateKeyPairSync('ed25519').privateKey.export({ type: 'pkcs8', format: 'pem' }), { mode: 0o600, flag: 'wx' });
  }
  const privateKey = fs.readFileSync(file, 'utf8');
  return { privateKey, publicKey: createPublicKey(createPrivateKey(privateKey)).export({ type: 'spki', format: 'der' }).subarray(-32).toString('base64') };
}

export const publicKey = (): string => signingKey().publicKey;
export const signText = (text: string): { signature: string; publicKey: string } => { const k = signingKey(); return { signature: sign(null, Buffer.from(text), k.privateKey).toString('base64'), publicKey: k.publicKey }; };
export const verifyText = (text: string, signature: string, publicKey: string): boolean => verify(null, Buffer.from(text), createPublicKey({ key: Buffer.concat([Buffer.from('302a300506032b6570032100', 'hex'), Buffer.from(publicKey, 'base64')]), format: 'der', type: 'spki' }), Buffer.from(signature, 'base64'));

/** Writes integrity.json: a signed list of every file, which the theme's health check compares with the installed copy. */
export async function seal(dir: string, version: string): Promise<{ files: number; publicKey: string }> {
  const files = (await listFiles(dir)).filter((f) => f !== 'integrity.json');
  const hashes: Record<string, string> = {};
  for (const f of files) hashes[f] = await hashFile(path.join(dir, ...f.split('/')));
  const body = JSON.stringify(hashes);
  const { signature, publicKey } = signText(`${version}\n${body}`);
  await fsp.writeFile(path.join(dir, 'integrity.json'), `${JSON.stringify({ format: 1, version, algorithm: 'ed25519-sha256', publicKey, signature, files: hashes }, null, '\t')}\n`);
  return { files: files.length, publicKey };
}

const WORDS = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
export const passphrase = (): string => Array.from({ length: 5 }, () => Array.from({ length: 5 }, () => WORDS[randomInt(WORDS.length)]).join('')).join('-');

/**
 * Wraps one file in a ZIP encrypted with WinZip AES-256 (AE-2), which 7-Zip, WinRAR and WinZip can open.
 * The format fixes PBKDF2 at 1,000 rounds, so the password must be long and random. `passphrase()` gives about 145 bits.
 */
export async function encryptedZip(file: string, out: string, password: string): Promise<void> {
  const data = await fsp.readFile(file);
  if (data.length > 0xfff00000) throw new Error('The archive is too large to encrypt');
  const salt = randomBytes(16);
  const keys = pbkdf2Sync(password, salt, 1000, 66, 'sha1');
  // The format uses AES in counter mode with a little-endian counter, so build the keystream from single blocks.
  const ecb = createCipheriv('aes-256-ecb', keys.subarray(0, 32), null).setAutoPadding(false);
  const counters = Buffer.alloc(Math.ceil(data.length / 16) * 16);
  for (let i = 0; i < counters.length / 16; i++) counters.writeUInt32LE(i + 1, i * 16);
  const stream = ecb.update(counters);
  const body = Buffer.allocUnsafe(data.length);
  for (let i = 0; i < data.length; i++) body[i] = data[i]! ^ stream[i]!;
  const mac = createHmac('sha1', keys.subarray(32, 64)).update(body).digest().subarray(0, 10);
  const payload = Buffer.concat([salt, keys.subarray(64, 66), body, mac]);
  const name = Buffer.from(path.basename(file));
  const extra = Buffer.from([0x01, 0x99, 7, 0, 2, 0, 0x41, 0x45, 3, 0, 0]);
  const common = Buffer.alloc(26);
  common.writeUInt16LE(51, 0); common.writeUInt16LE(1, 2); common.writeUInt16LE(99, 4); common.writeUInt16LE(0, 6); common.writeUInt16LE(33, 8); common.writeUInt32LE(0, 10);
  common.writeUInt32LE(payload.length, 14); common.writeUInt32LE(data.length, 18); common.writeUInt16LE(name.length, 22); common.writeUInt16LE(extra.length, 24);
  const local = Buffer.concat([Buffer.from('504b0304', 'hex'), common, name, extra]);
  const central = Buffer.concat([Buffer.from('504b0102', 'hex'), Buffer.from([51, 0]), common, Buffer.alloc(14), name, extra]);
  const end = Buffer.alloc(22);
  end.write('504b0506', 0, 'hex'); end.writeUInt16LE(1, 8); end.writeUInt16LE(1, 10); end.writeUInt32LE(central.length, 12); end.writeUInt32LE(local.length + payload.length, 16);
  await fsp.writeFile(out, Buffer.concat([local, payload, central, end]));
}
