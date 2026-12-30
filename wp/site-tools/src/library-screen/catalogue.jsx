import { useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Notice, SearchControl, SelectControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { bytes, compare, day, get, go, iconOf, KINDS, post } from './api.js';
import { PickButtons } from './add.jsx';
import { CategoriesDialog } from './dialogs.jsx';

/** Address of a cover. */
export const coverUrl = ( data, item ) => ( item.cover ? `${ data.fileUrl }&cover=${ item.id }&v=${ item.cover }` : '' );

/** Cover, or a coloured field with an icon. The colour follows from the item, so it stays the same. */
export function Cover( { data, item } ) {
	return (
		<span className={ `lfst-library-cover is-tone-${ item.id % 6 }` }>
			{ item.cover ? <img src={ coverUrl( data, item ) } alt="" loading="lazy" /> : <span className={ `dashicons dashicons-${ iconOf( item.kind ) }` } aria-hidden="true" /> }
		</span>
	);
}

/** How much of an item the current person has finished. */
export function ProgressBar( { item } ) {
	if ( ! item.lessons ) return null;
	/* translators: 1: number of finished files, 2: number of files. */
	const text = sprintf( __( '%1$d of %2$d done', 'liteforge-site-tools' ), item.done, item.lessons );
	return (
		<span className="lfst-library-progress">
			<progress max={ item.lessons } value={ item.done } aria-label={ __( 'Your progress', 'liteforge-site-tools' ) } />
			<span>{ item.done >= item.lessons ? __( 'All done', 'liteforge-site-tools' ) : text }</span>
		</span>
	);
}

/** One card. */
function Card( { data, item } ) {
	return (
		<li className="lfst-library-card" data-item={ item.id }>
			<Cover data={ data } item={ item } />
			<div className="lfst-library-card-text">
				<p className="lfst-library-labels">
					<span>{ KINDS[ item.kind ] || KINDS.other }</span>
					{ item.category && <span>{ item.category }</span> }
				</p>
				<h2><a href={ `#item=${ item.id }` }>{ item.title }</a></h2>
				{ item.description && <p className="lfst-library-short">{ item.description }</p> }
				<p className="lfst-library-facts">
					<span>{ /* translators: %d: number of files. */ sprintf( _n( '%d file', '%d files', item.files, 'liteforge-site-tools' ), item.files ) }</span>
					<span>{ bytes( item.bytes ) }</span>
					<span>{ day( item.created ) }</span>
				</p>
				{ item.done > 0 && <ProgressBar item={ item } /> }
			</div>
		</li>
	);
}

/** Says how much space is used, where the files are, and whether strangers could reach them. */
function StorageInfo( { data, onReload } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const { storage, folder } = data;
	const texts = {
		outside: __( 'The files are in a folder outside the public part of the server, so they have no web address.', 'liteforge-site-tools' ),
		blocked: __( 'The files are in a folder inside the website, but the server refuses to show them. This was tested from the outside.', 'liteforge-site-tools' ),
		unknown: __( 'The files are in a folder inside the website, and this site could not test whether strangers can open them. The folder and the files have random names that nobody can guess. Ask your host whether files in this folder can be downloaded.', 'liteforge-site-tools' ),
	};

	/** Tests the folder from the outside. */
	const check = async () => {
		setBusy( true );
		setError( '' );
		try {
			await post( '/folder/check' );
			await onReload();
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	useEffect( () => { if ( storage.stale && ! data.problem ) check(); }, [] );
	return (
		<>
			{ storage.state === 'open' && (
				<Notice status="error" isDismissible={ false }>
					<p>{ __( 'The library is not fully closed: this server hands out its files to anybody who knows the address. The addresses are random and cannot be guessed, but they should not work at all. Give one of these rules to your host, then test again below.', 'liteforge-site-tools' ) }</p>
					{ storage.rules && <><p>nginx</p><pre>{ storage.rules.nginx }</pre><p>Caddy</p><pre>{ storage.rules.caddy }</pre></> }
				</Notice>
			) }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<details className="lfst-library-storage">
				<summary>
					{ storage.limit
						/* translators: 1: size used, 2: size limit. */
						? sprintf( __( 'Storage: %1$s of %2$s used', 'liteforge-site-tools' ), bytes( storage.bytes ), bytes( storage.limit ) )
						/* translators: %s: size. */
						: sprintf( __( 'Storage: %s used', 'liteforge-site-tools' ), bytes( storage.bytes ) ) }
				</summary>
				{ storage.trashed > 0 && <p>{ /* translators: %s: size. */ sprintf( __( '%s of this is in the trash and is freed when the trash is emptied.', 'liteforge-site-tools' ), bytes( storage.trashed ) ) }</p> }
				{ storage.free !== null && <p>{ /* translators: %s: size. */ sprintf( __( '%s free on this disk, as far as the server says. Your hosting plan can have a lower limit.', 'liteforge-site-tools' ), bytes( storage.free ) ) }</p> }
				{ texts[ storage.state ] && folder.folder && <p>{ texts[ storage.state ] }</p> }
				{ folder.folder && <p><code>{ folder.folder }</code></p> }
				{ data.canSetting && <p><a href="admin.php?page=liteforge-site-tools&tab=library">{ __( 'Change the limits', 'liteforge-site-tools' ) }</a></p> }
				{ storage.state !== 'outside' && <Button variant="secondary" isBusy={ busy } disabled={ busy || !! data.problem } onClick={ check }>{ __( 'Test again', 'liteforge-site-tools' ) }</Button> }
			</details>
		</>
	);
}

const SORTS = {
	new: { label: __( 'Newest first', 'liteforge-site-tools' ), order: ( a, b ) => b.created - a.created || b.id - a.id },
	changed: { label: __( 'Last changed', 'liteforge-site-tools' ), order: ( a, b ) => b.updated - a.updated || b.id - a.id },
	old: { label: __( 'Oldest first', 'liteforge-site-tools' ), order: ( a, b ) => a.created - b.created || a.id - b.id },
	name: { label: __( 'Name', 'liteforge-site-tools' ), order: ( a, b ) => compare( a.title, b.title ) },
	size: { label: __( 'Largest first', 'liteforge-site-tools' ), order: ( a, b ) => b.bytes - a.bytes },
};

/** The grid of cards with its search and filters. */
export function Catalogue( { data, categories, locked, view, setView, onPick, onReload } ) {
	const [ inFiles, setInFiles ] = useState( [] );
	const [ managing, setManaging ] = useState( false );
	const { text, category, kind, sort } = view;
	const words = text.trim().toLowerCase();

	// File names are searched on the server, because the cards do not hold them.
	useEffect( () => {
		setInFiles( [] );
		if ( words.length < 2 ) return undefined;
		let live = true;
		const timer = setTimeout( () => get( `/search?text=${ encodeURIComponent( words ) }` ).then( ( ids ) => live && setInFiles( ids ), () => {} ), 300 );
		return () => {
			live = false;
			clearTimeout( timer );
		};
	}, [ words ] );

	const kinds = [ ...new Set( data.items.map( ( i ) => i.kind ) ) ].sort( ( a, b ) => compare( KINDS[ a ] || a, KINDS[ b ] || b ) );
	const shown = useMemo( () => data.items.filter( ( i ) => ( category === '' || ( category === 'none' ? ! i.category : i.category === category.slice( 1 ) ) )
		&& ( kind === '' || i.kind === kind )
		&& ( ! words || inFiles.includes( i.id ) || words.split( /\s+/ ).every( ( w ) => `${ i.title } ${ i.description } ${ i.category }`.toLowerCase().includes( w ) ) ) ).sort( SORTS[ sort ].order ), [ data.items, category, kind, words, inFiles, sort ] );
	/** Changes one filter. */
	const set = ( values ) => setView( { ...view, ...values } );
	const count = shown.length;
	return (
		<>
			{ data.problem && (
				<Notice status="error" isDismissible={ false }>
					<p>{ data.problem }</p>
					<Settle state={ data.folder.state } onReload={ onReload } />
				</Notice>
			) }
			<div className="lfst-library-drop">
				<p><strong>{ __( 'Drop files, a ZIP, a web page or a whole folder here', 'liteforge-site-tools' ) }</strong></p>
				<p>{ locked ? __( 'You can add more when the current upload has finished.', 'liteforge-site-tools' ) : __( 'Only administrators can open what you add. You can name it and choose a category in the next step.', 'liteforge-site-tools' ) }</p>
				{ ! locked && <div className="lfst-library-row"><PickButtons onPick={ onPick } variant="primary" /></div> }
			</div>
			{ data.items.length > 0 && (
				<div className="lfst-library-filters">
					<SearchControl __nextHasNoMarginBottom label={ __( 'Search the library', 'liteforge-site-tools' ) } placeholder={ __( 'Search names, descriptions and files', 'liteforge-site-tools' ) } value={ text } onChange={ ( v ) => set( { text: v } ) } />
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Category', 'liteforge-site-tools' ) } value={ category } options={ [ { value: '', label: __( 'All categories', 'liteforge-site-tools' ) }, ...categories.map( ( c ) => ( { value: `=${ c }`, label: c } ) ), { value: 'none', label: __( 'No category', 'liteforge-site-tools' ) } ] } onChange={ ( v ) => set( { category: v } ) } />
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Type', 'liteforge-site-tools' ) } value={ kind } options={ [ { value: '', label: __( 'All types', 'liteforge-site-tools' ) }, ...kinds.map( ( k ) => ( { value: k, label: KINDS[ k ] || k } ) ) ] } onChange={ ( v ) => set( { kind: v } ) } />
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Sort by', 'liteforge-site-tools' ) } value={ sort } options={ Object.entries( SORTS ).map( ( [ value, s ] ) => ( { value, label: s.label } ) ) } onChange={ ( v ) => set( { sort: v } ) } />
					{ categories.length > 0 && <Button __next40pxDefaultSize variant="tertiary" onClick={ () => setManaging( true ) }>{ __( 'Edit categories', 'liteforge-site-tools' ) }</Button> }
				</div>
			) }
			<p className="lfst-library-count" role="status">
				{ data.items.length === 0
					? __( 'The library is empty.', 'liteforge-site-tools' )
					/* translators: %d: number of items. */
					: sprintf( _n( '%d item', '%d items', count, 'liteforge-site-tools' ), count ) }
				{ data.items.length > 0 && count === 0 && <> <Button variant="link" onClick={ () => set( { text: '', category: '', kind: '' } ) }>{ __( 'Show everything', 'liteforge-site-tools' ) }</Button></> }
			</p>
			<ul className="lfst-library-grid">{ shown.map( ( item ) => <Card key={ item.id } data={ data } item={ item } /> ) }</ul>
			<StorageInfo data={ data } onReload={ onReload } />
			{ managing && <CategoriesDialog categories={ categories } onClose={ () => setManaging( false ) } onDone={ async () => { set( { category: '' } ); await onReload(); } } /> }
		</>
	);
}

/** Ways out when the folder is gone or belongs to another site. */
function Settle( { state, onReload } ) {
	const [ error, setError ] = useState( '' );
	/** Sends the choice. */
	const choose = async ( choice ) => {
		setError( '' );
		try {
			await post( '/folder/settle', { choice } );
			await onReload();
			go();
		} catch ( e ) {
			setError( e.message );
		}
	};
	if ( ! [ 'missing', 'foreign' ].includes( state ) ) return null;
	return (
		<>
			<div className="lfst-library-row">
				{ state === 'foreign' && <Button variant="secondary" onClick={ () => choose( 'adopt' ) }>{ __( 'This site was moved, use the folder', 'liteforge-site-tools' ) }</Button> }
				<Button variant="secondary" onClick={ () => choose( 'new' ) }>{ __( 'Continue with a new, empty folder', 'liteforge-site-tools' ) }</Button>
			</div>
			<p>{ __( 'With a new folder, the cards stay but their files cannot be opened. Upload them again or delete the cards.', 'liteforge-site-tools' ) }</p>
			{ error && <p>{ error }</p> }
		</>
	);
}
