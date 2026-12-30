/* Fills the "Used for" column of the plugin list. Notes can be edited in place. */
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

const make = ( tag, props = {}, ...children ) => { const e = Object.assign( document.createElement( tag ), props ); e.append( ...children ); return e; };

/** Shows the owner's note, or what was measured, or that nothing visible uses the plugin. */
function show( cell, own, found ) {
	const text = cell.querySelector( '.lfst-used-text' );
	text.textContent = own || found || ( cell.dataset.active ? __( 'Nothing found on published pages. It may work in the background.', 'liteforge-site-tools' ) : __( 'Switched off, so not used.', 'liteforge-site-tools' ) );
	text.classList.toggle( 'is-quiet', ! own && ! found );
}

/** Replaces the line with a field, and saves it with Enter or the button. */
function edit( cell, notes, found, button ) {
	const { file, name } = cell.dataset;
	/* translators: %s: plugin name. */
	const input = make( 'input', { type: 'text', value: notes[ file ] || '', maxLength: 200, placeholder: found[ file ] || __( 'For example: newsletter sign-up in the footer', 'liteforge-site-tools' ), ariaLabel: sprintf( __( 'What is %s used for?', 'liteforge-site-tools' ), name ) } );
	const error = make( 'p', { className: 'lfst-used-error', role: 'alert' } );
	const save = make( 'button', { type: 'button', className: 'button button-small', textContent: __( 'Save', 'liteforge-site-tools' ) } );
	const cancel = make( 'button', { type: 'button', className: 'button-link', textContent: __( 'Cancel', 'liteforge-site-tools' ) } );
	const form = make( 'div', { className: 'lfst-used-form' }, input, save, cancel, error );
	const close = () => { form.remove(); cell.querySelector( '.lfst-used-text' ).hidden = false; button.hidden = false; button.focus(); };
	const send = async () => {
		save.disabled = true;
		try {
			notes[ file ] = ( await apiFetch( { path: '/liteforge/v1/plugins/notes', method: 'POST', data: { file, note: input.value } } ) ).note;
			show( cell, notes[ file ], found[ file ] );
			close();
		} catch ( e ) {
			error.textContent = e.message;
			save.disabled = false;
		}
	};
	save.addEventListener( 'click', send );
	cancel.addEventListener( 'click', close );
	input.addEventListener( 'keydown', ( e ) => { if ( e.key === 'Enter' ) { e.preventDefault(); send(); } else if ( e.key === 'Escape' ) close(); } );
	cell.querySelector( '.lfst-used-text' ).hidden = true;
	button.hidden = true;
	cell.append( form );
	input.focus();
}

/** Loads the notes and prepares every row. */
async function start() {
	const cells = [ ...document.querySelectorAll( '.lfst-used' ) ];
	if ( ! cells.length ) return;
	const { notes, found } = await apiFetch( { path: '/liteforge/v1/plugins/notes' } );
	for ( const cell of cells ) {
		const { file, name } = cell.dataset;
		show( cell, notes[ file ], found[ file ] );
		/* translators: %s: plugin name. */
		const button = make( 'button', { type: 'button', className: 'button-link lfst-used-edit', textContent: __( 'Edit', 'liteforge-site-tools' ), ariaLabel: sprintf( __( 'Edit what %s is used for', 'liteforge-site-tools' ), name ) } );
		button.addEventListener( 'click', () => edit( cell, notes, found, button ) );
		cell.append( ' ', button );
	}
}
window.addEventListener( 'DOMContentLoaded', () => { start().catch( () => {} ); } );
