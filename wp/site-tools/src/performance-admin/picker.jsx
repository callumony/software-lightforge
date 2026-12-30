import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { ComboboxControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { decodeEntities } from '@wordpress/html-entities';

/** Chooses a page of the site by name, or by an address that is typed in. */
export function PagePicker( { value, onChange, disabled } ) {
	const [ search, setSearch ] = useState( '' );
	const [ found, setFound ] = useState( [] );
	useEffect( () => {
		let current = true;
		const wait = setTimeout( () => {
			apiFetch( { path: addQueryArgs( '/wp/v2/search', { search, type: 'post', per_page: 20, _fields: 'id,title,url' } ) } )
				.then( ( list ) => current && setFound( list ), () => current && setFound( [] ) );
		}, 250 );
		return () => { current = false; clearTimeout( wait ); };
	}, [ search ] );
	const options = [ { value: '/', label: __( 'Home page', 'liteforge-site-tools' ) } ];
	const add = ( address, label ) => { if ( address && ! options.some( ( o ) => o.value === address ) ) options.push( { value: address, label } ); };
	found.forEach( ( p ) => add( p.url, decodeEntities( p.title ) || p.url ) );
	if ( /^(\/|https?:\/\/)/.test( search ) ) add( search.trim(), search.trim() );
	add( value, value );
	return <ComboboxControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Page', 'liteforge-site-tools' ) } help={ __( 'Type part of a title, or an address such as /shop/.', 'liteforge-site-tools' ) } value={ value } options={ options } onChange={ ( v ) => onChange( v || '/' ) } onFilterValueChange={ setSearch } allowReset={ false } disabled={ disabled } />;
}
