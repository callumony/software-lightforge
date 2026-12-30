/** Lets a visitor close the sample block for this visit. WordPress loads this file only on pages with the block. */
document.querySelectorAll( '.wp-block-liteforge-sample-offer > button' ).forEach( ( button ) => {
	button.hidden = false;
	button.addEventListener( 'click', () => button.parentElement.remove() );
} );
