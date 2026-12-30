/** Owner and developer documentation written into the theme. Everything specific is generated from the build, not typed by hand. */
import type { BuildResult } from '../core/build.ts';
import type { ProjectSettings, SemNode } from '../contracts/types.ts';
import { parseUpdateAddress } from '../core/update-address.ts';

export interface DocInput { build: BuildResult; settings: ProjectSettings; versions: { requiresWp: string; testedWp: string; requiresPhp: string; testedPhp: string; kadenceMin: string; kadenceTested: string }; modules: { id: string; title: string; description: string }[]; date: string; fonts: { name: string; licence: string }[] }

const EDIT: Record<string, string> = {
  'core/heading': 'Click it and type.', 'core/paragraph': 'Click it and type.', 'core/image': 'Select it, then choose Replace. Alt text is in the sidebar.', 'core/list': 'Click a line and type. Press Enter for a new line.', 'core/quote': 'Click it and type.',
  'core/table': 'Click a cell and type. Add rows from the toolbar.', 'core/buttons': 'Click the text to change it. Press Ctrl+K to change the link.', 'core/button': 'Click the text to change it. Press Ctrl+K to change the link.',
  'kadence/rowlayout': 'Select the row to change columns and spacing.', 'kadence/accordion': 'Click a title or panel to edit it. Use Add Accordion Item for another.', 'kadence/tabs': 'Click a tab title or panel to edit it.',
  'core/group': 'Select it to change spacing or background. Duplicate it from the Options menu.', 'liteforge/form': 'Select it to change messages. Delivery is in Theme settings, Forms.', 'liteforge/form-field': 'Select it to change the label and whether it is required.',
  'core/video': 'Select it, then choose Replace.', 'core/audio': 'Select it, then choose Replace.', 'core/gallery': 'Select it, then choose Add.', 'core/details': 'Click the title or the text to edit it.',
};
const NAME: Record<string, string> = { 'core/group': 'Group', 'kadence/rowlayout': 'Kadence row', 'kadence/accordion': 'Kadence accordion', 'kadence/tabs': 'Kadence tabs', 'liteforge/form': 'Form', 'liteforge/form-field': 'Form field', 'liteforge/form-submit': 'Submit button', 'kadence/column': 'Kadence section', 'kadence/pane': 'Accordion item' };
const nice = (n: string): string => NAME[n] ?? (n.split('/')[1] ?? n).replace(/-/g, ' ').replace(/^./, (c) => c.toUpperCase());
const cell = (s: string): string => s.replace(/\|/g, '\\|').replace(/\s+/g, ' ').trim();

function editingMap(o: DocInput): string {
  const md = ['# Editing map', '', 'Where each part of the original design lives in WordPress and how to change it.', '', '## On every page', '', '| Part | Where | How |', '|---|---|---|'];
  for (const p of o.build.mapping.parts) md.push(`| ${p.slug === 'header' ? 'Header' : 'Footer'} | Appearance, Theme setup, ${p.slug === 'header' ? 'Header' : 'Footer'} | Change it once and every page updates. |`);
  for (const x of o.build.mapping.shared) md.push(`| ${cell(x.title)} | Appearance, Editor, Patterns | Used on ${x.pages.length} ${x.pages.length === 1 ? 'page' : 'pages'}. Change it once and every copy updates. To make one copy separate, select it on its page and choose Detach. |`);
  for (const m of o.build.mapping.menus) md.push(`| ${m.name} | Appearance, Editor, Navigation | ${m.items.length} links. Drag to reorder. |`);
  md.push('| Colours | Appearance, Editor, Styles, Colors | Change a palette colour and it updates everywhere. |', '| Fonts and sizes | Appearance, Editor, Styles, Typography | Applies to the whole site. |', '');
  const rows = (nodes: SemNode[], depth: number, out: string[]): void => {
    for (const n of nodes) {
      if (n.candidate && n.candidate !== 'kadence/column' && !n.consolidatedInto && depth < 3) out.push(`| ${'– '.repeat(depth)}${cell(n.label)} | ${nice(n.candidate)} | ${EDIT[n.candidate] ?? 'Select it and use the sidebar.'} |`);
      rows(n.children, n.candidate === 'kadence/column' || n.consolidatedInto ? depth : depth + 1, out);
    }
  };
  for (const p of o.build.mapping.pages) {
    const page = o.build.site.page(p.key);
    const out: string[] = [];
    rows(p.root.children, 0, out);
    md.push(`## ${page.title}`, '', `Pages, ${page.title}. Original file: \`${page.file}\`.`, '', '| Content | Block | How to change it |', '|---|---|---|', ...out, '');
  }
  return md.join('\n');
}

const patternList = (o: DocInput): string => o.build.mapping.patterns.map((p) => `- ${p.title}`).join('\n');

export function themeDocs(o: DocInput): Record<string, string> {
  const { settings: s, versions: v, build } = o;
  const kadence = build.mapping.requires.kadence;
  const forms = build.mapping.forms.length;
  const setup = 'Appearance, Theme setup';
  const plugins = (build.emitted.manifest.plugins as { name: string; required: boolean; purpose: string; source: string; minVersion?: string }[]);
  const docs: Record<string, string> = {};
  const news = s.releaseNotes.trim() || (s.version === '1.0.0' ? 'First release.' : 'New version.');
  const updates = o.modules.some((m) => m.id === 'updates');
  const from = parseUpdateAddress(s.updateAddress);

  docs['README.md'] = `# ${s.name}

${s.description}

## Start here

1. In WordPress, open Appearance, Themes, Add New Theme, Upload Theme. Choose \`${s.slug}.zip\`, install it and activate it.
2. ${setup} opens. Review what will be added and choose Set up my site.
3. Open Pages, choose a page and click any text to change it.

Nothing is added to your site until you run setup.

## Guides

- [Setup guide](docs/SETUP.md)
- [Editing map](docs/EDITING-MAP.md): where each part of the design lives
- [Requirements](docs/DEPENDENCIES.md)
- [Troubleshooting](docs/TROUBLESHOOTING.md)
- [Undo and backups](docs/ROLLBACK.md)
- [Accessibility](docs/ACCESSIBILITY.md)
- [Licences](docs/LICENSES.md)
- [Changelog](docs/CHANGELOG.md)
- [Function reference](docs/FUNCTION-REFERENCE.md), for developers

## Site features

They are in the Theme settings menu. Each one can be switched off.

${o.modules.map((m) => `- **${m.title}**: ${m.description}`).join('\n')}
`;

  docs['readme.txt'] = `=== ${s.name} ===
Contributors: ${s.author.toLowerCase().replace(/[^a-z0-9]/g, '') || 'siteowner'}
Requires at least: ${v.requiresWp}
Tested up to: ${v.testedWp}
Requires PHP: ${v.requiresPhp}
Stable tag: ${s.version}
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

${s.description}

== Description ==

A block theme with ${build.site.pages.length} ready-made pages. Open ${setup} after activating it.

== Changelog ==

= ${s.version} =
${news.split('\n').filter((x) => x.trim()).map((x) => `* ${x.replace(/^\s*[-*]\s*/, '')}`).join('\n')}

== Copyright ==

${s.name}, copyright ${o.date.slice(0, 4)} ${s.author}. Distributed under the GNU GPL v2 or later.
See docs/LICENSES.md for fonts, images and other software.
`;

  docs['docs/SETUP.md'] = `# Setup guide

## Before you start

- WordPress ${v.requiresWp} or newer and PHP ${v.requiresPhp} or newer.
- An administrator account.
- On a site that already has content, take a backup first.

## Install

1. Appearance, Themes, Add New Theme, Upload Theme.
2. Choose \`${s.slug}.zip\`, then Install Now, then Activate.
3. ${setup} opens. If it does not, open it from the Appearance menu.

## Run setup

1. **Plugins.** Checked plugins are installed and activated for you.${plugins.length ? `\n${plugins.map((p) => `   - ${p.name}${p.required ? ' (required)' : ''}: ${p.purpose || 'Chosen for this site.'}`).join('\n')}` : ''}
2. **Options.** Choose whether to publish the pages, use the new homepage, and use the design's site name, logo and icon. On a site that already has content these start switched off.
3. **What will be added.** Check the list of pages and addresses.
4. Choose **Set up my site**.

If the browser closes or the connection drops, open ${setup} again and choose Continue. Running setup twice does not create copies, and pages you have edited are kept.

## After setup

${forms ? `- Open Theme settings, Forms, and check who receives messages. Then send a test from the form.\n` : ''}- Open each page and check the text.
- Publish pages that were added as drafts.
- If the site is replacing an old one, check Theme settings, Redirects, if that feature is included.
`;

  docs['docs/EDITING-MAP.md'] = `${editingMap(o)}
## Create a page from the design's sections

Pages, Add New, then the block inserter (+), Patterns. These sections are available:

${patternList(o)}

Each one is an independent copy. Changing it does not change the original page.
`;

  docs['docs/DEPENDENCIES.md'] = `# Requirements

| Component | Minimum | Tested with |
|---|---|---|
| WordPress | ${v.requiresWp} | ${v.requiresWp} and ${v.testedWp} |
| PHP | ${v.requiresPhp} | ${v.requiresPhp} and ${v.testedPhp} |
${kadence ? `| Kadence Blocks (free) | ${v.kadenceMin} | ${v.kadenceMin} and ${v.kadenceTested} |\n` : ''}
${kadence ? 'Kadence Blocks provides rows, columns and accordions. If it is switched off, pages still display, but those blocks cannot be edited until it is active again.' : 'No plugins are required.'}

The theme makes no connection to Liteforge and needs no account.${from ? ` It looks for new versions at ${new URL(from.address).hostname} about twice a day. The request says nothing about your site. You can change or switch this off in Theme settings, Theme updates.` : ''}
`;

  docs['docs/TROUBLESHOOTING.md'] = `# Troubleshooting

| What you see | What to do |
|---|---|
| "The link you followed has expired" when uploading | The ZIP is larger than your host's upload limit. Ask your host to raise \`upload_max_filesize\` and \`post_max_size\`, or upload the unzipped folder to \`wp-content/themes\` by SFTP. |
| "The package could not be installed. The theme is missing the style.css stylesheet" | You uploaded the full delivery bundle. Upload \`${s.slug}.zip\` from inside it. |
${kadence ? '| "These blocks are not available" during setup | Install and activate Kadence Blocks from Plugins, then choose Continue. |\n| "This block contains unexpected or invalid content" | Update Kadence Blocks, reload the editor and do not save first. If it remains, restore the page from Revisions. |\n' : ''}| Setup says a packaged file was changed or is missing | The upload was incomplete. Upload the theme ZIP again. |
| Links lead to "Page not found" | Open Settings, Permalinks and choose Save Changes. |
| Colours or fonts look old after a change | Clear your caching plugin and your browser cache. |
${forms ? '| Form messages do not arrive | Check the recipient in Theme settings, Forms. Many hosts need an SMTP service to send mail reliably. |\n' : ''}| A page looks different in the editor and on the site | Check that you are viewing the same width. The editor shows the page inside its template. |
`;

  docs['docs/ROLLBACK.md'] = `# Undo and backups

## Undo setup

${setup}, then Undo setup. It removes the pages, images, menus and settings that setup added. It keeps anything you have edited, images that other content uses, and settings you changed afterwards.

## Undo one change

- A page: open it, then Revisions in the sidebar.
- The header, footer or a template: Appearance, Editor, Patterns or Templates, then Reset in the item's menu to return to the packaged version.
- Colours and fonts: Appearance, Editor, Styles, Revisions.

## Switch to another theme

Pages, images and menus stay. Rows${forms ? ', forms' : ''} and other blocks may look different, and the header and footer belong to this theme. ${forms || o.modules.length ? 'Site features such as forms and search details stop working with the theme, because they are part of it. To keep them, install `liteforge-site-tools.zip` from the delivery bundle first. It uses the same saved data.' : ''}

## Before you update

Take a backup of the files and the database. Theme updates replace the theme's files. They never replace your pages, your settings or your edits in the Site Editor. Changes made directly to theme files are lost, so put those in a child theme.
${updates ? `
## Updates

New versions appear under Dashboard, Updates, like those of any other theme${from ? '' : ', once an update address is entered in Theme settings, Theme updates'}. In Theme settings, Theme updates you choose whether they install automatically.

Only versions signed by the maker of this theme are installed. The version you have is saved first. If the site stops working after an update, the saved version is put back.

## Go back to an earlier version

Theme settings, Theme updates, then Go back to version. The last two versions are kept there. Pages and settings do not change.
` : ''}`;

  const alt = [...build.site.assets.values()].filter((a) => a.kind === 'image').length;
  docs['docs/ACCESSIBILITY.md'] = `# Accessibility

What the theme does:

- Headings, lists, tables, landmarks and form labels are real HTML elements.
- The menu, accordions and forms work with a keyboard, and focus is always visible.
- Motion is reduced when the visitor asks for less.
- Every converted page was tested with axe-core at phone and desktop widths. The results are in the audit report in the delivery bundle.

What automated tests cannot confirm, and you should check:

- That each of the ${alt} images has alternative text that makes sense in its place.
- Reading order and wording with a screen reader.
- Any content added later.

This is not a statement of legal compliance.
`;

  docs['docs/LICENSES.md'] = `# Licences

- Theme code: GNU General Public License v2 or later.
${o.modules.some((m) => m.id === 'proofread') ? '- Word list of the spelling check: made from the SCOWL dictionaries, under permissive terms. See site-tools/build/proofread-engine/NOTICE.txt.\n' : ''}${o.modules.some((m) => m.id === 'accessibility') ? '- axe-core (accessibility checker): Mozilla Public License 2.0. See site-tools/modules/accessibility/licenses.\n' : ''}${o.fonts.length ? o.fonts.map((f) => `- ${f.name} font: ${f.licence}`).join('\n') : '- No font files are included.'}
- Text and images: from the original website. The site owner is responsible for having the right to use them.
${kadence ? '- Kadence Blocks is a separate plugin under the GPL. It is installed from WordPress.org.\n' : ''}`;

  docs['docs/CHANGELOG.md'] = `# Changelog

## ${s.version}, ${o.date}

${news}

${build.site.pages.length} pages, ${build.mapping.patterns.length} patterns, ${build.media.length} media files.
`;
  return docs;
}
