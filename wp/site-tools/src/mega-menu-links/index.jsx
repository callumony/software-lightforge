import { registerBlockType } from '@wordpress/blocks';
import { InnerBlocks, useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import metadata from './block.json';

function Edit() {
	const props = useInnerBlocksProps( useBlockProps( { className: 'lfst-mega-links' } ), {
		allowedBlocks: metadata.allowedBlocks,
		defaultBlock: { name: 'core/navigation-link', attributes: { kind: 'post-type', type: 'page' } },
		directInsert: true,
		renderAppender: InnerBlocks.ButtonBlockAppender,
	} );
	return <div { ...props } />;
}

registerBlockType( metadata.name, { icon: 'editor-ul', edit: Edit, save: () => <InnerBlocks.Content /> } );
