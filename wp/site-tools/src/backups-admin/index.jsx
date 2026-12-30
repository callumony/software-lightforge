import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice, Spinner, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { bytes, load, post, upload, useJob, when } from './api.js';
import { DeleteDialog, List } from './list.jsx';
import { JobStatus } from './job.jsx';
import { PartsField } from './parts.jsx';
import { RestoreDialog } from './restore.jsx';
import { CopySettings, ScheduleSettings } from './settings.jsx';
import './index.css';

/** Starts a backup right away. */
function BackupNow( { data, defaults, locked, onStart } ) {
	const [ parts, setParts ] = useState( defaults );
	const [ password, setPassword ] = useState( '' );
	return (
		<form onSubmit={ ( e ) => { e.preventDefault(); onStart( parts, password ); } }>
			<PartsField legend={ __( 'What to back up', 'liteforge-site-tools' ) } parts={ data.parts } value={ parts } onChange={ setParts } disabled={ locked } />
			{ parts.includes( 'config' ) && <Notice status="warning" isDismissible={ false }>{ __( 'wp-config.php holds the database password and the secret keys of this site. Set a password below, and never share this backup.', 'liteforge-site-tools' ) }</Notice> }
			{ data.can_encrypt && (
				<details className="lfst-backups-more">
					<summary>{ __( 'Protect it with a password', 'liteforge-site-tools' ) }</summary>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="password" autoComplete="new-password" label={ __( 'Password (optional)', 'liteforge-site-tools' ) } help={ __( 'At least 10 characters. It is not stored anywhere: without it, nobody can restore this backup. File names stay readable. Keep this window open until the backup has finished.', 'liteforge-site-tools' ) } value={ password } disabled={ locked } onChange={ setPassword } />
				</details>
			) }
			<Button __next40pxDefaultSize variant="primary" type="submit" disabled={ locked || ! parts.length }>{ __( 'Back up now', 'liteforge-site-tools' ) }</Button>
		</form>
	);
}

/** Takes the files of a downloaded backup. */
function Upload( { locked, onDone, onError } ) {
	const [ percent, setPercent ] = useState( null );
	const input = useRef();

	/** Sends the chosen files. */
	const send = async ( e ) => {
		e.preventDefault();
		const files = [ ...input.current.files ];
		if ( ! files.length ) return;
		setPercent( 0 );
		try {
			const job = await upload( files, setPercent );
			input.current.value = '';
			onDone( job );
		} catch ( error ) {
			onError( error );
		}
		setPercent( null );
	};
	return (
		<form onSubmit={ send } className="lfst-backups-upload">
			<label htmlFor="lfst-backups-files">{ __( 'Files of one backup (.zip)', 'liteforge-site-tools' ) }</label>
			<input id="lfst-backups-files" ref={ input } type="file" accept=".zip,application/zip" multiple disabled={ locked || percent !== null } />
			<Button __next40pxDefaultSize variant="secondary" type="submit" disabled={ locked || percent !== null }>{ __( 'Upload and check', 'liteforge-site-tools' ) }</Button>
			<p role="status">{ percent !== null && /* translators: %d: percentage. */ sprintf( __( 'Uploading: %d%%', 'liteforge-site-tools' ), percent ) }</p>
			<p className="description">{ __( 'Use this to restore a backup that you downloaded, or to move a site here. Only backups made by this feature are accepted. Choose all files of the backup together. Nothing is changed until you restore it.', 'liteforge-site-tools' ) }</p>
		</form>
	);
}

/** Says where backups are and whether strangers can reach them. */
function StorageInfo( { storage, onCheck, busy } ) {
	const texts = {
		outside: __( 'The folder is outside the public part of the server, so it has no web address.', 'liteforge-site-tools' ),
		blocked: __( 'The folder is inside the website, but the server refuses to show its files. This was tested from the outside.', 'liteforge-site-tools' ),
		unknown: __( 'The folder is inside the website, and this site could not test whether strangers can open it. Its name is random, so nobody can guess the address. Ask your host whether files in it can be downloaded.', 'liteforge-site-tools' ),
	};
	return (
		<>
			{ storage.state === 'open'
				? (
					<Notice status="error" isDismissible={ false }>
						<p>{ __( 'Strangers can download your backups if they know the address. The address is random and hard to guess, but it should not work at all. Give one of these rules to your host, or add it to the server settings, then check again.', 'liteforge-site-tools' ) }</p>
						{ storage.rules && <><p>nginx</p><pre>{ storage.rules.nginx }</pre><p>Caddy</p><pre>{ storage.rules.caddy }</pre></> }
					</Notice>
				)
				: <p>{ texts[ storage.state ] }</p> }
			<p>
				{ storage.folder && <code>{ storage.folder }</code> }
				{ ' ' }
				{ storage.free !== null && /* translators: %s: size. */ sprintf( __( '%s free on this disk, as far as the server says. Your hosting plan can have a lower limit.', 'liteforge-site-tools' ), bytes( storage.free ) ) }
			</p>
			{ storage.state !== 'outside' && <Button variant="secondary" onClick={ onCheck } isBusy={ busy } disabled={ busy }>{ __( 'Check again', 'liteforge-site-tools' ) }</Button> }
		</>
	);
}

/** The Backups screen. */
function Panel( form ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const [ dialog, setDialog ] = useState( null );
	const [ info, setInfo ] = useState( '' );

	/** Reads the current state of everything. */
	const reload = async () => {
		try {
			const next = await load();
			setData( next );
			return next;
		} catch ( e ) {
			setError( e.message );
			return null;
		}
	};
	const control = useJob( reload );
	useEffect( () => { reload().then( ( next ) => next?.job && control.follow( next.job ) ); }, [] );
	// Saved settings can change the next date and where copies go.
	useEffect( () => { if ( data && ! form.saving ) reload(); }, [ form.saving ] );

	/** Runs one request, and shows its error. */
	const run = async ( name, action ) => {
		setError( '' );
		setInfo( '' );
		setBusy( name );
		try {
			await action();
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( '' );
	};
	if ( ! data ) return error ? <Notice status="error" isDismissible={ false }>{ error }</Notice> : <Spinner />;
	const locked = control.running || !! busy || !! data.problem;
	const last = data.backups.find( ( b ) => b.id === data.last );
	return (
		<div className="lfst-backups">
			{ data.problem && <Notice status="error" isDismissible={ false }>{ data.problem }</Notice> }
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			{ info && <Notice status="info" onRemove={ () => setInfo( '' ) }>{ info }</Notice> }
			{ data.network && <Notice status="info" isDismissible={ false }>{ __( 'This is a WordPress network. One backup holds the database and files of every site in it. Restoring here, and restoring a single site, are not supported.', 'liteforge-site-tools' ) }</Notice> }
			{ data.overdue && <Notice status="warning" isDismissible={ false }>{ __( 'The next automatic backup is late, so scheduled tasks are not running on this site. Ask your host to run WordPress cron, or make a backup here.', 'liteforge-site-tools' ) }</Notice> }
			{ data.unlocked && <Notice status="error" isDismissible={ false }>{ __( 'Automatic backups cannot run, because their password is missing. Enter it below.', 'liteforge-site-tools' ) }</Notice> }
			<JobStatus control={ control } cancelling={ busy === 'cancel' } onCancel={ () => run( 'cancel', async () => { const job = await post( '/cancel' ); control.setJob( job ); if ( job?.state !== 'running' ) reload(); } ) } />
			<p>{ last ? /* translators: %s: date and time. */ sprintf( __( 'Newest backup that works: %s.', 'liteforge-site-tools' ), when( last.created ) ) : __( 'This site has no backup that works yet.', 'liteforge-site-tools' ) }{ form.settings.schedule === 'off' && ` ${ __( 'Automatic backups are off.', 'liteforge-site-tools' ) }` }</p>
			<h2>{ __( 'Back up now', 'liteforge-site-tools' ) }</h2>
			<BackupNow data={ data } defaults={ form.settings.parts } locked={ locked } onStart={ ( parts, password ) => run( 'start', async () => control.follow( await post( '/start', { parts, password } ), password ) ) } />
			<h2>{ __( 'Backups', 'liteforge-site-tools' ) }</h2>
			<List data={ data } locked={ locked } onRestore={ ( backup ) => setDialog( { kind: 'restore', backup } ) } onDelete={ ( backup ) => setDialog( { kind: 'delete', backup } ) } onVerify={ ( b ) => run( 'verify', async () => control.follow( await post( '/verify', { id: b.id } ) ) ) } onSend={ ( b ) => run( 'send', async () => control.follow( await post( '/send', { id: b.id } ) ) ) } />
			<h2>{ __( 'Upload a backup', 'liteforge-site-tools' ) }</h2>
			<Upload locked={ locked } onDone={ ( job ) => control.follow( job ) } onError={ ( e ) => setError( e.message ) } />
			<h2>{ __( 'Automatic backups and limits', 'liteforge-site-tools' ) }</h2>
			<ScheduleSettings form={ form } data={ data } reload={ reload } />
			<h2>{ __( 'Off-site copies', 'liteforge-site-tools' ) }</h2>
			<CopySettings form={ form } data={ data } reload={ reload } />
			<h2>{ __( 'Where backups are stored', 'liteforge-site-tools' ) }</h2>
			<StorageInfo storage={ data.storage } busy={ busy === 'folder' } onCheck={ () => run( 'folder', async () => { await post( '/check-folder' ); await reload(); } ) } />
			{ dialog?.kind === 'restore' && <RestoreDialog backup={ dialog.backup } onClose={ () => setDialog( null ) } onStart={ ( job, password ) => { setDialog( null ); control.follow( job, password ); } } /> }
			{ dialog?.kind === 'delete' && <DeleteDialog backup={ dialog.backup } isLast={ dialog.backup.id === data.last } onClose={ () => setDialog( null ) } onDelete={ ( values ) => { setDialog( null ); run( 'delete', async () => { const r = await post( '/delete', values ); if ( r.left.length ) setInfo( /* translators: %s: name of a storage. */ sprintf( __( 'The backup is deleted here, but its copy could not be deleted: %s. Delete it at the service yourself.', 'liteforge-site-tools' ), r.left.join( ', ' ) ) ); await reload(); } ); } } /> }
		</div>
	);
}

window.lfst.registerPanel( 'backups', Panel );
