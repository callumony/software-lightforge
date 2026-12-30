/**
 * Measures one visit and sends three figures to this site when the visitor leaves the page. Sets no cookie, stores
 * nothing in the browser and sends no cookies along.
 */
( () => {
	const config = window.lfstVisits;
	const types = window.PerformanceObserver?.supportedEntryTypes || [];
	if ( ! config || ! types.length || document.visibilityState !== 'visible' || Math.random() * 100 >= config.sample ) return;

	const started = performance.getEntriesByType( 'navigation' )[ 0 ]?.activationStart || 0;
	const observers = [];
	const slow = new Map();
	let lcp = null;
	let cls = types.includes( 'layout-shift' ) ? 0 : null;
	let burst = 0;
	let first = 0;
	let last = 0;
	let sent = false;

	/** Listens to one kind of entry, including those that happened before this script ran. */
	const watch = ( type, handle, options = {} ) => {
		if ( ! types.includes( type ) ) return;
		const read = ( list ) => list.forEach( handle );
		const observer = new PerformanceObserver( ( list ) => read( list.getEntries() ) );
		observer.observe( { type, buffered: true, ...options } );
		observers.push( () => {
			read( observer.takeRecords() );
			observer.disconnect();
		} );
	};

	watch( 'largest-contentful-paint', ( e ) => { lcp = Math.max( 0, e.startTime - started ); } );
	// CLS is the worst burst of jumps: gaps under one second, five seconds in all.
	watch( 'layout-shift', ( e ) => {
		if ( e.hadRecentInput ) return;
		if ( e.startTime - last > 1000 || e.startTime - first > 5000 ) {
			burst = 0;
			first = e.startTime;
		}
		last = e.startTime;
		burst += e.value;
		cls = Math.max( cls, burst );
	} );
	watch( 'event', ( e ) => {
		if ( e.interactionId ) slow.set( e.interactionId, Math.max( slow.get( e.interactionId ) || 0, e.duration ) );
	}, { durationThreshold: 40 } );
	watch( 'first-input', ( e ) => {
		if ( e.interactionId ) slow.set( e.interactionId, Math.max( slow.get( e.interactionId ) || 0, e.duration ) );
	} );

	/** Slowest reaction. One slow reaction is ignored for every 50 clicks or key presses, as in the definition of INP. */
	const inp = () => {
		const list = [ ...slow.values() ].sort( ( a, b ) => b - a );
		return list[ Math.min( list.length - 1, Math.floor( ( performance.interactionCount || list.length ) / 50 ) ) ];
	};

	/** Sends the figures once, when the page is hidden or left. */
	const send = () => {
		if ( sent ) return;
		sent = true;
		observers.forEach( ( finish ) => finish() );
		const body = { page: config.page, device: window.innerWidth < 768 ? 'phone' : 'desktop' };
		const reaction = inp();
		if ( lcp !== null && lcp <= 60000 ) body.lcp = Math.round( lcp );
		if ( cls !== null ) body.cls = Math.min( 10, Math.round( cls * 10000 ) / 10000 );
		if ( reaction !== undefined ) body.inp = Math.min( 60000, Math.round( reaction ) );
		if ( Object.keys( body ).length < 3 ) return;
		fetch( config.url, { method: 'POST', keepalive: true, credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( body ) } ).catch( () => {} );
	};
	document.addEventListener( 'visibilitychange', () => document.visibilityState === 'hidden' && send() );
	window.addEventListener( 'pagehide', send );
} )();
