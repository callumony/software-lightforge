/* @jsxRuntime classic */
import { TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Dictionary } from './dictionary.jsx';
import { Scan } from './scan.jsx';
import { Settings } from './settings.jsx';
import './index.css';

/** Settings screen of the spelling and grammar check. */
function Panel( props ) {
	const tabs = [
		{ name: 'settings', title: __( 'Settings', 'liteforge-site-tools' ) },
		{ name: 'dictionary', title: __( 'Site dictionary', 'liteforge-site-tools' ) },
		{ name: 'scan', title: __( 'Check published content', 'liteforge-site-tools' ) },
	];
	return (
		<TabPanel className="lfst-proofread" tabs={ tabs }>
			{ ( tab ) => (
				<div className="lfst-proofread-tab">
					{ tab.name === 'settings' && <Settings { ...props } /> }
					{ tab.name === 'dictionary' && <Dictionary /> }
					{ tab.name === 'scan' && <Scan /> }
				</div>
			) }
		</TabPanel>
	);
}

window.lfst.registerPanel( 'proofread', Panel );
