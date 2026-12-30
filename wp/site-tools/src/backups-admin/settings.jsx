import { useState } from '@wordpress/element';
import { Button, Notice, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { post, when } from './api.js';

/** Field that saves a password or key on its own. What is saved is never shown again. */
function SecretField( { name, label, help, state, constant, onSaved } ) {
	const [ value, setValue ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ message, setMessage ] = useState( null );

	/** Saves the text, or removes the saved one when it is empty. */
	const save = async ( text ) => {
		setBusy( true );
		try {
			await post( '/secret', { name, value: text } );
			setValue( '' );
			setMessage( { status: 'success', text: text ? __( 'Saved.', 'liteforge-site-tools' ) : __( 'Removed.', 'liteforge-site-tools' ) } );
			onSaved();
		} catch ( e ) {
			setMessage( { status: 'error', text: e.message } );
		}
		setBusy( false );
	};
	const states = {
		saved: __( 'One is saved. Enter a new one to replace it.', 'liteforge-site-tools' ),
		locked: __( 'The saved one can no longer be read, because the security keys in wp-config.php changed. Enter it again.', 'liteforge-site-tools' ),
		/* translators: %s: name of a constant. */
		constant: sprintf( __( 'Set by %s in wp-config.php.', 'liteforge-site-tools' ), constant ),
	};
	return (
		<div className="lfst-backups-secret">
			<div className="lfst-backups-row">
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="password" autoComplete="new-password" label={ label } help={ [ states[ state ], help ].filter( Boolean ).join( ' ' ) } value={ value } disabled={ state === 'constant' } onChange={ setValue } />
				<Button __next40pxDefaultSize variant="secondary" disabled={ ! value || busy } isBusy={ busy } onClick={ () => save( value ) }>{ __( 'Save', 'liteforge-site-tools' ) }</Button>
				{ [ 'saved', 'locked' ].includes( state ) && <Button __next40pxDefaultSize variant="tertiary" isDestructive disabled={ busy } onClick={ () => save( '' ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button> }
			</div>
			{ message && <Notice status={ message.status } onRemove={ () => setMessage( null ) }>{ message.text }</Notice> }
		</div>
	);
}

/** Schedule, limits and what is included. */
export function ScheduleSettings( { form, data, reload } ) {
	const { SettingsForm } = window.lfst;
	const { settings } = form;
	const only = [ 'schedule', ...( settings.schedule === 'weekly' ? [ 'weekday' ] : [] ), ...( settings.schedule === 'monthly' ? [ 'monthday' ] : [] ), ...( settings.schedule === 'off' ? [] : [ 'time' ] ), 'parts', 'encrypt', 'keep', 'max_days', 'notify', ...( settings.notify === 'never' ? [] : [ 'email' ] ), 'exclude', 'include_trash', 'all_tables', 'volume_mb' ];
	return (
		<>
			{ data.next > 0 && ! data.overdue && <p>{ /* translators: %s: date and time. */ sprintf( __( 'Next automatic backup: %s', 'liteforge-site-tools' ), when( data.next ) ) }</p> }
			{ settings.parts.includes( 'config' ) && <Notice status="warning" isDismissible={ false }>{ __( 'wp-config.php holds the database password and the secret keys of this site. Anybody who gets a backup with it can take over the site. Leave it out, or protect the backups with a password.', 'liteforge-site-tools' ) }</Notice> }
			<SettingsForm { ...form } only={ only } />
			{ settings.encrypt && <SecretField name="password" label={ __( 'Password for automatic backups', 'liteforge-site-tools' ) } help={ __( 'At least 10 characters. Keep a copy somewhere else.', 'liteforge-site-tools' ) } state={ data.secrets.password } constant="LFST_KEY_BACKUPS_PASSWORD" onSaved={ reload } /> }
		</>
	);
}

/** Off-site storage. */
export function CopySettings( { form, data, reload } ) {
	const { SettingsForm } = window.lfst;
	const [ result, setResult ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	/** Writes and deletes a small file at the service. */
	const test = async () => {
		setBusy( true );
		try {
			setResult( { status: 'success', text: ( await post( '/test-copy' ) ).message } );
		} catch ( e ) {
			setResult( { status: 'error', text: e.message } );
		}
		setBusy( false );
	};
	return (
		<>
			<p>{ __( 'A backup on the same server is lost together with the server. Keep a copy somewhere else: download one now and then, or send every backup to a storage service.', 'liteforge-site-tools' ) }</p>
			<SettingsForm { ...form } only={ [ 's3_enabled', ...( form.settings.s3_enabled ? [ 's3_endpoint', 's3_region', 's3_bucket', 's3_folder', 's3_key', 'remote_clean' ] : [] ) ] } />
			{ form.settings.s3_enabled && <>
				<SecretField name="s3" label={ __( 'Secret access key', 'liteforge-site-tools' ) } help={ __( 'It is stored encrypted.', 'liteforge-site-tools' ) } state={ data.secrets.s3 } constant="LFST_KEY_BACKUPS_S3_SECRET" onSaved={ reload } />
				<Button variant="secondary" onClick={ test } isBusy={ busy } disabled={ busy }>{ __( 'Test the saved settings', 'liteforge-site-tools' ) }</Button>
				{ result && <Notice status={ result.status } onRemove={ () => setResult( null ) }>{ result.text }</Notice> }
			</> }
		</>
	);
}
