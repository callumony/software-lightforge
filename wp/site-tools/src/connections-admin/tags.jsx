import { Button, RadioControl, SelectControl, TextareaControl, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { send, useAction } from './api.js';
import { Actions, Card } from './card.jsx';

const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
const TRIGGERS = [
	{ value: 'form', label: __( 'A form is sent', 'liteforge-site-tools' ) },
	{ value: 'phone', label: __( 'A phone link is clicked', 'liteforge-site-tools' ) },
	{ value: 'email', label: __( 'An email link is clicked', 'liteforge-site-tools' ) },
	{ value: 'download', label: __( 'A file is downloaded', 'liteforge-site-tools' ) },
	{ value: 'class', label: __( 'A button with a CSS class is clicked', 'liteforge-site-tools' ) },
];

function Conversions( { card, events, onChange, forms } ) {
	const { title, example, choices } = card.target;
	const set = ( i, values ) => onChange( events.map( ( e, n ) => ( n === i ? { ...e, ...values } : e ) ) );
	return (
		<fieldset className="lfst-connection-rows">
			<legend>{ __( 'Conversions', 'liteforge-site-tools' ) }</legend>
			<p>{ __( 'Only the fact that it happened is sent, never what someone typed.', 'liteforge-site-tools' ) }</p>
			{ events.map( ( e, i ) => (
				<div className="lfst-connection-row" key={ i }>
					<SelectControl { ...field } label={ __( 'When', 'liteforge-site-tools' ) } value={ e.trigger } options={ TRIGGERS } onChange={ ( trigger ) => set( i, { trigger, match: '' } ) } />
					{ e.trigger === 'form' && <SelectControl { ...field } label={ __( 'Form', 'liteforge-site-tools' ) } value={ e.match } options={ formOptions( forms, e.match, __( 'Any form', 'liteforge-site-tools' ) ) } onChange={ ( match ) => set( i, { match } ) } /> }
					{ e.trigger === 'class' && <TextControl { ...field } label={ __( 'CSS class', 'liteforge-site-tools' ) } placeholder="book-now" value={ e.match } onChange={ ( match ) => set( i, { match } ) } /> }
					{ choices
						? <SelectControl { ...field } label={ title } value={ e.target } options={ choices.map( ( c ) => ( { value: c, label: c } ) ) } onChange={ ( target ) => set( i, { target } ) } />
						: <TextControl { ...field } label={ title } placeholder={ example } value={ e.target } onChange={ ( target ) => set( i, { target } ) } /> }
					<Button variant="tertiary" isDestructive onClick={ () => onChange( events.filter( ( _, n ) => n !== i ) ) } aria-label={ /* translators: %d: position in the list. */ sprintf( __( 'Remove conversion %d', 'liteforge-site-tools' ), i + 1 ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button>
				</div>
			) ) }
			<Button variant="secondary" onClick={ () => onChange( [ ...events, { platform: card.id, trigger: 'form', match: '', target: choices ? choices[ 0 ] : '' } ] ) }>{ __( 'Add a conversion', 'liteforge-site-tools' ) }</Button>
		</fieldset>
	);
}

/** Forms for a list, keeping a saved one that no longer exists so that saving does not change it silently. */
export function formOptions( forms, current, empty ) {
	const options = forms.map( ( f ) => ( { value: f.id, label: `${ f.title } (${ f.id })` } ) );
	if ( current && ! forms.some( ( f ) => f.id === current ) ) {
		/* translators: %s: form identifier. */
		options.push( { value: current, label: sprintf( __( '%s (not found)', 'liteforge-site-tools' ), current ) } );
	}
	return [ { value: '', label: empty }, ...options ];
}

/** Local copy of saved values that follows them when they change. */
export function useDraft( saved ) {
	const [ draft, setDraft ] = useState( saved );
	const key = JSON.stringify( saved );
	useEffect( () => setDraft( saved ), [ key ] ); // eslint-disable-line react-hooks/exhaustive-deps
	return [ draft, ( values ) => setDraft( ( d ) => ( { ...d, ...values } ) ) ];
}

export function TagCard( { card, settings, status, saveSettings, disconnect } ) {
	const action = useAction();
	// A platform added by a later version is not in settings saved before it.
	const tag = settings.tags[ card.id ] || { id: '', via: '' };
	const [ draft, change ] = useDraft( { ...tag, events: settings.events.filter( ( e ) => e.platform === card.id ) } );
	const saved = tag.id !== '' || settings.events.some( ( e ) => e.platform === card.id );
	const save = () => action.run( 'save', () => saveSettings( {
		tags: { ...settings.tags, [ card.id ]: { id: draft.id, via: draft.via } },
		events: [ ...settings.events.filter( ( e ) => e.platform !== card.id ), ...draft.events ],
	} ) );
	return (
		<Card card={ card } action={ action }>
			<TextControl { ...field } label={ __( 'ID or whole code', 'liteforge-site-tools' ) } help={ /* translators: %s: example. */ sprintf( __( 'For example %s. If you paste the whole code, only the ID is kept.', 'liteforge-site-tools' ), card.example ) } value={ draft.id } onChange={ ( id ) => change( { id } ) } autoComplete="off" spellCheck={ false } />
			{ ( status.gtm || draft.via === 'gtm' ) && (
				<RadioControl
					label={ __( 'Who loads this tag', 'liteforge-site-tools' ) }
					help={ __( 'Google Tag Manager is active on this site. If your container has the same tag, choose Google Tag Manager here. Loading it twice counts every visit and conversion twice.', 'liteforge-site-tools' ) }
					selected={ draft.via }
					options={ [ { value: 'site', label: __( 'This screen. The tag is not in my container.', 'liteforge-site-tools' ) }, { value: 'gtm', label: __( 'Google Tag Manager', 'liteforge-site-tools' ) } ] }
					onChange={ ( via ) => change( { via } ) }
				/>
			) }
			{ draft.via !== 'gtm' && <Conversions card={ card } events={ draft.events } forms={ status.forms } onChange={ ( events ) => change( { events } ) } /> }
			<p>{ __( 'This tag runs in the browser of your visitors, so it cannot be tested from here.', 'liteforge-site-tools' ) } { card.check }</p>
			<Actions card={ card } action={ action } hasTrash={ status.trashOn } onSave={ save } canDisconnect={ saved } onDisconnect={ () => action.run( 'disconnect', () => disconnect( card.id ) ) } />
		</Card>
	);
}

export function VerifyCard( { card, settings, status, saveSettings, disconnect } ) {
	const action = useAction();
	const id = card.id.slice( 7 );
	const tokens = settings.verification[ id ] || [];
	const [ draft, change ] = useDraft( { text: tokens.join( '\n' ) } );
	const save = () => action.run( 'save', () => saveSettings( { verification: { ...settings.verification, [ id ]: draft.text.split( '\n' ).filter( ( t ) => t.trim() ) } } ) );
	return (
		<Card card={ card } action={ action }>
			<TextareaControl __nextHasNoMarginBottom rows={ 2 } label={ __( 'Meta tag or code', 'liteforge-site-tools' ) } help={ __( 'One per line. Several people can each have their own.', 'liteforge-site-tools' ) } placeholder={ card.example } value={ draft.text } onChange={ ( text ) => change( { text } ) } spellCheck={ false } />
			<Actions card={ card } action={ action } hasTrash={ status.trashOn } onSave={ save } onTest={ tokens.length ? () => action.run( 'test', () => send( 'connections/test', { id: card.id } ).then( ( r ) => r.message ) ) : null } canDisconnect={ tokens.length > 0 } onDisconnect={ () => action.run( 'disconnect', () => disconnect( card.id ) ) } />
		</Card>
	);
}
