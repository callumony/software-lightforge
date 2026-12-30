/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, Notice, SearchControl, SelectControl, TextControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Editor, EMPTY } from './rule-form.jsx';
import { ORIGINS } from './labels.js';
import { Pager } from './pager.jsx';

const STATES = [
	{ value: '', label: __( 'All redirects', 'liteforge-site-tools' ) },
	{ value: 'broken', label: __( 'Target page not published', 'liteforge-site-tools' ) },
	{ value: 'unused', label: __( 'Never used', 'liteforge-site-tools' ) },
	{ value: 'off', label: __( 'Turned off', 'liteforge-site-tools' ) },
];

function Offers( { onUse } ) {
	const [ offers, setOffers ] = useState( [] );
	useEffect( () => { apiFetch( { path: '/liteforge/v1/redirects/offers' } ).then( setOffers, () => {} ); }, [] );
	const dismiss = ( id ) => apiFetch( { path: `/liteforge/v1/redirects/offers/${ id }`, method: 'DELETE' } ).then( () => setOffers( offers.filter( ( o ) => o.id !== id ) ), () => {} );
	if ( ! offers.length ) return null;
	return (
		<section className="lfst-redirect-offers">
			<h3>{ __( 'Deleted pages without a redirect', 'liteforge-site-tools' ) }</h3>
			<ul>
				{ offers.map( ( o ) => (
					<li key={ o.id }>
						<span>{ o.title } <code>{ o.path }</code></span>
						<Button size="compact" variant="secondary" onClick={ () => onUse( { ...EMPTY, source: o.path } ) } aria-label={ sprintf( /* translators: %s: address. */ __( 'Add a redirect for %s', 'liteforge-site-tools' ), o.path ) }>{ __( 'Add redirect', 'liteforge-site-tools' ) }</Button>
						<Button size="compact" variant="tertiary" onClick={ () => dismiss( o.id ) } aria-label={ sprintf( /* translators: %s: address. */ __( 'Dismiss %s', 'liteforge-site-tools' ), o.path ) }>{ __( 'Dismiss', 'liteforge-site-tools' ) }</Button>
					</li>
				) ) }
			</ul>
		</section>
	);
}

function Tester() {
	const [ address, setAddress ] = useState( '' );
	const [ result, setResult ] = useState( null );
	const run = async ( e ) => {
		e.preventDefault();
		try {
			setResult( await apiFetch( { path: addQueryArgs( '/liteforge/v1/redirects/test', { address } ) } ) );
		} catch ( error ) {
			setResult( { error: error.message } );
		}
	};
	const text = () => {
		if ( result.error ) return result.error;
		if ( result.end === 'protected' ) return __( 'WordPress needs this address to work, so it is never redirected.', 'liteforge-site-tools' );
		if ( ! result.steps.length ) {
			/* translators: %s: page title. */
			return result.page ? sprintf( __( 'No redirect. Visitors see: %s.', 'liteforge-site-tools' ), result.page ) : __( 'No redirect matches this address.', 'liteforge-site-tools' );
		}
		return result.end === 'loop' ? __( 'These redirects lead back to each other, so none of them is used:', 'liteforge-site-tools' ) : __( 'Visitors take this route:', 'liteforge-site-tools' );
	};
	return (
		<details className="lfst-redirect-test">
			<summary>{ __( 'Test an address', 'liteforge-site-tools' ) }</summary>
			<form className="lfst-redirect-row" onSubmit={ run }>
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Address to test', 'liteforge-site-tools' ) } value={ address } onChange={ setAddress } />
				<Button __next40pxDefaultSize variant="secondary" type="submit" disabled={ ! address.trim() }>{ __( 'Test', 'liteforge-site-tools' ) }</Button>
			</form>
			<div role="status">
				{ result && <p>{ text() }</p> }
				{ result?.steps?.length > 0 && <ol>{ result.steps.map( ( s, i ) => <li key={ i }><code>{ s.status }</code> { s.url || __( 'Gone', 'liteforge-site-tools' ) } <span className="description">({ s.label })</span></li> ) }</ol> }
			</div>
		</details>
	);
}

function Target( { rule } ) {
	if ( rule.status === 410 ) return __( 'Gone', 'liteforge-site-tools' );
	const text = rule.postId ? rule.postTitle || String( rule.postId ) : rule.target;
	return (
		<>
			{ rule.targetUrl ? <a href={ rule.targetUrl } rel="noreferrer">{ text }</a> : text }
			{ rule.external && <div><strong>{ __( 'Another site', 'liteforge-site-tools' ) }</strong></div> }
		</>
	);
}

export function Rules( { initial } ) {
	const [ editing, setEditing ] = useState( initial );
	const [ filter, setFilter ] = useState( { search: '', state: '', orderby: 'recent', page: 1 } );
	const [ data, setData ] = useState( null );
	const [ selected, setSelected ] = useState( [] );
	const [ notice, setNotice ] = useState( null );
	const load = useCallback( () => apiFetch( { path: addQueryArgs( '/liteforge/v1/redirects', filter ) } ).then( ( d ) => { setData( d ); setSelected( [] ); }, ( e ) => setNotice( { status: 'error', text: e.message } ) ), [ filter ] );
	useEffect( () => {
		const timer = setTimeout( load, filter.search ? 250 : 0 );
		return () => clearTimeout( timer );
	}, [ load ] );
	const change = ( values ) => setFilter( { ...filter, page: 1, ...values } );
	const bulk = async ( action, ids ) => {
		// eslint-disable-next-line no-alert
		if ( action === 'delete' && ! window.confirm( sprintf( /* translators: %d: number of redirects. */ _n( 'Delete %d redirect?', 'Delete %d redirects?', ids.length, 'liteforge-site-tools' ), ids.length ) ) ) return;
		try {
			const done = await apiFetch( { path: '/liteforge/v1/redirects/bulk', method: 'POST', data: { action, ids } } );
			setNotice( done.errors.length ? { status: 'error', text: done.errors.join( ' ' ) } : { status: 'success', text: sprintf( /* translators: %d: number of redirects. */ _n( '%d redirect changed.', '%d redirects changed.', done.done, 'liteforge-site-tools' ), done.done ) } );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		if ( action === 'delete' && ids.length === data.items.length && filter.page > 1 ) setFilter( { ...filter, page: filter.page - 1 } );
		else load();
	};
	if ( editing ) {
		return <Editor initial={ editing } onCancel={ () => setEditing( null ) } onSaved={ ( rule ) => { setEditing( null ); setNotice( { status: 'success', text: sprintf( /* translators: %s: old address. */ __( 'Redirect saved for %s.', 'liteforge-site-tools' ), rule.source ) } ); load(); } } />;
	}
	const all = data?.items.map( ( r ) => r.id ) || [];
	return (
		<>
			{ notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			{ ! window.lfstRedirects.pretty && <Notice status="warning" isDismissible={ false }>{ __( 'Permalinks are set to “Plain”. Redirects from old paths work only if your server passes unknown addresses to WordPress.', 'liteforge-site-tools' ) }</Notice> }
			<Offers onUse={ setEditing } />
			<div className="lfst-redirect-row">
				<Button __next40pxDefaultSize variant="primary" onClick={ () => setEditing( EMPTY ) }>{ __( 'Add redirect', 'liteforge-site-tools' ) }</Button>
				<SearchControl __nextHasNoMarginBottom label={ __( 'Search redirects', 'liteforge-site-tools' ) } value={ filter.search } onChange={ ( search ) => change( { search } ) } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Show', 'liteforge-site-tools' ) } value={ filter.state } options={ STATES } onChange={ ( state ) => change( { state } ) } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Sort by', 'liteforge-site-tools' ) } value={ filter.orderby } options={ [ { value: 'recent', label: __( 'Newest', 'liteforge-site-tools' ) }, { value: 'hits', label: __( 'Most used', 'liteforge-site-tools' ) } ] } onChange={ ( orderby ) => change( { orderby } ) } />
			</div>
			{ data && ! data.items.length && <p>{ filter.search || filter.state ? __( 'No redirects match.', 'liteforge-site-tools' ) : __( 'No redirects yet. Add one for each old address that people may still use.', 'liteforge-site-tools' ) }</p> }
			{ data?.items.length > 0 && (
				<>
					{ selected.length > 0 && (
						<div className="lfst-redirect-row" role="group" aria-label={ __( 'Selected redirects', 'liteforge-site-tools' ) }>
							<Button variant="secondary" onClick={ () => bulk( 'enable', selected ) }>{ __( 'Turn on', 'liteforge-site-tools' ) }</Button>
							<Button variant="secondary" onClick={ () => bulk( 'disable', selected ) }>{ __( 'Turn off', 'liteforge-site-tools' ) }</Button>
							<Button variant="secondary" isDestructive onClick={ () => bulk( 'delete', selected ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button>
						</div>
					) }
					<table className="widefat striped lfst-redirect-table">
						<thead><tr>
							<td><CheckboxControl __nextHasNoMarginBottom aria-label={ __( 'Select all on this page', 'liteforge-site-tools' ) } checked={ selected.length === all.length } onChange={ ( on ) => setSelected( on ? all : [] ) } /></td>
							<th scope="col">{ __( 'Old address', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'New address', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Code', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Used', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Actions', 'liteforge-site-tools' ) }</th>
						</tr></thead>
						<tbody>
							{ data.items.map( ( r ) => (
								<tr key={ r.id }>
									<td><CheckboxControl __nextHasNoMarginBottom aria-label={ sprintf( /* translators: %s: old address. */ __( 'Select %s', 'liteforge-site-tools' ), r.source ) } checked={ selected.includes( r.id ) } onChange={ ( on ) => setSelected( on ? [ ...selected, r.id ] : selected.filter( ( x ) => x !== r.id ) ) } /></td>
									<td><code>{ r.source }</code><div className="description">{ ORIGINS[ r.origin ] }{ ! r.enabled && ` · ${ __( 'Turned off', 'liteforge-site-tools' ) }` }</div>{ r.problem && <div className="lfst-redirect-problem">{ r.problem }</div> }</td>
									<td><Target rule={ r } /></td>
									<td>{ r.status }</td>
									<td>{ r.hits }{ r.lastUsed && <div className="description">{ r.lastUsed }</div> }</td>
									<td>
										<Button variant="link" onClick={ () => setEditing( r ) } aria-label={ sprintf( /* translators: %s: old address. */ __( 'Edit %s', 'liteforge-site-tools' ), r.source ) }>{ __( 'Edit', 'liteforge-site-tools' ) }</Button>{ ' ' }
										<Button variant="link" isDestructive onClick={ () => bulk( 'delete', [ r.id ] ) } aria-label={ sprintf( /* translators: %s: old address. */ __( 'Delete %s', 'liteforge-site-tools' ), r.source ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
					<Pager page={ filter.page } pages={ data.pages } onChange={ ( page ) => setFilter( { ...filter, page } ) } />
				</>
			) }
			<Tester />
		</>
	);
}
