/* @jsxRuntime classic */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { CheckboxControl, Disabled, PanelBody, SelectControl, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';

const NETWORKS = [
	[ 'facebook', __( 'Facebook', 'liteforge-site-tools' ) ],
	[ 'x', __( 'X', 'liteforge-site-tools' ) ],
	[ 'linkedin', __( 'LinkedIn', 'liteforge-site-tools' ) ],
	[ 'pinterest', __( 'Pinterest', 'liteforge-site-tools' ) ],
	[ 'reddit', __( 'Reddit', 'liteforge-site-tools' ) ],
	[ 'whatsapp', __( 'WhatsApp', 'liteforge-site-tools' ) ],
	[ 'bluesky', __( 'Bluesky', 'liteforge-site-tools' ) ],
	[ 'mastodon', __( 'Mastodon', 'liteforge-site-tools' ) ],
	[ 'email', __( 'Email', 'liteforge-site-tools' ) ],
	[ 'copy', __( 'Copy link', 'liteforge-site-tools' ) ],
	[ 'native', __( "Share using the visitor's device", 'liteforge-site-tools' ) ],
];

function Edit( { attributes, setAttributes, context } ) {
	const { networks, label, display, mastodonServer } = attributes;
	const empty = () => <p>{ networks.length ? __( 'Share links appear here on each page.', 'liteforge-site-tools' ) : __( 'Choose at least one way to share in the block settings.', 'liteforge-site-tools' ) }</p>;
	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody title={ __( 'Ways to share', 'liteforge-site-tools' ) }>
					{ NETWORKS.map( ( [ id, name ] ) => (
						<CheckboxControl
							__nextHasNoMarginBottom
							key={ id }
							label={ name }
							help={ id === 'native' && networks.includes( 'native' ) ? __( 'Opens the share menu of the phone or computer. Browsers without one get a copy link button.', 'liteforge-site-tools' ) : undefined }
							checked={ networks.includes( id ) }
							onChange={ ( on ) => setAttributes( { networks: on ? [ ...networks, id ] : networks.filter( ( n ) => n !== id ) } ) }
						/>
					) ) }
					{ networks.includes( 'mastodon' ) && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Mastodon server', 'liteforge-site-tools' ) } help={ __( 'Mastodon has no single address. Enter the server most of your visitors use.', 'liteforge-site-tools' ) } value={ mastodonServer } onChange={ ( v ) => setAttributes( { mastodonServer: v } ) } /> }
				</PanelBody>
				<PanelBody title={ __( 'Display', 'liteforge-site-tools' ) }>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Label', 'liteforge-site-tools' ) } value={ label } onChange={ ( v ) => setAttributes( { label: v } ) } />
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Show', 'liteforge-site-tools' ) }
						value={ display }
						options={ [
							{ value: 'both', label: __( 'Icons and names', 'liteforge-site-tools' ) },
							{ value: 'icon', label: __( 'Icons only', 'liteforge-site-tools' ) },
							{ value: 'text', label: __( 'Names only', 'liteforge-site-tools' ) },
						] }
						onChange={ ( v ) => setAttributes( { display: v } ) }
					/>
				</PanelBody>
			</InspectorControls>
			<Disabled>
				{ context.postId && networks.length
					? <ServerSideRender block="liteforge/share" attributes={ attributes } urlQueryArgs={ { post_id: context.postId } } skipBlockSupportAttributes EmptyResponsePlaceholder={ empty } />
					: empty() }
			</Disabled>
		</div>
	);
}

registerBlockType( 'liteforge/share', { edit: Edit, save: () => null } );
