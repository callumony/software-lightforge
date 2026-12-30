import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { dateI18n, getSettings } from '@wordpress/date';
import { __ } from '@wordpress/i18n';

const base = '/liteforge/v1/library';

/** Reads from a route of this feature. */
export const get = ( path = '' ) => apiFetch( { path: base + path } );

/** Sends data to a route of this feature. */
export const post = ( path, data = {}, options = {} ) => apiFetch( { path: base + path, method: 'POST', data, ...options } );

/** Sends raw bytes to a route of this feature. */
export const send = ( path, body, options = {} ) => apiFetch( { path: base + path, method: 'POST', body, headers: { 'Content-Type': 'application/octet-stream' }, ...options } );

/** Waits without blocking the screen. */
export const pause = ( ms ) => new Promise( ( done ) => { setTimeout( done, ms ); } );

/** Size in the units people know. */
export function bytes( n ) {
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
	const i = n ? Math.min( units.length - 1, Math.floor( Math.log( n ) / Math.log( 1024 ) ) ) : 0;
	return `${ ( n / 1024 ** i ).toLocaleString( undefined, { maximumFractionDigits: i ? 1 : 0 } ) } ${ units[ i ] }`;
}

/** Date in the format of the site. */
export const day = ( seconds ) => dateI18n( getSettings().formats.date, seconds * 1000 );

/** Last part of a path. */
export const nameOf = ( path ) => path.slice( path.lastIndexOf( '/' ) + 1 );

/** Folder of a path, or an empty string. */
export const folderOf = ( path ) => path.slice( 0, Math.max( 0, path.lastIndexOf( '/' ) ) );

/** Lowercase extension without the dot. */
export const extensionOf = ( path ) => ( nameOf( path ).match( /\.([^.]+)$/ )?.[ 1 ] || '' ).toLowerCase();

/** Names for the kinds of items and files. */
export const KINDS = {
	empty: __( 'Empty', 'liteforge-site-tools' ),
	mixed: __( 'Folder', 'liteforge-site-tools' ),
	image: __( 'Picture', 'liteforge-site-tools' ),
	video: __( 'Video', 'liteforge-site-tools' ),
	audio: __( 'Audio', 'liteforge-site-tools' ),
	pdf: __( 'PDF', 'liteforge-site-tools' ),
	html: __( 'Web page', 'liteforge-site-tools' ),
	markdown: __( 'Notes', 'liteforge-site-tools' ),
	text: __( 'Text', 'liteforge-site-tools' ),
	font: __( 'Font', 'liteforge-site-tools' ),
	archive: __( 'ZIP or archive', 'liteforge-site-tools' ),
	document: __( 'Document', 'liteforge-site-tools' ),
	other: __( 'Other', 'liteforge-site-tools' ),
};

const ICONS = {
	empty: 'marker', mixed: 'portfolio', image: 'format-image', video: 'format-video', audio: 'format-audio', pdf: 'pdf', html: 'admin-site-alt3',
	markdown: 'text-page', text: 'media-text', font: 'editor-textcolor', archive: 'media-archive', document: 'media-document', other: 'media-default',
};

/** WordPress icon for a kind. */
export const iconOf = ( kind ) => ICONS[ kind ] || ICONS.other;

const collator = new Intl.Collator( undefined, { numeric: true, sensitivity: 'base' } );

/** Compares names the way people count: 2 comes before 10. */
export const compare = collator.compare;

/**
 * Sorts files into chapters, one for each folder. Files outside folders come first.
 */
export function chapters( files ) {
	const groups = new Map();
	for ( const file of files ) {
		const folder = folderOf( file.path );
		if ( ! groups.has( folder ) ) groups.set( folder, [] );
		groups.get( folder ).push( file );
	}
	/** Puts the first page of a website before the others. */
	const rank = ( file ) => ( /^(?:index\.html?|readme\.(?:md|txt))$/i.test( nameOf( file.path ) ) ? 0 : 1 );
	return [ ...groups ]
		.sort( ( [ a ], [ b ] ) => {
			const x = a.split( '/' );
			const y = b.split( '/' );
			for ( let i = 0; i < Math.min( x.length, y.length ); i++ ) {
				const order = compare( x[ i ], y[ i ] );
				if ( order ) return order;
			}
			return a === '' || b === '' ? a.length - b.length : x.length - y.length;
		} )
		.map( ( [ folder, list ] ) => ( { folder, files: list.sort( ( a, b ) => rank( a ) - rank( b ) || compare( nameOf( a.path ), nameOf( b.path ) ) ) } ) );
}

/** Reads what is open from the address, so the back button and reloading work. */
function readPlace() {
	const m = window.location.hash.match( /^#item=(\d+)(?:&file=(\d+))?$/ );
	return { item: m ? Number( m[ 1 ] ) : 0, file: m?.[ 2 ] ? Number( m[ 2 ] ) : 0 };
}

/** Changes what is open. */
export function go( item = 0, file = 0, replace = false ) {
	const hash = item ? `#item=${ item }${ file ? `&file=${ file }` : '' }` : '#';
	if ( replace ) {
		window.history.replaceState( null, '', hash );
		window.dispatchEvent( new Event( 'hashchange' ) );
	} else {
		window.location.hash = hash;
	}
}

/** What is open now. */
export function usePlace() {
	const [ place, setPlace ] = useState( readPlace );
	useEffect( () => {
		/** Follows the address. */
		const follow = () => setPlace( readPlace() );
		window.addEventListener( 'hashchange', follow );
		return () => window.removeEventListener( 'hashchange', follow );
	}, [] );
	return place;
}

/**
 * Makes a small WebP out of a picture. Browsers that cannot write WebP make a PNG, which the server accepts too.
 */
export async function shrink( source, width = 960, height = 600 ) {
	const image = new window.Image();
	const url = URL.createObjectURL( source );
	try {
		image.src = url;
		await image.decode();
		const w = image.naturalWidth || width;
		const h = image.naturalHeight || height;
		const scale = Math.min( 1, Math.max( width / w, height / h ) );
		const canvas = document.createElement( 'canvas' );
		canvas.width = Math.max( 1, Math.min( width, Math.round( w * scale ) ) );
		canvas.height = Math.max( 1, Math.min( height, Math.round( h * scale ) ) );
		canvas.getContext( '2d' ).drawImage( image, ( canvas.width - w * scale ) / 2, ( canvas.height - h * scale ) / 2, w * scale, h * scale );
		const blob = await new Promise( ( done ) => { canvas.toBlob( done, 'image/webp', 0.82 ); } );
		if ( ! blob ) throw new Error();
		return blob;
	} catch {
		throw new Error( __( 'This picture cannot be used as a cover, because the browser cannot read it. Choose a JPG, PNG or WebP picture.', 'liteforge-site-tools' ) );
	} finally {
		URL.revokeObjectURL( url );
	}
}
