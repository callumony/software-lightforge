/* @jsxRuntime classic */
import { TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Check } from './check.jsx';
import { Manual } from './manual.jsx';
import { Statement } from './statement.jsx';
import './index.css';

const { registerPanel, SettingsForm } = window.lfst;

/** Settings screen of the accessibility feature. */
function Panel( props ) {
	const tabs = [
		{ name: 'check', title: __( 'Check pages', 'liteforge-site-tools' ) },
		{ name: 'manual', title: __( 'Check by hand', 'liteforge-site-tools' ) },
		{ name: 'statement', title: __( 'Statement', 'liteforge-site-tools' ) },
		{ name: 'fixes', title: __( 'Fixes and display tools', 'liteforge-site-tools' ) },
	];
	return (
		<TabPanel className="lfst-a11y" tabs={ tabs }>
			{ ( tab ) => (
				<div className="lfst-a11y-tab">
					{ tab.name === 'check' && <Check /> }
					{ tab.name === 'manual' && <Manual /> }
					{ tab.name === 'statement' && <Statement /> }
					{ tab.name === 'fixes' && (
						<>
							<p>{ __( 'These change every page for visitors. They help a little and are safe to switch off again, but they do not repair the problems that the checks find.', 'liteforge-site-tools' ) }</p>
							<SettingsForm { ...props } />
						</>
					) }
				</div>
			) }
		</TabPanel>
	);
}

registerPanel( 'accessibility', Panel );
