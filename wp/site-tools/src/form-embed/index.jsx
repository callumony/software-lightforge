/* @jsxRuntime classic */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { ExternalLink, PanelBody, Placeholder, SelectControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

function Edit( { attributes: { ref }, setAttributes } ) {
	const [ forms, setForms ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => { apiFetch( { path: '/liteforge/v1/forms/library' } ).then( setForms, ( e ) => setError( e.message ) ); }, [] );

	const options = [ { value: 0, label: __( 'Choose a form', 'liteforge-site-tools' ) }, ...( forms || [] ).map( ( f ) => ( { value: f.id, label: f.title } ) ) ];
	const picker = <SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Form', 'liteforge-site-tools' ) } value={ ref } options={ options } onChange={ ( v ) => setAttributes( { ref: Number( v ) } ) } />;
	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody>
					{ picker }
					{ ref > 0 && <ExternalLink href={ `post.php?post=${ ref }&action=edit` }>{ __( 'Edit this form', 'liteforge-site-tools' ) }</ExternalLink> }
				</PanelBody>
			</InspectorControls>
			{ ref > 0
				? <div inert=""><ServerSideRender block={ metadata.name } attributes={ { ref } } /></div>
				: (
					<Placeholder icon="feedback" label={ __( 'Saved form', 'liteforge-site-tools' ) } instructions={ error || ( forms && ! forms.length ? __( 'There are no published forms yet. An administrator can add one from the admin menu, under Forms.', 'liteforge-site-tools' ) : undefined ) }>
						{ forms?.length > 0 && picker }
					</Placeholder>
				) }
		</div>
	);
}

registerBlockType( metadata, { edit: Edit, save: () => null } );
