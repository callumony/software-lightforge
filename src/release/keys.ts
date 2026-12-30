/** Copies, restores and replaces the signing key. Sites only accept updates that are signed with the key of the theme they have. */
import { createCipheriv, createDecipheriv, createPrivateKey, createPublicKey, generateKeyPairSync, randomBytes, scryptSync, sign } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { HOME } from '../paths.ts';
import { KEY_FILE, passphrase, verifyText } from './package.ts';

/** An old key names the next one, so that sites with an old version of a theme accept the new key. */
export interface KeyChange { from: string; to: string; date: string; signature: string }

/** The last released version of each theme. */
export const RELEASED_FILE = path.join(HOME, 'released.json');
const CHANGES_FILE = path.join(path.dirname(KEY_FILE), 'changes.json');
const FORMAT = 'liteforge-key-backup-1';
const statement = (c: Omit<KeyChange, 'signature'>): string => `liteforge-key-change-1\n${c.from}\n${c.to}\n${c.date}`;
const publicOf = (pem: string): string => { const k = createPrivateKey(pem); if (k.asymmetricKeyType !== 'ed25519') throw new Error('This is not a Liteforge signing key'); return createPublicKey(k).export({ type: 'spki', format: 'der' }).subarray(-32).toString('base64'); };
const derive = (password: string, salt: Buffer): Buffer => scryptSync(password, salt, 32, { N: 2 ** 17, r: 8, p: 1, maxmem: 256 * 1024 * 1024 });
/** Writes the whole file or nothing. */
const write = (file: string, text: string): void => { fs.mkdirSync(path.dirname(file), { recursive: true, mode: 0o700 }); const tmp = `${file}.${randomBytes(4).toString('hex')}.tmp`; fs.writeFileSync(tmp, text, { mode: 0o600, flag: 'wx' }); fs.renameSync(tmp, file); };

export const hasKey = (): boolean => fs.existsSync(KEY_FILE);
export function keyChanges(): KeyChange[] { return fs.existsSync(CHANGES_FILE) ? JSON.parse(fs.readFileSync(CHANGES_FILE, 'utf8')) as KeyChange[] : []; }
/** Whether signed key changes lead from one key to another. */
export function leadsTo(from: string, to: string, changes = keyChanges()): boolean {
  let at = from; const seen = new Set<string>();
  while (at !== to) { const next = seen.has(at) ? undefined : changes.find((c) => c.from === at && verifyText(statement(c), c.signature, at)); if (!next) return false; seen.add(at); at = next.to; }
  return true;
}

/** Writes an encrypted copy of the key, the key changes and the list of released versions. Returns the password. */
export function backupKey(out: string): string {
  if (!hasKey()) throw new Error('There is no signing key yet. The first build makes one.');
  if (fs.existsSync(out)) throw new Error(`${out} already exists. Choose another file name.`);
  const read = (f: string): string => (fs.existsSync(f) ? fs.readFileSync(f, 'utf8') : '');
  const password = passphrase(); const salt = randomBytes(16); const iv = randomBytes(12);
  const c = createCipheriv('aes-256-gcm', derive(password, salt), iv); c.setAAD(Buffer.from(FORMAT));
  const data = Buffer.concat([c.update(JSON.stringify({ key: read(KEY_FILE), changes: read(CHANGES_FILE), released: read(RELEASED_FILE) }), 'utf8'), c.final()]);
  fs.mkdirSync(path.dirname(path.resolve(out)), { recursive: true });
  fs.writeFileSync(out, `${JSON.stringify({ format: FORMAT, about: 'Encrypted copy of a Liteforge signing key. Restore it with: liteforge key restore <this file>', salt: salt.toString('base64'), iv: iv.toString('base64'), tag: c.getAuthTag().toString('base64'), data: data.toString('base64') }, null, 1)}\n`, { mode: 0o600, flag: 'wx' });
  return password;
}

/** Puts a copy back. A different key that is already here is only replaced on request, and is kept next to the new one. */
export function restoreKey(file: string, password: string, replace: boolean): 'same' | 'restored' {
  let raw: { format?: string; salt: string; iv: string; tag: string; data: string };
  try { raw = JSON.parse(fs.readFileSync(file, 'utf8')); } catch (e) { throw new Error((e as NodeJS.ErrnoException).code === 'ENOENT' ? `There is no file ${file}` : 'This is not a copy of a Liteforge signing key'); }
  if (raw.format !== FORMAT) throw new Error('This is not a copy of a Liteforge signing key');
  let copy: { key: string; changes: string; released: string };
  try {
    const d = createDecipheriv('aes-256-gcm', derive(password.trim(), Buffer.from(raw.salt, 'base64')), Buffer.from(raw.iv, 'base64'), { authTagLength: 16 }); d.setAAD(Buffer.from(FORMAT)); d.setAuthTag(Buffer.from(raw.tag, 'base64'));
    copy = JSON.parse(Buffer.concat([d.update(Buffer.from(raw.data, 'base64')), d.final()]).toString('utf8'));
  } catch { throw new Error('The password is wrong or the file is damaged'); }
  const key = publicOf(copy.key); const same = hasKey() && publicOf(fs.readFileSync(KEY_FILE, 'utf8')) === key;
  if (hasKey() && !same) {
    if (!replace) throw new Error('This computer already has another signing key. Themes released with it could not be updated from here any more. To use the copy anyway, run the command again with --replace.');
    fs.renameSync(KEY_FILE, path.join(path.dirname(KEY_FILE), `replaced-${Date.now()}.pem`));
  }
  if (!same) write(KEY_FILE, copy.key);
  if (copy.changes && (!same || !fs.existsSync(CHANGES_FILE))) write(CHANGES_FILE, copy.changes);
  // Versions released on this computer count too, so only missing themes are added.
  if (copy.released) write(RELEASED_FILE, JSON.stringify({ ...JSON.parse(copy.released), ...(fs.existsSync(RELEASED_FILE) ? JSON.parse(fs.readFileSync(RELEASED_FILE, 'utf8')) : {}) }, null, 1));
  return same ? 'same' : 'restored';
}

/** Makes a new key. The old one signs a statement that names it, which every later update carries. */
export function changeKey(): void {
  if (!hasKey()) throw new Error('There is no signing key yet. The first build makes one.');
  const old = fs.readFileSync(KEY_FILE, 'utf8'); const next = generateKeyPairSync('ed25519').privateKey.export({ type: 'pkcs8', format: 'pem' }) as string;
  const c = { from: publicOf(old), to: publicOf(next), date: new Date().toISOString() };
  // A change that was interrupted before the new key was written leads nowhere.
  const changes = [...keyChanges().filter((x) => x.from !== c.from), { ...c, signature: sign(null, Buffer.from(statement(c)), old).toString('base64') }];
  // The old key stays until the new one is written, so a crash in between loses nothing.
  fs.copyFileSync(KEY_FILE, path.join(path.dirname(KEY_FILE), `replaced-${Date.now()}.pem`), fs.constants.COPYFILE_EXCL);
  write(CHANGES_FILE, JSON.stringify(changes, null, 1)); write(KEY_FILE, next);
}
