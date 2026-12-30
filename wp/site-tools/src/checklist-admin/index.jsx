/* @jsxRuntime classic */
import { TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Checks } from './checks.jsx';
import { Log } from './log.jsx';
import { Scan } from './scan.jsx';
import './index.css';

const { registerPanel, SettingsForm } = window.lfst;

/** Settings that are not part of the list of checks. */
const GENERAL = [ 'on_publish', 'on_schedule', 'on_update', 'hold', 'reason_required', 'log_days' ];

/** Settings screen of the publishing checks. */
function Panel( props ) {
	const tabs = [
		{ name: 'checks', title: __( 'Checks', 'liteforge-site-tools' ) },
		{ name: 'when', title: __( 'When and where', 'liteforge-site-tools' ) },
		{ name: 'log', title: __( 'Audit log', 'liteforge-site-tools' ) },
		{ name: 'scan', title: __( 'Check published content', 'liteforge-site-tools' ) },
	];
	return (
		<TabPanel className="lfst-checks" tabs={ tabs }>
			{ ( tab ) => (
				<div className="lfst-checks-tab">
					{ tab.name === 'checks' && <Checks { ...props } /> }
					{ tab.name === 'when' && <SettingsForm { ...props } only={ GENERAL } /> }
					{ tab.name === 'log' && <Log /> }
					{ tab.name === 'scan' && <Scan /> }
				</div>
			) }
		</TabPanel>
	);
}

registerPanel( 'checklist', Panel );
