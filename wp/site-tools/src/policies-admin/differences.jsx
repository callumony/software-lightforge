/* @jsxRuntime classic */
import { Button, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Places } from './site.jsx';

/** One difference with the ways to settle it. */
function Difference( { conflict, run, busy } ) {
	const [ note, setNote ] = useState( '' );
	const { id, text, where, fix, settled } = conflict;
	const settle = ( choice ) => run( '/settle', { id, choice, note } );
	return (
		<li>
			<p>{ text }</p>
			{ where.length > 0 && <Places where={ where } /> }
			{ settled ? (
				<div className="lfst-policies-row">
					<span>
						{ sprintf( /* translators: 1: name of a person, 2: date. */ __( 'Settled by %1$s on %2$s: the answer is right.', 'liteforge-site-tools' ), settled.name, settled.date ) }
						{ settled.note && ` ${ settled.note }` }
					</span>
					<Button variant="link" disabled={ busy } onClick={ () => settle( 'reopen' ) }>{ __( 'Open again', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { text }</span></Button>
				</div>
			) : (
				<>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Why your answer is right (optional)', 'liteforge-site-tools' ) } maxLength={ 500 } value={ note } onChange={ setNote } />
					<div className="lfst-policies-row">
						{ fix && <Button variant="primary" disabled={ busy } onClick={ () => settle( 'fix' ) }>{ fix }</Button> }
						<Button variant="secondary" disabled={ busy } onClick={ () => settle( 'keep' ) }>{ __( 'My answer is right', 'liteforge-site-tools' ) }</Button>
					</div>
				</>
			) }
		</li>
	);
}

/** Answers that do not match the site. */
export function Differences( { state, run, busy } ) {
	return (
		<>
			<p>{ __( 'Here your answers and the site say different things. You decide which one is right. If the site is wrong, change the site and read it again.', 'liteforge-site-tools' ) }</p>
			{ state.conflicts.length
				? <ul className="lfst-policies-cards">{ state.conflicts.map( ( conflict ) => <Difference key={ conflict.id } conflict={ conflict } run={ run } busy={ busy } /> ) }</ul>
				: <p>{ __( 'No differences found. Questions without an answer cannot be compared.', 'liteforge-site-tools' ) }</p> }
		</>
	);
}
