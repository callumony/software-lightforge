import { speak } from '@wordpress/a11y';

document.addEventListener( 'click', async ( event ) => {
	const button = event.target.closest( '[data-lfst-copy]' );
	if ( ! button ) return;
	const field = button.previousElementSibling;
	field.select();
	try {
		await navigator.clipboard.writeText( button.dataset.lfstCopy );
	} catch {
		// Without HTTPS there is no clipboard API. If this fails too, the text stays selected for copying by hand.
		if ( ! document.execCommand( 'copy' ) ) return;
	}
	const text = button.textContent;
	button.textContent = button.dataset.copied;
	speak( button.dataset.copied );
	setTimeout( () => { button.textContent = text; }, 2000 );
} );
