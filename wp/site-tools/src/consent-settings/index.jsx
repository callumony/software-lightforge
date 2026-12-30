import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

function Edit( { attributes: { label }, setAttributes } ) {
	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'liteforge-site-tools' ) }>
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Text', 'liteforge-site-tools' ) }
						help={ __( 'Leave empty to use the wording from the Consent settings. The button is hidden on the site while no optional service is listed.', 'liteforge-site-tools' ) }
						value={ label }
						onChange={ ( v ) => setAttributes( { label: v } ) }
					/>
				</PanelBody>
			</InspectorControls>
			<span style={ { textDecoration: 'underline' } }>{ label || __( 'Privacy settings', 'liteforge-site-tools' ) }</span>
		</div>
	);
}

registerBlockType( 'liteforge/consent-settings', { edit: Edit, save: () => null } );
