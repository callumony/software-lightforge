import { useEffect, useState } from '@wordpress/element';
import { Notice, Spinner, TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { read } from './api.js';
import { Check } from './check.jsx';
import { Fixes } from './fixes.jsx';
import { History } from './history.jsx';
import { Server } from './server.jsx';
import { Visits } from './visits.jsx';
import './index.css';

const TABS = [
	{ name: 'check', title: __( 'Check a page', 'liteforge-site-tools' ) },
	{ name: 'fixes', title: __( 'Fixes', 'liteforge-site-tools' ) },
	{ name: 'history', title: __( 'Earlier checks', 'liteforge-site-tools' ) },
	{ name: 'server', title: __( 'Server', 'liteforge-site-tools' ) },
	{ name: 'visits', title: __( 'Real visits', 'liteforge-site-tools' ) },
];

/** The Speed screen. */
function Panel( { module, settings, setSettings, save, saveValues, saving } ) {
	const [ server, setServer ] = useState( null );
	const [ history, setHistory ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ check, setCheck ] = useState( null );
	const [ form, setForm ] = useState( { page: '/', device: 'phone', runs: 3, popup: false } );
	useEffect( () => {
		Promise.all( [ read( '/server' ), read( '/checks' ) ] ).then( ( [ facts, checks ] ) => { setServer( facts ); setHistory( checks ); }, ( e ) => setError( e.message ) );
	}, [] );
	/** Applies the fix of a suggestion: a switch, or a file that is loaded early. */
	const apply = ( { key, preload } ) => saveValues( key ? { [ key ]: true } : { preload: [ ...settings.preload, preload ] } );
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	if ( ! server || ! history ) return <Spinner />;
	const pages = check?.facts ? { [ check.facts.page ]: check.facts.about.title } : {};
	return (
		<TabPanel className="lfst-speed" tabs={ TABS }>
			{ ( tab ) => <div className="lfst-speed-tab">
				{ tab.name === 'check' && <Check { ...{ server, settings, check, setCheck, setHistory, form, setForm, apply, saving } } /> }
				{ tab.name === 'fixes' && <Fixes { ...{ module, settings, saveValues, saving, pages } } /> }
				{ tab.name === 'history' && <History { ...{ module, history, setHistory } } /> }
				{ tab.name === 'server' && <Server server={ server } /> }
				{ tab.name === 'visits' && <Visits { ...{ module, settings, setSettings, save, saving } } /> }
			</div> }
		</TabPanel>
	);
}

window.lfst.registerPanel( 'performance', Panel );
