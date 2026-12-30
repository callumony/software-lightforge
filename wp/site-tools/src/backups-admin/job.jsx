import { useState } from '@wordpress/element';
import { Button, Notice, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/** Asks for the password of a protected backup. */
export function PasswordForm( { label, onSubmit, busy } ) {
	const [ value, setValue ] = useState( '' );
	return (
		<form className="lfst-backups-row" onSubmit={ ( e ) => { e.preventDefault(); onSubmit( value ); } }>
			<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="password" autoComplete="off" label={ label } value={ value } onChange={ setValue } />
			<Button __next40pxDefaultSize variant="primary" type="submit" disabled={ ! value || busy } isBusy={ busy }>{ __( 'Continue', 'liteforge-site-tools' ) }</Button>
		</form>
	);
}

const TITLES = {
	backup: __( 'Making a backup', 'liteforge-site-tools' ),
	verify: __( 'Checking a backup', 'liteforge-site-tools' ),
	import: __( 'Checking the uploaded backup', 'liteforge-site-tools' ),
	restore: __( 'Restoring a backup', 'liteforge-site-tools' ),
	send: __( 'Sending a backup', 'liteforge-site-tools' ),
};

/** Progress of the current job, or its result. */
export function JobStatus( { control, onCancel, cancelling } ) {
	const { job, problem, running, needsWindow } = control;
	if ( ! job ) return null;
	if ( ! running ) {
		return (
			<Notice status={ { done: job.notes.length ? 'warning' : 'success', failed: 'error', cancelled: 'info' }[ job.state ] } onRemove={ control.dismiss }>
				<p>{ job.message }</p>
				{ job.notes.length > 0 && <ul>{ job.notes.map( ( n ) => <li key={ n }>{ n }</li> ) }</ul> }
			</Notice>
		);
	}
	const asks = job.password && ( job.waiting || ! control.hasPassword() );
	return (
		<section className="lfst-backups-job" aria-label={ TITLES[ job.kind ] }>
			<h3>{ TITLES[ job.kind ] }</h3>
			<progress max="100" value={ job.percent } aria-label={ TITLES[ job.kind ] } />
			<p role="status">{ `${ job.percent }% – ${ job.label }` }</p>
			{ problem && <Notice status="warning" isDismissible={ false }>{ problem }</Notice> }
			{ asks && <PasswordForm label={ __( 'Password of this backup', 'liteforge-site-tools' ) } onSubmit={ ( value ) => control.follow( { ...job, waiting: false }, value ) } /> }
			{ needsWindow
				? <p>{ __( 'Keep this window open until it has finished.', 'liteforge-site-tools' ) }</p>
				: <p>{ __( 'You can leave this screen. The work then continues in the background, only slower.', 'liteforge-site-tools' ) }</p> }
			{ job.can_cancel && <Button variant="secondary" onClick={ onCancel } isBusy={ cancelling } disabled={ cancelling }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button> }
		</section>
	);
}
