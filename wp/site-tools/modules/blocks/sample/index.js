/**
 * Editor part of the sample block. It is plain JavaScript, so there is nothing to build.
 * To use JSX instead, build it with @wordpress/scripts and let "editorScript" point to the result.
 */
( function ( blocks, blockEditor, components, data, element, i18n ) {
	const el = element.createElement;
	const __ = i18n.__;

	/** Shows the block in the editor. RichText fields are edited in place, the rest in the sidebar. */
	function Edit( props ) {
		const a = props.attributes;
		const set = ( key ) => ( value ) => props.setAttributes( { [ key ]: value } );
		const image = data.useSelect( ( select ) => ( a.imageId ? select( 'core' ).getEntityRecord( 'postType', 'attachment', a.imageId ) : null ), [ a.imageId ] );
		return el(
			'div',
			blockEditor.useBlockProps(),
			el(
				blockEditor.InspectorControls,
				null,
				el(
					components.PanelBody,
					{ title: __( 'Offer', 'liteforge-site-tools' ) },
					el( components.TextControl, { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true, type: 'url', label: __( 'Link', 'liteforge-site-tools' ), value: a.url, onChange: set( 'url' ) } ),
					el( components.TextControl, { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true, type: 'date', label: __( 'Last day', 'liteforge-site-tools' ), help: __( 'The block disappears from the site after this day.', 'liteforge-site-tools' ), value: a.lastDay, onChange: set( 'lastDay' ) } ),
					el( components.ToggleControl, { __nextHasNoMarginBottom: true, label: __( 'Visitors can close it', 'liteforge-site-tools' ), checked: a.canClose, onChange: set( 'canClose' ) } ),
					el(
						blockEditor.MediaUploadCheck,
						null,
						el( blockEditor.MediaUpload, {
							allowedTypes: [ 'image' ],
							value: a.imageId,
							onSelect: ( media ) => props.setAttributes( { imageId: media.id } ),
							render: ( media ) => el( components.Button, { variant: 'secondary', onClick: media.open }, a.imageId ? __( 'Replace picture', 'liteforge-site-tools' ) : __( 'Choose picture', 'liteforge-site-tools' ) ),
						} )
					),
					a.imageId ? el( components.Button, { variant: 'link', isDestructive: true, onClick: () => props.setAttributes( { imageId: 0 } ) }, __( 'Remove picture', 'liteforge-site-tools' ) ) : null
				)
			),
			image ? el( 'img', { src: image.source_url, alt: image.alt_text } ) : null,
			el( blockEditor.RichText, { tagName: 'h2', value: a.heading, onChange: set( 'heading' ), placeholder: __( 'Heading', 'liteforge-site-tools' ), allowedFormats: [] } ),
			el( blockEditor.RichText, { tagName: 'p', value: a.text, onChange: set( 'text' ), placeholder: __( 'What is on offer?', 'liteforge-site-tools' ), allowedFormats: [ 'core/bold', 'core/italic' ] } ),
			el( blockEditor.RichText, { tagName: 'p', value: a.linkText, onChange: set( 'linkText' ), placeholder: __( 'Text of the link', 'liteforge-site-tools' ), allowedFormats: [] } )
		);
	}

	// render.php prints the block, so only its attributes are saved.
	blocks.registerBlockType( 'liteforge-sample/offer', { edit: Edit, save: () => null } );
} )( window.wp.blocks, window.wp.blockEditor, window.wp.components, window.wp.data, window.wp.element, window.wp.i18n );
