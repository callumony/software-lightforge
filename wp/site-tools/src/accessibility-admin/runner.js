import { __ } from '@wordpress/i18n';

/** The widths at which every page is checked. */
const SIZES = [ { id: 'desktop', width: 1280, height: 900 }, { id: 'phone', width: 390, height: 844 } ];
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa' ];
const LOAD_TIME = 45000;
const CHECK_TIME = 90000;

/** Most kinds of finding and most elements of one kind that are kept. The server refuses more. */
const MAX_FINDINGS = 100;
const MAX_ITEMS = 20;

/** Shortens text without leaving half a character, which the server could not read. */
const cut = ( text, length ) => ( text.toWellFormed?.() ?? text ).slice( 0, length ).replace( /[\uD800-\uDBFF]$/, '' );

const wait = ( ms ) => new Promise( ( resolve ) => { setTimeout( resolve, ms ); } );

/** A page that could not be checked. The code is one the server knows. */
export class Trouble extends Error {
	constructor( code ) {
		super( code );
		this.code = code;
	}
}

/** Rejects when something takes too long. */
function within( ms, promise, code ) {
	let timer;
	const late = new Promise( ( resolve, reject ) => { timer = setTimeout( () => reject( new Trouble( code ) ), ms ); } );
	return Promise.race( [ promise, late ] ).finally( () => clearTimeout( timer ) );
}

/** The document inside the frame, or null when the browser does not allow a look at it. */
function look( frame ) {
	try {
		return frame.contentDocument;
	} catch {
		return null;
	}
}

/** Reads what the page says about itself. Null means that this is not a page opened for the checker. */
function about( doc ) {
	try {
		return JSON.parse( doc.querySelector( 'meta[name="lfst-accessibility"]' ).content );
	} catch {
		return null;
	}
}

/** Opens a page in a new frame at one width and waits until it has loaded. */
function open( stage, page, size ) {
	return new Promise( ( resolve, reject ) => {
		const frame = document.createElement( 'iframe' );
		const settle = ( late ) => {
			clearTimeout( timer );
			const doc = look( frame );
			// A slow picture or advert must not stop the check when the page itself is there.
			if ( doc && late && ( doc.readyState === 'loading' || ! about( doc ) ) ) reject( new Trouble( 'timeout' ) );
			else if ( ! doc ) reject( new Trouble( late ? 'timeout' : 'blocked' ) );
			else if ( about( doc )?.target !== page.target ) reject( new Trouble( 'moved' ) );
			else resolve( frame );
		};
		const timer = setTimeout( () => settle( true ), LOAD_TIME );
		frame.title = __( 'Preview of the page that is being checked', 'liteforge-site-tools' );
		frame.tabIndex = -1;
		// The page may run its scripts, but it cannot replace this screen or open windows.
		frame.setAttribute( 'sandbox', 'allow-same-origin allow-scripts allow-forms' );
		frame.width = size.width;
		frame.height = size.height;
		const scale = stage.clientWidth / size.width;
		frame.style.transform = `scale(${ Math.min( 1, scale ) })`;
		frame.addEventListener( 'load', () => settle( false ), { once: true } );
		frame.src = page.frame;
		stage.replaceChildren( frame );
	} );
}

/** Scrolls through the page once, so that late pictures load and parts that fade in are visible. */
async function reveal( frame, size ) {
	const { contentWindow: win, contentDocument: doc } = frame;
	await Promise.race( [ doc.fonts?.ready, wait( 3000 ) ] );
	for ( let y = 0, step = 0; y < doc.documentElement.scrollHeight && step < 40; y += size.height * 0.8, step++ ) {
		win.scrollTo( { top: y, behavior: 'instant' } );
		await wait( 80 );
	}
	win.scrollTo( { top: 0, behavior: 'instant' } );
	await wait( 400 );
	for ( const animation of doc.getAnimations?.() || [] ) {
		try {
			animation.finish();
		} catch {
			// An animation without an end cannot be finished.
		}
	}
}

/** Loads axe-core into the page. */
function load( doc ) {
	return within( 30000, new Promise( ( resolve, reject ) => {
		const script = doc.createElement( 'script' );
		script.src = window.lfstAccessibility.axe;
		script.addEventListener( 'load', resolve );
		script.addEventListener( 'error', () => reject( new Trouble( 'script' ) ) );
		doc.head.append( script );
	} ), 'script' );
}

/** Marks the elements of shared sections, which WordPress prints between two comments. */
function markPatterns( doc ) {
	const comments = doc.createTreeWalker( doc.body, NodeFilter.SHOW_COMMENT );
	while ( comments.nextNode() ) {
		const id = /^lfst-pattern:(\d+)$/.exec( comments.currentNode.data )?.[ 1 ];
		for ( let node = id && comments.currentNode.nextSibling; node && node.data !== '/lfst-pattern'; node = node.nextSibling ) {
			if ( node.nodeType === 1 && ! node.hasAttribute( 'data-lfst-place' ) ) node.setAttribute( 'data-lfst-place', `pattern:${ id }` );
		}
	}
}

/** Result of a contrast check as "found|needed|text colour|background colour", or empty. */
function contrast( node ) {
	const data = [ ...node.any, ...node.all, ...node.none ].find( ( one ) => one.id.startsWith( 'color-contrast' ) && one.data?.contrastRatio )?.data;
	const text = data ? [ data.contrastRatio, parseFloat( data.expectedContrastRatio ), data.fgColor, data.bgColor ].join( '|' ) : '';
	return /^\d{1,2}(\.\d{1,2})?\|\d(\.\d)?\|#[0-9a-f]{3,8}\|#[0-9a-f]{3,8}$/.test( text ) ? text : '';
}

/** Adds one element to a finding, or the width when the element is already in it. */
function addItem( finding, element, selector, html, colours, info, width ) {
	const known = finding.items.get( selector );
	if ( known ) {
		if ( ! known.widths.includes( width ) ) known.widths.push( width );
		return;
	}
	const place = element?.closest( '[data-lfst-place]' )?.dataset.lfstPlace || ( info.template ? `template:${ info.template }` : '' );
	const block = element?.closest( '[data-lfst-block]' )?.dataset.lfstBlock || '';
	finding.items.set( selector, {
		selector: cut( selector, 500 ),
		// The marks and the key of the checker are not part of the page.
		html: cut( html.replace( / data-lfst-(block|place)="[^"]*"/g, '' ).replace( /([?&]|&amp;)lfst_accessibility=[0-9a-f]+/g, '' ), 500 ),
		block: /^[a-z0-9-]+\/[a-z0-9-]+$/.test( block ) ? block : '',
		place: /^((content|pattern|menu):\d{1,19}|(part|template):[^<>"]{1,200})$/.test( place ) ? place : '',
		widths: [ width ],
		contrast: colours,
	} );
}

/** Adds the results of one width to the findings so far. */
function collect( findings, results, info, width ) {
	for ( const { id, help, impact, tags, nodes } of results ) {
		if ( ! findings.has( id ) ) {
			findings.set( id, { rule: id, help: cut( help, 300 ), impact: impact || '', criteria: tags.map( ( tag ) => /^wcag(\d)(\d)(\d{1,2})$/.exec( tag )?.slice( 1 ).join( '.' ) ).filter( Boolean ).slice( 0, 10 ), items: new Map() } );
		}
		for ( const node of nodes ) addItem( findings.get( id ), node.element, node.target.flat().join( ' ' ), node.html, contrast( node ), info, width );
	}
}

/** Lists frames of other pages and sites, which the checker does not open. */
function collectFrames( findings, doc, info, width ) {
	const frames = [ ...doc.querySelectorAll( 'iframe' ) ].filter( ( frame ) => frame.offsetWidth > 1 && frame.offsetHeight > 1 );
	if ( ! frames.length ) return;
	if ( ! findings.has( 'lfst-embed' ) ) findings.set( 'lfst-embed', { rule: 'lfst-embed', help: '', impact: '', criteria: [], items: new Map() } );
	frames.forEach( ( frame ) => addItem( findings.get( 'lfst-embed' ), frame, `iframe[src="${ frame.getAttribute( 'src' ) || '' }"]`, frame.cloneNode( false ).outerHTML, '', info, width ) );
}

/** Turns collected findings into the form that the server stores, the worst first. */
function pack( findings ) {
	const order = [ 'critical', 'serious', 'moderate', 'minor', '' ];
	return [ ...findings.values() ]
		.filter( ( finding ) => finding.items.size )
		.sort( ( a, b ) => order.indexOf( a.impact ) - order.indexOf( b.impact ) )
		.slice( 0, MAX_FINDINGS )
		.map( ( finding ) => ( { ...finding, total: finding.items.size, items: [ ...finding.items.values() ].slice( 0, MAX_ITEMS ) } ) );
}

/**
 * Checks one page at every width. Throws a Trouble when it cannot be checked.
 *
 * @param {HTMLElement} stage   Place for the frame. It must be on the screen, or browsers slow the page down.
 * @param {Object}      page    Page from the server.
 * @param {Function}    stopped Says whether the owner has stopped the check.
 * @return {Promise<Object|null>} Result to store, or null when it was stopped.
 */
export async function check( stage, page, stopped ) {
	const problems = new Map();
	const reviews = new Map();
	let info;
	// The place for the frame may have been shown only just now.
	for ( let i = 0; i < 40 && ! stage.clientWidth; i++ ) await wait( 50 );
	try {
		for ( const size of SIZES ) {
			const frame = await open( stage, page, size );
			const doc = frame.contentDocument;
			const now = about( doc );
			// The first state counts. If the page changes during the check, the result is out of date at once.
			info ||= now;
			await reveal( frame, size );
			markPatterns( doc );
			await load( doc );
			const run = frame.contentWindow.lfstAxe.axe.run( doc, {
				runOnly: { type: 'tag', values: TAGS },
				resultTypes: [ 'violations', 'incomplete' ],
				elementRef: true,
				iframes: false,
				preload: { assets: [ 'media' ], timeout: 10000 },
			} );
			const found = await within( CHECK_TIME, run, 'timeout' );
			collect( problems, found.violations, now, size.id );
			collect( reviews, found.incomplete, now, size.id );
			collectFrames( reviews, doc, now, size.id );
			if ( stopped() ) return null;
		}
	} catch ( error ) {
		if ( stopped() ) return null;
		throw error instanceof Trouble ? error : new Trouble( 'failed' );
	} finally {
		stage.replaceChildren();
	}
	return { page: info.page, design: info.design, problems: pack( problems ), reviews: pack( reviews ) };
}
