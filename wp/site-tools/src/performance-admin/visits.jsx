import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { count, ms, read, shift } from './api.js';
import { Grade } from './figures.jsx';

const { Field } = window.lfst;
const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const METRICS = [ [ 'lcp', ms, __( 'Largest element visible (LCP)', 'liteforge-site-tools' ) ], [ 'cls', shift, __( 'Jumping (CLS)', 'liteforge-site-tools' ) ], [ 'inp', ms, __( 'Reaction to clicks (INP)', 'liteforge-site-tools' ) ] ];

/** One figure of a page, or how many visits are missing. */
function Cell( { name, format, metric, enough } ) {
	if ( metric.value === null ) {
		return <td><span className="lfst-speed-few">{ sprintf( /* translators: 1: number of visits, 2: number of visits needed. */ __( 'Too few visits: %1$s of %2$s', 'liteforge-site-tools' ), count( metric.n ), count( enough ) ) }</span></td>;
	}
	return <td><strong>{ format( metric.value ) }</strong> <Grade name={ name } value={ metric.value } /></td>;
}

/** Figures from real visits, and the settings for them. */
export function Visits( { module, settings, setSettings, save, saving } ) {
	const [ filter, setFilter ] = useState( { days: 7, device: '' } );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		let current = true;
		read( addQueryArgs( '/visits', filter ) ).then( ( d ) => current && setData( d ), ( e ) => current && setError( e.message ) );
		return () => { current = false; };
	}, [ filter ] );
	const props = module.schema.properties;
	const set = ( key ) => ( v ) => setSettings( { ...settings, [ key ]: v } );
	return (
		<>
			<form className="lfst-form" onSubmit={ ( e ) => { e.preventDefault(); save(); } }>
				<Field name="visits" schema={ props.visits } value={ settings.visits } onChange={ set( 'visits' ) } />
				{ settings.visits && <Field name="visits_sample" schema={ props.visits_sample } value={ settings.visits_sample } onChange={ set( 'visits_sample' ) } /> }
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
			</form>
			<h3>{ __( 'What visitors experienced', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'Three out of four measured visits were at least this fast. The values are approximate, because visits are counted in ranges. Visits by people who can edit the site are left out. Some browsers cannot measure every figure, and the reaction is known only when somebody clicked or typed.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-speed-form">
				<SelectControl { ...field } label={ __( 'Period', 'liteforge-site-tools' ) } value={ String( filter.days ) } options={ [ { value: '1', label: __( 'Today (UTC)', 'liteforge-site-tools' ) }, { value: '7', label: __( 'Last 7 days', 'liteforge-site-tools' ) }, { value: '30', label: __( 'Last 30 days', 'liteforge-site-tools' ) } ] } onChange={ ( days ) => setFilter( { ...filter, days: Number( days ) } ) } />
				<SelectControl { ...field } label={ __( 'Devices', 'liteforge-site-tools' ) } value={ filter.device } options={ [ { value: '', label: __( 'All', 'liteforge-site-tools' ) }, { value: 'phone', label: __( 'Phones (narrow windows)', 'liteforge-site-tools' ) }, { value: 'desktop', label: __( 'Large screens', 'liteforge-site-tools' ) } ] } onChange={ ( device ) => setFilter( { ...filter, device } ) } />
			</div>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! data && ! error && <Spinner /> }
			{ data?.full && <Notice status="warning" isDismissible={ false }>{ __( 'The storage for visits is full. Pages that are not listed yet are counted again when old days have been deleted.', 'liteforge-site-tools' ) }</Notice> }
			{ data && ! data.pages.length && <p>{ __( 'No visits have been measured in this period.', 'liteforge-site-tools' ) }</p> }
			{ data && data.pages.length > 0 && (
				<div className="lfst-speed-scroll">
					<table className="widefat striped">
						<thead><tr>
							<th scope="col">{ __( 'Page', 'liteforge-site-tools' ) }</th>
							<th scope="col">{ __( 'Measured visits', 'liteforge-site-tools' ) }</th>
							{ METRICS.map( ( [ name, , label ] ) => <th scope="col" key={ name }>{ label }</th> ) }
						</tr></thead>
						<tbody>{ data.pages.map( ( p ) => <tr key={ p.page }>
							<th scope="row">{ p.url ? <a href={ p.url }>{ p.title }</a> : p.title }</th>
							<td>{ count( p.views ) }</td>
							{ METRICS.map( ( [ name, format ] ) => <Cell key={ name } name={ name } format={ format } metric={ p[ name ] } enough={ data.enough } /> ) }
						</tr> ) }</tbody>
					</table>
				</div>
			) }
		</>
	);
}
