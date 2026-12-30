import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { dateI18n, getSettings } from '@wordpress/date';
import { __ } from '@wordpress/i18n';

const base = '/liteforge/v1/backups';

/** Reads everything the screen shows. */
export const load = () => apiFetch( { path: base } );

/** Sends one request to a route of this feature. */
export const post = ( path, data = {} ) => apiFetch( { path: base + path, method: 'POST', data } );

/** Waits without blocking the screen. */
const pause = ( ms ) => new Promise( ( done ) => { setTimeout( done, ms ); } );

/** Size in the units people know. */
export function bytes( n ) {
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
	const i = n ? Math.min( units.length - 1, Math.floor( Math.log( n ) / Math.log( 1024 ) ) ) : 0;
	return `${ ( n / 1024 ** i ).toLocaleString( undefined, { maximumFractionDigits: i ? 1 : 0 } ) } ${ units[ i ] }`;
}

/** Date and time in the format of the site. */
export function when( seconds ) {
	const { formats } = getSettings();
	return dateI18n( `${ formats.date } ${ formats.time }`, seconds * 1000 );
}

/**
 * Keeps a job going while the screen is open. The server works for a few seconds on each request, so a request that is
 * cut off costs little: the next one continues from the last saved point.
 */
export function useJob( onEnd ) {
	const [ job, setJob ] = useState( null );
	const [ problem, setProblem ] = useState( '' );
	const password = useRef( '' );
	const active = useRef( false );
	const mounted = useRef( true );
	useEffect( () => () => { mounted.current = false; }, [] );

	/** Asks for steps until the job ends, needs a password or cannot be reached. */
	const drive = async ( first ) => {
		if ( active.current ) return;
		active.current = true;
		setProblem( '' );
		let now = first;
		let failures = 0;
		while ( mounted.current && now?.state === 'running' && ! ( now.password && ! password.current ) ) {
			try {
				const reply = await post( '/step', { password: password.current } );
				if ( reply.nonce && apiFetch.nonceMiddleware ) apiFetch.nonceMiddleware.nonce = reply.nonce;
				now = reply.job;
				failures = 0;
			} catch ( e ) {
				if ( e.code === 'lfst_backup_password' ) {
					password.current = '';
					now = { ...now, password: true, waiting: true };
					setProblem( e.message );
					break;
				}
				// Another window or the background is working. Look again in a moment.
				failures += e.code === 'lfst_backup_locked' ? 0 : 1;
				if ( failures > 8 ) {
					setProblem( __( 'The server does not answer. The work is saved. Wait a minute, then reload this screen to continue.', 'liteforge-site-tools' ) );
					break;
				}
				await pause( 1500 + 1500 * failures );
			}
			if ( mounted.current && now ) setJob( now );
		}
		active.current = false;
		if ( ! mounted.current ) return;
		setJob( now );
		if ( now?.state !== 'running' ) {
			password.current = '';
			onEnd();
		}
	};
	const running = job?.state === 'running';
	const needsWindow = running && ( job.kind === 'restore' || job.password );
	useEffect( () => {
		if ( ! needsWindow ) return undefined;
		/** Warns before the window is closed while the work depends on it. */
		const warn = ( e ) => e.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ needsWindow ] );
	return {
		job,
		problem,
		running,
		needsWindow,
		/** Whether the password for the current job was entered in this window. */
		hasPassword: () => !! password.current,
		/** Shows a job and keeps it going. */
		follow: ( next, secret = '' ) => {
			if ( secret ) password.current = secret;
			setJob( next );
			if ( next?.state === 'running' ) drive( next );
		},
		/** Hides the result of a finished job. */
		dismiss: () => {
			setJob( null );
			post( '/dismiss' ).catch( () => {} );
		},
		setJob,
	};
}

/** Sends the files of a backup in chunks, and smaller ones when the server refuses the size. */
export async function upload( files, onProgress ) {
	const total = files.reduce( ( sum, f ) => sum + f.size, 0 );
	const session = await post( '/upload', { sizes: files.map( ( f ) => f.size ) } );
	let { chunk } = session;
	let sent = 0;
	for ( const [ number, file ] of files.entries() ) {
		let offset = 0;
		let failures = 0;
		while ( offset < file.size ) {
			const piece = file.slice( offset, offset + chunk );
			try {
				await apiFetch( { path: `${ base }/upload/chunk?upload=${ session.upload }&file=${ number }&offset=${ offset }`, method: 'POST', body: piece, headers: { 'Content-Type': 'application/octet-stream' } } );
				offset += piece.size;
				sent += piece.size;
				failures = 0;
				onProgress( Math.floor( ( 100 * sent ) / total ) );
			} catch ( e ) {
				if ( e.data?.status === 404 || ++failures > 5 ) throw e;
				// Some servers accept only small requests.
				chunk = Math.max( 65536, Math.floor( chunk / 2 ) );
				await pause( 1000 * failures );
			}
		}
	}
	return post( '/import', { upload: session.upload } );
}
