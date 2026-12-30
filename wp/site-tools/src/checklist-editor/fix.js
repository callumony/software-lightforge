import { dispatch, select } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as coreStore } from '@wordpress/core-data';
import { store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { contentBlocks } from './content.js';
import { store } from './store.js';

const SIDEBAR = '.interface-complementary-area';

/** Finds the first element that matches a selector in the settings sidebar. */
const inSidebar = ( selector ) => document.querySelector( `${ SIDEBAR } :is(${ selector })` );

/**
 * Finds the edit button of a row in the page settings. WordPress 7.2 gives these rows no class names of their own, so
 * they are found by the label, which WordPress has translated already.
 */
const inRow = ( label ) => [ ...document.querySelectorAll( `${ SIDEBAR } .dataforms-layouts-panel__field-trigger` ) ]
	.find( ( row ) => row.querySelector( '.dataforms-layouts-panel__field-label' )?.textContent === label )?.querySelector( 'button' );

/** Finds the first field in the panel of a taxonomy. */
function inTaxonomy( name ) {
	const title = select( coreStore ).getTaxonomy( name )?.labels?.menu_name;
	return [ ...document.querySelectorAll( `${ SIDEBAR } .components-panel__body` ) ]
		.find( ( panel ) => panel.querySelector( '.components-panel__body-title' )?.textContent === title )?.querySelector( 'input' );
}

/** Panel of the page settings that has to be open, and a function that finds the control, by place to fix. */
const PLACES = {
	slug: [ '', () => inSidebar( '.editor-post-url__panel-toggle' ) || inRow( __( 'Slug', 'default' ) ) ],
	excerpt: [ 'post-excerpt', () => inSidebar( '.editor-post-excerpt__dropdown button, .editor-post-excerpt textarea, .editor-post-excerpt__textarea textarea' ) || inRow( __( 'Excerpt', 'default' ) ) ],
	featured: [ 'featured-image', () => inSidebar( '.editor-post-featured-image button, [data-field-id="featured_media"] [role="button"], [data-field-id="featured_media"] button' ) ],
	category: [ 'taxonomy-panel-category', () => inTaxonomy( 'category' ) ],
	tags: [ 'taxonomy-panel-post_tag', () => inTaxonomy( 'post_tag' ) ],
	seo: [ 'lfst-seo/lfst-seo', () => inSidebar( '.lfst-seo-panel textarea, .lfst-seo-panel input' ) ],
	social: [ 'lfst-seo/lfst-social', () => inSidebar( '.lfst-social-panel .components-button.is-secondary' ) ],
};

/** The document that holds the blocks, which is usually a frame. */
const canvas = () => document.querySelector( 'iframe[name="editor-canvas"]' )?.contentDocument || document;

/** Scrolls to an element and moves the focus there, once it exists. */
function reveal( find, tries = 20 ) {
	const element = find();
	if ( ! element ) {
		if ( tries ) setTimeout( () => reveal( find, tries - 1 ), 100 );
		return;
	}
	const calm = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
	element.scrollIntoView( { block: 'center', behavior: calm ? 'auto' : 'smooth' } );
	element.focus( { preventScroll: true } );
}

/** Closes the question and the pre-publish panel, so the author can work on the content. */
export function goBack() {
	dispatch( store ).set( { decision: null } );
	dispatch( editorStore ).closePublishSidebar();
}

/** Whether the problem has a place that can be shown. */
export const canFix = ( issue ) => !! issue.block || issue.target === 'title' || issue.target in PLACES;

/** Takes the author to the place of a problem. */
export function fix( issue ) {
	goBack();
	const { enableComplementaryArea } = dispatch( 'core/interface' ) || {};
	if ( issue.block ) {
		let blocks = contentBlocks();
		let block;
		for ( const index of issue.block ) {
			if ( ! blocks[ index ] ) break;
			block = blocks[ index ];
			blocks = block.innerBlocks;
		}
		if ( ! block ) return;
		dispatch( blockEditorStore ).selectBlock( block.clientId );
		enableComplementaryArea?.( 'core', 'edit-post/block' );
		reveal( () => canvas().querySelector( `[data-block="${ block.clientId }"]` ) );
		return;
	}
	if ( issue.target === 'title' ) {
		dispatch( blockEditorStore ).clearSelectedBlock();
		reveal( () => canvas().querySelector( '.editor-post-title__input, .wp-block-post-title' ) );
		return;
	}
	const [ panel, find ] = PLACES[ issue.target ] || [];
	if ( ! find ) return;
	enableComplementaryArea?.( 'core', 'edit-post/document' );
	if ( panel && ! select( editorStore ).isEditorPanelOpened( panel ) ) dispatch( editorStore ).toggleEditorPanelOpened( panel );
	reveal( find );
}
