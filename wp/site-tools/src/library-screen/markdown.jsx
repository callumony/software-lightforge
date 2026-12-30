/**
 * Shows Markdown without ever using it as HTML: every piece becomes a React element, so tags in the text stay text.
 */

const INLINE = /(`+)([^`]|[^`][\s\S]*?[^`])\1(?!`)|(!?)\[((?:!\[[^\]\n]{0,300}\]\([^()\s]{0,1000}\)|[^\]\n]){0,1000})\]\(\s*<?([^\s()<>]{1,2000}(?:\([^\s()<>]{0,500}\)[^\s()<>]{0,500})?)>?(?:\s+["'][^"'\n]{0,500}["'])?\s*\)|(\*\*|__)(?=\S)([^\n]{1,2000}?\S)\6|(\*|_)(?=\S)([^\n]{0,2000}?\S)\8|~~(?=\S)([^\n]{1,2000}?\S)~~|<?(https?:\/\/[^\s<>()]{1,2000})>?|\\([\\`*_{}[\]()#+\-.!>~|])/;

/** Turns the text inside one block into elements. */
function inline( text, link, depth = 0 ) {
	const out = [];
	let rest = text;
	while ( rest ) {
		const m = depth < 6 ? INLINE.exec( rest ) : null;
		if ( ! m ) {
			out.push( rest );
			break;
		}
		if ( m.index ) out.push( rest.slice( 0, m.index ) );
		const key = out.length;
		// Underscores inside a word, as in file_name_here, are not emphasis.
		const inWord = ( m[ 6 ] === '__' || m[ 8 ] === '_' ) && /\w$/.test( rest.slice( 0, m.index ) );
		if ( inWord ) {
			const mark = m[ 6 ] || m[ 8 ];
			out.push( mark );
			rest = rest.slice( m.index + mark.length );
			continue;
		}
		if ( m[ 1 ] ) out.push( <code key={ key }>{ m[ 2 ].trim() }</code> );
		else if ( m[ 5 ] ) out.push( link( { key, url: m[ 5 ], picture: !! m[ 3 ], text: m[ 4 ], label: m[ 3 ] ? m[ 4 ] : inline( m[ 4 ], link, depth + 1 ) } ) );
		else if ( m[ 6 ] ) out.push( <strong key={ key }>{ inline( m[ 7 ], link, depth + 1 ) }</strong> );
		else if ( m[ 8 ] ) out.push( <em key={ key }>{ inline( m[ 9 ], link, depth + 1 ) }</em> );
		else if ( m[ 10 ] ) out.push( <del key={ key }>{ inline( m[ 10 ], link, depth + 1 ) }</del> );
		else if ( m[ 11 ] ) out.push( link( { key, url: m[ 11 ], picture: false, text: m[ 11 ], label: m[ 11 ] } ) );
		else out.push( m[ 12 ] );
		rest = rest.slice( m.index + m[ 0 ].length );
	}
	return out;
}

const LIST = /^(\s*)(?:([-*+])|(\d{1,9})[.)])\s+(.*)$/;
const RULE = /^\s{0,3}(?:(?:-\s*){3,}|(?:\*\s*){3,}|(?:_\s*){3,})$/;
const TABLE_LINE = /^\s*\|?\s*:?-{1,}:?\s*(?:\|\s*:?-{1,}:?\s*)*\|?\s*$/;

/** Cells of a table row. */
const cells = ( line ) => line.trim().replace( /^\||\|$/g, '' ).split( /(?<!\\)\|/ ).map( ( c ) => c.trim() );

/** Turns lines into elements. */
function blocks( lines, link, depth = 0 ) {
	const out = [];
	let i = 0;
	while ( i < lines.length ) {
		const line = lines[ i ];
		const key = out.length;
		const fence = /^\s{0,3}(`{3,}|~{3,})/.exec( line );
		const heading = /^\s{0,3}(#{1,6})\s+(.*?)\s*#*$/.exec( line );
		if ( ! line.trim() ) {
			i++;
		} else if ( fence ) {
			const code = [];
			for ( i++; i < lines.length && ! lines[ i ].trim().startsWith( fence[ 1 ] ); i++ ) code.push( lines[ i ] );
			i++;
			out.push( <pre key={ key }><code>{ code.join( '\n' ) }</code></pre> );
		} else if ( heading ) {
			// The title of the item is the main heading of the screen.
			const Tag = `h${ Math.min( 6, heading[ 1 ].length + 2 ) }`;
			out.push( <Tag key={ key } className={ `is-level-${ heading[ 1 ].length }` }>{ inline( heading[ 2 ], link ) }</Tag> );
			i++;
		} else if ( RULE.test( line ) ) {
			out.push( <hr key={ key } /> );
			i++;
		} else if ( /^\s{0,3}>/.test( line ) && depth < 8 ) {
			const inner = [];
			for ( ; i < lines.length && /^\s{0,3}>/.test( lines[ i ] ); i++ ) inner.push( lines[ i ].replace( /^\s{0,3}>\s?/, '' ) );
			out.push( <blockquote key={ key }>{ blocks( inner, link, depth + 1 ) }</blockquote> );
		} else if ( LIST.test( line ) && depth < 8 ) {
			const first = LIST.exec( line );
			const indent = first[ 1 ].length;
			const ordered = first[ 3 ] !== undefined;
			const items = [];
			for ( ; i < lines.length; i++ ) {
				const m = LIST.exec( lines[ i ] );
				const spaces = lines[ i ].length - lines[ i ].trimStart().length;
				if ( m && m[ 1 ].length <= indent + 1 ) {
					if ( m[ 1 ].length < indent || ( m[ 3 ] !== undefined ) !== ordered ) break;
					items.push( [ m[ 4 ] ] );
				} else if ( ! lines[ i ].trim() ) {
					const next = lines[ i + 1 ] || '';
					if ( ! next.trim() || ( next.length - next.trimStart().length <= indent && ! LIST.test( next ) ) ) break;
					items[ items.length - 1 ].push( '' );
				} else if ( spaces > indent || lines[ i - 1 ].trim() ) {
					items[ items.length - 1 ].push( lines[ i ].slice( Math.min( spaces, indent + 2 ) ) );
				} else break;
			}
			const Tag = ordered ? 'ol' : 'ul';
			out.push(
				<Tag key={ key } start={ ordered ? Number( first[ 3 ] ) : undefined }>
					{ items.map( ( item, n ) => {
						const task = /^\[([ xX])\]\s+(.*)$/.exec( item[ 0 ] );
						const body = task ? [ task[ 2 ], ...item.slice( 1 ) ] : item;
						const plain = body.every( ( l, at ) => ! at || ( l.trim() && ! LIST.test( l ) && ! /^\s{0,3}(?:[`~]{3}|>)/.test( l ) ) );
						return <li key={ n }>{ task && <><input type="checkbox" checked={ task[ 1 ] !== ' ' } readOnly disabled />{ ' ' }</> }{ plain ? inline( body.join( ' ' ), link ) : <>{ inline( body[ 0 ], link ) }{ blocks( body.slice( 1 ), link, depth + 1 ) }</> }</li>;
					} ) }
				</Tag>
			);
		} else if ( line.includes( '|' ) && TABLE_LINE.test( lines[ i + 1 ] || '' ) && lines[ i + 1 ].includes( '-' ) ) {
			const head = cells( line );
			const rows = [];
			for ( i += 2; i < lines.length && lines[ i ].includes( '|' ); i++ ) rows.push( cells( lines[ i ] ) );
			out.push(
				<div key={ key } className="lfst-library-scroll">
					<table>
						<thead><tr>{ head.map( ( c, n ) => <th key={ n } scope="col">{ inline( c, link ) }</th> ) }</tr></thead>
						<tbody>{ rows.map( ( row, r ) => <tr key={ r }>{ head.map( ( c, n ) => <td key={ n }>{ inline( row[ n ] || '', link ) }</td> ) }</tr> ) }</tbody>
					</table>
				</div>
			);
		} else {
			const text = [];
			for ( ; i < lines.length && lines[ i ].trim() && ( ! text.length || ! ( /^\s{0,3}(?:#{1,6}\s|>|`{3}|~{3})/.test( lines[ i ] ) || ( RULE.test( lines[ i ] ) && ! /^\s*-+\s*$/.test( lines[ i ] ) ) || LIST.test( lines[ i ] ) ) ); i++ ) text.push( lines[ i ] );
			const under = text.length > 1 && /^\s*(=+|-+)\s*$/.exec( text[ text.length - 1 ] );
			if ( under ) {
				const Tag = under[ 1 ][ 0 ] === '=' ? 'h3' : 'h4';
				out.push( <Tag key={ key }>{ inline( text.slice( 0, -1 ).join( ' ' ), link ) }</Tag> );
			} else {
				out.push( <p key={ key }>{ text.map( ( t, n ) => [ ...inline( t.trim(), ( p ) => link( { ...p, key: `${ n }-${ p.key }` } ) ), / {2,}$|\\$/.test( t ) ? <br key={ `br${ n }` } /> : '\n' ] ) }</p> );
			}
		}
	}
	return out;
}

/**
 * A Markdown document.
 *
 * `link` receives { key, url, picture, text, label } and returns the element for a link or picture.
 */
export function Markdown( { text, link } ) {
	return <div className="lfst-library-markdown">{ blocks( text.replace( /\r\n?/g, '\n' ).replace( /\t/g, '    ' ).replace( /^---\n[\s\S]*?\n---\n/, '' ).split( '\n' ), link ) }</div>;
}
