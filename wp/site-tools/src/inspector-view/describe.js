/** Turns records, places and stylesheets into words. */
import { __, sprintf } from '@wordpress/i18n';

const PLACES = {
	template: __( 'Template', 'liteforge-site-tools' ),
	part: __( 'Template part', 'liteforge-site-tools' ),
	pattern: __( 'Pattern', 'liteforge-site-tools' ),
	synced: __( 'Synced pattern', 'liteforge-site-tools' ),
	navigation: __( 'Navigation menu', 'liteforge-site-tools' ),
	post: __( 'Content', 'liteforge-site-tools' ),
	widget: __( 'Widget', 'liteforge-site-tools' ),
	menu: __( 'Menu', 'liteforge-site-tools' ),
	file: __( 'PHP file', 'liteforge-site-tools' ),
	hook: __( 'WordPress hook', 'liteforge-site-tools' ),
	code: __( 'PHP code', 'liteforge-site-tools' ),
};

const TAGS = {
	a: __( 'Link', 'liteforge-site-tools' ),
	button: __( 'Button', 'liteforge-site-tools' ),
	img: __( 'Picture', 'liteforge-site-tools' ),
	picture: __( 'Picture', 'liteforge-site-tools' ),
	svg: __( 'Drawing (SVG)', 'liteforge-site-tools' ),
	figure: __( 'Figure', 'liteforge-site-tools' ),
	figcaption: __( 'Caption', 'liteforge-site-tools' ),
	video: __( 'Video', 'liteforge-site-tools' ),
	audio: __( 'Audio', 'liteforge-site-tools' ),
	iframe: __( 'Embedded page', 'liteforge-site-tools' ),
	p: __( 'Paragraph', 'liteforge-site-tools' ),
	ul: __( 'List', 'liteforge-site-tools' ),
	ol: __( 'Numbered list', 'liteforge-site-tools' ),
	li: __( 'List item', 'liteforge-site-tools' ),
	table: __( 'Table', 'liteforge-site-tools' ),
	td: __( 'Table cell', 'liteforge-site-tools' ),
	th: __( 'Table heading', 'liteforge-site-tools' ),
	blockquote: __( 'Quote', 'liteforge-site-tools' ),
	form: __( 'Form', 'liteforge-site-tools' ),
	input: __( 'Form field', 'liteforge-site-tools' ),
	textarea: __( 'Form field', 'liteforge-site-tools' ),
	select: __( 'Form field', 'liteforge-site-tools' ),
	label: __( 'Form label', 'liteforge-site-tools' ),
	nav: __( 'Navigation area', 'liteforge-site-tools' ),
	header: __( 'Header area', 'liteforge-site-tools' ),
	footer: __( 'Footer area', 'liteforge-site-tools' ),
	main: __( 'Main area', 'liteforge-site-tools' ),
	aside: __( 'Side area', 'liteforge-site-tools' ),
	article: __( 'Article', 'liteforge-site-tools' ),
	section: __( 'Section', 'liteforge-site-tools' ),
	hr: __( 'Line', 'liteforge-site-tools' ),
	time: __( 'Date or time', 'liteforge-site-tools' ),
	body: __( 'The whole page', 'liteforge-site-tools' ),
};

/**
 * What an element is, in plain words.
 *
 * @param {Element} el Element.
 * @return {string} Name.
 */
export function words( el ) {
	const tag = el.localName;
	/* translators: %s: Heading level, 1 to 6. */
	if ( /^h[1-6]$/.test( tag ) ) return sprintf( __( 'Heading level %s', 'liteforge-site-tools' ), tag[ 1 ] );
	return TAGS[ tag ] || ( el.children.length ? __( 'Container', 'liteforge-site-tools' ) : __( 'Text', 'liteforge-site-tools' ) );
}

/**
 * Short CSS name of an element, for a developer.
 *
 * @param {Element} el Element.
 * @return {string} Tag with id or classes.
 */
export function selectorOf( el ) {
	return el.localName + ( el.id ? `#${ el.id }` : '' ) + [ ...el.classList ].slice( 0, 4 ).map( ( c ) => `.${ c }` ).join( '' );
}

/**
 * Name of an owner with its kind.
 *
 * @param {?{kind: string, name: string}} owner Owner.
 * @return {string} Name, or an empty string when unknown.
 */
export function ownerName( owner ) {
	if ( ! owner ) return '';
	/* translators: %s: Theme name. */
	if ( owner.kind === 'theme' ) return sprintf( __( 'Theme “%s”', 'liteforge-site-tools' ), owner.name );
	/* translators: %s: Plugin name. */
	if ( owner.kind === 'plugin' ) return sprintf( __( 'Plugin “%s”', 'liteforge-site-tools' ), owner.name );
	/* translators: %s: File or folder name. */
	if ( owner.kind === 'mu' ) return sprintf( __( 'Must-use plugin “%s”', 'liteforge-site-tools' ), owner.name );
	return owner.name;
}

/**
 * File with its line number.
 *
 * @param {{f: ?string, l: ?number}} at File and line.
 * @return {string} Text, or an empty string when unknown.
 */
export function fileText( at ) {
	if ( ! at?.f ) return '';
	/* translators: 1: File path. 2: Line number. */
	return at.l ? sprintf( __( '%1$s, line %2$d', 'liteforge-site-tools' ), at.f, at.l ) : at.f;
}

/**
 * Name of a place with its kind.
 *
 * @param {Object} place Place.
 * @return {string} For example: Template part “Header”.
 */
export function placeName( place ) {
	/* translators: 1: Kind of place, such as Template part. 2: Its name. */
	return place.kind === 'code' ? place.label : sprintf( __( '%1$s “%2$s”', 'liteforge-site-tools' ), place.type || PLACES[ place.kind ], place.label );
}

/**
 * Creates the functions that need the data of this page.
 *
 * @param {Object} data What PHP recorded.
 * @param {Object} map  Result of the scan.
 * @return {Object} Functions chain(), edits(), media() and sheet().
 */
export function describer( data, map ) {
	const ownerOf = ( at ) => data.owners[ at?.o ] || null;

	/** Everything around an element from the page down to its block. Each step has text, and a link or record if it has one. */
	function chain( el ) {
		const steps = [ { kind: 'page', text: data.page.label, edit: data.page.edit } ];
		let last = null;
		for ( const id of map.trail( el ) ) {
			const record = data.records[ id ];
			const place = data.places[ record.c ];
			if ( place !== last ) {
				steps.push( { kind: 'place', id, place, text: placeName( place ), edit: place.edit || '' } );
				last = place;
			}
			if ( record.n ) {
				const type = data.types[ record.n ];
				/* translators: 1: Block type, such as Group. 2: Name given to this block. */
				steps.push( { kind: 'block', id, place, record, type, text: record.label ? sprintf( __( '%1$s block “%2$s”', 'liteforge-site-tools' ), type.t, record.label ) : sprintf( /* translators: %s: Block type. */ __( '%s block', 'liteforge-site-tools' ), type.t ) } );
			} else if ( record.sc ) {
				/* translators: %s: Shortcode tag. */
				steps.push( { kind: 'shortcode', id, place, record, text: sprintf( __( 'Shortcode [%s]', 'liteforge-site-tools' ), record.sc ) } );
			}
		}
		return steps;
	}

	/** Media library number of a picture. */
	function media( el ) {
		const picture = el.matches( 'img' ) ? el : el.matches( 'picture, figure, a' ) && el.querySelectorAll( 'img' ).length === 1 ? el.querySelector( 'img' ) : null;
		return picture ? Number( picture.dataset.lfstMedia || /(?:^|\s)wp-image-(\d+)/.exec( picture.className )?.[ 1 ] || 0 ) : null;
	}

	/** Links to the screens where an element can be edited, the most direct first. */
	function edits( el, steps ) {
		const links = [];
		const add = ( text, url ) => { if ( url && ! links.some( ( l ) => l.url === url ) ) links.push( { text, url } ); };
		for ( let i = steps.length - 1; i > 0; i-- ) {
			const { place } = steps[ i ];
			if ( ! place.edit ) continue;
			let url = place.edit;
			// WordPress replaces theme patterns with their blocks when a template is opened, so those cannot be selected.
			const block = place.select && steps.findLast( ( s ) => s.kind === 'block' && s.place === place && s.record.p !== undefined && s.record.n !== 'core/pattern' );
			if ( block ) {
				const to = new URL( url, location.href );
				to.searchParams.set( 'lfst_block', block.record.p );
				to.searchParams.set( 'lfst_name', block.record.n );
				url = to.href;
			}
			/* translators: %s: What is edited, such as Template part “Header”. */
			add( sprintf( __( 'Edit in: %s', 'liteforge-site-tools' ), placeName( place ) ), url );
			break;
		}
		const shows = steps.findLast( ( s ) => s.record )?.record.shows;
		/* translators: %s: Title of a page or post, or the name of a setting. */
		if ( shows ) add( sprintf( __( 'Edit what it shows: %s', 'liteforge-site-tools' ), shows[ 0 ] ), shows[ 1 ] );
		const picture = media( el );
		if ( picture ) add( __( 'Edit the picture in the media library', 'liteforge-site-tools' ), data.urls.media + picture );
		return links;
	}

	/** Owner and short path of an address of this site. */
	function byAddress( href ) {
		const url = href.replace( /[?#].*$/, '' ).replace( /^https?:\/\//i, '' );
		for ( const [ base, kind, prefix ] of data.known.bases ) {
			if ( ! url.startsWith( `${ base }/` ) ) continue;
			const rest = url.slice( base.length + 1 );
			const folder = rest.split( '/', 1 )[ 0 ];
			const file = prefix ? `${ prefix }/${ rest }` : rest;
			if ( kind === 'other' ) return { owner: null, file };
			const names = { plugin: data.known.plugins, theme: data.known.themes }[ kind ];
			return { owner: { kind, name: kind === 'core' ? 'WordPress' : names?.[ folder ] || folder }, file };
		}
		return { owner: null, file: '' };
	}

	/** What a stylesheet is and whose it is: { text, owner, file, note, edit }. */
	function sheet( from ) {
		let node = from.ownerNode;
		if ( ! node && from.parentStyleSheet && ! from.href ) return sheet( from.parentStyleSheet );
		if ( from.parentStyleSheet ) node = null;
		const id = node?.id || '';
		if ( id === 'global-styles-inline-css' ) {
			return { text: __( 'Global styles', 'liteforge-site-tools' ), owner: null, file: '', edit: data.urls.styles, note: data.urls.styles ? __( 'From theme.json and Appearance > Editor > Styles, including Additional CSS. The page does not say which of them a rule comes from.', 'liteforge-site-tools' ) : __( 'From theme.json and WordPress defaults.', 'liteforge-site-tools' ) };
		}
		if ( id === 'wp-custom-css' ) return { text: __( 'Additional CSS', 'liteforge-site-tools' ), owner: null, file: '', edit: data.urls.css };
		if ( id === 'core-block-supports-inline-css' ) return { text: __( 'Settings of blocks on this page', 'liteforge-site-tools' ), owner: null, file: '', note: __( 'WordPress makes these rules from the layout, spacing and color settings of each block.', 'liteforge-site-tools' ) };
		const inline = node?.localName === 'style';
		const handle = ( inline ? /^(.+)-inline-css$/ : /^(.+)-css$/ ).exec( id )?.[ 1 ];
		const known = handle && data.styles[ handle ];
		if ( inline && handle && ( ! known?.f || document.getElementById( `${ handle }-css` ) ) ) {
			/* translators: %s: Technical name of a stylesheet. */
			return { text: sprintf( __( 'CSS printed in the page for “%s”', 'liteforge-site-tools' ), handle ), owner: ownerOf( known ), file: '', note: __( 'PHP code adds these rules to that stylesheet. Which code does it is unknown.', 'liteforge-site-tools' ) };
		}
		if ( known?.f ) return { text: known.f, owner: ownerOf( known ), file: known.f, note: inline ? __( 'WordPress printed this file inside the page.', 'liteforge-site-tools' ) : '' };
		if ( from.href ) {
			const found = byAddress( from.href );
			if ( found.file ) return { text: found.file, ...found };
			const { host, pathname } = new URL( from.href, location.href );
			return { text: host + pathname, owner: null, file: '', note: host === location.host ? '' : __( 'From another address.', 'liteforge-site-tools' ) };
		}
		if ( ! node ) return { text: __( 'Styles added by a script', 'liteforge-site-tools' ), owner: null, file: '' };
		return { text: id ? `<style id="${ id }">` : __( 'A style element in the page', 'liteforge-site-tools' ), owner: null, file: '', note: __( 'Who printed it is unknown.', 'liteforge-site-tools' ) };
	}

	return { chain, edits, media, sheet, ownerOf };
}
