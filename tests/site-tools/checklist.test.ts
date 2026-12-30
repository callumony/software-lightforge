import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import type { Browser, BrowserContext, Page } from 'playwright';
import { REPO_ROOT } from '../../src/paths.ts';
import { adminContext, launchBrowser, openEditor } from '../../src/verify/browser.ts';
import { createSite, debugIssues, destroySite, wp, wpOk, type Combo, type SiteState } from '../../src/verify/env.ts';

const PARTS = ['liteforge-site-tools.php', 'includes', ...['checklist', 'seo', 'social', 'forms', 'redirects'].map((m) => `modules/${m}`), ...['admin', 'checklist-admin', 'checklist-editor', 'seo-admin', 'seo-breadcrumbs', 'seo-editor', 'social-admin', 'social-share', 'forms-admin', 'form-embed', 'form-field', 'form-list', 'form', 'form-submit', 'redirects-admin'].map((b) => `build/${b}`)];
const AXE = path.join(REPO_ROOT, 'node_modules/axe-core/axe.min.js');
let site: SiteState;
let browser: Browser;
let admin: BrowserContext;
let page: Page;
let ids: Record<string, number>;

const p = (text: string) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
const GOOD = p('We open at nine every morning.');
const BAD = `${GOOD}\n\n<!-- wp:heading --><h2 class="wp-block-heading">Prices</h2><!-- /wp:heading -->\n\n${p('Lorem ipsum about our prices.')}`;

// Quick Edit hides "Published" when the date is ahead of the browser's clock, which knows nothing of the site's time zone.
const PAST = `'post_date' => '2020-01-01 10:00:00', 'post_date_gmt' => '2020-01-01 10:00:00'`;
let evals = 0;
/** Runs PHP inside the site. The endpoint exists only in this test's must-use plugin and is much faster than WP-CLI. */
async function php(code: string): Promise<string> {
  const file = path.join(site.dir, `eval-${++evals}.php`);
  fs.writeFileSync(file, `<?php use Liteforge\\SiteTools\\Checklist\\{Auditor,Checks,Checklist,Content,Csv,Gate,Log,Result,Scan}; use Liteforge\\SiteTools\\{Plugin,Settings}; ${code}`);
  const r = await fetch(`${site.url}/wp-admin/admin-ajax.php?action=test_eval&n=${evals}`);
  const text = await r.text();
  assert.equal(r.status, 200, text.slice(0, 800));
  return text;
}
const json = async (code: string) => { const text = await php(code); try { return JSON.parse(text); } catch { throw new Error(text.slice(0, 1500)); } };
const str = (s: string) => JSON.stringify(s).replaceAll('$', '\\$');
const settings = (values: string) => php(`$r = Settings::update( Plugin::module( 'checklist' ), array( ${values} ) ); if ( is_wp_error( $r ) ) { echo $r->get_error_message(); status_header( 500 ); }`);
const create = async (o: { title?: string; content?: string; status?: string; type?: string; more?: string } = {}) => Number(await php(`echo wp_insert_post( wp_slash( array( 'post_type' => '${o.type ?? 'page'}', 'post_status' => '${o.status ?? 'draft'}', 'post_title' => ${str(o.title ?? 'Opening hours')}, 'post_content' => ${str(o.content ?? GOOD)}, 'post_author' => 1, ${o.more ?? ''} ) ) );`));
const status = (id: number) => php(`echo get_post_status( ${id} );`);
interface Row { id: number; event: string; route: string; outcome: string; reason: string; user_id: number; failed: number; checks: { id: string; status: string; message: string; issues: { message: string; block: number[] | null }[] }[] }
const log = (id: number): Promise<Row[]> => json(`echo wp_json_encode( Log::find( array( 'post' => ${id} ), 50 ) );`);
const brief = async (id: number) => (await log(id)).map((r) => [r.event, r.route, r.outcome, r.reason]);
const failed = (row?: Row) => row!.checks.filter((c) => c.status === 'fail').map((c) => c.id);

interface Result { ok: boolean; r: any }
const apiOn = (target: Page, p: string, data?: unknown, method = data ? 'POST' : 'GET') => target.evaluate(([url, body, m]) => (window as any).wp.apiFetch({ path: url, method: m, ...(body ? { data: body } : {}) }).then((r: unknown) => ({ ok: true, r }), (e: any) => ({ ok: false, r: e })), [p, data, method] as const) as Promise<Result>;
const api = (p: string, data?: unknown, method?: string) => apiOn(page, p, data, method);

/** The PHP 8.1 build of the test environment lacks one extension and says so at every start. */
const notices = () => debugIssues(site).filter((l) => !/PHP Startup: Unable to load dynamic library/.test(l));
const axe = async (target: Page, selector: string) => {
  await target.addScriptTag({ path: AXE });
  assert.deepEqual(await target.evaluate((s) => (window as any).axe.run(s).then((r: any) => r.violations.map((v: any) => `${v.id}: ${v.nodes.map((n: any) => n.html.slice(0, 160)).join(' | ')}`)), selector), []);
};
const openAdmin = async (tab = 'checklist') => {
  await page.goto(`${site.url}/wp-admin/admin.php?page=liteforge-site-tools&tab=${tab}`);
  await page.waitForFunction(() => (window as any).wp?.apiFetch);
};
const edit = async (id: number, ctx = admin) => {
  const editor = await openEditor(ctx, site, `post.php?post=${id}&action=edit`);
  editor.setDefaultTimeout(20000);
  return editor;
};
const state = (editor: Page) => editor.evaluate(() => {
  const s = (window as any).wp.data.select('core/editor');
  return { saved: s.getCurrentPost().status, edited: s.getEditedPostAttribute('status'), locked: s.isPostSavingLocked(), saving: s.isSavingPost() };
});
const idle = (editor: Page) => editor.waitForFunction(() => { const s = (window as any).wp.data.select('core/editor'); return s.getCurrentPostId() && !s.isSavingPost() && !s.isAutosavingPost(); });
/** Presses Publish twice, as an author does. */
const publish = async (editor: Page, name = 'Publish') => {
  await editor.locator('.editor-header').getByRole('button', { name, exact: true }).click();
  await editor.locator('.editor-post-publish-panel__header').getByRole('button', { name, exact: true }).click();
};

before(async () => {
  site = await createSite({ id: 't-checklist', kadence: false, combo: (process.env.LFST_COMBO ?? 'primary') as Combo });
  const dest = path.join(site.root, 'wp-content/plugins/liteforge-site-tools');
  for (const f of PARTS) fs.cpSync(path.join(REPO_ROOT, 'wp/site-tools', f), path.join(dest, f), { recursive: true });
  fs.writeFileSync(path.join(site.root, 'wp-content/mu-plugins/checklist-test.php'), `<?php
foreach ( array( 'wp_ajax_test_eval', 'wp_ajax_nopriv_test_eval' ) as $h ) { add_action( $h, function () { wp_set_current_user( 1 ); include ${JSON.stringify(`${site.dir.replaceAll('\\', '/')}/eval-`)} . (int) $_GET['n'] . '.php'; exit; } ); }
add_filter( 'use_block_editor_for_post', fn( $use ) => get_option( 'test_classic' ) ? false : $use );
add_filter( 'wp_is_application_passwords_available', '__return_true' );
add_action( 'lfst_content_audited', function ( $audit ) { update_option( 'test_audited', $audit, false ); } );
add_filter( 'lfst_checks', function ( $checks ) {
  $mode = get_option( 'test_extra' );
  if ( $mode ) { $checks['extra'] = array( 'title' => 'Extra check', 'help' => 'From another feature.', 'levels' => array( 'page' => 'must' ), 'callback' => function () use ( $mode ) { if ( 'throw' === $mode ) { throw new Error( 'secret path' ); } return 'fail' === $mode ? Liteforge\\SiteTools\\Checklist\\Result::fail( 'Extra failed.' ) : Liteforge\\SiteTools\\Checklist\\Result::pass(); } ); }
  return $checks;
} );`);
  await wpOk(site, ['plugin', 'activate', 'liteforge-site-tools']);
  ids = await json(`
    $p = fn( $a ) => wp_insert_post( wp_slash( $a + array( 'post_status' => 'publish', 'post_type' => 'page', 'post_author' => 1 ) ), true );
    $ids['about'] = $p( array( 'post_title' => 'About us', 'post_name' => 'about', 'post_content' => '<!-- wp:heading {"anchor":"team"} --><h2 class="wp-block-heading" id="team">Team</h2><!-- /wp:heading -->' ) );
    $ids['plans'] = $p( array( 'post_title' => 'Plans', 'post_name' => 'plans', 'post_status' => 'draft' ) );
    $ids['form'] = $p( array( 'post_title' => 'Contact form', 'post_type' => 'lfst_form', 'post_content' => '' ) );
    $ids['formDraft'] = $p( array( 'post_title' => 'Old form', 'post_type' => 'lfst_form', 'post_status' => 'draft' ) );
    $ids['news'] = wp_insert_term( 'News', 'category' )['term_id'];
    foreach ( array( 'small' => 40, 'wide' => 2600 ) as $name => $width ) {
      $image = imagecreatetruecolor( $width, 4 );
      $file = wp_upload_dir()['path'] . "/$name.png"; imagepng( $image, $file );
      $ids[ $name ] = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit' ), $file );
      $urls[ $name ] = wp_get_attachment_url( $ids[ $name ] );
    }
    update_option( 'test_urls', $urls );
    foreach ( array( 'editor', 'contributor', 'author' ) as $role ) { $ids[ $role ] = wp_create_user( $role . '1', 'pass-word', $role . '@example.test' ); ( new WP_User( $ids[ $role ] ) )->set_role( $role ); }
    $ids['app'] = 0; update_option( 'test_app', WP_Application_Passwords::create_new_application_password( 1, array( 'name' => 'test' ) )[0] );
    echo wp_json_encode( $ids );`);
  browser = await launchBrowser();
  // The first admin page compiles WordPress and can outlast the navigation timeout on a busy machine.
  admin = await adminContext(browser, site).catch(() => adminContext(browser, site));
  page = await admin.newPage();
  page.setDefaultTimeout(20000);
  await openAdmin();
});
after(async () => {
  await browser?.close();
  await destroySite('t-checklist');
});
beforeEach(() => php(`Settings::update( Plugin::module( 'checklist' ), array( 'checks' => array(), 'on_publish' => true, 'on_schedule' => true, 'on_update' => false, 'hold' => array( 'editor', 'classic', 'quick', 'bulk' ), 'reason_required' => false, 'log_days' => 365 ) ); update_option( 'test_classic', 0 ); update_option( 'test_extra', '' ); delete_option( 'lfst_checklist_unattended' );`));

test('each built-in check has a failing and a passing example', async () => {
  const cases = await json(`
    $url = get_option( 'test_urls' );
    $h = fn( $n, $t ) => '<!-- wp:heading {"level":' . $n . '} --><h' . $n . ' class="wp-block-heading">' . $t . '</h' . $n . '><!-- /wp:heading -->';
    $t = fn( $x ) => '<!-- wp:paragraph --><p>' . $x . '</p><!-- /wp:paragraph -->';
    $i = fn( $alt, $src = '/a.png', $more = '' ) => '<!-- wp:image --><figure class="wp-block-image"><img src="' . $src . '" alt="' . $alt . '"' . $more . '/></figure><!-- /wp:image -->';
    $a = fn( $href, $text = 'See our prices', $more = '' ) => $t( '<a href="' . $href . '"' . $more . '>' . $text . '</a>' );
    $c = fn( $x ) => array( 'content' => $x );
    $color = fn( $x ) => $c( '<!-- wp:paragraph {"style":{"color":{"text":"' . $x . '","background":"#ffffff"}}} --><p class="has-text-color has-background" style="color:' . $x . ';background-color:#ffffff">Text</p><!-- /wp:paragraph -->' );
    $form = fn( $ref ) => $c( '<!-- wp:liteforge/form-embed {"ref":' . $ref . '} /-->' );
    $cases = array(
      'title' => array( array( 'title' => ' ' ), array( 'title' => 'Hours' ) ),
      'title_length' => array( array( 'title' => 'Hi' ), array( 'title' => 'Opening hours' ) ),
      'title_length ' => array( array( 'title' => str_repeat( 'long ', 20 ) ), array( 'title' => 'Opening hours' ) ),
      'duplicate_title' => array( array( 'title' => 'About us' ), array( 'title' => 'About them' ) ),
      'slug' => array( array( 'slug' => '123' ), array( 'slug' => 'opening-hours' ) ),
      'slug ' => array( array( 'slug' => str_repeat( 'very-', 20 ) . 'long' ), array( 'slug' => 'copy-shop' ) ),
      'slug  ' => array( array( 'slug' => 'prices-copy' ), array( 'slug' => '%d0%bf%d1%80%d0%b8%d0%b2%d0%b5%d1%82' ) ),
      'h1' => array( $c( $h( 1, 'Second' ) ), $c( $h( 2, 'Sub' ) ) ),
      'heading_order' => array( $c( $h( 2, 'A' ) . $h( 4, 'B' ) ), $c( $h( 2, 'A' ) . $h( 3, 'B' ) . $h( 2, 'C' ) ) ),
      'min_words' => array( $c( $t( 'Few words' ) ), $c( $t( str_repeat( 'word ', 300 ) ) ) ),
      'placeholder' => array( $c( $t( 'Lorem  Ipsum dolor' ) ), $c( $t( 'Resumen de todo el año' ) ) ),
      'placeholder ' => array( $c( $t( 'Price: TODO' ) ), $c( $t( 'Final price' ) ) ),
      'image_alt' => array( $c( $i( '' ) ), $c( $i( 'Team in the garden' ) ) ),
      'image_alt ' => array( $c( $i( ' ' ) ), $c( $i( '', '/a.png', ' role="none"' ) ) ),
      'alt_filename' => array( $c( $i( 'IMG_2041' ) ), $c( $i( 'Team' , '/team.jpg' ) ) ),
      'alt_filename ' => array( $c( $i( 'team-photo', '/team-photo.jpg' ) ), $c( $i( 'Team in 2024' ) ) ),
      'large_images' => array( $c( $i( 'Wide', $url['wide'] ) ), $c( $i( 'Small', $url['small'] ) ) ),
      'featured_image' => array( array( 'thumbnail' => 0 ), array( 'thumbnail' => ${ids.small} ) ),
      'blocks' => array( $c( $t( '' ) ), $c( $t( 'Text' ) ) ),
      'blocks ' => array( $c( '<!-- wp:acme/thing --><div>Hi</div><!-- /wp:acme/thing -->' ), $c( '<!-- wp:spacer --><div style="height:100px" aria-hidden="true" class="wp-block-spacer"></div><!-- /wp:spacer -->' ) ),
      'blocks  ' => array( $c( $t( 'Text' ) ) + array( 'broken' => array( array( 0 ) ) ), $c( $t( 'Text' ) ) + array( 'broken' => array() ) ),
      'contrast' => array( $color( '#cccccc' ), $color( '#222222' ) ),
      'broken_links' => array( $c( $a( '/nothing-here/' ) ), $c( $a( '/about/' ) ) ),
      'broken_links ' => array( $c( $a( '/about/#nobody' ) ), $c( $a( home_url( '/about/#team' ) ) ) ),
      'broken_links  ' => array( $c( $a( '#nowhere' ) ), $c( $a( '#here' ) . '<!-- wp:heading {"anchor":"here"} --><h2 class="wp-block-heading" id="here">Here</h2><!-- /wp:heading -->' ) ),
      'broken_links   ' => array( $c( $a( '' ) ), $c( $a( 'tel:+123' ) . $a( 'https://example.com/x' ) ) ),
      'unpublished_links' => array( $c( $a( '/?page_id=${ids.plans}' ) ), $c( $a( '/?page_id=${ids.about}' ) ) ),
      'internal_link' => array( $c( $a( 'https://example.com/' ) ), $c( $a( '/about/' ) ) ),
      'external_links' => array( $c( $a( 'https://example.com/', 'Example', ' target="_blank"' ) ), $c( $a( 'https://example.com/', 'Example', ' target="_blank" rel="noreferrer noopener"' ) ) ),
      'link_text' => array( $c( $a( '/about/', 'Click here!' ) ), $c( $a( '/about/' ) ) ),
      'forms' => array( $form( ${ids.formDraft} ), $form( ${ids.form} ) ),
      'forms ' => array( $form( 999999 ), $c( $t( 'No form' ) ) ),
      'excerpt' => array( array( 'excerpt' => ' ' ), array( 'excerpt' => 'Summary' ), 'post' ),
      'category' => array( array( 'terms' => array( 'category' => array( (int) get_option( 'default_category' ) ) ) ), array( 'terms' => array( 'category' => array( ${ids.news} ) ) ), 'post' ),
      'tags' => array( array( 'terms' => array( 'post_tag' => array() ) ), array( 'terms' => array( 'post_tag' => array( 'x' ) ) ), 'post' ),
      'seo_title' => array( array( 'meta' => array( 'lfst_seo_title' => 'Hours' ) ), array( 'meta' => array( 'lfst_seo_title' => 'Opening hours of our shop' ) ) ),
      'seo_description' => array( array(), array( 'meta' => array( 'lfst_seo_description' => str_repeat( 'Open daily. ', 8 ) ) ) ),
      'social_image' => array( array(), array( 'meta' => array( 'lfst_seo_social_image_id' => ${ids.small} ) ) ),
    );
    $items = array_column( Checks::items( array() ), null, 'id' );
    foreach ( $cases as $name => $case ) {
      $id = trim( $name ); $check = Checks::all()[ $id ];
      foreach ( array( 'bad', 'good' ) as $n => $which ) {
        $post = new WP_Post( (object) array( 'ID' => 0, 'post_type' => $case[2] ?? 'page', 'post_status' => 'draft', 'filter' => 'raw' ) );
        $out[ $name ][ $which ] = ( $check['callback'] )( new Content( $post, $case[ $n ] + array( 'title' => 'Opening hours', 'content' => '' ) ), $items[ $id ]['options'] );
      }
    }
    $out['ids'] = array_keys( Checks::all() );
    echo wp_json_encode( $out );`);
  assert.deepEqual(cases.ids.filter((id: string) => !cases[id]), [], 'every check has examples');
  const wrong = Object.entries<any>(cases).filter(([k]) => k !== 'ids').flatMap(([name, r]) => [
    ...(r.bad.status !== 'fail' || !r.bad.message ? [`${name} should fail: ${JSON.stringify(r.bad)}`] : []),
    ...(r.good.status !== 'pass' ? [`${name} should pass: ${JSON.stringify(r.good)}`] : []),
  ]);
  assert.deepEqual(wrong, []);
  assert.deepEqual(cases.heading_order.bad.issues[0].block, [1], 'the problem points to the block');
  assert.equal(cases.title.bad.issues[0].target, 'title');
});

test('editor: a failure stops publishing, links to the block, and can be overridden with a reason', async () => {
  const id = await create({ content: BAD });
  const editor = await edit(id);
  const panel = editor.locator('.lfst-checklist-prepublish');
  await publish(editor);
  await panel.getByRole('button', { name: 'Publish anyway' }).waitFor();
  await idle(editor);
  assert.deepEqual(await state(editor), { saved: 'draft', edited: 'draft', locked: false, saving: false });
  assert.equal(await status(id), 'draft');
  assert.deepEqual(await brief(id), [['publish', 'editor', 'stopped', '']]);
  assert.equal(await editor.locator('.components-notice.is-error').count(), 0, 'no "Publishing failed" message');
  await axe(editor, '.lfst-checklist-prepublish');

  await panel.getByRole('button', { name: /^Fix: “lorem ipsum”/i }).click();
  await editor.waitForFunction(() => (window as any).wp.data.select('core/block-editor').getSelectedBlock()?.attributes.content?.toString().startsWith('Lorem'));
  assert.equal(await editor.locator('.editor-post-publish-panel').count(), 0, 'the step closes so the author can work');

  // Saving a draft still works and publishes nothing.
  await editor.evaluate(() => (window as any).wp.data.dispatch('core/editor').editPost({ excerpt: 'Changed' }));
  await editor.evaluate(() => (window as any).wp.data.dispatch('core/editor').savePost());
  await idle(editor);
  assert.equal(await status(id), 'draft');

  await publish(editor);
  await panel.getByRole('button', { name: 'Go back' }).waitFor();
  await idle(editor);
  await panel.getByRole('button', { name: 'Go back' }).click();
  await editor.locator('.editor-post-publish-panel').waitFor({ state: 'detached' });

  await publish(editor);
  await panel.getByLabel(/^Reason/).fill('Launch is today');
  await panel.getByRole('button', { name: 'Publish anyway' }).click();
  await editor.waitForFunction(() => (window as any).wp.data.select('core/editor').getCurrentPost().status === 'publish');
  assert.equal(await status(id), 'publish');
  const rows = await log(id);
  assert.deepEqual([rows[0]!.outcome, rows[0]!.reason, rows[0]!.user_id], ['overridden', 'Launch is today', 1]);
  assert.deepEqual(failed(rows[0]).includes('placeholder'), true);

  // Published content can always be updated.
  await editor.evaluate(() => (window as any).wp.data.dispatch('core/editor').editPost({ excerpt: 'Again' }));
  await editor.evaluate(() => (window as any).wp.data.dispatch('core/editor').savePost());
  await idle(editor);
  assert.equal(await php(`echo get_post( ${id} )->post_excerpt;`), 'Again');
  assert.equal((await log(id)).length, rows.length, 'updates are not checked by default');
  await editor.close();
});

test('editor: clean publish, live results, ticks, decorative images and a required reason', async () => {
  await settings(`'reason_required' => true, 'checks' => array( array( 'id' => 'own-prices', 'kind' => 'tick', 'label' => 'Prices checked by Sam', 'levels' => array( 'page' => 'must' ) ) )`);
  const id = await create({ content: `${GOOD}\n\n<!-- wp:image --><figure class="wp-block-image"><img src="/a.png" alt=""/></figure><!-- /wp:image -->` });
  const editor = await edit(id);
  await editor.evaluate(() => (window as any).wp.data.dispatch('core/interface').enableComplementaryArea('core', 'edit-post/document'));
  const panel = editor.locator('.lfst-checklist-panel');
  const toggle = panel.getByRole('button', { name: /^Publishing checks/ });
  await toggle.waitFor();
  if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
  await panel.getByText('2 must-haves missing').waitFor();
  await axe(editor, '.lfst-checklist-panel');

  await publish(editor);
  const step = editor.locator('.lfst-checklist-prepublish');
  await step.getByRole('button', { name: 'Publish anyway' }).click();
  await step.getByText('Enter a short reason first.').waitFor();
  assert.equal(await status(id), 'draft');
  await step.getByRole('button', { name: 'Go back' }).click();

  await panel.getByRole('button', { name: /^Mark as decorative/ }).click();
  await panel.getByText('1 must-have missing').waitFor();
  await panel.getByLabel('Prices checked by Sam').click();
  await panel.getByText('must-have').first().waitFor({ state: 'detached' });
  // Results follow typing.
  await editor.evaluate(() => { const d = (window as any).wp.data; d.dispatch('core/block-editor').updateBlockAttributes(d.select('core/block-editor').getBlocks()[0].clientId, { content: 'TODO' }); });
  await panel.getByText('1 must-have missing').waitFor();
  await editor.evaluate(() => { const d = (window as any).wp.data; d.dispatch('core/block-editor').updateBlockAttributes(d.select('core/block-editor').getBlocks()[0].clientId, { content: 'Open daily.' }); });
  await panel.getByText('must-have missing').waitFor({ state: 'detached' });

  await publish(editor);
  await editor.waitForFunction(() => (window as any).wp.data.select('core/editor').getCurrentPost().status === 'publish');
  assert.deepEqual((await brief(id))[0], ['publish', 'editor', 'passed', '']);
  await editor.close();
});

test('editor: every Fix link leads to the right place', async () => {
  await settings(`'checks' => array( array( 'id' => 'tags', 'kind' => 'check', 'levels' => array( 'post' => 'nice' ) ) )`);
  const id = await create({ type: 'post', title: 'Hi', more: `'post_name' => '123'` });
  const editor = await edit(id);
  await editor.evaluate(() => (window as any).wp.data.dispatch('core/interface').enableComplementaryArea('core', 'edit-post/document'));
  const panel = editor.locator('.lfst-checklist-panel');
  const toggle = panel.getByRole('button', { name: /^Publishing checks/ });
  await toggle.waitFor();
  if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
  const row = (label: string) => `document.activeElement?.getAttribute('aria-label') === 'Edit ${label}'`;
  const inside = (selector: string) => `!! document.activeElement?.closest('${selector}')`;
  const panelOf = (title: string) => `document.activeElement?.tagName === 'INPUT' && document.activeElement.closest('.components-panel__body')?.querySelector('h2')?.textContent === '${title}'`;
  const places = {
    'Has an excerpt': `${row('Excerpt')} || ${inside('.editor-post-excerpt, .editor-post-excerpt__dropdown')}`,
    'Has a featured image': inside('.editor-post-featured-image, [data-field-id="featured_media"]'),
    'Has a category': panelOf('Categories'), 'Has tags': panelOf('Tags'),
    'Search result description': inside('.lfst-seo-panel'), 'Has an image for sharing': inside('.lfst-social-panel'),
    'Readable page address': `${row('Slug')} || ${inside('.editor-post-url__panel-toggle')}`,
  };
  const wrong: string[] = [];
  for (const [title, place] of Object.entries(places)) {
    await panel.getByRole('button', { name: `Fix: ${title}`, exact: true }).click();
    await editor.waitForFunction(place, undefined, { timeout: 6000 }).catch(async () => wrong.push(`${title}: ${await editor.evaluate(() => document.activeElement?.outerHTML.slice(0, 300))}`));
  }
  await panel.getByRole('button', { name: 'Fix: Title length', exact: true }).click();
  await editor.frameLocator('iframe[name="editor-canvas"]').locator('.editor-post-title__input:focus').waitFor({ timeout: 6000 }).catch(() => wrong.push('title'));
  assert.deepEqual(wrong, []);
  await editor.close();
});

test('editor: a broken check, a dead network and a broken block never trap the author', async () => {
  const id = await create({ content: BAD });
  const editor = await edit(id);
  await editor.route(/checklist(%2F|\/)run/, (r) => r.abort());
  await publish(editor);
  // The server still judges the content and says so.
  await editor.locator('.lfst-checklist-prepublish').getByText(/was saved but not published\. Must-haves missing: No placeholder text/).waitFor();
  await idle(editor);
  assert.equal(await status(id), 'draft');
  assert.equal((await log(id))[0]!.outcome, 'held');
  assert.equal((await state(editor)).locked, false);
  await editor.locator('.lfst-checklist-prepublish').getByRole('button', { name: 'Publish anyway' }).click();
  await editor.waitForFunction(() => (window as any).wp.data.select('core/editor').getCurrentPost().status === 'publish');
  await editor.close();

  await php(`update_option( 'test_extra', 'throw' );`);
  const other = await create({ title: 'Second page', content: '<!-- wp:heading --><h3 class="odd">Wrong level</h3><!-- /wp:heading -->' });
  const second = await edit(other);
  await publish(second);
  const step = second.locator('.lfst-checklist-prepublish');
  await step.getByText('Heading has content the editor cannot read').waitFor();
  await idle(second);
  await step.getByRole('button', { name: 'Publish anyway' }).click();
  await second.waitForFunction(() => (window as any).wp.data.select('core/editor').getCurrentPost().status === 'publish');
  const row = (await log(other))[0]!;
  assert.equal(row.outcome, 'overridden');
  assert.deepEqual(failed(row).includes('blocks'), true, 'the server knows about damaged blocks from the editor');
  assert.equal(row.checks.find((c) => c.id === 'extra')?.status, 'error');
  await second.close();
});

test('editor: updates ask in a window when chosen, schedules ask too', async () => {
  await settings(`'on_update' => true`);
  const id = await create({ title: 'Live page', status: 'publish' });
  const editor = await edit(id);
  await editor.evaluate(() => { const d = (window as any).wp.data; d.dispatch('core/block-editor').updateBlockAttributes(d.select('core/block-editor').getBlocks()[0].clientId, { content: 'TODO' }); });
  await editor.locator('.editor-header').getByRole('button', { name: 'Save', exact: true }).click();
  const modal = editor.locator('.lfst-checklist-modal');
  await modal.getByRole('button', { name: 'Update anyway' }).waitFor();
  assert.match(await php(`echo get_post( ${id} )->post_content;`), /We open/);
  await axe(editor, '.lfst-checklist-modal');
  await modal.getByRole('button', { name: 'Update anyway' }).click();
  await modal.waitFor({ state: 'detached' });
  await idle(editor);
  assert.match(await php(`echo get_post( ${id} )->post_content;`), /TODO/);
  assert.deepEqual((await brief(id)).slice(0, 2).map((r) => [r[0], r[2]]), [['update', 'overridden'], ['update', 'stopped']]);
  await editor.close();

  const later = await create({ content: BAD, title: 'Later page' });
  const second = await edit(later);
  await second.evaluate(() => (window as any).wp.data.dispatch('core/editor').editPost({ date: '2050-01-01T10:00:00' }));
  await publish(second, 'Schedule');
  await second.locator('.lfst-checklist-prepublish').getByRole('button', { name: 'Schedule anyway' }).click();
  await second.waitForFunction(() => (window as any).wp.data.select('core/editor').getCurrentPost().status === 'future');
  assert.deepEqual((await brief(later))[0], ['schedule', 'editor', 'overridden', '']);
  // The decision still counts when the time comes, but not for new problems.
  const go = (x: number) => php(`global $wpdb; $wpdb->update( $wpdb->posts, array( 'post_date' => '2020-01-01 10:00:00', 'post_date_gmt' => '2020-01-01 10:00:00' ), array( 'ID' => ${x} ) ); clean_post_cache( ${x} ); wp_set_current_user( 0 ); do_action( 'publish_future_post', ${x} );`);
  await settings(`'hold' => array( 'editor', 'scheduled' )`);
  await go(later);
  assert.equal(await status(later), 'publish');
  assert.deepEqual((await brief(later))[0], ['publish', 'scheduled', 'overridden', '']);
  await second.close();

  const plain = await create({ content: BAD, title: 'Third page', status: 'future', more: `'post_date' => '2050-01-01 10:00:00', 'post_date_gmt' => '2050-01-01 10:00:00'` });
  assert.equal(await status(plain), 'future');
  await go(plain);
  assert.equal(await status(plain), 'draft');
  assert.deepEqual((await brief(plain))[0], ['publish', 'scheduled', 'held', '']);
  await page.goto(`${site.url}/wp-admin/`);
  await page.getByText('Publishing checks: not everything was published').waitFor();
  await page.getByRole('link', { name: 'Hide this message' }).click();
  await page.waitForLoadState();
  assert.equal(await page.getByText('Publishing checks: not everything was published').count(), 0);

  await settings(`'hold' => array( 'editor' )`);
  const recorded = await create({ content: BAD, title: 'Fourth page', status: 'future', more: `'post_date' => '2050-01-01 10:00:00', 'post_date_gmt' => '2050-01-01 10:00:00'` });
  await go(recorded);
  assert.equal(await status(recorded), 'publish');
  assert.deepEqual((await brief(recorded))[0], ['publish', 'scheduled', 'recorded', '']);
  await openAdmin();
});

test('REST: same results as the editor, overrides only with the right to publish', async () => {
  const id = await create({ content: 'x' });
  const fields = { content: `${BAD}<!-- wp:image --><figure class="wp-block-image"><img src="/a.png" alt=""/></figure><!-- /wp:image -->`, title: 'Our prices' };
  const live = (await api('/liteforge/v1/checklist/run', { post: id, fields })).r;
  const saved = (await api(`/wp/v2/pages/${id}`, { ...fields, status: 'publish' })).r;
  assert.equal(saved.status, 'draft');
  assert.equal(saved.lfst_checklist.outcome, 'held');
  assert.match(saved.lfst_checklist.message, /“Our prices” was saved but not published/);
  const short = (checks: any[]) => checks.map((c) => [c.id, c.status, c.message, c.issues]);
  assert.deepEqual(short((await log(id))[0]!.checks), short(live.checks), 'browser and server agree');

  const signIn = async (user: string) => { const ctx = await adminContext(browser, { ...site, adminUser: user, adminPass: 'pass-word' }); const tab = await ctx.newPage(); await tab.goto(`${site.url}/wp-admin/post-new.php`); await tab.waitForFunction(() => (window as any).wp?.apiFetch); return { ctx, tab }; };
  const contributor = await signIn('contributor1');
  const own = Number(await php(`echo wp_insert_post( wp_slash( array( 'post_type' => 'post', 'post_title' => 'Mine', 'post_content' => ${str(BAD)}, 'post_author' => ${ids.contributor} ) ) );`));
  const denied = await apiOn(contributor.tab, `/wp/v2/posts/${own}`, { title: 'Mine too', lfst_checklist: { override: { reason: 'x' } } });
  assert.deepEqual([denied.ok, denied.r.code], [false, 'lfst_checklist_override']);
  assert.equal(await status(own), 'draft');
  assert.equal((await apiOn(contributor.tab, '/liteforge/v1/checklist/run', { post: own })).ok, true);
  for (const [path, data] of [['/run', { post: id }], ['/tick', { post: id, item: 'x', done: true }], ['/decorative', { post: id, image: 'a', decorative: true }], ['/log', undefined], [`/log/${(await log(id))[0]!.id}`, undefined], ['/scan', undefined], ['/scan/step', { id: 'x', last: 0 }]] as const) {
    const r = await apiOn(contributor.tab, `/liteforge/v1/checklist${path}`, data);
    assert.deepEqual([path, r.ok, r.r.code], [path, false, 'rest_forbidden']);
  }
  const csv = await contributor.ctx.request.get(`${site.url}/wp-admin/admin-post.php?action=lfst_checklist_export`);
  assert.equal(csv.status(), 403);
  await contributor.ctx.close();
  assert.equal((await fetch(`${site.url}/wp-json/liteforge/v1/checklist/log`)).status, 401);

  await settings(`'reason_required' => true`);
  const noReason = await api(`/wp/v2/pages/${id}`, { status: 'publish', lfst_checklist: { override: {} } });
  assert.deepEqual([noReason.ok, noReason.r.code], [false, 'lfst_checklist_reason']);
  const done = await api(`/wp/v2/pages/${id}`, { status: 'publish', lfst_checklist: { override: { reason: 'Agreed' } } });
  assert.deepEqual([done.r.status, done.r.lfst_checklist.outcome], ['publish', 'overridden']);
  assert.equal((await fetch(`${site.url}/wp-json/wp/v2/pages/${id}`).then((r) => r.json())).lfst_checklist, undefined, 'visitors do not see results');

  // Apps with a password: recorded by default, held when chosen.
  const auth = `Basic ${Buffer.from(`${site.adminUser}:${await php(`echo get_option( 'test_app' );`)}`).toString('base64')}`;
  const app = async (x: number) => (await fetch(`${site.url}/wp-json/wp/v2/pages/${x}`, { method: 'POST', headers: { Authorization: auth, 'Content-Type': 'application/json' }, body: JSON.stringify({ status: 'publish' }) })).json();
  const first = await create({ content: BAD, title: 'From an app' });
  assert.equal((await app(first)).status, 'publish');
  assert.deepEqual(await brief(first), [['publish', 'api', 'recorded', '']]);
  await settings(`'hold' => array( 'api' )`);
  const second = await create({ content: BAD, title: 'From an app again' });
  assert.equal((await app(second)).status, 'draft');
  assert.deepEqual(await brief(second), [['publish', 'api', 'held', '']]);
});

test('classic editor: kept as draft with a message, ticks and override', async () => {
  await php(`update_option( 'test_classic', 1 );`);
  await settings(`'checks' => array( array( 'id' => 'own-prices', 'kind' => 'tick', 'label' => 'Prices checked by Sam', 'levels' => array( 'page' => 'must' ) ) )`);
  const id = await create({ content: BAD, title: 'Classic page' });
  await page.goto(`${site.url}/wp-admin/post.php?post=${id}&action=edit`);
  await page.locator('#lfst-checklist').getByText('Placeholder text was left').waitFor();
  await page.locator('#publish').click();
  await page.getByText(/“Classic page” was saved but not published\. Must-haves missing: .*Prices checked by Sam/).waitFor();
  assert.equal(await page.getByText('Page published').count(), 0);
  assert.equal(await status(id), 'draft');
  await page.getByLabel('Prices checked by Sam').check();
  await page.getByLabel('Publish even if must-haves are missing').check();
  await page.getByLabel('Reason (optional)').fill('Asked by the boss');
  await page.locator('#publish').click();
  await page.getByText('Page published').waitFor();
  assert.equal(await status(id), 'publish');
  assert.deepEqual(await brief(id), [['publish', 'classic', 'overridden', 'Asked by the boss'], ['publish', 'classic', 'held', '']]);
  assert.equal(failed((await log(id))[0]).includes('own-prices'), false);
});

test('Quick Edit and bulk edit keep content as a draft and say why', async () => {
  const [one, two, good] = [await create({ content: BAD, title: 'Quick page', more: PAST }), await create({ content: BAD, title: 'Bulk page' }), await create({ title: 'Fine page' })];
  await page.goto(`${site.url}/wp-admin/edit.php?post_type=page`);
  await page.locator(`#post-${one}`).hover();
  await page.locator(`#post-${one}`).getByRole('button', { name: /Quick edit/i }).click();
  await page.locator(`#edit-${one} select[name="_status"]`).selectOption('publish');
  await page.locator(`#edit-${one} .save`).click();
  await page.locator(`#edit-${one}`).getByText('“Quick page” was saved but not published').waitFor();
  assert.equal(await status(one), 'draft');
  assert.deepEqual(await brief(one), [['publish', 'quick', 'held', '']]);

  await page.goto(`${site.url}/wp-admin/edit.php?post_type=page`);
  await page.locator(`#post-${one}`).getByText('Must-haves missing').waitFor();
  for (const id of [two, good]) await page.locator(`#cb-select-${id}`).check();
  await page.locator('#bulk-action-selector-top').selectOption('edit');
  await page.locator('#doaction').click();
  await page.locator('#bulk-edit select[name="_status"]').selectOption('publish');
  await page.locator('#bulk_edit').click();
  await page.getByText('“Bulk page” was saved but not published').waitFor();
  assert.deepEqual([await status(two), await status(good)], ['draft', 'publish']);
  assert.deepEqual([await brief(two), await brief(good)], [[['publish', 'bulk', 'held', '']], [['publish', 'bulk', 'passed', '']]]);
});

test('XML-RPC, WP-CLI and other code: recorded by default, held when chosen', async () => {
  const rpc = async (id: number) => (await fetch(`${site.url}/xmlrpc.php`, { method: 'POST', body: `<?xml version="1.0"?><methodCall><methodName>wp.editPost</methodName><params><param><value><int>1</int></value></param><param><value><string>${site.adminUser}</string></value></param><param><value><string>${site.adminPass.replaceAll('&', '&amp;').replaceAll('<', '&lt;')}</string></value></param><param><value><int>${id}</int></value></param><param><value><struct><member><name>post_status</name><value><string>publish</string></value></member></struct></value></param></params></methodCall>` })).text();
  const cli = (id: number, ...more: string[]) => wp(site, ['post', 'update', String(id), '--post_status=publish', ...more]);
  const code = (id: number, more = '') => php(`wp_update_post( array( 'ID' => ${id}, 'post_status' => 'publish', ${more} ) );`);
  const make = (title: string) => create({ content: BAD, title });

  const [a, b, c, d] = [await make('Rpc one'), await make('Cli one'), await make('Code one'), await make('Direct')];
  assert.match(await rpc(a), /<boolean>1/);
  const out = await cli(b);
  assert.match(out.stderr, /Warning: Must-haves missing: No placeholder text/);
  await code(c);
  await php(`wp_publish_post( ${d} );`);
  for (const [id, route] of [[a, 'xmlrpc'], [b, 'cli'], [c, 'other'], [d, 'other']] as const) {
    assert.deepEqual([await status(id), await brief(id)], ['publish', [['publish', route, 'recorded', '']]]);
  }
  await settings(`'hold' => array( 'xmlrpc', 'cli', 'other' )`);
  const [e, f, g] = [await make('Rpc two'), await make('Cli two'), await make('Code two')];
  await rpc(e);
  assert.match((await cli(f)).stderr, /“Cli two” was saved but not published/);
  await code(g);
  for (const [id, route] of [[e, 'xmlrpc'], [f, 'cli'], [g, 'other']] as const) {
    assert.deepEqual([await status(id), await brief(id)], ['draft', [['publish', route, 'held', '']]]);
  }
  await cli(f, '--lfst_checklist_override=Import job');
  await code(g, `'lfst_checklist_override' => 'Script'`);
  assert.deepEqual([(await brief(f))[0], (await brief(g))[0]], [['publish', 'cli', 'overridden', 'Import job'], ['publish', 'other', 'overridden', 'Script']]);

  // New content in one step, and content that comes back from the trash.
  const fresh = await create({ content: BAD, title: 'New at once', status: 'publish' });
  assert.deepEqual([await status(fresh), await brief(fresh)], ['draft', [['publish', 'other', 'held', '']]]);
  await php(`add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 ); wp_trash_post( ${g} ); wp_untrash_post( ${g} );`);
  assert.deepEqual([await status(g), (await brief(g)).length], ['publish', 2], 'restoring is not publishing');
});

test('settings screen: levels, limits, order and own checks', async () => {
  await openAdmin();
  const list = page.locator('.lfst-checks-list');
  await list.waitFor();
  await axe(page, '.lfst-checks');
  await page.getByLabel('Levels for').selectOption('page');
  await page.getByLabel('Has a title, level for Pages').selectOption('nice');
  const slug = list.locator('[data-check="slug"]');
  await slug.getByText('Limits').click();
  await slug.getByLabel('Most characters').fill('20');
  await slug.getByRole('button', { name: 'Move up: Readable page address' }).click();
  assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('aria-label')), 'Move up: Readable page address');
  const add = page.locator('.lfst-checks-new');
  await add.getByLabel('Name').fill('Prices checked by Sam');
  await add.getByRole('button', { name: 'Add check' }).click();
  await add.getByLabel('Kind').selectOption('excludes');
  await add.getByLabel('Name').fill('Old brand name');
  await add.getByLabel('Text to look for').fill('Acme (old)');
  await add.getByRole('button', { name: 'Add check' }).click();
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.getByText('Changes saved.').first().waitFor();
  const items = await json(`echo wp_json_encode( Checks::active( 'page' ) );`);
  assert.deepEqual(items.slice(0, 2).map((i: any) => [i.kind, i.title, i.level]), [['excludes', 'Old brand name', 'must'], ['tick', 'Prices checked by Sam', 'must']]);
  const by = Object.fromEntries(items.map((i: any, n: number) => [i.id, { ...i, n }]));
  assert.equal(by.title.level, 'nice');
  assert.equal(by.slug.options.max, 20);
  assert.ok(by.slug.n < by.duplicate_title.n, 'the new order is kept');

  const id = await create({ content: p('Made by ACME  (Old).'), title: 'Own rules' });
  const audit = (await api('/liteforge/v1/checklist/run', { post: id })).r;
  assert.deepEqual(audit.checks.filter((c: any) => c.id.startsWith('own-')).map((c: any) => [c.status, c.issues[0].block]), [['fail', [0]], ['fail', null]]);

  page.once('dialog', (d) => d.accept());
  const own = list.locator('li', { hasText: 'Old brand name' });
  await own.getByText('Change or delete').click();
  await own.getByRole('button', { name: 'Delete this check' }).click();
  await page.getByRole('button', { name: 'Save changes' }).click();
  await page.waitForFunction(() => !document.querySelector('.is-busy'));
  assert.equal((await json(`echo wp_json_encode( Checks::active( 'page' ) );`)).filter((i: any) => i.kind === 'excludes').length, 0);

  const bad = await api('/liteforge/v1/settings/checklist', { checks: [{ id: 'title_length', kind: 'check', levels: {}, options: { min: 90, max: 10 } }] });
  assert.equal(bad.ok, false);
  await page.getByRole('tab', { name: 'When and where' }).click();
  await page.getByLabel('Ask for a reason to publish anyway').waitFor();
  await axe(page, '.lfst-checks');
});

test('audit log: list, filters, details, CSV, retention, privacy and the hook', async () => {
  await php(`global $wpdb; $wpdb->query( "TRUNCATE {$wpdb->prefix}lfst_checklist_log" );`);
  const good = await create({ title: 'Good one', status: 'publish' });
  await settings(`'hold' => array()`);
  const bad = Number(await php(`wp_set_current_user( ${ids.editor} ); echo wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => '=HYPERLINK("x")', 'post_content' => ${str(BAD)}, 'lfst_checklist_override' => '+cmd reason' ) ) );`));
  const hook = await json(`echo wp_json_encode( get_option( 'test_audited' ) );`);
  assert.deepEqual([hook.post_id, hook.outcome, hook.route, hook.event, hook.reason, hook.user_id], [bad, 'overridden', 'other', 'publish', '+cmd reason', ids.editor]);
  assert.ok(hook.id && hook.checks.length > 5);

  await openAdmin();
  await page.getByRole('tab', { name: 'Audit log' }).click();
  const table = page.locator('.lfst-checks table');
  await table.getByText('Good one').waitFor();
  assert.equal(await table.locator('tbody tr').count(), 2);
  await axe(page, '.lfst-checks');
  await page.getByLabel('Person').selectOption({ label: 'editor1' });
  await table.getByText('Good one').waitFor({ state: 'detached' });
  assert.equal(await table.locator('tbody tr').count(), 1);
  const href = (await page.getByRole('link', { name: 'Export these entries (CSV)' }).getAttribute('href'))!;
  const csv = await (await admin.request.get(href)).text();
  assert.match(csv, /"'=HYPERLINK\(""x""\)"/);
  assert.match(csv, /'\+cmd reason/);
  assert.match(csv, /No placeholder text: Not done \(must have\)/);
  assert.doesNotMatch(csv, /Good one/);
  assert.equal((await admin.request.get(href.replace(/_wpnonce=\w+/, '_wpnonce=wrong'))).status(), 403);
  await table.getByRole('button', { name: /^Show details/ }).click();
  await page.getByText('Placeholder text was left on the page').waitFor();
  await page.locator('.lfst-checks-facts').getByText('+cmd reason').waitFor();
  await axe(page, '.lfst-checks');
  await page.getByRole('button', { name: 'Back to the list' }).click();
  assert.equal((await api('/liteforge/v1/checklist/log?outcome=passed&search=Good')).r.total, 1);
  assert.equal((await api('/liteforge/v1/checklist/log?search=cmd')).r.total, 1);
  assert.equal((await api('/liteforge/v1/checklist/log?from=2050-01-01')).r.total, 0);
  assert.equal((await api('/liteforge/v1/checklist/log?outcome=nonsense')).ok, false);

  const personal = await json(`$e = apply_filters( 'wp_privacy_personal_data_exporters', array() )['lfst-checklist']['callback']( 'editor@example.test' ); $r = apply_filters( 'wp_privacy_personal_data_erasers', array() )['lfst-checklist']['callback']( 'editor@example.test' ); echo wp_json_encode( array( $e, $r ) );`);
  assert.equal(personal[0].data.length, 1);
  assert.match(JSON.stringify(personal[0]), /\+cmd reason/);
  assert.equal(personal[1].items_removed, true);
  const erased = (await log(bad))[0]!;
  assert.deepEqual([erased.user_id, erased.reason], [0, '']);

  await settings(`'log_days' => 30`);
  await php(`global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}lfst_checklist_log SET created = '2020-01-01 00:00:00' WHERE post_id = ${bad}" ); do_action( 'lfst_checklist_cleanup' );`);
  assert.deepEqual([(await log(bad)).length, (await log(good)).length], [0, 1]);
  assert.equal(await php(`echo wp_next_scheduled( 'lfst_checklist_cleanup' ) > time() ? 'yes' : 'no';`), 'yes');
});

test('checks all published content in batches', async () => {
  await openAdmin();
  await page.getByRole('tab', { name: 'Check published content' }).click();
  await page.getByRole('button', { name: 'Check all published content' }).click();
  await page.getByText(/^Checked on .* With missing must-haves: [1-9]/).waitFor({ timeout: 60000 });
  await page.getByRole('heading', { name: 'Most common problems' }).waitFor();
  await axe(page, '.lfst-checks');
  const scan = (await api('/liteforge/v1/checklist/scan')).r;
  assert.deepEqual([scan.state, scan.done, scan.passed + scan.failed], ['done', scan.total, scan.total]);
  await page.getByRole('button', { name: /^Show details/ }).first().click();
  await page.locator('.lfst-checks-facts').waitFor();
  const again = (await api('/liteforge/v1/checklist/scan', {}, 'POST')).r;
  assert.equal((await api('/liteforge/v1/checklist/scan/step', { id: again.id, last: 12345 })).r.code, 'lfst_scan_busy');
  assert.equal((await api('/liteforge/v1/checklist/scan/step', { id: 'old', last: 0 })).r.code, 'lfst_scan_gone');
});

test('other modules can add checks, and everything stops when the feature is off', async () => {
  await php(`update_option( 'test_extra', 'fail' );`);
  const id = await create({ title: 'Extra page' });
  assert.deepEqual((await api('/liteforge/v1/checklist/run', { post: id })).r.checks.find((c: any) => c.id === 'extra'), { id: 'extra', title: 'Extra check', kind: 'check', level: 'must', status: 'fail', message: 'Extra failed.', issues: [], more: 0 });
  assert.equal((await api(`/wp/v2/pages/${id}`, { status: 'publish' })).r.status, 'draft');
  await php(`update_option( 'test_extra', '' );`);

  // Without the SEO feature the checks that need it do not apply.
  await php(`Plugin::set_enabled( array( 'checklist' ) );`);
  const audit = (await api('/liteforge/v1/checklist/run', { post: id })).r;
  assert.deepEqual(['seo_title', 'seo_description'].map((x) => audit.checks.find((c: any) => c.id === x).status), ['skip', 'skip']);

  await php(`Plugin::set_enabled( array( 'seo' ) );`);
  const off = await create({ content: BAD, title: 'Feature off' });
  const saved = (await api(`/wp/v2/pages/${off}`, { status: 'publish' })).r;
  assert.deepEqual([saved.status, saved.lfst_checklist], ['publish', undefined]);
  assert.equal((await api('/liteforge/v1/checklist/log')).ok, false);
  const editor = await edit(off);
  assert.equal(await editor.evaluate(() => typeof (window as any).lfstChecklist), 'undefined');
  await editor.close();
  assert.equal(await php(`do_action( 'lfst_checklist_cleanup' ); echo count( Log::find( array(), 500 ) ) > 0 ? 'kept' : 'lost';`), 'kept');
  await php(`Plugin::set_enabled( array_keys( Plugin::modules() ) );`);
});

test('nothing was written to the PHP log', () => assert.deepEqual(notices(), []));
