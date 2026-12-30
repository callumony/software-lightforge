import { Button, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { get, send } from './api.js';
import { ServiceCard } from './services.jsx';
import { TagCard, VerifyCard } from './tags.jsx';
import './index.css';

function Panel( { settings, setSettings } ) {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( '' );
	const load = () => get( 'connections/status' ).then( setStatus, ( e ) => setError( e.message ) );
	useEffect( () => { load(); }, [] );
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	if ( ! status ) return <Spinner />;
	const saveSettings = async ( values ) => {
		setSettings( await send( 'settings/connections', values ) );
		await load();
		return __( 'Saved. If the site uses a page cache, clear it.', 'liteforge-site-tools' );
	};
	const disconnect = async ( id ) => {
		const result = await send( 'connections/disconnect', { id } );
		setSettings( result.settings );
		setStatus( result.status );
		return __( 'Disconnected.', 'liteforge-site-tools' );
	};
	const shared = { settings, status, setStatus, saveSettings, disconnect };
	return (
		<div className="lfst-connections">
			{ status.blocker && <Notice status="error" isDismissible={ false }>{ status.blocker }</Notice> }
			{ status.gtm && <Notice status="warning" isDismissible={ false }>{ __( 'Google Tag Manager is active. A tag that is in your container and also connected here loads twice and counts everything twice. For each tag below, choose who loads it.', 'liteforge-site-tools' ) }</Notice> }
			<h2>{ __( 'Analytics and ads', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'You paste an ID. The tag loads only after a visitor allows it, and each one is listed in the consent dialog.', 'liteforge-site-tools' ) }</p>
			{ status.tags.map( ( card ) => <TagCard key={ card.id } card={ card } { ...shared } /> ) }
			<h2>{ __( 'Proof that you own the site', 'liteforge-site-tools' ) }</h2>
			{ status.verification.map( ( card ) => <VerifyCard key={ card.id } card={ card } { ...shared } /> ) }
			<h2>{ __( 'Services with a key', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'Keys are encrypted with the security keys in wp-config.php and are never shown again. This protects a copy of the database. Anyone who has access to the server can still decrypt them, so give each key as few permissions as possible.', 'liteforge-site-tools' ) }</p>
			{ status.weakSalts && <Notice status="warning" isDismissible={ false }>{ __( 'wp-config.php has no security keys of its own, so WordPress keeps them in the database beside the encrypted keys. A copy of the database is then enough to decrypt them. Add unique values for AUTH_KEY and AUTH_SALT to wp-config.php first.', 'liteforge-site-tools' ) }</Notice> }
			{ status.services.map( ( card ) => <ServiceCard key={ card.id } card={ card } { ...shared } /> ) }
			{ status.log.length > 0 && <>
				<h2>{ __( 'Recent problems', 'liteforge-site-tools' ) }</h2>
				<table className="widefat striped lfst-connections-log">
					<thead><tr><th scope="col">{ __( 'Time', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Service', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Problem', 'liteforge-site-tools' ) }</th></tr></thead>
					<tbody>{ status.log.map( ( l, i ) => <tr key={ i }><td>{ l.time }</td><td>{ l.name }</td><td>{ l.text }</td></tr> ) }</tbody>
				</table>
				<p><Button variant="secondary" onClick={ () => send( 'connections/log', {}, 'DELETE' ).then( setStatus, ( e ) => setError( e.message ) ) }>{ __( 'Clear the list', 'liteforge-site-tools' ) }</Button></p>
			</> }
			<h2>{ __( 'Not possible from this site', 'liteforge-site-tools' ) }</h2>
			<dl className="lfst-connection-facts">{ status.unavailable.map( ( u ) => <div key={ u.name }><dt>{ u.name }</dt><dd>{ u.why }</dd></div> ) }</dl>
		</div>
	);
}

window.lfst.registerPanel( 'connections', Panel );
