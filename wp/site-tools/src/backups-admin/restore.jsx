import { useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { post, when } from './api.js';
import { PartsField } from './parts.jsx';
import { PasswordForm } from './job.jsx';

/** Shows what a restore changes, lets the owner choose parts, and starts it. */
export function RestoreDialog( { backup, onClose, onStart } ) {
	const [ preview, setPreview ] = useState( null );
	const [ chosen, setChosen ] = useState( [] );
	const [ password, setPassword ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ sure, setSure ] = useState( false );

	/** Compares the backup with the site. */
	const look = async ( secret ) => {
		setBusy( true );
		setError( '' );
		try {
			const next = await post( '/preview', { id: backup.id, password: secret } );
			setPassword( secret );
			setPreview( next );
			setChosen( next.parts.filter( ( p ) => p.chosen ).map( ( p ) => p.id ) );
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( false );
	};
	useEffect( () => { if ( ! backup.encrypted ) look( '' ); }, [] );

	/** Starts the restore and hands it to the progress display. */
	const start = async () => {
		setBusy( true );
		setError( '' );
		try {
			onStart( await post( '/restore', { id: backup.id, parts: chosen, confirm: true } ), password );
		} catch ( e ) {
			setError( e.message );
			setBusy( false );
		}
	};
	return (
		<Modal title={ /* translators: %s: date. */ sprintf( __( 'Restore the backup of %s', 'liteforge-site-tools' ), when( backup.created ) ) } onRequestClose={ onClose } size="large">
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! preview && backup.encrypted && <PasswordForm label={ __( 'Password of this backup', 'liteforge-site-tools' ) } onSubmit={ look } busy={ busy } /> }
			{ ! preview && ! backup.encrypted && ! error && <p role="status"><Spinner />{ __( 'Comparing the backup with your site…', 'liteforge-site-tools' ) }</p> }
			{ preview && <>
				{ preview.warnings.map( ( w ) => <Notice key={ w } status="warning" isDismissible={ false }>{ w }</Notice> ) }
				<PartsField legend={ __( 'What to restore', 'liteforge-site-tools' ) } parts={ preview.parts } value={ chosen } onChange={ setChosen } disabled={ busy } />
				<p>{ __( 'The backup is checked first. Then visitors see a maintenance message while a safety backup is made and the files are exchanged. If anything goes wrong, everything is put back as it was.', 'liteforge-site-tools' ) }</p>
				<CheckboxControl __nextHasNoMarginBottom label={ __( 'I want to replace the parts chosen above with the versions in this backup.', 'liteforge-site-tools' ) } checked={ sure } onChange={ setSure } />
				<div className="lfst-backups-buttons">
					<Button variant="tertiary" onClick={ onClose }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button>
					<Button variant="primary" isDestructive disabled={ busy || ! sure || ! chosen.length } isBusy={ busy } onClick={ start }>{ __( 'Restore', 'liteforge-site-tools' ) }</Button>
				</div>
			</> }
		</Modal>
	);
}
