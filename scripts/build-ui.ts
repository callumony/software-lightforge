/** Builds the app interface and checks its size. The feature list comes from the feature modules themselves. */
import fs from 'node:fs/promises';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { build } from 'vite';
import { REPO_ROOT } from '../src/paths.ts';

const LIMIT = 200 * 1024;
const dir = path.join(REPO_ROOT, 'wp/site-tools/modules');
const features = [];
for (const id of (await fs.readdir(dir)).sort()) {
  const files = (await fs.readdir(path.join(dir, id))).filter((f) => f.endsWith('.php')); const all = (await Promise.all(files.map((f) => fs.readFile(path.join(dir, id, f), 'utf8')))).join('\n');
  const said = (fn: string): string | undefined => new RegExp(`function ${fn}\\(\\): string \\{\\s*return __\\(\\s*(['"])((?:\\\\.|(?!\\1).)*)\\1`).exec(all)?.[2]?.replace(/\\(.)/g, '$1');
  const title = said('title'); const description = said('description');
  if (!title || !description) { console.warn(`${id} is left out: no title or description yet`); continue; }
  features.push({ id, title, description });
}
await fs.writeFile(path.join(REPO_ROOT, 'src/ui/features.json'), `${JSON.stringify(features, null, 1)}\n`);
await build({ configFile: path.join(REPO_ROOT, 'src/ui/vite.config.ts'), logLevel: 'warn' });
const out = path.join(REPO_ROOT, 'dist/ui/assets'); let js = 0; let css = 0;
for (const f of await fs.readdir(out)) { const n = gzipSync(await fs.readFile(path.join(out, f))).length; if (f.endsWith('.js')) js += n; else if (f.endsWith('.css')) css += n; }
console.log(`${features.length} features. JavaScript ${(js / 1024).toFixed(1)} KB compressed, CSS ${(css / 1024).toFixed(1)} KB. The JavaScript limit is ${LIMIT / 1024} KB.`);
if (js > LIMIT) { console.error('The app is over its size limit'); process.exitCode = 1; }
