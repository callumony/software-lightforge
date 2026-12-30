import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { createChecker } from '../proofread-engine/client.js';
import { reason } from '../proofread-engine/labels.jsx';
import { drawMarks } from './marks.js';
import { store } from './store.js';
import { readTexts } from './texts.js';

export const data = window.lfstProofread;

/** Texts sent to the checker at a time. */
const BATCH = 10;

/** Most findings sent to the publishing checks. */
const RECORDED = 25;

const PLACES = { title: __( 'Title', 'liteforge-site-tools' ), excerpt: __( 'Excerpt', 'liteforge-site-tools' ) };
const checker = createChecker( data.worker );

/** Findings by text, for the current options. Only texts that changed are checked again. */
let cache = new Map();
let page = 0;
let failed = false;
let running = null;
let again = false;
let sent = '';

/** What makes two texts the same for the checker. */
const signature = ( { text, skip, prose, pre } ) => JSON.stringify( [ text, skip, prose, pre ] );

/** Loads words, rules and ignored findings of the page. */
async function loadContext( post ) {
	const { options, ignored } = await apiFetch( { path: `/liteforge/v1/proofread/context?post=${ post }` } );
	page = post;
	cache = new Map();
	dispatch( store ).set( { options, ignored } );
}

/** Shows the findings of the texts as they are now. */
function show( { items, unread } ) {
	const { ignored } = select( store ).get();
	const all = items.flatMap( ( item ) => ( cache.get( signature( item ) ) || [] ).map( ( finding ) => {
		const { id, clientId, path, field, position, place } = item;
		return { ...finding, id: `${ id }:${ finding.start }:${ finding.rule }`, item: id, clientId, path, field, position, place };
	} ) );
	const findings = all.filter( ( { key } ) => ! ignored.includes( key ) );
	dispatch( store ).set( { findings, hidden: all.length - findings.length, unread } );
	if ( data.underline ) drawMarks( findings );
	return findings;
}

/** Hands the result to the publishing checks, which run on the server and cannot measure it themselves. */
async function record( post, findings ) {
	const { getCurrentPostType, getEditedPostAttribute, getEditedPostContent } = select( editorStore );
	if ( ! data.recorded.includes( getCurrentPostType() ) ) return;
	const body = {
		post,
		content: getEditedPostContent(),
		count: findings.length,
		issues: findings.slice( 0, RECORDED ).map( ( finding ) => ( {
			message: `${ finding.text.slice( 0, 60 ) }: ${ reason( finding ) }`,
			target: finding.field || '',
			...( finding.position ? { block: finding.position } : {} ),
		} ) ),
	};
	for ( const field of [ 'title', 'excerpt' ] ) {
		const value = getEditedPostAttribute( field );
		if ( typeof value === 'string' ) body[ field ] = value;
	}
	const now = JSON.stringify( body );
	if ( now === sent ) return;
	await apiFetch( { path: '/liteforge/v1/proofread/result', method: 'POST', data: body } );
	sent = now;
}

/** Checks every text that has no result yet. */
async function work( retry ) {
	const { set } = dispatch( store );
	const { getCurrentPostId } = select( editorStore );
	const post = getCurrentPostId();
	set( { busy: true, active: true, error: '', done: 0, total: 0 } );
	if ( post !== page ) await loadContext( post );
	if ( retry && failed ) cache = new Map();
	let ask = retry;
	let texts = readTexts( PLACES );
	let missing = [];
	for ( ;; ) {
		missing = missing.filter( ( item ) => ! cache.has( signature( item ) ) );
		if ( ! missing.length ) {
			// The content is read again only at the end, for texts that changed during the check.
			texts = readTexts( PLACES );
			missing = texts.items.filter( ( item ) => ! cache.has( signature( item ) ) );
		}
		set( { done: texts.items.length - missing.length, total: texts.items.length } );
		if ( ! missing.length ) break;
		const batch = missing.slice( 0, BATCH );
		const used = cache;
		const { results, failure } = await checker.check( batch.map( ( { id, text, skip, prose, pre } ) => ( { id, text, skip, prose, pre } ) ), select( store ).get().options, ask );
		ask = false;
		if ( getCurrentPostId() !== post ) return;
		if ( failed && ! failure && used === cache ) {
			// The engine works again. Texts checked without it need another look.
			cache = new Map();
			missing = [];
			failed = false;
			set( { failure } );
			continue;
		}
		failed = !! failure;
		set( { failure } );
		for ( const item of batch ) used.set( signature( item ), results[ item.id ] );
	}
	// Results of older versions of a text are dropped, or typing would fill the memory.
	cache = new Map( texts.items.map( ( item ) => [ signature( item ), cache.get( signature( item ) ) ] ) );
	const findings = show( texts );
	set( { checked: true } );
	// Without the engine the result says nothing about spelling, so it is not passed on.
	if ( ! failed ) await record( post, findings ).catch( () => {} );
}

/**
 * Checks the page. A call during a check starts another one afterwards.
 *
 * @param {Object}  options
 * @param {boolean} options.retry Whether a person asked, so a failed download is tried again.
 * @return {Promise<void>} Settles when the result is shown.
 */
export function runCheck( { retry = false } = {} ) {
	if ( running ) {
		again = true;
		return running;
	}
	const { set } = dispatch( store );
	running = work( retry )
		.catch( ( error ) => set( { error: error?.message || __( 'The check stopped without a reason.', 'liteforge-site-tools' ) } ) )
		.finally( () => {
			running = null;
			set( { busy: false } );
			if ( again ) {
				again = false;
				runCheck();
			}
		} );
	return running;
}

/** Forgets the results when other content is opened. */
export function forget() {
	page = 0;
	sent = '';
	dispatch( store ).reset();
	if ( data.underline ) drawMarks( [] );
}

/** Ignores one finding on this page, or shows all ignored ones again when the key is empty. */
export async function ignore( key ) {
	const { ignored } = await apiFetch( { path: '/liteforge/v1/proofread/ignore', method: 'POST', data: { post: page, key } } );
	dispatch( store ).set( { ignored } );
	await runCheck();
}

/** Changes the options and checks everything again. */
async function applyOptions( change ) {
	const { options } = select( store ).get();
	cache = new Map();
	dispatch( store ).set( { options: { ...options, ...change } } );
	await runCheck();
}

/** Ignores a rule on the whole site. */
export async function ignoreRule( rule ) {
	await applyOptions( await apiFetch( { path: '/liteforge/v1/proofread/rules', method: 'POST', data: { rule, ignored: true } } ) );
}

/** Adds a word to the dictionary everybody shares. */
export async function addWord( word ) {
	const { rejected } = await apiFetch( { path: '/liteforge/v1/proofread/words', method: 'POST', data: { add: [ word ] } } );
	if ( rejected.length ) throw new Error( __( 'The word was not added. The dictionary is full, or this is not a single word.', 'liteforge-site-tools' ) );
	await applyOptions( { words: [ ...select( store ).get().options.words, word ] } );
}
