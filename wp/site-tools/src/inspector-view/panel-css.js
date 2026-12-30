/** Styles of the overlay. They live in a shadow root, so they do not reach the page and the page does not reach them. */
export default `
/* Without !important, a page rule for div would win over these. */
:host { all: initial !important; position: fixed !important; inset: 0 !important; z-index: 2147483647 !important; pointer-events: none !important; }
* { box-sizing: border-box; }
[hidden] { display: none !important; }
.box { position: fixed; top: 0; left: 0; outline: 2px solid #0b57d0; box-shadow: 0 0 0 4px #fff9; }
.box.is-pinned { outline-width: 3px; }
.shield { position: fixed; pointer-events: auto; }
.tag { position: fixed; top: 0; left: 0; max-width: 60vw; padding: 2px 8px; overflow: hidden; background: #0b57d0; color: #fff; font: 600 12px/1.6 system-ui, sans-serif; text-overflow: ellipsis; white-space: nowrap; }
.panel { position: fixed; bottom: 16px; right: 16px; width: min( 420px, calc( 100vw - 32px ) ); max-height: calc( 100vh - 80px ); padding: 16px; overflow: auto; overscroll-behavior: contain; pointer-events: auto; border: 1px solid #757575; border-radius: 8px; background: #fff; color: #1e1e1e; box-shadow: 0 6px 24px #0004; font: 400 14px/1.5 system-ui, sans-serif; overflow-wrap: anywhere; }
.panel.is-left { right: auto; left: 16px; }
h2 { margin: 0; font-size: 17px; line-height: 1.3; }
h3 { margin: 16px 0 4px; font-size: 13px; }
p, ol, ul, dl, dd { margin: 0; padding: 0; }
p + p { margin-block-start: 4px; }
ol, ul { list-style: none; }
li { margin-block-start: 4px; }
.chain li { padding-inline-start: calc( var( --depth ) * 10px ); }
.note { color: #555; font-size: 13px; }
code { font: 12px/1.5 ui-monospace, Consolas, monospace; }
a { color: #0b57d0; }
button { padding: 4px 10px; border: 1px solid #757575; border-radius: 4px; background: #fff; color: #1e1e1e; font: inherit; font-size: 13px; cursor: pointer; }
button:hover { background: #f0f0f0; }
button.link { padding: 0; border: 0; background: none; color: #0b57d0; font-size: inherit; text-align: start; text-decoration: underline; }
a:focus-visible, button:focus-visible, summary:focus-visible, h2:focus-visible, textarea:focus-visible { outline: 2px solid #0b57d0; outline-offset: 2px; }
.row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-block-start: 12px; }
.edits a { display: inline-block; padding: 6px 12px; border-radius: 4px; background: #0b57d0; color: #fff; text-decoration: none; }
details { margin-block-start: 12px; border-block-start: 1px solid #ddd; padding-block-start: 8px; }
summary { font-weight: 600; font-size: 13px; cursor: pointer; }
dt { margin-block-start: 8px; font-weight: 600; font-size: 13px; }
.swatch { display: inline-block; width: 12px; height: 12px; margin-inline-end: 4px; border: 1px solid #757575; vertical-align: -1px; }
textarea { width: 100%; height: 120px; margin-block-start: 8px; font: 12px/1.5 ui-monospace, Consolas, monospace; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset( 50% ); }
@media ( forced-colors: active ) { .box { outline-color: Highlight; } .edits a { border: 1px solid; } }
`;
