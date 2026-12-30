/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, Notice, SearchControl, SelectControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { Pager } from './pager.jsx';

export function Missing( { enabled, onUse } ) {
	const [ filter, setFilter ] = useState( { search: '', orderby: 'hits', page: 1 } );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const load = useCallback( () => apiFetch( { path: addQueryArgs( '/liteforge/v1/redirects/missing', filter ) } ).then( setData, ( e ) => setError( e.message ) ), [ filter ] );
	useEffect( () => {
		const timer = setTimeout( load, filter.search ? 250 : 0 );
		return () => clearTimeout( timer );
	}, [ load ] );
	const remove = ( id ) => {
		// eslint-disable-next-line no-alert
		if ( ! id && ! window.confirm( __( 'Clear the whole list? This cannot be undone.', 'liteforge-site-tools' ) ) ) return;
		apiFetch( { path: `/liteforge/v1/redirects/missing${ id ? `/${ id }` : '' }`, method: 'DELETE' } ).then( load, ( e ) => setError( e.message ) );
	};
	const linkedFrom = ( row ) => {
		if ( ! row.referrer ) return '';
		/* translators: %s: address of a page. */
		return row.external ? sprintf( __( 'Another site, page %s', 'liteforge-site-tools' ), row.referrer ) : row.referrer;
	};
	return (
		<>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			{ ! enabled && <Notice status="info" isDismissible={ false }>{ __( 'Recording is off. Turn it on under Settings.', 'liteforge-site-tools' ) }</Notice> }
			<p>{ __( 'Addresses visitors asked for that do not exist. Add a redirect when an address used to work.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-redirect-row">
				<SearchControl __nextHasNoMarginBottom label={ __( 'Search addresses', 'liteforge-site-tools' ) } value={ filter.search } onChange={ ( search ) => setFilter( { ...filter, search, page: 1 } ) } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Sort by', 'liteforge-site-tools' ) } value={ filter.orderby } options={ [ { value: 'hits', label: __( 'Most requested', 'liteforge-site-tools' ) }, { value: 'recent', label: __( 'Latest', 'liteforge-site-tools' ) } ] } onChange={ ( orderby ) => setFilter( { ...filter, orderby, page: 1 } ) } />
				{ data?.items.length > 0 && <Button __next40pxDefaultSize variant="secondary" isDestructive onClick={ () => remove( 0 ) }>{ __( 'Clear list', 'liteforge-site-tools' ) }</Button> }
			</div>
			{ data && ! data.items.length && <p>{ filter.search ? __( 'No addresses match.', 'liteforge-site-tools' ) : __( 'Nothing recorded.', 'liteforge-site-tools' ) }</p> }
			{ data?.items.length > 0 && (
				<table className="widefat striped lfst-redirect-table">
					<thead><tr><th scope="col">{ __( 'Address', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Requests', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Last request', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Last linked from', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Actions', 'liteforge-site-tools' ) }</th></tr></thead>
					<tbody>
						{ data.items.map( ( row ) => (
							<tr key={ row.id }>
								<td><code>{ row.path }</code>{ row.redirected && <div className="description">{ __( 'Redirected now', 'liteforge-site-tools' ) }</div> }</td>
								<td>{ row.hits }</td>
								<td>{ row.lastSeen }</td>
								<td>{ linkedFrom( row ) }</td>
								<td>
									{ ! row.redirected && <Button variant="link" onClick={ () => onUse( row.path ) } aria-label={ sprintf( /* translators: %s: address. */ __( 'Add a redirect for %s', 'liteforge-site-tools' ), row.path ) }>{ __( 'Add redirect', 'liteforge-site-tools' ) }</Button> }{ ' ' }
									<Button variant="link" isDestructive onClick={ () => remove( row.id ) } aria-label={ sprintf( /* translators: %s: address. */ __( 'Remove %s from the list', 'liteforge-site-tools' ), row.path ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			<Pager page={ filter.page } pages={ data?.pages || 0 } onChange={ ( page ) => setFilter( { ...filter, page } ) } />
		</>
	);
}
