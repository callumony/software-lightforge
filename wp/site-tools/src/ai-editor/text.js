import { create, insert, RichTextData, slice, toHTMLString } from '@wordpress/rich-text';

const INLINE = [ 'STRONG', 'EM', 'B', 'I', 'S', 'CODE', 'SUB', 'SUP', 'BR' ];
const DROP = [ 'SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'TEMPLATE', 'SVG', 'MATH', 'NOSCRIPT', 'TEXTAREA', 'TITLE' ];
const SAFE_LINK = /^(?:https?:|mailto:|tel:|[^:]*(?:[/?#]|$))/i;

/** Parses HTML into a document of its own, where nothing runs or loads. */
const parse = ( html ) => new window.DOMParser().parseFromString( html, 'text/html' );

/** Addresses in the original text, each with a copy of its link that has only harmless attributes. */
function linksIn( html ) {
	const links = new Map();
	parse( html ).querySelectorAll( 'a[href]' ).forEach( ( link ) => {
		const copy = link.cloneNode( false );
		[ ...copy.attributes ].forEach( ( { name } ) => {
			if ( ! /^(href|target|rel|class|id|title|lang|hreflang|data-[\w-]+|aria-[\w-]+)$/.test( name ) ) copy.removeAttribute( name );
		} );
		if ( SAFE_LINK.test( link.getAttribute( 'href' ).trim() ) ) links.set( link.getAttribute( 'href' ), copy );
	} );
	return links;
}

/** Keeps simple formatting, and only links the original text already had. Output::inline() does the same on the server. */
export function tidy( html, original ) {
	const links = linksIn( original );
	const copy = ( from, to, inLink ) => from.childNodes.forEach( ( node ) => {
		if ( node.nodeType === 3 ) to.append( node.data );
		if ( node.nodeType !== 1 || DROP.includes( node.nodeName.toUpperCase() ) ) return;
		const link = node.nodeName === 'A' && ! inLink && links.get( node.getAttribute( 'href' ) );
		let next = to;
		if ( link ) next = link.cloneNode( false );
		else if ( INLINE.includes( node.nodeName ) ) next = to.ownerDocument.createElement( node.nodeName );
		copy( node, next, inLink || !! link );
		if ( next !== to ) to.append( next );
	} );
	const clean = parse( '' ).body;
	copy( parse( html ).body, clean, false );
	return clean.innerHTML.trim();
}

/** Text without markup. */
export const plain = ( html ) => parse( html ).body.textContent.trim();

/** Whether a rewritten text cannot keep something the original has, such as a colour, a footnote or a small image. */
export const losesFormatting = ( html ) => [ ...parse( html ).body.querySelectorAll( '*' ) ].some( ( el ) => el.nodeName !== 'A' && ( ! INLINE.includes( el.nodeName ) || el.attributes.length > 0 ) );

/** HTML of a block attribute, which is a string or rich text data. */
export const htmlOf = ( value ) => value?.toHTMLString?.() ?? String( value ?? '' );

/** HTML of the selected part of a field. */
export const part = ( html, start, end ) => toHTMLString( { value: slice( create( { html } ), start, end ) } );

/** Puts text in place of a part of a field, in the type the attribute had. */
export function replacePart( value, text, start, end ) {
	const html = toHTMLString( { value: insert( create( { html: htmlOf( value ) } ), create( { html: text } ), start, end ) } );
	return typeof value === 'string' ? html : RichTextData.fromHTMLString( html );
}

/** Number of characters in a field, counted as the editor counts them. */
export const lengthOf = ( html ) => create( { html } ).text.length;
