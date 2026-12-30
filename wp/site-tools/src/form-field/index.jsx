/* @jsxRuntime classic */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, RichText, store as blockEditorStore, useBlockProps } from '@wordpress/block-editor';
import { BaseControl, Button, CheckboxControl, Flex, Notice, PanelBody, SelectControl, TextControl, ToggleControl } from '@wordpress/components';
import { useRegistry, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import metadata from './block.json';

const TYPES = {
	text: __( 'Text', 'liteforge-site-tools' ),
	email: __( 'Email address', 'liteforge-site-tools' ),
	tel: __( 'Phone number', 'liteforge-site-tools' ),
	url: __( 'Web address', 'liteforge-site-tools' ),
	number: __( 'Number', 'liteforge-site-tools' ),
	date: __( 'Date', 'liteforge-site-tools' ),
	time: __( 'Time', 'liteforge-site-tools' ),
	textarea: __( 'Long text', 'liteforge-site-tools' ),
	select: __( 'Dropdown', 'liteforge-site-tools' ),
	radio: __( 'Radio buttons', 'liteforge-site-tools' ),
	checkbox: __( 'Single checkbox', 'liteforge-site-tools' ),
	'checkbox-group': __( 'Checkboxes', 'liteforge-site-tools' ),
	file: __( 'File', 'liteforge-site-tools' ),
	hidden: __( 'Hidden value', 'liteforge-site-tools' ),
};
const OPTION_TYPES = [ 'select', 'radio', 'checkbox-group' ];
const TEXT_TYPES = [ 'text', 'email', 'tel', 'url' ];
const RANGE_TYPES = [ 'number', 'date', 'time' ];
const FORMATS = [ 'core/bold', 'core/italic', 'core/link' ];

const plainText = ( html ) => new window.DOMParser().parseFromString( html, 'text/html' ).body.textContent;

/** Mirrors Definition::field_name() so the panel shows the name visitors will send. */
function sentName( { name, label, fieldType } ) {
	const clean = name.replace( /[^A-Za-z0-9_-]+/g, '_' ).replace( /^_+|_+$/g, '' );
	const result = clean || plainText( label ).normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-+|-+$/g, '' ) || fieldType;
	return /^(action|rest_route|lfst_.*)$/i.test( result ) ? `field-${ result }` : result;
}

function siblingNames( editor, clientId ) {
	const form = editor.getBlockParentsByBlockName( clientId, 'liteforge/form', true )[ 0 ];
	return form ? editor.getClientIdsOfDescendants( form ).filter( ( id ) => id !== clientId && editor.getBlockName( id ) === metadata.name ).map( ( id ) => sentName( editor.getBlockAttributes( id ) ) ) : [];
}

function Options( { options, multiple, onChange } ) {
	const update = ( i, change ) => onChange( options.map( ( o, j ) => {
		if ( i === j ) return { ...o, ...change };
		return change.selected && ! multiple ? { ...o, selected: false } : o;
	} ) );
	return (
		<BaseControl __nextHasNoMarginBottom help={ __( 'The value is what identifies an answer. Tick an option to select it at the start.', 'liteforge-site-tools' ) }>
			<BaseControl.VisualLabel>{ __( 'Options', 'liteforge-site-tools' ) }</BaseControl.VisualLabel>
			{ options.map( ( option, i ) => (
				<Flex key={ i } align="flex-end" gap={ 2 } style={ { marginBottom: 8 } }>
					<CheckboxControl __nextHasNoMarginBottom aria-label={ __( 'Selected at the start', 'liteforge-site-tools' ) } checked={ !! option.selected } onChange={ ( v ) => update( i, { selected: v } ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Label', 'liteforge-site-tools' ) } value={ option.label } onChange={ ( v ) => update( i, option.value === option.label ? { label: v, value: v } : { label: v } ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Value', 'liteforge-site-tools' ) } value={ option.value } onChange={ ( v ) => update( i, { value: v } ) } />
					<Button size="compact" icon="trash" label={ sprintf( /* translators: %s: option label. */ __( 'Remove %s', 'liteforge-site-tools' ), option.label ) } onClick={ () => onChange( options.filter( ( _, j ) => j !== i ) ) } />
				</Flex>
			) ) }
			<Button __next40pxDefaultSize variant="secondary" onClick={ () => onChange( [ ...options, { label: '', value: '', selected: false } ] ) }>{ __( 'Add option', 'liteforge-site-tools' ) }</Button>
		</BaseControl>
	);
}

/** Shows the control as visitors see it, without letting it take focus or change. */
function Preview( { attributes: a } ) {
	const still = { tabIndex: -1, onMouseDown: ( e ) => e.preventDefault() };
	const text = { ...still, readOnly: true, value: a.defaultValue, placeholder: a.placeholder || undefined };
	switch ( a.fieldType ) {
		case 'textarea':
			return <textarea { ...text } rows={ a.rows || undefined } />;
		case 'select': {
			const chosen = a.options.find( ( o ) => o.selected ) || a.options.find( ( o ) => o.value === a.defaultValue ) || a.options[ 0 ];
			return <select { ...still } value={ chosen?.value ?? '' } onChange={ () => {} }>{ a.options.map( ( o, i ) => <option key={ i } value={ o.value }>{ plainText( o.label ) }</option> ) }</select>;
		}
		case 'checkbox':
			return <input { ...still } type="checkbox" readOnly checked={ a.options.some( ( o ) => o.selected ) } />;
		case 'file':
			return <input { ...still } type="file" onClick={ ( e ) => e.preventDefault() } />;
		default:
			return <input { ...text } type={ a.fieldType } />;
	}
}

function Edit( { attributes, setAttributes, clientId, context, isSelected } ) {
	const { fieldType: type, label, help, options, hideLabel } = attributes;
	const set = ( key ) => ( value ) => setAttributes( { [ key ]: value } );
	const current = sentName( attributes );
	const isDuplicate = useSelect( ( select ) => siblingNames( select( blockEditorStore ), clientId ).includes( current ), [ clientId, current ] );
	const registry = useRegistry();

	// A copied field would otherwise overwrite the answer of the first one.
	useEffect( () => {
		const editor = registry.select( blockEditorStore );
		const names = siblingNames( editor, clientId );
		if ( editor.getSettings().isPreviewMode || ! names.includes( current ) ) return;
		let n = 2;
		while ( names.includes( `${ current }-${ n }` ) ) n++;
		setAttributes( { name: `${ current }-${ n }`, fieldId: '' } );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	const text = ( key, title, extra = {} ) => <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ title } value={ attributes[ key ] } onChange={ set( key ) } { ...extra } />;
	const count = ( key, title ) => <TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="number" min={ 1 } label={ title } value={ attributes[ key ] ?? '' } onChange={ ( v ) => setAttributes( { [ key ]: parseInt( v, 10 ) > 0 ? parseInt( v, 10 ) : undefined } ) } />;
	const isSet = type === 'radio' || type === 'checkbox-group';
	const isHidden = type === 'hidden';
	const isText = TEXT_TYPES.includes( type ) || type === 'textarea';
	const isRange = RANGE_TYPES.includes( type );
	const labelProps = { identifier: 'label', value: label, onChange: set( 'label' ), allowedFormats: FORMATS, placeholder: __( 'Add a label', 'liteforge-site-tools' ), 'aria-label': __( 'Label', 'liteforge-site-tools' ), className: hideLabel && ! isSelected ? 'lfst-visually-hidden' : undefined, disableLineBreaks: true };
	const setOption = ( i, v ) => set( 'options' )( options.map( ( o, j ) => ( i === j ? { ...o, label: v, value: o.value === o.label ? plainText( v ) : o.value } : o ) ) );

	let body;
	if ( isHidden ) {
		body = <p>{ sprintf( /* translators: 1: field name, 2: value. */ __( 'Hidden value %1$s: %2$s', 'liteforge-site-tools' ), current, attributes.defaultValue ) }</p>;
	} else if ( isSet ) {
		body = (
			<fieldset>
				<RichText tagName="legend" { ...labelProps } />
				{ options.map( ( o, i ) => (
					<div key={ i } className="lfst-option">
						<input type={ type === 'radio' ? 'radio' : 'checkbox' } tabIndex={ -1 } readOnly checked={ !! o.selected } />
						<RichText tagName="label" identifier={ `option-${ i }` } aria-label={ __( 'Option', 'liteforge-site-tools' ) } placeholder={ __( 'Option', 'liteforge-site-tools' ) } allowedFormats={ FORMATS } disableLineBreaks value={ o.label } onChange={ ( v ) => setOption( i, v ) } />
					</div>
				) ) }
			</fieldset>
		);
	} else {
		body = <><RichText tagName="label" { ...labelProps } /><Preview attributes={ attributes } /></>;
	}

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Field', 'liteforge-site-tools' ) }>
					{ isDuplicate && <Notice status="warning" isDismissible={ false }>{ __( 'Another field in this form has the same name, so only one answer would arrive. Change the name under Advanced.', 'liteforge-site-tools' ) }</Notice> }
					{ ! label && ! isHidden && <Notice status="warning" isDismissible={ false }>{ __( 'Add a label. People using a screen reader need it to know what to enter.', 'liteforge-site-tools' ) }</Notice> }
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Type', 'liteforge-site-tools' ) } value={ type } options={ Object.entries( TYPES ).map( ( [ value, title ] ) => ( { value, label: title } ) ) } onChange={ set( 'fieldType' ) } />
					{ OPTION_TYPES.includes( type ) && <Options options={ options } multiple={ type === 'checkbox-group' } onChange={ set( 'options' ) } /> }
					{ type === 'checkbox' && <ToggleControl __nextHasNoMarginBottom label={ __( 'Ticked at the start', 'liteforge-site-tools' ) } checked={ options.some( ( o ) => o.selected ) } onChange={ ( v ) => setAttributes( { options: v ? [ { label: '', value: '', selected: true } ] : [] } ) } /> }
					{ ! isHidden && <ToggleControl __nextHasNoMarginBottom label={ __( 'Required', 'liteforge-site-tools' ) } checked={ attributes.required } onChange={ set( 'required' ) } /> }
					{ ! isHidden && text( 'help', __( 'Help text', 'liteforge-site-tools' ) ) }
					{ ( isText || type === 'number' ) && text( 'placeholder', __( 'Placeholder', 'liteforge-site-tools' ) ) }
					{ ( isText || isRange ) && text( 'defaultValue', __( 'Starting value', 'liteforge-site-tools' ) ) }
					{ type === 'checkbox' && text( 'defaultValue', __( 'Value when ticked', 'liteforge-site-tools' ) ) }
					{ isHidden && text( 'defaultValue', __( 'Value', 'liteforge-site-tools' ), { help: __( 'Always sent as written here. Visitors cannot change it.', 'liteforge-site-tools' ) } ) }
					{ ! isHidden && <ToggleControl __nextHasNoMarginBottom label={ __( 'Hide the label', 'liteforge-site-tools' ) } help={ __( 'Screen readers still read it.', 'liteforge-site-tools' ) } checked={ hideLabel } onChange={ set( 'hideLabel' ) } /> }
				</PanelBody>
				{ ( isText || isRange || type === 'file' ) && (
					<PanelBody title={ __( 'Limits', 'liteforge-site-tools' ) } initialOpen={ false }>
						{ isRange && text( 'min', type === 'number' ? __( 'Smallest value', 'liteforge-site-tools' ) : __( 'Earliest', 'liteforge-site-tools' ), { type } ) }
						{ isRange && text( 'max', type === 'number' ? __( 'Largest value', 'liteforge-site-tools' ) : __( 'Latest', 'liteforge-site-tools' ), { type } ) }
						{ type === 'number' && text( 'step', __( 'Step', 'liteforge-site-tools' ), { help: __( 'Leave empty for whole numbers, or write any to accept every number.', 'liteforge-site-tools' ) } ) }
						{ isText && count( 'minLength', __( 'Fewest characters', 'liteforge-site-tools' ) ) }
						{ isText && count( 'maxLength', __( 'Most characters', 'liteforge-site-tools' ) ) }
						{ TEXT_TYPES.includes( type ) && text( 'pattern', __( 'Pattern', 'liteforge-site-tools' ), { help: __( 'Optional regular expression. Describe the format in the help text, which is shown when an answer does not match.', 'liteforge-site-tools' ) } ) }
						{ type === 'textarea' && count( 'rows', __( 'Visible lines', 'liteforge-site-tools' ) ) }
						{ type === 'file' && text( 'accept', __( 'Accepted types', 'liteforge-site-tools' ), { help: __( 'For example .pdf,.jpg. Types must also be allowed in the form settings.', 'liteforge-site-tools' ) } ) }
					</PanelBody>
				) }
			</InspectorControls>
			<InspectorControls group="advanced">
				{ text( 'name', __( 'Name', 'liteforge-site-tools' ), { placeholder: current, help: sprintf( /* translators: %s: field name. */ __( 'Sent as %s.', 'liteforge-site-tools' ), current ) } ) }
				{ ! isHidden && text( 'fieldId', __( 'HTML id of the field', 'liteforge-site-tools' ), { placeholder: `${ context[ 'liteforge/formId' ] || 'form' }-${ current }` } ) }
				{ ! isHidden && ! isSet && type !== 'file' && text( 'autocomplete', __( 'Autocomplete', 'liteforge-site-tools' ), { help: __( 'Lets browsers fill the field, for example name, email, tel or postal-code.', 'liteforge-site-tools' ) } ) }
				{ ( isText || isRange || type === 'select' ) && <ToggleControl __nextHasNoMarginBottom label={ __( 'Fill from the page address', 'liteforge-site-tools' ) } help={ sprintf( /* translators: %1$s: field name. */ __( 'Links can end in ?%1$s=value. If WordPress uses that name itself, write ?lfst_%1$s=value.', 'liteforge-site-tools' ), current ) } checked={ attributes.allowPrefill } onChange={ set( 'allowPrefill' ) } /> }
			</InspectorControls>
			<div { ...useBlockProps() }>
				{ body }
				{ help && ! isHidden && <RichText tagName="p" identifier="help" className="lfst-field-help" aria-label={ __( 'Help text', 'liteforge-site-tools' ) } allowedFormats={ FORMATS } value={ help } onChange={ set( 'help' ) } /> }
			</div>
		</>
	);
}

const PRESETS = {
	email: { name: 'email', autocomplete: 'email', label: __( 'Email', 'liteforge-site-tools' ) },
	tel: { name: 'phone', autocomplete: 'tel', label: __( 'Phone', 'liteforge-site-tools' ) },
	textarea: { rows: 5 },
};
const starterOptions = [ 1, 2 ].map( ( n ) => {
	const value = sprintf( /* translators: %d: option number. */ __( 'Option %d', 'liteforge-site-tools' ), n );
	return { label: value, value, selected: false };
} );

registerBlockType( metadata, {
	edit: Edit,
	save: () => null,
	__experimentalLabel: ( { label, fieldType } ) => plainText( label ) || TYPES[ fieldType ],
	variations: Object.entries( TYPES ).map( ( [ fieldType, title ] ) => ( {
		name: fieldType,
		title,
		isDefault: fieldType === 'text',
		scope: [ 'inserter' ],
		attributes: { fieldType, ...PRESETS[ fieldType ], ...( OPTION_TYPES.includes( fieldType ) ? { options: starterOptions } : {} ) },
		isActive: [ 'fieldType' ],
	} ) ),
} );
