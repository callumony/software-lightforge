import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { store as editorStore } from '@wordpress/editor';
import { store } from './store.js';

export const data = window.lfstChecklist;

/** Whether the content that is open now can be checked. */
export function isChecked() {
	return data.types.includes( select( editorStore ).getCurrentPostType() );
}

/** Blocks of the content itself, also while the template around it is shown. */
export function contentBlocks() {
	const { getBlocks, getBlocksByName } = select( blockEditorStore );
	const holder = select( editorStore ).getRenderingMode() === 'post-only' ? undefined : getBlocksByName( 'core/post-content' )[ 0 ];
	return holder ? getBlocks( holder ) : getBlocks();
}

/** Positions of blocks whose saved content the editor could not read. Only the editor can tell. */
export function brokenBlocks( blocks = contentBlocks(), around = [] ) {
	return blocks.flatMap( ( block, index ) => {
		const position = [ ...around, index ];
		return [
			...( block.isValid === false || block.name === 'core/missing' ? [ position ] : [] ),
			...brokenBlocks( block.innerBlocks, position ),
		];
	} );
}

/** Unsaved state of the content, with the names the posts route uses. */
function fields() {
	const { getCurrentPostType, getEditedPostAttribute, getEditedPostContent } = select( editorStore );
	const values = { content: getEditedPostContent(), lfst_checklist: { broken: brokenBlocks() } };
	for ( const name of [ 'title', 'excerpt', 'slug', 'template', 'featured_media', 'meta', ...( data.taxonomies[ getCurrentPostType() ] || [] ) ] ) {
		const value = getEditedPostAttribute( name );
		if ( value !== undefined && value !== null ) values[ name ] = value;
	}
	return values;
}

let current;
let lastSent = '';

/**
 * Asks the server to check the content as it is now. The server decides, so the panel and every other way of publishing
 * give the same answer.
 *
 * @param {Object}  options
 * @param {string}  options.event   publish, schedule or update when the author pressed the button.
 * @param {boolean} options.force   Whether to ask again although nothing changed.
 * @param {number}  options.timeout Milliseconds to wait.
 * @return {Promise<Object|null>} The audit, or null when a newer request replaced this one.
 */
export async function runAudit( { event = '', force = false, timeout = 30000 } = {} ) {
	const { set } = dispatch( store );
	const body = { post: select( editorStore ).getCurrentPostId(), fields: fields() };
	const signature = JSON.stringify( body );
	if ( ! event && ! force && signature === lastSent ) return select( store ).get().audit;
	current?.abort();
	const controller = new window.AbortController();
	current = controller;
	lastSent = signature;
	const timer = setTimeout( () => controller.abort(), timeout );
	set( { running: true } );
	try {
		const audit = await apiFetch( { path: '/liteforge/v1/checklist/run', method: 'POST', data: { ...body, event }, signal: controller.signal } );
		if ( current !== controller ) return null;
		set( { audit, running: false, error: '' } );
		return audit;
	} catch ( error ) {
		if ( current === controller ) {
			lastSent = '';
			set( { running: false, error: error?.message || 'error' } );
		}
		throw error;
	} finally {
		clearTimeout( timer );
	}
}
