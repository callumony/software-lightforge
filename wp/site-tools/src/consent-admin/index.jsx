import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, TextareaControl, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import './index.css';

const { Field, registerPanel } = window.lfst;
const CATEGORIES = [
	{ value: 'necessary', label: __( 'Necessary', 'liteforge-site-tools' ) },
	{ value: 'functional', label: __( 'Functional', 'liteforge-site-tools' ) },
	{ value: 'analytics', label: __( 'Analytics', 'liteforge-site-tools' ) },
	{ value: 'marketing', label: __( 'Marketing', 'liteforge-site-tools' ) },
];
const BEHAVIOUR = [ 'mode', 'notice_enabled', 'respect_gpc', 'reload_on_withdraw', 'footer_link', 'policy_version', 'reprompt_days', 'policy_url' ];
const LOOK = [ 'position', 'color_background', 'color_text' ];
const VIEWS = {
	consent: __( 'The consent banner is shown to visitors who have not chosen yet.', 'liteforge-site-tools' ),
	notice: __( 'The cookie notice is shown until a visitor dismisses it.', 'liteforge-site-tools' ),
	'': __( 'Visitors see nothing.', 'liteforge-site-tools' ),
};
const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

function Status( { saving } ) {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		if ( ! saving ) apiFetch( { path: '/liteforge/v1/consent/status' } ).then( setStatus, ( e ) => setError( e.message ) );
	}, [ saving ] );
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	if ( ! status ) return null;
	const optional = status.services.filter( ( s ) => s.category !== 'necessary' );
	return (
		<>
			<Notice status={ status.view ? 'success' : 'info' } isDismissible={ false }>{ VIEWS[ status.view ] }</Notice>
			{ ! status.canAsk && optional.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ __( 'Dismissing a notice, or seeing none, is not consent. These services need it and stay blocked:', 'liteforge-site-tools' ) }{ ' ' }
					{ [ ...new Set( optional.map( ( s ) => s.name ) ) ].join( ', ' ) }.{ ' ' }
					{ __( 'Set "What visitors see" to Automatic to ask for it. Only scripts marked with data-lfst-consent, and features switched on under Features, can be blocked.', 'liteforge-site-tools' ) }
				</Notice>
			) }
			{ ! status.policyUrl && <Notice status="warning" isDismissible={ false }>{ __( 'No policy is linked. Choose a privacy policy page in Settings, Privacy, or enter a URL below.', 'liteforge-site-tools' ) }</Notice> }
			{ status.services.length > 0 && <>
			<h2>{ __( 'Everything visitors are told about', 'liteforge-site-tools' ) }</h2>
			<table className="widefat striped">
				<thead><tr>
					<th scope="col">{ __( 'Service', 'liteforge-site-tools' ) }</th>
					<th scope="col">{ __( 'Category', 'liteforge-site-tools' ) }</th>
					<th scope="col">{ __( 'Cookies', 'liteforge-site-tools' ) }</th>
				</tr></thead>
				<tbody>
					{ status.services.map( ( s ) => <tr key={ s.id }><td>{ s.name }</td><td>{ CATEGORIES.find( ( c ) => c.value === s.category )?.label }</td><td>{ s.cookies.join( ', ' ) }</td></tr> ) }
				</tbody>
			</table>
			</> }
		</>
	);
}

function Services( { list, onChange } ) {
	const set = ( i, key, value ) => onChange( list.map( ( s, n ) => ( n === i ? { ...s, [ key ]: value } : s ) ) );
	return (
		<>
			{ list.map( ( s, i ) => (
				<fieldset className="lfst-consent-service" key={ i }>
					<legend>{ s.name || __( 'New service', 'liteforge-site-tools' ) }</legend>
					<TextControl { ...field } label={ __( 'Name', 'liteforge-site-tools' ) } value={ s.name } onChange={ ( v ) => set( i, 'name', v ) } />
					<TextControl { ...field } label={ __( 'Provider', 'liteforge-site-tools' ) } value={ s.provider } onChange={ ( v ) => set( i, 'provider', v ) } />
					<SelectControl { ...field } label={ __( 'Category', 'liteforge-site-tools' ) } value={ s.category } options={ CATEGORIES } onChange={ ( v ) => set( i, 'category', v ) } />
					<TextControl { ...field } label={ __( 'Kept for', 'liteforge-site-tools' ) } value={ s.duration } onChange={ ( v ) => set( i, 'duration', v ) } />
					<TextareaControl __nextHasNoMarginBottom rows={ 2 } label={ __( 'Purpose', 'liteforge-site-tools' ) } value={ s.purpose } onChange={ ( v ) => set( i, 'purpose', v ) } />
					<TextareaControl __nextHasNoMarginBottom rows={ 2 } label={ __( 'Cookies, one per line', 'liteforge-site-tools' ) } value={ s.cookies.join( '\n' ) } onChange={ ( v ) => set( i, 'cookies', v.split( '\n' ) ) } />
					<Button variant="secondary" isDestructive onClick={ () => onChange( list.filter( ( _, n ) => n !== i ) ) } aria-label={ `${ __( 'Remove service', 'liteforge-site-tools' ) } ${ s.name || i + 1 }` }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button>
				</fieldset>
			) ) }
			<Button variant="secondary" onClick={ () => onChange( [ ...list, { name: '', provider: '', category: 'analytics', purpose: '', cookies: [], duration: '' } ] ) }>{ __( 'Add a service', 'liteforge-site-tools' ) }</Button>
		</>
	);
}

function Panel( { module, settings, setSettings, save, saving } ) {
	const props = module.schema.properties;
	const set = ( key ) => ( v ) => setSettings( { ...settings, [ key ]: v } );
	const fields = ( keys ) => keys.map( ( k ) => <Field key={ k } name={ k } schema={ props[ k ] } value={ settings[ k ] } onChange={ set( k ) } /> );
	return (
		<div className="lfst-consent-admin">
			<Status saving={ saving } />
			<form className="lfst-form" onSubmit={ ( e ) => { e.preventDefault(); save(); } }>
				<h2>{ __( 'Your services', 'liteforge-site-tools' ) }</h2>
				<p>{ __( 'List what you have added yourself. Features on this screen, such as Google Tag Manager, add their own entries.', 'liteforge-site-tools' ) }</p>
				<p>
					{ __( 'Listing a service does not stop its script. Change the script tag so it waits for the choice:', 'liteforge-site-tools' ) }{ ' ' }
					<code>{ '<script type="text/plain" data-lfst-consent="analytics" src="…"></script>' }</code>
				</p>
				<p>{ __( 'When a category is refused, the cookies listed in it are removed. End a name with * to match everything that starts with it. Only cookies set on your own domain can be removed, and not those hidden from scripts (HttpOnly).', 'liteforge-site-tools' ) }</p>
				<Services list={ settings.services } onChange={ set( 'services' ) } />
				<h2>{ __( 'Behaviour', 'liteforge-site-tools' ) }</h2>
				{ fields( BEHAVIOUR ) }
				<h2>{ __( 'Appearance', 'liteforge-site-tools' ) }</h2>
				{ fields( LOOK ) }
				<h2>{ __( 'Wording', 'liteforge-site-tools' ) }</h2>
				<p>{ __( 'Leave a field empty to use the grey default text.', 'liteforge-site-tools' ) }</p>
				{ Object.entries( props ).filter( ( [ , s ] ) => s.placeholder ).map( ( [ k, s ] ) => ( s.multiline
					? <TextareaControl __nextHasNoMarginBottom rows={ 3 } key={ k } label={ s.title } placeholder={ s.placeholder } value={ settings[ k ] } onChange={ set( k ) } />
					: <TextControl { ...field } key={ k } label={ s.title } placeholder={ s.placeholder } value={ settings[ k ] } onChange={ set( k ) } /> ) ) }
				<p>{ __( 'If the site uses a page cache, clear it after saving.', 'liteforge-site-tools' ) }</p>
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
			</form>
		</div>
	);
}

registerPanel( 'consent', Panel );
