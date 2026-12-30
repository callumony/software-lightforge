/** Lets an administrator point at a part of the page and shows where it is stored, who makes it and what styles it. */
import { __, sprintf } from '@wordpress/i18n';
import { scan } from './scan';
import { describer, fileText, ownerName, selectorOf, words } from './describe';
import { explain, styleView } from './styles';
import css from './panel-css';

const SKIP = new Set( [ 'script', 'style', 'link', 'meta', 'template', 'noscript', 'head', 'title', 'br', 'wbr' ] );
// Stopped so that the page does not react. Only some have a default action that has to be prevented as well.
const STOP = [ 'pointerdown', 'pointerup', 'mouseup', 'touchstart', 'touchend' ];
const PREVENT = [ 'mousedown', 'auxclick', 'dblclick', 'submit', 'dragstart' ];

/**
 * Creates an element. Text is always added as text, never as HTML.
 *
 * @param {string} tag      Tag name.
 * @param {Object} props    Attributes; names that start with "on" are event listeners.
 * @param {...*}   children Text, elements, lists of them, or empty values.
 * @return {HTMLElement} Element.
 */
function h( tag, props = {}, ...children ) {
	const el = document.createElement( tag );
	for ( const [ name, value ] of Object.entries( props ) ) {
		if ( value === false || value === undefined || value === null ) continue;
		if ( name.startsWith( 'on' ) ) el.addEventListener( name.slice( 2 ), value );
		else if ( name === 'style' ) el.style.cssText = value;
		else el.setAttribute( name, value === true ? '' : value );
	}
	el.append( ...children.flat( Infinity ).filter( ( c ) => c || c === 0 ) );
	return el;
}

/**
 * Starts the inspector on this page.
 *
 * @param {Object} data What PHP recorded.
 */
function start( data ) {
	const map = scan( data.records );
	const about = describer( data, map );
	let picking = null;
	let current = null;
	let pinned = false;

	const host = document.createElement( 'div' );
	host.id = 'lfst-inspector';
	host.lang = document.documentElement.lang;
	const root = host.attachShadow( { mode: 'open' } );
	const sheet = new CSSStyleSheet();
	sheet.replaceSync( css );
	root.adoptedStyleSheets = [ sheet ];

	const box = h( 'div', { class: 'box', hidden: true } );
	const tag = h( 'div', { class: 'tag', hidden: true } );
	const shield = h( 'div', { class: 'shield', hidden: true } );
	const live = h( 'div', { class: 'sr', role: 'status' } );
	const body = h( 'div' );
	const pause = h( 'button', { type: 'button', onclick: () => ( picking ? stopPicking() : startPicking() ) } );
	const panel = h( 'section', { class: 'panel', dir: getComputedStyle( document.documentElement ).direction, 'aria-label': __( 'Find where this lives', 'liteforge-site-tools' ) },
		body,
		h( 'div', { class: 'row' }, pause, h( 'a', { href: data.urls.off }, __( 'Switch off', 'liteforge-site-tools' ) ) )
	);
	root.append( shield, box, tag, panel, live );
	// After the body, so that rules such as body > :last-child keep matching what they did.
	document.documentElement.append( host );

	/** Whether an element belongs to the inspector or the admin bar, which keep working. */
	const isOurs = ( el ) => ! ( el instanceof Element ) || el === host || !! el.closest( '#wpadminbar' );

	/** The element to describe: parts of a drawing count as the drawing. */
	const whole = ( el ) => {
		let at = el;
		while ( at.ownerSVGElement ) at = at.ownerSVGElement;
		return at;
	};

	/** Whether an element can be reached with the keyboard: it is shown and has a meaning of its own. */
	const isStop = ( el ) => ! SKIP.has( el.localName ) && ! isOurs( el ) && ! el.ownerSVGElement && el.getClientRects().length > 0;

	/** Name shown next to the outline. */
	const title = ( el ) => {
		const block = about.chain( el ).findLast( ( s ) => s.kind === 'block' );
		return block ? `${ words( el ) } – ${ block.text }` : words( el );
	};

	/** Puts the outline around the current element. */
	function place() {
		const shown = current?.isConnected && ( picking || pinned );
		box.hidden = tag.hidden = ! shown;
		if ( ! shown ) return;
		const r = current.getBoundingClientRect();
		box.style.cssText = `width:${ r.width }px;height:${ r.height }px;transform:translate(${ r.left }px,${ r.top }px)`;
		const top = r.top > 26 ? r.top - 26 : Math.max( 0, Math.min( r.bottom + 2, innerHeight - 26 ) );
		tag.style.transform = `translate(${ Math.max( 0, Math.min( r.left, innerWidth - tag.offsetWidth ) ) }px,${ top }px)`;
	}

	/** Moves the outline to an element. */
	function show( el ) {
		current = el;
		tag.textContent = title( el );
		box.classList.toggle( 'is-pinned', pinned );
		place();
	}

	/** Keeps an element selected and explains it in the panel. */
	function pin( el, focus = false ) {
		pinned = true;
		show( el );
		shield.hidden = true;
		// The panel moves out of the way of what it describes.
		const r = el.getBoundingClientRect();
		const covers = r.right > innerWidth - 440 && r.bottom > innerHeight - panel.offsetHeight;
		panel.classList.toggle( 'is-left', covers && r.left > 440 );
		render( el );
		panel.scrollTop = 0;
		live.textContent = tag.textContent;
		if ( focus ) body.querySelector( 'h2' )?.focus();
	}

	/** Lets go of the selected element. */
	function unpin() {
		pinned = false;
		box.classList.remove( 'is-pinned' );
		if ( host === document.activeElement ) root.activeElement?.blur();
		render( null );
		place();
	}

	/** Finds the next element in a direction: up, down, left, right, next or back. */
	function step( from, way ) {
		if ( way === 'up' ) return from.parentElement && from !== document.body ? from.parentElement : null;
		if ( way === 'down' ) return [ ...from.children ].find( isStop ) || null;
		if ( way === 'left' || way === 'right' ) {
			let at = from;
			do at = way === 'left' ? at.previousElementSibling : at.nextElementSibling; while ( at && ! isStop( at ) );
			return from === document.body ? null : at;
		}
		const walker = document.createTreeWalker( document.body, NodeFilter.SHOW_ELEMENT, ( el ) => {
			if ( isOurs( el ) || SKIP.has( el.localName ) || el.ownerSVGElement ) return NodeFilter.FILTER_REJECT;
			return isStop( el ) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_SKIP;
		} );
		walker.currentNode = from;
		return way === 'next' ? walker.nextNode() : walker.previousNode();
	}

	/** Moves the selection and brings it into view without an animation. */
	function move( way, focus = false ) {
		const to = current?.isConnected ? step( current, way ) : step( document.body, 'next' );
		if ( ! to ) return;
		to.scrollIntoView( { block: 'nearest', inline: 'nearest', behavior: 'instant' } );
		if ( pinned ) pin( to );
		else {
			show( to );
			live.textContent = tag.textContent;
		}
		if ( focus ) [ ...body.querySelectorAll( '[data-way]' ) ].find( ( b ) => b.dataset.way === way )?.focus();
	}

	/** What is known about where an element lives, as sentences. */
	function facts( el, steps ) {
		const last = steps.at( -1 );
		const block = steps.findLast( ( s ) => s.kind === 'block' );
		const shortcode = steps.findLast( ( s ) => s.kind === 'shortcode' );
		const home = steps.findLast( ( s ) => s.kind === 'place' );
		const lines = [];
		if ( home ) {
			const record = [ ...steps ].reverse().find( ( s ) => s.kind === 'block' && s.place === last.place )?.record;
			const name = steps.findLast( ( s ) => s.kind === 'place' && s.place === last.place ).text;
			/* translators: %s: What prints it, such as WordPress hook “wp_footer”. */
			if ( [ 'hook', 'code', 'file' ].includes( last.place.kind ) ) lines.push( sprintf( __( 'Printed by: %s', 'liteforge-site-tools' ), name ) );
			/* translators: %s: Place, such as Template part “Header”. */
			else lines.push( sprintf( __( 'Stored in: %s', 'liteforge-site-tools' ), name ) );
			const file = fileText( { f: last.place.f, l: record?.l ?? last.place.l } );
			/* translators: %s: File path and line. */
			if ( file ) lines.push( sprintf( __( 'File: %s', 'liteforge-site-tools' ), file ) );
			if ( last.place.note ) lines.push( last.place.note );
			if ( last.place.by?.length > 1 ) lines.push( ...last.place.by.map( ( f ) => `• ${ [ f.n, ownerName( about.ownerOf( f ) ), fileText( f ) ].filter( Boolean ).join( ' – ' ) }` ) );
		} else if ( data.page.f ) {
			/* translators: %s: File path. */
			lines.push( sprintf( __( 'Probably printed by the theme file %s. It is outside every part that could be followed.', 'liteforge-site-tools' ), data.page.f ) );
		} else if ( ! map.marks && Object.keys( data.records ).length ) {
			lines.push( __( 'The marks are missing from this page. A plugin that shrinks HTML has probably removed them. Pause it while you inspect.', 'liteforge-site-tools' ) );
		} else {
			lines.push( __( 'The exact source is unknown. It is outside every part that could be followed, for example the frame WordPress puts around the page.', 'liteforge-site-tools' ) );
		}
		if ( ! map.seen( el ) ) lines.push( __( 'A script added this element after the page loaded. The place above is where the script put it, not where it comes from.', 'liteforge-site-tools' ) );
		if ( block?.record.pat ) {
			/* translators: %s: Pattern title. */
			lines.push( sprintf( __( 'This block started from the pattern “%s”.', 'liteforge-site-tools' ), block.record.pat ) );
		}
		if ( data.full ) lines.push( __( 'This page has so many parts that not all of them were recorded.', 'liteforge-site-tools' ) );

		const makers = [];
		const inner = shortcode && steps.indexOf( shortcode ) > steps.indexOf( block ) ? shortcode : block;
		const maker = inner?.kind === 'shortcode' ? shortcode.record : inner?.type;
		if ( maker ) {
			const owner = ownerName( about.ownerOf( maker ) );
			if ( ! owner ) makers.push( __( 'Unknown. This part does not say which plugin or theme provides it.', 'liteforge-site-tools' ) );
			else makers.push( `${ owner } (${ inner.text })` );
			// The line of a block record is its place in a template, so it is not used here.
			const file = fileText( maker );
			/* translators: %s: File path and line. */
			if ( file ) makers.push( sprintf( __( 'Code: %s', 'liteforge-site-tools' ), file ) );
			if ( inner.kind === 'block' && inner.type.ok ) makers.push( inner.type.d ? __( 'PHP code makes this block each time the page is shown.', 'liteforge-site-tools' ) : __( 'The editor saves the HTML of this block with the content.', 'liteforge-site-tools' ) );
		} else if ( home ) {
			const owner = ownerName( about.ownerOf( home.place ) );
			if ( owner ) makers.push( owner );
		}
		const picture = about.media( el );
		if ( picture === 0 ) makers.push( __( 'This picture has no media library number, so it may come from a theme, a plugin or another site.', 'liteforge-site-tools' ) );
		return { lines, makers };
	}

	/** Plain text about an element, for a developer. */
	function summary( el ) {
		const steps = about.chain( el );
		const { lines, makers } = facts( el, steps );
		const info = explain( el, about.sheet );
		return [
			`${ __( 'Page', 'liteforge-site-tools' ) }: ${ location.origin }${ location.pathname }`,
			`${ __( 'Element', 'liteforge-site-tools' ) }: ${ words( el ) }, ${ selectorOf( el ) }`,
			`${ __( 'Path', 'liteforge-site-tools' ) }: ${ steps.map( ( s ) => s.text ).join( ' > ' ) }`,
			...lines,
			...makers,
			'',
			`${ __( 'Styles', 'liteforge-site-tools' ) }:`,
			...info.rows.map( ( row ) => `- ${ row.label }: ${ row.value }${ row.sources.map( ( s ) => ` [${ [ s.sides, s.written, s.from, s.selector, s.extra ].filter( Boolean ).join( '; ' ) }]` ).join( '' ) }` ),
		].join( '\n' );
	}

	/** Copies the summary, or shows it for copying by hand where the browser does not allow it. */
	async function copy( el, after ) {
		const text = summary( el );
		try {
			await navigator.clipboard.writeText( text );
			live.textContent = '';
			after.textContent = __( 'Copied.', 'liteforge-site-tools' );
			live.textContent = after.textContent;
		} catch {
			const area = h( 'textarea', { readonly: true, 'aria-label': __( 'Summary', 'liteforge-site-tools' ) } );
			area.value = text;
			after.replaceChildren( __( 'The browser did not allow copying. Select the text and copy it.', 'liteforge-site-tools' ), area );
			area.focus();
			area.select();
		}
	}

	/** Fills the panel for an element, or with instructions when nothing is selected. */
	function render( el ) {
		if ( ! el ) {
			body.replaceChildren(
				h( 'h2', { tabindex: '-1' }, picking ? __( 'Point at a part of the page and click', 'liteforge-site-tools' ) : __( 'Inspecting is paused', 'liteforge-site-tools' ) ),
				h( 'p', { class: 'note' }, picking
					? __( 'Links and buttons on the page do nothing while you inspect. Keyboard: Tab for the next element, arrow keys for the element around, inside or beside it, Enter to select, Escape to pause.', 'liteforge-site-tools' )
					: __( 'The page works as usual.', 'liteforge-site-tools' ) ),
				/* translators: %s: List of shortcodes. */
				...( data.loose.length ? [ h( 'p', { class: 'note' }, sprintf( __( 'These shortcodes printed only text, so their place on the page cannot be shown: %s', 'liteforge-site-tools' ), data.loose.map( ( s ) => `[${ s }]` ).join( ', ' ) ) ) ] : [] )
			);
			return;
		}
		const steps = about.chain( el );
		const { lines, makers } = facts( el, steps );
		const edits = about.edits( el, steps );
		const after = h( 'div', { class: 'note' } );
		const ways = { up: __( 'Around', 'liteforge-site-tools' ), down: __( 'Inside', 'liteforge-site-tools' ), left: __( 'Previous', 'liteforge-site-tools' ), right: __( 'Next', 'liteforge-site-tools' ) };
		const styles = h( 'details', { ontoggle: () => {
			if ( styles.open && styles.children.length === 1 ) styles.append( ...styleView( explain( el, about.sheet ), h ) );
		} }, h( 'summary', {}, __( 'Styles: where color, font, size and spacing come from', 'liteforge-site-tools' ) ) );
		body.replaceChildren(
			h( 'h2', { tabindex: '-1' }, title( el ) ),
			h( 'p', { class: 'note' }, h( 'code', {}, selectorOf( el ) ) ),
			h( 'div', { class: 'row', role: 'group', 'aria-label': __( 'Select another element', 'liteforge-site-tools' ) }, Object.entries( ways ).map( ( [ way, text ] ) => h( 'button', { type: 'button', 'data-way': way, disabled: ! step( el, way ), onclick: () => move( way, true ) }, text ) ) ),
			h( 'h3', {}, __( 'Where it lives', 'liteforge-site-tools' ) ),
			...lines.map( ( text ) => h( 'p', {}, text ) ),
			h( 'div', { class: 'row edits' }, edits.length ? edits.map( ( l ) => h( 'a', { href: l.url }, l.text ) ) : h( 'p', { class: 'note' }, __( 'There is no screen where this can be edited.', 'liteforge-site-tools' ) ) ),
			...( makers.length ? [ h( 'h3', {}, __( 'Made by', 'liteforge-site-tools' ) ), ...makers.map( ( text ) => h( 'p', {}, text ) ) ] : [] ),
			h( 'h3', {}, __( 'From the page down to this part', 'liteforge-site-tools' ) ),
			h( 'ol', { class: 'chain' }, steps.map( ( s, i ) => {
				const first = s.kind === 'block' || s.kind === 'shortcode' ? map.first( s.id ) : null;
				return h( 'li', { style: `--depth:${ Math.min( i, 12 ) }` },
					first && first.isConnected && first !== el ? h( 'button', { type: 'button', class: 'link', onclick: () => { first.scrollIntoView( { block: 'nearest', behavior: 'instant' } ); pin( first, true ); } }, s.text ) : s.text,
					s.edit && [ ' ', h( 'a', { href: s.edit, 'aria-label': `${ __( 'Edit', 'liteforge-site-tools' ) } ${ s.text }` }, __( 'Edit', 'liteforge-site-tools' ) ) ]
				);
			} ) ),
			styles,
			h( 'details', {}, h( 'summary', {}, __( 'Scripts', 'liteforge-site-tools' ) ), h( 'p', { class: 'note' }, __( 'A page cannot list which scripts react to clicks or other actions on an element, so this is not shown. The developer tools of the browser can.', 'liteforge-site-tools' ) ) ),
			h( 'div', { class: 'row' },
				h( 'button', { type: 'button', onclick: () => copy( el, after ) }, __( 'Copy summary for a developer', 'liteforge-site-tools' ) ),
				h( 'button', { type: 'button', onclick: unpin }, __( 'Clear selection', 'liteforge-site-tools' ) )
			),
			after
		);
	}

	/** Reacts to keys while the page itself has the focus. */
	function onKey( e ) {
		const inside = e.target === host;
		if ( e.key === 'Escape' && ( inside || ! isOurs( e.target ) ) ) {
			e.preventDefault();
			e.stopImmediatePropagation();
			if ( pinned ) unpin();
			else stopPicking();
			return;
		}
		if ( inside || isOurs( e.target ) || e.ctrlKey || e.metaKey || e.altKey || e.isComposing ) return;
		const way = e.key === 'Tab' ? ( e.shiftKey ? 'back' : 'next' ) : { ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'left', ArrowRight: 'right' }[ e.key ];
		if ( ! way && e.key !== 'Enter' ) return;
		e.preventDefault();
		e.stopImmediatePropagation();
		if ( way ) move( way );
		else if ( current ) pin( current, true );
	}

	/** Covers an embedded page, because the browser does not report clicks inside it. */
	function cover( frame ) {
		const r = frame.getBoundingClientRect();
		shield.style.cssText = `left:${ r.left }px;top:${ r.top }px;width:${ r.width }px;height:${ r.height }px`;
		shield.onclick = () => pin( frame );
		shield.hidden = false;
	}

	/** Takes over pointer and keyboard. */
	function startPicking() {
		picking = new AbortController();
		const on = ( type, listener, passive = false ) => window.addEventListener( type, listener, { capture: true, passive, signal: picking.signal } );
		on( 'pointerover', ( e ) => {
			if ( isOurs( e.target ) ) return;
			const el = whole( e.target );
			if ( ! pinned ) show( el );
			if ( el.localName === 'iframe' ) cover( el );
		} );
		on( 'click', ( e ) => {
			// Clicks made by scripts are part of how the page works.
			if ( isOurs( e.target ) || ! e.isTrusted ) return;
			e.preventDefault();
			e.stopImmediatePropagation();
			pin( whole( e.target ) );
		} );
		for ( const type of STOP ) on( type, ( e ) => { if ( ! isOurs( e.target ) ) e.stopImmediatePropagation(); }, true );
		for ( const type of PREVENT ) on( type, ( e ) => {
			if ( isOurs( e.target ) || ! e.isTrusted ) return;
			e.preventDefault();
			e.stopImmediatePropagation();
		} );
		on( 'keydown', onKey );
		pause.textContent = __( 'Pause and use the page', 'liteforge-site-tools' );
		render( pinned ? current : null );
		place();
	}

	/** Gives pointer and keyboard back to the page. */
	function stopPicking() {
		picking?.abort();
		picking = null;
		pinned = false;
		current = null;
		shield.hidden = true;
		pause.textContent = __( 'Inspect again', 'liteforge-site-tools' );
		render( null );
		place();
		live.textContent = __( 'Inspecting is paused', 'liteforge-site-tools' );
	}

	let queued = 0;
	/** Follows the element when the page moves, at most once per frame. */
	const follow = () => {
		shield.hidden = true;
		queued ||= requestAnimationFrame( () => { queued = 0; place(); } );
	};
	window.addEventListener( 'scroll', follow, { capture: true, passive: true } );
	window.addEventListener( 'resize', follow );
	shield.addEventListener( 'pointerleave', () => { shield.hidden = true; } );
	startPicking();
}

const data = window.lfstInspector;
delete window.lfstInspector;
// A page shown inside another one, such as a preview, is left alone.
if ( data && window.self === window.top && ! document.getElementById( 'lfst-inspector' ) ) start( data );
