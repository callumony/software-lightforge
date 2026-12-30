/** Selects the block the inspector pointed at when an editor is opened from it. */
import { dispatch, select, subscribe } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

const WAIT = 20000;

/**
 * Finds a block by its position, and makes sure it is the kind of block that was expected there.
 *
 * @param {Object[]} blocks Blocks of the editor.
 * @param {number[]} path   Position at each level.
 * @param {string}   name   Expected block name.
 * @return {?Object} Block, or null.
 */
function find( blocks, path, name ) {
	let list = blocks;
	let block = null;
	for ( const index of path ) {
		block = list?.[ index ];
		if ( ! block ) break;
		list = block.innerBlocks;
	}
	if ( block?.name === name ) return block;
	// The position can differ from what was shown. One block of this kind in the whole content is still certain.
	const all = [];
	const collect = ( items ) => items.forEach( ( item ) => { if ( item.name === name ) all.push( item ); collect( item.innerBlocks ); } );
	collect( blocks );
	return all.length === 1 ? all[ 0 ] : null;
}

/**
 * Waits for the content and then selects the block, or says that it was not found.
 *
 * @param {number[]} path Position.
 * @param {string}   name Block name.
 */
function run( path, name ) {
	const until = Date.now() + WAIT;
	let settled = false;
	const stop = subscribe( () => {
		if ( settled ) return;
		const blocks = select( 'core/editor' )?.getEditorBlocks?.() || [];
		if ( ! blocks.length ) {
			if ( Date.now() > until ) { settled = true; stop(); }
			return;
		}
		settled = true;
		// The editor chooses its own first selection right after loading, so this comes later.
		setTimeout( () => {
			stop();
			const block = find( select( 'core/editor' ).getEditorBlocks(), path, name );
			if ( block && select( 'core/block-editor' ).getBlock( block.clientId ) ) dispatch( 'core/block-editor' ).selectBlock( block.clientId );
			else dispatch( 'core/notices' ).createInfoNotice( __( 'The block you inspected could not be found here. The content may have changed, or the block is inside a pattern.', 'liteforge-site-tools' ), { type: 'snackbar' } );
		}, 1000 );
	} );
}

const params = new URLSearchParams( window.location.search );
const path = params.get( 'lfst_block' ) || '';
const name = params.get( 'lfst_name' ) || '';
if ( /^\d+(\.\d+)*$/.test( path ) && /^[a-z0-9-]+\/[a-z0-9-]+$/.test( name ) ) run( path.split( '.' ).map( Number ), name );
