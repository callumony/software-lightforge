/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { Button, ExternalLink, Notice, SearchControl, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

const VERDICT = { PASS: __( 'Indexed', 'liteforge-site-tools' ), PARTIAL: __( 'Indexed, with problems', 'liteforge-site-tools' ), FAIL: __( 'Not indexed: error', 'liteforge-site-tools' ), NEUTRAL: __( 'Not indexed', 'liteforge-site-tools' ) };

function Panel( { module, settings, setSettings, save, saving } ) {
	const [ data, setData ] = useState( null );
	const [ sitemap, setSitemap ] = useState( null );
	const [ page, setPage ] = useState( 1 );
	const [ search, setSearch ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const load = () => apiFetch( { path: `/liteforge/v1/indexing?page=${ page }&search=${ encodeURIComponent( search ) }` } ).then( setData, ( e ) => setNotice( { status: 'error', text: e.message } ) );
	useEffect( () => {
		const timer = setTimeout( load, search ? 300 : 0 );
		return () => clearTimeout( timer );
	}, [ page, search, saving ] );
	const run = async ( key, path, body ) => {
		setBusy( key );
		try {
			const r = await apiFetch( { path: `/liteforge/v1/indexing/${ path }`, method: 'POST', data: body } );
			setNotice( { status: 'success', text: r.message } );
			await load();
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		setBusy( '' );
	};
	const readSitemap = async () => {
		setBusy( 'read' );
		await apiFetch( { path: '/liteforge/v1/indexing/sitemap' } ).then( setSitemap, ( e ) => setNotice( { status: 'error', text: e.message } ) );
		setBusy( '' );
	};
	const { SettingsForm } = window.lfst;
	return (
		<div className="lfst-indexing">
			<p>{ __( 'Google has no way to submit an ordinary page from a site. It finds pages through the sitemap and links. No service can promise that a page will be indexed.', 'liteforge-site-tools' ) }</p>
			{ data?.blocked && <Notice status="warning" isDismissible={ false }>{ data.blocked }</Notice> }
			{ data?.error && <Notice status="error" isDismissible={ false }>{ data.error }</Notice> }
			<SettingsForm module={ module } settings={ settings } setSettings={ setSettings } save={ save } saving={ saving } />
			{ notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			{ ! data && <Spinner /> }
			{ data && (
				<>
					<h3>{ __( 'Sitemap', 'liteforge-site-tools' ) }</h3>
					{ data.sitemap ? <p><ExternalLink href={ data.sitemap }>{ data.sitemap }</ExternalLink></p> : <p>{ __( 'This site has no sitemap.', 'liteforge-site-tools' ) }</p> }
					{ data.property
						? <div className="lfst-indexing-row">
							<Button variant="secondary" isBusy={ busy === 'sitemap' } disabled={ !! busy || ! data.sitemap } onClick={ () => run( 'sitemap', 'sitemap' ) }>{ __( 'Submit to Google', 'liteforge-site-tools' ) }</Button>
							<Button variant="secondary" isBusy={ busy === 'read' } disabled={ !! busy || ! data.sitemap } onClick={ readSitemap }>{ __( 'Ask Google about it', 'liteforge-site-tools' ) }</Button>
						</div>
						: <p>{ __( 'To submit it to Google and see index status, save a Google key and choose a Search Console property under Connections.', 'liteforge-site-tools' ) }</p> }
					{ sitemap && <p role="status">{ sprintf( /* translators: 1: date, 2: date, 3: number of errors, 4: number of warnings. */ __( 'Submitted: %1$s. Last read by Google: %2$s. Errors: %3$d. Warnings: %4$d.', 'liteforge-site-tools' ), sitemap.submitted || __( 'never', 'liteforge-site-tools' ), sitemap.read || __( 'not yet', 'liteforge-site-tools' ), sitemap.errors, sitemap.warnings ) }</p> }
					{ settings.indexnow && (
						<>
							<h3>{ __( 'IndexNow', 'liteforge-site-tools' ) }</h3>
							<div className="lfst-indexing-row">
								<Button variant="secondary" isBusy={ busy === 'all' } disabled={ !! busy } onClick={ () => run( 'all', 'report', { post: 0 } ) }>{ __( 'Report all pages', 'liteforge-site-tools' ) }</Button>
								<span>{ sprintf( /* translators: %d: number of addresses. */ __( 'Waiting to be sent: %d', 'liteforge-site-tools' ), data.indexnow.waiting ) }</span>
								<ExternalLink href={ data.indexnow.key }>{ __( 'Open the key', 'liteforge-site-tools' ) }</ExternalLink>
							</div>
							{ data.indexnow.log.length > 0 && <ul className="lfst-indexing-log">{ data.indexnow.log.map( ( l, i ) => <li key={ i } className={ l.ok ? '' : 'is-bad' }>{ l.time }: { l.text }</li> ) }</ul> }
						</>
					) }
					<h3>{ __( 'Pages', 'liteforge-site-tools' ) }</h3>
					<SearchControl __nextHasNoMarginBottom label={ __( 'Search pages', 'liteforge-site-tools' ) } value={ search } onChange={ ( v ) => { setSearch( v ); setPage( 1 ); } } />
					<table className="widefat striped">
						<thead><tr><th scope="col">{ __( 'Page', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Google', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Reported with IndexNow', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Actions', 'liteforge-site-tools' ) }</th></tr></thead>
						<tbody>{ data.items.map( ( p ) => (
							<tr key={ p.id }>
								<th scope="row"><a href={ p.url }>{ p.title || p.url }</a>{ ! p.open && <p>{ __( 'Not offered to search engines.', 'liteforge-site-tools' ) }</p> }</th>
								<td>
									{ p.checked ? <strong>{ VERDICT[ p.verdict ] || __( 'Unknown', 'liteforge-site-tools' ) }</strong> : __( 'Not checked', 'liteforge-site-tools' ) }
									{ p.state && <p>{ p.state }</p> }
									{ p.canonical && <p>{ sprintf( /* translators: %s: address. */ __( 'Google shows this address instead: %s', 'liteforge-site-tools' ), p.canonical ) }</p> }
									{ p.checked && <p>{ sprintf( /* translators: 1: date, 2: date. */ __( 'Checked %1$s. Last visit by Google: %2$s.', 'liteforge-site-tools' ), p.checked, p.crawled || __( 'none', 'liteforge-site-tools' ) ) } { p.link && <ExternalLink href={ p.link }>{ __( 'Details', 'liteforge-site-tools' ) }</ExternalLink> }</p> }
								</td>
								<td>{ p.sent || '–' }</td>
								<td className="lfst-indexing-row">
									{ data.property && <Button variant="link" disabled={ !! busy || ! p.open } onClick={ () => run( p.id, 'check', { post: p.id } ) }>{ __( 'Check', 'liteforge-site-tools' ) }</Button> }
									{ settings.indexnow && <Button variant="link" disabled={ !! busy || ! p.open } onClick={ () => run( p.id, 'report', { post: p.id } ) }>{ __( 'Report', 'liteforge-site-tools' ) }</Button> }
								</td>
							</tr>
						) ) }</tbody>
					</table>
					{ data.pages > 1 && <div className="lfst-indexing-row">
						<Button variant="secondary" disabled={ page < 2 } onClick={ () => setPage( page - 1 ) }>{ __( 'Previous', 'liteforge-site-tools' ) }</Button>
						<span>{ sprintf( /* translators: 1: page number, 2: number of pages. */ __( '%1$d of %2$d', 'liteforge-site-tools' ), page, data.pages ) }</span>
						<Button variant="secondary" disabled={ page >= data.pages } onClick={ () => setPage( page + 1 ) }>{ __( 'Next', 'liteforge-site-tools' ) }</Button>
					</div> }
				</>
			) }
		</div>
	);
}

window.lfst.registerPanel( 'indexing', Panel );
