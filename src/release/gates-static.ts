/** Checks on staged files. None of them runs project code. */
import fs from 'node:fs/promises';
import path from 'node:path';
import sharp from 'sharp';
import type { BlockSpec, Finding } from '../contracts/types.ts';
import { scanDirectory } from '../core/intake/scan.ts';
import { squash, textOf } from '../core/model/dom.ts';
import { REPO_ROOT, toolDir } from '../paths.ts';
import { PINS } from '../verify/env.ts';
import { run, type RunResult } from '../verify/proc.ts';
import { finding, judge, type Gate, type GateContext } from './gate.ts';
import { hashFile, listFiles } from './package.ts';

const exe = process.platform === 'win32' ? '.exe' : '';
const phpDir = (combo: 'primary' | 'minimum'): string => toolDir(PINS.matrix[combo].php);
function php(args: string[], combo: 'primary' | 'minimum' = 'primary', env: Record<string, string> = {}): Promise<RunResult> {
  const d = phpDir(combo);
  return run(path.join(d, `php${exe}`), ['-n', '-d', `extension_dir=${path.join(d, 'ext')}`, '-d', 'extension=mbstring', '-d', 'extension=openssl', '-d', 'memory_limit=2G', ...args], { timeoutMs: 280000, env: { ...process.env, ...env } });
}
const text = (c: GateContext, f: string): Promise<string> => fs.readFile(path.join(c.staged, ...f.split('/')), 'utf8');
/** A page as a visitor gets it, with its shared sections filled in. */
async function pageText(c: GateContext, key: string): Promise<string> {
  let t = await text(c, `content/pages/${key}.html`);
  for (const s of c.build.mapping.shared) if (t.includes(`"ref":${s.id}`)) t = t.replaceAll(new RegExp(`<!-- wp:block \\{"ref":${s.id}\\} /-->`, 'g'), await text(c, `content/shared/${s.slug}.html`));
  return t;
}
const TEXT = /\.(php|js|css|json|html|md|txt|svg|pot|po)$/;
export const npmCli = (name: string): string => path.join(REPO_ROOT, 'node_modules', ...name.split('/'));

/** Every block in a tree. */
export function* blocksIn(list: BlockSpec[]): Generator<BlockSpec> { for (const b of list) { yield b; yield* blocksIn(b.innerBlocks); } }

const scanOutcome = (label: string, s: Awaited<ReturnType<typeof scanDirectory>>) => ({
  status: s.status === 'clean' ? 'pass' as const : s.status === 'infected' ? 'fail' as const : 'blocked' as const,
  summary: s.status === 'clean' ? `${label}: ${s.coverage.files} files clean. ${s.scanner} ${s.engineVersion}, signatures ${s.signatureVersion}` : s.status === 'infected' ? `${label}: malware found` : `${label}: not scanned. ${s.error ?? ''}`,
  findings: s.threats.map((t) => finding('malware', t)),
});

const phpLint = (combo: 'primary' | 'minimum'): Gate => ({
  id: `php-lint-${combo}`, gate: 1, title: `PHP syntax on ${PINS.tools[PINS.matrix[combo].php].version}`,
  run: async (c) => {
    const files = (await listFiles(c.staged)).filter((f) => f.endsWith('.php'));
    const list = path.join(c.evidence, 'php-files.json');
    await fs.writeFile(list, JSON.stringify(files.map((f) => path.join(c.staged, f))));
    // opcache_compile_file is not available everywhere, so ask the tokenizer and parser through php -l in one shell-free batch.
    const out: Finding[] = [];
    for (let i = 0; i < files.length; i += 60) {
      const r = await php(['-l', ...files.slice(i, i + 60).map((f) => path.join(c.staged, f))], combo);
      if (r.code !== 0) for (const m of `${r.stdout}\n${r.stderr}`.matchAll(/(?:Parse|Fatal) error:\s*(.+) in (.+) on line (\d+)/g)) out.push(finding('php_syntax', m[1]!, { file: path.relative(c.staged, m[2]!).split(path.sep).join('/'), line: Number(m[3]) }));
      if (r.code !== 0 && !out.length) throw new Error(r.stderr || r.stdout);
    }
    return judge(`${files.length} files parse`, 'Files with syntax errors', out);
  },
});

const FORBIDDEN = /<!-- wp:(html|freeform|shortcode|missing|legacy-widget|kadence\/html)\b/;
/** Source shortcuts that would make a page look right without being editable. */
export function shortcutFindings(file: string, markup: string): Finding[] {
  const out: Finding[] = [];
  const add = (code: string, message: string, at = 0): void => { out.push(finding(code, message, { file, line: markup.slice(0, at).split('\n').length })); };
  for (const m of markup.matchAll(new RegExp(FORBIDDEN, 'g'))) add('raw_block', `The ${m[1]} block is not allowed`, m.index);
  for (const m of markup.matchAll(/<(script|iframe|object|embed|style|link|base|meta)\b/gi)) add('raw_tag', `A <${m[1]!.toLowerCase()}> tag is inside content`, m.index);
  for (const m of markup.matchAll(/\son[a-z]+\s*=\s*["']/gi)) add('inline_handler', 'An inline event handler is inside content', m.index);
  for (const m of markup.matchAll(/javascript:|data:text\/html|srcdoc/gi)) add('active_url', `${m[0]} is inside content`, m.index);
  for (const m of markup.matchAll(/"[^"]*(?:\\u003c|&lt;)(?:div|section|table|form|header|main|article)\b[^"]*"/gi)) add('encoded_html', 'A block attribute holds encoded page HTML', m.index);
  for (const m of markup.matchAll(/data:image\/[a-z+]+;base64,[A-Za-z0-9+/]{2000,}/g)) add('embedded_image', 'A large image is embedded in the markup', m.index);
  // Text outside any block is what the Classic editor shows.
  let depth = 0; let last = 0;
  for (const m of markup.matchAll(/<!-- (\/)?wp:[\w/-]+(?: \{[\s\S]*?\})? (\/)?-->/g)) {
    if (depth === 0 && markup.slice(last, m.index).trim() && !/^<\?php[\s\S]*\?>$/.test(markup.slice(last, m.index).trim())) add('outside_block', 'Content sits outside any block', last);
    if (m[1]) depth--; else if (!m[2]) depth++;
    last = m.index + m[0].length;
  }
  if (markup.slice(last).trim()) add('outside_block', 'Content sits outside any block', last);
  if (depth !== 0) add('unbalanced', 'Block comments are not balanced');
  return out;
}

const SECRETS: [RegExp, string][] = [
  [/-----BEGIN (?:RSA |EC |OPENSSH |)PRIVATE KEY-----/, 'Private key'], [/\bAKIA[0-9A-Z]{16}\b/, 'AWS access key'], [/\bgh[pousr]_[A-Za-z0-9]{36}\b/, 'GitHub token'], [/\bsk-(?:ant-|proj-)?[A-Za-z0-9_-]{32,}\b/, 'API key'],
  [/\bxox[abps]-[A-Za-z0-9-]{20,}/, 'Slack token'], [/\bAIza[0-9A-Za-z_-]{35}\b/, 'Google API key'], [/\bpat-[a-z]{2}\d-[0-9a-f-]{36}\b/, 'HubSpot token'], [/\bSG\.[\w-]{22}\.[\w-]{43}\b/, 'SendGrid key'], [/(?:password|passwd|secret|api_?key)['"]?\s*(?:=>|=|:)\s*['"][^'"\s$<>{}]{12,}['"]/i, 'Hard-coded credential'],
];
const PRIVATE: [RegExp, string][] = [[/[A-Za-z]:\\{1,2}Users\\{1,2}[\w.-]+/, 'Local folder path'], [/(?:file:\/\/|\/home\/|\/Users\/)[\w.-]+\//, 'Local folder path'], [/https?:\/\/(?:localhost|127\.0\.0\.1)(?::\d+)?/, 'Local address'], [/https:\/\/liteforge\.invalid/, 'Unresolved placeholder']];

export const staticGates: Gate[] = [
  { id: 'scan-input', gate: 0, title: 'Malware scan of the import', run: async (c) => scanOutcome('Import', c.intake.scan) },
  { id: 'scan-staged', gate: 1, title: 'Malware scan of the staged theme', run: async (c) => scanOutcome('Staged theme', await scanDirectory(c.staged, c.signal)) },
  phpLint('primary'), phpLint('minimum'),
  {
    id: 'wpcs', gate: 1, title: 'WordPress Coding Standards',
    run: async (c) => {
      const out: Finding[] = [];
      await fs.mkdir(path.join(REPO_ROOT, '.cache'), { recursive: true });
      const jobs: [string, string][] = [['phpcs.theme.xml', c.staged]];
      const tools = path.join(c.staged, 'site-tools');
      if (await fs.stat(tools).catch(() => null)) jobs.push(['phpcs.features.xml', tools]);
      await Promise.all(jobs.map(async ([std, dir]) => {
        const r = await php([path.join(REPO_ROOT, 'tools/php/vendor/bin/phpcs'), `--standard=${path.join(REPO_ROOT, 'tools/php', std)}`, '--report=json', '-q', `--cache=${path.join(REPO_ROOT, '.cache', `${std}.json`)}`, dir]);
        const at = r.stdout.indexOf('{"totals"');
        if (at < 0) throw new Error(r.stderr || r.stdout.slice(0, 300) || 'phpcs gave no report');
        for (const [f, d] of Object.entries((JSON.parse(r.stdout.slice(at)) as { files: Record<string, { messages: { message: string; line: number; type: string; source: string }[] }> }).files)) for (const m of d.messages) out.push(finding(m.source, m.message, { severity: m.type === 'ERROR' ? 'error' : 'warning', file: path.relative(c.staged, f).split(path.sep).join('/'), line: m.line }));
      }));
      return judge('No errors', 'Coding standard errors', out);
    },
  },
  {
    id: 'phpstan', gate: 1, title: 'PHP static analysis',
    run: async (c) => {
      const r = await php([path.join(REPO_ROOT, 'tools/php/vendor/phpstan/phpstan/phpstan.phar'), 'analyse', '-c', path.join(REPO_ROOT, 'tools/php/phpstan.neon'), '--no-progress', '--error-format=json', c.staged]);
      const at = r.stdout.indexOf('{"totals"');
      if (at < 0) throw new Error(r.stderr.slice(-400) || r.stdout.slice(0, 400));
      const j = JSON.parse(r.stdout.slice(at)) as { files: Record<string, { messages: { message: string; line: number; identifier?: string }[] }>; errors: string[] };
      const out = Object.entries(j.files).flatMap(([f, d]) => d.messages.map((m) => finding(m.identifier ?? 'phpstan', m.message, { file: path.relative(c.staged, f).split(path.sep).join('/'), line: m.line })));
      return judge('No errors at level 6', 'Type errors', [...out, ...j.errors.map((e) => finding('phpstan', e))]);
    },
  },
  {
    id: 'js-css-lint', gate: 1, title: 'JavaScript and CSS lint',
    run: async (c) => {
      const out: Finding[] = [];
      const files = await listFiles(c.staged);
      const js = files.filter((f) => f.endsWith('.js') && !f.includes('/build/'));
      const css = files.filter((f) => f.endsWith('.css') && !f.includes('/build/') && f !== 'style.css');
      const ox = await run(process.execPath, [npmCli('oxlint/bin/oxlint'), '-c', path.join(REPO_ROOT, 'config/oxlint.json'), '--format', 'json', ...js.map((f) => path.join(c.staged, f))], { timeoutMs: 60000 });
      const oj = JSON.parse(ox.stdout.slice(ox.stdout.indexOf('{'))) as { diagnostics: { message: string; severity: string; code: string; filename: string; labels?: { span: { line: number } }[] }[] };
      for (const d of oj.diagnostics) out.push(finding(d.code, d.message, { severity: d.severity === 'error' ? 'error' : 'warning', file: path.relative(c.staged, path.resolve(d.filename)).split(path.sep).join('/'), ...(d.labels?.[0] ? { line: d.labels[0].span.line } : {}) }));
      const { default: stylelint } = await import('stylelint');
      const s = await stylelint.lint({ files: css.map((f) => path.join(c.staged, f).split(path.sep).join('/')), configFile: path.join(REPO_ROOT, 'config/stylelint.json') });
      for (const r of s.results) for (const w of r.warnings) out.push(finding(w.rule, w.text, { severity: w.severity === 'error' ? 'error' : 'warning', file: path.relative(c.staged, r.source!).split(path.sep).join('/'), line: w.line }));
      return judge(`${js.length} scripts and ${css.length} stylesheets`, 'Lint errors', out);
    },
  },
  {
    id: 'structure', gate: 1, title: 'Theme files and headers',
    run: async (c) => {
      const out: Finding[] = [];
      const files = await listFiles(c.staged);
      const need = ['style.css', 'theme.json', 'functions.php', 'readme.txt', 'README.md', 'screenshot.png', 'content/manifest.json', ...['index', 'front-page', 'home', 'page', 'single', 'archive', 'search', '404', 'page-full-width', 'page-landing', 'page-left-sidebar', 'page-right-sidebar'].map((t) => `templates/${t}.html`), ...['SETUP', 'EDITING-MAP', 'DEPENDENCIES', 'TROUBLESHOOTING', 'ROLLBACK', 'ACCESSIBILITY', 'LICENSES', 'CHANGELOG', 'FUNCTION-REFERENCE'].map((d) => `docs/${d}.md`)];
      for (const f of need) if (!files.includes(f)) out.push(finding('missing_file', `${f} is missing`, { file: f }));
      const css = await text(c, 'style.css');
      for (const h of ['Theme Name', 'Version', 'Requires at least', 'Tested up to', 'Requires PHP', 'License', 'License URI', 'Text Domain']) if (!new RegExp(`^${h}: \\S`, 'm').test(css)) out.push(finding('header', `style.css has no ${h}`, { file: 'style.css' }));
      const seen = new Map<string, string>();
      for (const f of files) {
        const base = path.posix.basename(f);
        if (/(^|\/)\./.test(f) || /\.(map|log|bak|orig|tmp|exe|dll|bat|cmd|sh|ps1|phar|sql|env|pem|key)$/i.test(f) || /^(Thumbs\.db|composer\.|package(-lock)?\.json)/i.test(base)) out.push(finding('unwanted_file', 'This file does not belong in a theme', { file: f }));
        if (/^assets\//.test(f) && /\.(php\d?|phtml|html?)$/i.test(f)) out.push(finding('code_in_assets', 'Code is inside the assets folder', { file: f }));
        if (f.length > 180 || /[<>:"|?*\\]/.test(f)) out.push(finding('bad_name', 'The file name is not portable', { file: f }));
        const l = f.toLowerCase();
        if (seen.has(l)) out.push(finding('case_collision', `Differs from ${seen.get(l)} only by letter case`, { file: f }));
        seen.set(l, f);
      }
      if (files.includes('screenshot.png')) { const m = await sharp(path.join(c.staged, 'screenshot.png')).metadata(); if (m.width !== 1200 || m.height !== 900) out.push(finding('screenshot', `The screenshot is ${m.width} by ${m.height}. It must be 1200 by 900`, { file: 'screenshot.png' })); }
      JSON.parse(await text(c, 'theme.json'));
      return judge(`${files.length} files`, 'Problems', out);
    },
  },
  {
    id: 'native-content', gate: 2, title: 'Native blocks only',
    run: async (c) => {
      const out: Finding[] = [];
      const files = (await listFiles(c.staged)).filter((f) => /^(content|templates|parts)\/.*\.html$|^patterns\/.*\.php$/.test(f));
      for (const f of files) { const t = (await text(c, f)).replace(/^<\?php[\s\S]*?\?>\n/, ''); out.push(...shortcutFindings(f, f.startsWith('patterns/') ? t.replace(/<\?php echo esc_url\([^?]*\); \?>/g, 'https://example.org/') : t)); }
      // A render callback that returns a whole page would hide content from the editor.
      for (const f of (await listFiles(c.staged)).filter((x) => /^(functions\.php|inc\/)/.test(x) && x.endsWith('.php'))) { const t = await text(c, f); for (const m of t.matchAll(/<<<['"]?(\w+)['"]?\n([\s\S]*?)\n\s*\1/g)) if (m[2]!.length > 1500 && /<(section|div|main)\b/.test(m[2]!)) out.push(finding('page_in_php', 'A PHP string holds page markup', { file: f })); }
      return judge(`${files.length} content files use native blocks`, 'Shortcuts found', out);
    },
  },
  {
    id: 'content-complete', gate: 2, title: 'Every piece of source content is accounted for',
    run: async (c) => {
      const out: Finding[] = [];
      const plain = (s: string): string => s.replace(/<!--([\s\S]*?)-->/g, (_c, m: string) => ` ${m.replace(/"metadata":\{[^{}]*\}/g, '').replace(/\\u003c[\s\S]*?\\u003e/g, ' ').replace(/\\u0026/g, '&').replace(/\\u002d/g, '-')} `).replace(/<[^>]+>/g, ' ').replace(/&nbsp;|\u00a0/g, ' ').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;|\\u0022/g, '"').replace(/&#0?39;|&apos;|\\u0027/g, "'").replace(/&amp;/g, '&').replace(/\s+/g, ' ');
      const parts = plain((await Promise.all((await listFiles(c.staged)).filter((f) => /^content\/(parts|menus)\//.test(f)).map((f) => text(c, f)))).join('\n')) + plain(c.build.mapping.siteTitle ?? '');
      let words = 0;
      const { mapping, site } = c.build;
      for (const p of site.pages) {
        const hay = `${plain(await pageText(c, p.key))} ${parts}`.toLowerCase();
        const walk = (n: any): void => {
          if (n.type === 'text') {
            const t = squash(n.data as string).toLowerCase();
            if (!t) return;
            words += t.split(' ').length;
            const host = n.parent as any;
            const toggle = c.build.mapping.interactions.some((i) => i.kind === 'nav-toggle') && host?.name === 'button' && mapping.within.get(mapping.nodeIds.get(host) ?? '')?.selector.includes('container-open');
            if (!toggle && !hay.includes(t.replace(/\u00a0/g, ' '))) out.push(finding('missing_text', `Missing: "${squash(textOf(n)).slice(0, 90)}"`, { file: p.file, ...(host?.sourceCodeLocation ? { line: host.sourceCodeLocation.startLine } : {}) }));
          } else if (!['script', 'style', 'template', 'noscript'].includes(n.name)) for (const k of n.children ?? []) walk(k);
        };
        walk(p.body);
        const media = [...blocksIn(mapping.pages.find((x) => x.key === p.key)!.blocks), ...[...mapping.parts, ...mapping.shared.filter((x) => x.pages.includes(p.key))].flatMap((x) => [...blocksIn(x.blocks)])];
        const want = new Set<string>(); const walkImg = (n: any): void => { if (n.name === 'img') { const a = site.asset(n.attribs.src ?? '', p.file, 'img'); if (a) want.add(a.key); else out.push(finding('missing_image', `The image ${n.attribs.src} is not in the import`, { file: p.file })); } for (const k of n.children ?? []) walkImg(k); };
        walkImg(p.body);
        const got = JSON.stringify(media.map((b) => b.attributes)) + (mapping.logo ?? '');
        for (const k of want) if (!got.includes(k)) out.push(finding('missing_image', `${site.assets.get(k)?.path} is not in the converted page`, { file: p.file }));
      }
      for (const f of c.build.findings) if (f.severity === 'error') out.push(f);
      for (const p of c.build.serialized.problems) out.push(finding('invalid_block', `${p.block} ${p.message}`, { file: p.tree }));
      return judge(`${words} words and every image on ${site.pages.length} pages are present`, 'Missing or unresolved', out);
    },
  },
  {
    id: 'behavior', gate: 2, title: 'Scripted behavior has a replacement',
    run: async (c) => {
      const list = c.build.mapping.interactions;
      const file = path.join(c.evidence, 'behavior.json');
      await fs.writeFile(file, JSON.stringify({ scripts: c.build.site.behavior.scripts, interactions: list }, null, 1));
      return judge(list.length ? `${list.length} behaviors replaced: ${[...new Set(list.map((i) => i.kind))].join(', ')}` : 'The source has no scripted behavior', 'Behaviors without a replacement', list.filter((i) => i.status === 'unresolved').map((i) => finding('behavior_unresolved', i.note ?? `A ${i.event} handler has no replacement`, { file: i.file, line: i.line })), [file]);
    },
  },
  {
    id: 'secrets', gate: 1, title: 'No secrets, private paths or placeholders',
    run: async (c) => {
      const out: Finding[] = []; let n = 0;
      for (const f of await listFiles(c.staged)) {
        if (!TEXT.test(f)) continue;
        n++;
        const t = await text(c, f);
        const at = (re: RegExp): number => t.slice(0, re.exec(t)!.index).split('\n').length;
        for (const [re, what] of SECRETS) if (re.test(t)) out.push(finding('secret', `${what} found`, { file: f, line: at(re) }));
        for (const [re, what] of PRIVATE) if (re.test(t) && !(what === 'Unresolved placeholder' && (/^content\//.test(f) || f === 'inc/class-manifest.php')) && !f.startsWith('site-tools/')) out.push(finding('private', `${what} found`, { file: f, line: at(re) }));
      }
      return judge(`${n} text files checked`, 'Found', out);
    },
  },
  {
    id: 'licenses', gate: 1, title: 'Licences',
    run: async (c) => {
      const out: Finding[] = [];
      for (const f of c.shared.get('fonts') as { name: string; licence: string; known: boolean }[] ?? []) if (!f.known) out.push(finding('font_license', `No licence was found for ${f.name}. Add its licence file next to the font, or replace the font`));
      const lock = JSON.parse(await fs.readFile(path.join(REPO_ROOT, 'package-lock.json'), 'utf8')) as { packages: Record<string, { license?: string; dev?: boolean }> };
      const ok = /^(MIT|ISC|BSD|Apache-2\.0|0BSD|CC0|Unlicense|BlueOak|Python-2\.0|MPL-2\.0|CC-BY-4\.0|LGPL-3\.0|\(?MIT|WTFPL|GPL)/;
      const odd = Object.entries(lock.packages).filter(([k, p]) => k && !p.dev && !ok.test(p.license ?? ''));
      for (const [k, p] of odd) out.push(finding('npm_license', `${k.replace('node_modules/', '')} has licence ${p.license ?? 'unknown'}`, { severity: 'warning' }));
      return judge('Theme code is GPL and every font has a licence', 'Licence problems', out);
    },
  },
  {
    id: 'advisories', gate: 1, title: 'Known vulnerabilities in build tools',
    run: async () => {
      const [n, p] = await Promise.all([
        run(process.execPath, [path.join(path.dirname(process.execPath), 'node_modules/npm/bin/npm-cli.js'), 'audit', '--json', '--audit-level=high'], { cwd: REPO_ROOT, timeoutMs: 60000 }),
        php(['-d', 'extension=curl', path.join(toolDir('composer'), 'composer.phar'), 'audit', '--locked', '--format=json', '--no-interaction', `--working-dir=${path.join(REPO_ROOT, 'tools/php')}`]),
      ]);
      const nj = JSON.parse(n.stdout) as { vulnerabilities?: Record<string, { name: string; severity: string; via: unknown[] }>; error?: unknown };
      if (!nj.vulnerabilities) throw new Error('npm audit could not reach the registry');
      const pj = JSON.parse(p.stdout.slice(p.stdout.indexOf('{'))) as { advisories: Record<string, { title: string }[]> | [] };
      const out = Object.values(nj.vulnerabilities).map((v) => finding('npm_advisory', `${v.name}: ${v.severity}`, { severity: ['high', 'critical'].includes(v.severity) ? 'error' : 'warning' }));
      for (const [k, v] of Object.entries(pj.advisories)) for (const a of v as { title: string }[]) out.push(finding('composer_advisory', `${k}: ${a.title}`));
      return judge('No high or critical advisories', 'Advisories', out);
    },
  },
  {
    id: 'references', gate: 1, title: 'Function reference is complete',
    run: async (c) => { const gaps = (c.shared.get('gaps') ?? []) as { file: string; line: number; name: string; problem: string }[]; return judge(`${c.shared.get('symbols')} functions, classes and hooks are documented`, 'Undocumented code', gaps.map((g) => finding('undocumented', `${g.name}: ${g.problem}`, { file: g.file, line: g.line }))); },
  },
  {
    id: 'dependency-graph', gate: 2, title: 'Links, anchors and files',
    run: async (c) => {
      const out: Finding[] = [];
      const files = await listFiles(c.staged);
      const { site, mapping } = c.build;
      const all: Record<string, string> = {};
      for (const f of files) if (TEXT.test(f) && !/^(docs|site-tools)\//.test(f)) all[f] = await text(c, f);
      const joined = Object.values(all).join('\n');
      const manifest = JSON.parse(all['content/manifest.json']!) as { media: { key: string; file: string }[]; pages: { file: string }[]; menus: { file: string }[]; parts: { file: string }[]; shared: { file: string }[] };
      for (const x of [...manifest.media, ...manifest.pages, ...manifest.menus, ...manifest.parts, ...manifest.shared]) if (!files.includes(x.file)) out.push(finding('dangling', `The manifest lists ${x.file}, which is missing`, { file: 'content/manifest.json' }));
      // Files that nothing refers to.
      const used = new Set(manifest.media.map((m) => m.file));
      for (const f of files.filter((x) => x.startsWith('assets/'))) { const base = path.posix.basename(f); if (!used.has(f) && !/licen[sc]e|OFL/i.test(base) && !joined.includes(base) && !/page-[\w-]+\.css$/.test(f)) out.push(finding('orphan', 'Nothing uses this file', { file: f })); }
      const hashes = new Map<string, string>();
      for (const f of files.filter((x) => /^assets\/(images|media|files|fonts)\//.test(x))) { const h = await hashFile(path.join(c.staged, f)); if (hashes.has(h)) out.push(finding('duplicate', `Same content as ${hashes.get(h)}`, { file: f })); hashes.set(h, f); }
      // CSS references.
      for (const [f, t] of Object.entries(all)) if (f.endsWith('.css')) for (const m of t.matchAll(/url\(["']?([^"')]+)["']?\)/g)) { const u = m[1]!; if (/^(data:|#|https?:)/.test(u)) { if (/^https?:/.test(u)) out.push(finding('remote_css', `Loads ${u} from another site`, { file: f })); continue; } const target = path.posix.normalize(path.posix.join(path.posix.dirname(f), u.split(/[?#]/)[0]!)); if (!files.includes(target)) out.push(finding('css_missing', `${u} does not exist`, { file: f })); }
      // Links between pages and to anchors.
      const ids = new Map<string, Set<string>>();
      const idsOf = (t: string): string[] => [...t.matchAll(/\sid=\\?["']([^"'\\]+)/g), ...t.matchAll(/"(?:anchor|fieldId|formId)":"([^"]+)"/g)].map((m) => m[1]!);
      const shared = mapping.parts.flatMap((p) => idsOf(all[`content/parts/${p.slug}.html`] ?? ''));
      for (const p of site.pages) ids.set(p.key, new Set([...idsOf(await pageText(c, p.key)), ...shared]));
      let links = 0;
      for (const [f, t] of Object.entries(all)) {
        if (!f.startsWith('content/') || !f.endsWith('.html')) continue;
        for (const m of t.matchAll(/https:\/\/liteforge\.invalid\/page\/([a-z0-9-]+)(?:\?[^"#\\\s]*)?(?:#([^"\\\s<]+))?/g)) { links++; const set = ids.get(m[1]!); if (!set) out.push(finding('broken_link', `Links to a page that does not exist: ${m[1]}`, { file: f })); else if (m[2] && !set.has(decodeURIComponent(m[2]))) out.push(finding('broken_anchor', `Links to #${m[2]} on ${m[1]}, which does not exist`, { file: f })); }
        for (const m of t.matchAll(/(?:href|src)=["'](?!https?:|mailto:|tel:|sms:|#|\/|data:)([^"']+)["']/g)) out.push(finding('relative_link', `${m[1]} was not resolved`, { file: f }));
        for (const m of t.matchAll(/href=["']["']/g)) out.push(finding('empty_link', 'A link has no address', { file: f, line: t.slice(0, m.index).split('\n').length }));
      }
      for (const f of site.findings) if (['case_mismatch', 'asset_missing', 'asset_remote'].includes(f.code)) out.push(f);
      return judge(`${links} internal links and ${files.length} files checked`, 'Broken references', out);
    },
  },
  {
    id: 'media', gate: 3, title: 'Images and media',
    run: async (c) => {
      const out: Finding[] = []; let before = 0; let after = 0;
      for (const r of c.build.images) {
        before += r.bytesBefore; after += r.bytesAfter;
        const file = path.join(c.staged, 'assets/images', path.posix.basename(r.output));
        if (r.to === 'svg') { const t = await fs.readFile(file, 'utf8'); if (/<script|on\w+=|<foreignObject|href=["'](?!#)/i.test(t)) out.push(finding('unsafe_svg', 'The SVG still has active content', { file: r.output })); continue; }
        const m = await sharp(file, { animated: true }).metadata().catch(() => null);
        if (!m?.width) { out.push(finding('broken_image', 'The image cannot be read', { file: r.output })); continue; }
        if (r.width && m.width > r.width) out.push(finding('upscaled', 'The image is larger than its source', { file: r.output }));
        if (m.exif || m.xmp || m.iptc) out.push(finding('metadata', 'The image still has camera or editing data', { file: r.output }));
        if (r.quality !== 'lossless' && r.psnr !== null && r.psnr < 36) out.push(finding('quality', `Quality is ${r.psnr} dB. The limit is 36 dB`, { file: r.output }));
        if (r.bytesAfter > r.bytesBefore) out.push(finding('bigger', 'The converted image is larger than the source', { file: r.output, severity: 'warning' }));
      }
      const file = path.join(c.evidence, 'images.json');
      await fs.writeFile(file, JSON.stringify(c.build.images, null, 1));
      const kb = (n: number): string => `${(n / 1024).toFixed(0)} KB`;
      return judge(`${c.build.images.length} images, ${kb(before)} to ${kb(after)}`, 'Media problems', out, [file]);
    },
  },
];
