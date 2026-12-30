/* @jsxRuntime classic */
import { registerBlockType } from '@wordpress/blocks';
import { RichText, useBlockProps } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';
import metadata from './block.json';

function Edit( { attributes: { text }, setAttributes } ) {
	return (
		<button { ...useBlockProps( { type: 'submit', onClick: ( e ) => e.preventDefault() } ) }>
			<RichText tagName="span" aria-label={ __( 'Button text', 'liteforge-site-tools' ) } placeholder={ __( 'Send', 'liteforge-site-tools' ) } value={ text } allowedFormats={ [ 'core/bold', 'core/italic' ] } onChange={ ( v ) => setAttributes( { text: v } ) } disableLineBreaks />
		</button>
	);
}

registerBlockType( metadata, { edit: Edit, save: () => null } );
