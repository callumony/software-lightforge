import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { dispatch, select } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { addFilter } from '@wordpress/hooks';
import { store as noticesStore } from '@wordpress/notices';
import { __ } from '@wordpress/i18n';
import { brokenBlocks, data, isChecked, runAudit } from './content.js';
import { store } from './store.js';

/** Longest wait for the server before saving goes on without an answer. */
const PATIENCE = 15000;

/** What a save does, or an empty string when it does not make anything public. Mirrors Gate::event() in PHP. */
export function eventOf( before, after ) {
	if ( after === 'publish' ) return before === 'publish' ? 'update' : 'publish';
	return after === 'future' && ! [ 'future', 'publish' ].includes( before ) ? 'schedule' : '';
}

/** Whether a failed audit has to be answered by the author before this save. */
export const stopsAt = ( event ) => !! data.events[ event ] && ( event === 'update' || data.stops );

/**
 * Shows the question in the pre-publish step, or in a window where there is no such step.
 *
 * @param {string} event   publish, schedule or update.
 * @param {string} status  Status the author asked for.
 * @param {string} message What the server said, for when the results cannot be loaded.
 */
function ask( event, status, message = '' ) {
	const { isPublishSidebarOpened } = select( editorStore );
	const hasStep = event !== 'update' && window.pagenow !== 'site-editor';
	dispatch( store ).set( { decision: { event, status, message, asked: Date.now(), modal: ! hasStep } } );
	if ( hasStep && ! isPublishSidebarOpened() ) dispatch( editorStore ).openPublishSidebar();
	speak( __( 'Must-haves are missing. Fix them, or go ahead anyway.', 'liteforge-site-tools' ), 'assertive' );
}

/** Saves again, this time with the author's decision. */
export function publishAnyway( status, reason ) {
	dispatch( store ).set( { override: { reason }, decision: null } );
	dispatch( editorStore ).editPost( { status }, { undoIgnore: true } );
	return dispatch( editorStore ).savePost();
}

/**
 * Checks the content before the editor saves it. Saving is never locked: when the answer does not come, saving goes on
 * and the server judges the content by itself.
 */
async function beforeSave( edits, options = {} ) {
	if ( options.isAutosave || options.isPreview || ! isChecked() ) return edits;
	const { set } = dispatch( store );
	const { override } = select( store ).get();
	const before = select( editorStore ).getCurrentPost().status;
	const after = edits.status ?? before;
	const event = eventOf( before, after );
	const checklist = { broken: brokenBlocks() };
	const next = { ...edits, lfst_checklist: checklist };
	set( { override: null, decision: null } );
	if ( ! event || ! stopsAt( event ) ) return next;
	if ( override ) {
		checklist.override = override;
		set( { reason: '' } );
		return next;
	}
	let audit;
	try {
		audit = await runAudit( { event, timeout: PATIENCE } );
	} catch {
		dispatch( noticesStore ).createWarningNotice( __( 'The publishing checks did not answer, so saving went on without them.', 'liteforge-site-tools' ), { type: 'snackbar' } );
		return next;
	}
	if ( ! audit?.failed ) return next;
	// The button has already changed the status. Left like that, saving a draft would publish.
	if ( after !== before ) dispatch( editorStore ).editPost( { status: before }, { undoIgnore: true } );
	// After the editor has finished this save, because the pre-publish step is hidden until then.
	setTimeout( () => ask( event, after ), 0 );
	const stop = new Error( __( 'Must-haves are missing. See the publishing checks.', 'liteforge-site-tools' ) );
	// The editor shows no "Publishing failed" message for this code. The question above explains what happened.
	stop.code = 'rest_autosave_no_changes';
	throw stop;
}

/** Tells the author when the server kept content as a draft, for example after a save from the site editor. */
async function afterResponse( options, next ) {
	const result = await next( options );
	const outcome = result?.lfst_checklist;
	if ( outcome?.outcome === 'held' ) {
		const { getCurrentPostId } = select( editorStore );
		if ( result.id === getCurrentPostId() && isChecked() ) {
			await runAudit( { force: true } ).catch( () => {} );
			ask( 'publish', result.date_gmt && new Date( `${ result.date_gmt }Z` ) > new Date() ? 'future' : 'publish', outcome.message );
		} else {
			dispatch( noticesStore ).createErrorNotice( outcome.message, { id: 'lfst-checklist-held' } );
		}
	}
	return result;
}

/** Connects the checks to saving. */
export function connect() {
	addFilter( 'editor.preSavePost', 'liteforge/checklist', beforeSave, 100 );
	apiFetch.use( afterResponse );
}
