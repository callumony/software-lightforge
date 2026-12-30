import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { pause, post, send } from './api.js';

/** Files that systems add for themselves. */
const JUNK = /(?:^|\/)(?:\.DS_Store|Thumbs\.db|desktop\.ini)$|(?:^|\/)__MACOSX\//i;

/** Reads a dropped folder with everything below it. */
async function walk( entry, found ) {
	if ( entry.isFile ) {
		const file = await new Promise( ( done, fail ) => { entry.file( done, fail ); } );
		found.push( { file, path: entry.fullPath.replace( /^\/+/, '' ) } );
		return;
	}
	const reader = entry.createReader();
	for ( ;; ) {
		// Browsers hand out a folder in portions of 100.
		const part = await new Promise( ( done, fail ) => { reader.readEntries( done, fail ); } );
		if ( ! part.length ) return;
		for ( const child of part ) await walk( child, found );
	}
}

/** Files of a drop, with the paths they have in their folders. */
export async function dropped( transfer ) {
	// The list is empty after the first pause, so everything is taken out of it first.
	const entries = [ ...transfer.items ].filter( ( i ) => i.kind === 'file' ).map( ( i ) => ( { entry: i.webkitGetAsEntry?.(), file: i.getAsFile() } ) );
	const found = [];
	for ( const { entry, file } of entries ) {
		if ( entry ) await walk( entry, found );
		else if ( file ) found.push( { file, path: file.name } );
	}
	return found.filter( ( f ) => ! JUNK.test( f.path ) );
}

/** Files of a file field, with the paths they have in their folders. */
export const chosen = ( list ) => [ ...list ].map( ( file ) => ( { file, path: file.webkitRelativePath || file.name } ) ).filter( ( f ) => ! JUNK.test( f.path ) );

/** The one folder that holds all files, or an empty string. */
export function commonFolder( files ) {
	const top = files[ 0 ]?.path.includes( '/' ) ? files[ 0 ].path.split( '/' )[ 0 ] : '';
	return top && files.every( ( f ) => f.path.startsWith( `${ top }/` ) ) ? top : '';
}

/** Whether an error comes from the library itself, so that trying again cannot help. */
const isFinal = ( e ) => e.name === 'AbortError' || ( String( e.code ).startsWith( 'lfst_library' ) && e.code !== 'lfst_library_busy' ) || e.code === 'rest_forbidden';

/** Tells what is still going on while files are sent. */
export function useUploads( onChange ) {
	const [ state, setState ] = useState( null );
	const stop = useRef( null );
	const running = state?.phase === 'sending' || state?.phase === 'unpacking';
	useEffect( () => {
		if ( ! running ) return undefined;
		/** Asks before the window closes. */
		const warn = ( e ) => e.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ running ] );

	/** Sends one file in parts, and in smaller ones when the server refuses the size. */
	const sendFile = async ( session, number, file, signal, onSent ) => {
		let { chunk } = session;
		let offset = 0;
		let failures = 0;
		for ( ;; ) {
			const piece = file.slice( offset, offset + chunk );
			try {
				const answer = await send( `/uploads/chunk?upload=${ session.upload }&file=${ number }&offset=${ offset }`, piece, { signal } );
				onSent( answer.received - offset );
				offset = answer.received;
				failures = 0;
				if ( answer.file ) return answer.file;
			} catch ( e ) {
				if ( signal.aborted || isFinal( e ) || ++failures > 6 ) throw e;
				chunk = Math.max( 65536, Math.floor( chunk / 2 ) );
				await pause( 1000 * failures );
			}
		}
	};

	/** Unpacks a ZIP that has just arrived. */
	const unpack = async ( id, options, signal ) => {
		const { job, total } = await post( '/unpack', { file: id, ...options }, { signal } );
		setState( ( s ) => ( { ...s, phase: 'unpacking', done: 0, count: total } ) );
		let failures = 0;
		let last = -1;
		for ( ;; ) {
			try {
				const step = await post( '/unpack/step', { job }, { signal } );
				failures = 0;
				setState( ( s ) => ( { ...s, done: step.done } ) );
				if ( step.finished ) return total;
				// Without progress, an earlier request is still busy with a large file.
				if ( step.done === last ) await pause( 1500 );
				last = step.done;
			} catch ( e ) {
				if ( signal.aborted ) post( '/unpack/cancel', { job } ).catch( () => {} );
				if ( signal.aborted || isFinal( e ) || ++failures > 5 ) throw e;
			}
			await pause( failures ? 2000 * failures : 100 );
		}
	};

	/** Sends the files of one item. */
	const sendItem = async ( task, signal, totals ) => {
		const { item, files, folder = '', conflict = 'keep', zip = 'keep', isNew, batch } = task;
		for ( let start = 0; start < files.length; start += batch ) {
			const part = files.slice( start, start + batch );
			const session = await post( '/uploads', { item, folder, conflict, files: part.map( ( f ) => ( { path: f.path, size: f.file.size } ) ) }, { signal } );
			const queue = [ ...part.keys() ].filter( ( n ) => ! session.skip.includes( n ) );
			totals.skipped += session.skip.length;
			const zips = [];
			/** Takes files from the queue until it is empty. */
			const work = async () => {
				while ( queue.length && ! signal.aborted ) {
					const number = queue.shift();
					const { file, path } = part[ number ];
					setState( ( s ) => ( { ...s, name: path } ) );
					const id = await sendFile( session, number, file, signal, ( n ) => setState( ( s ) => ( { ...s, sent: s.sent + n } ) ) );
					totals.files++;
					setState( ( s ) => ( { ...s, done: totals.files } ) );
					if ( zip === 'unpack' && /\.zip$/i.test( path ) ) zips.push( { id, into: isNew && files.length === 1 ? '' : [ folder, path.replace( /\.zip$/i, '' ) ].filter( Boolean ).join( '/' ) } );
				}
			};
			try {
				// Many small files wait mostly for the server, so three are sent at a time.
				await Promise.all( [ work(), work(), work() ] );
			} catch ( e ) {
				stop.current?.abort();
				throw e;
			} finally {
				post( '/uploads/end', { upload: session.upload } ).catch( () => {} );
			}
			if ( signal.aborted ) throw new window.DOMException( '', 'AbortError' );
			for ( const { id, into } of zips ) totals.files += ( await unpack( id, { folder: into, strip: true, remove: true }, signal ) ) - 1;
		}
	};

	/**
	 * Sends files. Each task is { item, files, folder, conflict, zip, isNew }.
	 */
	const start = async ( tasks, batch ) => {
		const control = new AbortController();
		stop.current = control;
		const totals = { files: 0, skipped: 0 };
		const all = tasks.flatMap( ( t ) => t.files );
		setState( { phase: 'sending', name: '', sent: 0, total: all.reduce( ( sum, f ) => sum + f.file.size, 0 ), done: 0, count: all.length } );
		let result = null;
		let current = null;
		let before = 0;
		try {
			for ( current of tasks ) {
				before = totals.files;
				await sendItem( { ...current, batch }, control.signal, totals );
			}
			result = {
				phase: 'done',
				text: [
					/* translators: %d: number of files. */
					sprintf( _n( '%d file added.', '%d files added.', totals.files, 'liteforge-site-tools' ), totals.files ),
					/* translators: %d: number of files. */
					totals.skipped ? sprintf( _n( '%d file was already there and was skipped.', '%d files were already there and were skipped.', totals.skipped, 'liteforge-site-tools' ), totals.skipped ) : '',
				].filter( Boolean ).join( ' ' ),
			};
		} catch ( e ) {
			// A later error can be the result of the first one, which stopped everything else.
			const cancelled = control.signal.reason === 'user';
			const kept = totals.files
				/* translators: %d: number of files. */
				? sprintf( _n( '%d file had arrived and was kept.', '%d files had arrived and were kept.', totals.files, 'liteforge-site-tools' ), totals.files )
				: __( 'Nothing was added.', 'liteforge-site-tools' );
			result = cancelled
				? { phase: 'done', text: `${ __( 'The upload was cancelled.', 'liteforge-site-tools' ) } ${ kept }` }
				: { phase: 'failed', text: `${ e.message || __( 'The connection to the server was lost. Try again.', 'liteforge-site-tools' ) } ${ kept }` };
			const unused = tasks.slice( tasks.indexOf( current ) + ( totals.files > before ? 1 : 0 ) ).filter( ( t ) => t.isNew );
			for ( const t of unused ) await post( `/items/${ t.item }/delete`, { discard: true } ).catch( () => {} );
		}
		stop.current = null;
		setState( result );
		onChange();
		return result.phase === 'done' && totals.files > 0;
	};
	return {
		state,
		running,
		start,
		/** Stops sending. */
		cancel: () => stop.current?.abort( 'user' ),
		/** Unpacks a ZIP that is in the library already. */
		unpackFile: async ( id, options ) => {
			const control = new AbortController();
			stop.current = control;
			setState( { phase: 'unpacking', name: '', done: 0, count: 0 } );
			try {
				const total = await unpack( id, options, control.signal );
				/* translators: %d: number of files. */
				setState( { phase: 'done', text: sprintf( _n( '%d file unpacked.', '%d files unpacked.', total, 'liteforge-site-tools' ), total ) } );
			} catch ( e ) {
				setState( control.signal.aborted ? { phase: 'done', text: __( 'Unpacking was cancelled. Files that were out of the ZIP already were kept.', 'liteforge-site-tools' ) } : { phase: 'failed', text: e.message } );
			}
			stop.current = null;
			onChange();
		},
		/** Hides the result. */
		dismiss: () => setState( null ),
	};
}
