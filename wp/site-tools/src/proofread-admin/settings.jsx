/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ruleName, unsupported } from '../proofread-engine/labels.jsx';

const { SettingsForm } = window.lfst;

/** Settings, and the rules somebody turned off from the editor. */
export function Settings( props ) {
	const [ options, setOptions ] = useState( null );
	const [ error, setError ] = useState( '' );
	const { saving } = props;
	useEffect( () => {
		if ( ! saving ) apiFetch( { path: '/liteforge/v1/proofread/words' } ).then( ( found ) => setOptions( found.options ), ( problem ) => setError( problem.message ) );
	}, [ saving ] );
	const use = async ( rule ) => {
		try {
			const { ignoredRules } = await apiFetch( { path: '/liteforge/v1/proofread/rules', method: 'POST', data: { rule, ignored: false } } );
			setOptions( { ...options, ignoredRules } );
		} catch ( problem ) {
			setError( problem.message );
		}
	};
	return (
		<>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			{ options && ! options.variant && <Notice status="info" isDismissible={ false }>{ unsupported( options.language ) }</Notice> }
			<SettingsForm { ...props } />
			<h2>{ __( 'Ignored rules', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'Rules that somebody chose to ignore in the editor. They are ignored for everybody.', 'liteforge-site-tools' ) }</p>
			{ options && ! options.ignoredRules.length && <p>{ __( 'No rules are ignored.', 'liteforge-site-tools' ) }</p> }
			{ options?.ignoredRules.length > 0 && (
				<ul className="lfst-proofread-list">
					{ options.ignoredRules.map( ( rule ) => (
						<li key={ rule }>{ ruleName( rule ) } <Button variant="link" onClick={ () => use( rule ) } aria-label={ sprintf( /* translators: %s: name of a rule. */ __( 'Use again: %s', 'liteforge-site-tools' ), ruleName( rule ) ) }>{ __( 'Use again', 'liteforge-site-tools' ) }</Button></li>
					) ) }
				</ul>
			) }
		</>
	);
}
