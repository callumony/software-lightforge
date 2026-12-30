/* @jsxRuntime classic */
import { Button } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { reason, ruleName, Sentence } from '../proofread-engine/labels.jsx';
import { addWord, data, ignore, ignoreRule, runCheck } from './check.js';
import { replaceText, showText } from './texts.js';

/** Most findings listed at a time. */
const LIMIT = 100;

/** One finding with everything that can be done about it. */
function Finding( { finding, onDone } ) {
	const [ busy, setBusy ] = useState( false );
	const { createErrorNotice, createWarningNotice } = useDispatch( noticesStore );
	const words = finding.kind === 'long' ? ruleName( finding.rule ) : finding.text.trim() || ruleName( finding.rule );
	const act = async ( task ) => {
		setBusy( true );
		try {
			await task();
			onDone();
		} catch ( error ) {
			createErrorNotice( error.message, { type: 'snackbar' } );
		}
		setBusy( false );
	};
	const replace = ( text ) => act( async () => {
		if ( ! replaceText( finding, text ) ) createWarningNotice( __( 'Nothing was replaced, because the text has changed or the block is locked.', 'liteforge-site-tools' ), { type: 'snackbar' } );
		await runCheck();
	} );
	// Without spelling there would be little left, so that rule can only be turned off in the settings.
	const isSpelling = finding.rule === 'lfst-spelling';
	return (
		<li className="lfst-proofread-finding">
			<Sentence finding={ finding } />
			<p>{ reason( finding ) }</p>
			{ finding.replacements.length > 0 && (
				<div className="lfst-proofread-row">
					{ finding.replacements.map( ( text ) => (
						<Button key={ text } size="small" variant="secondary" disabled={ busy } accessibleWhenDisabled onClick={ () => replace( text ) } aria-label={ sprintf( text.trim()
							/* translators: 1: words in the text, 2: suggestion. */
							? __( 'Replace “%1$s” with “%2$s”', 'liteforge-site-tools' )
							/* translators: 1: words in the text. */
							: finding.kind === 'spaces' ? __( 'Keep one space', 'liteforge-site-tools' ) : __( 'Remove “%1$s”', 'liteforge-site-tools' ), words, text ) }>
							{ text.trim() ? text : finding.kind === 'spaces' ? __( 'Keep one space', 'liteforge-site-tools' ) : __( 'Remove', 'liteforge-site-tools' ) }
						</Button>
					) ) }
				</div>
			) }
			<div className="lfst-proofread-row">
				<Button variant="link" onClick={ () => showText( finding ) } aria-label={ sprintf( /* translators: %s: words in the text. */ __( 'Show in the text: %s', 'liteforge-site-tools' ), words ) }>{ __( 'Show', 'liteforge-site-tools' ) }</Button>
				<Button variant="link" disabled={ busy } accessibleWhenDisabled onClick={ () => act( () => ignore( finding.key ) ) } aria-label={ sprintf( /* translators: %s: words in the text. */ __( 'Ignore here: %s', 'liteforge-site-tools' ), words ) }>{ __( 'Ignore here', 'liteforge-site-tools' ) }</Button>
				{ data.canManage && isSpelling && <Button variant="link" disabled={ busy } accessibleWhenDisabled onClick={ () => act( () => addWord( finding.text ) ) } aria-label={ sprintf( /* translators: %s: word. */ __( 'Add to the site dictionary: %s', 'liteforge-site-tools' ), words ) }>{ __( 'Add to dictionary', 'liteforge-site-tools' ) }</Button> }
				{ data.canManage && ! isSpelling && <Button variant="link" disabled={ busy } accessibleWhenDisabled onClick={ () => act( () => ignoreRule( finding.rule ) ) } aria-label={ sprintf( /* translators: %s: name of a rule. */ __( 'Ignore this rule on the whole site: %s', 'liteforge-site-tools' ), ruleName( finding.rule ) ) }>{ __( 'Ignore this rule everywhere', 'liteforge-site-tools' ) }</Button> }
			</div>
		</li>
	);
}

/** Findings under the block they belong to. */
export function Findings( { findings, onDone } ) {
	const groups = new Map();
	for ( const finding of findings.slice( 0, LIMIT ) ) {
		const owner = finding.clientId || finding.item;
		groups.set( owner, [ ...( groups.get( owner ) || [] ), finding ] );
	}
	const more = Math.max( 0, findings.length - LIMIT );
	return (
		<>
			{ [ ...groups ].map( ( [ owner, list ] ) => (
				<section key={ owner } className="lfst-proofread-block">
					<h3>{ list[ 0 ].place }</h3>
					<ul>{ list.map( ( finding ) => <Finding key={ finding.id } finding={ finding } onDone={ onDone } /> ) }</ul>
				</section>
			) ) }
			{ more > 0 && <p>{ sprintf( /* translators: %d: number of findings. */ _n( '%d more is shown once you have dealt with these.', '%d more are shown once you have dealt with these.', more, 'liteforge-site-tools' ), more ) }</p> }
		</>
	);
}
