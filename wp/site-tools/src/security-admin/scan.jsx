import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { send, when } from './api.js';

export const LEVELS = {
	critical: __( 'Critical', 'liteforge-site-tools' ),
	high: __( 'High', 'liteforge-site-tools' ),
	medium: __( 'Medium', 'liteforge-site-tools' ),
	low: __( 'Low', 'liteforge-site-tools' ),
	info: __( 'For information', 'liteforge-site-tools' ),
};
const STATES = {
	checked: __( 'Checked', 'liteforge-site-tools' ),
	partly: __( 'Partly checked', 'liteforge-site-tools' ),
	not_checked: __( 'Not checked', 'liteforge-site-tools' ),
};

/** What the last scan looked at, including what it could not look at. */
function Checks( { checks } ) {
	return (
		<div className="lfst-security-scroll"><table className="widefat striped">
			<thead><tr>
				<th scope="col">{ __( 'Part of the site', 'liteforge-site-tools' ) }</th>
				<th scope="col">{ __( 'State', 'liteforge-site-tools' ) }</th>
				<th scope="col">{ __( 'Details', 'liteforge-site-tools' ) }</th>
			</tr></thead>
			<tbody>{ checks.map( ( c ) => <tr key={ c.id }><td>{ c.title }</td><td>{ c.state === 'checked' ? STATES.checked : <strong>{ STATES[ c.state ] }</strong> }</td><td>{ c.note }</td></tr> ) }</tbody>
		</table></div>
	);
}

/** Last result, progress and the buttons that start and stop a scan. */
export function Scan( { status, setStatus, onDone } ) {
	const [ error, setError ] = useState( '' );
	const alive = useRef( true );
	useEffect( () => { alive.current = true; return () => { alive.current = false; }; }, [] );

	/** Keeps asking for short steps until the scan has ended. */
	const follow = async ( first ) => {
		let now = first;
		let failures = 0;
		while ( alive.current && now.running ) {
			try {
				now = await send( '/scan/step' );
				failures = 0;
				if ( alive.current ) setStatus( now );
			} catch ( e ) {
				// One failed step does not end the scan: the next one goes on after the file that caused it.
				if ( ++failures > 3 ) {
					if ( alive.current ) setError( e.message );
					return;
				}
			}
			await new Promise( ( r ) => setTimeout( r, 400 ) );
		}
		if ( alive.current ) onDone();
	};
	useEffect( () => { if ( status.running ) follow( status ); }, [] );

	const start = async () => {
		setError( '' );
		try {
			const now = await send( '/scan/start' );
			setStatus( now );
			follow( now );
		} catch ( e ) {
			setError( e.message );
		}
	};
	const stop = () => send( '/scan/stop' ).then( setStatus, ( e ) => setError( e.message ) );
	const total = Object.values( status.counts ).reduce( ( a, b ) => a + b, 0 );
	const percent = Math.round( status.progress );
	return (
		<section aria-label={ __( 'Scan', 'liteforge-site-tools' ) }>
			<h2>{ __( 'Scan', 'liteforge-site-tools' ) }</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! status.running && status.last === 'failed' && <Notice status="error" isDismissible={ false }>{ __( 'The last scan could not finish. The results below are from the scan before it. Start it again; if it keeps failing, ask your host about the PHP error log.', 'liteforge-site-tools' ) }</Notice> }
			<p>{ status.finished
				/* translators: %s: date and time. */
				? sprintf( __( 'Last complete scan: %s.', 'liteforge-site-tools' ), when( status.finished ) )
				: __( 'This site has not been scanned yet.', 'liteforge-site-tools' ) }{ ' ' }
			{ status.next > 0 && /* translators: %s: date and time. */ sprintf( __( 'Next daily scan: after %s.', 'liteforge-site-tools' ), when( status.next ) ) }</p>
			{ status.next > 0 && status.cronOff && <Notice status="warning" isDismissible={ false }>{ __( 'WordPress may not start scheduled tasks by itself on this site (DISABLE_WP_CRON). The daily scan only runs if your host starts them.', 'liteforge-site-tools' ) }</Notice> }
			{ status.running && <>
				<label htmlFor="lfst-security-progress">{ sprintf( /* translators: %d: percentage. */ __( 'Scanning: %d%%. You can leave this screen; the scan goes on in the background, but more slowly.', 'liteforge-site-tools' ), percent ) }</label>
				<progress id="lfst-security-progress" className="lfst-security-bar" max="100" value={ percent } />
			</> }
			<div className="lfst-security-actions">
				{ status.running
					? <Button variant="secondary" onClick={ stop }>{ __( 'Stop', 'liteforge-site-tools' ) }</Button>
					: <Button variant="primary" onClick={ start }>{ __( 'Scan now', 'liteforge-site-tools' ) }</Button> }
			</div>
			{ status.finished > 0 && <>
				<ul className="lfst-security-counts">
					{ Object.entries( LEVELS ).map( ( [ id, label ] ) => <li key={ id } data-level={ id }><strong>{ status.counts[ id ] }</strong>{ label }</li> ) }
				</ul>
				<p>{ total === 0
					? __( 'The scan found nothing in the parts it could check. That does not prove that the site is free of malware.', 'liteforge-site-tools' )
					: __( 'A finding is something to look at, not proof of an attack. No scan can prove that a site is free of malware.', 'liteforge-site-tools' ) }</p>
				<Checks checks={ status.checks } />
				{ status.omitted > 0 && <p>{ sprintf( /* translators: %d: number. */ __( '%d more findings of the same kinds were left out of the list.', 'liteforge-site-tools' ), status.omitted ) }</p> }
			</> }
		</section>
	);
}
