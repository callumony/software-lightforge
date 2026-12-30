/** node scripts/check-editor.ts <env id> [--journey]. Opens every page in the editor and optionally runs the owner's journey on Home, then restores it. */
import { adminContext, launchBrowser } from '../src/verify/browser.ts';
import { openAndCheck, ownerJourney } from '../src/verify/editor.ts';
import { debugIssues, getSite, wpOk } from '../src/verify/env.ts';

const site = getSite(process.argv[2] ?? '');
if (!site) throw new Error('Usage: node scripts/check-editor.ts <env id> [--journey]');
const pages = JSON.parse(await wpOk(site, ['post', 'list', '--post_type=page', '--post_status=publish,draft', '--fields=ID,post_title', '--format=json', `--meta_key=_${(await wpOk(site, ['option', 'get', 'stylesheet'])).replace(/-/g, '_')}_page`])) as { ID: number; post_title: string }[];
const browser = await launchBrowser();
try {
  const ctx = await adminContext(browser, site);
  if (!process.argv.includes('--only-journey')) for (const p of pages) { const r = await openAndCheck(ctx, site, p.ID); console.log(`${r.problems.length ? 'FAIL' : 'ok  '} ${r.title} ${r.blocks} blocks, content ${r.unchanged ? 'unchanged' : 'CHANGED'} on open`, r.problems); if (r.problems.length) process.exitCode = 1; }
  if (process.argv.some((a) => a.endsWith('journey'))) {
    // Works on a copy so an interrupted run never leaves edits on a real page.
    const home = await wpOk(site, ['option', 'get', 'page_on_front']);
    const copy = Number(await wpOk(site, ['post', 'create', '-', '--post_type=page', '--post_status=publish', '--post_title=Journey copy', '--page_template=page-full-width', '--porcelain'], await wpOk(site, ['post', 'get', home, '--field=post_content'])));
    console.log(`Copy is page ${copy}`);
    const images = JSON.parse(await wpOk(site, ['post', 'list', '--post_type=attachment', '--post_mime_type=image/webp', '--fields=ID', '--format=json'])) as { ID: number }[];
    const j = await ownerJourney(ctx, site, copy, images[0]!.ID, 'https://example.com/booking', process.env.SHOTS, (s) => console.log(`${s.ok ? 'ok  ' : 'FAIL'} ${s.step}: ${s.detail}`)).finally(() => wpOk(site, ['post', 'delete', String(copy), '--force']));
    if (j.steps.some((s) => !s.ok)) process.exitCode = 1;
  }
} finally { await browser.close(); }
const log = debugIssues(site);
if (log.length) { console.log('PHP log:', log.slice(0, 5)); process.exitCode = 1; }
