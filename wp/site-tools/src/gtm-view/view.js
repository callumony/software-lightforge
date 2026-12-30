/** Loads the container once consent allows it, keeps consent mode up to date and sends events without personal data. */
const cfg = window.lfstGtm;
const consent = window.lfstConsent;

function start() {
	const wanted = new Set( cfg.events );
	const push = ( data ) => window.dataLayer.push( data );
	const flag = ( on ) => ( on ? 'granted' : 'denied' );
	const update = ( s ) => window.gtag( 'consent', 'update', {
		analytics_storage: flag( s.analytics ),
		ad_storage: flag( s.marketing ),
		ad_user_data: flag( s.marketing ),
		ad_personalization: flag( s.marketing ),
		functionality_storage: flag( s.functional ),
		personalization_storage: flag( s.functional ),
		security_storage: 'granted',
	} );
	const allowed = () => cfg.before || cfg.categories.some( consent.has );
	let loaded = false;

	function load() {
		if ( loaded || ! allowed() ) return;
		if ( ! cfg.allowDuplicate && ( window.google_tag_manager || document.querySelector( 'script[src*="googletagmanager.com/"], script[src*="/gtm.js?"]' ) ) ) {
			console.warn( 'Google Tag Manager was not loaded: another Google tag is already on this page. See the Google Tag Manager settings.' );
			return;
		}
		loaded = true;
		push( { 'gtm.start': Date.now(), event: 'gtm.js' } );
		const script = document.createElement( 'script' );
		script.async = true;
		script.src = `https://www.googletagmanager.com/gtm.js?${ cfg.query }`;
		document.head.append( script );
	}

	/** Events are dropped, not queued, while not allowed: a container loaded later would replay the queue. */
	function send( kind, event, data ) {
		if ( loaded && allowed() && wanted.has( kind ) ) push( { event, ...data } );
	}

	// Removes anything that looks like an email address or phone number. A few harmless numbers go too.
	const redact = ( text ) => {
		let plain = String( text );
		try { plain = decodeURIComponent( plain ); } catch {}
		return plain
			.replace( /[^\s/@<>"']+@[^\s/@<>"']+/g, '[removed]' )
			.replace( /\+?\(?\d[\d\s().\-–]{5,}\d/g, ( m ) => ( m.replace( /\D/g, '' ).length > 6 ? '[removed]' : m ) )
			.replace( /\s+/g, ' ' ).trim().slice( 0, 100 );
	};
	// Address without user name, query string or fragment. Other schemes keep only their name.
	const address = ( link ) => ( /^https?:$/.test( link.protocol ) ? link.protocol + '//' + link.host + redact( link.pathname ) : link.protocol );

	const FILES = /\.(pdf|docx?|xlsx?|pptx?|odt|ods|odp|csv|txt|rtf|epub|zip|rar|7z|tar|gz|dmg|exe|msi|apk|mp3|wav|mp4|mov|webm|ics)$/i;
	const BUTTONS = '.wp-block-button__link, .wp-element-button, .kb-button, .kt-button, [data-lfst-cta]';

	function onClick( e ) {
		if ( e.type === 'auxclick' && e.button !== 1 ) return;
		const target = e.target.closest?.( `a[href], ${ BUTTONS }` );
		if ( ! target ) return;
		const link = target.closest( 'a[href]' );
		const web = link && /^https?:$/.test( link.protocol );
		// Submit buttons are covered by the form event.
		if ( target.matches( BUTTONS ) && ! ( target.type === 'submit' && target.form ) ) {
			send( 'cta_click', 'lfst_cta_click', { cta_text: redact( target.dataset.lfstCta || target.textContent ), link_url: link ? address( link ) : '' } );
		}
		if ( ! web ) return;
		const file = link.pathname.match( FILES );
		if ( file ) send( 'file_download', 'lfst_file_download', { file_name: redact( link.pathname.split( '/' ).pop() ), file_extension: file[ 1 ].toLowerCase(), link_url: address( link ) } );
		if ( link.host !== location.host ) send( 'outbound_link', 'lfst_outbound_click', { link_domain: link.hostname, link_url: address( link ) } );
	}
	document.addEventListener( 'click', onClick, true );
	document.addEventListener( 'auxclick', onClick, true );

	document.addEventListener( 'lfst:form-success', ( e ) => {
		const id = String( e.detail?.formId ?? e.detail?.form_id ?? e.detail?.id ?? '' );
		send( 'form_success', 'lfst_form_success', { form_id: /^[\w-]{1,64}$/.test( id ) && redact( id ) === id ? id : '' } );
	} );

	consent.onChange( ( state ) => {
		update( state );
		load();
		const { functional, analytics, marketing } = state;
		// Sent even on withdrawal, so tags already running can react. It says nothing about the visitor.
		if ( loaded && wanted.has( 'consent_change' ) ) push( { event: 'lfst_consent_change', consent_functional: functional, consent_analytics: analytics, consent_marketing: marketing } );
	} );

	const state = consent.get();
	if ( state.decided ) update( state );
	load();
}

if ( cfg && consent && window.gtag ) start();
