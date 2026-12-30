import { Button, SelectControl, TextareaControl, TextControl, ToggleControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { send, useAction } from './api.js';
import { Actions, Card } from './card.jsx';
import { Figures } from './figures.jsx';
import { formOptions, useDraft } from './tags.jsx';

const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const GUESSES = {
	hubspot: { tel: 'phone', name: 'firstname', message: 'message', company: 'company' },
	mailchimp: { name: 'FNAME', tel: 'PHONE' },
	brevo: { name: 'FIRSTNAME' },
};
const HELP = {
	hubspot: __( 'Internal name of the contact property, such as firstname. The email address uses email.', 'liteforge-site-tools' ),
	mailchimp: __( 'Merge tag without stars or bars, such as FNAME. The email address uses email.', 'liteforge-site-tools' ),
	brevo: __( 'Contact attribute in capitals, such as FIRSTNAME. It must exist in Brevo. The email address uses email.', 'liteforge-site-tools' ),
	webhook: __( 'Name of the value in the message.', 'liteforge-site-tools' ),
};

/** Starts with an email field and names we can recognise. Everything else is left for the owner to add. */
function suggest( service, form ) {
	if ( service === 'webhook' ) return form.fields.map( ( f ) => ( { field: f.name, target: f.name } ) );
	const rows = [];
	for ( const f of form.fields ) {
		const target = f.type === 'email' ? 'email' : GUESSES[ service ][ f.type ] || GUESSES[ service ][ f.name.toLowerCase() ];
		if ( target && ! rows.some( ( r ) => r.target === target ) ) rows.push( { field: f.name, target } );
	}
	return rows;
}

function KeyField( { card, action, onSaved } ) {
	const { key } = card;
	const [ value, setValue ] = useState( '' );
	const [ editing, setEditing ] = useState( false );
	const [ visible, setVisible ] = useState( false );
	const isWebhook = card.id === 'webhook';
	if ( key.state === 'constant' ) {
		return <p className="lfst-connection-key">{ /* translators: 1: constant name, 2: last characters of the key. */ sprintf( __( 'The key is set by %1$s in wp-config.php%2$s. To disconnect, remove that line.', 'liteforge-site-tools' ), key.constant, key.last4 ? ` (••••${ key.last4 })` : '' ) } { key.note }</p>;
	}
	if ( key.state === 'saved' && ! editing ) {
		return (
			<div className="lfst-connection-actions lfst-connection-key">
				<span>{ key.last4 ? <>{ __( 'Saved key:', 'liteforge-site-tools' ) } <code>••••{ key.last4 }</code></> : __( 'A key is saved.', 'liteforge-site-tools' ) } { key.note && <code>{ key.note }</code> }</span>
				<Button variant="secondary" onClick={ () => setEditing( true ) }>{ __( 'Replace key', 'liteforge-site-tools' ) }</Button>
			</div>
		);
	}
	const save = () => action.run( 'key', async () => {
		const status = await send( 'connections/key', { id: card.id, value } );
		setValue( '' );
		setEditing( false );
		setVisible( false );
		onSaved( status );
		return __( 'Key saved.', 'liteforge-site-tools' );
	} );
	const create = () => {
		setValue( Array.from( crypto.getRandomValues( new Uint8Array( 24 ) ), ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' ) );
		setVisible( true );
	};
	const props = { label: key.label, value, onChange: setValue, placeholder: key.example, spellCheck: false, autoComplete: 'new-password' };
	return (
		<div className="lfst-connection-rows">
			{ card.id === 'google'
				? <TextareaControl __nextHasNoMarginBottom rows={ 5 } { ...props } />
				: <TextControl { ...field } { ...props } type={ visible ? 'text' : 'password' } /> }
			{ visible && <p>{ __( 'Copy this secret into the other service now. After you save it, only its last four characters are shown.', 'liteforge-site-tools' ) }</p> }
			<div className="lfst-connection-actions">
				<Button variant="primary" onClick={ save } disabled={ ! value.trim() || !! action.busy } isBusy={ action.busy === 'key' }>{ __( 'Save key', 'liteforge-site-tools' ) }</Button>
				{ isWebhook && <Button variant="secondary" onClick={ create }>{ __( 'Create a secret', 'liteforge-site-tools' ) }</Button> }
				{ editing && <Button variant="tertiary" onClick={ () => { setEditing( false ); setValue( '' ); } }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button> }
			</div>
			<p className="description">{ /* translators: %s: constant name. */ sprintf( __( 'You can also set %s in wp-config.php. It is used instead of a key saved here.', 'liteforge-site-tools' ), key.constant ) }</p>
		</div>
	);
}

function Mapping( { service, mapping, forms, index, onChange, onRemove } ) {
	const form = forms.find( ( f ) => f.id === mapping.form );
	const boxes = form ? form.fields.filter( ( f ) => f.type === 'checkbox' ) : [];
	const fields = form ? form.fields : [];
	const setRow = ( i, values ) => onChange( { fields: mapping.fields.map( ( r, n ) => ( n === i ? { ...r, ...values } : r ) ) } );
	const named = ( current ) => [
		{ value: '', label: __( 'Choose an answer', 'liteforge-site-tools' ) },
		...fields.map( ( f ) => ( { value: f.name, label: f.label } ) ),
		...( current && ! fields.some( ( f ) => f.name === current ) ? [ { value: current, label: current } ] : [] ),
	];
	return (
		<fieldset className="lfst-connection-rows">
			<legend>{ /* translators: %d: position in the list. */ sprintf( __( 'Form %d', 'liteforge-site-tools' ), index + 1 ) }</legend>
			<SelectControl { ...field } label={ __( 'Form', 'liteforge-site-tools' ) } value={ mapping.form } options={ formOptions( forms, mapping.form, __( 'Choose a form', 'liteforge-site-tools' ) ) } onChange={ ( id ) => {
				const next = forms.find( ( f ) => f.id === id );
				onChange( { form: id, consent: '', fields: next ? suggest( service, next ) : [] } );
			} } />
			{ mapping.form && <>
				<SelectControl
					{ ...field }
					label={ __( 'How people agree', 'liteforge-site-tools' ) }
					help={ boxes.length ? __( 'With a checkbox, nothing is sent unless it is ticked.', 'liteforge-site-tools' ) : __( 'This form has no checkbox. Add one that asks for permission, unless the form is only for this purpose.', 'liteforge-site-tools' ) }
					value={ mapping.consent }
					options={ [
						{ value: '', label: __( 'Choose', 'liteforge-site-tools' ) },
						/* translators: %s: field label. */
						...boxes.map( ( f ) => ( { value: f.name, label: sprintf( __( 'They tick: %s', 'liteforge-site-tools' ), f.label ) } ) ),
						{ value: '*', label: __( 'By sending the form, which says so clearly', 'liteforge-site-tools' ) },
					] }
					onChange={ ( consent ) => onChange( { consent } ) }
				/>
				{ mapping.fields.map( ( row, i ) => (
					<div className="lfst-connection-row" key={ i }>
						<SelectControl { ...field } label={ __( 'Answer', 'liteforge-site-tools' ) } value={ row.field } options={ named( row.field ) } onChange={ ( v ) => setRow( i, { field: v } ) } />
						<TextControl { ...field } label={ __( 'Name there', 'liteforge-site-tools' ) } value={ row.target } onChange={ ( v ) => setRow( i, { target: v } ) } spellCheck={ false } />
						<Button variant="tertiary" isDestructive onClick={ () => onChange( { fields: mapping.fields.filter( ( _, n ) => n !== i ) } ) } aria-label={ /* translators: %s: field name. */ sprintf( __( 'Remove answer %s', 'liteforge-site-tools' ), row.field || i + 1 ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button>
					</div>
				) ) }
				<p className="description">{ HELP[ service ] }</p>
			</> }
			<div className="lfst-connection-actions">
				{ mapping.form && <Button variant="secondary" onClick={ () => onChange( { fields: [ ...mapping.fields, { field: '', target: '' } ] } ) }>{ __( 'Add an answer', 'liteforge-site-tools' ) }</Button> }
				<Button variant="tertiary" isDestructive onClick={ onRemove }>{ __( 'Remove this form', 'liteforge-site-tools' ) }</Button>
			</div>
		</fieldset>
	);
}

/** A list from the service when Test has loaded it, and a plain field before that. */
function Choice( { label, help, value, choices, onChange } ) {
	if ( ! choices?.length ) return <TextControl { ...field } label={ label } help={ help } value={ value } onChange={ onChange } spellCheck={ false } />;
	const known = choices.some( ( c ) => c.value === value );
	return <SelectControl { ...field } label={ label } value={ value } options={ [ { value: '', label: __( 'Choose', 'liteforge-site-tools' ) }, ...( value && ! known ? [ { value, label: value } ] : [] ), ...choices ] } onChange={ onChange } />;
}

function Options( { service, values, change, choices } ) {
	const number = ( key ) => ( v ) => change( { [ key ]: parseInt( v, 10 ) || 0 } );
	const press = __( 'Press Test to choose from a list.', 'liteforge-site-tools' );
	switch ( service ) {
		case 'hubspot':
			return <ToggleControl __nextHasNoMarginBottom label={ __( 'Update contacts that already exist', 'liteforge-site-tools' ) } help={ __( 'When off, only new contacts are created.', 'liteforge-site-tools' ) } checked={ values.update_existing } onChange={ ( v ) => change( { update_existing: v } ) } />;
		case 'mailchimp':
			return <>
				<Choice label={ __( 'Audience ID', 'liteforge-site-tools' ) } help={ press } value={ values.list } choices={ choices } onChange={ ( list ) => change( { list } ) } />
				<ToggleControl __nextHasNoMarginBottom label={ __( 'Ask people to confirm by email', 'liteforge-site-tools' ) } help={ __( 'Mailchimp sends the message. Until they confirm, they are not subscribed.', 'liteforge-site-tools' ) } checked={ values.double_opt_in } onChange={ ( v ) => change( { double_opt_in: v } ) } />
			</>;
		case 'brevo':
			return <>
				<Choice label={ __( 'List ID', 'liteforge-site-tools' ) } help={ press } value={ values.list ? String( values.list ) : '' } choices={ choices } onChange={ number( 'list' ) } />
				<ToggleControl __nextHasNoMarginBottom label={ __( 'Ask people to confirm by email', 'liteforge-site-tools' ) } help={ __( 'Needs an active double opt-in template in Brevo.', 'liteforge-site-tools' ) } checked={ values.double_opt_in } onChange={ ( v ) => change( { double_opt_in: v } ) } />
				{ values.double_opt_in && <>
					<TextControl { ...field } label={ __( 'Template ID', 'liteforge-site-tools' ) } inputMode="numeric" value={ values.template || '' } onChange={ number( 'template' ) } />
					<TextControl { ...field } type="url" label={ __( 'Page to show after confirming', 'liteforge-site-tools' ) } value={ values.redirect } onChange={ ( redirect ) => change( { redirect } ) } />
				</> }
			</>;
		case 'webhook':
			return <TextControl { ...field } type="url" label={ __( 'Webhook address', 'liteforge-site-tools' ) } help={ __( 'Must start with https://. Private networks and redirects are refused.', 'liteforge-site-tools' ) } value={ values.url } onChange={ ( url ) => change( { url } ) } autoComplete="off" spellCheck={ false } />;
		case 'google':
			return <>
				<Choice label={ __( 'Search Console property', 'liteforge-site-tools' ) } help={ press } value={ values.site } choices={ choices } onChange={ ( site ) => change( { site } ) } />
				<TextControl { ...field } label={ __( 'Analytics property ID', 'liteforge-site-tools' ) } help={ __( 'A number, in Google Analytics under Admin, Property details. Leave empty if you do not use Analytics.', 'liteforge-site-tools' ) } inputMode="numeric" value={ values.property } onChange={ ( property ) => change( { property } ) } />
			</>;
	}
	return null;
}

export function ServiceCard( { card, settings, status, setStatus, saveSettings, disconnect } ) {
	const action = useAction();
	const service = card.id;
	const receives = service !== 'google';
	const [ choices, setChoices ] = useState( [] );
	const [ draft, change ] = useDraft( { values: settings[ service ], forms: settings.forms.filter( ( m ) => m.service === service ) } );
	const setForm = ( i, values ) => change( { forms: draft.forms.map( ( m, n ) => ( n === i ? { ...m, ...values } : m ) ) } );
	const hasKey = [ 'saved', 'constant' ].includes( card.key.state );
	const save = () => action.run( 'save', () => saveSettings( { [ service ]: draft.values, forms: [ ...settings.forms.filter( ( m ) => m.service !== service ), ...draft.forms ] } ) );
	const test = () => action.run( 'test', async () => {
		const result = await send( 'connections/test', { id: service } );
		setChoices( result.choices || [] );
		return result.message;
	} );
	return (
		<Card card={ card } action={ action }>
			<KeyField card={ card } action={ action } onSaved={ setStatus } />
			{ hasKey && <>
				<Options service={ service } values={ draft.values } change={ ( v ) => change( { values: { ...draft.values, ...v } } ) } choices={ choices } />
				{ receives && draft.forms.map( ( m, i ) => <Mapping key={ i } index={ i } service={ service } mapping={ m } forms={ status.forms } onChange={ ( v ) => setForm( i, v ) } onRemove={ () => change( { forms: draft.forms.filter( ( _, n ) => n !== i ) } ) } /> ) }
				{ receives && ( status.forms.length
					? <Button variant="secondary" onClick={ () => change( { forms: [ ...draft.forms, { service, form: '', consent: '', fields: [] } ] } ) }>{ __( 'Connect a form', 'liteforge-site-tools' ) }</Button>
					: <p>{ status.formsOn ? __( 'No form was found on this site. Add one first.', 'liteforge-site-tools' ) : __( 'The Forms feature is off. Switch it on under Features to send messages from here.', 'liteforge-site-tools' ) }</p> ) }
			</> }
			<Actions card={ card } action={ action } hasTrash={ status.trashOn } onSave={ hasKey ? save : null } onTest={ hasKey ? test : null } canDisconnect={ card.key.state === 'saved' || card.key.state === 'locked' || settings.forms.some( ( m ) => m.service === service ) } onDisconnect={ () => action.run( 'disconnect', () => { setChoices( [] ); return disconnect( service ); } ) } />
			{ service === 'google' && card.state === 'on' && <Figures key={ JSON.stringify( settings.google ) } /> }
		</Card>
	);
}
