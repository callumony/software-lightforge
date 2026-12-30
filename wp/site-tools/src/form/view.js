/**
 * Sends forms in the background and shows the result in place. Without this script the browser posts the form itself.
 */
const FIELD = '.wp-block-liteforge-form-field';

const post = ( url, body ) => fetch( url, { method: 'POST', body, headers: { Accept: 'application/json' } } );
const pause = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

function controls( form, name ) {
	return [ ...form.elements ].filter( ( el ) => el.name === name || el.name === `${ name }[]` );
}

function describe( el, id, on ) {
	const ids = ( el.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( ( x ) => x && x !== id );
	if ( on ) ids.push( id );
	if ( ids.length ) el.setAttribute( 'aria-describedby', ids.join( ' ' ) );
	else el.removeAttribute( 'aria-describedby' );
}

function clearErrors( form ) {
	form.querySelectorAll( '.lfst-field-error' ).forEach( ( p ) => {
		p.closest( FIELD )?.querySelectorAll( '[aria-invalid]' ).forEach( ( el ) => {
			el.removeAttribute( 'aria-invalid' );
			describe( el, p.id, false );
		} );
		p.remove();
	} );
}

function showErrors( form, errors ) {
	let first;
	for ( const [ name, message ] of Object.entries( errors ) ) {
		const els = controls( form, name );
		const field = els[ 0 ]?.closest( FIELD );
		if ( ! field ) continue;
		const p = document.createElement( 'p' );
		p.className = 'lfst-field-error';
		p.id = `${ els[ 0 ].id }-error`;
		p.textContent = message;
		field.append( p );
		els.forEach( ( el ) => {
			el.setAttribute( 'aria-invalid', 'true' );
			describe( el, p.id, true );
		} );
		if ( ! first || ( els[ 0 ].compareDocumentPosition( first ) & Node.DOCUMENT_POSITION_FOLLOWING ) ) first = els[ 0 ];
	}
	first?.focus();
}

function setup( form ) {
	const config = JSON.parse( form.dataset.lfstForm );
	const status = form.querySelector( '.lfst-form-status' );
	const input = form.querySelector( '[name="lfst_token"]' );
	const pageToken = input.value;
	let pending = null;
	let busy = false;

	const say = ( text, state ) => {
		status.textContent = text;
		if ( state ) status.dataset.state = state;
		else delete status.dataset.state;
	};

	// The token in the page may come from a cache. A fresh one is fetched when the visitor starts using the form.
	const freshToken = () => {
		pending = pending || post( config.token, new URLSearchParams( { lfst_token: pageToken } ) )
			.then( ( r ) => ( r.ok ? r.json() : Promise.reject() ) )
			.then( ( { token, wait } ) => ( { token, ready: Date.now() + wait * 1000 } ) )
			.catch( () => { pending = null; return { token: pageToken, ready: 0 }; } );
		return pending;
	};

	const tooLarge = () => Object.fromEntries( [ ...form.elements ].filter( ( el ) => el.type === 'file' && [ ...el.files ].some( ( f ) => f.size > config.maxBytes ) ).map( ( el ) => [ el.name, config.tooLarge ] ) );

	const send = async ( retry = true ) => {
		const { token, ready } = await freshToken();
		await pause( Math.max( 0, ready - Date.now() ) );
		input.value = token;
		const response = await post( config.submit, new FormData( form ) );
		const body = await response.json().catch( () => ( {} ) );
		if ( body.code === 'lfst_token' && retry ) {
			pending = null;
			return send( false );
		}
		return { body, code: response.status };
	};

	form.noValidate = true;
	form.addEventListener( 'focusin', freshToken, { once: true } );
	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		if ( busy ) return;
		clearErrors( form );
		const oversized = tooLarge();
		if ( Object.keys( oversized ).length ) {
			say( '' );
			showErrors( form, oversized );
			return;
		}
		busy = true;
		form.setAttribute( 'aria-busy', 'true' );
		say( config.sending );
		try {
			const { body, code } = await send();
			if ( body.code === 'sent' ) {
				pending = null;
				form.reset();
				form.dispatchEvent( new CustomEvent( 'lfst:form-success', { bubbles: true, detail: { formId: config.formId } } ) );
				say( body.message, 'success' );
				if ( body.redirect ) window.location.assign( body.redirect );
			} else if ( String( body.code ).startsWith( 'lfst_' ) ) {
				say( body.message, 'error' );
				showErrors( form, body.errors || {} );
			} else if ( [ 401, 403, 404, 405 ].includes( code ) ) {
				// A security plugin or firewall blocks the REST API. The ordinary form post does not need it.
				HTMLFormElement.prototype.submit.call( form );
			} else {
				say( config.error, 'error' );
			}
		} catch {
			say( config.error, 'error' );
		}
		busy = false;
		form.removeAttribute( 'aria-busy' );
	} );
}

document.querySelectorAll( 'form[data-lfst-form]' ).forEach( setup );
