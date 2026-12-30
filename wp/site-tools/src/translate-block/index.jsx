/* @jsxRuntime classic */
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { Disabled } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';

/** Shows the menu as visitors see it. The languages are set under Theme settings. */
function Edit() {
	return (
		<div { ...useBlockProps() }>
			<Disabled><ServerSideRender block="liteforge/translate" skipBlockSupportAttributes EmptyResponsePlaceholder={ () => <p>{ __( 'Choose the languages under Theme settings, Google Translate.', 'liteforge-site-tools' ) }</p> } /></Disabled>
		</div>
	);
}

registerBlockType( 'liteforge/translate', { edit: Edit, save: () => null } );
