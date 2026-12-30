/* @jsxRuntime classic */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { Disabled, PanelBody, TextControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';

function Edit( { attributes, setAttributes, context } ) {
	const set = ( key ) => ( value ) => setAttributes( { [ key ]: value } );
	const empty = () => <p>{ __( 'The breadcrumb trail appears here on each page.', 'liteforge-site-tools' ) }</p>;
	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'liteforge-site-tools' ) }>
					<ToggleControl __nextHasNoMarginBottom label={ __( 'Show home page', 'liteforge-site-tools' ) } checked={ attributes.showHome } onChange={ set( 'showHome' ) } />
					{ attributes.showHome && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Home page label', 'liteforge-site-tools' ) } placeholder={ __( 'Home', 'liteforge-site-tools' ) } value={ attributes.homeLabel } onChange={ set( 'homeLabel' ) } /> }
					<ToggleControl __nextHasNoMarginBottom label={ __( 'Show current page', 'liteforge-site-tools' ) } checked={ attributes.showCurrent } onChange={ set( 'showCurrent' ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Separator', 'liteforge-site-tools' ) } value={ attributes.separator } onChange={ set( 'separator' ) } />
				</PanelBody>
			</InspectorControls>
			<Disabled>
				{ context.postId
					? <ServerSideRender block="liteforge/breadcrumbs" attributes={ attributes } urlQueryArgs={ { post_id: context.postId } } skipBlockSupportAttributes EmptyResponsePlaceholder={ empty } />
					: empty() }
			</Disabled>
		</div>
	);
}

registerBlockType( 'liteforge/breadcrumbs', { edit: Edit, save: () => null } );
