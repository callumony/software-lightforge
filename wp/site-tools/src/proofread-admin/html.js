import { __ } from '@wordpress/i18n';
import { notText } from '../proofread-engine/client.js';

const INLINE = [ 'A', 'ABBR', 'B', 'BDI', 'BDO', 'CITE', 'DEL', 'DFN', 'EM', 'FONT', 'I', 'INS', 'LABEL', 'MARK', 'Q', 'S', 'SMALL', 'SPAN', 'STRONG', 'SUB', 'SUP', 'TIME', 'U' ];
const NO_TEXT = [ 'AUDIO', 'CANVAS', 'IFRAME', 'MATH', 'NOSCRIPT', 'OBJECT', 'SCRIPT', 'SELECT', 'STYLE', 'SVG', 'TEMPLATE', 'TEXTAREA', 'VIDEO' ];
const CODE = [ 'CODE', 'KBD', 'SAMP', 'VAR' ];

/** Splits saved HTML into its texts: one for each paragraph, heading, list item, cell or button. */
function readHtml( html ) {
	// A document made this way runs no scripts and loads nothing.
	const { body } = new window.DOMParser().parseFromString( html, 'text/html' );
	const texts = [];
	let text = '';
	let skip = [];
	const close = ( element ) => {
		if ( text.trim() ) {
			const inPre = !! element.closest( 'pre' );
			texts.push( { text, skip: [ ...skip, ...notText( text ) ], prose: element.nodeName === 'P', pre: inPre } );
		}
		text = '';
		skip = [];
	};
	const read = ( element, inPre ) => {
		for ( const node of element.childNodes ) {
			if ( node.nodeType === 3 ) {
				// Browsers show line breaks and several spaces in HTML as one space.
				const part = inPre ? node.data : node.data.replace( /[ \t\r\n\f]+/g, ' ' );
				text += ! inPre && ( text === '' || /[ \n]$/.test( text ) ) ? part.trimStart() : part;
				continue;
			}
			if ( node.nodeType !== 1 ) continue;
			const name = node.nodeName.toUpperCase();
			if ( NO_TEXT.includes( name ) ) continue;
			if ( name === 'BR' ) {
				text += '\n';
			} else if ( CODE.includes( name ) || ( INLINE.includes( name ) && node.hasAttribute( 'lang' ) ) ) {
				const start = text.length;
				read( node, inPre );
				skip.push( [ start, text.length ] );
			} else if ( name === 'IMG' ) {
				text += '\uFFFC';
			} else if ( INLINE.includes( name ) ) {
				read( node, inPre );
			} else if ( name === 'PRE' && node.querySelector( 'code' ) ) {
				close( element );
			} else {
				close( element );
				read( node, inPre || name === 'PRE' );
				close( node );
			}
		}
	};
	read( body, false );
	close( body );
	return texts;
}

/** Texts of a published page, ready for the checker. */
export function textsOf( { title, excerpt, content } ) {
	return [
		{ text: title, skip: notText( title ), prose: false, pre: false, place: __( 'Title', 'liteforge-site-tools' ) },
		{ text: excerpt, skip: notText( excerpt ), prose: true, pre: false, place: __( 'Excerpt', 'liteforge-site-tools' ) },
		...readHtml( content ),
	].filter( ( item ) => item.text.trim() ).map( ( item, index ) => ( { ...item, id: String( index ) } ) );
}
