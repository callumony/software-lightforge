import apiFetch from '@wordpress/api-fetch';
import { createRoot, useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Notice, SelectControl, Spinner, TextareaControl, TextControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import './index.css';

/**
 * Modules may replace their generated settings form:
 *   window.lfst.registerPanel( 'seo', Panel )
 * Panel receives { module, settings, setSettings, save, saving }.
 */
const panels = {};

/** What the page brought along: features, their settings, the overview, and where the panels are. */
const start = window.lfstAdmin;
const opened = Date.now();

/** Settings that came with the page, only for the first look at a feature. A change can make them old. */
let fresh = start.settings;
apiFetch.use( ( options, next ) => {
	if ( options.method && options.method !== 'GET' ) {
		const saved = /^\/liteforge\/v1\/settings\/([\w-]+)$/.exec( options.path || '' );
		if ( saved ) delete fresh[ saved[ 1 ] ];
		// A preview only reads, and a step of a long job changes no settings.
		else if ( ! /\/(preview|step)(\?|$)/.test( options.path || '' ) ) fresh = {};
	}
	return next( options );
} );

/** Takes the settings that came with the page, unless they are too old. */
function takeSettings( id ) {
	const known = Date.now() - opened < 600000 ? fresh[ id ] : undefined;
	delete fresh[ id ];
	return known ?? null;
}

const loading = {};

/** Adds an element to the page and waits until its file has arrived. */
const load = ( tag, values ) => new Promise( ( resolve, reject ) => {
	const element = Object.assign( document.createElement( tag ), values );
	element.addEventListener( 'load', resolve, { once: true } );
	element.addEventListener( 'error', () => {
		element.remove();
		reject( new Error( __( 'A part of this screen could not be loaded. Check the connection, then reload the page.', 'liteforge-site-tools' ) ) );
	}, { once: true } );
	document.head.append( element );
} );

/** Loads the panel of a feature once. A feature without one gets the generated form. */
function loadPanel( id ) {
	const files = start.panels[ id ];
	if ( ! files || panels[ id ] ) return null;
	loading[ id ] ??= ( async () => {
		if ( files.before ) document.head.append( Object.assign( document.createElement( 'script' ), { textContent: files.before } ) );
		await Promise.all( [ load( 'script', { src: files.js } ), files.css && load( 'link', { rel: 'stylesheet', href: files.css } ) ] );
	} )().catch( ( e ) => {
		delete loading[ id ];
		throw e;
	} );
	return loading[ id ];
}

export function Field( { name, schema, value, onChange } ) {
	const label = schema.title || name;
	const help = schema.description;
	if ( schema.type === 'boolean' ) {
		return <ToggleControl __nextHasNoMarginBottom label={ label } help={ help } checked={ !! value } onChange={ onChange } />;
	}
	if ( schema.enum ) {
		const names = schema.enumNames || schema.enum;
		return <SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ label } help={ help } value={ value ?? '' } options={ schema.enum.map( ( v, i ) => ( { value: v, label: names[ i ] } ) ) } onChange={ onChange } />;
	}
	if ( schema.type === 'integer' || schema.type === 'number' ) {
		return <TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="number" label={ label } help={ help } min={ schema.minimum } max={ schema.maximum } value={ value ?? '' } onChange={ ( v ) => onChange( v === '' ? null : Number( v ) ) } />;
	}
	if ( schema.type === 'array' && schema.items?.enum ) {
		const list = value || [];
		return (
			<fieldset className="lfst-field">
				<legend>{ label }</legend>
				{ schema.items.enum.map( ( v, i ) => (
					<CheckboxControl __nextHasNoMarginBottom key={ v } label={ ( schema.items.enumNames || schema.items.enum )[ i ] } checked={ list.includes( v ) } onChange={ ( on ) => onChange( on ? [ ...list, v ] : list.filter( ( x ) => x !== v ) ) } />
				) ) }
				{ help && <p className="description">{ help }</p> }
			</fieldset>
		);
	}
	if ( schema.type === 'array' && schema.items?.type === 'string' ) {
		return <TextareaControl __nextHasNoMarginBottom label={ label } help={ help || __( 'One entry per line.', 'liteforge-site-tools' ) } value={ ( value || [] ).join( '\n' ) } onChange={ ( v ) => onChange( v.split( '\n' ) ) } />;
	}
	if ( schema.type === 'string' ) {
		return schema.multiline
			? <TextareaControl __nextHasNoMarginBottom label={ label } help={ help } value={ value ?? '' } onChange={ onChange } />
			: <TextControl __nextHasNoMarginBottom __next40pxDefaultSize type={ schema.format === 'email' ? 'email' : schema.format === 'uri' ? 'url' : 'text' } label={ label } help={ help } value={ value ?? '' } onChange={ onChange } />;
	}
	return null;
}

export function SettingsForm( { module, settings, setSettings, save, saving, only } ) {
	const entries = Object.entries( module.schema.properties || {} ).filter( ( [ k, s ] ) => ! s.hidden && ( ! only || only.includes( k ) ) );
	return (
		<form className="lfst-form" onSubmit={ ( e ) => { e.preventDefault(); save(); } }>
			{ entries.map( ( [ key, schema ] ) => <Field key={ key } name={ key } schema={ schema } value={ settings[ key ] } onChange={ ( v ) => setSettings( { ...settings, [ key ]: v } ) } /> ) }
			<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
		</form>
	);
}

function ModulePanel( { module } ) {
	const [ settings, setSettings ] = useState( () => takeSettings( module.id ) );
	const [ ready, setReady ] = useState( () => ! loadPanel( module.id ) );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	useEffect( () => {
		const failed = ( e ) => setNotice( { status: 'error', text: e.message } );
		if ( ! ready ) loadPanel( module.id )?.then( () => setReady( true ), failed ) ?? setReady( true );
		if ( ! settings ) apiFetch( { path: `/liteforge/v1/settings/${ module.id }` } ).then( setSettings, failed );
	}, [ module.id ] );
	const save = async ( next = settings ) => {
		setSaving( true );
		try {
			setSettings( await apiFetch( { path: `/liteforge/v1/settings/${ module.id }`, method: 'POST', data: next } ) );
			setNotice( { status: 'success', text: __( 'Changes saved.', 'liteforge-site-tools' ) } );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		setSaving( false );
	};
	const Panel = panels[ module.id ] || SettingsForm;
	return (
		<section className="lfst-panel" aria-labelledby="lfst-title">
			<h2 id="lfst-title">{ module.title }</h2>
			<p>{ module.description }</p>
			{ notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			{ settings && ready ? <Panel module={ module } settings={ settings } setSettings={ setSettings } save={ () => save() } saveValues={ save } saving={ saving } /> : ! notice && <Spinner /> }
		</section>
	);
}

function ModuleSwitches( { modules, onChange } ) {
	const toggle = ( id, on ) => onChange( modules.filter( ( m ) => ( m.id === id ? on : m.enabled ) ).map( ( m ) => m.id ) );
	return (
		<div className="lfst-panel">
			<h2>{ __( 'Features', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'Turning a feature off keeps its settings. Reload this screen to load a feature you have just turned on.', 'liteforge-site-tools' ) }</p>
			{ modules.map( ( m ) => <ToggleControl __nextHasNoMarginBottom key={ m.id } label={ m.title } help={ m.description } checked={ m.enabled } onChange={ ( on ) => toggle( m.id, on ) } /> ) }
		</div>
	);
}

/** Features by subject. A feature that is not listed here appears under "More". */
const GROUPS = [
	[ __( 'Design', 'liteforge-site-tools' ), [ 'brand', 'layout', 'mega-menu', 'media', 'translate' ] ],
	[ __( 'Content', 'liteforge-site-tools' ), [ 'checklist', 'proofread', 'accessibility', 'forms', 'shortcodes', 'ai', 'library' ] ],
	[ __( 'Search and sharing', 'liteforge-site-tools' ), [ 'seo', 'schema', 'social', 'indexing', 'redirects' ] ],
	[ __( 'Privacy and connections', 'liteforge-site-tools' ), [ 'consent', 'policies', 'gtm', 'connections', 'mail' ] ],
	[ __( 'Safety and upkeep', 'liteforge-site-tools' ), [ 'security', 'backups', 'performance', 'roles', 'plugins', 'inspector', 'activity', 'updates', 'utilities', 'blocks', 'trash' ] ],
];
const LEVEL = { problem: __( 'Problem', 'liteforge-site-tools' ), look: __( 'Take a look', 'liteforge-site-tools' ), good: __( 'Good', 'liteforge-site-tools' ), off: __( 'Off', 'liteforge-site-tools' ) };

/** The first screen: one line per area, the most urgent first. */
function Overview( { open } ) {
	const [ items, setItems ] = useState( () => start.overview );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		// Only the first look can use what came with the page.
		if ( start.overview ) start.overview = null;
		else apiFetch( { path: '/liteforge/v1/overview' } ).then( ( r ) => setItems( r.items ), ( e ) => setError( e.message ) );
	}, [] );
	return (
		<section className="lfst-panel">
			<h2>{ __( 'Overview', 'liteforge-site-tools' ) }</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! items && ! error && <Spinner /> }
			{ items && (
				<table className="lfst-overview">
					<thead className="screen-reader-text"><tr><th scope="col">{ __( 'State', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Area', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Details', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Screen', 'liteforge-site-tools' ) }</th></tr></thead>
					<tbody>
						{ items.map( ( i ) => (
							<tr key={ i.area }>
								<td><span className={ `lfst-level is-${ i.level }` }>{ LEVEL[ i.level ] }</span></td>
								<th scope="row">{ i.area }</th>
								<td>{ i.text }</td>
								<td>{ ( i.url || i.tab ) && <Button variant="link" { ...( i.url ? { href: i.url } : { onClick: () => open( i.tab ) } ) } aria-label={ `${ __( 'Open', 'liteforge-site-tools' ) } ${ i.area }` }>{ __( 'Open', 'liteforge-site-tools' ) }</Button> }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</section>
	);
}

function App() {
	const [ modules, setModules ] = useState( start.modules );
	const [ error, setError ] = useState( '' );
	const turn = useRef( 0 );
	const queue = useRef( Promise.resolve() );
	const [ tab, setTab ] = useState( () => new URLSearchParams( window.location.search ).get( 'tab' ) || '_overview' );
	useEffect( () => {
		const back = () => setTab( new URLSearchParams( window.location.search ).get( 'tab' ) || '_overview' );
		window.addEventListener( 'popstate', back );
		return () => window.removeEventListener( 'popstate', back );
	}, [] );
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	/** Moves the switch at once. Changes are sent one after another, so that the last one wins. */
	const save = ( enabled ) => {
		const mine = ++turn.current;
		setModules( modules.map( ( m ) => ( { ...m, enabled: enabled.includes( m.id ) } ) ) );
		queue.current = queue.current.then( () => apiFetch( { path: '/liteforge/v1/modules', method: 'POST', data: { enabled } } ) ).then( ( list ) => mine === turn.current && setModules( list ), ( e ) => setError( e.message ) );
	};
	const on = modules.filter( ( m ) => m.enabled );
	const listed = GROUPS.flatMap( ( g ) => g[ 1 ] );
	const groups = [ ...GROUPS, [ __( 'More', 'liteforge-site-tools' ), on.map( ( m ) => m.id ).filter( ( id ) => ! listed.includes( id ) ) ] ]
		.map( ( [ title, ids ] ) => [ title, ids.map( ( id ) => on.find( ( m ) => m.id === id ) ).filter( Boolean ) ] )
		.filter( ( g ) => g[ 1 ].length );
	const current = tab === '_modules' || on.some( ( m ) => m.id === tab ) ? tab : '_overview';
	const open = ( id ) => {
		const url = new URL( window.location.href );
		url.search = `?page=${ url.searchParams.get( 'page' ) }&tab=${ id }`;
		window.history.pushState( {}, '', url );
		setTab( id );
	};
	const link = ( id, title ) => <li key={ id }><button type="button" aria-current={ id === current ? 'page' : undefined } onClick={ () => open( id ) }>{ title }</button></li>;
	return (
		<div className="lfst-tabs">
			<nav aria-label={ __( 'Settings', 'liteforge-site-tools' ) }>
				<ul>{ link( '_overview', __( 'Overview', 'liteforge-site-tools' ) ) }{ link( '_modules', __( 'Features', 'liteforge-site-tools' ) ) }</ul>
				{ groups.map( ( [ title, list ] ) => <div key={ title }><h2>{ title }</h2><ul>{ list.map( ( m ) => link( m.id, m.title ) ) }</ul></div> ) }
			</nav>
			<div className="lfst-content">
				{ current === '_overview' && <Overview open={ open } /> }
				{ current === '_modules' && <ModuleSwitches modules={ modules } onChange={ save } /> }
				{ current[ 0 ] !== '_' && <ModulePanel key={ current } module={ on.find( ( m ) => m.id === current ) } /> }
			</div>
		</div>
	);
}

window.lfst = { registerPanel: ( id, component ) => { panels[ id ] = component; }, SettingsForm, Field };
window.addEventListener( 'DOMContentLoaded', () => {
	const root = document.getElementById( 'lfst-admin' );
	if ( root ) createRoot( root ).render( <App /> );
} );
