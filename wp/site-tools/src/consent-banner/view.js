/**
 * Consent state, banner and dialog.
 *
 * window.lfstConsent:
 *   get()            { necessary, functional, analytics, marketing, decided, timestamp, version }
 *   has( category )  whether one category is allowed now
 *   onChange( cb )   cb( state, previous ) after every change; returns a function that removes the callback
 *   open()           opens the preferences dialog, or shows the cookie notice again where only that is used
 * The document event lfst:consent carries the same state in event.detail.
 */
const cfg = window.lfstConsentConfig;
// The acknowledgement gives no consent: every optional category stays off.
const NOTICE = cfg?.view === 'notice';
const OPTIONAL = [ 'functional', 'analytics', 'marketing' ];
const DAY = 86400000;
const NOTICE_KEY = 'lfst_consent_saved';
// Never removed, whatever a pattern matches: sign-in, WordPress preferences and the choice itself.
const PROTECTED = /^(wordpress_|wp-|wp_|lfst_consent$)/;

function start() {
	const asked = Object.keys( cfg.categories );
	const gpc = cfg.gpc && navigator.globalPrivacyControl === true;
	const callbacks = new Set();
	let banner, dialog, status, state;

	function stored() {
		const pair = document.cookie.split( '; ' ).find( ( c ) => c.startsWith( `${ cfg.cookie }=` ) );
		try {
			const data = JSON.parse( decodeURIComponent( pair.slice( cfg.cookie.length + 1 ) ) );
			const age = Date.now() - data.t;
			const valid = data.v === cfg.version && age > -DAY && age < cfg.days * DAY && ( NOTICE ? data.n === 1 : asked.every( ( c ) => typeof data.c[ c ] === 'boolean' ) );
			return valid ? { choice: data.c, timestamp: data.t } : null;
		} catch {
			return null;
		}
	}

	function toState( saved ) {
		const next = { necessary: true, decided: !! saved, timestamp: saved?.timestamp ?? null, version: cfg.version };
		for ( const c of OPTIONAL ) next[ c ] = ! NOTICE && asked.includes( c ) && !! saved?.choice[ c ] && ! ( gpc && c === 'marketing' );
		// The signal already answers the only question there is.
		if ( ! NOTICE && gpc && asked.every( ( c ) => c === 'marketing' ) ) next.decided = true;
		return next;
	}

	function removeCookies() {
		const denied = asked.filter( ( c ) => ! state[ c ] ).flatMap( ( c ) => cfg.categories[ c ] );
		// A cookie also used by an allowed service stays.
		const kept = asked.filter( ( c ) => state[ c ] ).flatMap( ( c ) => cfg.categories[ c ] );
		const matches = ( name, list ) => list.some( ( p ) => ( p.endsWith( '*' ) ? name.startsWith( p.slice( 0, -1 ) ) : name === p ) );
		const names = document.cookie.split( '; ' ).map( ( c ) => c.split( '=' )[ 0 ] ).filter( ( n ) => n && ! PROTECTED.test( n ) && matches( n, denied ) && ! matches( n, kept ) );
		if ( ! names.length ) return;
		const labels = location.hostname.split( '.' );
		const domains = [ '', ...labels.map( ( _, i ) => `; domain=${ labels.slice( i ).join( '.' ) }` ) ];
		const parts = location.pathname.split( '/' ).filter( Boolean );
		const paths = new Set( [ '/' ] );
		parts.forEach( ( _, i ) => { const p = `/${ parts.slice( 0, i + 1 ).join( '/' ) }`; paths.add( p ).add( `${ p }/` ); } );
		for ( const n of names ) for ( const d of domains ) for ( const p of paths ) document.cookie = `${ n }=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=${ p }${ d }`;
	}

	/** Runs <script type="text/plain" data-lfst-consent="category"> once allowed, in document order. */
	let queue = Promise.resolve();
	function runGated() {
		for ( const gated of document.querySelectorAll( 'script[type="text/plain"][data-lfst-consent]' ) ) {
			const needs = gated.dataset.lfstConsent.split( /[\s,]+/ ).filter( Boolean );
			const unknown = ! NOTICE && needs.find( ( c ) => c !== 'necessary' && ! asked.includes( c ) );
			if ( unknown && ! gated.dataset.lfstWarned ) {
				gated.dataset.lfstWarned = '1';
				console.warn( `Consent: a script needs the category "${ unknown }", but no service is listed in it, so it will not run.` );
			}
			if ( ! needs.length || ! needs.every( has ) || gated.dataset.lfstQueued ) continue;
			gated.dataset.lfstQueued = '1';
			queue = queue.then( () => new Promise( ( done ) => {
				if ( ! needs.every( has ) || ! gated.isConnected ) {
					delete gated.dataset.lfstQueued;
					return done();
				}
				const script = document.createElement( 'script' );
				for ( const { name, value } of gated.attributes ) if ( name !== 'type' && ! name.startsWith( 'data-lfst-' ) ) script.setAttribute( name, value );
				if ( gated.dataset.lfstType ) script.type = gated.dataset.lfstType;
				if ( gated.nonce ) script.nonce = gated.nonce;
				script.text = gated.text;
				const wait = script.src && ! gated.hasAttribute( 'async' );
				if ( wait ) script.onload = script.onerror = done;
				gated.replaceWith( script );
				if ( ! wait ) done();
			} ) );
		}
	}

	const get = () => ( { ...state } );
	const has = ( category ) => state[ category ] === true;

	function apply( next ) {
		const previous = state;
		state = next;
		const withdrawn = OPTIONAL.some( ( c ) => previous[ c ] && ! state[ c ] );
		if ( previous.decided !== state.decided || OPTIONAL.some( ( c ) => previous[ c ] !== state[ c ] ) ) {
			for ( const cb of callbacks ) {
				try { cb( get(), { ...previous } ); } catch ( e ) { console.error( e ); }
			}
			document.dispatchEvent( new CustomEvent( 'lfst:consent', { detail: get() } ) );
		}
		// After the callbacks, because a running script may write its cookie again while it is being told to stop.
		removeCookies();
		if ( withdrawn && cfg.reload ) location.reload();
		else runGated();
		return withdrawn && cfg.reload;
	}

	function store( data ) {
		const secure = location.protocol === 'https:' ? '; secure' : '';
		document.cookie = `${ cfg.cookie }=${ encodeURIComponent( JSON.stringify( { v: cfg.version, ...data } ) ) }; max-age=${ cfg.days * 86400 }; path=${ cfg.path }; samesite=lax${ secure }`;
	}

	function dismiss() {
		const t = Date.now();
		store( { t, c: {}, n: 1 } );
		hideBanner();
		apply( toState( { choice: {}, timestamp: t } ) );
	}

	function save( choice ) {
		const c = {};
		for ( const name of asked ) c[ name ] = !! choice[ name ] && ! ( gpc && name === 'marketing' );
		const t = Date.now();
		store( { t, c } );
		hideBanner();
		if ( dialog?.open ) dialog.close();
		if ( apply( toState( { choice: c, timestamp: t } ) ) ) {
			try { sessionStorage.setItem( NOTICE_KEY, '1' ); } catch {}
		} else announce();
	}

	function announce() {
		status.textContent = '';
		setTimeout( () => { status.textContent = cfg.saved; }, 100 );
	}

	function build() {
		if ( banner ) return;
		const copy = document.getElementById( 'lfst-consent-template' ).content.cloneNode( true );
		banner = copy.querySelector( '.lfst-consent-banner' );
		dialog = copy.querySelector( 'dialog' );
		if ( dialog ) document.body.append( dialog );
		const act = ( e ) => {
			const action = e.target.closest( '[data-lfst-consent-action]' )?.dataset.lfstConsentAction;
			if ( action === 'accept' || action === 'reject' ) save( Object.fromEntries( asked.map( ( c ) => [ c, action === 'accept' ] ) ) );
			else if ( action === 'save' ) save( Object.fromEntries( asked.map( ( c ) => [ c, dialog.querySelector( `input[value="${ c }"]` ).checked ] ) ) );
			else if ( action === 'customize' ) open();
			else if ( action === 'dismiss' ) dismiss();
			else if ( action === 'close' || ( dialog && e.target === dialog ) ) dialog.close();
		};
		banner.addEventListener( 'click', act );
		dialog?.addEventListener( 'click', act );
		// Escape puts the question off for this page. It is not an answer, so nothing optional runs.
		banner.addEventListener( 'keydown', ( e ) => { if ( e.key === 'Escape' ) hideBanner(); } );
	}

	/** Keeps keyboard focus from landing on something the fixed banner covers. */
	function reserve() {
		document.documentElement.style.scrollPaddingBottom = banner?.isConnected ? `${ banner.offsetHeight + 16 }px` : '';
	}

	function showBanner() {
		build();
		// First in the document, so it is the first thing reached by keyboard. It is fixed and moves nothing.
		document.body.prepend( banner );
		reserve();
	}

	function hideBanner() {
		if ( ! banner?.isConnected ) return;
		const focused = banner.contains( document.activeElement ) || !! dialog?.contains( document.activeElement );
		banner.remove();
		reserve();
		if ( ! focused ) return;
		// Focus would otherwise be lost with the button. The start of the page is where the banner was.
		document.body.tabIndex = -1;
		document.body.focus( { preventScroll: true } );
		document.body.addEventListener( 'blur', () => document.body.removeAttribute( 'tabindex' ), { once: true } );
	}

	function open() {
		if ( NOTICE ) return showBanner();
		build();
		if ( dialog.open ) return;
		for ( const c of asked ) {
			const input = dialog.querySelector( `input[value="${ c }"]` );
			input.checked = state[ c ];
			if ( c === 'marketing' && gpc ) {
				input.disabled = true;
				dialog.querySelector( '[data-lfst-consent-gpc]' ).hidden = false;
			}
		}
		dialog.showModal();
	}

	state = toState( stored() );
	window.lfstConsent = Object.freeze( {
		get,
		has,
		open,
		onChange( cb ) {
			callbacks.add( cb );
			return () => callbacks.delete( cb );
		},
	} );

	status = document.createElement( 'div' );
	status.className = 'lfst-consent-sr';
	status.setAttribute( 'role', 'status' );
	document.body.append( status );

	document.addEventListener( 'click', ( e ) => {
		const opener = e.target.closest?.( '[data-lfst-consent-open], a[href="#lfst-consent"]' );
		if ( ! opener ) return;
		e.preventDefault();
		open();
	} );
	addEventListener( 'resize', reserve );

	// A choice made in another tab, or before returning with the Back button, applies here too.
	const sync = () => {
		const saved = stored();
		if ( ! saved || saved.timestamp === state.timestamp ) return;
		hideBanner();
		apply( toState( saved ) );
	};
	document.addEventListener( 'visibilitychange', () => document.visibilityState === 'visible' && sync() );
	addEventListener( 'pageshow', ( e ) => e.persisted && sync() );

	if ( state.decided || NOTICE ) removeCookies();
	if ( ! state.decided ) showBanner();
	runGated();
	try {
		if ( sessionStorage.getItem( NOTICE_KEY ) ) {
			sessionStorage.removeItem( NOTICE_KEY );
			announce();
		}
	} catch {}
}

if ( cfg && ! window.lfstConsent ) start();
