/* @jsxRuntime classic */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { Disabled, PanelBody, RangeControl, SelectControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';

/** Text shown in the editor while the site has no logo. */
function Empty() {
	return <p>{ __( 'There is no logo yet. Choose one in the brand kit, under Logos.', 'liteforge-site-tools' ) }</p>;
}

/** Editor view of the block. */
function Edit( { attributes, setAttributes } ) {
	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'liteforge-site-tools' ) }>
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Logo version', 'liteforge-site-tools' ) }
						help={ __( 'A version that is not set in the brand kit shows the main logo.', 'liteforge-site-tools' ) }
						value={ attributes.version }
						options={ [
							{ value: 'main', label: __( 'Main', 'liteforge-site-tools' ) },
							{ value: 'dark', label: __( 'For dark backgrounds', 'liteforge-site-tools' ) },
							{ value: 'icon', label: __( 'Icon only', 'liteforge-site-tools' ) },
							{ value: 'wide', label: __( 'Wide', 'liteforge-site-tools' ) },
						] }
						onChange={ ( version ) => setAttributes( { version } ) }
					/>
					<RangeControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Width in pixels', 'liteforge-site-tools' ) } min={ 16 } max={ 600 } value={ attributes.width } onChange={ ( width ) => setAttributes( { width: width || 160 } ) } />
					<ToggleControl __nextHasNoMarginBottom label={ __( 'Link to the home page', 'liteforge-site-tools' ) } checked={ attributes.isLink } onChange={ ( isLink ) => setAttributes( { isLink } ) } />
				</PanelBody>
			</InspectorControls>
			<Disabled>
				<ServerSideRender block="liteforge/brand-logo" attributes={ attributes } skipBlockSupportAttributes EmptyResponsePlaceholder={ Empty } />
			</Disabled>
		</div>
	);
}

registerBlockType( 'liteforge/brand-logo', { edit: Edit, save: () => null } );
