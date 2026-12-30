import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal, Notice, RadioControl, SelectControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { bytes, folderOf, get, nameOf, post, send } from './api.js';
import { chosen, commonFolder } from './upload.js';
import { AboutFields, Buttons, Suggest } from './dialogs.jsx';

/** File name without its ending. */
const stem = ( path ) => nameOf( path ).replace( /(.)\.[^.]+$/, '$1' );

/** Buttons that open the file window. */
export function PickButtons( { onPick, variant = 'secondary' } ) {
	const files = useRef();
	const folder = useRef();
	/** Hands over what was chosen, and lets the same files be chosen again. */
	const pick = ( e ) => {
		const list = chosen( e.target.files );
		e.target.value = '';
		if ( list.length ) onPick( list );
	};
	return (
		<>
			<Button __next40pxDefaultSize variant={ variant } onClick={ () => files.current.click() }>{ __( 'Choose files', 'liteforge-site-tools' ) }</Button>
			<Button __next40pxDefaultSize variant="secondary" onClick={ () => folder.current.click() }>{ __( 'Choose a folder', 'liteforge-site-tools' ) }</Button>
			<input ref={ files } type="file" multiple hidden onChange={ pick } />
			<input ref={ folder } type="file" webkitdirectory="" hidden onChange={ pick } />
		</>
	);
}

/** What was chosen, and what stands in the way of sending it. */
function Chosen( { files, problem } ) {
	const total = files.reduce( ( sum, f ) => sum + f.file.size, 0 );
	return (
		<>
			<details className="lfst-library-chosen">
				<summary>{ /* translators: 1: number of files, 2: size. */ sprintf( _n( '%1$d file, %2$s', '%1$d files, %2$s', files.length, 'liteforge-site-tools' ), files.length, bytes( total ) ) }</summary>
				<ul>{ files.slice( 0, 200 ).map( ( f ) => <li key={ f.path }>{ f.path } <span>{ bytes( f.file.size ) }</span></li> ) }</ul>
				{ files.length > 200 && <p>{ /* translators: %d: number of files. */ sprintf( _n( 'and %d more', 'and %d more', files.length - 200, 'liteforge-site-tools' ), files.length - 200 ) }</p> }
			</details>
			{ problem && <Notice status="error" isDismissible={ false }>{ problem }</Notice> }
		</>
	);
}

/** Why the files cannot be sent, or an empty string. */
function check( files, data ) {
	const large = files.find( ( f ) => f.file.size > data.maxFile );
	if ( large ) {
		/* translators: 1: file name, 2: size limit. */
		return sprintf( __( '“%1$s” is larger than %2$s. Raise the limit in the settings of this feature, or leave it out.', 'liteforge-site-tools' ), large.path, bytes( data.maxFile ) );
	}
	if ( files.length > data.maxFiles ) {
		/* translators: 1: largest number of files, 2: number of chosen files. */
		return sprintf( __( 'One item can hold %1$d files, and you chose %2$d. Put them in a ZIP and keep it as one file, or make several items.', 'liteforge-site-tools' ), data.maxFiles, files.length );
	}
	const { limit, bytes: used, free } = data.storage;
	const total = files.reduce( ( sum, f ) => sum + f.file.size, 0 );
	const left = Math.min( limit ? limit - used : Infinity, free ?? Infinity );
	/* translators: 1: size of the chosen files, 2: size that is left. */
	return total > left ? sprintf( __( 'These files need %1$s, and only %2$s is left. Choose fewer files or make space first.', 'liteforge-site-tools' ), bytes( total ), bytes( Math.max( 0, left ) ) ) : '';
}

/** Asks what to do with ZIP files. */
function ZipChoice( { value, onChange } ) {
	return (
		<RadioControl
			label={ __( 'ZIP files', 'liteforge-site-tools' ) }
			selected={ value }
			options={ [
				{ value: 'unpack', label: __( 'Unpack: show the files inside as a contents list', 'liteforge-site-tools' ) },
				{ value: 'keep', label: __( 'Keep: store the ZIP as one file to download', 'liteforge-site-tools' ) },
			] }
			onChange={ onChange }
		/>
	);
}

/** Makes one or more new items from files. */
export function NewDialog( { data, files, categories, onClose, onStart } ) {
	const top = commonFolder( files );
	const isLoose = files.length > 1 && files.every( ( f ) => ! f.path.includes( '/' ) );
	const hasZip = data.unpack && files.some( ( f ) => /\.zip$/i.test( f.path ) );
	const [ value, setValue ] = useState( { title: top || stem( files[ 0 ].path ), category: '', description: '', cover: null } );
	const [ separate, setSeparate ] = useState( false );
	const [ zip, setZip ] = useState( files.length === 1 ? 'unpack' : 'keep' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const problem = separate ? check( files, { ...data, maxFiles: Infinity } ) : check( files, data );

	/** Makes the items first, so the files have a place to go. */
	const submit = async ( e ) => {
		e.preventDefault();
		setBusy( true );
		setError( '' );
		const groups = separate ? files.map( ( f ) => ( { title: stem( f.path ), files: [ f ] } ) ) : [ { title: value.title, files: top ? files.map( ( f ) => ( { ...f, path: f.path.slice( top.length + 1 ) } ) ) : files } ];
		const tasks = [];
		try {
			for ( const group of groups ) {
				const { id } = await post( '/items', { title: group.title, category: value.category, description: value.description } );
				tasks.push( { item: id, files: group.files, zip: hasZip ? zip : 'keep', isNew: true } );
				if ( value.cover ) await send( `/items/${ id }/cover`, value.cover );
			}
		} catch ( problemNow ) {
			for ( const task of tasks ) await post( `/items/${ task.item }/delete`, { discard: true } ).catch( () => {} );
			setError( problemNow.message );
			setBusy( false );
			return;
		}
		onStart( tasks );
	};
	return (
		<Modal title={ __( 'Add to the library', 'liteforge-site-tools' ) } onRequestClose={ onClose } size="medium">
			<form onSubmit={ submit }>
				<Chosen files={ files } problem={ problem } />
				{ isLoose && <CheckboxControl __nextHasNoMarginBottom label={ __( 'Make a separate item for each file, named after the file', 'liteforge-site-tools' ) } checked={ separate } onChange={ setSeparate } /> }
				{ hasZip && <ZipChoice value={ zip } onChange={ setZip } /> }
				<AboutFields value={ separate ? { ...value, title: __( 'Name of each file', 'liteforge-site-tools' ) } : value } onChange={ ( next ) => setValue( separate ? { ...next, title: value.title } : next ) } categories={ categories } />
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<Buttons onClose={ onClose } label={ __( 'Upload', 'liteforge-site-tools' ) } busy={ busy } disabled={ !! problem || ( ! separate && ! value.title.trim() ) } />
			</form>
		</Modal>
	);
}

/** Adds files to an item that exists. */
export function MoreDialog( { data, files, item, onClose, onStart } ) {
	const hasZip = data.unpack && files.some( ( f ) => /\.zip$/i.test( f.path ) );
	const [ folder, setFolder ] = useState( '' );
	const [ folders, setFolders ] = useState( [] );
	const [ conflict, setConflict ] = useState( 'keep' );
	const [ zip, setZip ] = useState( 'keep' );
	const problem = check( files, { ...data, maxFiles: data.maxFiles - item.files } );
	useEffect( () => {
		// Without the list, the field still takes any folder that is typed.
		get( `/items/${ item.id }` ).then( ( d ) => setFolders( [ ...new Set( d.files.map( ( f ) => folderOf( f.path ) ).filter( Boolean ) ) ].sort() ), () => {} );
	}, [ item.id ] );
	return (
		<Modal title={ /* translators: %s: name of an item. */ sprintf( __( 'Add files to “%s”', 'liteforge-site-tools' ), item.title ) } onRequestClose={ onClose } size="medium">
			<form className="lfst-library-fields" onSubmit={ ( e ) => { e.preventDefault(); onStart( [ { item: item.id, files, folder: folder.trim(), conflict, zip } ] ); } }>
				<Chosen files={ files } problem={ problem } />
				<Suggest id="lfst-library-into" options={ folders } label={ __( 'Folder', 'liteforge-site-tools' ) } help={ __( 'Choose a folder or type a new one. Leave it empty for the top of the item.', 'liteforge-site-tools' ) } value={ folder } onChange={ setFolder } />
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'If a file with the same name is there already', 'liteforge-site-tools' ) }
					value={ conflict }
					options={ [
						{ value: 'keep', label: __( 'Keep both, the new one gets a number', 'liteforge-site-tools' ) },
						{ value: 'replace', label: data.trash ? __( 'Replace it, the old one goes to the trash', 'liteforge-site-tools' ) : __( 'Replace it, the old one is deleted permanently', 'liteforge-site-tools' ) },
						{ value: 'skip', label: __( 'Skip it, the old one stays', 'liteforge-site-tools' ) },
					] }
					onChange={ setConflict }
				/>
				{ hasZip && <ZipChoice value={ zip } onChange={ setZip } /> }
				<Buttons onClose={ onClose } label={ __( 'Upload', 'liteforge-site-tools' ) } disabled={ !! problem } />
			</form>
		</Modal>
	);
}
