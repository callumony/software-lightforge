import { createReduxStore, register } from '@wordpress/data';

const EMPTY = { audit: null, running: false, error: '', decision: null, reason: '', override: null };

/**
 * State shared by the panels and the save filter: the last audit, the question put to the author after a failed one, and
 * an answer that waits for the next save.
 */
export const store = createReduxStore( 'liteforge/checklist', {
	reducer: ( state = EMPTY, action ) => ( action.type === 'SET' ? { ...state, ...action.values } : state ),
	actions: { set: ( values ) => ( { type: 'SET', values } ) },
	selectors: { get: ( state ) => state },
} );

register( store );
