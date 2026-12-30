/** node scripts/wp.ts <env id> <wp-cli arguments>. Runs WP-CLI inside a disposable environment. */
import { getSite, wp } from '../src/verify/env.ts';

const [id, ...args] = process.argv.slice(2);
const site = getSite(id ?? '');
if (!site) throw new Error('Usage: node scripts/wp.ts <env id> <wp-cli arguments>');
const r = await wp(site, args);
process.stdout.write(r.stdout);
process.stderr.write(r.stderr);
process.exitCode = r.code ?? 1;
