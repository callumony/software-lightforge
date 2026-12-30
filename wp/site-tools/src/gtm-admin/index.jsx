import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

const { Field, registerPanel } = window.lfst;
const MAIN = [ 'container_id', 'categories', 'cookies_analytics', 'cookies_marketing', 'events' ];
const ADVANCED = [ 'load_mode', 'environment_auth', 'environment_name', 'allow_duplicate' ];

function Diagnostics( { saving } ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const load = ( options ) => apiFetch( options ).then( ( d ) => { setData( d ); setError( '' ); }, ( e ) => setError( e.message ) );
	useEffect( () => { if ( ! saving ) load( { path: '/liteforge/v1/gtm/diagnostics' } ); }, [ saving ] );
	const scan = async () => {
		setBusy( true );
		await load( { path: '/liteforge/v1/gtm/scan', method: 'POST' } );
		setBusy( false );
	};
	return (
		<section aria-labelledby="lfst-gtm-diagnostics">
			<h2 id="lfst-gtm-diagnostics">{ __( 'What happens with the saved settings', 'liteforge-site-tools' ) }</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! data && ! error && <Spinner /> }
			{ data && (
				<>
					<p><strong>{ data.loads ? __( 'The container is set up to load.', 'liteforge-site-tools' ) : __( 'The container does not load.', 'liteforge-site-tools' ) }</strong></p>
					{ data.problems.map( ( p ) => <Notice key={ p.message } status={ p.level } isDismissible={ false }>{ p.message }</Notice> ) }
					{ data.steps.length > 0 && (
						<table className="widefat striped">
							<thead><tr><th scope="col">{ __( 'When', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'What', 'liteforge-site-tools' ) }</th></tr></thead>
							<tbody>{ data.steps.map( ( s ) => <tr key={ s.when }><td>{ s.when }</td><td>{ s.what }</td></tr> ) }</tbody>
						</table>
					) }
					{ data.scan && (
						<p>
							{ data.scan.found.length
								/* translators: 1: date and time, 2: list of tags. */
								? sprintf( __( 'Home page checked %1$s. Found: %2$s.', 'liteforge-site-tools' ), data.scan.time, data.scan.found.join( ', ' ) )
								/* translators: %s: date and time. */
								: sprintf( __( 'Home page checked %s. No other Google tag was found in its HTML. Tags added later by scripts are not visible to this check.', 'liteforge-site-tools' ), data.scan.time ) }
						</p>
					) }
				</>
			) }
			<p><Button variant="secondary" onClick={ scan } isBusy={ busy } disabled={ busy }>{ __( 'Check the home page for other Google tags', 'liteforge-site-tools' ) }</Button></p>
			<p>{ __( 'This looks at the site only. Tags inside your container can collect more than the events listed below, such as the full page address. Review them in Tag Manager.', 'liteforge-site-tools' ) }</p>
		</section>
	);
}

function Panel( { module, settings, setSettings, save, saving } ) {
	const fields = ( keys ) => keys.map( ( k ) => <Field key={ k } name={ k } schema={ module.schema.properties[ k ] } value={ settings[ k ] } onChange={ ( v ) => setSettings( { ...settings, [ k ]: v } ) } /> );
	return (
		<>
			<Diagnostics saving={ saving } />
			<form className="lfst-form" onSubmit={ ( e ) => { e.preventDefault(); save(); } }>
				<h2>{ __( 'Settings', 'liteforge-site-tools' ) }</h2>
				{ fields( MAIN ) }
				<h2>{ __( 'Advanced', 'liteforge-site-tools' ) }</h2>
				{ fields( ADVANCED ) }
				<p>{ __( 'If the site uses a page cache, clear it after saving.', 'liteforge-site-tools' ) }</p>
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
			</form>
		</>
	);
}

registerPanel( 'gtm', Panel );
