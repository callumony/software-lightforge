/** Function reference generated from parsed PHP and JavaScript. Missing documentation is an error, not a blank entry. */
import fs from 'node:fs/promises';
import path from 'node:path';
import { parse } from 'acorn';
import { full } from 'acorn-walk';
import { REPO_ROOT, toolDir } from '../paths.ts';
import { PINS } from '../verify/env.ts';
import { run } from '../verify/proc.ts';

interface Doc { text: string; tags: [string, string][] }
interface PhpSymbol { type: string; name: string; namespace: string; class: string; file: string; line: number; visibility: string; params: string[]; returns: string; doc: Doc }
interface Hook { kind: string; name: string; file: string; line: number; doc: Doc }
export interface Gap { file: string; line: number; name: string; problem: string }

const oneLine = (s: string): string => s.replace(/\s+/g, ' ').replace(/\|/g, '\\|').trim();

export async function phpSymbols(dir: string): Promise<{ symbols: PhpSymbol[]; hooks: Hook[]; listeners: Omit<Hook, 'doc'>[] }> {
  const php = path.join(toolDir(PINS.matrix.primary.php), process.platform === 'win32' ? 'php.exe' : 'php');
  const r = await run(php, ['-n', '-d', 'extension_dir=ext', path.join(REPO_ROOT, 'src/release/php/symbols.php'), dir], { timeoutMs: 60000 });
  if (r.code !== 0) throw new Error(`Could not read PHP symbols: ${r.stderr || r.stdout}`);
  return JSON.parse(r.stdout);
}

function checkPhp(s: PhpSymbol, gaps: Gap[]): void {
  const name = s.class ? `${s.class}::${s.name}` : s.name;
  const add = (problem: string): void => { gaps.push({ file: s.file, line: s.line, name, problem }); };
  if (!s.doc.text) { if (!/@inheritdoc/i.test(JSON.stringify(s.doc.tags))) add('No description'); return; }
  if (s.type !== 'function' && s.type !== 'method') return;
  const documented = s.doc.tags.filter(([t]) => t === 'param').map(([, v]) => /(\$\w+)/.exec(v)?.[1]);
  for (const p of s.params) if (!documented.includes(p)) add(`Parameter ${p} is not described`);
  for (const d of documented) if (d && !s.params.includes(d)) add(`${d} is described but is not a parameter`);
  if (!['__construct', '__destruct'].includes(s.name) && !s.doc.tags.some(([t]) => t === 'return')) add('Return value is not described');
}

interface JsSymbol { name: string; file: string; line: number; doc: string }
/** Named top-level and nested function declarations in shipped, readable JavaScript. */
async function jsSymbols(dir: string, files: string[]): Promise<JsSymbol[]> {
  const out: JsSymbol[] = [];
  for (const f of files) {
    const code = await fs.readFile(path.join(dir, f), 'utf8');
    const comments: { value: string; end: number }[] = [];
    const ast = parse(code, { ecmaVersion: 'latest', sourceType: 'script', locations: true, onComment: (block, value, _s, end) => { if (block && value.startsWith('*')) comments.push({ value, end }); } });
    full(ast, (n: any) => {
      if (n.type !== 'FunctionDeclaration' || !n.id) return;
      const c = comments.find((x) => x.end <= n.start && !code.slice(x.end, n.start).trim());
      out.push({ name: n.id.name, file: f, line: n.loc.start.line, doc: oneLine((c?.value ?? '').replace(/^\s*\*+\s?/gm, '').split(/\n\s*@/)[0] ?? '') });
    });
  }
  return out;
}

export interface Reference { markdown: string; gaps: Gap[]; count: number }

export async function functionReference(dir: string, title: string, jsFiles: string[]): Promise<Reference> {
  const { symbols, hooks, listeners } = await phpSymbols(dir);
  const js = await jsSymbols(dir, jsFiles);
  const gaps: Gap[] = [];
  symbols.forEach((s) => checkPhp(s, gaps));
  for (const s of js) if (!s.doc) gaps.push({ file: s.file, line: s.line, name: s.name, problem: 'No description' });
  const custom = hooks.filter((h) => !/^(the_content|the_title|widget_title|the_permalink|wp_|rest_|get_|render_block|post_|sanitize_|plugin_|theme_|upload_|image_|big_|jpeg_|http_|https_|robots_|comment_|pre_|user_|login_|send_|bulk_|manage_|admin_|nav_|document_|trash|untrash|delete_|before_delete_)/.test(h.name));
  const named = new Map<string, Hook>();
  for (const h of custom) { const old = named.get(h.name); if (!old || (!old.doc.text && h.doc.text)) named.set(h.name, h); }
  for (const h of named.values()) if (!h.doc.text) gaps.push({ file: h.file, line: h.line, name: h.name, problem: 'Hook has no description' });

  const md: string[] = [`# ${title}: function reference`, '', 'Generated from the source files. Do not edit by hand.', ''];
  if (named.size) {
    md.push('## Hooks you can use', '', '| Hook | Type | What it does | Where |', '|---|---|---|---|');
    for (const h of [...named.values()].sort((a, b) => a.name.localeCompare(b.name))) md.push(`| \`${h.name}\` | ${h.kind === 'do_action' ? 'Action' : 'Filter'} | ${oneLine(h.doc.text)} | ${h.file}:${h.line} |`);
    md.push('');
  }
  md.push('## Functions and classes', '');
  for (const file of [...new Set(symbols.map((s) => s.file))]) {
    md.push(`### ${file}`, '');
    for (const s of symbols.filter((x) => x.file === file)) {
      if (!['function', 'method'].includes(s.type)) { md.push(`**${s.type} ${s.name}**: ${oneLine(s.doc.text)}`, ''); continue; }
      md.push(`- \`${s.class ? `${s.class}::` : ''}${s.name}( ${s.params.join(', ')} )\`${s.returns ? ` returns \`${s.returns}\`` : ''}${s.visibility === 'public' ? '' : ` (${s.visibility})`}, line ${s.line}. ${oneLine(s.doc.text)}`);
      for (const [t, v] of s.doc.tags) if (t === 'param') md.push(`  - ${oneLine(v).replace(/^(.*?)(\$\w+)\s*/, (_m, type: string, p: string) => `\`${p}\` (${type.trim() || 'mixed'}): `)}`);
    }
    md.push('');
  }
  if (js.length) { md.push('## JavaScript', ''); for (const s of js) md.push(`- \`${s.name}()\`, ${s.file}:${s.line}. ${s.doc}`); md.push(''); }
  if (listeners.length) {
    md.push('## WordPress hooks this code listens to', '', '| Hook | Where |', '|---|---|');
    const by = new Map<string, string[]>();
    for (const l of listeners.filter((x) => x.kind !== 'register_rest_route')) by.set(l.name, [...(by.get(l.name) ?? []), `${l.file}:${l.line}`]);
    for (const [k, v] of [...by].sort((a, b) => a[0].localeCompare(b[0]))) md.push(`| \`${oneLine(k)}\` | ${v.join(', ')} |`);
    md.push('');
  }
  return { markdown: `${md.join('\n').trimEnd()}\n`, gaps, count: symbols.length + js.length + named.size };
}
