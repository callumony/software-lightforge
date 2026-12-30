import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, ComboboxControl, ExternalLink, Notice, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

const { registerPanel, Field } = window.lfst;

/** Sends a request to the site and returns its answer. */
const send = ( path, data, method = 'POST' ) => apiFetch( { path: `/liteforge/v1/${ path }`, method, data } );

/** Runs one request at a time and keeps its result beside the button that was pressed. */
function useAction() {
	const [ busy, setBusy ] = useState( '' );
	const [ message, setMessage ] = useState( null );
	const run = async ( name, action ) => {
		setBusy( name );
		setMessage( null );
		try {
			setMessage( { name, status: 'success', ...await action() } );
		} catch ( e ) {
			setMessage( { name, status: 'error', text: e.message } );
		}
		setBusy( '' );
	};
	/** Shows the result of one of the named actions. */
	const Result = ( { of } ) => message && of.includes( message.name ) && <Notice status={ message.status } onRemove={ () => setMessage( null ) }>{ message.text }</Notice>;
	return { busy, run, result: ( ...of ) => Result( { of } ) };
}

/** Says in plain words what leaves the site and who receives it. */
function Statement( { receiver } ) {
	return (
		<section className="lfst-ai-section" aria-labelledby="lfst-ai-sent">
			<h2 id="lfst-ai-sent">{ __( 'What is sent, and to whom', 'liteforge-site-tools' ) }</h2>
			<p>{ receiver
				/* translators: %s: provider name or host. */
				? sprintf( __( 'Everything goes from this site straight to %s, under your own account. They bill you for it, and their terms and privacy policy apply.', 'liteforge-site-tools' ), receiver )
				: __( 'Nothing is sent until you choose a provider, save a key and choose a model. After that, everything goes from this site straight to that provider, under your own account. They bill you for it, and their terms and privacy policy apply.', 'liteforge-site-tools' ) }</p>
			<ul className="ul-disc">
				<li>{ __( 'Better wording, a shorter text or another tone: the selected text.', 'liteforge-site-tools' ) }</li>
				<li>{ __( 'A headline, or a search title and description: the title and text of the page, also if it is still a draft.', 'liteforge-site-tools' ) }</li>
				<li>{ __( 'An image description: the image, after the person agrees each time.', 'liteforge-site-tools' ) }</li>
			</ul>
			<p>{ __( 'Something is sent only when a person asks for a suggestion. Names of users and visitors are not added. This site counts requests, and does not store the texts or the answers. Do not use it for texts that must stay confidential.', 'liteforge-site-tools' ) }</p>
		</section>
	);
}

/** Describes the saved key without showing it. */
function keyText( { state, last4, constant }, name ) {
	switch ( state ) {
		case 'saved':
			/* translators: %s: last characters of the key. */
			return last4 ? sprintf( __( 'A key ending in %s is saved.', 'liteforge-site-tools' ), last4 ) : __( 'A key is saved.', 'liteforge-site-tools' );
		case 'constant':
			/* translators: %s: name of a PHP constant. */
			return sprintf( __( 'The key comes from %s in wp-config.php. Change it there.', 'liteforge-site-tools' ), constant );
		case 'core':
			/* translators: %s: provider name. */
			return sprintf( __( 'WordPress already has a key for %s, and it is used here. Enter one below only if you want a different key for writing help.', 'liteforge-site-tools' ), name );
		case 'locked':
			return __( 'The saved key can no longer be read, because the security keys of this site changed. Enter it again.', 'liteforge-site-tools' );
		case 'moved':
			return __( 'The saved key was entered for another address and is not sent to the new one. Enter the key for this address.', 'liteforge-site-tools' );
		default:
			return __( 'No key is saved.', 'liteforge-site-tools' );
	}
}

/** Key of one provider. It is saved on its own, and never comes back to the browser. */
function Key( { provider, blocked, setStatus } ) {
	const [ key, setKey ] = useState( '' );
	const { busy, run, result } = useAction();
	const save = () => run( 'save', async () => {
		const status = await send( 'ai/key', { provider: provider.id, key } );
		setStatus( status );
		setKey( '' );
		return status.warning
			/* translators: %s: reason. */
			? { status: 'warning', text: sprintf( __( 'The key is saved, but it could not be checked. %s', 'liteforge-site-tools' ), status.warning ) }
			: { text: __( 'The key works and is saved. Now choose a model and save your changes below.', 'liteforge-site-tools' ) };
	} );
	const remove = () => {
		if ( ! window.confirm( __( 'Delete this key from the site? It does not go to the trash. The key itself stays valid until you delete it in your account at the provider.', 'liteforge-site-tools' ) ) ) return; // eslint-disable-line no-alert
		run( 'delete', async () => {
			setStatus( await send( 'ai/key', { provider: provider.id }, 'DELETE' ) );
			return { text: __( 'The key is deleted.', 'liteforge-site-tools' ) };
		} );
	};
	const { state } = provider.key;
	return (
		<form className="lfst-ai-step" onSubmit={ ( e ) => { e.preventDefault(); if ( key.trim() && ! busy ) save(); } }>
			<h3>{ __( 'Key', 'liteforge-site-tools' ) }</h3>
			<p className="lfst-ai-key">{ keyText( provider.key, provider.name ) }</p>
			{ state !== 'constant' && (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					type="password"
					autoComplete="new-password"
					spellCheck={ false }
					label={ [ 'saved', 'locked', 'moved' ].includes( state ) ? __( 'New API key', 'liteforge-site-tools' ) : __( 'API key', 'liteforge-site-tools' ) }
					help={ blocked ? __( 'Save the address first.', 'liteforge-site-tools' ) : __( 'It is stored encrypted on this site and is only used by the server. It is not shown again.', 'liteforge-site-tools' ) }
					disabled={ blocked }
					value={ key }
					onChange={ setKey }
				/>
			) }
			{ provider.keys && <p><ExternalLink href={ provider.keys }>{ /* translators: %s: provider name. */ sprintf( __( 'Create a key at %s', 'liteforge-site-tools' ), provider.name ) }</ExternalLink></p> }
			<div className="lfst-ai-actions">
				{ state !== 'constant' && <Button variant="secondary" type="submit" isBusy={ busy === 'save' } disabled={ blocked || !! busy || ! key.trim() }>{ __( 'Check and save key', 'liteforge-site-tools' ) }</Button> }
				{ [ 'saved', 'locked', 'moved' ].includes( state ) && <Button variant="tertiary" isDestructive onClick={ remove } isBusy={ busy === 'delete' } disabled={ !! busy }>{ __( 'Delete key', 'liteforge-site-tools' ) }</Button> }
			</div>
			{ result( 'save', 'delete' ) }
		</form>
	);
}

/** Model of one provider, from the provider's own list or typed in. */
function Model( { provider, value, onChange, setStatus } ) {
	const { busy, run, result } = useAction();
	const [ typed, setTyped ] = useState( false );
	const known = provider.models;
	const model = known.find( ( m ) => m.id === value );
	const manual = typed || ! known.length;
	const options = known.map( ( m ) => ( { value: m.id, label: m.name === m.id ? m.id : `${ m.name } (${ m.id })` } ) );
	if ( value && ! model ) options.unshift( { value, label: value } );
	const load = () => run( 'load', async () => {
		setStatus( await send( 'ai/models', { provider: provider.id } ) );
		return { text: __( 'The list of models is up to date.', 'liteforge-site-tools' ) };
	} );
	let help = __( 'Larger models usually write better, and cost more. The provider lists its prices.', 'liteforge-site-tools' );
	if ( model?.image === false ) help = __( 'This model cannot read images, so it cannot suggest image descriptions.', 'liteforge-site-tools' );
	return (
		<div className="lfst-ai-step">
			<h3>{ __( 'Model', 'liteforge-site-tools' ) }</h3>
			{ manual
				? <TextControl __nextHasNoMarginBottom __next40pxDefaultSize spellCheck={ false } label={ __( 'Model name', 'liteforge-site-tools' ) } help={ __( 'Exactly as the provider writes it.', 'liteforge-site-tools' ) } value={ value } onChange={ onChange } />
				: <ComboboxControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Model', 'liteforge-site-tools' ) } help={ help } value={ value } options={ options } onChange={ ( v ) => onChange( v || '' ) } /> }
			<div className="lfst-ai-actions">
				<Button variant="secondary" onClick={ load } isBusy={ busy === 'load' } disabled={ !! busy || [ 'none', 'locked', 'moved' ].includes( provider.key.state ) }>{ known.length ? __( 'Load the list again', 'liteforge-site-tools' ) : __( 'Load the list of models', 'liteforge-site-tools' ) }</Button>
				{ known.length > 0 && <Button variant="tertiary" onClick={ () => setTyped( ! typed ) }>{ typed ? __( 'Choose from the list', 'liteforge-site-tools' ) : __( 'Type a name instead', 'liteforge-site-tools' ) }</Button> }
			</div>
			{ result( 'load' ) }
		</div>
	);
}

/** Requests of each person and month. */
function Usage( { status, limit } ) {
	return (
		<section className="lfst-ai-section" aria-labelledby="lfst-ai-usage">
			<h2 id="lfst-ai-usage">{ __( 'Usage', 'liteforge-site-tools' ) }</h2>
			{ /* translators: 1: number of requests, 2: limit. */ }
			<p>{ sprintf( __( '%1$s of %2$s requests used this month.', 'liteforge-site-tools' ), status.month.toLocaleString(), limit.toLocaleString() ) }</p>
			{ status.usage.length > 0 && (
				<div className="lfst-ai-scroll" role="region" aria-labelledby="lfst-ai-usage" tabIndex={ 0 }>
					<table className="widefat striped">
						<thead>
							<tr>
								<th scope="col">{ __( 'Month', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'Person', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'Requests', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'Tokens sent', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'Tokens received', 'liteforge-site-tools' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ status.usage.map( ( row, i ) => (
								<tr key={ i }>
									<td>{ row.month }</td>
									<td>{ row.name }</td>
									<td>{ row.requests.toLocaleString() }</td>
									<td>{ row.input.toLocaleString() }</td>
									<td>{ row.output.toLocaleString() }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
			<p className="description">{ __( 'Counts are kept for 13 months. The provider\'s own figures decide what you pay.', 'liteforge-site-tools' ) }</p>
		</section>
	);
}

/** Settings of the feature. */
function Panel( { module, settings, setSettings } ) {
	const [ status, setStatus ] = useState( null );
	const [ saved, setSaved ] = useState( settings );
	const [ failed, setFailed ] = useState( '' );
	const { busy, run, result } = useAction();
	useEffect( () => { apiFetch( { path: '/liteforge/v1/ai/status' } ).then( setStatus, ( e ) => setFailed( e.message ) ); }, [] );
	if ( failed ) return <Notice status="error" isDismissible={ false }>{ failed }</Notice>;
	if ( ! status ) return <Spinner />;
	const set = ( values ) => setSettings( { ...settings, ...values } );
	const save = ( name ) => run( name, async () => {
		const next = await send( 'settings/ai', settings );
		setSettings( next );
		setSaved( next );
		const now = await apiFetch( { path: '/liteforge/v1/ai/status' } );
		setStatus( now );
		if ( name === 'address' ) return { text: __( 'The address is saved.', 'liteforge-site-tools' ) };
		return next.provider && ! now.ready
			/* translators: %s: what is missing. */
			? { status: 'warning', text: sprintf( __( 'Changes saved. Writing help does not work yet: %s', 'liteforge-site-tools' ), now.message ) }
			: { text: __( 'Changes saved.', 'liteforge-site-tools' ) };
	} );
	const provider = status.providers.find( ( p ) => p.id === settings.provider );
	const active = status.ready && status.providers.find( ( p ) => p.id === saved.provider );
	const { properties } = module.schema;
	return (
		<div className="lfst-ai">
			<p className="lfst-ai-state"><strong>{ active
				/* translators: 1: provider name, 2: model name. */
				? sprintf( __( 'On, with %1$s and the model %2$s.', 'liteforge-site-tools' ), active.id === 'custom' ? active.host : active.name, saved.models[ active.id ] )
				: __( 'Not set up yet. Nothing is sent anywhere.', 'liteforge-site-tools' ) }</strong></p>
			<Statement receiver={ active && ( active.id === 'custom' ? active.host : `${ active.name } (${ active.host })` ) } />
			<section className="lfst-ai-section" aria-labelledby="lfst-ai-account">
				<h2 id="lfst-ai-account">{ __( 'Your account', 'liteforge-site-tools' ) }</h2>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Provider', 'liteforge-site-tools' ) }
					help={ __( 'You need an account with API access there. A chat subscription usually does not include it.', 'liteforge-site-tools' ) }
					value={ settings.provider }
					options={ [ { value: '', label: __( 'None', 'liteforge-site-tools' ) }, ...status.providers.map( ( p ) => ( { value: p.id, label: p.id === 'custom' ? __( 'Another service (OpenAI-compatible)', 'liteforge-site-tools' ) : p.name } ) ) ] }
					onChange={ ( v ) => set( { provider: v } ) }
				/>
				{ provider?.id === 'custom' && (
					<div className="lfst-ai-step">
						<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="url" label={ __( 'Address of the service', 'liteforge-site-tools' ) } help={ __( 'The base address from its documentation, such as https://openrouter.ai/api/v1. If you change the host, the key has to be entered again.', 'liteforge-site-tools' ) } value={ settings.address } onChange={ ( v ) => set( { address: v } ) } />
						<div className="lfst-ai-actions">
							<Button variant="secondary" onClick={ () => save( 'address' ) } isBusy={ busy === 'address' } disabled={ !! busy || settings.address === saved.address }>{ __( 'Save address', 'liteforge-site-tools' ) }</Button>
						</div>
						{ result( 'address' ) }
					</div>
				) }
				{ provider && <Key key={ `key-${ provider.id }` } provider={ provider } setStatus={ setStatus } blocked={ provider.id === 'custom' && ( ! saved.address || settings.address !== saved.address ) } /> }
				{ provider && <Model key={ `model-${ provider.id }` } provider={ provider } setStatus={ setStatus } value={ settings.models[ provider.id ] || '' } onChange={ ( v ) => set( { models: { ...settings.models, [ provider.id ]: v } } ) } /> }
			</section>
			<form className="lfst-ai-section" aria-labelledby="lfst-ai-limits" onSubmit={ ( e ) => { e.preventDefault(); if ( ! busy ) save( 'save' ); } }>
				<h2 id="lfst-ai-limits">{ __( 'People and limits', 'liteforge-site-tools' ) }</h2>
				<fieldset className="lfst-field">
					<legend>{ properties.roles.title }</legend>
					{ status.roles.map( ( role ) => <CheckboxControl __nextHasNoMarginBottom key={ role.id } label={ role.name } checked={ settings.roles.includes( role.id ) } onChange={ ( on ) => set( { roles: on ? [ ...settings.roles, role.id ] : settings.roles.filter( ( r ) => r !== role.id ) } ) } /> ) }
				</fieldset>
				{ [ 'monthly_limit', 'max_tokens' ].map( ( name ) => <Field key={ name } name={ name } schema={ properties[ name ] } value={ settings[ name ] } onChange={ ( v ) => set( { [ name ]: v } ) } /> ) }
				<Button variant="primary" type="submit" isBusy={ busy === 'save' } disabled={ !! busy }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
				{ result( 'save' ) }
			</form>
			<Usage status={ status } limit={ saved.monthly_limit } />
		</div>
	);
}

registerPanel( 'ai', Panel );
