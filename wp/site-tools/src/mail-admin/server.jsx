import { useState } from '@wordpress/element';
import { Button, ExternalLink, Notice, SelectControl, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { call, saveSettings } from './api.js';

const { Field } = window.lfst;
const control = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const OWN = 'own';

/** Finds the provider that a host belongs to. The server knows more patterns, so its answer is used for a saved host. */
function providerOf( host, saved, status ) {
	const known = status.providers.find( ( p ) => p.hosts.some( ( h ) => h.value === host ) );
	if ( known ) return known;
	return host && host === saved ? status.providers.find( ( p ) => p.id === status.provider ) : undefined;
}

/** Fills in host, port and encryption, and explains what the provider needs. */
function Preset( { provider, settings, setSettings, status } ) {
	const choose = ( id ) => {
		const next = status.providers.find( ( p ) => p.id === id );
		setSettings( next ? { ...settings, host: next.hosts[ 0 ].value, port: next.port, encryption: next.encryption, auth: true } : { ...settings, host: '' } );
	};
	const listed = provider?.hosts.some( ( h ) => h.value === settings.host );
	return (
		<>
			<SelectControl { ...control } label={ __( 'Mail provider', 'liteforge-site-tools' ) } help={ __( 'Fills in the server, port and encryption. Choose “Another mail server” for your web host’s mail or your own server.', 'liteforge-site-tools' ) } value={ provider?.id || OWN } options={ [ { value: OWN, label: __( 'Another mail server', 'liteforge-site-tools' ) }, ...status.providers.map( ( p ) => ( { value: p.id, label: p.name } ) ) ] } onChange={ choose } />
			{ listed && provider.hosts.length > 1 && <SelectControl { ...control } label={ __( 'Region or kind of account', 'liteforge-site-tools' ) } value={ settings.host } options={ provider.hosts } onChange={ ( host ) => setSettings( { ...settings, host } ) } /> }
			{ provider && (
				<Notice className="lfst-mail-provider" status={ provider.level } isDismissible={ false }>
					{ provider.note && <p>{ provider.note }</p> }
					<p><strong>{ __( 'User name:', 'liteforge-site-tools' ) }</strong> { provider.username }</p>
					<p><strong>{ __( 'Password:', 'liteforge-site-tools' ) }</strong> { provider.password }</p>
					<p><ExternalLink href={ provider.url }>{ sprintf( /* translators: %s: name of a mail provider. */ __( 'Instructions from %s', 'liteforge-site-tools' ), provider.name ) }</ExternalLink></p>
				</Notice>
			) }
		</>
	);
}

/** Password field. The saved password is never sent to the browser. */
function PasswordField( { value, onChange, password, sameHost, onDelete } ) {
	const [ editing, setEditing ] = useState( false );
	const { state, constant, storage } = password;
	if ( state === 'constant' ) return <p>{ sprintf( /* translators: %s: constant name. */ __( 'The password is set by %s in wp-config.php. It is used for whichever server is entered here.', 'liteforge-site-tools' ), constant ) }</p>;
	if ( ! storage ) return <Notice status="warning" isDismissible={ false }>{ sprintf( /* translators: 1: constant name, 2: line of code. */ __( 'Passwords cannot be saved here, because the encrypted storage is missing. Add this line to wp-config.php: %s', 'liteforge-site-tools' ), `define( '${ constant }', '…' );` ) }</Notice>;
	if ( state === 'saved' && sameHost && ! editing && ! value ) {
		return (
			<div className="lfst-mail-actions">
				<span>{ __( 'A password is saved.', 'liteforge-site-tools' ) }</span>
				<Button variant="secondary" onClick={ () => setEditing( true ) }>{ __( 'Replace password', 'liteforge-site-tools' ) }</Button>
				<Button variant="tertiary" isDestructive onClick={ onDelete }>{ __( 'Delete password', 'liteforge-site-tools' ) }</Button>
			</div>
		);
	}
	const stale = state === 'other_host' || ( state === 'saved' && ! sameHost );
	return (
		<>
			{ stale && <Notice status="warning" isDismissible={ false }>{ __( 'The saved password belongs to another mail server and is never sent to a new one. Enter the password for this server.', 'liteforge-site-tools' ) }</Notice> }
			{ state === 'locked' && <Notice status="error" isDismissible={ false }>{ __( 'The saved password can no longer be read, because the security keys in wp-config.php have changed. Enter it again.', 'liteforge-site-tools' ) }</Notice> }
			<TextControl { ...control } type="password" autoComplete="new-password" spellCheck={ false } label={ __( 'Password', 'liteforge-site-tools' ) } help={ sprintf( /* translators: %s: constant name. */ __( 'Stored encrypted and never shown again. You can also set %s in wp-config.php instead.', 'liteforge-site-tools' ), constant ) } value={ value } onChange={ onChange } />
		</>
	);
}

/** Settings of the mail server and the sender. */
export function Server( { module, settings, setSettings, status, setStatus, reload } ) {
	const [ password, setPassword ] = useState( '' );
	const [ saved, setSaved ] = useState( settings );
	const [ busy, setBusy ] = useState( false );
	const [ message, setMessage ] = useState( null );
	const props = module.schema.properties;
	const field = ( name ) => <Field name={ name } schema={ props[ name ] } value={ settings[ name ] } onChange={ ( v ) => setSettings( { ...settings, [ name ]: v } ) } />;
	const host = settings.host.trim().toLowerCase();
	const provider = providerOf( host, saved.host, status );
	const ports = status.ports.includes( settings.port ) ? status.ports : [ settings.port, ...status.ports ];
	const starts = [ 465, 2465 ].includes( settings.port );
	const attempt = async ( action, done ) => {
		setBusy( true );
		setMessage( null );
		try {
			await action();
			setMessage( { status: 'success', text: done } );
		} catch ( e ) {
			setMessage( { status: 'error', text: e.message } );
		}
		setBusy( false );
	};
	const submit = ( e ) => {
		e.preventDefault();
		attempt( async () => {
			if ( password ) {
				// Saved first, because the server cannot be turned on without it.
				await call( 'password', 'POST', { value: password, host } );
				setPassword( '' );
			}
			const next = await saveSettings( settings );
			setSettings( next );
			setSaved( next );
			await reload();
		}, settings.smtp ? __( 'Saved. Send a test message now, under Test.', 'liteforge-site-tools' ) : __( 'Saved. The mail server is not used yet. Test it, then turn it on here.', 'liteforge-site-tools' ) );
	};
	const remove = () => {
		const text = saved.smtp && saved.auth
			? __( 'Delete the password? The site cannot send email until you enter a new one.', 'liteforge-site-tools' )
			: __( 'Delete the password? You cannot undo this.', 'liteforge-site-tools' );
		// eslint-disable-next-line no-alert
		if ( window.confirm( text ) ) attempt( async () => setStatus( await call( 'password', 'DELETE' ) ), __( 'Password deleted.', 'liteforge-site-tools' ) );
	};
	return (
		<form className="lfst-form" onSubmit={ submit }>
			<fieldset className="lfst-field lfst-form">
				<legend>{ __( 'Mail server', 'liteforge-site-tools' ) }</legend>
				{ field( 'smtp' ) }
				<Preset provider={ provider } settings={ settings } setSettings={ setSettings } status={ status } />
				{ field( 'host' ) }
				<SelectControl { ...control } label={ props.encryption.title } value={ settings.encryption } options={ props.encryption.enum.map( ( v, i ) => ( { value: v, label: props.encryption.enumNames[ i ] } ) ) } onChange={ ( encryption ) => setSettings( { ...settings, encryption } ) } />
				{ settings.encryption === 'none' && <Notice status="warning" isDismissible={ false }>{ __( 'Without encryption, anyone on the way to the mail server can read the password and every message, including password reset links. Use it only for a mail server on the same computer or inside your own network.', 'liteforge-site-tools' ) }</Notice> }
				<SelectControl { ...control } label={ props.port.title } value={ String( settings.port ) } options={ ports.map( ( p ) => ( { value: String( p ), label: String( p ) } ) ) } onChange={ ( port ) => setSettings( { ...settings, port: Number( port ) } ) } />
				{ starts !== ( settings.encryption === 'ssl' ) && settings.encryption !== 'none' && <Notice status="info" isDismissible={ false }>{ __( 'This is an unusual pair. Port 465 normally goes with SSL, and the other ports with TLS.', 'liteforge-site-tools' ) }</Notice> }
				{ field( 'auth' ) }
				{ settings.auth && field( 'username' ) }
				{ settings.auth && <PasswordField key={ `${ status.password.state } ${ host }` } value={ password } onChange={ setPassword } password={ status.password } sameHost={ host === saved.host } onDelete={ remove } /> }
			</fieldset>
			<fieldset className="lfst-field lfst-form">
				<legend>{ __( 'Sender', 'liteforge-site-tools' ) }</legend>
				<p>{ __( 'These apply even when the mail server above is off.', 'liteforge-site-tools' ) }</p>
				{ field( 'from_name' ) }
				{ field( 'from_email' ) }
				{ field( 'force_from' ) }
				{ field( 'reply_to' ) }
			</fieldset>
			<fieldset className="lfst-field lfst-form">
				<legend>{ __( 'Other mail plugins', 'liteforge-site-tools' ) }</legend>
				{ field( 'others' ) }
			</fieldset>
			<div role="status">{ message && <Notice status={ message.status } onRemove={ () => setMessage( null ) }>{ message.text }</Notice> }</div>
			<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
		</form>
	);
}
