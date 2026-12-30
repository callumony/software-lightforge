import { __ } from '@wordpress/i18n';

export const SIZES = { phone: [ 390, 844 ], desktop: [ 1366, 900 ] };
const LOAD_LIMIT = 60000;

const pause = ( time ) => new Promise( ( done ) => { setTimeout( done, time ); } );

/** Error with a sentence for the site owner. */
class Trouble extends Error {}

/** Stops a check when the person cancelled it or looked away, because browsers slow hidden pages down. */
function guard( signal, win ) {
	if ( signal.aborted ) throw new Trouble( __( 'The check was stopped.', 'liteforge-site-tools' ) );
	if ( win.closed ) throw new Trouble( __( 'The window with the page was closed before the check was finished.', 'liteforge-site-tools' ) );
	let view = document;
	try {
		if ( win === win.top ) view = win.document;
	} catch {
		return; // Another address has taken over the window. The caller notices that itself.
	}
	if ( view.visibilityState === 'hidden' ) {
		throw new Trouble( __( 'The page went out of sight, and browsers slow down pages you cannot see. Start again and leave it in view until the check is finished.', 'liteforge-site-tools' ) );
	}
}

/** Address shown in a window, or null when the browser does not allow a look inside. */
function addressOf( win ) {
	try {
		return win.location.href;
	} catch {
		return null;
	}
}

/** Listens for what only an observer can report. Values stay null when the browser cannot measure them. */
function observe( win ) {
	const Observer = win.PerformanceObserver;
	const types = Observer?.supportedEntryTypes || [];
	const data = {
		lcp: null,
		cls: types.includes( 'layout-shift' ) ? 0 : null,
		jumps: [],
		tasks: types.includes( 'longtask' ) ? [] : null,
	};
	let burst = 0;
	let first = 0;
	let last = 0;
	const flush = [];
	const watch = ( type, handle ) => {
		if ( ! types.includes( type ) ) return;
		const observer = new Observer( ( list ) => list.getEntries().forEach( handle ) );
		observer.observe( { type, buffered: true } );
		flush.push( () => { observer.takeRecords().forEach( handle ); observer.disconnect(); } );
	};
	watch( 'largest-contentful-paint', ( e ) => { data.lcp = { time: e.startTime, url: e.url || '', element: e.element }; } );
	watch( 'layout-shift', ( e ) => {
		if ( e.hadRecentInput ) return;
		// CLS is the worst burst of jumps: gaps under one second, five seconds in all.
		if ( e.startTime - last > 1000 || e.startTime - first > 5000 ) {
			burst = 0;
			first = e.startTime;
		}
		last = e.startTime;
		burst += e.value;
		data.cls = Math.max( data.cls, burst );
		data.jumps.push( { value: e.value, nodes: ( e.sources || [] ).map( ( s ) => s.node ).filter( Boolean ) } );
	} );
	// This screen shares a thread with the tested page. Its own work is reported as an ancestor and left out.
	watch( 'longtask', ( e ) => { if ( /^(self|same-origin-descendant|cross-origin-descendant|multiple-contexts|unknown)$/.test( e.name ) ) data.tasks.push( e.duration ); } );
	data.stop = () => flush.forEach( ( f ) => f() );
	return data;
}

/** Waits until the page is loaded and nothing new has arrived for a second. */
async function settle( win, signal ) {
	const from = Date.now();
	const nav = () => win.performance.getEntriesByType( 'navigation' )[ 0 ];
	while ( ! ( nav()?.loadEventEnd > 0 ) ) {
		guard( signal, win );
		if ( Date.now() - from > LOAD_LIMIT ) throw new Trouble( __( 'The page did not finish loading within 60 seconds. A file or outside service on it may not be answering.', 'liteforge-site-tools' ) );
		await pause( 50 );
	}
	const loaded = Date.now();
	let known = -1;
	let quiet = Date.now();
	while ( Date.now() - loaded < 12000 && ( Date.now() - loaded < 2500 || Date.now() - quiet < 1000 ) ) {
		guard( signal, win );
		const now = win.performance.getEntriesByType( 'resource' ).length;
		if ( now !== known ) {
			known = now;
			quiet = Date.now();
		}
		await pause( 100 );
	}
	return nav();
}

/** Kind of a file, from its address and from what asked for it. */
function kindOf( entry ) {
	const path = entry.name.split( /[?#]/ )[ 0 ];
	const type = entry.contentType || '';
	if ( /^font\//.test( type ) || /\.(woff2?|ttf|otf|eot)$/i.test( path ) ) return 'font';
	if ( /^image\//.test( type ) || /\.(jpe?g|png|gif|webp|avif|svg|ico)$/i.test( path ) || [ 'img', 'image' ].includes( entry.initiatorType ) ) return 'image';
	if ( /css/.test( type ) || /\.css$/i.test( path ) ) return 'style';
	if ( /javascript/.test( type ) || /\.m?js$/i.test( path ) || entry.initiatorType === 'script' ) return 'script';
	if ( /^(video|audio)\//.test( type ) || /\.(mp4|webm|mov|mp3|ogg|m4a)$/i.test( path ) || [ 'video', 'audio' ].includes( entry.initiatorType ) ) return 'media';
	if ( entry.initiatorType === 'link' && /fonts\.googleapis\.com\/css/.test( entry.name ) ) return 'style';
	return 'other';
}

/** Files that hold back the first picture of the page, for browsers that do not say so themselves. */
function blockingInHead( doc ) {
	const found = new Set();
	doc.head.querySelectorAll( 'link[rel~="stylesheet"][href], script[src]' ).forEach( ( el ) => {
		if ( el.tagName === 'SCRIPT' ? ! el.async && ! el.defer && el.type !== 'module' : ! el.disabled && ( ! el.media || doc.defaultView.matchMedia( el.media ).matches ) ) found.add( el.src || el.href );
	} );
	return found;
}

/** Every file the page has asked for. Size is null when another server hides it. */
function filesOf( win ) {
	const own = new URL( win.location.href ).origin;
	const head = blockingInHead( win.document );
	return win.performance.getEntriesByType( 'resource' ).filter( ( e ) => /^https?:/.test( e.name ) ).map( ( e ) => {
		const size = e.encodedBodySize || Math.max( 0, e.transferSize || 0 );
		const foreign = new URL( e.name ).origin !== own;
		return {
			url: e.name,
			kind: kindOf( e ),
			size: size || ! foreign ? size : null,
			full: e.decodedBodySize || 0,
			time: e.duration,
			end: e.responseEnd,
			own: ! foreign,
			host: new URL( e.name ).host,
			cached: e.transferSize === 0 && e.encodedBodySize > 0,
			status: e.responseStatus || 0,
			blocking: e.renderBlockingStatus ? e.renderBlockingStatus === 'blocking' : head.has( e.name ),
			early: e.initiatorType === 'early-hints',
		};
	} );
}

/** Words that help a person find an element on the page. */
function describe( node ) {
	const el = node?.nodeType === 1 ? node : node?.parentElement;
	if ( ! el ) return '';
	const text = ( el.getAttribute( 'alt' ) || el.getAttribute( 'aria-label' ) || el.textContent || '' ).replace( /\s+/g, ' ' ).trim().slice( 0, 70 );
	const tag = el.tagName.toLowerCase();
	const name = el.id ? `#${ el.id }` : [ ...el.classList ].slice( 0, 2 ).map( ( c ) => `.${ c }` ).join( '' );
	return text ? `“${ text }” (${ tag }${ name })` : `${ tag }${ name }`;
}

/** Real width and height of a picture file. With srcset, the page itself only knows a converted size. */
function trueSize( img ) {
	if ( ! img.srcset && ! img.closest( 'picture' ) ) return Promise.resolve( [ img.naturalWidth, img.naturalHeight ] );
	return new Promise( ( done ) => {
		const probe = new Image();
		const stop = setTimeout( () => done( null ), 5000 );
		probe.onload = () => { clearTimeout( stop ); done( [ probe.naturalWidth, probe.naturalHeight ] ); };
		probe.onerror = () => { clearTimeout( stop ); done( null ); };
		probe.src = img.currentSrc;
	} );
}

/** Scrolls through the page so that late pictures load, then compares each picture with the space it fills. */
async function picturesOf( win, signal ) {
	const doc = win.document;
	const height = win.innerHeight;
	for ( let y = 0, step = 0; y < doc.documentElement.scrollHeight && step < 40; y += height, step++ ) {
		guard( signal, win );
		win.scrollTo( { top: y, behavior: 'instant' } );
		await pause( 120 );
	}
	await pause( 800 );
	guard( signal, win );
	const list = [];
	for ( const img of [ ...doc.images ].slice( 0, 150 ) ) {
		const box = img.getBoundingClientRect();
		const url = img.currentSrc;
		if ( box.width < 2 || box.height < 2 || ! /^https?:/.test( url ) ) continue;
		const style = win.getComputedStyle( img );
		const vector = /\.svg($|\?)/i.test( url );
		const size = vector || ! img.complete || ! img.naturalWidth ? null : await trueSize( img );
		const inner = [ box.width, box.height ];
		let ratio = 0;
		if ( size && size[ 0 ] && size[ 1 ] ) {
			const across = size[ 0 ] / inner[ 0 ];
			const down = size[ 1 ] / inner[ 1 ];
			// "cover" cuts the picture, so the side that fits exactly decides. Otherwise the other one does.
			ratio = style.objectFit === 'cover' ? Math.min( across, down ) : Math.max( across, down );
		}
		list.push( {
			url,
			alt: img.alt,
			shown: inner.map( Math.round ),
			real: size,
			ratio,
			sized: !! ( img.getAttribute( 'width' ) && img.getAttribute( 'height' ) ) || !! ( img.style.width && img.style.height ),
		} );
	}
	win.scrollTo( { top: 0, behavior: 'instant' } );
	return { list, more: Math.max( 0, doc.images.length - 150 ) };
}

/** Font files with their names, taken from the style sheets this page may read. */
function fontsOf( win, files ) {
	const names = {};
	for ( const sheet of win.document.styleSheets ) {
		let rules = [];
		try {
			rules = [ ...sheet.cssRules ];
		} catch {
			continue;
		}
		for ( const rule of rules.filter( ( r ) => r.type === 5 ) ) {
			for ( const [ , address ] of ( rule.style.getPropertyValue( 'src' ) || '' ).matchAll( /url\(["']?([^"')]+)["']?\)/g ) ) {
				if ( /^data:/.test( address ) ) continue;
				names[ new URL( address, sheet.href || win.location.href ).href ] = {
					family: rule.style.getPropertyValue( 'font-family' ).replace( /["']/g, '' ).trim(),
					display: rule.style.getPropertyValue( 'font-display' ) || 'auto',
				};
			}
		}
	}
	const main = win.getComputedStyle( win.document.body ).fontFamily.split( ',' )[ 0 ].replace( /["']/g, '' ).trim().toLowerCase();
	const early = new Set( [ ...win.document.querySelectorAll( 'link[rel~="preload"][as="font"]' ) ].map( ( l ) => l.href ) );
	return files.filter( ( f ) => f.kind === 'font' ).map( ( f ) => ( { ...f, family: names[ f.url ]?.family || '', display: names[ f.url ]?.display || '', main: !! names[ f.url ] && names[ f.url ].family.toLowerCase() === main, preloaded: early.has( f.url ) } ) );
}

/** What is known about the element that LCP is about. It is read at once, before the page can change. */
function largest( data, doc ) {
	if ( ! data.lcp ) return null;
	const el = data.lcp.element;
	const img = el?.tagName === 'IMG' ? el : null;
	const early = [ ...doc.querySelectorAll( 'link[rel~="preload"][as="image"]' ) ];
	return {
		what: describe( el ),
		url: data.lcp.url,
		image: !! data.lcp.url && /^https?:/.test( data.lcp.url ),
		lazy: img?.loading === 'lazy',
		high: img?.fetchPriority === 'high',
		srcset: img && ! img.closest( 'picture' ) ? img.srcset : '',
		sizes: img?.sizes || '',
		preloaded: early.some( ( l ) => l.href === data.lcp.url || ( l.imageSrcset && l.imageSrcset.includes( data.lcp.url ) ) ),
	};
}

/** Adds up numbers and sizes of files by kind. */
function sums( files ) {
	const total = ( list ) => list.reduce( ( n, f ) => n + ( f.size || 0 ), 0 );
	const of = ( kind ) => files.filter( ( f ) => f.kind === kind );
	return {
		requests: files.length,
		bytes: total( files ),
		unknown: files.filter( ( f ) => f.size === null ).length,
		cached: files.filter( ( f ) => f.cached ).length,
		images: of( 'image' ).length, imageBytes: total( of( 'image' ) ),
		scripts: of( 'script' ).length, scriptBytes: total( of( 'script' ) ),
		styles: of( 'style' ).length, styleBytes: total( of( 'style' ) ),
		fonts: of( 'font' ).length, fontBytes: total( of( 'font' ) ),
		blocking: files.filter( ( f ) => f.blocking ).length,
	};
}

/** Loads the page once in the given window and measures it. */
async function once( win, probe, detailed, signal ) {
	const from = Date.now();
	// Until the new page arrives, the window still holds the old one.
	let address = addressOf( win );
	while ( address !== null && ( ! address.startsWith( 'http' ) || ! new URL( address ).searchParams.has( 'lfst_speed' ) || win.performance.lfstUsed ) ) {
		guard( signal, win );
		if ( Date.now() - from > LOAD_LIMIT ) throw new Trouble( __( 'The page did not answer within 60 seconds.', 'liteforge-site-tools' ) );
		// Some sites remove unknown parts of an address by sending the browser on. Then the page cannot be recognised by it.
		if ( address.startsWith( 'http' ) && win.document?.readyState === 'complete' && ! win.performance.lfstUsed ) break;
		await pause( 4 );
		address = addressOf( win );
	}
	if ( address === null ) {
		throw new Trouble( win === win.top
			? __( 'The browser does not allow this screen to look into the page. The page may send visitors on to another domain, or your site uses a different address for the dashboard than for its pages.', 'liteforge-site-tools' )
			: __( 'The page cannot be shown in a frame. Your server or a plugin forbids it, the page did not answer, or your site uses a different address for the dashboard than for its pages. Try again with "Open the page in its own window".', 'liteforge-site-tools' ) );
	}
	win.performance.lfstUsed = true;
	win.performance.setResourceTimingBufferSize?.( 3000 );
	const data = observe( win );
	const nav = await settle( win, signal );
	data.stop();
	const files = [ { url: probe.url, kind: 'page', size: nav.encodedBodySize || 0, full: nav.decodedBodySize || 0, time: nav.responseEnd, end: nav.responseEnd, own: true, host: new URL( probe.url ).host, cached: false, status: nav.responseStatus || 0, blocking: false }, ...filesOf( win ) ];
	const result = {
		load: nav.loadEventEnd,
		ttfb: nav.responseStart,
		fcp: win.performance.getEntriesByName( 'first-contentful-paint' )[ 0 ]?.startTime ?? null,
		lcp: data.lcp ? data.lcp.time : null,
		cls: data.cls,
		longCount: data.tasks ? data.tasks.length : null,
		longTime: data.tasks ? data.tasks.reduce( ( a, b ) => a + b, 0 ) : null,
		longest: data.tasks ? Math.max( 0, ...data.tasks ) : null,
		...sums( files ),
	};
	const detail = {
		files,
		largest: largest( data, win.document ),
		jumps: data.jumps.sort( ( a, b ) => b.value - a.value ).slice( 0, 5 ).map( ( j ) => ( { value: j.value, what: [ ...new Set( j.nodes.map( describe ) ) ].filter( Boolean ).slice( 0, 3 ) } ) ),
		fonts: fontsOf( win, files ),
		emoji: !! win.document.getElementById( 'wp-emoji-settings' ) || files.some( ( f ) => /wp-emoji/.test( f.url ) ),
		embed: files.some( ( f ) => /\/wp-embed(\.min)?\.js/.test( f.url ) ) && ! win.document.querySelector( '.wp-embedded-content' ),
		landed: win.location.pathname,
		moved: win.location.pathname !== new URL( probe.url ).pathname,
		pictures: null,
	};
	if ( detailed ) {
		detail.pictures = await picturesOf( win, signal );
		const late = filesOf( win );
		// Sizes of pictures that arrived while scrolling. They are not part of the figures above.
		detail.pictures.list.forEach( ( p ) => { p.size = late.find( ( f ) => f.url === p.url )?.size ?? null; } );
	}
	return { result, detail };
}

/** Name of the reason when a check cannot go on. */
export function reason( error ) {
	return error instanceof Trouble || error?.code ? error.message
		: `${ __( 'The check stopped because of an unexpected problem:', 'liteforge-site-tools' ) } ${ error?.message || error }`;
}

/**
 * Measures a page. Three runs give a steadier result: the one with the middle loading time is used.
 * `prepare` returns a fresh signed address for each run, `place` is the element that holds the frame, `popup` an open window.
 */
export async function measure( { prepare, place, popup, device, runs, signal, onStep } ) {
	const [ width, height ] = SIZES[ device ];
	const all = [];
	for ( let run = 1; run <= runs; run++ ) {
		onStep( run );
		const probe = await prepare();
		let frame = null;
		try {
			if ( ! popup ) {
				frame = document.createElement( 'iframe' );
				frame.title = __( 'The page being measured', 'liteforge-site-tools' );
				frame.tabIndex = -1;
				Object.assign( frame.style, { width: `${ width }px`, height: `${ height }px`, transform: `scale(${ Math.min( 1, place.clientWidth / width ) })` } );
				place.replaceChildren( frame );
				place.style.height = `${ Math.ceil( height * Math.min( 1, place.clientWidth / width ) ) }px`;
				frame.src = probe.probe;
			} else {
				popup.location.replace( probe.probe );
			}
			const outcome = await once( popup || frame.contentWindow, probe, run === runs, signal );
			all.push( { ...outcome, probe } );
		} finally {
			frame?.remove();
			place.style.height = '';
		}
	}
	const sorted = [ ...all ].sort( ( a, b ) => a.result.load - b.result.load );
	const middle = sorted[ Math.floor( sorted.length / 2 ) ];
	// Pictures are looked at only in the last run, because scrolling takes time and sizes do not change.
	middle.detail.pictures = all[ all.length - 1 ].detail.pictures;
	return { ...middle, loads: all.map( ( a ) => a.result.load ), runs, device };
}

/** Header values that show whether a cache answered. */
function cacheSign( headers, html ) {
	for ( const name of [ 'cf-cache-status', 'x-cache', 'x-litespeed-cache', 'x-proxy-cache', 'x-nginx-cache', 'x-fastcgi-cache', 'x-varnish-cache', 'x-cache-status', 'x-sg-cache', 'x-kinsta-cache', 'x-wp-cf-super-cache', 'x-cache-enabled' ] ) {
		const value = headers.get( name );
		if ( value ) return { hit: /hit|stale|true/i.test( value ) && ! /miss|bypass|dynamic/i.test( value ), by: `${ name }: ${ value.slice( 0, 60 ) }` };
	}
	if ( Number( headers.get( 'age' ) ) > 0 ) return { hit: true, by: `age: ${ headers.get( 'age' ) }` };
	const note = /<!--[^>]{0,300}(cached|page cache|super cache|rocket|w3 total)[^>]{0,200}-->/i.exec( html.slice( -3000 ) );
	return note ? { hit: true, by: note[ 0 ].slice( 0, 80 ) } : null;
}

/** Requests the page twice the way a visitor who is not signed in gets it, and reads the answer's headers. */
export async function asVisitor( url ) {
	const answers = [];
	try {
		for ( let i = 0; i < 2; i++ ) {
			const from = performance.now();
			const answer = await fetch( url, { credentials: 'omit', cache: 'no-store' } );
			const time = performance.now() - from;
			answers.push( { time, status: answer.status, headers: answer.headers, html: await answer.text() } );
		}
	} catch {
		return null;
	}
	const second = answers[ 1 ];
	return {
		status: second.status,
		first: answers[ 0 ].time,
		second: second.time,
		encoding: second.headers.get( 'content-encoding' ) || '',
		control: second.headers.get( 'cache-control' ) || '',
		cache: cacheSign( second.headers, second.html ),
	};
}

/** Seconds a browser may keep a file, or null when the server does not say. */
function lifetime( headers ) {
	const control = headers.get( 'cache-control' ) || '';
	if ( /no-store|no-cache/i.test( control ) ) return 0;
	const age = /max-age=(\d+)/i.exec( control );
	if ( age ) return Number( age[ 1 ] );
	const until = Date.parse( headers.get( 'expires' ) || '' );
	const now = Date.parse( headers.get( 'date' ) || '' );
	return Number.isNaN( until ) ? null : Math.max( 0, ( until - ( now || Date.now() ) ) / 1000 );
}

/** Asks for the headers of one file of each kind that this site serves. */
export async function fileCaching( files ) {
	const picked = [ 'style', 'script', 'image', 'font' ].map( ( kind ) => files.filter( ( f ) => f.own && f.kind === kind && f.size > 0 ).sort( ( a, b ) => b.size - a.size )[ 0 ] ).filter( Boolean );
	const results = await Promise.all( picked.map( async ( f ) => {
		try {
			const answer = await fetch( f.url, { method: 'HEAD', credentials: 'omit', cache: 'no-store' } );
			return answer.ok ? { url: f.url, kind: f.kind, seconds: lifetime( answer.headers ) } : null;
		} catch {
			return null;
		}
	} ) );
	return results.filter( Boolean );
}
