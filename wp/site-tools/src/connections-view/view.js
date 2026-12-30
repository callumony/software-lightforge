/** Starts each tag once the visitor allows its category, and sends conversion events that carry no personal data. */
const cfg = window.lfstConnections;
const consent = window.lfstConsent;

function start() {
	const running = new Set();
	const flag = ( on ) => ( on ? 'granted' : 'denied' );

	function addScript( src, attributes = {} ) {
		const script = document.createElement( 'script' );
		script.async = true;
		script.src = src;
		Object.assign( script, attributes );
		document.head.append( script );
	}

	/** Creates the function that queues calls until the script of the platform takes over. */
	function queue( name, push ) {
		window[ name ] = window[ name ] || push;
	}

	let hasGoogle = false;
	const google = ( id ) => {
		// Consent defaults were printed in the head. The update was queued before this runs.
		if ( ! hasGoogle ) {
			hasGoogle = true;
			addScript( `https://www.googletagmanager.com/gtag/js?id=${ id }` );
			window.gtag( 'js', new Date() );
		}
		window.gtag( 'config', id );
	};

	/** How to load a tag, send a conversion and, where the platform supports it, react to a changed choice. */
	const platforms = {
		ga4: {
			load: google,
			send: ( target, id ) => window.gtag( 'event', target, { send_to: id } ),
		},
		google_ads: {
			load: google,
			send: ( target, id ) => window.gtag( 'event', 'conversion', { send_to: `${ id }/${ target }` } ),
		},
		meta: {
			load( id ) {
				if ( ! window.fbq ) {
					const fbq = function() { fbq.callMethod ? fbq.callMethod( ...arguments ) : fbq.queue.push( arguments ); };
					Object.assign( fbq, { push: fbq, loaded: true, version: '2.0', queue: [] } );
					window.fbq = window._fbq = fbq;
					addScript( 'https://connect.facebook.net/en_US/fbevents.js' );
				}
				// Otherwise button labels, page metadata and form field names are sent too.
				window.fbq( 'set', 'autoConfig', false, id );
				window.fbq( 'init', id );
				window.fbq( 'trackSingle', id, 'PageView' );
			},
			send: ( target, id ) => window.fbq( 'trackSingle', id, target ),
			change: ( on ) => window.fbq( 'consent', on ? 'grant' : 'revoke' ),
		},
		microsoft_ads: {
			load( id ) {
				window.uetq = window.uetq || [];
				window.uetq.push( 'consent', 'default', { ad_storage: 'denied' } );
				window.uetq.push( 'consent', 'update', { ad_storage: 'granted' } );
				addScript( 'https://bat.bing.com/bat.js', {
					onload() {
						const tag = new window.UET( { ti: id, enableAutoSpaTracking: true, q: window.uetq } );
						window.uetq = tag;
						tag.push( 'pageLoad' );
					},
				} );
			},
			send: ( target ) => window.uetq.push( 'event', target, {} ),
			change: ( on ) => window.uetq.push( 'consent', 'update', { ad_storage: flag( on ) } ),
		},
		clarity: {
			load( id ) {
				queue( 'clarity', function() { ( window.clarity.q = window.clarity.q || [] ).push( arguments ); } );
				this.signal();
				addScript( `https://www.clarity.ms/tag/${ id }` );
			},
			signal: () => window.clarity( 'consentv2', { ad_Storage: flag( consent.has( 'marketing' ) ), analytics_Storage: flag( consent.has( 'analytics' ) ) } ),
			send: ( target ) => window.clarity( 'event', target ),
			change() { this.signal(); },
		},
		linkedin: {
			load( id ) {
				window._linkedin_partner_id = id;
				( window._linkedin_data_partner_ids = window._linkedin_data_partner_ids || [] ).push( id );
				queue( 'lintrk', ( a, b ) => window.lintrk.q.push( [ a, b ] ) );
				window.lintrk.q = window.lintrk.q || [];
				addScript( 'https://snap.licdn.com/li.lms-analytics/insight.min.js' );
			},
			send: ( target ) => window.lintrk( 'track', { conversion_id: Number( target ) } ),
		},
		tiktok: {
			load( id ) {
				if ( ! window.ttq ) {
					window.TiktokAnalyticsObject = 'ttq';
					const ttq = window.ttq = [];
					ttq.methods = [ 'page', 'track', 'identify', 'instances', 'debug', 'on', 'off', 'once', 'ready', 'alias', 'group', 'enableCookie', 'disableCookie', 'holdConsent', 'revokeConsent', 'grantConsent' ];
					ttq.setAndDefer = ( target, method ) => { target[ method ] = ( ...args ) => target.push( [ method, ...args ] ); };
					ttq.methods.forEach( ( method ) => ttq.setAndDefer( ttq, method ) );
					ttq.instance = ( key ) => {
						const one = ttq._i[ key ] || [];
						ttq.methods.forEach( ( method ) => ttq.setAndDefer( one, method ) );
						return one;
					};
					ttq._i = {};
					ttq._t = {};
					ttq._o = {};
				}
				const src = 'https://analytics.tiktok.com/i18n/pixel/events.js';
				if ( window.ttq._i ) {
					window.ttq._i[ id ] = [];
					window.ttq._i[ id ]._u = src;
					window.ttq._t[ id ] = Date.now();
					window.ttq._o[ id ] = {};
				}
				addScript( `${ src }?sdkid=${ id }&lib=ttq` );
				window.ttq.page();
			},
			send: ( target ) => window.ttq.track( target ),
			change: ( on ) => ( on ? window.ttq.grantConsent() : window.ttq.revokeConsent() ),
		},
		pinterest: {
			load( id ) {
				if ( ! window.pintrk ) {
					window.pintrk = function() { window.pintrk.queue.push( Array.prototype.slice.call( arguments ) ); };
					Object.assign( window.pintrk, { queue: [], version: '3.0' } );
					addScript( 'https://s.pinimg.com/ct/core.js' );
				}
				window.pintrk( 'load', id );
				window.pintrk( 'page' );
			},
			send: ( target ) => window.pintrk( 'track', target ),
		},
		x: {
			load( id ) {
				if ( ! window.twq ) {
					const twq = window.twq = function() { twq.exe ? twq.exe( ...arguments ) : twq.queue.push( arguments ); };
					Object.assign( twq, { version: '1.1', queue: [] } );
					addScript( 'https://static.ads-twitter.com/uwt.js' );
				}
				window.twq( 'config', id );
			},
			send: ( target ) => window.twq( 'event', target, {} ),
		},
		hubspot_tracking: {
			load( id ) {
				const [ , region = '', hub ] = id.match( /^(?:([a-z]{2}\d)-)?(\d+)$/ );
				window._hsq = window._hsq || [];
				addScript( `https://js${ region && `-${ region }` }.hs-scripts.com/${ hub }.js`, { id: 'hs-script-loader' } );
			},
			send: ( target ) => window._hsq.push( [ 'trackCustomBehavioralEvent', { name: target } ] ),
		},
	};

	function signal( state ) {
		if ( ! cfg.signals || ! window.gtag ) return;
		window.gtag( 'consent', 'update', {
			analytics_storage: flag( state.analytics ),
			ad_storage: flag( state.marketing ),
			ad_user_data: flag( state.marketing ),
			ad_personalization: flag( state.marketing ),
			functionality_storage: flag( state.functional ),
			personalization_storage: flag( state.functional ),
			security_storage: 'granted',
		} );
	}

	/** Whether other code on the page already loads the same tag. */
	function isElsewhere( name, id ) {
		// After our own Google script has started, Google may list linked accounts itself.
		if ( platforms[ name ].load === google && hasGoogle ) return false;
		const account = new RegExp( `(^|\\W)${ id.replace( /^[a-z]{2}\d-/, '' ) }(\\W|$)` );
		return !! window.google_tag_manager?.[ id ] || [ ...document.scripts ].some( ( s ) => s.src && new URL( s.src ).host !== location.host && account.test( s.src ) );
	}

	function load() {
		for ( const [ name, [ id, category ] ] of Object.entries( cfg.tags ) ) {
			if ( running.has( name ) || ! consent.has( category ) ) continue;
			if ( isElsewhere( name, id ) ) {
				console.warn( `Connections: ${ name } was not loaded because something else on this page already loads it.` );
				delete cfg.tags[ name ];
				continue;
			}
			running.add( name );
			platforms[ name ].load( id );
		}
	}

	const sent = new Map();
	/** Sends every event set up for a trigger. Only the fixed target from the settings leaves the page. */
	function convert( trigger, matches ) {
		cfg.events.forEach( ( event, index ) => {
			const [ id, category ] = cfg.tags[ event.platform ] || [];
			if ( event.trigger !== trigger || ! id || ! running.has( event.platform ) || ! consent.has( category ) || ! matches( event.match ) ) return;
			// A double click is one action.
			if ( Date.now() - ( sent.get( index ) || 0 ) < 1000 ) return;
			sent.set( index, Date.now() );
			platforms[ event.platform ].send( event.target, id );
		} );
	}

	const FILES = /\.(pdf|docx?|xlsx?|pptx?|odt|ods|odp|csv|txt|rtf|epub|zip|rar|7z|tar|gz|dmg|exe|msi|apk|mp3|wav|mp4|mov|webm|ics)$/i;
	const always = () => true;

	function onClick( e ) {
		if ( ( e.type === 'auxclick' && e.button !== 1 ) || ! e.target.closest ) return;
		const link = e.target.closest( 'a[href]' );
		if ( link?.protocol === 'tel:' ) convert( 'phone', always );
		if ( link?.protocol === 'mailto:' ) convert( 'email', always );
		if ( link && /^https?:$/.test( link.protocol ) && FILES.test( link.pathname ) ) convert( 'download', always );
		convert( 'class', ( name ) => !! e.target.closest( `.${ CSS.escape( name ) }` ) );
	}
	document.addEventListener( 'click', onClick, true );
	document.addEventListener( 'auxclick', onClick, true );
	document.addEventListener( 'lfst:form-success', ( e ) => {
		const form = String( e.detail?.formId ?? '' );
		convert( 'form', ( id ) => ! id || id === form );
	} );

	consent.onChange( ( state, previous ) => {
		signal( state );
		for ( const name of running ) {
			const category = cfg.tags[ name ][ 1 ];
			if ( name === 'clarity' || state[ category ] !== previous[ category ] ) platforms[ name ].change?.( state[ category ] );
		}
		load();
	} );

	const state = consent.get();
	if ( state.decided ) signal( state );
	load();
}

if ( cfg && consent ) start();
