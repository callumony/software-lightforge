/* @jsxRuntime classic */
import { useState } from '@wordpress/element';
import { TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { EMPTY } from './rule-form.jsx';
import { Missing } from './missing.jsx';
import { Rules } from './rules.jsx';
import { Transfer } from './transfer.jsx';
import './index.css';

const { registerPanel, SettingsForm } = window.lfst;

function Panel( props ) {
	// Links elsewhere in the dashboard open this screen with an old address filled in.
	const [ from, setFrom ] = useState( () => new URLSearchParams( window.location.search ).get( 'from' ) || '' );
	const [ round, setRound ] = useState( 0 );
	const tabs = [
		{ name: 'rules', title: __( 'Redirects', 'liteforge-site-tools' ) },
		{ name: 'missing', title: __( 'Not found', 'liteforge-site-tools' ) },
		{ name: 'transfer', title: __( 'Import and export', 'liteforge-site-tools' ) },
		{ name: 'settings', title: __( 'Settings', 'liteforge-site-tools' ) },
	];
	return (
		<TabPanel key={ round } className="lfst-redirects" tabs={ tabs } onSelect={ ( name ) => { if ( name !== 'rules' ) setFrom( '' ); } }>
			{ ( tab ) => (
				<div className="lfst-redirects-tab">
					{ tab.name === 'rules' && <Rules initial={ from ? { ...EMPTY, source: from } : null } /> }
					{ tab.name === 'missing' && <Missing enabled={ props.settings.log_404 } onUse={ ( path ) => { setFrom( path ); setRound( round + 1 ); } } /> }
					{ tab.name === 'transfer' && <Transfer /> }
					{ tab.name === 'settings' && <SettingsForm { ...props } /> }
				</div>
			) }
		</TabPanel>
	);
}

registerPanel( 'redirects', Panel );
