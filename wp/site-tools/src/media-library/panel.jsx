import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { canManage, changeFolder, colours, createFolder, deleteFolder, flatten, isInside, moveFiles, UNSORTED, useTree } from './store.js';

const COLLAPSED = 'lfst-media-collapsed';
const TYPE = 'application/x-lfst-media';

const COLOUR_NAMES = {
	'': __( 'No colour', 'liteforge-site-tools' ),
	red: __( 'Red', 'liteforge-site-tools' ),
	orange: __( 'Orange', 'liteforge-site-tools' ),
	yellow: __( 'Yellow', 'liteforge-site-tools' ),
	green: __( 'Green', 'liteforge-site-tools' ),
	blue: __( 'Blue', 'liteforge-site-tools' ),
	purple: __( 'Purple', 'liteforge-site-tools' ),
	grey: __( 'Grey', 'liteforge-site-tools' ),
};

/** What is being dragged. Browsers hide the data itself until the drop. */
let dragged = null;

export function startFileDrag( event, ids ) {
	dragged = { files: ids };
	event.dataTransfer.setData( TYPE, ids.join( ',' ) );
	event.dataTransfer.effectAllowed = 'move';
	// Without this the browser shows only the one picture, whatever the selection.
	const label = document.createElement( 'div' );
	label.className = 'lfst-folders-drag';
	/* translators: %d: number of files. */
	label.textContent = sprintf( _n( '%d file', '%d files', ids.length, 'liteforge-site-tools' ), ids.length );
	document.body.append( label );
	event.dataTransfer.setDragImage( label, 10, 10 );
	setTimeout( () => label.remove() );
}
document.addEventListener( 'dragend', () => { dragged = null; } );
// WordPress covers the whole page with “Drop files to upload” for any drag, also for one that starts here.
document.addEventListener( 'dragover', ( event ) => {
	if ( dragged && ! event.target.closest?.( '.lfst-folders' ) ) {
		event.stopPropagation();
	}
}, true );

function accepts( target ) {
	if ( ! dragged ) {
		return false;
	}
	if ( dragged.files ) {
		return target !== 0;
	}
	return target !== UNSORTED && ! ( target > 0 && isInside( target, dragged.folder ) );
}

function readCollapsed() {
	try {
		return JSON.parse( window.localStorage.getItem( COLLAPSED ) ) || [];
	} catch {
		return [];
	}
}

function Icon( { colour } ) {
	return <span className={ `dashicons dashicons-category lfst-folder-icon is-${ colour || 'none' }` } aria-hidden="true" />;
}

function FolderSelect( { label, value, onChange, root, exclude } ) {
	const { folders } = useTree();
	return (
		<label>
			<span>{ label }</span>
			<select value={ value } onChange={ ( e ) => onChange( Number( e.target.value ) ) }>
				<option value={ root.value }>{ root.label }</option>
				{ flatten( folders ).filter( ( f ) => ! exclude || ! isInside( f.id, exclude ) ).map( ( f ) => <option key={ f.id } value={ f.id }>{ '  '.repeat( f.depth ) + f.name }</option> ) }
			</select>
		</label>
	);
}

/**
 * The folder tree with its actions. Everything that can be dragged can also be done with buttons and menus.
 *
 * @param {Object}   props
 * @param {number}   props.current    Open folder, 0 for all files.
 * @param {Function} props.onOpen     Opens a folder.
 * @param {number[]} props.selected   Selected attachment IDs.
 * @param {Function} props.onMoved    Called after files were moved.
 * @param {string}   props.selectHint How files are selected in this view.
 */
export function FolderPanel( { current, onOpen, selected, onMoved, selectHint } ) {
	const tree = useTree();
	const [ collapsed, setCollapsed ] = useState( readCollapsed );
	const [ form, setForm ] = useState( '' );
	const [ value, setValue ] = useState( '' );
	const [ destination, setDestination ] = useState( UNSORTED );
	const [ over, setOver ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ status, setStatus ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const root = useRef();
	const opener = useRef();
	const open = tree.folders.find( ( f ) => f.id === current );

	useEffect( () => {
		try {
			window.localStorage.setItem( COLLAPSED, JSON.stringify( collapsed ) );
		} catch {}
	}, [ collapsed ] );
	useEffect( () => { setForm( '' ); setError( '' ); }, [ current ] );
	useEffect( () => {
		if ( form ) {
			root.current.querySelector( '.lfst-folders-form input, .lfst-folders-form select, .lfst-folders-form button' )?.focus();
		}
	}, [ form ] );
	useEffect( () => {
		if ( current > 0 && ! open ) {
			onOpen( 0 );
		}
	}, [ current, open ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const run = async ( work, message ) => {
		setBusy( true );
		setError( '' );
		setStatus( '' );
		try {
			const result = await work();
			setForm( '' );
			setStatus( typeof message === 'function' ? message( result ) : message );
			opener.current?.focus();
			setBusy( false );
			return result;
		} catch ( e ) {
			setError( e.message || __( 'The server did not answer. Try again.', 'liteforge-site-tools' ) );
			setBusy( false );
		}
	};
	const move = async ( ids, folder ) => {
		const result = await run( () => moveFiles( ids, folder ), ( r ) => {
			/* translators: %d: number of files. */
			const done = sprintf( _n( '%d file moved.', '%d files moved.', r.moved.length, 'liteforge-site-tools' ), r.moved.length );
			/* translators: %d: number of files. */
			return r.refused.length ? `${ done } ${ sprintf( _n( '%d file was not moved, because you may not edit it.', '%d files were not moved, because you may not edit them.', r.refused.length, 'liteforge-site-tools' ), r.refused.length ) }` : done;
		} );
		if ( result ) {
			onMoved( result.moved, folder );
		}
	};
	const moveFolder = ( id, parent ) => run( () => changeFolder( id, { parent } ), __( 'Folder moved.', 'liteforge-site-tools' ) );
	const show = ( name, initialValue, event ) => {
		opener.current = event.currentTarget;
		setError( '' );
		setValue( initialValue );
		setForm( form === name ? '' : name );
	};
	const submit = async ( event ) => {
		event.preventDefault();
		if ( form === 'new' ) {
			const result = await run( () => createFolder( value, Math.max( current, 0 ) ), __( 'Folder created.', 'liteforge-site-tools' ) );
			if ( result ) {
				setCollapsed( collapsed.filter( ( id ) => id !== current ) );
			}
		} else if ( form === 'rename' ) {
			run( () => changeFolder( current, { name: value } ), __( 'Folder renamed.', 'liteforge-site-tools' ) );
		} else if ( form === 'move' ) {
			moveFolder( current, value );
		} else if ( form === 'colour' ) {
			run( () => changeFolder( current, { colour: value } ), __( 'Colour changed.', 'liteforge-site-tools' ) );
		} else if ( form === 'delete' ) {
			const parent = open.parent;
			const result = await run( () => deleteFolder( current ), __( 'Folder deleted. Its files are still in the library.', 'liteforge-site-tools' ) );
			if ( result ) {
				onOpen( parent );
			}
		}
	};

	const drop = ( target ) => ( {
		onDragOver: ( event ) => {
			if ( accepts( target ) ) {
				event.preventDefault();
				event.stopPropagation();
				event.dataTransfer.dropEffect = 'move';
				setOver( target );
			}
		},
		onDragLeave: () => setOver( null ),
		onDrop: ( event ) => {
			if ( ! accepts( target ) ) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			const item = dragged;
			dragged = null;
			setOver( null );
			if ( item.files ) {
				move( item.files, target );
			} else {
				moveFolder( item.folder, target );
			}
		},
	} );
	const button = ( id, label, count, icon, extra = {} ) => (
		<button type="button" className={ `lfst-folder${ over === id ? ' is-over' : '' }` } aria-current={ current === id ? 'true' : undefined } onClick={ () => onOpen( id ) } { ...drop( id ) } { ...extra }>
			{ icon }<span className="lfst-folder-name">{ label }</span> <span className="lfst-folder-count"><span aria-hidden="true">{ count }</span><span className="screen-reader-text">{ /* translators: %d: number of files. */ sprintf( _n( '%d file', '%d files', count, 'liteforge-site-tools' ), count ) }</span></span>
		</button>
	);
	const branch = ( parent ) => {
		const folders = tree.folders.filter( ( f ) => f.parent === parent );
		return folders.length > 0 && (
			<ul>
				{ folders.map( ( folder ) => {
					const hasChildren = tree.folders.some( ( f ) => f.parent === folder.id );
					const closed = collapsed.includes( folder.id );
					return (
						<li key={ folder.id }>
							<div className="lfst-folder-row">
								{ hasChildren ? (
									<button type="button" className="lfst-folder-toggle" aria-expanded={ ! closed } onClick={ () => setCollapsed( closed ? collapsed.filter( ( id ) => id !== folder.id ) : [ ...collapsed, folder.id ] ) }>
										<span className={ `dashicons dashicons-arrow-${ closed ? 'right' : 'down' }` } aria-hidden="true" />
										<span className="screen-reader-text">{ /* translators: %s: folder name. */ sprintf( __( 'Subfolders of %s', 'liteforge-site-tools' ), folder.name ) }</span>
									</button>
								) : <span className="lfst-folder-toggle" /> }
								{ button( folder.id, folder.name, folder.count, <Icon colour={ folder.colour } />, canManage ? {
									draggable: true,
									onDragStart: ( event ) => {
										dragged = { folder: folder.id };
										event.dataTransfer.setData( TYPE, '' );
										event.dataTransfer.effectAllowed = 'move';
									},
								} : {} ) }
							</div>
							{ hasChildren && ! closed && branch( folder.id ) }
						</li>
					);
				} ) }
			</ul>
		);
	};
	const action = ( name, label, initialValue ) => <button type="button" className="button button-small" aria-expanded={ form === name } disabled={ busy } onClick={ ( e ) => show( name, initialValue, e ) }>{ label }</button>;

	return (
		<section className="lfst-folders" aria-label={ __( 'Folders', 'liteforge-site-tools' ) } ref={ root } onDragOver={ ( e ) => dragged && e.stopPropagation() } onKeyDown={ ( e ) => {
			// Escape closes the small form and not the whole media window.
			if ( e.key === 'Escape' && form ) {
				e.stopPropagation();
				setForm( '' );
				opener.current?.focus();
			}
		} }>
			<div className="lfst-folders-tree">
				<ul>
					<li><div className="lfst-folder-row"><span className="lfst-folder-toggle" />{ button( 0, __( 'All files', 'liteforge-site-tools' ), tree.total, <span className="dashicons dashicons-admin-media" aria-hidden="true" /> ) }</div></li>
					<li><div className="lfst-folder-row"><span className="lfst-folder-toggle" />{ button( UNSORTED, __( 'Unsorted', 'liteforge-site-tools' ), tree.unsorted, <span className="dashicons dashicons-portfolio" aria-hidden="true" /> ) }</div></li>
				</ul>
				{ branch( 0 ) }
			</div>
			<div className="lfst-folders-actions">
				{ action( 'new', open ? __( 'New subfolder', 'liteforge-site-tools' ) : __( 'New folder', 'liteforge-site-tools' ), '' ) }
				{ open && canManage && (
					<>
						{ action( 'rename', __( 'Rename', 'liteforge-site-tools' ), open.name ) }
						{ action( 'move', __( 'Move', 'liteforge-site-tools' ), open.parent ) }
						{ action( 'colour', __( 'Colour', 'liteforge-site-tools' ), open.colour ) }
						{ action( 'delete', __( 'Delete', 'liteforge-site-tools' ), '' ) }
					</>
				) }
			</div>
			{ form && (
				<form className="lfst-folders-form" onSubmit={ submit }>
					{ ( form === 'new' || form === 'rename' ) && <label><span>{ __( 'Folder name', 'liteforge-site-tools' ) }</span><input type="text" required maxLength={ 100 } value={ value } onChange={ ( e ) => setValue( e.target.value ) } /></label> }
					{ form === 'move' && <FolderSelect label={ /* translators: %s: folder name. */ sprintf( __( 'Move “%s” into', 'liteforge-site-tools' ), open.name ) } value={ value } onChange={ setValue } root={ { value: 0, label: __( 'Top level', 'liteforge-site-tools' ) } } exclude={ current } /> }
					{ form === 'colour' && <label><span>{ __( 'Colour', 'liteforge-site-tools' ) }</span><select value={ value } onChange={ ( e ) => setValue( e.target.value ) }>{ colours.map( ( c ) => <option key={ c } value={ c }>{ COLOUR_NAMES[ c ] }</option> ) }</select></label> }
					{ form === 'delete' && <p>{ /* translators: %s: folder name. */ sprintf( __( 'Delete the folder “%s”? Its files are not deleted. Files and subfolders move up one level.', 'liteforge-site-tools' ), open.name ) }</p> }
					<button type="submit" className="button button-primary button-small" disabled={ busy }>{ form === 'delete' ? __( 'Delete folder', 'liteforge-site-tools' ) : __( 'Save', 'liteforge-site-tools' ) }</button>{ ' ' }
					<button type="button" className="button button-small" onClick={ () => { setForm( '' ); opener.current?.focus(); } }>{ __( 'Cancel', 'liteforge-site-tools' ) }</button>
				</form>
			) }
			{ selected.length > 0 ? (
				<form className="lfst-folders-form" onSubmit={ ( e ) => { e.preventDefault(); move( selected, destination ); } }>
					<FolderSelect label={ /* translators: %d: number of files. */ sprintf( _n( 'Move %d selected file to', 'Move %d selected files to', selected.length, 'liteforge-site-tools' ), selected.length ) } value={ destination } onChange={ setDestination } root={ { value: UNSORTED, label: __( 'Unsorted', 'liteforge-site-tools' ) } } />
					<button type="submit" className="button button-small" disabled={ busy }>{ __( 'Move files', 'liteforge-site-tools' ) }</button>
				</form>
			) : <p className="lfst-folders-note">{ selectHint }</p> }
			<p className="lfst-folders-status" role="status">{ status }</p>
			{ error && <p className="lfst-folders-error" role="alert">{ error }</p> }
			<p className="lfst-folders-note">
				{ current > 0 && __( 'New uploads go into the open folder. Searching here also looks in its subfolders.', 'liteforge-site-tools' ) }{ ' ' }
				{ __( 'Folders only organise this library. Moving a file never changes its address.', 'liteforge-site-tools' ) }
			</p>
		</section>
	);
}
