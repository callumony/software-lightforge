/** Display options of a visitor. Runs in the head, so that saved choices apply before the page is drawn. */
const KEY = 'lfst-display';
const NAMES = [ 'text', 'lines', 'contrast', 'underline', 'focus', 'still', 'images' ];
const root = document.documentElement;
let choices = {};

/** Reads the saved choices. Storage can be blocked, and its content can be changed by anyone at this browser. */
function read() {
	try {
		choices = JSON.parse( localStorage.getItem( KEY ) ) || {};
	} catch {
		choices = {};
	}
}

/** Stops a video that started by itself. A visitor who starts it again can watch it. */
function hold( video ) {
	if ( choices.still && video.autoplay ) {
		video.autoplay = false;
		video.pause();
	}
}

/** Puts the choices on the page and into the panel. The style sheet does the rest. */
function apply() {
	for ( const name of NAMES ) {
		const value = String( choices[ name ] || '' );
		const valid = ( name === 'text' ? /^[123]$/ : /^1$/ ).test( value );
		if ( valid ) root.setAttribute( `data-lfst-${ name }`, value );
		else root.removeAttribute( `data-lfst-${ name }` );
		const field = document.querySelector( `[data-lfst-display="${ name }"]` );
		if ( field?.type === 'checkbox' ) field.checked = valid;
		else if ( field ) field.value = valid ? value : '';
	}
	document.querySelectorAll( 'video[autoplay]' ).forEach( hold );
}

/** Saves the choices in this browser and shows them. */
function save( next ) {
	choices = next;
	try {
		if ( Object.keys( next ).length ) localStorage.setItem( KEY, JSON.stringify( next ) );
		else localStorage.removeItem( KEY );
	} catch {
		// Storage is blocked. The choices still apply until the page is left.
	}
	apply();
}

root.setAttribute( 'data-lfst-display-ready', '' );
read();
apply();
document.addEventListener( 'DOMContentLoaded', apply );
document.addEventListener( 'play', ( { target } ) => hold( target ), true );
document.addEventListener( 'change', ( { target } ) => {
	const name = target.dataset?.lfstDisplay;
	if ( ! name ) return;
	const { [ name ]: _old, ...next } = choices;
	const value = target.type === 'checkbox' && ! target.checked ? '' : target.value;
	save( value ? { ...next, [ name ]: value } : next );
} );
document.addEventListener( 'click', ( { target } ) => target.closest?.( '[data-lfst-display-reset]' ) && save( {} ) );
window.addEventListener( 'storage', ( event ) => {
	if ( event.key && event.key !== KEY ) return;
	read();
	apply();
} );
