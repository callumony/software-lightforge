/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice, ProgressBar } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Entry } from './log.jsx';

/** Checks all published content in small batches and shows a summary. */
export function Scan() {
	const [ scan, setScan ] = useState( null );
	const [ working, setWorking ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ open, setOpen ] = useState( 0 );
	const here = useRef( true );
	useEffect( () => {
		here.current = true;
		apiFetch( { path: '/liteforge/v1/checklist/scan' } ).then( ( found ) => here.current && setScan( found ), ( e ) => here.current && setError( e.message ) );
		return () => { here.current = false; };
	}, [] );
	const run = async ( from ) => {
		setWorking( true );
		setError( '' );
		try {
			let now = from || await apiFetch( { path: '/liteforge/v1/checklist/scan', method: 'POST' } );
			while ( here.current ) {
				setScan( now );
				if ( now.state !== 'running' ) break;
				now = await apiFetch( { path: '/liteforge/v1/checklist/scan/step', method: 'POST', data: { id: now.id, last: now.last } } );
			}
		} catch ( e ) {
			if ( here.current ) setError( e.message );
		}
		if ( here.current ) setWorking( false );
	};
	if ( open ) return <Entry id={ open } onBack={ () => setOpen( 0 ) } />;
	const paused = scan?.state === 'running' && ! working;
	const done = scan?.state === 'done';
	return (
		<>
			<p>{ __( 'Checks everything that is published now, without changing it. The results are also added to the audit log. Keep this screen open while it runs.', 'liteforge-site-tools' ) }</p>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<div className="lfst-checks-row">
				{ paused && <Button variant="primary" onClick={ () => run( scan ) }>{ __( 'Go on', 'liteforge-site-tools' ) }</Button> }
				<Button variant={ paused ? 'secondary' : 'primary' } isBusy={ working } disabled={ working } onClick={ () => run() }>{ scan ? __( 'Start again', 'liteforge-site-tools' ) : __( 'Check all published content', 'liteforge-site-tools' ) }</Button>
			</div>
			{ working && scan && <ProgressBar className="lfst-checks-progress" value={ scan.total ? Math.min( 100, ( scan.done / scan.total ) * 100 ) : 0 } /> }
			<p role="status">
				{ scan && ! done && sprintf( /* translators: 1: number of pages done, 2: number of pages. */ __( '%1$d of %2$d checked', 'liteforge-site-tools' ), scan.done, scan.total ) }
				{ done && sprintf( /* translators: 1: date, 2: number of pages, 3: number of pages, 4: number of pages. */ __( 'Checked on %1$s. Pages: %2$d. Without missing must-haves: %3$d. With missing must-haves: %4$d.', 'liteforge-site-tools' ), scan.date, scan.done, scan.passed, scan.failed ) }
				{ done && scan.skipped > 0 && ' ' + sprintf( /* translators: %d: number of pages. */ __( 'Could not be checked: %d.', 'liteforge-site-tools' ), scan.skipped ) }
			</p>
			{ scan?.checks.length > 0 && (
				<>
					<h2>{ __( 'Most common problems', 'liteforge-site-tools' ) }</h2>
					<table className="widefat striped">
						<thead><tr><th scope="col">{ __( 'Check', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Pages', 'liteforge-site-tools' ) }</th></tr></thead>
						<tbody>{ scan.checks.map( ( check ) => <tr key={ check.title }><td>{ check.title }</td><td>{ check.count }</td></tr> ) }</tbody>
					</table>
				</>
			) }
			{ scan?.posts.length > 0 && (
				<>
					<h2>{ __( 'Pages with missing must-haves', 'liteforge-site-tools' ) }</h2>
					{ scan.failed > scan.posts.length && <p>{ sprintf( /* translators: %d: number of pages. */ __( 'The first %d are listed. The audit log has them all.', 'liteforge-site-tools' ), scan.posts.length ) }</p> }
					<table className="widefat striped">
						<thead><tr><th scope="col">{ __( 'Page', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Missing', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Actions', 'liteforge-site-tools' ) }</th></tr></thead>
						<tbody>
							{ scan.posts.map( ( post ) => (
								<tr key={ post.id }>
									<td>{ post.title || __( '(no title)', 'liteforge-site-tools' ) }</td>
									<td>{ post.missing.join( ', ' ) }</td>
									<td>
										{ post.edit && <a href={ post.edit } aria-label={ sprintf( /* translators: %s: page title. */ __( 'Edit %s', 'liteforge-site-tools' ), post.title ) }>{ __( 'Edit', 'liteforge-site-tools' ) }</a> }{ ' ' }
										<Button variant="link" onClick={ () => setOpen( post.entry ) } aria-label={ sprintf( /* translators: %s: page title. */ __( 'Show details: %s', 'liteforge-site-tools' ), post.title ) }>{ __( 'Details', 'liteforge-site-tools' ) }</Button>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</>
			) }
		</>
	);
}
