/** Writes the staged theme directory from mapped content, tokens and editor-made markup. */
import fs from 'node:fs/promises';
import path from 'node:path';
import sharp from 'sharp';
import type { BlockSpec, PluginChoice, ProjectSettings } from '../../contracts/types.ts';
import { REPO_ROOT } from '../../paths.ts';
import { pool, type ImageRecord } from '../images/optimize.ts';
import { readSource, sha256 } from '../intake/intake.ts';
import type { MappedPart, Mapping, MenuItem } from '../mapping/map.ts';
import { TOKEN_HOST, type Site } from '../model/site.ts';
import type { RewriteResult } from '../styles/rewrite.ts';
import type { Tokens } from '../styles/tokens.ts';
import { updateUri } from '../update-address.ts';
import { buildTemplates, PART_INFO } from './templates.ts';

export interface MediaItem { key: string; id: number; file: string; sha256: string; mime: string; title: string; alt: string; width: number; height: number }
export interface ThemeInput { site: Site; mapping: Mapping; tokens: Tokens; styles: RewriteResult; images: ImageRecord[]; settings: ProjectSettings; outDir: string; siteTools: string | null; skipToolsCopy?: boolean; requiresWp: string; requiresPhp: string; testedWp: string; kadenceMin: string }

const MIME: Record<string, string> = { webp: 'image/webp', png: 'image/png', jpg: 'image/jpeg', gif: 'image/gif', avif: 'image/avif', svg: 'image/svg+xml', ico: 'image/x-icon', pdf: 'application/pdf', mp4: 'video/mp4', webm: 'video/webm', mp3: 'audio/mpeg', ogg: 'audio/ogg', wav: 'audio/wav', m4a: 'audio/mp4', zip: 'application/zip', docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', txt: 'text/plain', csv: 'text/csv', vtt: 'text/vtt', ics: 'text/calendar', epub: 'application/epub+zip' };
/** Kadence registers these child blocks only in the editor, so PHP cannot see them. Their parents are checked instead. */
const BROWSER_ONLY = new Set(['kadence/pane', 'kadence/tab']);
const ext = (p: string): string => p.slice(p.lastIndexOf('.') + 1).toLowerCase();
const titleCase = (s: string): string => { const t = s.replace(/\.[^.]+$/, '').replace(/[-_]+/g, ' ').trim(); return t.charAt(0).toUpperCase() + t.slice(1); };

/** Files that become attachments: everything referenced from content rather than from CSS alone. */
export function mediaItems(input: Pick<ThemeInput, 'site' | 'mapping' | 'images'>): MediaItem[] {
  const used = new Set<string>();
  const alts = new Map<string, string>();
  const scan = (v: unknown): void => { if (typeof v === 'string') for (const m of v.matchAll(/https:\/\/liteforge\.invalid\/media\/([a-f0-9]+)/g)) used.add(m[1]!); else if (Array.isArray(v)) v.forEach(scan); else if (v && typeof v === 'object') Object.values(v).forEach(scan); };
  const walk = (b: BlockSpec): void => { scan(b.attributes); const a = (b.attributes.metadata as Record<string, string> | undefined)?.lfAsset; if (a && typeof b.attributes.alt === 'string' && !alts.get(a)) alts.set(a, b.attributes.alt); b.innerBlocks.forEach(walk); };
  for (const p of input.mapping.pages) p.blocks.forEach(walk);
  for (const p of input.mapping.parts) p.blocks.forEach(walk);
  input.mapping.menus.forEach((m) => scan(m.items));
  input.site.pages.forEach((p) => scan(p.meta.social.image));
  if (input.mapping.logo) used.add(input.mapping.logo);
  return [...used].sort().flatMap((key, i) => {
    const a = input.site.assets.get(key);
    if (!a?.output) return [];
    return [{ key, id: 90000001 + i, file: a.output, sha256: '', mime: MIME[ext(a.output)] ?? 'application/octet-stream', title: titleCase(path.posix.basename(a.path)), alt: alts.get(key) ?? '', width: a.width ?? 0, height: a.height ?? 0 }];
  });
}

/** Copies fonts, documents and media that are not images. */
export async function copyFiles(site: Site, outDir: string): Promise<void> {
  const names = new Set<string>();
  await pool([...site.assets.values()].filter((a) => !['image', 'svg', 'css', 'js', 'html', 'data', 'other'].includes(a.kind) || (a.kind === 'data' && a.path.endsWith('.vtt'))), 4, async (a) => {
    const dir = a.kind === 'font' ? 'fonts' : a.kind === 'document' ? 'files' : 'media';
    const base = path.posix.basename(a.path).toLowerCase().replace(/[^a-z0-9.]+/g, '-');
    let name = `${dir}/${base}`;
    for (let i = 2; names.has(name); i++) name = `${dir}/${base.replace(/(\.[^.]+)$/, `-${i}$1`)}`;
    names.add(name);
    a.output = `assets/${name}`;
    await fs.mkdir(path.join(outDir, 'assets', dir), { recursive: true });
    await fs.writeFile(path.join(outDir, a.output), readSource(site.dir, a.path));
  });
}

/** Trees for the editor: page content with media IDs, theme files without them. */
export function buildTrees(input: ThemeInput, media: MediaItem[]): { trees: Record<string, BlockSpec[]>; custom: ReturnType<typeof buildTemplates>['custom'] } {
  const ids = new Map(media.map((m) => [m.key, m.id]));
  const withMedia = (b: BlockSpec): BlockSpec => { const k = (b.attributes.metadata as Record<string, string> | undefined)?.lfAsset; return { ...b, attributes: k && ids.has(k) ? { ...b.attributes, id: ids.get(k) } : b.attributes, innerBlocks: b.innerBlocks.map(withMedia) }; };
  const link = (m: MenuItem): BlockSpec => ({ name: m.children.length ? 'core/navigation-submenu' : 'core/navigation-link', attributes: { label: m.label, url: m.url, kind: 'custom' }, innerBlocks: m.children.map(link) });
  const trees: Record<string, BlockSpec[]> = {};
  for (const p of input.mapping.pages) trees[`page:${p.key}`] = p.blocks.map(withMedia);
  for (const p of input.mapping.parts) { trees[`part:${p.slug}`] = p.blocks.map(withMedia); trees[`file-part:${p.slug}`] = p.blocks; }
  for (const s of input.mapping.shared) trees[`shared:${s.slug}`] = s.blocks.map(withMedia);
  for (const m of input.mapping.menus) trees[`menu:${m.slug}`] = m.items.map(link);
  for (const p of input.mapping.patterns) trees[`pattern:${p.slug}`] = p.blocks.map((b, i) => (p.categories.includes('liteforge-sections') && i === 0 ? { ...b, attributes: { ...b.attributes, align: 'full' } } : b));
  const has = (s: string): boolean => input.mapping.parts.some((p) => p.slug === s);
  const mains = new Set(input.site.pages.map((p) => { const m = (p.body.children as any[]).find((c) => c.name === 'main'); return (m?.attribs?.class as string | undefined) ?? ''; }));
  const t = buildTemplates({ hasHeader: has('header'), hasFooter: has('footer'), mainClass: mains.size === 1 ? [...mains][0]! : '', regions: Boolean(input.siteTools) && (!input.settings.modules || input.settings.modules.includes('layout')), text: (s) => s });
  for (const [k, v] of Object.entries(t.templates)) trees[`template:${k}`] = v;
  for (const [k, v] of Object.entries(t.parts)) if (v.length) trees[`region:${k}`] = v;
  return { trees, custom: t.custom };
}

const phpString = (s: string): string => s.replace(/\\/g, '\\\\').replace(/'/g, "\\'");

/** Theme files cannot know attachment IDs, so placeholders become theme-relative PHP lookups. */
function toPhp(markup: string, site: Site): string {
  if (/<\?/.test(markup)) throw new Error('Block markup contains a PHP tag');
  return markup.replace(/https:\/\/liteforge\.invalid\/(media|page)\/([a-z0-9-]+)/g, (_m, kind: string, key: string) => {
    if (kind === 'media') { const a = site.assets.get(key); return `<?php echo esc_url( get_theme_file_uri( '${phpString(a?.output ?? '')}' ) ); ?>`; }
    return `<?php echo esc_url( home_url( '${phpString(site.pages.find((p) => p.key === key)?.route ?? '/')}' ) ); ?>`;
  });
}

/** Rules that put WordPress structure back to the browser's own defaults before the source rules apply. */
function resets(mapping: Mapping): string {
  const sticky = mapping.parts.filter((p): p is MappedPart & { sticky: string } => Boolean(p.sticky)).map((p) => `.wp-block-template-part:has(> .lf-part-${p.slug}){${p.sticky}}`);
  return [
    // Core's own spacing rules reach two-class weight. These match that weight and come later.
    ':root:root :where(.is-layout-flow,.is-layout-constrained) > *{margin-block:revert}',
    ':root:root :where(.wp-site-blocks) > *,:root:root :where(.wp-block-post-content) > *,:root:root :where(.lf-img,.wp-block-table,.lf-line,.lf-box,.wp-element-caption,.wp-block-site-logo){margin:0}:root:root :is(.lf-bare-buttons,.wp-block-site-title){margin:0}',
    ':root :where(.wp-block-table){overflow:visible}:root :where(.wp-block-table) :is(td,th){border:0;padding:1px;text-align:inherit}:root :where(.wp-block-table) th{text-align:center}:root :where(.wp-block-table) :is(thead,tfoot){border:0}',
    ':root :where(.wp-block-image) :where(img){vertical-align:baseline}:root :where(.wp-block-quote) cite{display:inline}',
    ':root .lf-brand :is(.wp-block-site-title,.wp-block-site-logo){font:inherit;color:inherit;flex-shrink:0}:root .lf-brand .wp-block-site-title{flex-shrink:1}:root .lf-brand a{color:inherit;text-decoration:inherit}:root .lf-brand .wp-block-site-logo a{display:block}',
    // A word that is wider than its box wraps instead of pushing the page sideways. Text that fits is not affected.
    ':root :where(.wp-site-blocks){overflow-wrap:break-word}',
    // The same for text in a row, and in a row that a phone turns into a column.
    ':where(.is-layout-flex) > :where(.wp-block-group,p,h1,h2,h3,h4,h5,h6){max-width:100%}:where(.is-layout-flex.is-nowrap) > :where(.wp-block-group:not(.is-layout-flex)){min-width:0}',
    ':root .lf-inline-buttons{gap:0.25em}:root :where(.wp-block-button__link){word-break:normal;overflow-wrap:normal;text-align:start}',
    ':root :where(.kt-row-valign-middle){align-items:center}:root :where(.kt-row-valign-bottom){align-items:end}',
    ':root .kt-blocks-accordion-title-wrap{padding:0}',
    // A section that was cut in two has no gap or line at the cut.
    ':root:root:root .lf-cut-top{margin-top:0;padding-top:0;border-top:0;border-top-left-radius:0;border-top-right-radius:0}:root:root:root .lf-cut-bottom{margin-bottom:0;padding-bottom:0;border-bottom:0;border-bottom-left-radius:0;border-bottom-right-radius:0}',
    ...sticky,
    '.lf-row-fallback > .kt-row-column-wrap{display:grid;grid-template-columns:var(--lf-cols);margin-inline:auto;box-sizing:border-box}@media (max-width:767px){.lf-row-fallback > .kt-row-column-wrap{grid-template-columns:minmax(0,1fr)}}',
    '.lf-linked{position:relative}.lf-linked a::after{content:"";inset:0;position:absolute}',
    '.lf-meta{color:var(--wp--preset--color--ink-soft,inherit)}',
  ].join('\n');
}

/** The chosen features plus every feature they load or ask for. Leaving one of those out would stop the site. */
export async function withDependencies(siteTools: string, chosen: string[], needed: string[]): Promise<string[]> {
  const root = path.join(siteTools, 'modules'); const all = new Set(await fs.readdir(root)); const out = new Set<string>(); const queue = [...chosen, ...needed].filter((m) => all.has(m));
  for (let id = queue.pop(); id; id = queue.pop()) {
    if (out.has(id)) continue;
    out.add(id);
    for (const e of await fs.readdir(path.join(root, id), { withFileTypes: true, recursive: true })) if (e.isFile() && e.name.endsWith('.php')) for (const m of (await fs.readFile(path.join(e.parentPath, e.name), 'utf8')).matchAll(/dirname\( __DIR__ \) \. '\/([a-z-]+)\/|Plugin::module\( '([a-z-]+)' \)/g)) { const d = m[1] ?? m[2]!; if (all.has(d)) queue.push(d); }
  }
  return [...out].sort();
}

/** Script folders whose name does not start with the ID of their feature. */
const BUNDLE_OWNER: Record<string, string> = { region: 'layout', form: 'forms', 'form-embed': 'forms', 'form-field': 'forms', 'form-list': 'forms', 'form-submit': 'forms' };

/** Copies the site features without their sources. `chosen` null means all of them. */
export async function copyTools(root: string, to: string, chosen: string[] | null, needed: string[] = []): Promise<void> {
  const include = chosen ? await withDependencies(root, chosen, needed) : null;
  const all = (await fs.readdir(path.join(root, 'modules'))).sort((a, b) => b.length - a.length);
  const owner = (bundle: string): string | undefined => BUNDLE_OWNER[bundle] ?? all.find((m) => bundle.startsWith(`${m}-`));
  await fs.cp(root, to, { recursive: true, filter: (s) => {
    const [top, id] = path.relative(root, s).split(path.sep);
    return !['src', 'node_modules', 'tests', 'ARCHITECTURE.md'].includes(top!) && !(top === 'modules' && id && include && !include.includes(id)) && !(top === 'build' && id && include && !include.includes(owner(id) ?? include[0] ?? ''));
  } });
}

export interface EmitResult { manifest: Record<string, unknown>; files: string[] }

export async function emitTheme(input: ThemeInput, markup: Record<string, string>, media: MediaItem[], custom: { name: string; title: string; postTypes: string[] }[], plugins: PluginChoice[]): Promise<EmitResult> {
  const { site, mapping, tokens, styles, settings, outDir } = input;
  const slug = settings.slug;
  const ns = slug.split('-').map((s) => s.charAt(0).toUpperCase() + s.slice(1)).join('').replace(/^(\d)/, 'Theme$1');
  const prefix = slug.replace(/-/g, '_');
  const write = async (rel: string, data: string | Buffer): Promise<void> => { const f = path.join(outDir, ...rel.split('/')); await fs.mkdir(path.dirname(f), { recursive: true }); await fs.writeFile(f, data); };
  const cssUrls = (css: string): string => css.replace(/url\((["']?)https:\/\/liteforge\.invalid\/media\/([a-f0-9]+)\1\)/g, (_m, _q, k: string) => `url("${site.assets.get(k)?.output?.replace(/^assets\//, '../') ?? ''}")`);

  // PHP runtime with this theme's own names.
  const rename = (s: string): string => s.replaceAll('LfThemeNs', ns).replaceAll('lftheme_', `${prefix}_`).replaceAll('lftheme-', `${slug}-`).replaceAll('lf-theme', settings.textDomain);
  const tpl = path.join(REPO_ROOT, 'wp/theme');
  for (const e of await fs.readdir(tpl, { withFileTypes: true, recursive: true })) if (e.isFile()) { const full = path.join(e.parentPath, e.name); const rel = path.relative(tpl, full).split(path.sep).join('/'); await write(rel, rename(await fs.readFile(full, 'utf8'))); }

  await write('style.css', `/*\nTheme Name: ${settings.name}\n${settings.authorUri ? `Author URI: ${settings.authorUri}\n` : ''}Author: ${settings.author}\nUpdate URI: ${updateUri(settings)}\nDescription: ${settings.description.replace(/[\r\n*]+/g, ' ')}\nVersion: ${settings.version}\nRequires at least: ${input.requiresWp}\nTested up to: ${input.testedWp}\nRequires PHP: ${input.requiresPhp}\nLicense: GNU General Public License v2 or later\nLicense URI: https://www.gnu.org/licenses/gpl-2.0.html\nText Domain: ${settings.textDomain}\nTags: block-patterns, block-styles, custom-colors, custom-logo, custom-menu, editor-style, full-site-editing, wide-blocks\n*/\n`);

  const fontFamilies = tokens.fonts.map((f) => ({ slug: f.slug, name: f.name, fontFamily: f.fontFamily, ...(f.faces.length ? { fontFace: f.faces.map((x) => ({ fontFamily: x.family, fontWeight: x.weight, fontStyle: x.style, fontDisplay: 'swap', ...(x.unicodeRange ? { unicodeRange: x.unicodeRange } : {}), src: [`file:./${site.assets.get(x.asset)?.output ?? ''}`] })) } : {}) }));
  fontFamilies.push({ slug: 'system', name: 'System', fontFamily: 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif' });
  const partSlugs = Object.keys(PART_INFO).filter((s) => !['header', 'footer'].includes(s) || mapping.parts.some((p) => p.slug === s));
  await write('theme.json', `${JSON.stringify({
    $schema: 'https://schemas.wp.org/trunk/theme.json', version: 3, title: settings.name,
    settings: {
      appearanceTools: true, useRootPaddingAwareAlignments: false, layout: tokens.layout,
      color: { defaultPalette: false, defaultGradients: false, defaultDuotone: false, palette: tokens.colors, gradients: tokens.gradients },
      typography: { fluid: false, defaultFontSizes: false, customFontSize: true, fontFamilies, fontSizes: tokens.sizes },
      spacing: { defaultSpacingSizes: false, units: ['px', 'em', 'rem', '%', 'vh', 'vw'], spacingSizes: tokens.spacing }, shadow: { defaultPresets: false, presets: tokens.shadows }, blocks: {},
    },
    styles: { ...tokens.styles, spacing: { blockGap: '1.5rem', padding: '0' } }, templateParts: partSlugs.map((s) => ({ name: s, title: PART_INFO[s]!.title, area: PART_INFO[s]!.area })), customTemplates: custom,
  }, null, '\t')}\n`);
  await write('styles/system-fonts.json', `${JSON.stringify({ $schema: 'https://schemas.wp.org/trunk/theme.json', version: 3, title: 'System fonts', styles: { typography: { fontFamily: 'var(--wp--preset--font-family--system)' }, elements: { heading: { typography: { fontFamily: 'var(--wp--preset--font-family--system)' } } } } }, null, '\t')}\n`);

  await write('assets/css/site.css', `/* Structure resets, then rules from the original stylesheets rewritten for block markup. */\n${resets(mapping)}\n${cssUrls(styles.css)}\n`);
  for (const [k, css] of Object.entries(styles.scoped)) await write(`assets/css/page-${k}.css`, `${cssUrls(css)}\n`);

  // Patterns, parts and templates.
  const header = (title: string, s: string, extra: string): string => `<?php\n/**\n * Title: ${title.replace(/\*\//g, '')}\n * Slug: ${slug}/${s}\n${extra} *\n * @package ${ns}\n */\n\ndefined( 'ABSPATH' ) || exit;\n?>\n`;
  for (const p of mapping.patterns) await write(`patterns/${p.slug}.php`, `${header(p.title, p.slug, ` * Categories: ${p.categories.join(', ')}\n * Viewport Width: 1280\n`)}${toPhp(markup[`pattern:${p.slug}`]!, site)}\n`);
  const pagePattern = mapping.pages.find((p) => p.key === 'home');
  // Grouped and shared sections still have a pattern each, under the section's own name.
  const homeNames = new Set((pagePattern?.blocks ?? []).flatMap((b) => (b.attributes.className === 'lf-merged' ? b.innerBlocks : [b])).map((b) => (b.name === 'core/block' ? mapping.shared.find((s) => s.id === b.attributes.ref)!.blocks[0]! : b)).map((b) => (b.attributes.metadata as any)?.name));
  if (pagePattern) await write('patterns/page-home.php', `${header(`Whole page: ${site.page('home').title}`, 'page-home', ' * Categories: liteforge-sections\n * Block Types: core/post-content\n * Post Types: page\n * Viewport Width: 1280\n')}${mapping.patterns.filter((p) => p.categories.includes('liteforge-sections') && homeNames.has((p.blocks[0]!.attributes.metadata as any)?.name)).map((p) => `<!-- wp:pattern {"slug":"${slug}/${p.slug}"} /-->`).join('\n\n')}\n`);
  for (const p of mapping.parts) {
    await write(`patterns/${p.slug}.php`, `${header(PART_INFO[p.slug]!.title, p.slug, ' * Inserter: no\n')}${toPhp(markup[`file-part:${p.slug}`]!, site)}\n`);
    await write(`parts/${p.slug}.html`, markup[`ref:${p.slug}`]!);
  }
  for (const s of partSlugs) if (!['header', 'footer'].includes(s)) await write(`parts/${s}.html`, markup[`region:${s}`] ?? '');
  for (const [k, v] of Object.entries(markup)) if (k.startsWith('template:')) { if (v.includes(TOKEN_HOST) && k !== 'template:404') throw new Error(`Placeholder left in ${k}`); await write(`templates/${k.slice(9)}.html`, `${v.replaceAll(`${TOKEN_HOST}/page/home`, '/')}\n`); }

  // Content manifest.
  for (const m of media) m.sha256 = sha256(await fs.readFile(path.join(outDir, ...m.file.split('/'))));
  let icon: MediaItem | null = null;
  if (site.favicon && site.assets.get(site.favicon)?.output) {
    // WordPress needs a square raster icon of at least 512 px, so this one file is rasterised even when the source is SVG.
    const src = site.assets.get(site.favicon)!;
    const raster = await sharp(await fs.readFile(path.join(outDir, src.output!)), { density: 1200 }).resize(512, 512, { fit: 'contain', background: { r: 0, g: 0, b: 0, alpha: 0 } }).png({ compressionLevel: 9 }).toBuffer().catch(() => null);
    if (raster) { await write('assets/images/site-icon.png', raster); icon = { key: 'site-icon', id: 90000001 + media.length, file: 'assets/images/site-icon.png', sha256: sha256(raster), mime: 'image/png', title: 'Site icon', alt: '', width: 512, height: 512 }; }
  }
  const put = async (rel: string, data: string): Promise<{ file: string; sha256: string }> => { const d = `${data}\n`; await write(rel, d); return { file: rel, sha256: sha256(d) }; };
  const names = new Set<string>();
  const walk = (b: BlockSpec): void => { names.add(b.name); b.innerBlocks.forEach(walk); };
  mapping.pages.forEach((p) => p.blocks.forEach(walk));
  mapping.parts.forEach((p) => p.blocks.forEach(walk));
  mapping.shared.forEach((s) => s.blocks.forEach(walk));
  const order = (k: string, d = 0): number => { const p = site.pages.find((x) => x.key === k); return p?.parent && d < 8 ? order(p.parent, d + 1) + 1 : 0; };
  const manifest = {
    version: 1, generator: 'Liteforge', site: { title: mapping.siteTitle ?? '', language: settings.language, logo: mapping.logo, icon: icon?.key ?? null },
    media: [...media, ...(icon ? [icon] : [])],
    pages: await Promise.all([...site.pages].sort((a, b) => order(a.key) - order(b.key)).map(async (p) => ({
      key: p.key, title: p.title, slug: p.slug, parent: p.parent, isHome: p.isHome, template: p.isHome ? '' : 'page-full-width', bodyClass: p.body.attribs.class ?? '',
      meta: { title: p.meta.title, description: p.meta.description ?? '', robots: p.meta.robots ?? '', social_title: p.meta.social.title ?? '', social_description: p.meta.social.description ?? '' }, socialImage: p.meta.social.image?.split('/').pop() ?? null,
      ...(await put(`content/pages/${p.key}.html`, markup[`page:${p.key}`]!)),
    }))),
    shared: await Promise.all(mapping.shared.map(async (s) => ({ slug: s.slug, title: s.title, id: s.id, ...(await put(`content/shared/${s.slug}.html`, markup[`shared:${s.slug}`]!)) }))),
    menus: await Promise.all(mapping.menus.map(async (m) => ({ slug: m.slug, name: m.name, ...(await put(`content/menus/${m.slug}.html`, markup[`menu:${m.slug}`]!)) }))),
    parts: await Promise.all(mapping.parts.map(async (p) => ({ slug: p.slug, title: PART_INFO[p.slug]!.title, ...(await put(`content/parts/${p.slug}.html`, markup[`part:${p.slug}`]!)) }))),
    redirects: site.redirects, blocks: [...names].filter((n) => !BROWSER_ONLY.has(n)).sort(), forms: mapping.forms.map((f) => ({ formId: f.formId, page: f.page })),
    plugins: plugins.map((p) => ({ slug: p.slug, name: p.name, source: p.source, required: p.required, purpose: (p as { purpose?: string }).purpose ?? '', ...(p.version ? { minVersion: p.version } : {}), ...(p.zip ? { zip: `plugins/${p.slug}.zip`, sha256: p.sha256 } : {}) })),
  };
  for (const p of plugins) if (p.zip) await write(`plugins/${p.slug}.zip`, await fs.readFile(p.zip));
  await write('content/manifest.json', `${JSON.stringify(manifest, null, '\t')}\n`);
  await write('content/index.php', `<?php\n/**\n * Silence is golden.\n *\n * @package ${ns}\n */\n`);

  if (input.siteTools && !input.skipToolsCopy) await copyTools(input.siteTools, path.join(outDir, 'site-tools'), settings.modules, [...(mapping.forms.length ? ['forms'] : []), ...(settings.updateAddress ? ['updates'] : [])]);
  const files = (await fs.readdir(outDir, { withFileTypes: true, recursive: true })).filter((e) => e.isFile()).map((e) => path.relative(outDir, path.join(e.parentPath, e.name)).split(path.sep).join('/')).sort();
  return { manifest, files };
}
