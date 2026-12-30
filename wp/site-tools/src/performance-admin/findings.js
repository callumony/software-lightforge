import { __, _n, sprintf } from '@wordpress/i18n';
import { bytes, count, fileName, ms, shift } from './api.js';

// Limits that Google publishes for a good and a poor result. They are used to sort findings, not to give a score.
export const LIMITS = { lcp: [ 2500, 4000 ], cls: [ 0.1, 0.25 ], inp: [ 200, 500 ] };
const DAY = 86400;
const HEAVY_PICTURE = 300 * 1024;
const RANK = { high: 0, medium: 1, low: 2 };

/** Says whether a value is good, middling or poor. */
export function grade( name, value ) {
	if ( value === null || value === undefined ) return '';
	return value <= LIMITS[ name ][ 0 ] ? 'good' : value <= LIMITS[ name ][ 1 ] ? 'fair' : 'poor';
}

/** The biggest entries of a list, as lines of text. */
function lines( list, text, most = 8 ) {
	const shown = list.slice( 0, most ).map( text );
	const left = list.length - shown.length;
	/* translators: %d: number of further entries. */
	return left > 0 ? [ ...shown, sprintf( _n( 'and %d more', 'and %d more', left, 'liteforge-site-tools' ), left ) ] : shown;
}

/** File name with its size. */
const withSize = ( f ) => `${ fileName( f.url ) } (${ f.size === null ? __( 'size hidden by the other server', 'liteforge-site-tools' ) : bytes( f.size ) })`;

/** Findings about pictures. */
function pictureFindings( { detail, result }, links, add ) {
	const media = [ links.media && { text: __( 'Open Media', 'liteforge-site-tools' ), url: links.media }, { text: __( 'Open the media library', 'liteforge-site-tools' ), url: links.library } ].filter( Boolean );
	const list = detail.pictures?.list || [];
	const once = ( pics ) => [ ...new Map( pics.map( ( p ) => [ p.url, p ] ) ).values() ];
	const big = once( list.filter( ( p ) => p.ratio > 3 && ( p.size === null || p.size > 20 * 1024 ) ) ).sort( ( a, b ) => ( b.size || 0 ) - ( a.size || 0 ) );
	if ( big.length ) {
		add( {
			id: 'oversized', level: big.some( ( p ) => p.size > HEAVY_PICTURE ) ? 'high' : 'medium',
			title: sprintf( /* translators: %d: number of pictures. */ _n( '%d picture is far larger than it is shown', '%d pictures are far larger than they are shown', big.length, 'liteforge-site-tools' ), big.length ),
			why: __( 'Visitors download every pixel, also those that are never shown. These pictures have more than three times the width and height they need here, which is more than even very sharp screens use.', 'liteforge-site-tools' ),
			fix: __( 'Open the page in the editor, select the picture and choose a smaller size under "Resolution" or "Image size". If there is no smaller size, scale the picture down before uploading it again.', 'liteforge-site-tools' ),
			items: lines( big, ( p ) => sprintf( /* translators: 1: file name and size, 2: size of the file, 3: size on the page. */ __( '%1$s: %2$s pixels, shown at %3$s', 'liteforge-site-tools' ), withSize( p ), p.real.join( ' × ' ), p.shown.join( ' × ' ) ) ),
			links: media, edit: true,
		} );
	}
	const heavy = detail.files.filter( ( f ) => f.kind === 'image' && f.size > HEAVY_PICTURE && ! big.some( ( p ) => p.url === f.url ) ).sort( ( a, b ) => b.size - a.size );
	if ( heavy.length ) {
		add( {
			id: 'heavy', level: 'medium',
			title: sprintf( /* translators: %d: number of pictures. */ _n( '%d picture is a heavy file', '%d pictures are heavy files', heavy.length, 'liteforge-site-tools' ), heavy.length ),
			why: __( 'Files over 300 KB take noticeably long on a phone connection.', 'liteforge-site-tools' ),
			fix: links.media ? __( 'Convert JPEG and PNG pictures to WebP under Media. It keeps the originals.', 'liteforge-site-tools' ) : __( 'Save these pictures as WebP, or with a lower quality, and replace them.', 'liteforge-site-tools' ),
			items: lines( heavy, withSize ), links: media,
		} );
	}
	const loose = once( list.filter( ( p ) => ! p.sized ) );
	if ( loose.length ) {
		add( {
			id: 'unsized', level: result.cls > LIMITS.cls[ 0 ] ? 'medium' : 'low',
			title: sprintf( /* translators: %d: number of pictures. */ _n( '%d picture does not say how large it is', '%d pictures do not say how large they are', loose.length, 'liteforge-site-tools' ), loose.length ),
			why: __( 'The browser cannot keep space free for such a picture. Unless the design reserves the space in another way, the text below jumps when the picture arrives.', 'liteforge-site-tools' ),
			fix: __( 'Insert these pictures from the media library with an Image block, which adds width and height. If a plugin or a piece of HTML prints them, add width and height there.', 'liteforge-site-tools' ),
			items: lines( loose, ( p ) => fileName( p.url ) ), edit: true,
		} );
	}
}

/** Findings about what the visitor sees first. */
function firstViewFindings( { result, detail, facts, device }, settings, add ) {
	const top = detail.largest;
	const page = facts?.page;
	const canPreload = page && page !== 'other';
	const slow = grade( 'lcp', result.lcp );
	if ( slow && slow !== 'good' ) {
		add( {
			id: 'lcp', level: slow === 'poor' ? 'high' : 'medium',
			title: sprintf( /* translators: %s: time. */ __( 'The largest element appears after %s', 'liteforge-site-tools' ), ms( result.lcp ) ),
			why: __( 'Until then the page looks unfinished. On this computer it should be well under 2.5 seconds, because phones are slower.', 'liteforge-site-tools' ),
			fix: __( 'Work through the other findings from the top. The answer of the server, files that hold back the page and large pictures are the usual reasons.', 'liteforge-site-tools' ),
			items: top?.what ? [ top.what ] : [],
		} );
	}
	if ( top?.lazy ) {
		add( {
			id: 'lazy', level: 'high', title: __( 'The first picture is told to wait', 'liteforge-site-tools' ),
			why: __( 'The largest picture on the first screen is marked for loading only when it is needed. The browser finds out too late that it is needed at once.', 'liteforge-site-tools' ),
			fix: __( 'Switch on the fix below. It lets the first picture of every page load at once. If this is not the first picture of the page, turn off lazy loading for it in the block or plugin that shows it.', 'liteforge-site-tools' ),
			items: [ fileName( top.url ) ], action: settings.lazy_pictures ? null : { key: 'lazy_pictures' }, edit: true,
		} );
	} else if ( top?.image && ! top.high && ! top.preloaded && canPreload && new URL( top.url ).origin === window.location.origin && /\.(jpe?g|png|gif|webp|avif)$/i.test( new URL( top.url ).pathname ) ) {
		add( {
			id: 'preload-image', level: slow === 'good' || ! slow ? 'low' : 'medium', title: __( 'The first picture could start loading earlier', 'liteforge-site-tools' ),
			why: __( 'The browser finds this picture only after reading other files.', 'liteforge-site-tools' ),
			fix: __( 'Announce the picture at the top of this page. Undo it when you change the picture, because the old one would still be loaded.', 'liteforge-site-tools' ),
			items: [ fileName( top.url ) ],
			action: { preload: { page, kind: 'image', url: top.url, srcset: top.srcset, sizes: top.sizes, media: device === 'phone' ? '(max-width: 767px)' : '(min-width: 768px)' }, text: __( 'Load this picture early on this page', 'liteforge-site-tools' ) },
		} );
	}
	const stale = ( facts?.preloads || [] ).filter( ( p ) => p.kind === 'image' && ( ! p.media || p.media.startsWith( device === 'phone' ? '(max' : '(min' ) ) && top && ! top.preloaded );
	if ( stale.length ) {
		add( {
			id: 'stale', level: 'medium', title: __( 'A picture is loaded early although it is not the largest one any more', 'liteforge-site-tools' ),
			why: __( 'It takes time away from the picture or text that visitors see first.', 'liteforge-site-tools' ),
			fix: __( 'Undo it under Fixes, in the list of files loaded early.', 'liteforge-site-tools' ), items: stale.map( ( p ) => fileName( p.url ) ),
		} );
	}
	const jumpy = grade( 'cls', result.cls );
	if ( jumpy && jumpy !== 'good' ) {
		add( {
			id: 'cls', level: jumpy === 'poor' ? 'high' : 'medium',
			title: sprintf( /* translators: %s: CLS value. */ __( 'The page jumps while it loads (CLS %s)', 'liteforge-site-tools' ), shift( result.cls ) ),
			why: __( 'People lose their place or press the wrong button when content moves.', 'liteforge-site-tools' ),
			fix: __( 'Look at the elements listed here. Give pictures a width and height, reserve space for banners and embeds, and avoid inserting content above existing content.', 'liteforge-site-tools' ),
			items: detail.jumps.flatMap( ( j ) => j.what.map( ( w ) => `${ w }: ${ shift( j.value ) }` ) ), edit: true,
		} );
	}
}

/** Findings about style sheets, scripts, fonts and other servers. */
function fileFindings( { result, detail, facts }, settings, links, add ) {
	const { files } = detail;
	const plugins = links.plugins ? { text: __( 'See what each plugin is used for', 'liteforge-site-tools' ), url: links.plugins } : { text: __( 'Open the plugin list', 'liteforge-site-tools' ), url: links.pluginList };
	const blocking = files.filter( ( f ) => f.blocking ).sort( ( a, b ) => b.end - a.end );
	if ( blocking.length > 3 || blocking.some( ( f ) => ! f.own ) ) {
		add( {
			id: 'blocking', level: blocking.some( ( f ) => ! f.own ) || blocking.length > 10 ? 'medium' : 'low',
			title: sprintf( /* translators: %d: number of files. */ _n( '%d file holds back the page', '%d files hold back the page', blocking.length, 'liteforge-site-tools' ), blocking.length ),
			why: __( 'The browser shows nothing until it has loaded these style sheets and scripts. Files from other servers are the slowest, because the browser has to connect to them first.', 'liteforge-site-tools' ),
			fix: __( 'The folder in the address usually names the plugin. Remove plugins you do not need. For those you keep, look in their settings for options such as "load only where used" or "load in footer". This screen does not move files itself, because that can break a design.', 'liteforge-site-tools' ),
			items: lines( blocking, ( f ) => `${ f.own ? new URL( f.url ).pathname : fileName( f.url ) } (${ f.size === null ? '?' : bytes( f.size ) }, ${ ms( f.time ) })` ), links: [ plugins ],
		} );
	}
	if ( result.longTime > 300 ) {
		const scripts = files.filter( ( f ) => f.kind === 'script' && f.size ).sort( ( a, b ) => b.size - a.size );
		add( {
			id: 'tasks', level: result.longTime > 1000 ? 'high' : 'medium',
			title: sprintf( /* translators: 1: number, 2: time. */ _n( '%1$d long task kept the page busy for %2$s', '%1$d long tasks kept the page busy for %2$s in total', result.longCount, 'liteforge-site-tools' ), result.longCount, ms( result.longTime ) ),
			why: __( 'During a long task the page does not react to clicks. Phones need several times as long for the same work.', 'liteforge-site-tools' ),
			fix: __( 'Scripts are the usual reason. The browser does not say which one it was, so this list shows the largest ones. Switch off sliders, chat windows, trackers and other extras you do not need, and check again after each one.', 'liteforge-site-tools' ),
			items: lines( scripts, withSize, 5 ), links: [ plugins ],
		} );
	}
	if ( result.bytes > 3 * 1024 * 1024 ) {
		add( {
			id: 'weight', level: 'medium', title: sprintf( /* translators: %s: size. */ __( 'The first load needs %s', 'liteforge-site-tools' ), bytes( result.bytes ) ),
			why: __( 'Large pages are slow on phones and use up mobile data.', 'liteforge-site-tools' ),
			fix: __( 'Start with the largest files in the list. Videos should start only after a click.', 'liteforge-site-tools' ),
			items: lines( files.filter( ( f ) => f.size ).sort( ( a, b ) => b.size - a.size ), withSize, 5 ),
		} );
	}
	const hosts = {};
	files.filter( ( f ) => ! f.own ).forEach( ( f ) => { hosts[ f.host ] = ( hosts[ f.host ] || 0 ) + 1; } );
	const names = Object.entries( hosts ).sort( ( a, b ) => b[ 1 ] - a[ 1 ] );
	if ( names.length ) {
		add( {
			id: 'hosts', level: names.length > 5 ? 'medium' : 'low',
			title: sprintf( /* translators: %d: number of servers. */ _n( 'The page uses files from %d other server', 'The page uses files from %d other servers', names.length, 'liteforge-site-tools' ), names.length ),
			why: __( 'Each one costs time to connect, and it learns the network address of your visitors.', 'liteforge-site-tools' ),
			fix: __( 'Keep only the services you use. Some disappear when you remove a plugin or an embedded map or video.', 'liteforge-site-tools' ),
			items: lines( names, ( [ host, n ] ) => `${ host } (${ n })`, 10 ), links: [ plugins ],
		} );
	}
	const broken = files.filter( ( f ) => f.status >= 400 );
	if ( broken.length ) {
		add( {
			id: 'broken', level: 'medium', title: sprintf( /* translators: %d: number of files. */ _n( '%d file could not be loaded', '%d files could not be loaded', broken.length, 'liteforge-site-tools' ), broken.length ),
			why: __( 'The browser asks for these files in vain. Something may also be missing on the page.', 'liteforge-site-tools' ),
			fix: __( 'Upload the missing file again, or remove what asks for it.', 'liteforge-site-tools' ),
			items: lines( broken, ( f ) => `${ f.url } (${ f.status })` ), edit: true,
		} );
	}
	const packed = files.filter( ( f ) => f.own && [ 'style', 'script' ].includes( f.kind ) && f.full > 2000 && f.size === f.full );
	if ( packed.length ) {
		add( {
			id: 'compression', level: 'high', title: __( 'Style sheets or scripts are sent without compression', 'liteforge-site-tools' ),
			why: __( 'Compressed text files are usually a third of the size or less.', 'liteforge-site-tools' ),
			fix: __( 'Ask your host to switch on gzip or Brotli compression for CSS, JavaScript, SVG and HTML.', 'liteforge-site-tools' ), items: lines( packed, withSize, 5 ),
		} );
	}
	const google = files.some( ( f ) => /fonts\.(googleapis|gstatic)\.com/.test( f.host ) );
	if ( detail.fonts.length > 4 || google ) {
		add( {
			id: 'fonts', level: google ? 'medium' : 'low',
			title: google ? __( 'Fonts are loaded from Google', 'liteforge-site-tools' ) : sprintf( /* translators: %d: number of files. */ __( 'The page loads %d font files', 'liteforge-site-tools' ), detail.fonts.length ),
			why: google ? __( 'The browser has to connect to two more servers before it can show text in the right font. Google also learns the network address of your visitors.', 'liteforge-site-tools' ) : __( 'Each weight and style of a font is a file of its own.', 'liteforge-site-tools' ),
			fix: google ? __( 'Keep the font files on your own site. The font settings of WordPress can download Google fonts: open the editor, then Styles and Typography.', 'liteforge-site-tools' ) : __( 'Use fewer weights and styles. Two or three files are enough for most designs.', 'liteforge-site-tools' ),
			items: lines( detail.fonts, ( f ) => `${ f.family ? `${ f.family }: ` : '' }${ withSize( f ) }` ),
			links: links.brand ? [ { text: __( 'Open the font settings', 'liteforge-site-tools' ), url: links.brand } ] : [],
		} );
	}
	const hidden = detail.fonts.filter( ( f ) => [ 'auto', 'block' ].includes( f.display ) );
	if ( hidden.length ) {
		add( {
			id: 'display', level: 'low', title: __( 'Text can stay invisible while a font loads', 'liteforge-site-tools' ),
			why: __( 'These fonts do not allow the browser to show a standard font first.', 'liteforge-site-tools' ),
			fix: __( 'Whoever added the font can set "font-display: swap" in its style sheet. For fonts from a plugin, look for "font display" in its settings.', 'liteforge-site-tools' ), items: lines( hidden, ( f ) => f.family || fileName( f.url ) ),
		} );
	}
	const main = detail.fonts.find( ( f ) => f.main && f.own && ! f.preloaded && /\.woff2?($|\?)/i.test( f.url ) );
	if ( main && facts?.page && facts.page !== 'other' ) {
		add( {
			id: 'preload-font', level: 'low', title: __( 'The main font could start loading earlier', 'liteforge-site-tools' ),
			why: __( 'The browser finds the font only after reading the style sheets, so text may change its look for a moment.', 'liteforge-site-tools' ),
			fix: __( 'Announce the font at the top of this page. Do it for one font file only, and undo it when you change the font.', 'liteforge-site-tools' ), items: [ `${ main.family }: ${ withSize( main ) }` ],
			action: { preload: { page: facts.page, kind: 'font', url: main.url, srcset: '', sizes: '', media: '' }, text: __( 'Load this font early on this page', 'liteforge-site-tools' ) },
		} );
	}
	if ( detail.emoji && ! settings.no_emoji ) {
		add( {
			id: 'emoji', level: 'low', title: __( 'The emoji script is loaded', 'liteforge-site-tools' ),
			why: __( 'It is small, but only very old browsers need it.', 'liteforge-site-tools' ), fix: __( 'Switch it off. Emoji keep working.', 'liteforge-site-tools' ), action: { key: 'no_emoji' },
		} );
	}
	if ( detail.embed && ! settings.no_embed ) {
		add( {
			id: 'embed', level: 'low', title: __( 'The embed script is loaded without being used', 'liteforge-site-tools' ),
			why: __( 'It shows posts from other WordPress sites, and there are none on this page.', 'liteforge-site-tools' ), fix: __( 'Load it only on pages that use it.', 'liteforge-site-tools' ), action: { key: 'no_embed' },
		} );
	}
}

/** Findings about how the server answered. */
function answerFindings( { facts, visitor, caching }, server, links, add ) {
	const cached = visitor?.cache?.hit;
	const wait = visitor && visitor.status < 400 ? visitor.second : null;
	if ( wait > 600 && ! cached ) {
		add( {
			id: 'answer', level: wait > 1500 ? 'high' : 'medium', title: sprintf( /* translators: %s: time. */ __( 'The server needs %s to answer a visitor', 'liteforge-site-tools' ), ms( wait ) ),
			why: __( 'Nothing else can start before the answer arrives. No sign of a page cache was found, so WordPress probably builds the page again for every visitor.', 'liteforge-site-tools' ),
			fix: __( 'Ask your host for a page cache, or install one page cache plugin. Pages with a cart, an account or a form that changes for each visitor must be left out of it.', 'liteforge-site-tools' ), links: [ { text: __( 'Open the plugin list', 'liteforge-site-tools' ), url: links.pluginList } ],
		} );
	}
	if ( visitor && ! visitor.encoding ) {
		add( {
			id: 'html', level: 'medium', title: __( 'The page itself seems to be sent without compression', 'liteforge-site-tools' ),
			why: __( 'Compressed pages are usually a third of the size or less.', 'liteforge-site-tools' ), fix: __( 'Ask your host to switch on gzip or Brotli compression for HTML.', 'liteforge-site-tools' ),
		} );
	}
	const brief = caching.filter( ( f ) => f.seconds === null || f.seconds < 7 * DAY );
	if ( brief.length ) {
		add( {
			id: 'caching', level: 'medium', title: __( 'Browsers may not keep files for long', 'liteforge-site-tools' ),
			why: __( 'On the next page or visit the browser asks for the same files again.', 'liteforge-site-tools' ),
			fix: __( 'Add the browser caching rules under Server to your server settings, or ask your host to do it.', 'liteforge-site-tools' ),
			items: brief.map( ( f ) => `${ fileName( f.url ) }: ${ f.seconds === null ? __( 'no rule', 'liteforge-site-tools' ) : f.seconds < DAY ? __( 'less than a day', 'liteforge-site-tools' ) : sprintf( /* translators: %d: number of days. */ _n( '%d day', '%d days', Math.floor( f.seconds / DAY ), 'liteforge-site-tools' ), Math.floor( f.seconds / DAY ) ) }` ),
		} );
	}
	if ( ! facts ) return;
	const calls = facts.calls.reduce( ( n, c ) => n + c.ms, 0 );
	if ( facts.calls.length ) {
		add( {
			id: 'calls', level: calls > 200 ? 'high' : 'medium', title: sprintf( /* translators: %s: time. */ __( 'WordPress asked other servers while building the page, which took %s', 'liteforge-site-tools' ), ms( calls ) ),
			why: __( 'The visitor waits until the other server has answered. If it is down, your page is slow or fails.', 'liteforge-site-tools' ),
			fix: __( 'Find the plugin that uses this service and look for a cache setting, or ask its makers. If it was a single update check, it is gone when you check again.', 'liteforge-site-tools' ), items: lines( facts.calls, ( c ) => `${ c.host }: ${ ms( c.ms ) }` ),
			links: [ { text: __( 'Open the plugin list', 'liteforge-site-tools' ), url: links.pluginList } ],
		} );
	}
	const base = facts.database;
	if ( base.queries > 150 || base.ms > 300 || base.repeated.length ) {
		add( {
			id: 'queries', level: base.ms > 300 ? 'high' : 'low', title: sprintf( /* translators: 1: number of queries, 2: time. */ __( 'The page needed %1$s database queries, which took %2$s', 'liteforge-site-tools' ), count( base.queries ), ms( base.ms ) ),
			why: __( 'Many or slow queries make the server slow when several visitors arrive at once.', 'liteforge-site-tools' ),
			fix: server.objectCache.on ? __( 'Show the queries under "How the server built the page" to a developer. The function names say which part asked.', 'liteforge-site-tools' ) : __( 'Ask your host whether an object cache such as Redis is available. It answers repeated queries from memory. The list under "How the server built the page" helps a developer.', 'liteforge-site-tools' ),
		} );
	}
}

/** Findings about the server that are the same for every page. */
export function serverFindings( server ) {
	const list = [];
	if ( server.php.ended ) {
		list.push( { id: 'php', level: 'medium', title: sprintf( /* translators: %s: version. */ __( 'PHP %s no longer gets security fixes', 'liteforge-site-tools' ), server.php.version ), why: __( 'Newer versions are safer, and most sites also run faster on them.', 'liteforge-site-tools' ), fix: __( 'Make a backup, update your plugins, then choose a newer PHP version in the settings of your host.', 'liteforge-site-tools' ), links: [ { text: __( 'Open Site Health', 'liteforge-site-tools' ), url: server.links.health } ] } );
	}
	if ( server.opcache.state === 'off' || server.opcache.full ) {
		list.push( { id: 'opcache', level: 'high', title: server.opcache.full ? __( 'The memory for compiled PHP code (OPcache) is full', 'liteforge-site-tools' ) : __( 'OPcache is off', 'liteforge-site-tools' ), why: __( 'PHP has to read and translate WordPress again for every request.', 'liteforge-site-tools' ), fix: server.opcache.full ? __( 'Ask your host to raise opcache.memory_consumption.', 'liteforge-site-tools' ) : __( 'Ask your host to switch on OPcache.', 'liteforge-site-tools' ) } );
	}
	if ( server.autoload.bytes > server.autoload.limit ) {
		list.push( { id: 'autoload', level: 'medium', title: sprintf( /* translators: %s: size. */ __( 'WordPress reads %s of settings for every page', 'liteforge-site-tools' ), bytes( server.autoload.bytes ) ), why: __( 'Plugins store settings that WordPress always loads, sometimes even after the plugin is gone. WordPress itself warns above about 800 KB.', 'liteforge-site-tools' ), fix: __( 'The largest entries are listed under Server. The start of a name often tells which plugin it belongs to. Look for a cleanup option in that plugin. Do not delete entries in the database unless you know what they are, and make a backup first.', 'liteforge-site-tools' ), links: [ { text: __( 'Open the plugin list', 'liteforge-site-tools' ), url: server.links.pluginList } ] } );
	}
	if ( server.debug.length ) {
		list.push( { id: 'debug', level: 'low', title: __( 'Settings for developers are switched on', 'liteforge-site-tools' ), why: __( 'They make WordPress do extra work and can show error messages to visitors.', 'liteforge-site-tools' ), fix: __( 'If nobody is working on the site, set these to false in wp-config.php.', 'liteforge-site-tools' ), items: server.debug } );
	}
	return list;
}

/** Everything worth saying about a check, most important first. */
export function findingsOf( check, server, settings ) {
	const list = [];
	const add = ( item ) => list.push( { items: [], ...item, links: [ ...( item.edit && check.facts?.about.edit ? [ { text: __( 'Edit this page', 'liteforge-site-tools' ), url: check.facts.about.edit } ] : [] ), ...( item.links || [] ) ] } );
	answerFindings( check, server, server.links, add );
	firstViewFindings( check, settings, add );
	pictureFindings( check, server.links, add );
	fileFindings( check, settings, server.links, add );
	serverFindings( server ).forEach( add );
	return list.sort( ( a, b ) => RANK[ a.level ] - RANK[ b.level ] );
}
