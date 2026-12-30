# Make your own block

1. Copy this folder to `blocks/my-block` in the child theme, or in the theme when there is no child theme. Installing a
   new version of the theme replaces the theme's folder, so a child theme is safer.
2. In `block.json`, change `name` (such as `my-site/my-block`), `title`, `description` and `textdomain`.
3. Use the same name in `index.js`, and change the class names in `style.css` and `view.js`: `my-site/my-block` becomes
   `.wp-block-my-site-my-block`.
4. Open Theme settings, Your own blocks. The block is listed there, with the reason if it cannot be loaded.

| File | Job |
|---|---|
| `block.json` | Name, settings and the files that belong to the block |
| `index.js`, `index.asset.php` | The block in the editor, and the scripts it needs |
| `render.php` | The HTML on the site |
| `style.css` | Styles on the site and in the editor |
| `view.js`, `view.asset.php` | Behaviour for visitors. Remove both and the `viewScript` line when there is none |

A folder whose name starts with `_` is skipped.
