/** Lighthouse on phones: three cold runs per template and one warm run. */
import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import type { Finding } from '../contracts/types.ts';
import { wpOk } from '../verify/env.ts';
import { freePort } from '../verify/proc.ts';
import { finding, judge, type Gate } from './gate.ts';

export const LIMITS = { score: 90, lcp: 2500, cls: 0.1, tbt: 200 };
interface Run { score: number; lcp: number; cls: number; tbt: number }
const median = (n: number[]): number => [...n].sort((a, b) => a - b)[Math.floor(n.length / 2)]!;

export const lighthouseGate: Gate = {
  id: 'lighthouse', gate: 6, title: 'Speed on a phone',
  run: async (c) => {
    const s = c.sites.staged!;
    const second = c.build.site.pages.find((p) => !p.isHome);
    const targets: [string, string][] = [['front-page', `${s.url}/`], ...(second ? [['page', `${s.url}${second.route}`] as [string, string]] : []), ['single', await wpOk(s, ['post', 'list', '--post_type=post', '--posts_per_page=1', '--field=url'])], ['404', `${s.url}/this-page-does-not-exist/`]];
    const [{ default: lighthouse }, { chromium }] = await Promise.all([import('lighthouse'), import('playwright')]);
    const port = await freePort();
    const browser = await chromium.launch({ args: [`--remote-debugging-port=${port}`] });
    const out: Finding[] = []; const table: Record<string, unknown>[] = []; const reports = path.join(c.evidence, 'lighthouse');
    await fs.mkdir(reports, { recursive: true });
    try {
      for (const [name, url] of targets) {
        if (!url) continue;
        const go = async (warm: boolean): Promise<Run> => {
          c.signal?.throwIfAborted();
          const r = await lighthouse(url, { port, output: 'json', logLevel: 'silent', onlyCategories: ['performance'], disableStorageReset: warm, ignoreStatusCode: true });
          const a = r?.lhr.audits; const score = r?.lhr.categories.performance?.score;
          if (!r || !a || score === null || score === undefined) throw new Error(`Lighthouse gave no score for ${name}: ${r?.lhr.runtimeError?.message ?? 'no result'}`);
          await fs.writeFile(path.join(reports, `${name}-${warm ? 'warm' : 'cold'}-${table.length}.json`), r.report as string);
          return { score: Math.round(score * 100), lcp: Math.round(a['largest-contentful-paint']!.numericValue!), cls: Number(a['cumulative-layout-shift']!.numericValue!.toFixed(3)), tbt: Math.round(a['total-blocking-time']!.numericValue!) };
        };
        const cold: Run[] = []; for (let i = 0; i < 3; i++) { cold.push(await go(false)); table.push({ template: name, run: `cold ${i + 1}`, ...cold[i] }); }
        table.push({ template: name, run: 'warm', ...(await go(true)) });
        for (const [k, limit] of Object.entries(LIMITS) as [keyof Run, number][]) {
          const v = cold.map((r) => r[k]); const bad = (n: number): boolean => (k === 'score' ? n < limit : n > limit); const mid = median(v); const worst = k === 'score' ? Math.min(...v) : Math.max(...v);
          if (bad(mid)) out.push(finding(`lh_${k}`, `${name}: median ${k} is ${mid}. The limit is ${limit}`)); else if (bad(worst)) out.push(finding(`lh_${k}_worst`, `${name}: one run had ${k} ${worst}. The median ${mid} is within the limit of ${limit}`, { severity: 'warning' }));
        }
      }
    } finally { await browser.close(); }
    const file = path.join(c.evidence, 'lighthouse.json'); await fs.writeFile(file, JSON.stringify({ limits: LIMITS, machine: `${os.cpus()[0]?.model.trim()}, ${os.cpus().length} threads`, runs: table }, null, 1));
    const cold = table.filter((r) => String(r.run).startsWith('cold')) as unknown as Run[];
    return judge(`${targets.length} templates, 3 cold runs each. Lowest score ${Math.min(...cold.map((r) => r.score))}, slowest LCP ${(Math.max(...cold.map((r) => r.lcp)) / 1000).toFixed(1)} s, highest CLS ${Math.max(...cold.map((r) => r.cls))}, highest TBT ${Math.max(...cold.map((r) => r.tbt))} ms`, 'Over the limit', out, [file]);
  },
};
