import { registerBlockType } from '@wordpress/blocks';
import { BlockControls, InnerBlocks, InspectorControls, LinkControl, RichText, store as blockEditorStore, useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import { PanelBody, Popover, RangeControl, SelectControl, TextControl, ToolbarButton, ToolbarGroup } from '@wordpress/components';
import { useMergeRefs } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import metadata from './block.json';
import variations from './variations';
import { positionPanel } from './position';
import './index.css';

// The client-side definition of core/navigation wins over the server's, so its allow list is extended here as well.
addFilter( 'blocks.registerBlockType', 'liteforge/mega-menu-in-navigation', ( settings, name ) => {
	if ( name !== 'core/navigation' || ! settings.allowedBlocks || settings.allowedBlocks.includes( metadata.name ) ) return settings;
	return { ...settings, allowedBlocks: [ ...settings.allowedBlocks, metadata.name ] };
} );

const WIDTH = /^\d{1,4}(\.\d+)?(px|rem|em|vw|%)$/;

function Edit( { attributes, setAttributes, clientId, isSelected, context } ) {
	const { label, url, opensInNewTab, mode, panelWidth, customWidth, panelAlign, columns } = attributes;
	const isPanel = mode === 'panel';
	const hasChildSelected = useSelect( ( select ) => select( blockEditorStore ).hasSelectedInnerBlock( clientId, true ), [ clientId ] );
	const isOpen = isSelected || hasChildSelected;
	const [ linkOpen, setLinkOpen ] = useState( false );
	const itemRef = useRef();
	const panelRef = useRef();

	const blockProps = useBlockProps( {
		ref: itemRef,
		className: [ 'wp-block-navigation-item lfst-mega', isPanel ? `is-mode-panel is-width-${ panelWidth }` : 'is-mode-dropdown', isOpen && 'is-editing' ].filter( Boolean ).join( ' ' ),
		'data-lfst-align': panelAlign,
	} );
	const colorClass = ( slug, property ) => slug && `has-${ slug }-${ property }`;
	const innerBlocksProps = useInnerBlocksProps(
		{
			ref: useMergeRefs( [ panelRef ] ),
			className: [ 'lfst-mega__panel', colorClass( context.overlayTextColor, 'color' ), colorClass( context.overlayBackgroundColor, 'background-color' ) ].filter( Boolean ).join( ' ' ),
			style: {
				'--lfst-mm-columns': isPanel ? columns : 1,
				...( isPanel && panelWidth === 'custom' && WIDTH.test( customWidth ) ? { '--lfst-mm-width': customWidth.replace( '%', 'vw' ) } : {} ),
				color: context.customOverlayTextColor,
				backgroundColor: context.customOverlayBackgroundColor,
			},
		},
		{
			prioritizedInserterBlocks: [ 'core/group', 'liteforge/mega-menu-links', 'core/heading', 'core/icon', 'core/image', 'core/buttons' ],
			renderAppender: isOpen ? InnerBlocks.ButtonBlockAppender : false,
		}
	);

	useEffect( () => {
		if ( ! isOpen ) return undefined;
		const place = () => positionPanel( itemRef.current, panelRef.current );
		place();
		const observer = new ResizeObserver( place );
		observer.observe( itemRef.current.ownerDocument.documentElement );
		return () => observer.disconnect();
	}, [ isOpen, mode, panelWidth, customWidth, panelAlign, columns, label ] );
	useEffect( () => { if ( ! isSelected ) setLinkOpen( false ); }, [ isSelected ] );

	return (
		<>
			<BlockControls>
				<ToolbarGroup>
					<ToolbarButton icon="admin-links" title={ __( 'Link', 'liteforge-site-tools' ) } isActive={ !! url } onClick={ () => setLinkOpen( ! linkOpen ) } />
				</ToolbarGroup>
			</BlockControls>
			{ linkOpen && (
				<Popover anchor={ itemRef.current } placement="bottom-start" onClose={ () => setLinkOpen( false ) } focusOnMount="firstElement" shift>
					<LinkControl
						value={ url ? { url, opensInNewTab } : undefined }
						onChange={ ( next ) => setAttributes( { url: next.url || '', opensInNewTab: !! next.opensInNewTab, ...( ! label && next.title ? { label: next.title } : {} ) } ) }
						onRemove={ () => { setAttributes( { url: '', opensInNewTab: false } ); setLinkOpen( false ); } }
					/>
				</Popover>
			) }
			<InspectorControls>
				<PanelBody title={ __( 'Menu item', 'liteforge-site-tools' ) }>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="url" label={ __( 'Link to a page (optional)', 'liteforge-site-tools' ) } help={ __( 'With a link, visitors get the link and a separate arrow button. Without one, the whole label opens the menu.', 'liteforge-site-tools' ) } value={ url } onChange={ ( value ) => setAttributes( { url: value } ) } />
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Opens as', 'liteforge-site-tools' ) } value={ mode } options={ [ { value: 'panel', label: __( 'Panel', 'liteforge-site-tools' ) }, { value: 'dropdown', label: __( 'Dropdown', 'liteforge-site-tools' ) } ] } onChange={ ( value ) => setAttributes( { mode: value } ) } />
				</PanelBody>
				<PanelBody title={ __( 'Panel layout', 'liteforge-site-tools' ) }>
					{ isPanel && (
						<>
							<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Panel width', 'liteforge-site-tools' ) } value={ panelWidth } options={ [
								{ value: 'container', label: __( 'Content width', 'liteforge-site-tools' ) },
								{ value: 'wide', label: __( 'Wide width', 'liteforge-site-tools' ) },
								{ value: 'full', label: __( 'Full width', 'liteforge-site-tools' ) },
								{ value: 'custom', label: __( 'Custom', 'liteforge-site-tools' ) },
							] } onChange={ ( value ) => setAttributes( { panelWidth: value } ) } />
							{ panelWidth === 'custom' && (
								<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Custom width', 'liteforge-site-tools' ) } help={ WIDTH.test( customWidth ) ? __( 'For example 640px, 40rem or 60%. Never wider than the screen.', 'liteforge-site-tools' ) : __( 'Not a valid width, so content width is used. Enter a number with px, rem, em, vw or %.', 'liteforge-site-tools' ) } value={ customWidth } onChange={ ( value ) => setAttributes( { customWidth: value.trim() } ) } />
							) }
							<RangeControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Columns', 'liteforge-site-tools' ) } help={ __( 'Each block placed directly in the panel fills one column. Group blocks to keep them together. On small screens there is one column.', 'liteforge-site-tools' ) } min={ 1 } max={ 6 } value={ columns } onChange={ ( value ) => setAttributes( { columns: value } ) } />
						</>
					) }
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Line up with', 'liteforge-site-tools' ) } help={ __( 'The panel moves sideways when it would leave the screen.', 'liteforge-site-tools' ) } value={ panelAlign } options={ [
						{ value: 'start', label: __( 'Start of the menu item', 'liteforge-site-tools' ) },
						{ value: 'center', label: __( 'Centre of the menu item', 'liteforge-site-tools' ) },
						{ value: 'end', label: __( 'End of the menu item', 'liteforge-site-tools' ) },
					] } onChange={ ( value ) => setAttributes( { panelAlign: value } ) } />
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<div className="lfst-mega__bar">
					<span className="wp-block-navigation-item__content lfst-mega__label-button">
						<RichText identifier="label" tagName="span" className="wp-block-navigation-item__label" value={ label } onChange={ ( value ) => setAttributes( { label: value } ) } placeholder={ __( 'Add label…', 'liteforge-site-tools' ) } aria-label={ __( 'Menu item label', 'liteforge-site-tools' ) } allowedFormats={ [ 'core/bold', 'core/italic', 'core/image', 'core/strikethrough' ] } withoutInteractiveFormatting />
						<svg className="lfst-mega__icon" width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true"><path d="M1.5 4 6 8l4.5-4" stroke="currentColor" strokeWidth="1.5" /></svg>
					</span>
				</div>
				<div { ...innerBlocksProps } />
			</div>
		</>
	);
}

registerBlockType( metadata.name, {
	icon: 'welcome-widgets-menus',
	variations,
	edit: Edit,
	save: () => <InnerBlocks.Content />,
	__experimentalLabel: ( { label } ) => label,
} );
