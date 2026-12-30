import { positionPanel } from './position';

// Listeners are delegated from the document, so items added later (client-side navigation) work without setup.
const ITEM = '.lfst-mega';
const TOGGLE = '.lfst-mega__toggle';
const PANEL = '.lfst-mega__panel';
const OVERLAY = '.wp-block-navigation__responsive-container.is-menu-open';
const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]):not([type="hidden"]),select:not([disabled]),textarea:not([disabled]),summary,iframe,audio[controls],video[controls],[contenteditable="true"],[tabindex]:not([tabindex^="-"])';
const CLOSE_DELAY = 300;

const root = document.documentElement;
root.classList.add( 'lfst-mega-js' );
const canHover = window.matchMedia( '(hover: hover) and (pointer: fine)' );

/** Open items. The value records whether a click or key opened it (it then survives the mouse leaving) and where. */
const open = new Map();
let hovered = null;
let timer = 0;

const itemOf = ( node ) => node?.closest?.( ITEM ) || null;
const toggleOf = ( item ) => item.querySelector( TOGGLE );
const panelOf = ( item ) => item.querySelector( PANEL );
const inOverlay = ( item ) => !! item.closest( OVERLAY );
const focusables = ( node ) => [ ...node.querySelectorAll( FOCUSABLE ) ].filter( ( el ) => ( el.checkVisibility ? el.checkVisibility( { visibilityProperty: true } ) : el.offsetParent !== null ) );

function openItem( item, pinned ) {
	const toggle = toggleOf( item );
	if ( ! toggle ) return;
	const overlay = inOverlay( item );
	if ( ! overlay ) [ ...open.keys() ].forEach( ( other ) => ! other.contains( item ) && closeItem( other ) );
	open.set( item, { pinned: pinned || !! open.get( item )?.pinned, overlay } );
	item.classList.add( 'is-open' );
	toggle.setAttribute( 'aria-expanded', 'true' );
	if ( ! overlay ) positionPanel( item, panelOf( item ) );
}

function closeItem( item, returnFocus = false ) {
	if ( ! open.has( item ) ) return;
	const { pinned } = open.get( item );
	const active = document.activeElement;
	open.delete( item );
	const toggle = toggleOf( item );
	toggle?.setAttribute( 'aria-expanded', 'false' );
	// Safari does not focus a clicked button, so a pinned item may have focus on the body.
	if ( returnFocus && ( item.contains( active ) || ( pinned && active === document.body ) ) ) toggle?.focus();
	item.classList.remove( 'is-open', 'opens-up' );
}

document.addEventListener( 'click', ( event ) => {
	const toggle = event.target.closest?.( TOGGLE );
	const item = itemOf( toggle );
	if ( ! item ) return;
	clearTimeout( timer );
	// The first click on a panel that hover opened keeps it open instead of closing it under the pointer.
	if ( open.get( item )?.pinned ) closeItem( item );
	else openItem( item, true );
} );

document.addEventListener( 'pointerdown', ( event ) => {
	open.forEach( ( { overlay }, item ) => ! overlay && ! item.contains( event.target ) && closeItem( item ) );
}, true );

document.addEventListener( 'pointerover', ( event ) => {
	if ( event.pointerType !== 'mouse' || ! canHover.matches ) return;
	const item = itemOf( event.target );
	if ( item === hovered ) return;
	const left = hovered;
	hovered = item;
	clearTimeout( timer );
	const enters = item && item.dataset.lfstHover !== undefined && ! inOverlay( item ) && ! open.has( item );
	const leaves = left && open.has( left ) && ! open.get( left ).pinned && ! open.get( left ).overlay;
	if ( enters ) timer = setTimeout( () => openItem( item, false ), Number( item.dataset.lfstHover ) );
	else if ( leaves ) timer = setTimeout( () => ! left.contains( document.activeElement ) && closeItem( left ), CLOSE_DELAY );
} );
root.addEventListener( 'pointerleave', () => {
	const left = hovered;
	hovered = null;
	clearTimeout( timer );
	if ( left && open.has( left ) && ! open.get( left ).pinned ) timer = setTimeout( () => closeItem( left ), CLOSE_DELAY );
} );

document.addEventListener( 'focusout', ( event ) => {
	const item = itemOf( event.target );
	if ( item && open.has( item ) && ! open.get( item ).overlay && event.relatedTarget && ! item.contains( event.relatedTarget ) ) closeItem( item );
} );

document.addEventListener( 'keydown', ( event ) => {
	if ( event.altKey || event.ctrlKey || event.metaKey ) return;
	if ( event.key === 'Escape' ) {
		// Inside the core overlay, Escape belongs to the overlay dialog.
		[ ...open ].filter( ( [ , state ] ) => ! state.overlay ).forEach( ( [ item ] ) => closeItem( item, true ) );
		clearTimeout( timer );
		return;
	}
	if ( event.key !== 'ArrowDown' && event.key !== 'ArrowUp' ) return;
	const item = itemOf( event.target );
	if ( ! item || ! event.target.matches( 'a,button' ) || event.target.closest( '[role]' )?.closest( PANEL ) ) return;
	const panel = panelOf( item );
	if ( ! panel ) return;
	const down = event.key === 'ArrowDown';
	if ( panel.contains( event.target ) ) {
		const list = focusables( panel );
		const next = list[ list.indexOf( event.target ) + ( down ? 1 : -1 ) ] || ( down ? null : toggleOf( item ) );
		event.preventDefault();
		next?.focus();
	} else if ( down ) {
		event.preventDefault();
		openItem( item, true );
		focusables( panel )[ 0 ]?.focus();
	}
} );

// Core works out the last focusable element when the overlay opens, before any accordion is expanded, and would skip
// links revealed later. Overlays that contain mega menu items therefore wrap focus here.
document.addEventListener( 'keydown', ( event ) => {
	if ( event.key !== 'Tab' ) return;
	const overlay = event.target.closest?.( OVERLAY );
	if ( ! overlay?.querySelector( ITEM ) ) return;
	const list = focusables( overlay );
	const edge = event.shiftKey ? list[ 0 ] : list[ list.length - 1 ];
	event.stopPropagation();
	if ( document.activeElement === edge ) {
		event.preventDefault();
		( event.shiftKey ? list[ list.length - 1 ] : list[ 0 ] ).focus();
	}
}, true );

let viewportWidth = root.clientWidth;
window.addEventListener( 'resize', () => {
	if ( root.clientWidth === viewportWidth ) return;
	viewportWidth = root.clientWidth;
	open.forEach( ( { overlay }, item ) => {
		if ( overlay !== inOverlay( item ) ) closeItem( item );
		else if ( ! overlay ) positionPanel( item, panelOf( item ) );
	} );
} );
