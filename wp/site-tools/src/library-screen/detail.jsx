import { useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, DropdownMenu, Notice, Spinner } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { bytes, chapters, day, extensionOf, folderOf, get, go, iconOf, KINDS, nameOf, post, send, shrink } from './api.js';
import { PickButtons } from './add.jsx';
import { Cover, coverUrl, ProgressBar } from './catalogue.jsx';
import { DeleteDialog, EditDialog, MoveDialog, RenameDialog } from './dialogs.jsx';
import { fileUrl, Viewer } from './viewer.jsx';

/** One line in the contents list. */
function Lesson( { item, file, isOpen, selecting, selected, onSelect, onTick, menu } ) {
	const name = nameOf( file.path );
	return (
		<li className={ isOpen ? 'is-open' : undefined }>
			{ selecting
				? <CheckboxControl __nextHasNoMarginBottom label={ name } checked={ selected } onChange={ onSelect } />
				: (
					<>
						<input type="checkbox" checked={ file.done } onChange={ ( e ) => onTick( file, e.target.checked ) } aria-label={ /* translators: %s: file name. */ sprintf( __( 'Done: %s', 'liteforge-site-tools' ), name ) } />
						<a href={ `#item=${ item.id }&file=${ file.id }` } aria-current={ isOpen ? 'true' : undefined }>
							<span className={ `dashicons dashicons-${ iconOf( file.kind ) }` } aria-hidden="true" />
							<span className="lfst-library-name">{ name }</span>
							<span className="lfst-library-size">{ bytes( file.bytes ) }</span>
						</a>
						<DropdownMenu icon="ellipsis" label={ /* translators: %s: file name. */ sprintf( __( 'Actions for %s', 'liteforge-site-tools' ), name ) } controls={ menu } toggleProps={ { size: 'small' } } />
					</>
				) }
		</li>
	);
}

/** The contents list, with folders as chapters. */
function Contents( { data, detail, open, locked, onTick, onDialog, onCover, onUnpack } ) {
	const [ selecting, setSelecting ] = useState( false );
	const [ selected, setSelected ] = useState( [] );
	const [ withExtra, setWithExtra ] = useState( false );
	const { item, files } = detail;
	const extra = files.filter( ( f ) => f.extra ).length;
	const list = useMemo( () => chapters( files.filter( ( f ) => withExtra || selecting || ! f.extra ) ), [ files, withExtra, selecting ] );
	/** Leaves the selection. */
	const leave = () => {
		setSelecting( false );
		setSelected( [] );
	};
	useEffect( () => setSelected( ( now ) => now.filter( ( p ) => files.some( ( f ) => f.path === p ) ) ), [ files ] );
	/** Selects or deselects some paths. */
	const choose = ( paths, on ) => setSelected( ( now ) => ( on ? [ ...new Set( [ ...now, ...paths ] ) ] : now.filter( ( p ) => ! paths.includes( p ) ) ) );
	/** Actions for one file. */
	const menu = ( file ) => [
		{ title: __( 'Download', 'liteforge-site-tools' ), onClick: () => window.location.assign( fileUrl( data, file ) ) },
		{ title: __( 'Rename', 'liteforge-site-tools' ), isDisabled: locked, onClick: () => onDialog( { kind: 'rename', path: file.path } ) },
		{ title: __( 'Move', 'liteforge-site-tools' ), isDisabled: locked, onClick: () => onDialog( { kind: 'move', paths: [ file.path ] } ) },
		file.kind === 'image' && { title: __( 'Use as cover', 'liteforge-site-tools' ), onClick: () => onCover( file ) },
		data.unpack && extensionOf( file.path ) === 'zip' && { title: __( 'Unpack into this item', 'liteforge-site-tools' ), isDisabled: locked, onClick: () => onUnpack( file ) },
		{ title: __( 'Delete', 'liteforge-site-tools' ), isDisabled: locked, onClick: () => onDialog( { kind: 'remove', paths: [ file.path ] } ) },
	].filter( Boolean );
	const count = selected.length;
	return (
		<nav className="lfst-library-contents" aria-label={ __( 'Contents', 'liteforge-site-tools' ) }>
			<div className="lfst-library-contents-head">
				<h3>{ __( 'Contents', 'liteforge-site-tools' ) }</h3>
				{ files.length > 0 && <Button variant="link" disabled={ locked } onClick={ () => ( selecting ? leave() : setSelecting( true ) ) }>{ selecting ? __( 'Stop selecting', 'liteforge-site-tools' ) : __( 'Select several', 'liteforge-site-tools' ) }</Button> }
			</div>
			{ selecting && (
				<div className="lfst-library-row">
					<span role="status">{ /* translators: %d: number of files. */ sprintf( _n( '%d selected', '%d selected', count, 'liteforge-site-tools' ), count ) }</span>
					<Button variant="secondary" size="small" disabled={ ! count || locked } onClick={ () => onDialog( { kind: 'move', paths: selected } ) }>{ __( 'Move', 'liteforge-site-tools' ) }</Button>
					<Button variant="secondary" size="small" isDestructive disabled={ ! count || locked } onClick={ () => onDialog( { kind: 'remove', paths: selected } ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button>
				</div>
			) }
			{ list.map( ( chapter ) => {
				const paths = chapter.files.map( ( f ) => f.path );
				const label = chapter.folder.split( '/' ).join( ' › ' );
				const lines = (
					<ul>
						{ chapter.files.map( ( file ) => <Lesson key={ file.id } item={ item } file={ file } isOpen={ file.id === open } selecting={ selecting } selected={ selected.includes( file.path ) } onSelect={ ( on ) => choose( [ file.path ], on ) } onTick={ onTick } menu={ menu( file ) } /> ) }
					</ul>
				);
				if ( ! chapter.folder ) return <div key="">{ lines }</div>;
				return (
					<details key={ chapter.folder } open className="lfst-library-chapter">
						<summary>
							<span>{ label }</span>
							<span className="lfst-library-size">{ `${ chapter.files.filter( ( f ) => f.done ).length }/${ chapter.files.length }` }</span>
						</summary>
						<div className="lfst-library-chapter-tools">
							{ selecting
								? <CheckboxControl __nextHasNoMarginBottom label={ __( 'Select this folder', 'liteforge-site-tools' ) } checked={ paths.every( ( p ) => selected.includes( p ) ) } onChange={ ( on ) => choose( paths, on ) } />
								: (
									<>
										<Button variant="link" disabled={ locked } aria-label={ /* translators: %s: folder. */ sprintf( __( 'Rename folder %s', 'liteforge-site-tools' ), label ) } onClick={ () => onDialog( { kind: 'rename', path: `${ chapter.folder }/` } ) }>{ __( 'Rename', 'liteforge-site-tools' ) }</Button>
										<Button variant="link" disabled={ locked } aria-label={ /* translators: %s: folder. */ sprintf( __( 'Move folder %s', 'liteforge-site-tools' ), label ) } onClick={ () => onDialog( { kind: 'move', paths: [ `${ chapter.folder }/` ] } ) }>{ __( 'Move', 'liteforge-site-tools' ) }</Button>
										<Button variant="link" isDestructive disabled={ locked } aria-label={ /* translators: %s: folder. */ sprintf( __( 'Delete folder %s', 'liteforge-site-tools' ), label ) } onClick={ () => onDialog( { kind: 'remove', paths: [ `${ chapter.folder }/` ] } ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button>
									</>
								) }
						</div>
						{ lines }
					</details>
				);
			} ) }
			{ ! files.length && <p>{ __( 'This item has no files yet.', 'liteforge-site-tools' ) }</p> }
			{ extra > 0 && ! selecting && <Button variant="link" onClick={ () => setWithExtra( ! withExtra ) }>{ withExtra ? __( 'Hide pictures, styles and scripts', 'liteforge-site-tools' ) : /* translators: %d: number of files. */ sprintf( _n( 'Show %d picture, style or script that belongs to the pages', 'Show %d pictures, styles and scripts that belong to the pages', extra, 'liteforge-site-tools' ), extra ) }</Button> }
		</nav>
	);
}

/** An item as a course: what it is about, its contents and a viewer. */
export function Detail( { data, categories, place, locked, revision, onPick, onReload, onUnpack } ) {
	const [ detail, setDetail ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ dialog, setDialog ] = useState( null );
	const top = useRef();
	const id = place.item;

	/** Reads the item again. */
	const reload = useCallback( async () => {
		try {
			setDetail( await get( `/items/${ id }` ) );
		} catch ( e ) {
			setError( e.message );
		}
	}, [ id ] );
	useEffect( () => {
		setDetail( null );
		setError( '' );
	}, [ id ] );
	useEffect( () => { reload(); }, [ reload, revision ] );

	const order = useMemo( () => ( detail ? chapters( detail.files.filter( ( f ) => ! f.extra || f.id === place.file ) ).flatMap( ( c ) => c.files ) : [] ), [ detail, place.file ] );
	const at = order.findIndex( ( f ) => f.id === place.file );
	const file = order[ at ];

	// An item with one file has nothing to choose from, so it opens at once.
	useEffect( () => {
		if ( detail && ! place.file && order.length === 1 ) go( id, order[ 0 ].id, true );
	}, [ detail, place.file ] );
	useEffect( () => {
		if ( ! file ) return;
		post( '/progress', { file: file.id } ).catch( () => {} );
		top.current?.focus( { preventScroll: true } );
		top.current?.scrollIntoView( { block: 'nearest' } );
	}, [ file?.id ] );

	/** Changes a tick at once, and takes it back when the server did not save it. */
	const tick = async ( target, done ) => {
		/** Shows a tick. */
		const show = ( value ) => setDetail( ( now ) => {
			const files = now.files.map( ( f ) => ( f.id === target.id ? { ...f, done: value } : f ) );
			return { ...now, files, item: { ...now.item, done: files.filter( ( f ) => f.done && ! f.extra ).length } };
		} );
		show( done );
		try {
			await post( '/progress', { file: target.id, done } );
			onReload();
		} catch ( e ) {
			show( ! done );
			setError( e.message );
		}
	};

	/** Makes the cover from a picture of the item. */
	const makeCover = async ( picture ) => {
		setError( '' );
		try {
			const response = await window.fetch( fileUrl( data, picture, true ) );
			if ( ! response.ok ) throw new Error( __( 'The picture could not be loaded. Reload this page and try again.', 'liteforge-site-tools' ) );
			await send( `/items/${ id }/cover`, await shrink( await response.blob() ) );
			await Promise.all( [ reload(), onReload() ] );
		} catch ( e ) {
			setError( e.message );
		}
	};
	const back = <p><a href="#">{ `← ${ __( 'All items', 'liteforge-site-tools' ) }` }</a></p>;
	if ( ! detail ) return <>{ back }{ error ? <Notice status="error" isDismissible={ false }>{ error }</Notice> : <Spinner /> }</>;
	const { item, files } = detail;
	const folders = [ ...new Set( files.flatMap( ( f ) => {
		const parts = folderOf( f.path ).split( '/' ).filter( Boolean );
		return parts.map( ( _, i ) => parts.slice( 0, i + 1 ).join( '/' ) );
	} ) ) ].sort();
	const resume = order.find( ( f ) => f.id === detail.last && ! f.done ) || order.find( ( f ) => ! f.done ) || order[ 0 ];
	const next = order[ at + 1 ];
	/** Closes the dialog and shows the result. */
	const finish = async () => {
		await Promise.all( [ reload(), onReload() ] );
		setDialog( null );
	};
	const count = dialog?.paths?.length || 0;
	return (
		<div className="lfst-library-detail">
			{ back }
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<header className="lfst-library-head">
				<Cover data={ data } item={ item } />
				<div>
					<p className="lfst-library-labels"><span>{ KINDS[ item.kind ] || KINDS.other }</span>{ item.category && <span>{ item.category }</span> }</p>
					<h2>{ item.title }</h2>
					{ item.description && <p className="lfst-library-description">{ item.description }</p> }
					<p className="lfst-library-facts">
						<span>{ /* translators: %d: number of files. */ sprintf( _n( '%d file', '%d files', item.files, 'liteforge-site-tools' ), item.files ) }</span>
						<span>{ bytes( item.bytes ) }</span>
						<span>{ /* translators: %s: date. */ sprintf( __( 'Added %s', 'liteforge-site-tools' ), day( item.created ) ) }</span>
					</p>
					<ProgressBar item={ item } />
					<div className="lfst-library-row">
						{ files.length > 0 && <Button __next40pxDefaultSize variant="secondary" href={ `${ data.exportUrl }&item=${ item.id }` }>{ __( 'Download everything as ZIP', 'liteforge-site-tools' ) }</Button> }
						<Button __next40pxDefaultSize variant="secondary" onClick={ () => setDialog( { kind: 'edit' } ) }>{ __( 'Edit', 'liteforge-site-tools' ) }</Button>
						<Button __next40pxDefaultSize variant="tertiary" isDestructive disabled={ locked } onClick={ () => setDialog( { kind: 'delete' } ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button>
					</div>
				</div>
			</header>
			<div className="lfst-library-course">
				<div className="lfst-library-side">
					<Contents data={ data } detail={ detail } open={ place.file } locked={ locked } onTick={ tick } onDialog={ setDialog } onCover={ makeCover } onUnpack={ onUnpack } />
					<div className="lfst-library-more">
						<p>{ locked ? __( 'You can add more when the current upload has finished.', 'liteforge-site-tools' ) : __( 'Drop files or folders on this page to add them, or:', 'liteforge-site-tools' ) }</p>
						{ ! locked && <div className="lfst-library-row"><PickButtons onPick={ onPick } /></div> }
					</div>
				</div>
				<section className="lfst-library-stage" aria-label={ __( 'Viewer', 'liteforge-site-tools' ) }>
					{ file
						? (
							<>
								<div className="lfst-library-stage-head">
									<h3 ref={ top } tabIndex={ -1 }>{ nameOf( file.path ) }</h3>
									<a href={ fileUrl( data, file ) }>{ __( 'Download', 'liteforge-site-tools' ) }</a>
								</div>
								<Viewer data={ data } detail={ detail } file={ file } onReload={ reload } onUnpack={ onUnpack } />
								<div className="lfst-library-steps">
									<Button __next40pxDefaultSize variant="secondary" disabled={ at < 1 } onClick={ () => go( id, order[ at - 1 ].id ) }>{ __( 'Previous', 'liteforge-site-tools' ) }</Button>
									{ ! file.extra && <CheckboxControl __nextHasNoMarginBottom label={ __( 'Done', 'liteforge-site-tools' ) } checked={ file.done } onChange={ ( on ) => tick( file, on ) } /> }
									<Button __next40pxDefaultSize variant="secondary" disabled={ ! next } onClick={ () => go( id, next.id ) }>{ __( 'Next', 'liteforge-site-tools' ) }</Button>
									{ next && ! file.done && ! file.extra && <Button __next40pxDefaultSize variant="primary" onClick={ () => { tick( file, true ); go( id, next.id ); } }>{ __( 'Done, go to the next', 'liteforge-site-tools' ) }</Button> }
								</div>
							</>
						)
						: (
							<div className="lfst-library-blank">
								<p>{ place.file ? __( 'This file is not in the item any more.', 'liteforge-site-tools' ) : resume ? __( 'Choose something from the contents list.', 'liteforge-site-tools' ) : __( 'Add files to fill this item.', 'liteforge-site-tools' ) }</p>
								{ resume && <Button __next40pxDefaultSize variant="primary" onClick={ () => go( id, resume.id ) }>{ detail.last ? /* translators: %s: file name. */ sprintf( __( 'Continue with %s', 'liteforge-site-tools' ), nameOf( resume.path ) ) : __( 'Start', 'liteforge-site-tools' ) }</Button> }
							</div>
						) }
				</section>
			</div>
			{ dialog?.kind === 'edit' && <EditDialog item={ item } categories={ categories } coverUrl={ coverUrl( data, item ) } onClose={ () => setDialog( null ) } onDone={ finish } /> }
			{ dialog?.kind === 'rename' && <RenameDialog item={ item } path={ dialog.path } onClose={ () => setDialog( null ) } onDone={ finish } /> }
			{ dialog?.kind === 'move' && <MoveDialog item={ item } paths={ dialog.paths } folders={ folders } onClose={ () => setDialog( null ) } onDone={ finish } /> }
			{ dialog?.kind === 'remove' && (
				<DeleteDialog
					title={ __( 'Delete these files?', 'liteforge-site-tools' ) }
					text={ count === 1 ? dialog.paths[ 0 ] : /* translators: %d: number of files. */ sprintf( _n( '%d selected file is removed from this item.', '%d selected files are removed from this item.', count, 'liteforge-site-tools' ), count ) }
					trash={ data.trash }
					action={ async () => { for ( let i = 0; i < count; i += 100 ) await post( `/items/${ id }/remove`, { paths: dialog.paths.slice( i, i + 100 ) } ); } }
					onClose={ () => setDialog( null ) }
					onDone={ finish }
				/>
			) }
			{ dialog?.kind === 'delete' && (
				<DeleteDialog
					title={ /* translators: %s: name of an item. */ sprintf( __( 'Delete “%s”?', 'liteforge-site-tools' ), item.title ) }
					text={ /* translators: 1: number of files, 2: size. */ sprintf( _n( 'The item and its %1$d file (%2$s) leave the library.', 'The item and its %1$d files (%2$s) leave the library.', files.length, 'liteforge-site-tools' ), files.length, bytes( item.bytes ) ) }
					trash={ data.trash }
					action={ () => post( `/items/${ id }/delete` ) }
					onClose={ () => setDialog( null ) }
					onDone={ async () => { await onReload(); go( 0, 0, true ); } }
				/>
			) }
		</div>
	);
}
