/* @jsxRuntime classic */
import { speak } from '@wordpress/a11y';
import { Button, SelectControl, TextControl } from '@wordpress/components';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const { Field } = window.lfst;
const data = window.lfstChecklistAdmin;

const LEVELS = [
	{ value: 'must', label: __( 'Must have', 'liteforge-site-tools' ) },
	{ value: 'nice', label: __( 'Nice to have', 'liteforge-site-tools' ) },
	{ value: 'off', label: __( 'Off', 'liteforge-site-tools' ) },
];

const KINDS = [
	{ value: 'tick', label: __( 'Item to tick by hand', 'liteforge-site-tools' ) },
	{ value: 'contains', label: __( 'Text must be on the page', 'liteforge-site-tools' ) },
	{ value: 'excludes', label: __( 'Text must not be on the page', 'liteforge-site-tools' ) },
];

/** Completes the saved list with checks that were not there yet. Mirrors Checks::items() in PHP. */
function complete( saved ) {
	const defaults = ( id, item ) => {
		const { levels = {}, options = {} } = data.checks[ id ] || {};
		const values = Object.fromEntries( Object.entries( options ).map( ( [ name, schema ] ) => [ name, schema.default ] ) );
		return { ...item, id, levels: { ...levels, ...item.levels }, options: { ...values, ...item.options } };
	};
	const known = saved.map( ( item ) => item.id );
	return [
		...saved.map( ( item ) => defaults( item.id, item ) ),
		...Object.keys( data.checks ).filter( ( id ) => ! known.includes( id ) ).map( ( id ) => defaults( id, { kind: 'check' } ) ),
	];
}

/** Limits of a built-in check, or name and text of an own one. */
function Details( { item, title, onChange, onRemove } ) {
	const options = Object.entries( data.checks[ item.id ]?.options || {} );
	const own = item.kind !== 'check';
	if ( ! own && ! options.length ) return null;
	return (
		<details>
			<summary>{ own ? __( 'Change or delete', 'liteforge-site-tools' ) : __( 'Limits', 'liteforge-site-tools' ) }<span className="screen-reader-text"> { title }</span></summary>
			<div className="lfst-form">
				{ options.map( ( [ name, schema ] ) => <Field key={ name } name={ name } schema={ schema } value={ item.options[ name ] } onChange={ ( value ) => onChange( { options: { ...item.options, [ name ]: value } } ) } /> ) }
				{ own && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name', 'liteforge-site-tools' ) } maxLength={ 200 } value={ item.label } onChange={ ( label ) => onChange( { label } ) } /> }
				{ own && item.kind !== 'tick' && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Text to look for', 'liteforge-site-tools' ) } maxLength={ 200 } value={ item.text } onChange={ ( text ) => onChange( { text } ) } /> }
				{ own && <Button variant="secondary" isDestructive onClick={ onRemove }>{ __( 'Delete this check', 'liteforge-site-tools' ) }</Button> }
			</div>
		</details>
	);
}

/** Form for a check of the owner's own. */
function NewCheck( { typeName, onAdd } ) {
	const [ kind, setKind ] = useState( 'tick' );
	const [ label, setLabel ] = useState( '' );
	const [ text, setText ] = useState( '' );
	const add = ( event ) => {
		event.preventDefault();
		onAdd( { id: `own-${ Math.random().toString( 36 ).slice( 2, 12 ) }`, kind, label: label.trim(), text: text.trim(), options: {} } );
		setLabel( '' );
		setText( '' );
	};
	return (
		<form className="lfst-checks-new" onSubmit={ add }>
			<h2>{ __( 'Add your own check', 'liteforge-site-tools' ) }</h2>
			<div className="lfst-checks-row">
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Kind', 'liteforge-site-tools' ) } value={ kind } options={ KINDS } onChange={ setKind } />
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name', 'liteforge-site-tools' ) } placeholder={ kind === 'tick' ? __( 'Prices checked by Sam', 'liteforge-site-tools' ) : '' } maxLength={ 200 } value={ label } onChange={ setLabel } />
				{ kind !== 'tick' && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Text to look for', 'liteforge-site-tools' ) } maxLength={ 200 } value={ text } onChange={ setText } /> }
				<Button __next40pxDefaultSize variant="secondary" type="submit" disabled={ ! label.trim() || ( kind !== 'tick' && ! text.trim() ) }>{ __( 'Add check', 'liteforge-site-tools' ) }</Button>
			</div>
			<p className="description">{ kind === 'tick' ? __( 'The author ticks it on each page before publishing.', 'liteforge-site-tools' ) : __( 'Finds the exact text in the title or on the page. Capitals make no difference.', 'liteforge-site-tools' ) } { sprintf( /* translators: %s: content type, such as Posts. */ __( 'It starts as a must-have for %s. Choose another content type above to turn it on there too.', 'liteforge-site-tools' ), typeName ) }</p>
		</form>
	);
}

/** List of checks with a level for each content type. */
export function Checks( { settings, setSettings, save, saving } ) {
	const [ type, setType ] = useState( data.types[ 0 ]?.value );
	const [ moved, setMoved ] = useState( null );
	const list = useRef();
	const items = useMemo( () => complete( settings.checks ), [ settings.checks ] );
	// Checks of a feature that is off now stay in the list, but there is nothing to show.
	const shown = items.filter( ( item ) => item.kind !== 'check' || data.checks[ item.id ] );
	const set = ( checks ) => setSettings( { ...settings, checks } );
	const change = ( id, values ) => set( items.map( ( item ) => ( item.id === id ? { ...item, ...values } : item ) ) );
	const titleOf = ( item ) => data.checks[ item.id ]?.title || item.label;
	const move = ( index, step ) => {
		const next = [ ...items ];
		const from = next.indexOf( shown[ index ] );
		const to = next.indexOf( shown[ index + step ] );
		next.splice( to, 0, ...next.splice( from, 1 ) );
		set( next );
		setMoved( { id: shown[ index ].id, step } );
		/* translators: 1: name of a check, 2: position, 3: number of checks. */
		speak( sprintf( __( '%1$s is now number %2$d of %3$d.', 'liteforge-site-tools' ), titleOf( shown[ index ] ), index + step + 1, shown.length ) );
	};
	useEffect( () => {
		if ( ! moved ) return;
		// Moving an element takes the focus away. At either end only the other button still works.
		const buttons = [ ...list.current.querySelectorAll( `[data-check="${ moved.id }"] .lfst-checks-move button` ) ];
		( moved.step < 0 ? buttons : buttons.reverse() ).find( ( button ) => ! button.disabled )?.focus();
	}, [ moved ] );
	const remove = ( item ) => {
		/* translators: %s: name of a check. */
		// eslint-disable-next-line no-alert
		if ( window.confirm( sprintf( __( 'Delete “%s”? It is gone after you save.', 'liteforge-site-tools' ), titleOf( item ) ) ) ) set( items.filter( ( other ) => other.id !== item.id ) );
	};
	const name = data.types.find( ( t ) => t.value === type )?.label;
	return (
		<>
			<p>{ __( 'Must-haves stop publishing until they are done or the author chooses to publish anyway. Nice-to-haves are only shown as suggestions.', 'liteforge-site-tools' ) }</p>
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Levels for', 'liteforge-site-tools' ) } help={ __( 'Each content type has its own levels. Order and limits are the same for all.', 'liteforge-site-tools' ) } value={ type } options={ data.types } onChange={ setType } />
			<ol className="lfst-checks-list" ref={ list }>
				{ shown.map( ( item, index ) => {
					const title = titleOf( item );
					return (
						<li key={ item.id } data-check={ item.id }>
							<div className="lfst-checks-item">
								<div className="lfst-checks-name">
									<strong>{ title }</strong>
									<div className="description">{ data.checks[ item.id ]?.help || KINDS.find( ( kind ) => kind.value === item.kind )?.label }</div>
								</div>
								<SelectControl
									__nextHasNoMarginBottom
									__next40pxDefaultSize
									hideLabelFromVision
									/* translators: 1: name of a check, 2: content type. */
									label={ sprintf( __( '%1$s, level for %2$s', 'liteforge-site-tools' ), title, name ) }
									value={ item.levels[ type ] || 'off' }
									options={ LEVELS }
									onChange={ ( level ) => change( item.id, { levels: { ...item.levels, [ type ]: level } } ) }
								/>
								<div className="lfst-checks-move">
									<Button icon="arrow-up-alt2" size="compact" disabled={ index === 0 } onClick={ () => move( index, -1 ) } label={ sprintf( /* translators: %s: name of a check. */ __( 'Move up: %s', 'liteforge-site-tools' ), title ) } />
									<Button icon="arrow-down-alt2" size="compact" disabled={ index === shown.length - 1 } onClick={ () => move( index, 1 ) } label={ sprintf( /* translators: %s: name of a check. */ __( 'Move down: %s', 'liteforge-site-tools' ), title ) } />
								</div>
							</div>
							<Details item={ item } title={ title } onChange={ ( values ) => change( item.id, values ) } onRemove={ () => remove( item ) } />
						</li>
					);
				} ) }
			</ol>
			<NewCheck typeName={ name } onAdd={ ( item ) => set( [ { ...item, levels: { [ type ]: 'must' } }, ...items ] ) } />
			<Button variant="primary" isBusy={ saving } disabled={ saving } onClick={ save }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
		</>
	);
}
