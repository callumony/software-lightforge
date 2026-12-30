import { __, sprintf } from '@wordpress/i18n';

/** Explains who prints a tag for the chosen setting. */
export function ownerHelp( { provider }, mode ) {
	if ( provider && mode === 'site-tools' ) {
		/* translators: %s: plugin name. */
		return sprintf( __( '%s is also active. Its tag is removed from your pages and replaced using the settings on this screen. Turn this feature off in the other plugin if you can.', 'liteforge-site-tools' ), provider );
	}
	if ( provider && mode === 'auto' ) {
		/* translators: %s: plugin name. */
		return sprintf( __( '%s is active and controls this, so the settings on this screen are not used for it.', 'liteforge-site-tools' ), provider );
	}
	if ( mode === 'off' ) return __( 'The settings on this screen are not used for this. WordPress may still print its own version.', 'liteforge-site-tools' );
	return __( 'Uses the settings on this screen.', 'liteforge-site-tools' );
}
