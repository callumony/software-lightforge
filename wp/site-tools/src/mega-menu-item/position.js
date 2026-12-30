const MARGIN = 8;

/** Places an open panel under its item, clamped to the viewport, and flips it upwards when there is more room above. */
export function positionPanel( item, panel ) {
	const view = item.ownerDocument.defaultView;
	const viewport = item.ownerDocument.documentElement.clientWidth;
	const full = item.classList.contains( 'is-width-full' );
	const margin = full ? 0 : MARGIN;
	const style = panel.style;
	style.setProperty( '--lfst-mm-max', `${ viewport - margin * 2 }px` );
	style.removeProperty( '--lfst-mm-max-h' );
	item.classList.remove( 'opens-up' );

	const rect = item.getBoundingClientRect();
	const width = full ? viewport : panel.offsetWidth;
	const rtl = view.getComputedStyle( item ).direction === 'rtl';
	const align = item.dataset.lfstAlign || 'start';
	let x = ( align === 'end' ) !== rtl ? rect.right - width : rect.left;
	if ( align === 'center' ) x = rect.left + ( rect.width - width ) / 2;
	x = Math.max( margin, Math.min( x, viewport - margin - width ) );
	style.setProperty( '--lfst-mm-x', `${ x - rect.left - item.clientLeft }px` );

	const below = view.innerHeight - rect.bottom;
	const up = panel.offsetHeight > below && rect.top > below;
	item.classList.toggle( 'opens-up', up );
	// A panel in a fixed or sticky header cannot be reached by scrolling the page, so it scrolls itself.
	for ( let el = item.parentElement; el; el = el.parentElement ) {
		if ( /fixed|sticky/.test( view.getComputedStyle( el ).position ) ) {
			style.setProperty( '--lfst-mm-max-h', `${ ( up ? rect.top : below ) - MARGIN }px` );
			break;
		}
	}
}
