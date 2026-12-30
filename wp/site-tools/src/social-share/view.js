async function copyText( text ) {
	try {
		await navigator.clipboard.writeText( text );
		return true;
	} catch {
		// The clipboard API is missing on http sites and can be refused.
		const field = document.createElement( 'textarea' );
		const focused = document.activeElement;
		field.value = text;
		field.style.cssText = 'position:fixed;opacity:0';
		document.body.append( field );
		field.select();
		const copied = document.execCommand( 'copy' );
		field.remove();
		focused?.focus();
		return copied;
	}
}

for ( const root of document.querySelectorAll( '.wp-block-liteforge-share[data-url]' ) ) {
	const { url, title, copy, copied, failed } = root.dataset;
	const status = root.querySelector( '.lfst-share__status' );
	const copyLink = async () => {
		status.textContent = '';
		const done = await copyText( url );
		status.textContent = done ? copied : failed.replace( '%s', url );
	};
	const copyButton = root.querySelector( '[data-lfst-share="copy"]' );
	const shareButton = root.querySelector( '[data-lfst-share="native"]' );
	if ( copyButton ) {
		copyButton.addEventListener( 'click', copyLink );
		copyButton.closest( 'li' ).hidden = false;
	}
	if ( shareButton && navigator.share ) {
		shareButton.addEventListener( 'click', () => navigator.share( { title, url } ).catch( ( e ) => e.name !== 'AbortError' && copyLink() ) );
		shareButton.closest( 'li' ).hidden = false;
	} else if ( shareButton && ! copyButton ) {
		shareButton.querySelector( '.lfst-share__name' ).textContent = copy;
		shareButton.addEventListener( 'click', copyLink );
		shareButton.closest( 'li' ).hidden = false;
	}
}
