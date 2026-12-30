/* The repository tsconfig.json sets Preact as the JSX runtime. @jsxRuntime classic @jsx lfEl @jsxFrag lfFrag */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, ExternalLink, Notice, Spinner } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

/** Visible text of a page and the types that other scripts on it output. */
export async function readPage( url ) {
	const response = await window.fetch( url, { credentials: 'same-origin', cache: 'no-store' } );
	if ( ! response.ok ) {
		throw new Error( response.statusText );
	}
	const doc = new window.DOMParser().parseFromString( await response.text(), 'text/html' );
	const otherTypes = [];
	doc.querySelectorAll( 'script[type="application/ld+json"]:not(.lfst-schema)' ).forEach( ( script ) => {
		try {
			const source = ( script.id || script.className || '' ).slice( 0, 200 );
			const data = JSON.parse( script.textContent );
			[].concat( data[ '@graph' ] || data ).forEach( ( node ) => [].concat( node?.[ '@type' ] || [] ).forEach( ( type ) => otherTypes.push( { type: String( type ).slice( 0, 100 ), source } ) ) );
		} catch ( e ) {
			// Broken data from another tool cannot be compared.
		}
	} );
	doc.querySelectorAll( 'script, style, noscript, template, #wpadminbar, [hidden]:not([hidden="until-found"])' ).forEach( ( element ) => element.remove() );
	doc.querySelectorAll( '[style]' ).forEach( ( element ) => element.style.display === 'none' && element.remove() );
	const walker = doc.createTreeWalker( doc.body, window.NodeFilter.SHOW_TEXT );
	const text = [];
	while ( walker.nextNode() ) {
		text.push( walker.currentNode.nodeValue );
	}
	return { pageText: text.join( ' ' ).replace( /\s+/g, ' ' ).slice( 0, 900000 ), otherTypes: otherTypes.slice( 0, 100 ) };
}

/**
 * Requests a preview after each change. The page itself is read once per refresh.
 *
 * @param {Function} getData Returns the request body.
 * @param {string}   key     Changes when the request body changes.
 * @param {*}        refresh Changes when the page should be read again.
 * @param {string}   readUrl Address to read, if it differs from the canonical one. An empty string reads nothing.
 */
export function usePreview( getData, key, refresh, readUrl ) {
	const [ state, setState ] = useState( { loading: true } );
	const pages = useRef( {} );
	const latest = useRef( getData );
	latest.current = getData;
	useEffect( () => {
		let active = true;
		const send = ( page ) => apiFetch( { path: '/liteforge/v1/schema/preview', method: 'POST', data: { ...latest.current(), ...page } } );
		setState( ( old ) => ( { ...old, loading: true } ) );
		const timer = setTimeout( async () => {
			try {
				let result = await send();
				if ( ! active ) {
					return;
				}
				setState( { result, loading: true } );
				const url = readUrl ?? result.url;
				const id = `${ refresh }|${ url }`;
				if ( url && ! ( id in pages.current ) ) {
					pages.current = { [ id ]: await readPage( url ).catch( () => null ) };
				}
				if ( pages.current[ id ] && active ) {
					result = await send( pages.current[ id ] );
				}
				if ( active ) {
					setState( { result, loading: false } );
				}
			} catch ( e ) {
				if ( active ) {
					setState( { error: e.message, loading: false } );
				}
			}
		}, 500 );
		return () => {
			active = false;
			clearTimeout( timer );
		};
	}, [ key, refresh, readUrl ] );
	return state;
}

const count = ( issues, level ) => issues.filter( ( issue ) => issue.level === level ).length;

/** One-line count of problems. */
export function Summary( { state } ) {
	const issues = state.result?.issues;
	if ( ! issues ) {
		return state.error ? <p>{ state.error }</p> : <Spinner />;
	}
	const errors = count( issues, 'error' );
	const warnings = count( issues, 'warning' );
	const tips = count( issues, 'recommendation' );
	return (
		<p className="lfst-schema-summary">
			{ [
				/* translators: %d: number of errors. */
				sprintf( _n( '%d error', '%d errors', errors, 'liteforge-site-tools' ), errors ),
				/* translators: %d: number of warnings. */
				sprintf( _n( '%d warning', '%d warnings', warnings, 'liteforge-site-tools' ), warnings ),
				/* translators: %d: number of recommendations. */
				sprintf( _n( '%d recommendation', '%d recommendations', tips, 'liteforge-site-tools' ), tips ),
			].join( ', ' ) }
		</p>
	);
}

function IssueList( { title, help, issues } ) {
	if ( ! issues.length ) {
		return null;
	}
	const { types } = window.lfstSchema;
	return (
		<div className={ `lfst-schema-issues is-${ issues[ 0 ].level }` }>
			<h4>{ title }</h4>
			<p>{ help }</p>
			<ul>{ issues.map( ( issue, i ) => <li key={ i }><strong>{ [ types[ issue.type ]?.label || issue.type, issue.field ].filter( Boolean ).join( ' › ' ) }</strong>: { issue.message }</li> ) }</ul>
		</div>
	);
}

/** Problems, owners and the generated JSON-LD. */
export function Results( { state } ) {
	const { types, checked, source } = window.lfstSchema;
	const { result, error, loading } = state;
	const [ copied, setCopied ] = useState( false );
	if ( error ) {
		return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	}
	if ( ! result ) {
		return <Spinner />;
	}
	const level = ( name ) => result.issues.filter( ( issue ) => issue.level === name );
	const owned = Object.entries( result.states ).filter( ( [ , value ] ) => value === 'owned' );
	const copy = () => window.navigator.clipboard?.writeText( result.json ).then( () => setCopied( true ) );
	return (
		<div className="lfst-schema-results" aria-busy={ loading }>
			<div role="status"><Summary state={ state } /></div>
			<IssueList title={ __( 'Errors', 'liteforge-site-tools' ) } help={ __( 'An item with a required value missing is not printed. Other wrong values are left out.', 'liteforge-site-tools' ) } issues={ level( 'error' ) } />
			<IssueList title={ __( 'Warnings', 'liteforge-site-tools' ) } help={ __( 'Structured data must match what visitors can see. These items are still printed.', 'liteforge-site-tools' ) } issues={ level( 'warning' ) } />
			<IssueList title={ __( 'Recommendations', 'liteforge-site-tools' ) } help={ __( 'Optional. Add only what is true and applies to this page.', 'liteforge-site-tools' ) } issues={ level( 'recommendation' ) } />
			{ owned.length > 0 && (
				<ul className="lfst-schema-owners">
					{ owned.map( ( [ type ] ) => <li key={ type }>{
						/* translators: 1: structured data type, 2: name of the plugin that prints it. */
						sprintf( __( '%1$s is not printed here because it comes from %2$s.', 'liteforge-site-tools' ), types[ type ].label, result.owners[ type ] )
					}</li> ) }
				</ul>
			) }
			<p className="description">{ result.checked === 'page'
				? __( 'Facts were compared with the text of the saved page.', 'liteforge-site-tools' )
				: __( 'The page could not be opened, so facts were compared with its main content only. Text in the header and footer was not checked.', 'liteforge-site-tools' ) }</p>
			<h4>{ __( 'JSON-LD preview', 'liteforge-site-tools' ) }</h4>
			<pre className="lfst-schema-json" tabIndex="0" aria-label={ __( 'JSON-LD preview', 'liteforge-site-tools' ) }>{ result.json }</pre>
			{ window.navigator.clipboard && <Button variant="secondary" onClick={ copy }>{ copied ? __( 'Copied', 'liteforge-site-tools' ) : __( 'Copy JSON-LD', 'liteforge-site-tools' ) }</Button> }
			<p className="description">
				{ __( 'Valid markup does not guarantee a rich result. Search engines decide what to show.', 'liteforge-site-tools' ) }{ ' ' }
				{
					/* translators: %s: date. */
					sprintf( __( 'Rules last compared with Google documentation on %s.', 'liteforge-site-tools' ), checked )
				}{ ' ' }
				<ExternalLink href={ source }>{ __( 'Read the documentation', 'liteforge-site-tools' ) }</ExternalLink>
			</p>
		</div>
	);
}
