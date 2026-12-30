/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, ProgressBar } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { createChecker } from '../proofread-engine/client.js';
import { reason, Sentence, unsupported } from '../proofread-engine/labels.jsx';
import { textsOf } from './html.js';

const data = window.lfstProofreadAdmin;

/** Texts sent to the checker at a time. */
const BATCH = 10;

/** Most findings shown for one page. */
const LIMIT = 50;

const START = { state: 'running', read: 0, total: 0, checked: 0, skipped: 0, pages: [], failure: '', foreign: false };

/** Findings of one page. */
function Page( { page, onAdd } ) {
	const more = Math.max( 0, page.findings.length - LIMIT );
	const count = page.findings.length;
	return (
		<li>
			<details>
				<summary><strong>{ page.title || __( '(no title)', 'liteforge-site-tools' ) }</strong> ({ page.label }): { sprintf( /* translators: %d: number of findings. */ _n( '%d possible mistake', '%d possible mistakes', count, 'liteforge-site-tools' ), count ) }</summary>
				<p><a href={ page.edit }>{ __( 'Open in the editor to correct', 'liteforge-site-tools' ) }</a></p>
				<ul>
					{ page.findings.slice( 0, LIMIT ).map( ( finding, index ) => (
						<li key={ index } className="lfst-proofread-result">
							{ finding.place && <strong>{ finding.place }</strong> }
							<Sentence finding={ finding } />
							<p>{ reason( finding ) }{ finding.replacements.length > 0 && finding.replacements[ 0 ].trim() && ' ' + sprintf( /* translators: %s: list of words. */ __( 'Suggestions: %s', 'liteforge-site-tools' ), finding.replacements.join( ', ' ) ) }</p>
							{ finding.rule === 'lfst-spelling' && <Button variant="link" onClick={ () => onAdd( finding.text ) } aria-label={ sprintf( /* translators: %s: word. */ __( 'Add to the site dictionary: %s', 'liteforge-site-tools' ), finding.text ) }>{ __( 'Add to dictionary', 'liteforge-site-tools' ) }</Button> }
						</li>
					) ) }
				</ul>
				{ more > 0 && <p>{ sprintf( /* translators: %d: number of findings. */ _n( 'and %d more', 'and %d more', more, 'liteforge-site-tools' ), more ) }</p> }
			</details>
		</li>
	);
}

/** Checks all published content in this browser. */
export function Scan() {
	const [ scan, setScan ] = useState( null );
	const [ error, setError ] = useState( '' );
	const run = useRef( null );
	const status = useRef();

	/** Ends the check. What was found so far stays on the screen. */
	const stop = () => {
		const current = run.current;
		run.current = null;
		current?.checker.stop();
	};
	useEffect( () => stop, [] );

	/** Checks one page and hands the result to the publishing checks when they use it. */
	const checkPage = async ( current, page, options ) => {
		const items = textsOf( page );
		const findings = [];
		let failure = '';
		for ( let i = 0; i < items.length; i += BATCH ) {
			const batch = items.slice( i, i + BATCH );
			const answer = await current.checker.check( batch.map( ( { id, text, skip, prose, pre } ) => ( { id, text, skip, prose, pre } ) ), { ...options, variant: page.variant } );
			failure = answer.failure || failure;
			for ( const item of batch ) findings.push( ...answer.results[ item.id ].filter( ( { key } ) => ! page.ignored.includes( key ) ).map( ( finding ) => ( { ...finding, place: item.place } ) ) );
		}
		if ( ! failure && data.recorded.includes( page.type ) ) {
			const issues = findings.slice( 0, 25 ).map( ( finding ) => ( { message: `${ finding.text.slice( 0, 60 ) }: ${ reason( finding ) }` } ) );
			await apiFetch( { path: '/liteforge/v1/proofread/result', method: 'POST', data: { post: page.id, hash: page.hash, count: findings.length, issues } } ).catch( () => {} );
		}
		return { findings, failure };
	};

	const start = async () => {
		const current = { checker: createChecker( data.worker ) };
		run.current = current;
		let now = START;
		let options = null;
		let after = 0;
		const show = ( change ) => {
			now = { ...now, ...change };
			if ( run.current === current ) setScan( now );
		};
		setError( '' );
		show( {} );
		try {
			for ( ;; ) {
				const batch = await apiFetch( { path: `/liteforge/v1/proofread/content?after=${ after }` } );
				if ( run.current !== current ) break;
				if ( batch.options ) {
					options = batch.options;
					show( { total: batch.total, language: options.language } );
				}
				for ( const page of batch.items ) {
					const { findings, failure } = await checkPage( current, page, options );
					if ( run.current !== current ) return;
					const { id, title, label, edit } = page;
					show( {
						read: now.read + 1,
						checked: now.checked + 1,
						failure: failure || now.failure,
						foreign: now.foreign || ! page.variant,
						pages: findings.length ? [ ...now.pages, { id, title, label, edit, findings } ] : now.pages,
					} );
				}
				const skipped = batch.read - batch.items.length;
				show( { read: now.read + skipped, skipped: now.skipped + skipped } );
				if ( batch.done ) break;
				after = batch.last;
			}
			show( { state: 'done' } );
		} catch ( problem ) {
			// Stopping closes the checker, which ends the open request with an error.
			if ( run.current === current ) {
				setError( problem.message );
				show( { state: 'stopped' } );
			}
		}
		if ( run.current === current ) stop();
	};
	const halt = () => {
		stop();
		setScan( ( last ) => ( { ...last, state: 'stopped' } ) );
		status.current?.focus();
	};
	const add = async ( word ) => {
		try {
			const { rejected } = await apiFetch( { path: '/liteforge/v1/proofread/words', method: 'POST', data: { add: [ word ] } } );
			if ( rejected.length ) {
				setError( __( 'The word was not added. The dictionary is full, or this is not a single word.', 'liteforge-site-tools' ) );
				return;
			}
			setScan( ( last ) => ( {
				...last,
				pages: last.pages.map( ( page ) => ( { ...page, findings: page.findings.filter( ( finding ) => finding.rule !== 'lfst-spelling' || finding.text !== word ) } ) ).filter( ( page ) => page.findings.length ),
			} ) );
			status.current?.focus();
		} catch ( problem ) {
			setError( problem.message );
		}
	};
	const working = scan?.state === 'running';
	const count = scan ? scan.pages.reduce( ( sum, page ) => sum + page.findings.length, 0 ) : 0;
	return (
		<>
			<p>{ __( 'Reads everything that is published now and checks it in this browser. Nothing is changed. Keep this screen open while it runs. The list is not saved: it is gone when you leave this screen.', 'liteforge-site-tools' ) }</p>
			<p>{ __( 'Headers, footers, templates, forms and texts that a block creates while the page loads are not part of it.', 'liteforge-site-tools' ) }</p>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			{ scan?.foreign && <Notice status="info" isDismissible={ false }>{ unsupported( scan.language ) }</Notice> }
			{ scan?.failure && <Notice status="warning" isDismissible={ false }>{ sprintf( /* translators: %s: technical reason. */ __( 'Spelling and grammar were not checked, because the checker could not start in this browser. Only the simple checks ran. Reason: %s', 'liteforge-site-tools' ), scan.failure ) }</Notice> }
			<div className="lfst-proofread-buttons">
				{ working
					? <Button __next40pxDefaultSize variant="secondary" onClick={ halt }>{ __( 'Stop', 'liteforge-site-tools' ) }</Button>
					: <Button __next40pxDefaultSize variant="primary" onClick={ start }>{ scan ? __( 'Start again', 'liteforge-site-tools' ) : __( 'Check all published content', 'liteforge-site-tools' ) }</Button> }
			</div>
			{ working && <ProgressBar className="lfst-proofread-progress" value={ scan.total ? Math.min( 100, ( scan.read / scan.total ) * 100 ) : undefined } /> }
			<p ref={ status } tabIndex={ -1 } role="status">
				{ working && ( scan.read ? sprintf( /* translators: 1: number of pages done, 2: number of pages. */ __( '%1$d of %2$d checked', 'liteforge-site-tools' ), scan.read, scan.total ) : __( 'Starting. The first time, the checker is downloaded from this site.', 'liteforge-site-tools' ) ) }
				{ scan?.state === 'stopped' && sprintf( /* translators: 1: number of pages done, 2: number of pages. */ __( 'Stopped after %1$d of %2$d.', 'liteforge-site-tools' ), scan.read, scan.total ) }
				{ scan?.state === 'done' && sprintf( /* translators: 1: number of pages, 2: number of findings, 3: number of pages with findings. */ __( 'Finished. Checked: %1$d. Possible mistakes: %2$d, on %3$d pages.', 'liteforge-site-tools' ), scan.checked, count, scan.pages.length ) }
				{ scan?.skipped > 0 && ' ' + sprintf( /* translators: %d: number of pages. */ __( 'Left out, because you may not edit them: %d.', 'liteforge-site-tools' ), scan.skipped ) }
			</p>
			{ scan?.pages.length > 0 && <ul className="lfst-proofread-pages">{ scan.pages.map( ( page ) => <Page key={ page.id } page={ page } onAdd={ add } /> ) }</ul> }
		</>
	);
}
