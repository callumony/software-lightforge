/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

const { Field, registerPanel } = window.lfst;

function Recipients( { list, onChange } ) {
	const update = ( i, change ) => onChange( list.map( ( r, j ) => ( i === j ? { ...r, ...change } : r ) ) );
	return (
		<fieldset className="lfst-field">
			<legend>{ __( 'Recipients', 'liteforge-site-tools' ) }</legend>
			<p className="description">{ __( 'Forms refer to a recipient by key, so addresses never appear in your pages. Forms set to the default recipient use the entry with the key "default", or else the first one.', 'liteforge-site-tools' ) }</p>
			{ list.map( ( r, i ) => (
				<div className="lfst-recipient" key={ i }>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name', 'liteforge-site-tools' ) } value={ r.label } onChange={ ( v ) => update( i, { label: v } ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="email" label={ __( 'Email address', 'liteforge-site-tools' ) } value={ r.email } onChange={ ( v ) => update( i, { email: v } ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Key', 'liteforge-site-tools' ) } value={ r.key } onChange={ ( v ) => update( i, { key: v } ) } />
					<Button icon="trash" label={ sprintf( /* translators: %s: recipient name. */ __( 'Remove %s', 'liteforge-site-tools' ), r.label || r.key ) } onClick={ () => onChange( list.filter( ( _, j ) => j !== i ) ) } />
				</div>
			) ) }
			<Button __next40pxDefaultSize variant="secondary" onClick={ () => onChange( [ ...list, { key: list.length ? `recipient-${ list.length + 1 }` : 'default', label: '', email: '' } ] ) }>{ __( 'Add recipient', 'liteforge-site-tools' ) }</Button>
		</fieldset>
	);
}

function Delivery( { status, saved } ) {
	const [ key, setKey ] = useState( saved[ 0 ]?.key );
	const [ result, setResult ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const target = saved.find( ( r ) => r.key === key ) || saved[ 0 ];
	const test = async () => {
		setBusy( true );
		setResult( null );
		try {
			await apiFetch( { path: '/liteforge/v1/forms/test', method: 'POST', data: { key: target.key } } );
			setResult( { status: 'success', text: sprintf( /* translators: %s: email address. */ __( 'WordPress handed the message to your mail server. Check that it arrives at %s, and look in the spam folder.', 'liteforge-site-tools' ), target.email ) } );
		} catch ( e ) {
			setResult( { status: 'error', text: e.message } );
		}
		setBusy( false );
	};
	return (
		<>
			{ ! status.recipient && ! status.hasAdapter && <Notice status="error" isDismissible={ false }>{ __( 'Delivery is not configured. Visitors who send a form get an error message. Add a recipient below and save.', 'liteforge-site-tools' ) }</Notice> }
			{ status.lastFailure && <Notice status="warning" isDismissible={ false }>{ sprintf( /* translators: 1: date and time, 2: reason. */ __( 'The latest message could not be delivered (%1$s): %2$s', 'liteforge-site-tools' ), new Date( status.lastFailure.time * 1000 ).toLocaleString(), status.lastFailure.reason ) }</Notice> }
			{ target && (
				<div className="lfst-recipient">
					{ saved.length > 1 && <SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Send a test to', 'liteforge-site-tools' ) } value={ target.key } options={ saved.map( ( r ) => ( { value: r.key, label: r.label || r.email } ) ) } onChange={ setKey } /> }
					<Button __next40pxDefaultSize variant="secondary" isBusy={ busy } disabled={ busy } onClick={ test }>{ __( 'Send test message', 'liteforge-site-tools' ) }</Button>
				</div>
			) }
			{ result && <Notice status={ result.status } onRemove={ () => setResult( null ) }>{ result.text }</Notice> }
		</>
	);
}

function Entries( { counts, exportUrl, trash, onChange } ) {
	const forms = Object.keys( counts );
	const [ form, setForm ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const load = useCallback( () => apiFetch( { path: addQueryArgs( '/liteforge/v1/forms/entries', { form, page } ) } ).then( setData, ( e ) => setError( e.message ) ), [ form, page ] );
	useEffect( () => { load(); }, [ load ] );
	const remove = async ( id ) => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( trash ? __( 'Move this message and its files to the trash? You can restore it from there.', 'liteforge-site-tools' ) : __( 'Delete this message and its files? This cannot be undone.', 'liteforge-site-tools' ) ) ) return;
		try {
			await apiFetch( { path: `/liteforge/v1/forms/entries/${ id }`, method: 'DELETE' } );
		} catch ( e ) {
			setError( e.message );
		}
		if ( data.entries.length === 1 && page > 1 ) setPage( page - 1 );
		else load();
		onChange();
	};
	if ( ! forms.length ) return <p>{ __( 'No stored messages. Messages are stored only by forms with that setting switched on.', 'liteforge-site-tools' ) }</p>;
	return (
		<>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<div className="lfst-recipient">
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Form', 'liteforge-site-tools' ) } value={ form } options={ [ { value: '', label: __( 'All forms', 'liteforge-site-tools' ) }, ...forms.map( ( f ) => ( { value: f, label: `${ f } (${ counts[ f ] })` } ) ) ] } onChange={ ( v ) => { setForm( v ); setPage( 1 ); } } />
				<Button __next40pxDefaultSize variant="secondary" href={ addQueryArgs( exportUrl, { form } ) }>{ __( 'Export CSV', 'liteforge-site-tools' ) }</Button>
			</div>
			<table className="widefat striped lfst-entries">
				<thead><tr><th scope="col">{ __( 'Sent', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Message', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Delivered', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Actions', 'liteforge-site-tools' ) }</th></tr></thead>
				<tbody>
					{ data?.entries.map( ( e ) => (
						<tr key={ e.id }>
							<td>{ e.date }<br />{ e.page || e.formId }</td>
							<td>
								<dl>{ e.data.map( ( row, i ) => <div key={ i }><dt>{ row.label }</dt><dd>{ row.url ? <a href={ row.url }>{ row.value }</a> : row.value }</dd></div> ) }</dl>
							</td>
							<td>{ e.delivered ? __( 'Yes', 'liteforge-site-tools' ) : __( 'No, email failed', 'liteforge-site-tools' ) }</td>
							<td><Button variant="link" isDestructive onClick={ () => remove( e.id ) } aria-label={ sprintf( /* translators: %s: date. */ __( 'Delete message from %s', 'liteforge-site-tools' ), e.date ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button></td>
						</tr>
					) ) }
				</tbody>
			</table>
			{ data?.pages > 1 && (
				<div className="lfst-recipient">
					<Button variant="secondary" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>{ __( 'Newer', 'liteforge-site-tools' ) }</Button>
					<span>{ sprintf( /* translators: 1: current page, 2: number of pages. */ __( 'Page %1$d of %2$d', 'liteforge-site-tools' ), page, data.pages ) }</span>
					<Button variant="secondary" disabled={ page >= data.pages } onClick={ () => setPage( page + 1 ) }>{ __( 'Older', 'liteforge-site-tools' ) }</Button>
				</div>
			) }
		</>
	);
}

function Panel( { module, settings, setSettings, save, saving } ) {
	const [ status, setStatus ] = useState( null );
	const [ saved, setSaved ] = useState( settings.recipients );
	const refresh = () => apiFetch( { path: '/liteforge/v1/forms/status' } ).then( setStatus, () => {} );
	useEffect( () => { refresh(); }, [] );
	const submit = async ( e ) => {
		e.preventDefault();
		await save();
		// Read back what was stored, because a rejected list must not be offered for a test.
		const stored = await apiFetch( { path: `/liteforge/v1/settings/${ module.id }` } );
		setSaved( stored.recipients );
		refresh();
	};
	const properties = Object.entries( module.schema.properties ).filter( ( [ key ] ) => key !== 'recipients' );
	return (
		<>
			{ status && <Delivery key={ saved.length } status={ status } saved={ saved } /> }
			<form className="lfst-form" onSubmit={ submit }>
				<Recipients list={ settings.recipients } onChange={ ( v ) => setSettings( { ...settings, recipients: v } ) } />
				{ properties.map( ( [ key, schema ] ) => <Field key={ key } name={ key } schema={ schema } value={ settings[ key ] } onChange={ ( v ) => setSettings( { ...settings, [ key ]: v } ) } /> ) }
				<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
			</form>
			<h2>{ __( 'Stored messages', 'liteforge-site-tools' ) }</h2>
			{ status && <Entries key={ Object.keys( status.counts ).join() } counts={ status.counts } exportUrl={ status.exportUrl } trash={ status.trash } onChange={ refresh } /> }
		</>
	);
}

registerPanel( 'forms', Panel );
