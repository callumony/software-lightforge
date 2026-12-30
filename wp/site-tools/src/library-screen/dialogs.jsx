import { useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Modal, Notice, TextareaControl, TextControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { folderOf, nameOf, post, send, shrink } from './api.js';

/** Buttons at the end of a dialog. */
export function Buttons( { onClose, label, busy, disabled, isDestructive, onClick } ) {
	return (
		<div className="lfst-library-buttons">
			<Button __next40pxDefaultSize variant="tertiary" onClick={ onClose }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button>
			<Button __next40pxDefaultSize variant="primary" type={ onClick ? 'button' : 'submit' } isDestructive={ isDestructive } isBusy={ busy } disabled={ busy || disabled } onClick={ onClick }>{ label }</Button>
		</div>
	);
}

/** Text field that suggests what exists already. */
export function Suggest( { id, options, ...props } ) {
	return (
		<>
			<TextControl __nextHasNoMarginBottom __next40pxDefaultSize list={ id } { ...props } />
			<datalist id={ id }>{ options.map( ( o ) => <option key={ o } value={ o } /> ) }</datalist>
		</>
	);
}

/** Name, category, description and cover, used before and after an upload. */
export function AboutFields( { value, onChange, categories, coverUrl } ) {
	const preview = useMemo( () => ( value.cover ? URL.createObjectURL( value.cover ) : '' ), [ value.cover ] );
	const [ error, setError ] = useState( '' );
	useEffect( () => () => { if ( preview ) URL.revokeObjectURL( preview ); }, [ preview ] );

	/** Makes the chosen picture small before it is shown and sent. */
	const pick = async ( e ) => {
		const file = e.target.files[ 0 ];
		if ( ! file ) return;
		setError( '' );
		try {
			onChange( { ...value, cover: await shrink( file ), removeCover: false } );
		} catch ( problem ) {
			setError( problem.message );
			e.target.value = '';
		}
	};
	const shown = preview || ( value.removeCover ? '' : coverUrl );
	return (
		<div className="lfst-library-fields">
			<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name', 'liteforge-site-tools' ) } value={ value.title } maxLength={ 200 } required onChange={ ( title ) => onChange( { ...value, title } ) } />
			<Suggest id="lfst-library-categories" options={ categories } label={ __( 'Category', 'liteforge-site-tools' ) } help={ __( 'Choose one or type a new one. Leave it empty for no category.', 'liteforge-site-tools' ) } value={ value.category } maxLength={ 100 } onChange={ ( category ) => onChange( { ...value, category } ) } />
			<TextareaControl __nextHasNoMarginBottom label={ __( 'Description', 'liteforge-site-tools' ) } value={ value.description } maxLength={ 5000 } rows={ 3 } onChange={ ( description ) => onChange( { ...value, description } ) } />
			<div className="lfst-library-cover-field">
				{ shown && <img src={ shown } alt={ __( 'Current cover', 'liteforge-site-tools' ) } /> }
				<div>
					<label htmlFor="lfst-library-cover">{ __( 'Cover picture', 'liteforge-site-tools' ) }</label>
					<input id="lfst-library-cover" type="file" accept="image/*" onChange={ pick } />
					<p className="description">{ __( 'Shown on the card. It is made small and saved as WebP.', 'liteforge-site-tools' ) }</p>
					{ shown && <Button variant="link" isDestructive onClick={ () => onChange( { ...value, cover: null, removeCover: true } ) }>{ __( 'Remove the cover', 'liteforge-site-tools' ) }</Button> }
				</div>
			</div>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
		</div>
	);
}

/** Runs the action of a dialog, and keeps the dialog open when it fails. */
function useAction( onDone ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	/** Runs one action. */
	const run = async ( action ) => {
		setBusy( true );
		setError( '' );
		try {
			await onDone( await action() );
		} catch ( e ) {
			setError( e.message );
			setBusy( false );
		}
	};
	return { busy, error: error && <Notice status="error" isDismissible={ false }>{ error }</Notice>, run };
}

/** Changes what the card says. */
export function EditDialog( { item, categories, coverUrl, onClose, onDone } ) {
	const [ value, setValue ] = useState( { title: item.title, category: item.category, description: item.description, cover: null, removeCover: false } );
	const { busy, error, run } = useAction( onDone );

	/** Saves text first, then the cover. */
	const save = ( e ) => {
		e.preventDefault();
		run( async () => {
			await post( `/items/${ item.id }`, { title: value.title, category: value.category, description: value.description } );
			if ( value.cover ) await send( `/items/${ item.id }/cover`, value.cover );
			else if ( value.removeCover && item.cover ) await send( `/items/${ item.id }/cover`, '' );
		} );
	};
	return (
		<Modal title={ __( 'Edit item', 'liteforge-site-tools' ) } onRequestClose={ onClose } size="medium">
			<form onSubmit={ save }>
				<AboutFields value={ value } onChange={ setValue } categories={ categories } coverUrl={ coverUrl } />
				{ error }
				<Buttons onClose={ onClose } label={ __( 'Save', 'liteforge-site-tools' ) } busy={ busy } disabled={ ! value.title.trim() } />
			</form>
		</Modal>
	);
}

/** Asks before something is deleted, and says whether it can be restored. */
export function DeleteDialog( { title, text, trash, action, onClose, onDone } ) {
	const { busy, error, run } = useAction( onDone );
	return (
		<Modal title={ title } onRequestClose={ onClose } size="medium">
			<p>{ text }</p>
			<p>{ trash ? __( 'You can restore it from the Trash screen until the trash is emptied.', 'liteforge-site-tools' ) : <strong>{ __( 'The trash is switched off, so this cannot be undone.', 'liteforge-site-tools' ) }</strong> }</p>
			{ error }
			<Buttons onClose={ onClose } label={ trash ? __( 'Move to trash', 'liteforge-site-tools' ) : __( 'Delete permanently', 'liteforge-site-tools' ) } busy={ busy } isDestructive onClick={ () => run( action ) } />
		</Modal>
	);
}

/** Renames a file or folder. */
export function RenameDialog( { item, path, onClose, onDone } ) {
	const isFolder = path.endsWith( '/' );
	const plain = path.replace( /\/$/, '' );
	const [ name, setName ] = useState( nameOf( plain ) );
	const { busy, error, run } = useAction( onDone );

	/** Keeps the folder and changes the last part. */
	const save = ( e ) => {
		e.preventDefault();
		const folder = folderOf( plain );
		run( () => post( `/items/${ item.id }/move`, { moves: [ { from: path, to: `${ folder ? `${ folder }/` : '' }${ name.trim() }` } ] } ) );
	};
	return (
		<Modal title={ isFolder ? __( 'Rename folder', 'liteforge-site-tools' ) : __( 'Rename file', 'liteforge-site-tools' ) } onRequestClose={ onClose } size="medium">
			<form onSubmit={ save }>
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'New name', 'liteforge-site-tools' ) } help={ isFolder ? undefined : __( 'The ending, such as .pdf, decides how the file is shown. Links in web pages that lead to the old name stop working.', 'liteforge-site-tools' ) } value={ name } onChange={ setName } />
				{ error }
				<Buttons onClose={ onClose } label={ __( 'Rename', 'liteforge-site-tools' ) } busy={ busy } disabled={ ! name.trim() || /[\\/]/.test( name ) } />
			</form>
		</Modal>
	);
}

/** Moves files and folders into another folder of the item. */
export function MoveDialog( { item, paths, folders, onClose, onDone } ) {
	const [ folder, setFolder ] = useState( '' );
	const { busy, error, run } = useAction( onDone );

	/** Keeps the names and changes the folder. */
	const save = ( e ) => {
		e.preventDefault();
		const target = folder.trim().replace( /^\/+|\/+$/g, '' );
		run( () => post( `/items/${ item.id }/move`, { moves: paths.map( ( path ) => ( { from: path, to: `${ target ? `${ target }/` : '' }${ nameOf( path.replace( /\/$/, '' ) ) }` } ) ) } ) );
	};
	const count = paths.length;
	return (
		<Modal title={ /* translators: %d: number of files and folders. */ sprintf( _n( 'Move %d entry', 'Move %d entries', count, 'liteforge-site-tools' ), count ) } onRequestClose={ onClose } size="medium">
			<form onSubmit={ save }>
				<Suggest id="lfst-library-folders" options={ folders } label={ __( 'Folder', 'liteforge-site-tools' ) } help={ __( 'Choose a folder or type a new one. Use a slash for a folder inside a folder: Week 1/Extras. Leave it empty for the top of the item.', 'liteforge-site-tools' ) } value={ folder } onChange={ setFolder } />
				{ error }
				<Buttons onClose={ onClose } label={ __( 'Move', 'liteforge-site-tools' ) } busy={ busy } />
			</form>
		</Modal>
	);
}

/** Renames, merges and removes categories. */
export function CategoriesDialog( { categories, onClose, onDone } ) {
	const [ from, setFrom ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const { busy, error, run } = useAction( async () => { setFrom( '' ); await onDone(); } );
	/** Sends the new name. An empty one removes the category. */
	const save = ( category, to ) => run( () => post( '/categories', { from: category, to } ) );
	return (
		<Modal title={ __( 'Categories', 'liteforge-site-tools' ) } onRequestClose={ onClose } size="medium">
			<p>{ __( 'Give a category the name of another one to merge the two. Removing a category keeps its items.', 'liteforge-site-tools' ) }</p>
			{ error }
			<ul className="lfst-library-categories">
				{ categories.map( ( c ) => (
					<li key={ c }>
						{ from === c
							? (
								<form onSubmit={ ( e ) => { e.preventDefault(); save( c, name.trim() ); } }>
									<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'New name', 'liteforge-site-tools' ) } hideLabelFromVision value={ name } maxLength={ 100 } onChange={ setName } />
									<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! name.trim() }>{ __( 'Save', 'liteforge-site-tools' ) }</Button>
								</form>
							)
							: (
								<>
									<span>{ c }</span>
									<Button variant="link" aria-label={ /* translators: %s: category. */ sprintf( __( 'Rename %s', 'liteforge-site-tools' ), c ) } onClick={ () => { setFrom( c ); setName( c ); } }>{ __( 'Rename', 'liteforge-site-tools' ) }</Button>
									<Button variant="link" isDestructive disabled={ busy } aria-label={ /* translators: %s: category. */ sprintf( __( 'Remove %s', 'liteforge-site-tools' ), c ) } onClick={ () => save( c, '' ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button>
								</>
							) }
					</li>
				) ) }
			</ul>
			<div className="lfst-library-buttons"><Button __next40pxDefaultSize variant="primary" onClick={ onClose }>{ __( 'Done', 'liteforge-site-tools' ) }</Button></div>
		</Modal>
	);
}
