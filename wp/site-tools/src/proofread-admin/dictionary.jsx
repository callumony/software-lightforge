/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { Button, FormFileUpload, Notice, Spinner, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/** Most words listed at a time. */
const LIMIT = 200;

/** Words sent to the server at a time. */
const BATCH = 5000;

/** Reads UTF-8, and falls back to the encoding of older Windows programs. */
async function readFile( file ) {
	const bytes = await file.arrayBuffer();
	try {
		return new TextDecoder( 'utf-8', { fatal: true } ).decode( bytes );
	} catch {
		return new TextDecoder( 'windows-1252' ).decode( bytes );
	}
}

/** Saves the words as a text file with one word on each line. */
function download( words ) {
	const url = URL.createObjectURL( new Blob( [ `${ words.join( '\n' ) }\n` ], { type: 'text/plain;charset=utf-8' } ) );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = 'dictionary.txt';
	link.click();
	setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}

/** The dictionary everybody on the site shares. */
export function Dictionary() {
	const [ words, setWords ] = useState( null );
	const [ known, setKnown ] = useState( [] );
	const [ entry, setEntry ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	useEffect( () => {
		apiFetch( { path: '/liteforge/v1/proofread/words' } ).then( ( found ) => {
			setWords( found.words );
			setKnown( found.known );
		}, ( error ) => setNotice( { status: 'error', text: error.message } ) );
	}, [] );
	const change = async ( body ) => {
		setBusy( true );
		try {
			const result = await apiFetch( { path: '/liteforge/v1/proofread/words', method: 'POST', data: body } );
			setWords( result.words );
			setBusy( false );
			return result;
		} catch ( error ) {
			setNotice( { status: 'error', text: error.message } );
			setBusy( false );
			return null;
		}
	};
	const add = async ( list ) => {
		const total = { added: 0, known: 0, rejected: [] };
		for ( let i = 0; i < list.length; i += BATCH ) {
			const result = await change( { add: list.slice( i, i + BATCH ).map( ( word ) => word.slice( 0, 500 ) ) } );
			if ( ! result ) return false;
			total.added += result.added;
			total.known += result.known;
			total.rejected.push( ...result.rejected );
		}
		/* translators: 1: number of words added, 2: number of words that were there already. */
		const text = sprintf( __( 'Added: %1$d. Already there: %2$d.', 'liteforge-site-tools' ), total.added, total.known );
		/* translators: %s: list of entries. */
		const rejected = total.rejected.length ? ' ' + sprintf( __( 'Not added, because the dictionary is full or they are not single words: %s', 'liteforge-site-tools' ), total.rejected.slice( 0, 20 ).join( ', ' ) ) : '';
		setNotice( { status: rejected ? 'warning' : 'success', text: text + rejected } );
		return true;
	};
	const submit = async ( event ) => {
		event.preventDefault();
		const list = entry.split( /[\s,;]+/ ).filter( Boolean );
		if ( list.length && await add( list ) ) setEntry( '' );
	};
	const importFile = async ( file ) => {
		if ( ! file ) return;
		const list = ( await readFile( file ) ).replace( /^\uFEFF/, '' ).split( /\r?\n/ ).map( ( line ) => line.trim() ).filter( Boolean );
		if ( list.length ) add( list );
		else setNotice( { status: 'error', text: __( 'The file has no words. Use a text file with one word on each line.', 'liteforge-site-tools' ) } );
	};
	if ( ! words ) return notice ? <Notice status={ notice.status } isDismissible={ false }>{ notice.text }</Notice> : <Spinner />;
	const collator = new Intl.Collator();
	const found = words.filter( ( word ) => word.toLowerCase().includes( search.trim().toLowerCase() ) ).sort( collator.compare );
	return (
		<>
			<p>{ __( 'Words in this list count as correct on the whole site. Capital letters matter: "Smith" does not allow "smith".', 'liteforge-site-tools' ) }</p>
			<div role="status">{ notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }</div>
			<form className="lfst-proofread-add" onSubmit={ submit }>
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'New words', 'liteforge-site-tools' ) } help={ __( 'Separate several words with spaces.', 'liteforge-site-tools' ) } value={ entry } onChange={ setEntry } />
				<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! entry.trim() } accessibleWhenDisabled>{ __( 'Add', 'liteforge-site-tools' ) }</Button>
			</form>
			<h2>{ sprintf( /* translators: %d: number of words. */ _n( '%d word', '%d words', words.length, 'liteforge-site-tools' ), words.length ) }</h2>
			{ words.length > 0 && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="search" label={ __( 'Find a word', 'liteforge-site-tools' ) } value={ search } onChange={ setSearch } /> }
			<ul className="lfst-proofread-list lfst-proofread-words">
				{ found.slice( 0, LIMIT ).map( ( word ) => (
					<li key={ word }>{ word } <Button variant="link" isDestructive disabled={ busy } accessibleWhenDisabled onClick={ () => change( { remove: [ word ] } ) } aria-label={ sprintf( /* translators: %s: word. */ __( 'Remove %s', 'liteforge-site-tools' ), word ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button></li>
				) ) }
			</ul>
			{ found.length > LIMIT && <p>{ sprintf( /* translators: 1: number of words shown, 2: number of words. */ __( 'Showing %1$d of %2$d words. Use the search to find others.', 'liteforge-site-tools' ), LIMIT, found.length ) }</p> }
			<h2>{ __( 'Import and export', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'Use a text file with one word on each line. Importing adds words and never removes any.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-proofread-buttons">
				<FormFileUpload __next40pxDefaultSize variant="secondary" accept=".txt,.dic,text/plain" disabled={ busy } onChange={ ( event ) => { importFile( event.target.files[ 0 ] ); event.target.value = ''; } }>{ __( 'Import a file', 'liteforge-site-tools' ) }</FormFileUpload>
				<Button __next40pxDefaultSize variant="secondary" disabled={ ! words.length } accessibleWhenDisabled onClick={ () => download( [ ...words ].sort( collator.compare ) ) }>{ __( 'Export', 'liteforge-site-tools' ) }</Button>
			</div>
			<h2>{ __( 'Known automatically', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'The site name, the texts in your menus and the names of authors also count as correct. A spelling mistake in a menu is therefore not found.', 'liteforge-site-tools' ) }</p>
			{ known.length > 0 && (
				<details>
					<summary>{ sprintf( /* translators: %d: number of words. */ _n( '%d word', '%d words', known.length, 'liteforge-site-tools' ), known.length ) }</summary>
					<p>{ [ ...known ].sort( collator.compare ).join( ', ' ) }</p>
				</details>
			) }
		</>
	);
}
