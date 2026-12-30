import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { read, send, when } from './api.js';
import { Findings } from './findings.jsx';
import { Scan } from './scan.jsx';
import './index.css';

const { Field, registerPanel } = window.lfst;
const SERVERS = { apache: 'Apache / LiteSpeed', nginx: 'nginx', caddy: 'Caddy', iis: 'IIS' };
const SECTIONS = [
	[ __( 'Files', 'liteforge-site-tools' ), [ 'no_theme_editor', 'no_plugin_editor', 'block_htaccess', 'no_upload_php' ] ],
	[ __( 'Copying', 'liteforge-site-tools' ), [ 'block_hotlink', 'no_right_click', 'no_image_drag' ] ],
	[ __( 'Signing in', 'liteforge-site-tools' ), [ 'login_limit', 'generic_login', 'no_user_list', 'no_xmlrpc' ] ],
	[ __( 'Pages', 'liteforge-site-tools' ), [ 'security_headers', 'same_site_frames', 'hide_version' ] ],
];
const NESTED = { block_hotlink: [ 'hotlink_allow' ], login_limit: [ 'login_attempts', 'login_minutes' ] };

/** Rules for a protection that the web server has to enforce, with a button to copy them. */
function Rules( { feature, server } ) {
	const [ copied, setCopied ] = useState( '' );
	const copy = () => navigator.clipboard?.writeText( feature.rules ).then( () => setCopied( __( 'Copied.', 'liteforge-site-tools' ) ), () => setCopied( __( 'Select the text and copy it yourself.', 'liteforge-site-tools' ) ) );
	return (
		<details className="lfst-security-rules">
			<summary>{ SERVERS[ server.kind ]
				/* translators: %s: name of a web server. */
				? sprintf( __( 'Rules for %s', 'liteforge-site-tools' ), SERVERS[ server.kind ] )
				: __( 'Rules for nginx. Your server could not be recognised, so ask your host for the right form.', 'liteforge-site-tools' ) }</summary>
			<pre tabIndex="0">{ feature.rules }</pre>
			{ navigator.clipboard && <Button variant="secondary" onClick={ copy }>{ __( 'Copy', 'liteforge-site-tools' ) }</Button> } <span role="status">{ copied }</span>
		</details>
	);
}

/** One switch with its state and the settings that belong to it. */
function Switch( { name, props, settings, saved, set, server } ) {
	const feature = server.features[ name ];
	return (
		<div className="lfst-security-switch">
			<Field name={ name } schema={ props[ name ] } value={ settings[ name ] } onChange={ set( name ) } />
			{ feature && settings[ name ] && ! server.writes && ! feature.works && <Notice status="warning" isDismissible={ false }>{ __( 'This switch cannot do it alone on your web server. Somebody has to add the rules below to the server settings.', 'liteforge-site-tools' ) }</Notice> }
			{ feature?.state && settings[ name ] && saved[ name ] && <Notice status={ feature.state.level } isDismissible={ false }>{ feature.state.text }</Notice> }
			{ feature && settings[ name ] && <Rules feature={ feature } server={ server } /> }
			{ settings[ name ] && NESTED[ name ] && <div className="lfst-security-nested lfst-form">{ NESTED[ name ].map( ( k ) => <Field key={ k } name={ k } schema={ props[ k ] } value={ settings[ k ] } onChange={ set( k ) } /> ) }</div> }
		</div>
	);
}

/** Connections that are locked out of signing in at the moment. */
function Locks( { locks, setStatus } ) {
	const [ error, setError ] = useState( '' );
	if ( ! locks.length ) return null;
	return (
		<section aria-label={ __( 'Locked sign-ins', 'liteforge-site-tools' ) }>
			<h2>{ __( 'Locked sign-ins', 'liteforge-site-tools' ) }</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<ul>{ locks.map( ( l ) => <li key={ l.id }>
				<code>{ l.address }</code>{ ' ' }
				{ l.known ? __( '(a browser that has signed in before)', 'liteforge-site-tools' ) : '' }{ ' ' }
				{ sprintf( /* translators: %s: date and time. */ __( 'until %s', 'liteforge-site-tools' ), when( l.until ) ) }{ ' ' }
				<Button variant="link" aria-label={ sprintf( /* translators: %s: network address. */ __( 'Unlock %s', 'liteforge-site-tools' ), l.address ) } onClick={ () => send( '/unlock', { id: l.id } ).then( setStatus, ( e ) => setError( e.message ) ) }>{ __( 'Unlock', 'liteforge-site-tools' ) }</Button>
			</li> ) }</ul>
		</section>
	);
}

/** The Security screen. */
function Panel( { module, settings, setSettings, save, saving } ) {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ saved, setSaved ] = useState( settings );
	const [ version, setVersion ] = useState( 0 );
	const [ checking, setChecking ] = useState( false );
	const load = useCallback( () => read( '/status' ).then( setStatus, ( e ) => setError( e.message ) ), [] );
	useEffect( () => { load(); }, [ load ] );
	const props = module.schema.properties;
	const set = ( key ) => ( v ) => setSettings( { ...settings, [ key ]: v } );
	const submit = async ( e ) => {
		e.preventDefault();
		await save();
		const [ now, stored ] = await Promise.all( [ read( '/status' ), window.wp.apiFetch( { path: '/liteforge/v1/settings/security' } ) ] );
		setSaved( stored );
		setStatus( now );
	};
	const check = () => {
		setChecking( true );
		send( '/check' ).then( setStatus, ( e ) => setError( e.message ) ).finally( () => setChecking( false ) );
	};
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	if ( ! status ) return <Spinner />;
	return (
		<div className="lfst-security">
			<Scan status={ status } setStatus={ setStatus } onDone={ () => setVersion( version + 1 ) } />
			{ status.finished > 0 && <Findings status={ status } setStatus={ setStatus } version={ version } /> }
			<Locks locks={ status.locks } setStatus={ setStatus } />
			<form className="lfst-form" onSubmit={ submit }>
				<h2>{ __( 'Protection', 'liteforge-site-tools' ) }</h2>
				<p>{ __( 'Every switch works on its own and is undone when you turn it off. Read what it can break, switch on one at a time and look at your site afterwards. If the site uses a page cache, clear it after saving.', 'liteforge-site-tools' ) }</p>
				{ status.editing.constant && <Notice status="info" isDismissible={ false }>{ __( 'Theme and plugin file editing is already turned off in wp-config.php or by your host.', 'liteforge-site-tools' ) }</Notice> }
				<Field name="scan_daily" schema={ props.scan_daily } value={ settings.scan_daily } onChange={ set( 'scan_daily' ) } />
				{ SECTIONS.map( ( [ title, keys ] ) => <fieldset className="lfst-field lfst-form" key={ title }><legend>{ title }</legend>{ keys.map( ( k ) => <Switch key={ k } name={ k } props={ props } settings={ settings } saved={ saved } set={ set } server={ status.server } /> ) }</fieldset> ) }
				<div className="lfst-security-actions">
					<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
					{ Object.values( status.server.features ).some( ( f ) => f.state ) && <Button variant="secondary" isBusy={ checking } disabled={ checking || saving } onClick={ check }>{ __( 'Check the server protections again', 'liteforge-site-tools' ) }</Button> }
					{ status.server.checked > 0 && Object.values( status.server.features ).some( ( f ) => f.state ) && <span>{ sprintf( /* translators: %s: date and time. */ __( 'Last checked: %s', 'liteforge-site-tools' ), when( status.server.checked ) ) }</span> }
				</div>
			</form>
		</div>
	);
}

registerPanel( 'security', Panel );
