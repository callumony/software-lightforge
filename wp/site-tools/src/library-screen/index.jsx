import { createRoot, useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { bytes, compare, get, usePlace } from './api.js';
import { dropped, useUploads } from './upload.js';
import { MoreDialog, NewDialog } from './add.jsx';
import { Catalogue } from './catalogue.jsx';
import { Detail } from './detail.jsx';
import './index.css';

/** Shows how far an upload is, wherever the person is in the library. */
function UploadStatus( { uploads } ) {
	const { state, running } = uploads;
	if ( ! state ) return null;
	if ( ! running ) return <Notice status={ state.phase === 'done' ? 'success' : 'error' } onRemove={ uploads.dismiss }>{ state.text }</Notice>;
	const isSending = state.phase === 'sending';
	const [ value, max ] = isSending && state.total ? [ state.sent, state.total ] : [ state.done, state.count ];
	return (
		<div className="lfst-library-job">
			<p role="status">
				{ isSending
					/* translators: 1: number of finished files, 2: number of files. */
					? sprintf( __( 'Uploading: %1$d of %2$d files', 'liteforge-site-tools' ), state.done, state.count )
					/* translators: 1: number of finished files, 2: number of files. */
					: sprintf( __( 'Unpacking: %1$d of %2$d files', 'liteforge-site-tools' ), state.done, state.count ) }
				{ isSending && ` · ${ bytes( state.sent ) } / ${ bytes( state.total ) }` }
			</p>
			<progress value={ max ? value : undefined } max={ max || undefined } aria-label={ __( 'Progress of the upload', 'liteforge-site-tools' ) } />
			<p className="lfst-library-name">{ state.name }</p>
			<div className="lfst-library-row">
				<Button __next40pxDefaultSize variant="secondary" onClick={ uploads.cancel }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button>
				<span className="description">{ __( 'Keep this window open. You can look around in the library meanwhile.', 'liteforge-site-tools' ) }</span>
			</div>
		</div>
	);
}

/** The Library screen. */
function App() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ files, setFiles ] = useState( null );
	const [ over, setOver ] = useState( false );
	const [ revision, setRevision ] = useState( 0 );
	const [ view, setView ] = useState( { text: '', category: '', kind: '', sort: 'new' } );
	const depth = useRef( 0 );
	const place = usePlace();

	/** Reads the catalogue again. */
	const reload = async () => {
		try {
			setData( await get() );
			setError( '' );
		} catch ( e ) {
			setError( e.message );
		}
	};
	const uploads = useUploads( () => {
		reload();
		setRevision( ( n ) => n + 1 );
	} );
	useEffect( () => { reload(); }, [] );

	const locked = uploads.running || !! data?.problem;
	const ready = !! data && ! locked && ! files;
	/** Whether something that is dragged over the window holds files. */
	const hasFiles = ( e ) => [ ...( e.dataTransfer?.types || [] ) ].includes( 'Files' );
	useEffect( () => {
		/** Marks the window as a place to drop files. */
		const enter = ( e ) => {
			if ( ! hasFiles( e ) ) return;
			depth.current++;
			if ( ready ) setOver( true );
		};
		/** Removes the mark when the pointer has left every element. */
		const leave = ( e ) => {
			if ( hasFiles( e ) && --depth.current <= 0 ) {
				depth.current = 0;
				setOver( false );
			}
		};
		/** Stops the browser from opening the file instead. */
		const allow = ( e ) => { if ( hasFiles( e ) ) e.preventDefault(); };
		/** Takes the files. */
		const drop = async ( e ) => {
			if ( ! hasFiles( e ) ) return;
			depth.current = 0;
			setOver( false );
			// A file field, such as the one for the cover, takes its file itself.
			if ( e.target.closest?.( 'input[type="file"]' ) ) return;
			e.preventDefault();
			if ( ! ready ) return;
			try {
				const list = await dropped( e.dataTransfer );
				if ( list.length ) setFiles( list );
				else setError( __( 'There are no files in what you dropped.', 'liteforge-site-tools' ) );
			} catch {
				setError( __( 'The browser could not read what you dropped. Use the buttons to choose the files instead.', 'liteforge-site-tools' ) );
			}
		};
		const events = { dragenter: enter, dragleave: leave, dragover: allow, drop };
		Object.entries( events ).forEach( ( [ name, f ] ) => window.addEventListener( name, f ) );
		return () => Object.entries( events ).forEach( ( [ name, f ] ) => window.removeEventListener( name, f ) );
	}, [ ready ] );

	if ( ! data ) return error ? <Notice status="error" isDismissible={ false }>{ error }</Notice> : <Spinner />;
	const categories = [ ...new Set( data.items.map( ( i ) => i.category ).filter( Boolean ) ) ].sort( compare );
	const current = data.items.find( ( i ) => i.id === place.item );
	/** Sends files and closes the dialog. */
	const start = async ( tasks ) => {
		setFiles( null );
		reload();
		if ( await uploads.start( tasks, data.batch ) && tasks.length === 1 && tasks[ 0 ].isNew && ! window.location.hash.startsWith( '#item=' ) ) window.location.hash = `#item=${ tasks[ 0 ].item }`;
	};
	return (
		<div className="lfst-library">
			{ over && <div className="lfst-library-over" aria-hidden="true"><p>{ current ? /* translators: %s: name of an item. */ sprintf( __( 'Drop to add to “%s”', 'liteforge-site-tools' ), current.title ) : __( 'Drop to add to the library', 'liteforge-site-tools' ) }</p></div> }
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<UploadStatus uploads={ uploads } />
			{ place.item
				? <Detail key={ place.item } data={ data } categories={ categories } place={ place } locked={ locked } revision={ revision } onPick={ setFiles } onReload={ reload } onUnpack={ ( file ) => uploads.unpackFile( file.id, { folder: file.path.replace( /\.zip$/i, '' ), strip: true, remove: false } ) } />
				: <Catalogue data={ data } categories={ categories } locked={ locked } view={ view } setView={ setView } onPick={ setFiles } onReload={ reload } /> }
			{ files && ( current
				? <MoreDialog data={ data } files={ files } item={ current } onClose={ () => setFiles( null ) } onStart={ start } />
				: <NewDialog data={ data } files={ files } categories={ categories } onClose={ () => setFiles( null ) } onStart={ start } /> ) }
		</div>
	);
}

window.addEventListener( 'DOMContentLoaded', () => {
	const root = document.getElementById( 'lfst-library' );
	if ( root ) createRoot( root ).render( <App /> );
} );
