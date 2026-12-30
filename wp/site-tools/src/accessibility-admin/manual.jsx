/* @jsxRuntime classic */
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, Spinner, TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { call } from './api.js';

const STATES = {
	open: __( 'Not checked', 'liteforge-site-tools' ),
	pass: __( 'Passes', 'liteforge-site-tools' ),
	fail: __( 'Fails', 'liteforge-site-tools' ),
	none: __( 'Does not apply', 'liteforge-site-tools' ),
};
const OPTIONS = Object.entries( STATES ).map( ( [ value, label ] ) => ( { value, label } ) );

/** One check with its instructions and the result. */
function Item( { item, onSaved } ) {
	const [ state, setState ] = useState( item.state );
	const [ note, setNote ] = useState( item.note );
	const [ busy, setBusy ] = useState( false );
	const [ message, setMessage ] = useState( null );
	const isChanged = state !== item.state || note !== item.note;
	const save = async ( event ) => {
		event.preventDefault();
		setBusy( true );
		try {
			const items = await call( '/manual', { id: item.id, state, note } );
			// The server tidies the note.
			setNote( items.find( ( one ) => one.id === item.id ).note );
			onSaved( items );
			setMessage( { status: 'success', text: __( 'Saved.', 'liteforge-site-tools' ) } );
		} catch ( e ) {
			setMessage( { status: 'error', text: e.message } );
		}
		setBusy( false );
	};
	return (
		<li>
			<details>
				<summary>
					<strong>{ item.title }</strong>{ ' ' }
					<span className={ `lfst-level ${ item.state === 'fail' ? 'is-problem' : '' }` }>{ STATES[ item.state ] }</span>
				</summary>
				<div className="lfst-a11y-test">
					<p>{ item.how }</p>
					{ item.rule && <p className="description">WCAG { item.rule }</p> }
					<form onSubmit={ save }>
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Result', 'liteforge-site-tools' ) } value={ state } options={ OPTIONS } onChange={ setState } />
						<TextareaControl __nextHasNoMarginBottom label={ __( 'Note', 'liteforge-site-tools' ) } help={ __( 'For yourself: which pages you tried and what has to change. It is not published.', 'liteforge-site-tools' ) } maxLength={ 2000 } rows={ 3 } value={ note } onChange={ setNote } />
						<div className="lfst-a11y-row">
							<Button variant="secondary" type="submit" isBusy={ busy } disabled={ busy || ( ! isChanged && !! item.when ) } accessibleWhenDisabled>{ __( 'Save the result', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { item.title }</span></Button>
							{ item.when && <span className="description">{ sprintf( /* translators: 1: name of a person, 2: date and time. */ __( 'Last saved by %1$s on %2$s', 'liteforge-site-tools' ), item.who, item.when ) }</span> }
						</div>
					</form>
					{ message && <Notice status={ message.status } onRemove={ () => setMessage( null ) }>{ message.text }</Notice> }
				</div>
			</details>
		</li>
	);
}

/** Checks that a program cannot do. */
export function Manual() {
	const [ items, setItems ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		let here = true;
		call( '/manual' ).then( ( found ) => here && setItems( found ), ( e ) => here && setError( e.message ) );
		return () => { here = false; };
	}, [] );
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	if ( ! items ) return <Spinner />;
	const count = ( state ) => items.filter( ( item ) => item.state === state ).length;
	const groups = [ ...new Set( items.map( ( item ) => item.group ) ) ];
	return (
		<>
			<p>{ __( 'A program cannot judge these. Try each one on your most important pages: the home page, the contact page, and every page with a form, a menu, a video or a shop. Do it again after a new design.', 'liteforge-site-tools' ) }</p>
			<p role="status">{ sprintf( /* translators: 1 to 4: number of checks. */ __( 'Not checked: %1$d. Passes: %2$d. Fails: %3$d. Does not apply: %4$d.', 'liteforge-site-tools' ), count( 'open' ), count( 'pass' ), count( 'fail' ), count( 'none' ) ) }</p>
			{ groups.map( ( group ) => (
				<section key={ group }>
					<h3>{ group }</h3>
					<ul className="lfst-a11y-list">{ items.filter( ( item ) => item.group === group ).map( ( item ) => <Item key={ item.id } item={ item } onSaved={ setItems } /> ) }</ul>
				</section>
			) ) }
		</>
	);
}
