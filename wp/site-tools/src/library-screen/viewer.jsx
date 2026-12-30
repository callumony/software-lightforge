import { useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { bytes, extensionOf, folderOf, nameOf, post } from './api.js';
import { Markdown } from './markdown.jsx';

/** Most text that is loaded into the screen. */
const MAX_TEXT = 1024 * 1024;

/** Address that shows a file, or downloads it. */
export const fileUrl = ( data, file, view ) => `${ data.fileUrl }&file=${ file.id }${ view ? '&view=1' : '' }`;

/** Finds the file that a relative address in a document means. */
function resolve( files, from, url ) {
	let path = url.replace( /[?#].*$/s, '' );
	try {
		path = decodeURIComponent( path );
	} catch {
		// A lone percent sign. The address is used as it is.
	}
	const parts = path.startsWith( '/' ) || ! folderOf( from ) ? [] : folderOf( from ).split( '/' );
	for ( const part of path.split( '/' ) ) {
		if ( part === '..' ) parts.pop();
		else if ( part && part !== '.' ) parts.push( part );
	}
	const wanted = parts.join( '/' ).toLowerCase();
	return wanted ? files.find( ( f ) => f.path.toLowerCase() === wanted ) : undefined;
}

/** Text and Markdown. */
function TextView( { data, detail, file } ) {
	const [ text, setText ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		const control = new AbortController();
		setText( null );
		setError( '' );
		/** Loads the start of the file. */
		const read = async () => {
			const response = await window.fetch( fileUrl( data, file, true ), { signal: control.signal, headers: file.bytes > MAX_TEXT ? { Range: `bytes=0-${ MAX_TEXT - 1 }` } : {} } );
			if ( ! response.ok ) throw new Error( response.status === 403 ? __( 'This page was open for too long. Reload it, then open the file again.', 'liteforge-site-tools' ) : __( 'The file could not be loaded. It may be missing on the server.', 'liteforge-site-tools' ) );
			setText( new TextDecoder().decode( ( await response.arrayBuffer() ).slice( 0, MAX_TEXT ) ) );
		};
		read().catch( ( e ) => { if ( ! control.signal.aborted ) setError( e.message ); } );
		return () => control.abort();
	}, [ file.id, data.fileUrl ] );
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	if ( text === null ) return <Spinner />;

	/** Makes links and pictures of a document. Only files of this item are loaded, so no other website learns of it. */
	const link = ( { key, url, picture, text: words, label } ) => {
		if ( /^(?:https?:\/\/|mailto:)/i.test( url ) ) {
			return <a key={ key } href={ url } target="_blank" rel="noopener noreferrer">{ picture ? /* translators: %s: description of a picture. */ sprintf( __( 'Picture on another website: %s', 'liteforge-site-tools' ), words || url ) : label }</a>;
		}
		const target = /^[a-z][a-z0-9+.-]*:|^\/\/|^#/i.test( url ) ? undefined : resolve( detail.files, file.path, url );
		if ( ! target ) return <span key={ key }>{ label }</span>;
		return picture && target.kind === 'image'
			? <img key={ key } src={ fileUrl( data, target, true ) } alt={ words } loading="lazy" />
			: <a key={ key } href={ `#item=${ detail.item.id }&file=${ target.id }` }>{ label }</a>;
	};
	return (
		<>
			{ file.bytes > MAX_TEXT && <Notice status="info" isDismissible={ false }>{ /* translators: %s: size. */ sprintf( __( 'Only the first %s is shown. Download the file to read all of it.', 'liteforge-site-tools' ), bytes( MAX_TEXT ) ) }</Notice> }
			{ file.kind === 'markdown' ? <Markdown text={ text } link={ link } /> : <pre className="lfst-library-text" tabIndex={ 0 } aria-label={ nameOf( file.path ) }>{ text }</pre> }
		</>
	);
}

/** Asks before scripts of uploaded pages may run. */
function ScriptsDialog( { onClose, onAllow } ) {
	const [ sure, setSure ] = useState( false );
	return (
		<Modal title={ __( 'Let the pages of this item run scripts?', 'liteforge-site-tools' ) } onRequestClose={ onClose } size="medium">
			<p>{ __( 'Scripts are small programs inside a page. Quizzes, menus and animations often need them.', 'liteforge-site-tools' ) }</p>
			<p>{ __( 'They run in a closed frame: they cannot read your login, change this website or load anything from other websites. They can still show false forms or messages inside the frame, read the other files of this item, and send them away by opening another address.', 'liteforge-site-tools' ) }</p>
			<p><strong>{ __( 'Allow this only when you know who made the pages. It counts for every page in this item, and for files that are added later.', 'liteforge-site-tools' ) }</strong></p>
			<CheckboxControl __nextHasNoMarginBottom label={ __( 'I trust whoever made these pages', 'liteforge-site-tools' ) } checked={ sure } onChange={ setSure } />
			<div className="lfst-library-buttons">
				<Button __next40pxDefaultSize variant="tertiary" onClick={ onClose }>{ __( 'Keep scripts off', 'liteforge-site-tools' ) }</Button>
				<Button __next40pxDefaultSize variant="primary" disabled={ ! sure } onClick={ onAllow }>{ __( 'Allow scripts', 'liteforge-site-tools' ) }</Button>
			</div>
		</Modal>
	);
}

/** An uploaded page in a frame that has no access to this website. */
function PageView( { detail, file, onReload } ) {
	const [ frame, setFrame ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ asking, setAsking ] = useState( false );
	const [ round, setRound ] = useState( 0 );
	const { id, scripts } = detail.item;
	useEffect( () => {
		let live = true;
		setFrame( null );
		setError( '' );
		post( `/items/${ id }/address`, { file: file.id } ).then( ( f ) => live && setFrame( f ), ( e ) => live && setError( e.message ) );
		return () => { live = false; };
	}, [ id, file.id, scripts, round ] );

	/** Switches scripts for the item. */
	const change = async ( on ) => {
		setAsking( false );
		try {
			await post( `/items/${ id }`, { scripts: on } );
			await onReload();
		} catch ( e ) {
			setError( e.message );
		}
	};
	return (
		<>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ frame ? <iframe key={ frame.url } className="lfst-library-page" title={ nameOf( file.path ) } src={ frame.url } sandbox={ frame.sandbox } referrerPolicy="no-referrer" /> : ! error && <Spinner /> }
			<p className="description lfst-library-frame-note">
				{ scripts
					? __( 'Scripts are allowed in this item. The page runs in a closed frame without access to this website.', 'liteforge-site-tools' )
					: __( 'Scripts are off, so quizzes, menus or animations in this page may not work.', 'liteforge-site-tools' ) }
				{ ' ' }
				<Button variant="link" onClick={ () => ( scripts ? change( false ) : setAsking( true ) ) }>{ scripts ? __( 'Turn scripts off', 'liteforge-site-tools' ) : __( 'Allow scripts…', 'liteforge-site-tools' ) }</Button>
				{ ' · ' }
				<Button variant="link" onClick={ () => setRound( round + 1 ) }>{ __( 'Reload the page', 'liteforge-site-tools' ) }</Button>
			</p>
			{ asking && <ScriptsDialog onClose={ () => setAsking( false ) } onAllow={ () => change( true ) } /> }
		</>
	);
}

/** A file that a browser element shows by itself. */
function MediaView( { data, file } ) {
	const [ failed, setFailed ] = useState( false );
	const src = fileUrl( data, file, true );
	const name = nameOf( file.path );
	useEffect( () => setFailed( false ), [ src ] );
	if ( failed ) {
		return <Notice status="warning" isDismissible={ false }>{ __( 'The browser cannot show this file. It may be damaged, missing on the server, or in a format that this browser does not know. Download it to open it with another program.', 'liteforge-site-tools' ) }</Notice>;
	}
	/** Shows the message instead. */
	const onError = () => setFailed( true );
	if ( file.kind === 'image' ) return <img className="lfst-library-picture" src={ src } alt={ name } onError={ onError } />;
	// eslint-disable-next-line jsx-a11y/media-has-caption -- The library cannot know whether captions exist.
	if ( file.kind === 'video' ) return <video key={ src } className="lfst-library-video" src={ src } controls preload="metadata" aria-label={ name } onError={ onError } />;
	// eslint-disable-next-line jsx-a11y/media-has-caption -- See above.
	return <audio key={ src } className="lfst-library-audio" src={ src } controls preload="metadata" aria-label={ name } onError={ onError } />;
}

/** Shows one file, whatever it is. */
export function Viewer( { data, detail, file, onReload, onUnpack } ) {
	switch ( file.kind ) {
		case 'image':
		case 'video':
		case 'audio':
			return <MediaView data={ data } file={ file } />;
		case 'pdf':
			return (
				<>
					<iframe key={ file.id } className="lfst-library-page" title={ nameOf( file.path ) } src={ fileUrl( data, file, true ) } />
					<p className="description lfst-library-frame-note"><a href={ fileUrl( data, file, true ) } target="_blank" rel="noopener">{ __( 'Open the PDF in its own tab', 'liteforge-site-tools' ) }</a></p>
				</>
			);
		case 'html':
			return <PageView detail={ detail } file={ file } onReload={ onReload } />;
		case 'markdown':
		case 'text':
			return <TextView data={ data } detail={ detail } file={ file } />;
	}
	const isZip = extensionOf( file.path ) === 'zip';
	return (
		<div className="lfst-library-blank">
			<p>{ isZip ? __( 'This ZIP is kept as one file. Download it, or unpack it to see what is inside.', 'liteforge-site-tools' ) : __( 'This kind of file cannot be shown here. Download it to open it.', 'liteforge-site-tools' ) }</p>
			<Button __next40pxDefaultSize variant="primary" href={ fileUrl( data, file ) }>{ /* translators: %s: size. */ sprintf( __( 'Download (%s)', 'liteforge-site-tools' ), bytes( file.bytes ) ) }</Button>
			{ isZip && data.unpack && <Button __next40pxDefaultSize variant="secondary" onClick={ () => onUnpack( file ) }>{ __( 'Unpack into this item', 'liteforge-site-tools' ) }</Button> }
		</div>
	);
}
