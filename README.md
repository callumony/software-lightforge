# Liteforge

Turns a static website into a WordPress block theme that its owner can edit. Everything runs on your own computer: no
account and no cloud service.

## Start

Needs Windows 10 or 11 and [Node.js 24](https://nodejs.org) or newer.

```sh
npm ci
npm run setup     # downloads the pinned tools once, about 5 minutes; includes 6 MB of fonts
npm start         # opens Liteforge in the browser
npm run stop
```

`npm run health` shows what is installed and what is missing. Editing works without the test tools. Making a theme does
not, because each theme is tested in a real WordPress first.

## What goes in and what comes out

| In | Out |
|---|---|
| Pasted HTML, HTML files, a folder or a ZIP | A WordPress theme ZIP, once every check passes |
| Pictures of a page design | Responsive pages with the closest free fonts, measured styles and a palette from the picture, which then go through the same steps |
| Any of these | A Shopify theme ZIP, or a kit ZIP for Squarespace or Wix, which do not accept uploaded themes |

The theme carries its own tools under **Theme settings** in WordPress: search, forms, consent, backups, security, media
folders, redirects, updates and more. None of them need Liteforge or another plugin.

Pictures that a website loads from other sites are downloaded only when you approve it in Inspect, or switch on automatic
downloading for the project. Use only pictures you have the right to use. Every picture is saved as a small WebP file.

## Without the browser

```sh
node scripts/release.ts <website folder> "Theme name"    # runs every check and writes releases/<name>/
npm run export -- shopify <website folder> "Name"        # or squarespace, wix
npm run draft -- <output folder> <picture...>            # pictures to HTML
```

Add `--download-pictures` to the first two to copy pictures from other sites. For a release, `--version`, `--updates` and
`--notes` set the version, the update address and what is new.

## More

- [How it is built](docs/ARCHITECTURE.md)
- [Looking after it](docs/MAINTAINER.md)
- [Requirements and their state](docs/ACCEPTANCE.md)
- [What is finished and what is not](STATUS.md)
- [Building a site feature](wp/site-tools/ARCHITECTURE.md)
