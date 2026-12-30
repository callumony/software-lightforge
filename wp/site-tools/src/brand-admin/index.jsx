/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, Spinner, TabPanel } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { call } from './api.js';
import { Colors } from './colors.jsx';
import { Fonts } from './fonts.jsx';
import { Login } from './login.jsx';
import { Pictures } from './pictures.jsx';
import { Sharing } from './sharing.jsx';
import { Transfer } from './transfer.jsx';
import './index.css';

/** The brand kit screen. */
function Panel( { settings, setSettings } ) {
	const [ state, setState ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ draft, setDraft ] = useState( null );

	/** Runs a request, shows the result as a message and returns the answer, or null when it failed. */
	const attempt = async ( request, done ) => {
		setBusy( true );
		setNotice( null );
		let answer = null;
		try {
			answer = await request();
			if ( done ) setNotice( { status: 'success', text: done } );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message || __( 'The server did not answer. Try again.', 'liteforge-site-tools' ) } );
		}
		setBusy( false );
		return answer;
	};
	/** Calls a route that answers with the complete state of the screen. */
	const run = async ( path, data, done, method ) => {
		const next = await attempt( () => call( path, data, method ), done );
		if ( next ) setState( next );
		return !! next;
	};
	/** Saves some of the settings of this feature and refreshes the screen. */
	const saveSettings = async ( values, done ) => {
		const next = await attempt( async () => {
			const saved = await apiFetch( { path: '/liteforge/v1/settings/brand', method: 'POST', data: values } );
			return { saved, state: await call() };
		}, done );
		if ( next ) {
			setSettings( next.saved );
			setState( next.state );
		}
		return !! next;
	};
	useEffect( () => { run( '' ); }, [] );
	// A browser asks before it leaves the page while there are unsaved colours.
	useEffect( () => {
		if ( ! draft ) return undefined;
		const warn = ( event ) => event.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ draft ] );

	const message = notice && <div className="lfst-brand-notice"><Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.text }</Notice></div>;
	if ( ! state ) return message || <Spinner />;
	const props = { state, setState, settings, setSettings, busy, run, attempt, saveSettings, draft, setDraft };
	const tabs = [
		{ name: 'colors', title: __( 'Colors', 'liteforge-site-tools' ), Tab: Colors, styles: true },
		{ name: 'fonts', title: __( 'Fonts', 'liteforge-site-tools' ), Tab: Fonts, styles: true },
		{ name: 'logos', title: __( 'Logos and icon', 'liteforge-site-tools' ), Tab: Pictures },
		{ name: 'sharing', title: __( 'Sharing', 'liteforge-site-tools' ), Tab: Sharing },
		{ name: 'login', title: __( 'Login page', 'liteforge-site-tools' ), Tab: Login },
		{ name: 'transfer', title: __( 'Import and export', 'liteforge-site-tools' ), Tab: Transfer },
	];
	return (
		<>
			{ message }
			<TabPanel className="lfst-brand" tabs={ tabs }>
				{ ( tab ) => (
					<div className="lfst-brand-tab">
						{ tab.styles && ! state.blockTheme && <Notice status="warning" isDismissible={ false }>{ __( 'The active theme is not a block theme. Colors and fonts set here may not show on the site.', 'liteforge-site-tools' ) }</Notice> }
						{ tab.styles && (
							<div className="lfst-brand-undo">
								<Button __next40pxDefaultSize variant="secondary" disabled={ ! state.undo || busy } accessibleWhenDisabled onClick={ () => { setDraft( null ); run( '/undo', {}, __( 'The last change was undone.', 'liteforge-site-tools' ) ); } }>{ __( 'Undo last change', 'liteforge-site-tools' ) }</Button>
								<span>
									{ state.undo && sprintf( /* translators: 1: what changed, 2: date and time. */ __( '%1$s, %2$s', 'liteforge-site-tools' ), state.undo.label, state.undo.time ) }
									{ ! state.undo && state.revisions && __( 'Nothing to undo. The undo button covers colors and fonts saved on this screen.', 'liteforge-site-tools' ) }
									{ ! state.revisions && __( 'Revisions are turned off on this site, so changes cannot be undone here.', 'liteforge-site-tools' ) }
								</span>
							</div>
						) }
						<tab.Tab { ...props } />
					</div>
				) }
			</TabPanel>
		</>
	);
}

window.lfst.registerPanel( 'brand', Panel );
