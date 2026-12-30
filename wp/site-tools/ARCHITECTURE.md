# Site Tools: how to build a module

Liteforge Site Tools is a WordPress plugin that adds portable features to sites built with Liteforge themes. The theme
must work without it, and the plugin must work with any block theme.

## Runs from a plugin or from inside a theme

The same code ships two ways: embedded in every generated theme (the normal case, menu "Theme settings") and as an
optional standalone plugin (menu "Site Tools"). So:

- `register()` may run after `plugins_loaded` has already fired. Never hook `plugins_loaded`; hook `init` or later, or
  act directly in `register()`.
- Use `LFST_DIR` and `LFST_URL` for paths and URLs, never `plugin_dir_*`, `plugins_url` or `plugin_basename`.
- Create tables or schedules lazily as well as in `activate()`, because a theme can be switched without a page load
  from this code.
- In UI text refer to "this screen" or to the feature by name, not to "the plugin" or "Site Tools".

## Layout

- `modules/<id>/module.php` returns `new class() implements Module {}` or an instance of a class defined in the same
  directory. See `includes/interface-module.php`. Optional public methods: `activate()`, `deactivate()`.
- `src/<name>/index.jsx` is built to `build/<name>/index.js` + `index.asset.php`. `view.js` is a front-end bundle.
  `block.json`, `style.css` and `render.php` beside it are copied. Import `@wordpress/*` normally; they become `wp.*`
  globals. Build only yours: `node scripts/build-wp.ts wp/site-tools --only <name>`.
- An admin bundle named `src/<id>-admin/index.jsx` loads automatically on the Site Tools screen. It can replace the
  generated form with `window.lfst.registerPanel( id, Panel )`; Panel gets
  `{ module, settings, setSettings, save, saveValues, saving }`. `window.lfst.SettingsForm` (prop `only`: key list) and
  `window.lfst.Field` are reusable. A plain settings form needs no JavaScript: it is generated from `schema()`.
  Schema properties support `title`, `description`, `default`, `enum` + `enumNames`, `multiline`, `hidden`.
- Settings: `Settings::get( $this )`; REST `liteforge/v1/settings/<id>`. Cross-field sanitizing: `lfst_sanitize_settings`.
- Another module: `Plugin::module( 'seo' )`, `Plugin::is_enabled( 'seo' )`. Never assume another module is enabled.
- Do not edit `includes/` or `src/admin/` (shared). If you need a change there, say so in your report.

## Rules

- PHP 8.1+, WordPress 7.0+. Namespace `Liteforge\SiteTools\<ModuleNamespace>`. Prefix hooks, options, meta and handles
  with `lfst_` / `lfst-`; blocks are `liteforge/<name>`. Text domain `liteforge-site-tools`. Every string translatable.
- WordPress Coding Standards formatting. Every function, method and hook has a docblock with description, `@param` and
  `@return`: the function reference is generated from them and the build fails on gaps.
- Capability check and nonce or REST permission callback on every mutation; strict `args` schemas; sanitize input;
  escape late and for context; `$wpdb->prepare`. No `eval`, remote code, hard-coded credentials, tracking or remote
  assets. No outbound request unless the owner configured it.
- Assets load only on requests that use them, with `defer` where safe. No jQuery on the front end.
- Front-end UI: keyboard operable, visible focus, correct ARIA, respects reduced motion, inherits theme colours and fonts.
- UI copy: plain, short, sentence case, specific errors that say how to fix the problem. No filler and no marketing.
- Nothing is faked. If something cannot be known or done, the UI says so.
- Comments only where the reason is not obvious from the code.

## Existing interfaces

- Consent: PHP filter `lfst_consent_services`; `Plugin::module( 'consent' )->services()`, `can_ask()`, `view()`. JS handle
  `lfst-consent`, `window.lfstConsent`. Mark scripts that need consent with `data-lfst-consent`.
- SEO: `Seo\breadcrumb_trail()`, `Seo\Document`, meta `lfst_seo_*`, action `lfst_import_seo`.
- Deleting anything a person made goes through the `trash` module when it is enabled: post types use `wp_trash_post()`;
  other records call `apply_filters( 'lfst_trash_record', false, $type, $id, $label, $data )`, which returns true when the
  bin has stored it. If it returns false, delete as usual. To restore, listen to `lfst_restore_record`
  ( `$restored`, `$type`, `$id`, `$data` ) and return true or a `WP_Error`. Optional: `lfst_purge_record` deletes the
  record's own files, `lfst_trash_types` gives a type its label and capability, and `lfst_trash_collects` returning false
  deletes for real.

- Redirects: action `lfst_import_redirects`, `Plugin::module( 'redirects' )->import( $list )`,
  `Redirects\Redirects::screen_url( [ 'from' => '/old/' ] )`.
- Connections: keys for outside services. `Connections\credential( $id )` returns the key or an empty string;
  `credential_status()`, `save_credential()` and `delete_credential()` are its companions and also work while the module
  is switched off. The filter `lfst_credentials` (`[ id => [ 'check' => callable ] ]`) lets a module save its key through
  the connections REST route. Never store a key yourself.
- Publishing checks: filter `lfst_checks` adds a check (example in `class-checks.php`), action `lfst_content_audited( $audit )`,
  REST field `lfst_checklist` on content.
- Security: actions `lfst_security_finding`, `lfst_security_setting_changed( $key, $new, $old, $title )`,
  `lfst_security_login_locked`.
- Backups: actions `lfst_backup_finished( $backup )`, `lfst_backup_failed( $reason )`, `lfst_backup_restored( $backup )`.
- Accessibility: action `lfst_accessibility_checked( $target, $problems, $reviews )`. On `lfst_accessibility_frame`, stop
  counting visits: the page is only being checked.
- Library: filter `lfst_library_capability`, constant `LFST_LIBRARY_DIR`. Backups store it as the part `library`.
- Proofreading: filters `lfst_proofread_variant` and `lfst_proofread_capability`. `node scripts/build-words.ts` makes its word list, and its
  grammar rules are in `src/proofread-engine/rules.js`; each rule also needs a name and a reason in `labels.jsx`.
- Overview: the filter `lfst_overview_items` adds a line to the first screen: `area`, `level` (problem, look, good or off),
  `text`, and `tab` (a feature) or `url`. Report only what the feature has recorded.
- Tabs are grouped in `GROUPS` in `src/admin/index.jsx`. A feature that is not listed there appears under "More".
- Switching a feature on or off calls its `activate()` or `deactivate()`.
- Google: `Connections\Google::request( $method, $url, $body )` signs in with the owner's key and calls a Google API.
- Brand kit: `src/brand-admin/palette.js` knows what each colour is for, sorts and groups a palette and shuffles it. It runs
  without a browser, and the Liteforge app imports it too, with types in `palette.d.ts`. Keep it free of `@wordpress/*`.
  A colour the owner removes stays in the global styles as `var(--wp--preset--color--<replacement>)` with its old value
  under `was`, so nothing that uses it turns transparent. `Colors::current()['removed']` lists these. Never show them as
  colours to choose.
- Policies: filters `lfst_policy_findings` and `lfst_policy_sections`.
- Shortcodes: saved ones are posts of type `lfst_shortcode`, and their name is the shortcode.
- Activity log: `Activity\Log::add( $event, $label, $target )`. New events need a name in `Recorder::events()`.
- AI: `Ai\ask()`, `Ai\is_ready()`, `Ai\can_use()`.
- Theme updates (`updates`): the source is the `Update URI` line in style.css, unless the owner chose another. Releases are
  described by a signed `update.json` (`src/release/update.ts` writes it, `Updates\Manifest` reads it). Actions
  `lfst_theme_verified( $theme, $public_key )` after a verified update and `lfst_theme_restored( $installed, $left )` after an
  earlier version came back. Option `lfst_theme_kept` (`[ theme => [ path => sha256 ] ]`) lists packaged files of earlier versions
  that content still uses. Copies of versions are in `theme-versions` inside the backup folder, or in
  `wp-content/lfst-theme-versions-<random>`.
- An update replaces the theme folder. Only unlisted files in `blocks/` and `languages/`, and packaged `assets/` that content
  uses, are carried over. Never write anything else into the theme folder: use an option, uploads or a private folder.
- To change stored data between versions, hook `lfst_upgraded( $new, $old )` (`includes/class-upgrade.php`). It fires once on
  `init` (priority 99) after any change of version, also to a lower one, and must be safe to run twice. Features that are new in
  a version are switched on and their `activate()` is called.
- Forms: `lfst_form_submitted`, `lfst_form_spam_check`, `lfst_form_deliver`; the browser event `lfst:form-success`.

## Before you call a module finished

The owner has asked to skip tests for now. Do not write or run any until they ask: points 2 and 4 and the section Testing
wait until then. PHP files must parse and bundles must build. Say in your report what was never tested.

1. Only your own folders changed: `modules/<id>/`, `src/<id>-*/`, `build/<id>-*/` and `tests/site-tools/<id>.test.ts`.
   Report changes that shared files need. Other people edit other modules at the same time.
2. Tests pass on the primary versions and on the oldest supported ones. Use a site ID that starts with `t-<id>` and destroy
   it afterwards. Keep a run short. Never stop a process you did not start.
3. Both PHP checks are clean for your folder, without ignore comments that hide a real problem:

   ```sh
   T="$LOCALAPPDATA/Liteforge/tools/php84"; PHP="$T/php.exe -n -d extension_dir=$T/ext -d extension=openssl -d extension=mbstring -d memory_limit=2G"
   $PHP tools/php/vendor/bin/phpcs --standard=tools/php/phpcs.features.xml -q wp/site-tools/modules/<id>
   $PHP tools/php/vendor/phpstan/phpstan/phpstan.phar analyse -c tools/php/phpstan.neon --no-progress wp/site-tools/modules/<id>
   ```
4. `npx tsc --noEmit -p tests/site-tools` reports nothing in your test file. In `_n()` pass the number as a plain variable, not as an
   array item or property, because Theme Check misreads those. Files use LF line endings. No `base64_*`, `file_put_contents` or `fopen` unless there is no
   other way: Theme Check stops the release until each use has been reviewed, so list yours in your report.
   Every PHP function, class and custom hook, and every JavaScript function, has a description. The release fails on gaps.
5. Another module may be missing or switched off. Check with `instanceof` before you call one.
6. Anything a person deletes goes through the trash. Nothing secret is logged, returned or shown again.
7. Words on screen are for a site owner who does not write code: say what a setting does and what it can break.
8. Report briefly: what works, test results on both version sets, new hooks, limits the owner should know, shared changes.

## Testing

Toolchain is already installed. Make your own disposable site, never use someone else's:

```sh
node scripts/dev-env.ts create <your-id> primary     # WP 7.2, PHP 8.4, Kadence 3.9.5
node scripts/dev-env.ts destroy <your-id>            # when finished
```

`src/verify/env.ts` exports `getSite`, `wpOk( site, [ args ] )` (WP-CLI). `src/verify/browser.ts` exports
`launchBrowser`, `adminContext`, `openEditor`. Copy the plugin into `<site.root>/wp-content/plugins/liteforge-site-tools`
and activate it. Mail lands in `<site.dir>/mail.jsonl`; `debugIssues( site )` lists PHP notices not caused by
Kadence (must stay empty).
Outbound HTTP is blocked.

The PC is shared with other agents: use one site at a time, reuse one browser, and copy only the modules under test.

Write `tests/site-tools/<module-id>.test.ts` using `node:test`, run with
`node --test tests/site-tools/<module-id>.test.ts`. The test creates its own site (id `t-<module-id>`), destroys it
afterwards, and finishes in about a minute. Test real behaviour through HTTP and the browser, including permission
failures and hostile input, not just that functions exist.
