import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/** Explains the feature and opens the site with inspecting switched on. There are no settings. */
function Panel() {
	return (
		<>
			<p>{ __( 'Open the site and choose “Inspect” in the bar at the top. Then click any part of the page. A panel shows where it is stored, links to the right editor, and says which plugin, theme and styles are behind it.', 'liteforge-site-tools' ) }</p>
			<p>{ __( 'Only you see this, and only until you switch it off or sign out. Visitors get the normal page. While it is on, links on the page do nothing, and pages you open are not cached.', 'liteforge-site-tools' ) }</p>
			<Button variant="primary" href={ window.lfstInspectorAdmin?.start }>{ __( 'Open the site and inspect', 'liteforge-site-tools' ) }</Button>
		</>
	);
}

window.lfst.registerPanel( 'inspector', Panel );
