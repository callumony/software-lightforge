/** Fixes on every page: outline of the selected element, less movement, and a warning for new tabs. */
const { focus, motion, newTab } = window.lfstAccessibilityFixes || {};
const MARK = 'data-lfst-outline';

/** Whether the browser draws no outline around the selected element. */
function hasNoOutline( element ) {
	const style = getComputedStyle( element );
	return style.outlineStyle === 'none' || parseFloat( style.outlineWidth ) === 0 || /^(transparent|rgba\(.*, 0\))$/.test( style.outlineColor );
}

/** Adds the outline when somebody uses the keyboard and the design has removed it. */
function showFocus( { target } ) {
	// An element with tabindex -1 is selected by a script, such as the content after a skip link.
	if ( target instanceof Element && target.matches( ':focus-visible:not([tabindex="-1"])' ) && hasNoOutline( target ) ) target.setAttribute( MARK, '' );
}

/** Stops videos that start by themselves. The visitor can still start them. */
function stopVideos() {
	for ( const video of document.querySelectorAll( 'video[autoplay]' ) ) {
		video.autoplay = false;
		video.pause();
		if ( ! video.closest( '.wp-block-cover' ) ) video.controls = true;
	}
}

/** Adds the warning to a link, unless its text has one. */
function warn( link ) {
	const label = link.getAttribute( 'aria-label' );
	const words = newTab.replace( /[()]/g, '' );
	if ( `${ label || '' } ${ link.textContent } ${ link.title }`.toLowerCase().includes( words.toLowerCase() ) || /new (tab|window)/i.test( `${ label || '' } ${ link.textContent }` ) ) return;
	if ( label ) link.setAttribute( 'aria-label', `${ label } ${ newTab }` );
	if ( link.textContent.trim() && ! link.querySelector( 'img, svg, picture, video' ) ) {
		const sign = document.createElement( 'span' );
		sign.className = 'lfst-new-tab-sign';
		sign.setAttribute( 'aria-hidden', 'true' );
		sign.textContent = '\u2197\uFE0E';
		link.append( sign );
	}
	const text = document.createElement( 'span' );
	text.className = 'lfst-new-tab-text';
	text.textContent = ` ${ newTab }`;
	link.append( text );
}

if ( focus ) {
	document.addEventListener( 'focusin', showFocus );
	document.addEventListener( 'focusout', ( { target } ) => target instanceof Element && target.removeAttribute( MARK ) );
}
if ( motion ) {
	const less = window.matchMedia( '(prefers-reduced-motion: reduce)' );
	if ( less.matches ) stopVideos();
	less.addEventListener( 'change', () => less.matches && stopVideos() );
}
if ( newTab ) document.querySelectorAll( 'a[href][target="_blank"]' ).forEach( warn );
