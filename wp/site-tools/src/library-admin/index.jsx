import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const { SettingsForm } = window.lfst;

/** Settings of the library, with the way to the library itself. */
function Panel( props ) {
	return (
		<>
			<p><Button __next40pxDefaultSize variant="primary" href="admin.php?page=lfst-library">{ __( 'Open the library', 'liteforge-site-tools' ) }</Button></p>
			<p>{ __( 'The Backups feature includes these files. They can be restored only on this site, while the folder of the library is in place.', 'liteforge-site-tools' ) }</p>
			<h2>{ __( 'Limits', 'liteforge-site-tools' ) }</h2>
			<SettingsForm { ...props } />
		</>
	);
}

window.lfst.registerPanel( 'library', Panel );
