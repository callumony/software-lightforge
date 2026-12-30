/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, SearchControl, SelectControl, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

const EMPTY = { event: '', user: 0, search: '', page: 1 };

function Panel( { module, settings, setSettings, save, saving } ) {
	const [ filter, setFilter ] = useState( EMPTY );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const set = ( part ) => setFilter( { ...filter, page: 1, ...part } );
	useEffect( () => {
		const stop = new AbortController();
		const timer = setTimeout( () => {
			apiFetch( { path: `/liteforge/v1/activity?${ new URLSearchParams( filter ) }`, signal: stop.signal } ).then( ( r ) => { setData( r ); setError( '' ); }, ( e ) => ! stop.signal.aborted && setError( e.message ) );
		}, filter.search ? 300 : 0 );
		return () => { clearTimeout( timer ); stop.abort(); };
	}, [ filter ] );
	const { SettingsForm } = window.lfst;
	return (
		<>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! data && ! error && <Spinner /> }
			{ data && (
				<>
					<div className="lfst-activity-filter">
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'What happened', 'liteforge-site-tools' ) } value={ filter.event } options={ [ { value: '', label: __( 'Everything', 'liteforge-site-tools' ) }, ...Object.entries( data.events ).map( ( [ value, label ] ) => ( { value, label } ) ) ] } onChange={ ( event ) => set( { event } ) } />
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Who', 'liteforge-site-tools' ) } value={ filter.user } options={ [ { value: 0, label: __( 'Everyone', 'liteforge-site-tools' ) }, ...data.people.map( ( p ) => ( { value: p.id, label: p.name } ) ) ] } onChange={ ( user ) => set( { user: Number( user ) } ) } />
						<SearchControl __nextHasNoMarginBottom hideLabelFromVision={ false } label={ __( 'Name contains', 'liteforge-site-tools' ) } value={ filter.search } onChange={ ( search ) => set( { search } ) } />
					</div>
					{ data.items.length ? (
						<table className="widefat striped">
							<thead><tr><th scope="col">{ __( 'When', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Who', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'What happened', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Where', 'liteforge-site-tools' ) }</th></tr></thead>
							<tbody>{ data.items.map( ( i ) => <tr key={ i.id }><td>{ i.time }</td><td>{ i.user }</td><td>{ i.event }</td><td>{ i.link ? <a href={ i.link }>{ i.label }</a> : i.label }</td></tr> ) }</tbody>
						</table>
					) : <p>{ __( 'Nothing found.', 'liteforge-site-tools' ) }</p> }
					{ data.pages > 1 && (
						<div className="lfst-activity-pages">
							<Button variant="secondary" disabled={ filter.page < 2 } onClick={ () => set( { page: filter.page - 1 } ) }>{ __( 'Newer', 'liteforge-site-tools' ) }</Button>
							<span>{ sprintf( /* translators: 1: page number, 2: number of pages. */ __( '%1$d of %2$d', 'liteforge-site-tools' ), filter.page, data.pages ) }</span>
							<Button variant="secondary" disabled={ filter.page >= data.pages } onClick={ () => set( { page: filter.page + 1 } ) }>{ __( 'Older', 'liteforge-site-tools' ) }</Button>
						</div>
					) }
				</>
			) }
			<SettingsForm module={ module } settings={ settings } setSettings={ setSettings } save={ save } saving={ saving } />
		</>
	);
}

window.lfst.registerPanel( 'activity', Panel );
