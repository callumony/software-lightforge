/**
 * Builds WordPress JavaScript: <root>/src/<name>/{index,view}.{js,jsx} to <root>/build/<name>/ plus index.asset.php.
 * @wordpress/* imports become wp.* globals, so nothing from WordPress is bundled.
 * A worker.js is built the same way. Its version also changes with words.gz, which it loads with the same query.
 * Usage: node scripts/build-wp.ts [root ...] [--only name]
 */
import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';
import esbuild, { type Plugin } from 'esbuild';
import { REPO_ROOT } from '../src/paths.ts';

const camel = (s: string) => s.replace(/-([a-z])/g, (_, c: string) => c.toUpperCase());

function wpExternals(deps: Set<string>): Plugin {
  return {
    name: 'wp-externals',
    setup(b) {
      b.onResolve({ filter: /^@wordpress\// }, (a) => {
        const name = a.path.slice('@wordpress/'.length);
        deps.add(`wp-${name}`);
        return { path: name, namespace: 'wp' };
      });
      b.onLoad({ filter: /.*/, namespace: 'wp' }, (a) => ({ contents: `module.exports = window.wp[${JSON.stringify(camel(a.path))}];`, loader: 'js' }));
    },
  };
}

export async function buildWp(root: string, only?: string): Promise<string[]> {
  const src = path.join(root, 'src');
  const built: string[] = [];
  const names = fs.existsSync(src) ? fs.readdirSync(src, { withFileTypes: true }).filter((d) => d.isDirectory() && (!only || d.name === only)).map((d) => d.name) : [];
  await Promise.all(names.map(async (name) => {
    const out = path.join(root, 'build', name);
    fs.rmSync(out, { recursive: true, force: true });
    fs.mkdirSync(out, { recursive: true });
    for (const entry of ['index', 'view', 'editor', 'worker']) {
      const file = ['jsx', 'js'].map((e) => path.join(src, name, `${entry}.${e}`)).find((f) => fs.existsSync(f));
      if (!file) continue;
      const deps = new Set<string>();
      const jsx = file.endsWith('.jsx');
      const r = await esbuild.build({
        entryPoints: [file], bundle: true, minify: true, format: 'iife', target: 'es2020', write: false, outdir: out, legalComments: 'none',
        tsconfigRaw: '{}', jsx: 'transform', jsxFactory: 'lfEl', jsxFragment: 'lfFrag', inject: jsx ? [path.join(REPO_ROOT, 'scripts/wp-jsx-shim.js')] : [], plugins: [wpExternals(deps)], loader: { '.js': 'js' },
      });
      for (const f of r.outputFiles) fs.writeFileSync(path.join(out, path.basename(f.path)), f.contents);
      const words = path.join(src, name, 'words.gz');
      const hash = createHash('sha256').update(r.outputFiles.map((f) => f.hash).join('')).update(entry === 'worker' && fs.existsSync(words) ? fs.readFileSync(words) : '').digest('hex').slice(0, 16);
      fs.writeFileSync(path.join(out, `${entry}.asset.php`), `<?php return array( 'dependencies' => array( ${[...deps].sort().map((d) => `'${d}'`).join(', ')} ), 'version' => '${hash}' );\n`);
    }
    for (const f of fs.readdirSync(path.join(src, name))) if (/^(block\.json|style\.css|render\.php|NOTICE\.txt|LICENSE-words\.txt|words\.gz)$/.test(f)) fs.copyFileSync(path.join(src, name, f), path.join(out, f));
    // Browsers keep a stylesheet until its version changes.
    const style = path.join(out, 'style.css');
    const block = path.join(out, 'block.json');
    if (fs.existsSync(style) && fs.existsSync(block)) fs.writeFileSync(block, `${JSON.stringify({ ...JSON.parse(fs.readFileSync(block, 'utf8')), version: createHash('sha256').update(fs.readFileSync(style)).digest('hex').slice(0, 16) }, null, '\t')}\n`);
    built.push(name);
  }));
  return built.sort();
}

if (process.argv[1] && path.resolve(process.argv[1]) === path.resolve(import.meta.filename)) {
  const args = process.argv.slice(2);
  const i = args.indexOf('--only');
  const only = i >= 0 ? args.splice(i, 2)[1] : undefined;
  for (const root of args.length ? args : [path.join(REPO_ROOT, 'wp/site-tools')]) console.log(`${path.basename(root)}: ${(await buildWp(path.resolve(root), only)).join(', ')}`);
}
