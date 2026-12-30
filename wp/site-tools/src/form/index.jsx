/* @jsxRuntime classic */
import { registerBlockType } from '@wordpress/blocks';
import { InnerBlocks, InspectorControls, store as blockEditorStore, useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import { Notice, PanelBody, SelectControl, TextareaControl, TextControl, ToggleControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { useDispatch, useRegistry } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import metadata from './block.json';

const TEMPLATE = [
	[ 'liteforge/form-field', { fieldType: 'text', name: 'name', label: __( 'Name', 'liteforge-site-tools' ), autocomplete: 'name', required: true } ],
	[ 'liteforge/form-field', { fieldType: 'email', name: 'email', label: __( 'Email', 'liteforge-site-tools' ), autocomplete: 'email', required: true } ],
	[ 'liteforge/form-field', { fieldType: 'textarea', name: 'message', label: __( 'Message', 'liteforge-site-tools' ), rows: 5, required: true } ],
	[ 'liteforge/form-submit', { className: 'wp-element-button' } ],
];

const newId = () => `form-${ Array.from( window.crypto.getRandomValues( new Uint8Array( 8 ) ), ( n ) => ( n % 36 ).toString( 36 ) ).join( '' ) }`;

let recipientsRequest;
const loadRecipients = () => {
	recipientsRequest = recipientsRequest || apiFetch( { path: '/liteforge/v1/forms/recipients' } ).catch( ( e ) => { recipientsRequest = null; throw e; } );
	return recipientsRequest;
};

/**
 * Gives a new or copied form its own identifier. It runs only when a block appears, so the copy changes and the
 * original keeps the identifier its stored messages refer to.
 */
function useUniqueFormId( clientId, formId, setAttributes ) {
	const registry = useRegistry();
	const { __unstableMarkNextChangeAsNotPersistent: markNotPersistent } = useDispatch( blockEditorStore );
	useEffect( () => {
		const editor = registry.select( blockEditorStore );
		// Two uses of one synced pattern share a saved form, so they must share its identifier.
		if ( editor.getSettings().isPreviewMode || ( formId && editor.getBlockParentsByBlockName( clientId, 'core/block' ).length ) ) return;
		const taken = editor.getClientIdsWithDescendants().some( ( id ) => id !== clientId && editor.getBlockName( id ) === metadata.name && editor.getBlockAttributes( id ).formId === formId );
		if ( ! formId || taken ) {
			markNotPersistent();
			setAttributes( { formId: newId() } );
		}
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps
}

function Edit( { attributes, setAttributes, clientId } ) {
	const { formId, successMessage, errorMessage, recipient, subject, redirect, storeEntries } = attributes;
	const [ recipients, setRecipients ] = useState( null );
	useUniqueFormId( clientId, formId, setAttributes );
	useEffect( () => { loadRecipients().then( setRecipients, () => {} ); }, [] );

	const blockProps = useBlockProps( { onSubmit: ( e ) => e.preventDefault() } );
	const { children, ...innerProps } = useInnerBlocksProps( blockProps, { template: TEMPLATE, templateLock: false } );
	const known = recipients && ( recipients.some( ( r ) => r.key === recipient ) || ( recipient === 'default' && recipients.length > 0 ) );
	const options = [ { value: 'default', label: __( 'Default recipient', 'liteforge-site-tools' ) }, ...( recipients || [] ).filter( ( r ) => r.key !== 'default' ).map( ( r ) => ( { value: r.key, label: r.label } ) ) ];
	if ( ! options.some( ( o ) => o.value === recipient ) ) options.push( { value: recipient, label: recipient } );

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Delivery', 'liteforge-site-tools' ) }>
					{ recipients && ! known && (
						<Notice status="warning" isDismissible={ false }>
							{ recipients.length
								? __( 'This recipient no longer exists, so visitors get an error. Choose another one.', 'liteforge-site-tools' )
								: __( 'No recipient is set up, so visitors get an error. An administrator can add one in the form settings.', 'liteforge-site-tools' ) }
						</Notice>
					) }
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Send to', 'liteforge-site-tools' ) } value={ recipient } options={ options } onChange={ ( v ) => setAttributes( { recipient: v } ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Email subject', 'liteforge-site-tools' ) } help={ __( 'Leave empty to use the site name.', 'liteforge-site-tools' ) } value={ subject } onChange={ ( v ) => setAttributes( { subject: v } ) } />
					<ToggleControl __nextHasNoMarginBottom label={ __( 'Also store messages on this site', 'liteforge-site-tools' ) } help={ __( 'Stored messages are listed in the form settings and deleted after the period set there.', 'liteforge-site-tools' ) } checked={ storeEntries } onChange={ ( v ) => setAttributes( { storeEntries: v } ) } />
				</PanelBody>
				<PanelBody title={ __( 'After sending', 'liteforge-site-tools' ) }>
					<TextareaControl __nextHasNoMarginBottom label={ __( 'Success message', 'liteforge-site-tools' ) } placeholder={ __( 'Thank you. Your message has been sent.', 'liteforge-site-tools' ) } value={ successMessage } onChange={ ( v ) => setAttributes( { successMessage: v } ) } />
					<TextareaControl __nextHasNoMarginBottom label={ __( 'Error message', 'liteforge-site-tools' ) } help={ __( 'Shown when the message could not be delivered. Give another way to reach you.', 'liteforge-site-tools' ) } placeholder={ __( 'We could not send your message. Please try again later.', 'liteforge-site-tools' ) } value={ errorMessage } onChange={ ( v ) => setAttributes( { errorMessage: v } ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Open this page instead', 'liteforge-site-tools' ) } help={ __( 'Optional. An address on this site, such as /thank-you/. Other sites are ignored.', 'liteforge-site-tools' ) } value={ redirect } onChange={ ( v ) => setAttributes( { redirect: v } ) } />
				</PanelBody>
			</InspectorControls>
			<InspectorControls group="advanced">
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize readOnly label={ __( 'Form identifier', 'liteforge-site-tools' ) } help={ __( 'Set automatically. Stored messages are grouped by it.', 'liteforge-site-tools' ) } value={ formId } onChange={ () => {} } />
			</InspectorControls>
			<form { ...innerProps }>
				{ children }
				<p className="lfst-form-status" role="status" aria-live="polite" />
			</form>
		</>
	);
}

registerBlockType( metadata, {
	edit: Edit,
	save: () => <InnerBlocks.Content />,
	// Applies only to forms added by hand. Converted forms bring their own styles.
	variations: [ { name: 'contact', title: metadata.title, isDefault: true, attributes: { className: 'is-style-stacked' } } ],
} );
