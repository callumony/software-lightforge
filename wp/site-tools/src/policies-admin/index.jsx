/* @jsxRuntime classic */
import { speak } from '@wordpress/a11y';
import { Button, Notice, Spinner, TabPanel } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Answers } from './answers.jsx';
import { call } from './api.js';
import { Differences } from './differences.jsx';
import { Drafts } from './drafts.jsx';
import { Site } from './site.jsx';
import { Suggestions } from './suggestions.jsx';
import { Versions } from './versions.jsx';
import './index.css';

/** Says that the site or the answers no longer match the newest drafts, and offers new ones. */
function Changed( { state, run, busy } ) {
	const changes = [ ...new Set( state.policies.flatMap( ( policy ) => policy.changes ) ) ];
	const answers = state.policies.some( ( policy ) => ! policy.answered );
	if ( ! changes.length && ! answers ) return null;
	return (
		<Notice status="warning" isDismissible={ false }>
			<p>{ changes.length ? __( 'This site has changed since the newest drafts were made:', 'liteforge-site-tools' ) : __( 'Your answers have changed since the newest drafts were made.', 'liteforge-site-tools' ) }</p>
			{ changes.length > 0 && <ul className="lfst-policies-list">{ changes.map( ( change ) => <li key={ change }>{ change }</li> ) }</ul> }
			<p>{ __( 'Your pages have not been touched.', 'liteforge-site-tools' ) }</p>
			<Button variant="secondary" disabled={ busy } onClick={ () => run( '/drafts', {} ) }>{ __( 'Make new drafts', 'liteforge-site-tools' ) }</Button>
		</Notice>
	);
}

/** Screen of the policies. */
function Panel() {
	const [ state, setState ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	// Kept here, so changing tabs does not lose answers that are not saved yet.
	const [ edits, setEdits ] = useState( {} );
	const run = useCallback( async ( path, data ) => {
		setBusy( true );
		setNotice( null );
		let ok = true;
		try {
			const next = await call( path, data );
			setState( next );
			if ( next.message ) {
				setNotice( { status: 'success', text: next.message } );
				speak( next.message );
			}
		} catch ( error ) {
			ok = false;
			setNotice( { status: 'error', text: error.message } );
			speak( error.message, 'assertive' );
		}
		setBusy( false );
		return ok;
	}, [] );
	useEffect( () => { run(); }, [ run ] );
	const message = notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.text }</Notice>;
	if ( ! state ) return message || <Spinner />;
	const open = state.conflicts.filter( ( conflict ) => ! conflict.settled ).length;
	const tabs = [
		{ name: 'answers', title: __( 'Your answers', 'liteforge-site-tools' ) },
		{ name: 'site', title: __( 'What the site does', 'liteforge-site-tools' ) },
		{ name: 'differences', title: open ? sprintf( /* translators: %d: number of differences. */ __( 'Differences (%d)', 'liteforge-site-tools' ), open ) : __( 'Differences', 'liteforge-site-tools' ) },
		{ name: 'drafts', title: __( 'Drafts and pages', 'liteforge-site-tools' ) },
		{ name: 'versions', title: __( 'Versions', 'liteforge-site-tools' ) },
		{ name: 'suggestions', title: __( 'Suggestions', 'liteforge-site-tools' ) },
	];
	const props = { state, run, busy };
	return (
		<div className="lfst-policies">
			<Notice status="info" isDismissible={ false }>{ __( 'This helps you write drafts. It is not legal advice and cannot tell whether your site follows the law. Nothing is published for you.', 'liteforge-site-tools' ) }</Notice>
			<Changed { ...props } />
			{ message }
			<TabPanel className="lfst-policies-tabs" tabs={ tabs }>
				{ ( tab ) => (
					<div className="lfst-policies-tab">
						{ tab.name === 'answers' && <Answers { ...props } edits={ edits } setEdits={ setEdits } /> }
						{ tab.name === 'site' && <Site { ...props } /> }
						{ tab.name === 'differences' && <Differences { ...props } /> }
						{ tab.name === 'drafts' && <Drafts { ...props } /> }
						{ tab.name === 'versions' && <Versions { ...props } /> }
						{ tab.name === 'suggestions' && <Suggestions /> }
					</div>
				) }
			</TabPanel>
		</div>
	);
}

window.lfst.registerPanel( 'policies', Panel );
