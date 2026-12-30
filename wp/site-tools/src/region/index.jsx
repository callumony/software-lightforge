import apiFetch from '@wordpress/api-fetch';
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { Disabled, ExternalLink, PanelBody, SelectControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

const LABELS = {
	'header-utility': __( 'Header utility bar', 'liteforge-site-tools' ),
	'sidebar-primary': __( 'Primary sidebar', 'liteforge-site-tools' ),
	'sidebar-secondary': __( 'Secondary sidebar', 'liteforge-site-tools' ),
	'content-before': __( 'Before content', 'liteforge-site-tools' ),
	'content-after': __( 'After content', 'liteforge-site-tools' ),
	'footer-1': __( 'Footer column 1', 'liteforge-site-tools' ),
	'footer-2': __( 'Footer column 2', 'liteforge-site-tools' ),
	'footer-3': __( 'Footer column 3', 'liteforge-site-tools' ),
	'footer-4': __( 'Footer column 4', 'liteforge-site-tools' ),
};

const SOURCES = {
	part: __( 'This region shows its template part.', 'liteforge-site-tools' ),
	widgets: __( 'This region shows widgets.', 'liteforge-site-tools' ),
	none: __( 'This region has no content yet. Create it on the Layout regions settings screen.', 'liteforge-site-tools' ),
};

const Empty = ( { attributes } ) => (
	<p style={ { border: '1px dashed currentColor', margin: 0, opacity: 0.7, padding: '0.75em' } }>
		{ LABELS[ attributes.region ] }{ ': ' }{ __( 'empty or hidden. Visitors see nothing here.', 'liteforge-site-tools' ) }
	</p>
);

function Edit( { attributes, setAttributes, isSelected } ) {
	const [ status, setStatus ] = useState( null );
	useEffect( () => {
		// People who cannot edit the theme get no status; the block still works for them.
		if ( isSelected && ! status ) apiFetch( { path: '/liteforge/v1/layout/status' } ).then( setStatus, () => {} );
	}, [ isSelected ] );
	const info = status?.regions.find( ( r ) => r.slug === attributes.region );
	const editUrl = info && ( info.source === 'widgets' ? status.widgetsUrl : info.part?.editUrl );
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Region', 'liteforge-site-tools' ) }>
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Region to show', 'liteforge-site-tools' ) } value={ attributes.region } options={ Object.entries( LABELS ).map( ( [ value, label ] ) => ( { value, label } ) ) } onChange={ ( region ) => setAttributes( { region } ) } />
					{ info && <p>{ SOURCES[ info.source ] }</p> }
					{ editUrl && <ExternalLink href={ editUrl }>{ __( 'Edit this region', 'liteforge-site-tools' ) }</ExternalLink> }
				</PanelBody>
			</InspectorControls>
			<div { ...useBlockProps() }>
				<Disabled>
					{ window.lfstEmptyRegions?.includes( attributes.region ) ? <Empty attributes={ attributes } /> : <ServerSideRender block={ metadata.name } attributes={ attributes } EmptyResponsePlaceholder={ Empty } /> }
				</Disabled>
			</div>
		</>
	);
}

registerBlockType( metadata.name, { icon: 'layout', edit: Edit, save: () => null, __experimentalLabel: ( { region } ) => LABELS[ region ] } );
