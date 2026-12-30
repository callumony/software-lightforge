/**
 * Runs the tests. Usage: node scripts/test.ts [unit] [image] [exporters] [integration] [negative] [site-tools]
 * Without arguments: type check, then every group. The groups after "unit" need `npm run setup` first.
 */
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { REPO_ROOT } from '../src/paths.ts';

const all = ['unit', 'image', 'exporters', 'integration', 'negative', 'site-tools'];
const asked = process.argv.slice(2);
const unknown = asked.filter((a) => !all.includes(a));
if (unknown.length) { console.error(`Unknown group: ${unknown.join(', ')}. Use ${all.join(', ')}.`); process.exit(2); }
const run = (name: string, args: string[]): boolean => { console.log(`\n== ${name}`); return spawnSync(process.execPath, args, { cwd: REPO_ROOT, stdio: 'inherit' }).status === 0; };
const failed: string[] = [];
const tsc = path.join('node_modules', 'typescript', 'bin', 'tsc');
if (!run('types', [tsc, '--noEmit']) || !run('types of the site feature tests', [tsc, '-p', 'tests/site-tools'])) failed.push('types');
for (const group of asked.length ? asked : all) {
  const files = fs.readdirSync(path.join(REPO_ROOT, 'tests', group)).filter((f) => f.endsWith('.test.ts')).map((f) => `tests/${group}/${f}`);
  // Feature tests each own a WordPress site, so they run one at a time to keep the PC usable.
  if (!run(group, ['--test', `--test-concurrency=${group === 'unit' ? 4 : 1}`, ...files])) failed.push(group);
}
console.log(failed.length ? `\nFailed: ${failed.join(', ')}` : '\nAll passed');
process.exitCode = failed.length ? 1 : 0;
