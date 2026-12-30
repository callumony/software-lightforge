import { Button, Notice } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { get, useAction } from './api.js';

const Facts = ( { rows } ) => <table className="widefat striped"><tbody>{ rows.map( ( [ name, value ] ) => <tr key={ name }><th scope="row">{ name }</th><td>{ value.toLocaleString() }</td></tr> ) }</tbody></table>;

export function Figures() {
	const { busy, message, setMessage, run } = useAction();
	const [ data, setData ] = useState( null );
	const load = ( refresh ) => run( 'load', async () => setData( await get( `connections/google?refresh=${ refresh }` ) ) );
	const { search, visits } = data || {};
	return (
		<section aria-label={ __( 'Figures from Google', 'liteforge-site-tools' ) }>
			<div className="lfst-connection-actions">
				<Button variant="secondary" onClick={ () => load( !! data ) } isBusy={ !! busy } disabled={ !! busy }>{ data ? __( 'Load again', 'liteforge-site-tools' ) : __( 'Show the last 28 days', 'liteforge-site-tools' ) }</Button>
				{ data && <span>{ /* translators: %s: date and time. */ sprintf( __( 'Loaded %s. Search Console is usually two or three days behind.', 'liteforge-site-tools' ), data.time ) }</span> }
			</div>
			{ message && <Notice status={ message.status } onRemove={ () => setMessage( null ) }>{ message.text }</Notice> }
			{ search && <>
				<h3>{ __( 'Google Search', 'liteforge-site-tools' ) }</h3>
				{ search.error ? <Notice status="error" isDismissible={ false }>{ search.error }</Notice> : <>
					<Facts rows={ [ [ __( 'Clicks', 'liteforge-site-tools' ), search.clicks ], [ __( 'Impressions', 'liteforge-site-tools' ), search.impressions ] ] } />
					{ search.queries.length > 0 && (
						<table className="widefat striped">
							<thead><tr><th scope="col">{ __( 'Search words', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Clicks', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Impressions', 'liteforge-site-tools' ) }</th></tr></thead>
							<tbody>{ search.queries.map( ( q ) => <tr key={ q.query }><td>{ q.query }</td><td>{ q.clicks.toLocaleString() }</td><td>{ q.impressions.toLocaleString() }</td></tr> ) }</tbody>
						</table>
					) }
					<h3>{ __( 'Sitemaps', 'liteforge-site-tools' ) }</h3>
					{ search.sitemaps.length === 0 && <p>{ __( 'No sitemap has been submitted in Search Console.', 'liteforge-site-tools' ) }</p> }
					<ul>{ search.sitemaps.map( ( s ) => <li key={ s.path }>{ s.path }: { s.pending ? __( 'not read yet', 'liteforge-site-tools' ) : /* translators: 1: number of errors, 2: number of warnings. */ sprintf( __( '%1$d errors, %2$d warnings', 'liteforge-site-tools' ), s.errors, s.warnings ) }</li> ) }</ul>
				</> }
			</> }
			{ visits && <>
				<h3>{ __( 'Google Analytics', 'liteforge-site-tools' ) }</h3>
				{ visits.error ? <Notice status="error" isDismissible={ false }>{ visits.error }</Notice> : <>
					<Facts rows={ [ [ __( 'Active users', 'liteforge-site-tools' ), visits.users ], [ __( 'Sessions', 'liteforge-site-tools' ), visits.sessions ], [ __( 'Page views', 'liteforge-site-tools' ), visits.views ] ] } />
					<p>{ __( 'Visitors who refuse analytics are not counted.', 'liteforge-site-tools' ) }</p>
				</> }
			</> }
		</section>
	);
}
