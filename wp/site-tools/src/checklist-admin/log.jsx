/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice, SearchControl, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

const data = window.lfstChecklistAdmin;
const EMPTY = { search: '', outcome: '', route: '', user: 0, from: '', to: '' };

/** Choices for a select field, starting with one that filters nothing. */
const choices = ( first, names ) => [ { value: '', label: first }, ...Object.entries( names ).map( ( [ value, label ] ) => ( { value, label } ) ) ];

/** One log entry with every result. */
export function Entry( { id, onBack } ) {
	const [ entry, setEntry ] = useState( null );
	const [ error, setError ] = useState( '' );
	const heading = useRef();
	useEffect( () => { apiFetch( { path: `/liteforge/v1/checklist/log/${ id }` } ).then( setEntry, ( e ) => setError( e.message ) ); }, [ id ] );
	useEffect( () => { heading.current?.focus(); }, [ entry ] );
	const levels = { must: __( 'Must have', 'liteforge-site-tools' ), nice: __( 'Nice to have', 'liteforge-site-tools' ) };
	return (
		<>
			<Button variant="secondary" onClick={ onBack }>{ __( 'Back to the list', 'liteforge-site-tools' ) }</Button>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! entry && ! error && <Spinner /> }
			{ entry && (
				<>
					<h2 ref={ heading } tabIndex={ -1 }>{ entry.title || __( '(no title)', 'liteforge-site-tools' ) }</h2>
					<dl className="lfst-checks-facts">
						<dt>{ __( 'Result', 'liteforge-site-tools' ) }</dt><dd>{ data.outcomes[ entry.outcome ] || entry.outcome }</dd>
						{ entry.reason && <><dt>{ __( 'Reason', 'liteforge-site-tools' ) }</dt><dd>{ entry.reason }</dd></> }
						<dt>{ __( 'Date', 'liteforge-site-tools' ) }</dt><dd>{ entry.date }</dd>
						<dt>{ __( 'Person', 'liteforge-site-tools' ) }</dt><dd>{ entry.person }</dd>
						<dt>{ __( 'Action', 'liteforge-site-tools' ) }</dt><dd>{ entry.event } ({ entry.route })</dd>
						<dt>{ __( 'Content', 'liteforge-site-tools' ) }</dt><dd>{ entry.edit ? <a href={ entry.edit }>{ __( 'Edit', 'liteforge-site-tools' ) }</a> : __( 'Deleted', 'liteforge-site-tools' ) }</dd>
					</dl>
					<table className="widefat striped">
						<thead><tr><th scope="col">{ __( 'Check', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Level', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Result', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Details', 'liteforge-site-tools' ) }</th></tr></thead>
						<tbody>
							{ entry.checks.map( ( check ) => (
								<tr key={ check.id }>
									<th scope="row">{ check.title }</th>
									<td>{ levels[ check.level ] }</td>
									<td className={ `is-${ check.status }` }>{ data.statuses[ check.status ] }</td>
									<td>
										{ check.message }
										{ check.issues?.some( ( issue ) => issue.message ) && <ul>{ check.issues.filter( ( issue ) => issue.message ).map( ( issue, i ) => <li key={ i }>{ issue.message }</li> ) }</ul> }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</>
			) }
		</>
	);
}

/** Audit log with filters. */
export function Log() {
	const [ filter, setFilter ] = useState( EMPTY );
	const [ page, setPage ] = useState( 1 );
	const [ list, setList ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ open, setOpen ] = useState( 0 );
	useEffect( () => {
		let current = true;
		const timer = setTimeout( () => {
			apiFetch( { path: addQueryArgs( '/liteforge/v1/checklist/log', { ...filter, page } ) } ).then(
				( found ) => { if ( current ) { setList( found ); setError( '' ); } },
				( e ) => { if ( current ) setError( e.message ); }
			);
		}, filter.search ? 250 : 0 );
		return () => { current = false; clearTimeout( timer ); };
	}, [ filter, page ] );
	if ( open ) return <Entry id={ open } onBack={ () => setOpen( 0 ) } />;
	const change = ( values ) => { setFilter( { ...filter, ...values } ); setPage( 1 ); };
	const filtered = JSON.stringify( filter ) !== JSON.stringify( EMPTY );
	const people = [ { value: 0, label: __( 'Everybody', 'liteforge-site-tools' ) }, ...( list?.people || [] ).map( ( person ) => ( { value: person.id, label: person.name } ) ) ];
	return (
		<>
			<p>{ __( 'Every check that ran before publishing, with its result and who decided to go ahead.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-checks-row">
				<SearchControl __nextHasNoMarginBottom label={ __( 'Search titles and reasons', 'liteforge-site-tools' ) } value={ filter.search } onChange={ ( search ) => change( { search } ) } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Result', 'liteforge-site-tools' ) } value={ filter.outcome } options={ choices( __( 'All results', 'liteforge-site-tools' ), data.outcomes ) } onChange={ ( outcome ) => change( { outcome } ) } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Way of publishing', 'liteforge-site-tools' ) } value={ filter.route } options={ choices( __( 'All ways', 'liteforge-site-tools' ), data.routes ) } onChange={ ( route ) => change( { route } ) } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Person', 'liteforge-site-tools' ) } value={ filter.user } options={ people } onChange={ ( user ) => change( { user: Number( user ) } ) } />
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="date" label={ __( 'From', 'liteforge-site-tools' ) } value={ filter.from } onChange={ ( from ) => change( { from } ) } />
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="date" label={ __( 'To', 'liteforge-site-tools' ) } value={ filter.to } onChange={ ( to ) => change( { to } ) } />
			</div>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! list && ! error && <Spinner /> }
			{ list && ! list.items.length && <p>{ filtered ? __( 'No entries match.', 'liteforge-site-tools' ) : __( 'Nothing recorded yet. Entries appear when content is published.', 'liteforge-site-tools' ) }</p> }
			{ list?.items.length > 0 && (
				<>
					<p><a className="components-button is-secondary" href={ addQueryArgs( data.exportUrl, filter ) }>{ filtered ? __( 'Export these entries (CSV)', 'liteforge-site-tools' ) : __( 'Export all entries (CSV)', 'liteforge-site-tools' ) }</a></p>
					<table className="widefat striped">
						<thead><tr><th scope="col">{ __( 'Date', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Content', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Person', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Action', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Result', 'liteforge-site-tools' ) }</th></tr></thead>
						<tbody>
							{ list.items.map( ( entry ) => {
								const title = entry.title || __( '(no title)', 'liteforge-site-tools' );
								return (
									<tr key={ entry.id }>
										<td>{ entry.date }</td>
										<td><Button variant="link" onClick={ () => setOpen( entry.id ) } aria-label={ sprintf( /* translators: 1: page title, 2: date. */ __( 'Show details: %1$s, %2$s', 'liteforge-site-tools' ), title, entry.date ) }>{ title }</Button></td>
										<td>{ entry.person }</td>
										<td>{ entry.event }<div className="description">{ entry.route }</div></td>
										<td className={ `is-${ entry.outcome }` }>
											{ data.outcomes[ entry.outcome ] || entry.outcome }
											{ entry.failed + entry.warnings > 0 && <div className="description">{ sprintf( /* translators: 1: number of missing must-haves, 2: number of suggestions. */ __( 'Must-haves missing: %1$d, suggestions: %2$d', 'liteforge-site-tools' ), entry.failed, entry.warnings ) }</div> }
											{ entry.reason && <div>{ sprintf( /* translators: %s: reason. */ __( 'Reason: %s', 'liteforge-site-tools' ), entry.reason ) }</div> }
										</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
					{ list.pages > 1 && (
						<nav className="lfst-checks-row" aria-label={ __( 'Pages of this list', 'liteforge-site-tools' ) }>
							<Button variant="secondary" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>{ __( 'Previous', 'liteforge-site-tools' ) }</Button>
							<span>{ sprintf( /* translators: 1: current page, 2: number of pages. */ __( 'Page %1$d of %2$d', 'liteforge-site-tools' ), page, list.pages ) }</span>
							<Button variant="secondary" disabled={ page >= list.pages } onClick={ () => setPage( page + 1 ) }>{ __( 'Next', 'liteforge-site-tools' ) }</Button>
						</nav>
					) }
				</>
			) }
		</>
	);
}
