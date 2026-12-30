import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { read, send, when } from './api.js';
import { LEVELS } from './scan.jsx';

const GROUPS = {
	malware: __( 'Possible malware', 'liteforge-site-tools' ),
	files: __( 'Changed files', 'liteforge-site-tools' ),
	weak: __( 'Weak spots', 'liteforge-site-tools' ),
	leftover: __( 'Leftovers', 'liteforge-site-tools' ),
};
const CERTAINTY = {
	high: __( 'High confidence', 'liteforge-site-tools' ),
	medium: __( 'Medium confidence', 'liteforge-site-tools' ),
	low: __( 'Low confidence, often harmless', 'liteforge-site-tools' ),
};
const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

/** Turns a list of names into menu choices, with a first choice for everything. */
function choices( all, names ) {
	return [ { value: '', label: all }, ...Object.entries( names ).map( ( [ value, label ] ) => ( { value, label } ) ) ];
}

/** Name of a post, linked to its editor when there is one. */
function PostLink( { post } ) {
	return post.link ? <a href={ post.link }>{ post.text }</a> : post.text;
}

/** One finding with its explanation, its fix and the choice to ignore it. */
function Finding( { item, onChange } ) {
	const [ asking, setAsking ] = useState( false );
	const [ reason, setReason ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const act = ( path, data ) => send( path, data ).then( onChange, ( e ) => setError( e.message ) );
	return (
		<li data-level={ item.severity }>
			<details>
				<summary>
					<strong>{ item.title }</strong>{ ' ' }<span>({ LEVELS[ item.severity ] })</span>
					{ item.place && <span className="lfst-security-place">{ item.place }{ item.line > 0 && ', ' + sprintf( /* translators: %d: line number. */ __( 'line %d', 'liteforge-site-tools' ), item.line ) }</span> }
				</summary>
				<div className="lfst-security-body">
					<p>{ item.why }</p>
					{ item.excerpt && <code>{ item.excerpt }</code> }
					{ item.link && <p><a href={ item.link }>{ __( 'Open it in WordPress', 'liteforge-site-tools' ) }</a></p> }
					{ item.posts.length > 0 && <ul>{ item.posts.map( ( p, i ) => <li key={ i }><PostLink post={ p } /></li> ) }</ul> }
					<h3>{ __( 'What to do', 'liteforge-site-tools' ) }</h3>
					<ol>{ item.fix.map( ( f ) => <li key={ f }>{ f }</li> ) }</ol>
					<p className="description">{ CERTAINTY[ item.confidence ] }. { /* translators: %s: date and time. */ sprintf( __( 'First seen: %s.', 'liteforge-site-tools' ), when( item.first ) ) }</p>
					{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
					{ item.ignored && <>
						<p>{ sprintf( /* translators: 1: reason, 2: user name, 3: date and time. */ __( 'Ignored: "%1$s" (%2$s, %3$s)', 'liteforge-site-tools' ), item.ignored.reason, item.ignored.by, when( item.ignored.time ) ) }</p>
						<Button variant="secondary" onClick={ () => act( '/unignore', { id: item.id } ) }>{ __( 'Show this finding again', 'liteforge-site-tools' ) }</Button>
					</> }
					{ ! item.ignored && ! asking && <Button variant="secondary" onClick={ () => setAsking( true ) }>{ __( 'Ignore…', 'liteforge-site-tools' ) }</Button> }
					{ asking && ! item.ignored && (
						<form onSubmit={ ( e ) => { e.preventDefault(); act( '/ignore', { id: item.id, reason } ); } }>
							<TextControl { ...field } label={ __( 'Why is this fine?', 'liteforge-site-tools' ) } help={ __( 'The finding comes back if the file or entry changes.', 'liteforge-site-tools' ) } value={ reason } maxLength={ 300 } onChange={ setReason } />
							<div className="lfst-security-actions">
								<Button variant="primary" type="submit">{ __( 'Ignore this finding', 'liteforge-site-tools' ) }</Button>
								<Button variant="tertiary" onClick={ () => setAsking( false ) }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button>
							</div>
						</form>
					) }
				</div>
			</details>
		</li>
	);
}

/** Findings of the last complete scan, one page at a time. */
export function Findings( { status, setStatus, version } ) {
	const [ query, setQuery ] = useState( { group: '', severity: '', ignored: false, page: 1 } );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ round, setRound ] = useState( 0 );
	useEffect( () => {
		let current = true;
		read( addQueryArgs( '/findings', query ) ).then( ( d ) => {
			if ( ! current ) return;
			if ( query.page > 1 && query.page > d.pages ) setQuery( { ...query, page: Math.max( 1, d.pages ) } );
			setData( d );
		}, ( e ) => current && setError( e.message ) );
		return () => { current = false; };
	}, [ query, version, round ] );
	const filter = ( change ) => setQuery( { ...query, page: 1, ...change } );
	const changed = ( now ) => { setStatus( now ); setRound( round + 1 ); };
	return (
		<section aria-label={ __( 'Findings', 'liteforge-site-tools' ) }>
			<h2>{ __( 'Findings', 'liteforge-site-tools' ) }</h2>
			<div className="lfst-security-filters">
				<SelectControl { ...field } label={ __( 'Kind', 'liteforge-site-tools' ) } value={ query.group } options={ choices( __( 'All', 'liteforge-site-tools' ), GROUPS ) } onChange={ ( group ) => filter( { group } ) } />
				<SelectControl { ...field } label={ __( 'Severity', 'liteforge-site-tools' ) } value={ query.severity } options={ choices( __( 'All', 'liteforge-site-tools' ), LEVELS ) } onChange={ ( severity ) => filter( { severity } ) } />
				<SelectControl { ...field } label={ __( 'Show', 'liteforge-site-tools' ) } value={ query.ignored ? '1' : '' } options={ [ { value: '', label: __( 'Open', 'liteforge-site-tools' ) }, { value: '1', label: sprintf( /* translators: %d: number. */ __( 'Ignored (%d)', 'liteforge-site-tools' ), status.ignored ) } ] } onChange={ ( v ) => filter( { ignored: v === '1' } ) } />
			</div>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! data && ! error && <Spinner /> }
			{ data && data.total === 0 && <p>{ __( 'Nothing here.', 'liteforge-site-tools' ) }</p> }
			{ data && <ul className="lfst-security-list">{ data.items.map( ( item ) => <Finding key={ item.id } item={ item } onChange={ changed } /> ) }</ul> }
			{ data && data.pages > 1 && (
				<div className="lfst-security-actions">
					<Button variant="secondary" disabled={ query.page <= 1 } onClick={ () => setQuery( { ...query, page: query.page - 1 } ) }>{ __( 'Previous', 'liteforge-site-tools' ) }</Button>
					<span>{ sprintf( /* translators: 1: page, 2: number of pages. */ __( 'Page %1$d of %2$d', 'liteforge-site-tools' ), query.page, data.pages ) }</span>
					<Button variant="secondary" disabled={ query.page >= data.pages } onClick={ () => setQuery( { ...query, page: query.page + 1 } ) }>{ __( 'Next', 'liteforge-site-tools' ) }</Button>
				</div>
			) }
		</section>
	);
}
