import { Button, CheckboxControl, Notice } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { bytes, JobProgress, useJob } from './job.jsx';
import './index.css';

const { supported, toolsUrl, job: storedJob, totals: storedTotals } = window.lfstMedia;

const TITLES = {
	optimize: __( 'Converting existing images', 'liteforge-site-tools' ),
	restore: __( 'Restoring originals', 'liteforge-site-tools' ),
	preview: __( 'Searching for old addresses', 'liteforge-site-tools' ),
	references: __( 'Replacing old addresses', 'liteforge-site-tools' ),
	unused: __( 'Looking for unused files', 'liteforge-site-tools' ),
};

function Library() {
	const [ totals, setTotals ] = useState( storedTotals );
	const [ redo, setRedo ] = useState( false );
	const control = useJob( storedJob, useCallback( ( next ) => setTotals( next ), [] ) );
	const { job, start, busy } = control;
	const idle = ! job || job.state === 'done';
	const saved = totals.before ? Math.round( ( 1 - totals.after / totals.before ) * 100 ) : 0;
	const confirmStart = ( text, kind ) => {
		if ( window.confirm( text ) ) { // eslint-disable-line no-alert
			start( kind );
		}
	};
	return (
		<div className="lfst-media-group">
			<h2>{ __( 'Images already in the library', 'liteforge-site-tools' ) }</h2>
			<ul className="lfst-media-totals">
				<li><strong>{ totals.convertible }</strong> { __( 'JPEG and PNG images not checked yet', 'liteforge-site-tools' ) }</li>
				<li><strong>{ totals.optimized }</strong> { __( 'converted', 'liteforge-site-tools' ) }</li>
				<li><strong>{ totals.other }</strong> { __( 'checked and left as JPEG or PNG', 'liteforge-site-tools' ) }</li>
			</ul>
			{ totals.optimized > 0 && (
				<p>{ /* translators: 1: size before, 2: size after, 3: percentage. */ sprintf( __( 'Measured file sizes of all converted images: %1$s before, %2$s now (%3$d%% less to download).', 'liteforge-site-tools' ), bytes( totals.before ), bytes( totals.after ), saved ) }</p>
			) }
			<p>{ __( 'Old files stay on the server, so pages that link to them keep working. This uses more disk space, not less, and it allows you to restore every image.', 'liteforge-site-tools' ) }</p>
			<JobProgress control={ control } title={ job ? TITLES[ job.kind ] : '' } />
			{ idle && (
				<>
					<CheckboxControl __nextHasNoMarginBottom label={ __( 'Include images that were left as they are, failed or were restored', 'liteforge-site-tools' ) } checked={ redo } onChange={ setRedo } />
					<div className="lfst-media-buttons">
						<Button __next40pxDefaultSize variant="primary" disabled={ busy || ! supported || ! ( totals.convertible || redo ) } onClick={ () => start( 'optimize', redo ) }>{ __( 'Convert existing images', 'liteforge-site-tools' ) }</Button>
						<Button __next40pxDefaultSize variant="secondary" disabled={ busy || ! totals.optimized } onClick={ () => confirmStart( __( 'Go back to the original JPEG and PNG files for every converted image?', 'liteforge-site-tools' ), 'restore' ) }>{ __( 'Restore all originals', 'liteforge-site-tools' ) }</Button>
					</div>
					<h3>{ __( 'Old addresses in your pages', 'liteforge-site-tools' ) }</h3>
					<p>{ __( 'Pages written before the conversion still show the old JPEG and PNG files. You can point them at the WebP files, or back again after restoring. The search changes nothing and shows what would change. Make a database backup before you replace anything.', 'liteforge-site-tools' ) }</p>
					<div className="lfst-media-buttons">
						<Button __next40pxDefaultSize variant="secondary" disabled={ busy } onClick={ () => start( 'preview' ) }>{ __( 'Search for old addresses', 'liteforge-site-tools' ) }</Button>
						{ job?.kind === 'preview' && job.changed > 0 && (
							<Button __next40pxDefaultSize variant="primary" disabled={ busy } onClick={ () => confirmStart( __( 'Replace the addresses listed above in your pages, fields and settings?', 'liteforge-site-tools' ), 'references' ) }>
								{ /* translators: %d: number of addresses. */ sprintf( __( 'Replace %d addresses', 'liteforge-site-tools' ), job.changed ) }
							</Button>
						) }
					</div>
					{ job?.kind === 'preview' && job.changed === 0 && <p>{ __( 'No old addresses found.', 'liteforge-site-tools' ) }</p> }
				</>
			) }
		</div>
	);
}

function MediaPanel( props ) {
	const { SettingsForm } = window.lfst;
	return (
		<>
			{ ! supported && <Notice status="warning" isDismissible={ false }>{ __( 'This server cannot create WebP images, so images are kept as they are. Ask your host to enable WebP in the PHP GD or Imagick extension. Folders and alt text work without it.', 'liteforge-site-tools' ) }</Notice> }
			<SettingsForm { ...props } />
			<p>{ __( 'An automatic alt text is only a starting point, because it cannot describe what the picture shows. Images that are pure decoration should have an empty alt text.', 'liteforge-site-tools' ) } <a href={ toolsUrl }>{ __( 'Review alt text, unused files and where files are used', 'liteforge-site-tools' ) }</a></p>
			<Library />
		</>
	);
}

window.lfst.registerPanel( 'media', MediaPanel );
