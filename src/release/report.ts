/** The audit report for people, built from the same data as the JSON file. */
import type { ReleaseReport } from '../contracts/types.ts';

const esc = (s: string): string => s.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]!);
const WORD = { pass: 'Pass', fail: 'Fail', blocked: 'Blocked', reviewed: 'Accepted' } as const;
const GROUP = ['Import', 'Code quality', 'Content and links', 'Images and media', 'Appearance', 'Editing', 'Behavior and speed', 'Final ZIP'];

export function reportHtml(r: ReleaseReport): string {
  const row = (c: ReleaseReport['checks'][number]): string => `<tr><th scope="row">${esc(c.title)}</th><td><span class="s ${c.status}">${WORD[c.status]}</span></td><td>${esc(c.summary)}${c.findings.length ? `<details><summary>${c.findings.length} ${c.findings.length === 1 ? 'note' : 'notes'}</summary><ul>${c.findings.slice(0, 200).map((f) => `<li>${f.severity === 'error' ? '<strong>Problem</strong> ' : ''}${esc(f.message)}${f.file ? ` <code>${esc(f.file)}${f.line ? `:${f.line}` : ''}</code>` : ''}</li>`).join('')}</ul>${c.findings.length > 200 ? '<p>The full list is in report.json.</p>' : ''}</details>` : ''}</td><td class="n">${(c.durationMs / 1000).toFixed(1)} s</td></tr>`;
  const n = (s: string): number => r.checks.filter((c) => c.status === s).length;
  return `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>${esc(r.project)} audit report</title><style>
:root{color-scheme:light dark;--ink:#1c2321;--soft:#5a6663;--line:#d5dbd8;--bg:#fbfcfb;--pass:#1d6b45;--fail:#a92a1f;--hold:#85570a}
@media(prefers-color-scheme:dark){:root{--ink:#e8eeeb;--soft:#a3b0ab;--line:#38423e;--bg:#151a18;--pass:#7fd3a6;--fail:#ff9d92;--hold:#f0c067}}
body{font:16px/1.5 system-ui,sans-serif;color:var(--ink);background:var(--bg);max-width:68rem;margin:0 auto;padding:2rem 1.25rem 4rem}h1{font-size:1.75rem;margin:0}h2{font-size:1.15rem;margin:2.25rem 0 .25rem}
.v{font-size:1.15rem;margin:.5rem 0}table{width:100%;border-collapse:collapse}th,td{text-align:left;vertical-align:top;padding:.6rem .75rem .6rem 0;border-top:1px solid var(--line);font-weight:400}tr>th{width:26%;font-weight:600}.n{text-align:right;color:var(--soft);white-space:nowrap}
.s{font-weight:600;white-space:nowrap}.pass{color:var(--pass)}.fail{color:var(--fail)}.blocked,.reviewed{color:var(--hold)}code{font-size:.85em;overflow-wrap:anywhere}li{overflow-wrap:anywhere}details{margin-top:.35rem}summary{cursor:pointer;color:var(--soft)}
@media(max-width:40rem){tr{display:block;border-top:1px solid var(--line);padding:.6rem 0}th,td{display:block;border:0;padding:.1rem 0;width:auto!important}.n{text-align:left}}</style>
<h1>${esc(r.project)}</h1><p class="v">${r.ready ? '<span class="s pass">Ready to install.</span> Every required check passed.' : `<span class="s fail">Not ready.</span> ${n('fail')} failed and ${n('blocked')} could not run. No theme ZIP was made.`}</p>
<p>${n('pass')} passed, ${n('reviewed')} accepted with a written reason, ${n('fail')} failed, ${n('blocked')} blocked. Finished ${esc(new Date(r.finishedAt).toUTCString())}.</p>
${GROUP.map((g, i) => { const l = r.checks.filter((c) => c.gate === i); return l.length ? `<h2>${g}</h2><table><tbody>${l.map(row).join('')}</tbody></table>` : ''; }).join('')}
${r.artifacts.length ? `<h2>Files</h2><table><tbody>${r.artifacts.map((a) => `<tr><th scope="row">${esc(a.file)}</th><td>${(a.bytes / 1024).toFixed(0)} KB</td><td><code>${a.sha256}</code></td></tr>`).join('')}</tbody></table>` : ''}
<h2>Tested with</h2><p>${Object.entries(r.tools).map(([k, v]) => `${esc(k)} ${esc(v)}`).join(', ')}.</p></html>`;
}
