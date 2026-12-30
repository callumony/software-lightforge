/** Discourages copying images and text with the mouse. Loaded only while the owner has switched it on. */
const cfg = window.lfstSecurity || {};
const FIELDS = 'input, textarea, select, [contenteditable]:not([contenteditable="false"])';
const PICTURES = 'img, picture, svg, video, canvas';
let fromKeyboard = false;
let touch = false;

/** Whether the event started inside something that matches a selector, also inside a shadow tree. */
function startsIn( event, selector ) {
	return event.composedPath().some( ( node ) => node instanceof Element && node.matches( selector ) );
}

/** Notes how the next menu is opened, because browsers do not say so in the event itself. */
function watchInput() {
	document.addEventListener( 'keydown', ( e ) => {
		fromKeyboard = e.key === 'ContextMenu' || ( e.key === 'F10' && e.shiftKey );
	}, true );
	document.addEventListener( 'pointerdown', ( e ) => {
		fromKeyboard = false;
		touch = e.pointerType === 'touch';
	}, true );
}

if ( cfg.menu ) {
	watchInput();
	document.addEventListener( 'contextmenu', ( e ) => {
		// Fields need spelling help and paste. A long press on text starts a selection on phones.
		if ( fromKeyboard || startsIn( e, FIELDS ) || ( touch && ! startsIn( e, PICTURES ) ) ) return;
		e.preventDefault();
	} );
}
if ( cfg.drag ) {
	document.addEventListener( 'dragstart', ( e ) => {
		if ( e.target instanceof Element && e.target.matches( 'img:not([draggable="true"])' ) ) e.preventDefault();
	} );
}
