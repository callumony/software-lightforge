import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, Notice, Spinner, TabPanel } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { call } from './api.js';
import { Dns } from './dns.jsx';
import { Log } from './log.jsx';
import { Server } from './server.jsx';
import { Test } from './test.jsx';
import './index.css';

const { registerPanel } = window.lfst;
const TABS = [
	{ name: 'server', title: __( 'Mail server', 'liteforge-site-tools' ) },
	{ name: 'test', title: __( 'Test', 'liteforge-site-tools' ) },
	{ name: 'log', title: __( 'Log', 'liteforge-site-tools' ) },
	{ name: 'dns', title: __( 'Domain records', 'liteforge-site-tools' ) },
];

/** Says which other code takes part in sending, and what that means for the settings here. */
function Others( { others, settings } ) {
	const text = {
		/* translators: %s: name of a plugin. */
		function: __( '%s replaces the way WordPress sends email. The settings here may have no effect, and the log may miss messages. To use them, turn that plugin off or switch off its mail feature.', 'liteforge-site-tools' ),
		/* translators: %s: name of a plugin. */
		handler: __( '%s can take messages over before they reach the server on this screen. To use this server for everything, turn that plugin off or switch off its mail feature.', 'liteforge-site-tools' ),
		/* translators: %s: name of a plugin. */
		class: __( '%s replaces the part of WordPress that talks to mail servers. The settings here may have no effect. Send a test message to see which one is used.', 'liteforge-site-tools' ),
		setup: settings.others === 'yield'
			/* translators: %s: name of a plugin. */
			? __( '%s also changes how email is sent. If it sets up a mail server of its own, that one is used and not the one here. You can change that under “When another plugin also sets up a mail server”.', 'liteforge-site-tools' )
			/* translators: %s: name of a plugin. */
			: __( '%s also changes how email is sent. If it sets up a mail server of its own, the one here is used instead, as you chose.', 'liteforge-site-tools' ),
	};
	return others.map( ( o ) => <Notice key={ o.kind + o.name } status="warning" isDismissible={ false }>{ sprintf( text[ o.kind ], o.name ) }</Notice> );
}

/** The email screen. */
function Panel( props ) {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( '' );
	const load = useCallback( () => call( 'status' ).then( setStatus, ( e ) => setError( e.message ) ), [] );
	useEffect( () => { load(); }, [ load ] );
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	if ( ! status ) return <Spinner />;
	return (
		<div className="lfst-mail">
			{ status.failures && (
				<Notice status="error" isDismissible={ false }>
					<strong>{ status.failures.summary }</strong>
					<span className="lfst-mail-reason">{ status.failures.reason }</span>
					<Button variant="secondary" onClick={ () => call( 'failures', 'DELETE' ).then( setStatus, ( e ) => setError( e.message ) ) }>{ __( 'Dismiss', 'liteforge-site-tools' ) }</Button>
				</Notice>
			) }
			<Others others={ status.others } settings={ props.settings } />
			<TabPanel className="lfst-mail-tabs" tabs={ TABS }>
				{ ( tab ) => (
					<div className="lfst-mail-tab">
						{ tab.name === 'server' && <Server { ...props } status={ status } setStatus={ setStatus } reload={ load } /> }
						{ tab.name === 'test' && <Test status={ status } reload={ load } /> }
						{ tab.name === 'log' && <Log { ...props } status={ status } /> }
						{ tab.name === 'dns' && <Dns { ...props } /> }
					</div>
				) }
			</TabPanel>
		</div>
	);
}

registerPanel( 'mail', Panel );
