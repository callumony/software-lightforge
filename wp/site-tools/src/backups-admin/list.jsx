import { useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { bytes, when } from './api.js';

const KINDS = {
	manual: __( 'Made by hand', 'liteforge-site-tools' ),
	scheduled: __( 'Automatic', 'liteforge-site-tools' ),
	safety: __( 'Safety backup before a restore', 'liteforge-site-tools' ),
	uploaded: __( 'Uploaded', 'liteforge-site-tools' ),
};
const STATES = {
	verified: __( 'Verified', 'liteforge-site-tools' ),
	unverified: __( 'Incomplete', 'liteforge-site-tools' ),
	failed: __( 'Incomplete', 'liteforge-site-tools' ),
	damaged: __( 'Damaged', 'liteforge-site-tools' ),
};
const SHORT = {
	database: __( 'Database', 'liteforge-site-tools' ),
	uploads: __( 'Uploads', 'liteforge-site-tools' ),
	themes: __( 'Themes', 'liteforge-site-tools' ),
	plugins: __( 'Plugins', 'liteforge-site-tools' ),
	other: __( 'Other files', 'liteforge-site-tools' ),
	library: __( 'Private library', 'liteforge-site-tools' ),
	config: __( 'Configuration', 'liteforge-site-tools' ),
};

/** Asks before a backup is deleted, more firmly when it is the last one that works. */
export function DeleteDialog( { backup, isLast, onClose, onDelete } ) {
	const [ sure, setSure ] = useState( false );
	const [ copies, setCopies ] = useState( false );
	const hasCopies = backup.offsite.some( ( c ) => c.state === 'sent' );
	return (
		<Modal title={ __( 'Delete this backup?', 'liteforge-site-tools' ) } onRequestClose={ onClose } size="medium">
			<p>{ /* translators: 1: date, 2: size. */ sprintf( __( 'The backup of %1$s (%2$s) is deleted permanently. It does not go to the trash, because it would keep using the same space there.', 'liteforge-site-tools' ), when( backup.created ), bytes( backup.bytes ) ) }</p>
			{ hasCopies && <CheckboxControl __nextHasNoMarginBottom label={ __( 'Also delete the off-site copy', 'liteforge-site-tools' ) } checked={ copies } onChange={ setCopies } /> }
			{ isLast && <CheckboxControl __nextHasNoMarginBottom label={ __( 'This is the newest backup that works. Delete it anyway.', 'liteforge-site-tools' ) } checked={ sure } onChange={ setSure } /> }
			<div className="lfst-backups-buttons">
				<Button variant="tertiary" onClick={ onClose }>{ __( 'Keep it', 'liteforge-site-tools' ) }</Button>
				<Button variant="primary" isDestructive disabled={ isLast && ! sure } onClick={ () => onDelete( { id: backup.id, last: isLast, copies } ) }>{ __( 'Delete permanently', 'liteforge-site-tools' ) }</Button>
			</div>
		</Modal>
	);
}

/** Download links. A backup in several files needs all of them. */
function Downloads( { backup, url } ) {
	/** Address of one file. */
	const link = ( n ) => `${ url }&id=${ backup.id }&file=${ n }`;
	if ( backup.volumes.length === 1 ) {
		return <a href={ link( 1 ) }>{ __( 'Download', 'liteforge-site-tools' ) }</a>;
	}
	return (
		<details>
			<summary>{ /* translators: %d: number of files. */ sprintf( _n( 'Download %d file', 'Download %d files', backup.volumes.length, 'liteforge-site-tools' ), backup.volumes.length ) }</summary>
			<p>{ __( 'You need all of them to restore.', 'liteforge-site-tools' ) }</p>
			<ol>{ backup.volumes.map( ( size, i ) => <li key={ i }><a href={ link( i + 1 ) }>{ /* translators: 1: number of the file, 2: size. */ sprintf( __( 'File %1$d (%2$s)', 'liteforge-site-tools' ), i + 1, bytes( size ) ) }</a></li> ) }</ol>
		</details>
	);
}

/** Everything about one backup that is not a button. */
function Details( { backup } ) {
	return (
		<>
			{ backup.parts.map( ( p ) => SHORT[ p ] ).join( ', ' ) }
			{ backup.partial && <p className="description">{ __( 'Holds only the uploads and other files that the restore replaced.', 'liteforge-site-tools' ) }</p> }
			{ backup.encrypted && <p className="description">{ __( 'Protected with a password', 'liteforge-site-tools' ) }</p> }
			{ backup.kind === 'uploaded' && backup.site && <p className="description">{ /* translators: %s: web address. */ sprintf( __( 'From %s', 'liteforge-site-tools' ), backup.site ) }</p> }
			{ backup.offsite.map( ( c ) => <p key={ c.title } className="description">{ c.state === 'sent' ? /* translators: %s: name of the storage. */ sprintf( __( 'Copy sent: %s', 'liteforge-site-tools' ), c.title ) : /* translators: 1: name of the storage, 2: reason. */ sprintf( __( 'Copy failed: %1$s. %2$s', 'liteforge-site-tools' ), c.title, c.message ) }</p> ) }
			{ backup.message && <p className="description">{ backup.message }</p> }
			{ backup.notes.length > 0 && <details><summary>{ /* translators: %d: number of remarks. */ sprintf( _n( '%d remark', '%d remarks', backup.notes.length, 'liteforge-site-tools' ), backup.notes.length ) }</summary><ul>{ backup.notes.map( ( n ) => <li key={ n }>{ n }</li> ) }</ul></details> }
		</>
	);
}

/** Table of backups. */
export function List( { data, locked, onRestore, onVerify, onSend, onDelete } ) {
	if ( ! data.backups.length ) return <p>{ __( 'There are no backups yet.', 'liteforge-site-tools' ) }</p>;
	return (
		<div className="lfst-backups-scroll">
			<table className="widefat striped">
				<thead>
					<tr>
						<th scope="col">{ __( 'Date', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'State', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'Contents', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'Size', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'Actions', 'liteforge-site-tools' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ data.backups.map( ( b ) => {
						const good = b.status === 'verified';
						/** Accessible name of a button in this row. */
						const named = ( text ) => `${ text }: ${ when( b.created ) }`;
						return (
							<tr key={ b.id } data-backup={ b.id }>
								<th scope="row">{ when( b.created ) }<p className="description">{ KINDS[ b.kind ] }</p></th>
								<td><span className={ `lfst-backups-state is-${ b.status }` }>{ STATES[ b.status ] }</span></td>
								<td><Details backup={ b } /></td>
								<td>{ b.bytes ? bytes( b.bytes ) : '–' }</td>
								<td className="lfst-backups-actions">
									{ good && data.can_restore && <Button variant="secondary" size="small" disabled={ locked } aria-label={ named( __( 'Restore', 'liteforge-site-tools' ) ) } onClick={ () => onRestore( b ) }>{ __( 'Restore…', 'liteforge-site-tools' ) }</Button> }
									{ good && <Downloads backup={ b } url={ data.download } /> }
									{ b.volumes.length > 0 && <Button variant="link" disabled={ locked } aria-label={ named( __( 'Check again', 'liteforge-site-tools' ) ) } onClick={ () => onVerify( b ) }>{ __( 'Check again', 'liteforge-site-tools' ) }</Button> }
									{ good && data.offsite && ! b.offsite.some( ( c ) => c.state === 'sent' ) && <Button variant="link" disabled={ locked } aria-label={ named( __( 'Send off-site copy', 'liteforge-site-tools' ) ) } onClick={ () => onSend( b ) }>{ __( 'Send off-site copy', 'liteforge-site-tools' ) }</Button> }
									<Button variant="link" isDestructive disabled={ locked } aria-label={ named( __( 'Delete', 'liteforge-site-tools' ) ) } onClick={ () => onDelete( b ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
		</div>
	);
}
