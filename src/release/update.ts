/** What installed themes need to update themselves: a signed description of the release and instructions for the owner. */
import fs from 'node:fs/promises';
import type { ProjectSettings } from '../contracts/types.ts';
import { parseUpdateAddress } from '../core/update-address.ts';
import { HOME } from '../paths.ts';
import { keyChanges, leadsTo, RELEASED_FILE } from './keys.ts';
import { publicKey, signText } from './package.ts';

export const MANIFEST = 'update.json';
export const HOW_TO = 'HOW-TO-UPDATE.txt';
/** The theme refuses larger packages. */
const MAX_PACKAGE = 500 * 1024 * 1024;

type Released = Record<string, { version: string; sha256: string; at: string; publicKey: string }>;
async function released(): Promise<Released> {
  const text = await fs.readFile(RELEASED_FILE, 'utf8').catch((e: NodeJS.ErrnoException) => { if (e.code === 'ENOENT') return '{}'; throw e; });
  try { return JSON.parse(text) as Released; } catch { throw new Error(`The list of released versions cannot be read. Repair or delete ${RELEASED_FILE}`); }
}

/** Compares versions such as 1.2 and 1.10.0. */
export function compareVersions(a: string, b: string): number {
  const x = a.split('.').map(Number); const y = b.split('.').map(Number);
  for (let i = 0; i < Math.max(x.length, y.length); i++) { const d = (x[i] ?? 0) - (y[i] ?? 0); if (d) return Math.sign(d); }
  return 0;
}

/** Says why a release could not reach the sites that have an earlier version. Checked before the long work starts. */
export async function updateProblem(s: ProjectSettings): Promise<string> {
  if (!s.updateAddress) return '';
  if (!parseUpdateAddress(s.updateAddress)) return 'The update address in Customize cannot be used. Enter an address that starts with https:// and ends with .json, or the address of a GitHub repository.';
  const last = (await released())[s.slug]; if (!last) return '';
  if (compareVersions(s.version, last.version) <= 0) return `Version ${last.version} of this theme was already released, and sites only install a higher one. Raise the version in Customize, for example to ${last.version.split('.').map((n, i, all) => (i === all.length - 1 ? Number(n) + 1 : n)).join('.')}.`;
  if (!leadsTo(last.publicKey, publicKey())) return `Version ${last.version} was signed with another key, so sites would refuse this one. Restore the earlier key with: liteforge key restore <file>`;
  return '';
}

export interface UpdateInput { settings: ProjectSettings; zip: { file: string; sha256: string; bytes: number }; versions: { requiresWp: string; testedWp: string; requiresPhp: string }; date: string }

/** update.json. The signed part is kept as text, so that every reader checks exactly the same bytes. */
export function updateManifest({ settings: s, zip, versions, date }: UpdateInput): string {
  if (zip.bytes > MAX_PACKAGE) throw new Error('The theme is larger than 500 MB, which sites do not accept as an update. Use smaller images or videos.');
  const signed = JSON.stringify({ theme: s.slug, name: s.name, version: s.version, date, package: zip.file, sha256: zip.sha256, bytes: zip.bytes, requires: versions.requiresWp, tested: versions.testedWp, requiresPhp: versions.requiresPhp, notes: s.releaseNotes.trim() });
  const { signature, publicKey: key } = signText(`liteforge-update-1\n${signed}`);
  return `${JSON.stringify({ format: 1, about: `Update file for the WordPress theme ${s.name} ${s.version}. Upload it together with ${zip.file}. Any change makes it invalid.`, algorithm: 'ed25519', publicKey: key, signature, signed, keyChanges: keyChanges() }, null, '\t')}\n`;
}

export async function rememberRelease({ settings: s, zip, date }: UpdateInput): Promise<void> {
  const all = await released(); all[s.slug] = { version: s.version, sha256: zip.sha256, at: date, publicKey: publicKey() };
  const tmp = `${RELEASED_FILE}.tmp`; await fs.mkdir(HOME, { recursive: true }); await fs.writeFile(tmp, JSON.stringify(all, null, 1)); await fs.rename(tmp, RELEASED_FILE);
}

export function howToUpdate(s: ProjectSettings): string {
  const at = parseUpdateAddress(s.updateAddress); const zip = `${s.slug}.zip`;
  const name = at?.kind === 'manifest' ? decodeURIComponent(new URL(at.address).pathname.split('/').pop()!) : MANIFEST;
  const folder = at?.kind === 'manifest' ? at.address.replace(/[?#].*$/, '').replace(/[^/]*$/, '') : '';
  const publish = at?.kind === 'github'
    ? `3. On GitHub, open ${at.address}/releases/new and create a release with the tag v${s.version}.\n4. Attach both files to it: ${zip} and ${MANIFEST}. Do not rename them.\n5. Publish it as the latest release, not as a draft or pre-release.\n\nIf the repository is private, each site needs a read-only GitHub token. Enter it in\nWordPress under Theme settings, Theme updates.`
    : at ? `3. Upload two files to ${folder}\n   First ${zip}, then ${MANIFEST}${name === MANIFEST ? '' : ` under the name ${name}`}.\n   Replace the files that are there. Do not change them.\n4. Open ${at.address} in a browser. It should show version ${s.version}.`
      : `3. This theme has no update address yet. Two ways to continue:\n   a) Upload ${zip} on the site: Appearance, Themes, Add New Theme, Upload Theme,\n      then choose "Replace installed with uploaded".\n   b) Put ${zip} and ${MANIFEST} in one folder on a web server with https, or in a\n      GitHub release. Then enter the address of ${MANIFEST} or the repository on the site\n      under Theme settings, Theme updates. To build the address into the theme, enter it\n      in Liteforge under Customize, Update address.`;
  return `How to release a new version of ${s.name}
${'='.repeat(34 + s.name.length)}

These files are version ${s.version}.

1. In Liteforge, open Customize and raise the version, for example from 1.0.0 to 1.1.0.
   Write what is new in "What is new", then make the theme again.
2. Take ${zip} and ${MANIFEST} from the same build. They belong together.
${publish}

What happens on the sites
-------------------------
WordPress looks for updates about twice a day. The new version then appears under
Dashboard, Updates and is installed on its own if automatic updates are on. To see it
at once, open Theme settings, Theme updates and choose "Look for updates now".

Each site checks the signature first, saves the version it has, installs the new one and
visits its own pages. If the site stopped working, it puts the old version back.
Pages, media, menus, colors and settings stay as they are.

A change of the first number (1.9 to 2.0) is a large update. Owners can choose to install
those by hand. To take back a release, publish a new one with a higher version.

Keep the signing key safe
-------------------------
Sites only accept updates signed with the key on the computer that made the theme. If the
key is lost, every site needs the next version uploaded by hand once. Save a copy now:

    node bin/liteforge.mjs key backup my-key.json

The command shows a password once. Keep the file and the password in different places.
On another computer:

    node bin/liteforge.mjs key restore my-key.json

If somebody else may have the key, make a new one with "key change", then release a new
version. Sites accept the new key because the old one has signed it.
`;
}
