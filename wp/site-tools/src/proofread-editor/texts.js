import { getBlockType } from '@wordpress/blocks';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { dispatch, select } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { create, insert, RichTextData, toHTMLString } from '@wordpress/rich-text';
import { notText } from '../proofread-engine/client.js';

/** Blocks with code, and blocks whose text cannot be reached from here. */
const CODE = [ 'core/code', 'core/math' ];
const UNREAD = [ 'core/html', 'core/freeform', 'core/shortcode', 'core/block', 'core/missing' ];

/** Blocks in which spaces are kept as typed. */
const PRE = [ 'core/preformatted', 'core/verse' ];

/** Names of attributes that hold text, for blocks that store it without saying where it is in the HTML. */
const TEXT_NAMES = /^(?:text|title|content|contentText|label|caption|heading|description)$/;

/** Blocks of the content itself, also while the template around it is shown. `from` is the select function to read with. */
export function contentBlocks( from ) {
	const { getBlocks, getBlocksByName } = from( blockEditorStore );
	const holder = from( editorStore ).getRenderingMode() === 'post-only' ? undefined : getBlocksByName( 'core/post-content' )[ 0 ];
	return holder ? getBlocks( holder ) : getBlocks();
}

/** Rich text of an attribute as text with formats. Strings hold HTML. */
const toValue = ( stored ) => ( typeof stored === 'string' ? create( { html: stored } ) : { formats: stored.formats, replacements: stored.replacements, text: stored.text } );

/** Finds the texts in an attribute, also in lists such as the cells of a table. */
function textsIn( schema, stored, path ) {
	if ( ! schema || stored === undefined || stored === null ) return [];
	if ( schema.source === 'query' ) {
		return Array.isArray( stored ) ? stored.flatMap( ( entry, index ) => Object.entries( schema.query || {} ).flatMap( ( [ key, part ] ) => textsIn( part, entry?.[ key ], [ ...path, index, key ] ) ) ) : [];
	}
	const isContent = ( schema.role || schema.__experimentalRole ) === 'content' && ! schema.source && schema.type === 'string' && TEXT_NAMES.test( path[ path.length - 1 ] );
	const isRich = [ 'rich-text', 'html' ].includes( schema.source ) || schema.type === 'rich-text' || isContent;
	return isRich && ( typeof stored === 'string' || Array.isArray( stored.formats ) ) ? [ { path, value: toValue( stored ) } ] : [];
}

/** Ranges with inline code or with words marked as another language. */
function skipped( { formats, text } ) {
	const ranges = notText( text );
	for ( let i = 0; i < text.length; i++ ) {
		if ( ! formats[ i ]?.some( ( { type } ) => [ 'core/code', 'core/kbd', 'core/language', 'core/math' ].includes( type ) ) ) continue;
		const last = ranges[ ranges.length - 1 ];
		if ( last?.[ 1 ] === i ) last[ 1 ] = i + 1;
		else ranges.push( [ i, i + 1 ] );
	}
	return ranges;
}

/** Texts of blocks and of the blocks inside them, and the number of blocks that were left out. */
function readBlocks( blocks, around = [] ) {
	const found = { items: [], unread: 0 };
	blocks.forEach( ( block, index ) => {
		const position = [ ...around, index ];
		if ( UNREAD.includes( block.name ) || block.isValid === false ) {
			found.unread++;
			return;
		}
		if ( CODE.includes( block.name ) ) return;
		const type = getBlockType( block.name );
		for ( const [ name, schema ] of Object.entries( type?.attributes || {} ) ) {
			for ( const { path, value } of textsIn( schema, block.attributes[ name ], [ name ] ) ) {
				if ( ! value.text.trim() ) continue;
				found.items.push( {
					id: `${ block.clientId }:${ path.join( '.' ) }`,
					clientId: block.clientId,
					path,
					position,
					place: type.title,
					text: value.text,
					skip: skipped( value ),
					prose: block.name === 'core/paragraph' || block.attributes.htmlTag === 'p',
					pre: PRE.includes( block.name ),
				} );
			}
		}
		const inner = readBlocks( block.innerBlocks, position );
		found.items.push( ...inner.items );
		found.unread += inner.unread;
	} );
	return found;
}

/** Everything that can be checked now: title, excerpt and blocks. `labels` names the first two. */
export function readTexts( labels ) {
	const { getEditedPostAttribute } = select( editorStore );
	const fields = [ 'title', 'excerpt' ].flatMap( ( field ) => {
		const text = getEditedPostAttribute( field );
		return typeof text === 'string' && text.trim() ? [ { id: `post:${ field }`, field, place: labels[ field ], text, skip: notText( text ), prose: field === 'excerpt', pre: false } ] : [];
	} );
	const { items, unread } = readBlocks( contentBlocks( select ) );
	return { items: [ ...fields, ...items ], unread };
}

/** Changes only the letters that differ, so formats and links on the rest stay exactly as they are. */
function swap( value, start, end, text ) {
	const old = value.text.slice( start, end );
	const shortest = Math.min( old.length, text.length );
	let head = 0;
	while ( head < shortest && old[ head ] === text[ head ] ) head++;
	let tail = 0;
	while ( tail < shortest - head && old[ old.length - 1 - tail ] === text[ text.length - 1 - tail ] ) tail++;
	const from = start + head;
	const to = end - tail;
	const added = text.slice( head, text.length - tail );
	// New letters look like the ones they replace, or like the letter before them.
	const model = value.formats[ to > from || from === start ? from : from - 1 ];
	const formats = Array( added.length );
	// Places without a format must stay empty: rich text does not accept undefined there.
	if ( model ) formats.fill( model );
	const { formats: all, replacements, text: whole } = insert( value, { formats, replacements: Array( added.length ), text: added }, from, to );
	return { formats: all, replacements, text: whole };
}

/** Copy of a list or object with one value replaced. */
function withValue( holder, [ key, ...rest ], value ) {
	if ( key === undefined ) return value;
	const copy = Array.isArray( holder ) ? [ ...holder ] : { ...holder };
	copy[ key ] = withValue( holder[ key ], rest, value );
	return copy;
}

/**
 * Replaces the words of a finding, as one step for Undo.
 *
 * @param {Object} finding Finding.
 * @param {string} text    New words.
 * @return {boolean} False when the text has changed since the check or the block is locked.
 */
export function replaceText( finding, text ) {
	const { start, end, field, clientId, path } = finding;
	if ( field ) {
		const now = select( editorStore ).getEditedPostAttribute( field );
		if ( typeof now !== 'string' || now.slice( start, end ) !== finding.text ) return false;
		dispatch( editorStore ).editPost( { [ field ]: now.slice( 0, start ) + text + now.slice( end ) } );
		return true;
	}
	const { getBlockAttributes, getBlockEditingMode } = select( blockEditorStore );
	const attributes = getBlockAttributes( clientId );
	const stored = attributes && path.reduce( ( holder, key ) => holder?.[ key ], attributes );
	if ( stored === undefined || stored === null || getBlockEditingMode( clientId ) === 'disabled' ) return false;
	const value = toValue( stored );
	if ( value.text.slice( start, end ) !== finding.text ) return false;
	const next = swap( value, start, end, text );
	const { __unstableMarkLastChangeAsPersistent: closeStep, updateBlockAttributes } = dispatch( blockEditorStore );
	// Without this, two changes in a row to the same text would be one step for Undo.
	closeStep();
	updateBlockAttributes( clientId, { [ path[ 0 ] ]: withValue( attributes[ path[ 0 ] ], path.slice( 1 ), typeof stored === 'string' ? toHTMLString( { value: next } ) : new RichTextData( next ) ) } );
	return true;
}

/** The document that holds the blocks, which is usually a frame. */
const canvas = () => document.querySelector( 'iframe[name="editor-canvas"]' )?.contentDocument || document;

/** Takes the author to the words of a finding. */
export function showText( { clientId, field, path, start, end } ) {
	const { clearSelectedBlock, selectBlock, selectionChange } = dispatch( blockEditorStore );
	let find;
	if ( field === 'excerpt' ) {
		dispatch( 'core/interface' )?.enableComplementaryArea?.( 'core', 'edit-post/document' );
		return;
	}
	if ( field ) {
		clearSelectedBlock();
		find = () => canvas().querySelector( '.editor-post-title__input, .wp-block-post-title' );
	} else {
		selectBlock( clientId );
		// Cells and other lists of texts have no name of their own, so only the block is selected.
		if ( path.length === 1 ) selectionChange( clientId, path[ 0 ], start, end );
		find = () => canvas().querySelector( `[data-block="${ clientId }"]` );
	}
	window.requestAnimationFrame( () => {
		const element = find();
		if ( ! element ) return;
		const calm = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		element.scrollIntoView( { block: 'center', behavior: calm ? 'auto' : 'smooth' } );
		if ( field ) element.focus( { preventScroll: true } );
	} );
}
