/** Loads Google's script after a visitor asks for it, and agrees when the site asks for consent. */
const boxes = [ ...document.querySelectorAll( '[data-lfst-translate]' ) ];
const waiting = new Set();
let loading;

/** Loads the script once for the whole page. */
function load() {
	loading ||= new Promise( ( resolve, reject ) => {
		window.lfstTranslateReady = resolve;
		const script = document.createElement( 'script' );
		script.src = 'https://translate.google.com/translate_a/element.js?cb=lfstTranslateReady';
		script.onerror = () => { loading = null; script.remove(); reject(); };
		document.head.append( script );
	} );
	return loading;
}

/** Replaces the button with Google's language list. */
async function show( box ) {
	const note = box.querySelector( '.lfst-translate-note' );
	const button = box.querySelector( '.lfst-translate-button' );
	button.disabled = true;
	note.textContent = note.dataset.loading;
	try {
		await load();
		const slot = document.createElement( 'div' );
		slot.id = `lfst-translate-${ boxes.indexOf( box ) }`;
		button.after( slot );
		new window.google.translate.TranslateElement( { pageLanguage: box.dataset.from, includedLanguages: box.dataset.lfstTranslate, autoDisplay: false }, slot.id );
		button.remove();
		note.textContent = '';
	} catch {
		button.disabled = false;
		note.textContent = note.dataset.failed;
	}
}

/** Without a consent dialog, pressing the button is the visitor's choice. */
const allowed = ( box ) => ! box.dataset.asks || !! window.lfstConsent?.has( 'functional' );

for ( const box of boxes ) {
	box.querySelector( '.lfst-translate-button' ).addEventListener( 'click', () => {
		if ( allowed( box ) ) return show( box );
		if ( ! window.lfstConsent ) return;
		// Closing the dialog without a choice leaves the box waiting, so it must not wait twice.
		if ( ! waiting.has( box ) ) {
			waiting.add( box );
			const stop = window.lfstConsent.onChange( () => {
				stop();
				waiting.delete( box );
				if ( allowed( box ) ) show( box );
			} );
		}
		window.lfstConsent.open();
	} );
}

// The visitor chose a language on an earlier page.
window.addEventListener( 'load', () => {
	if ( boxes.length && /(?:^|; )googtrans=/.test( document.cookie ) && allowed( boxes[ 0 ] ) ) show( boxes[ 0 ] );
} );
