import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const PATH = '/liteforge/v1/media/job';

export function bytes( value ) {
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
	let unit = 0;
	while ( value >= 1024 && unit < units.length - 1 ) {
		value /= 1024;
		unit++;
	}
	return `${ value.toLocaleString( undefined, { maximumFractionDigits: unit && value < 100 ? 1 : 0 } ) } ${ units[ unit ] }`;
}

/** Drives the stored job from this window, one short request after another. */
export function useJob( initial, onTotals ) {
	const [ job, setJob ] = useState( initial );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	// The window drives the job only after a click here, so opening the screen never starts work.
	const driving = useRef( false );
	// Counts the clicks that start work. A click during a request continues the same loop instead of adding a second one.
	const wanted = useRef( 0 );
	const looping = useRef( false );
	useEffect( () => () => { driving.current = false; }, [] );

	const accept = useCallback( ( result ) => {
		setJob( result.job );
		onTotals?.( result.totals );
		return result.job;
	}, [ onTotals ] );

	const drive = useCallback( async () => {
		let failures = 0;
		driving.current = true;
		wanted.current++;
		if ( looping.current ) {
			return;
		}
		looping.current = true;
		while ( driving.current ) {
			const turn = wanted.current;
			try {
				const next = accept( await apiFetch( { path: `${ PATH }/step`, method: 'POST' } ) );
				failures = 0;
				if ( next?.state !== 'running' && turn === wanted.current ) {
					driving.current = false;
				}
			} catch ( e ) {
				// A request can end early when one image exhausts the server. The next one skips that image.
				if ( ++failures > 3 ) {
					driving.current = false;
					setError( e.message || __( 'The server did not answer.', 'liteforge-site-tools' ) );
				} else {
					await new Promise( ( done ) => setTimeout( done, 1500 ) );
				}
			}
		}
		looping.current = false;
	}, [ accept ] );

	const send = async ( path, data ) => {
		setBusy( true );
		setError( '' );
		try {
			const next = accept( await apiFetch( { path, method: 'POST', data } ) );
			if ( next?.state === 'running' ) {
				drive();
			}
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	return {
		job, error, busy,
		adopt: setJob,
		running: job?.state === 'running' && driving.current,
		start: ( kind, redo = false ) => send( PATH, { kind, redo } ),
		pause: () => send( `${ PATH }/pause` ),
		resume: () => send( `${ PATH }/resume` ),
		clear: () => send( `${ PATH }/clear` ),
	};
}

export function JobProgress( { control, title } ) {
	const { job, error, busy, running, pause, resume, clear } = control;
	if ( ! job ) {
		return error ? <Notice status="error" isDismissible={ false }>{ error }</Notice> : null;
	}
	const search = job.kind === 'preview' || job.kind === 'references';
	/* translators: 1: number done, 2: total number. */
	const progress = sprintf( search ? __( '%1$d of %2$d places searched', 'liteforge-site-tools' ) : __( '%1$d of %2$d files checked', 'liteforge-site-tools' ), job.done, Math.max( job.total, job.done ) );
	const state = job.state === 'done' ? __( 'Finished', 'liteforge-site-tools' ) : running ? __( 'Running', 'liteforge-site-tools' ) : __( 'Paused', 'liteforge-site-tools' );
	return (
		<div className="lfst-media-job">
			<h3>{ title } <span className="lfst-media-state">{ state }</span></h3>
			<progress max={ Math.max( job.total, 1 ) } value={ job.state === 'done' ? Math.max( job.total, 1 ) : job.done } aria-label={ title } />
			<p role="status">{ progress }</p>
			{ job.kind === 'optimize' && (
				<p>{ /* translators: 1: number of images, 2: size before, 3: size after. */ sprintf( __( '%1$d images converted. Files sent to visitors went from %2$s to %3$s.', 'liteforge-site-tools' ), job.changed, bytes( job.before ), bytes( job.after ) ) }</p>
			) }
			{ job.kind === 'restore' && <p>{ /* translators: %d: number of images. */ sprintf( __( '%d images restored.', 'liteforge-site-tools' ), job.changed ) }</p> }
			{ job.kind === 'references' && <p>{ /* translators: %d: number of addresses. */ sprintf( __( '%d addresses replaced.', 'liteforge-site-tools' ), job.changed ) }</p> }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<div className="lfst-media-buttons">
				{ job.state !== 'done' && running && <Button __next40pxDefaultSize variant="secondary" disabled={ busy } onClick={ pause }>{ __( 'Pause', 'liteforge-site-tools' ) }</Button> }
				{ job.state !== 'done' && ! running && <Button __next40pxDefaultSize variant="primary" disabled={ busy } onClick={ resume }>{ __( 'Resume', 'liteforge-site-tools' ) }</Button> }
				{ ! running && <Button __next40pxDefaultSize variant="tertiary" disabled={ busy } onClick={ clear }>{ job.state === 'done' ? __( 'Clear result', 'liteforge-site-tools' ) : __( 'Stop here', 'liteforge-site-tools' ) }</Button> }
			</div>
			<Report job={ job } />
		</div>
	);
}

function Report( { job } ) {
	if ( ! job.report?.length ) {
		return null;
	}
	return (
		<details className="lfst-media-report" open={ job.kind === 'preview' || undefined }>
			<summary>{ job.kind === 'preview' ? __( 'Places with old addresses', 'liteforge-site-tools' ) : __( 'Details', 'liteforge-site-tools' ) }</summary>
			<ul>
				{ job.report.map( ( entry, i ) => (
					<li key={ i }>
						{ entry.url ? <a href={ entry.url }>{ entry.label }</a> : <strong>{ entry.label }</strong> } <span>{ [ entry.kind, entry.detail ].filter( Boolean ).join( ' · ' ) }</span>
						{ entry.count > 0 && <div>{ /* translators: %d: number of addresses. */ sprintf( __( 'Addresses: %d. Example:', 'liteforge-site-tools' ), entry.count ) } <code>{ entry.example?.[ 0 ] }</code> → <code>{ entry.example?.[ 1 ] }</code></div> }
						{ entry.skipped && <div>{ __( 'Not changed: this value holds program objects that cannot be edited safely. The old file stays, so it keeps working.', 'liteforge-site-tools' ) }</div> }
					</li>
				) ) }
			</ul>
			{ job.report.length >= 100 && <p>{ __( 'Only the first 100 entries are listed.', 'liteforge-site-tools' ) }</p> }
		</details>
	);
}
