/** node scripts/draft.ts <output folder> <picture...>. Makes editable HTML pages from pictures of page designs. */
import fs from 'node:fs/promises';
import path from 'node:path';
import { scanDirectory } from '../src/core/intake/scan.ts';
import { draftSite } from '../src/image/design.ts';
import { CACHE_DIR } from '../src/paths.ts';

const [out, ...pictures] = process.argv.slice(2);
if (!out || !pictures.length) { console.error('Usage: npm run draft -- <output folder> <picture...>'); process.exit(2); }
const to = path.resolve(out); if ((await fs.readdir(to).catch(() => [])).length) { console.error(`${to} is not empty. Choose a new folder.`); process.exit(2); }
const work = path.join(CACHE_DIR, `draft-${process.pid}`); await fs.mkdir(work, { recursive: true });
try {
  const copies: string[] = []; for (const p of pictures) { const c = path.join(work, path.basename(p)); await fs.copyFile(p, c); copies.push(c); }
  const scan = await scanDirectory(work); if (scan.status !== 'clean') { console.error(`The malware scan did not pass: ${scan.status}. The pictures were not opened.`); process.exitCode = 1; }
  else { await fs.mkdir(to, { recursive: true }); const d = await draftSite(copies, to); for (const p of d.pages) console.log(`${p.file}  from ${p.from}, ${p.words} words`); for (const f of d.findings) console.log(`check: ${f.message}. ${f.fix ?? ''}`); console.log(to); }
} finally { await fs.rm(work, { recursive: true, force: true }); }
