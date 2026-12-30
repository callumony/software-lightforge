import { createReduxStore, register } from '@wordpress/data';

const EMPTY = { active: false, busy: false, done: 0, total: 0, checked: false, findings: [], options: null, ignored: [], hidden: 0, unread: 0, failure: '', error: '' };

/**
 * State of the panel. active: the text is checked again after each change. failure: why the English engine is missing.
 * error: why nothing could be checked. hidden: findings the author chose to ignore. unread: blocks that were left out.
 */
export const store = createReduxStore( 'liteforge/proofread', {
	reducer: ( state = EMPTY, action ) => {
		if ( action.type === 'SET' ) return { ...state, ...action.values };
		return action.type === 'RESET' ? EMPTY : state;
	},
	actions: {
		set: ( values ) => ( { type: 'SET', values } ),
		reset: () => ( { type: 'RESET' } ),
	},
	selectors: { get: ( state ) => state },
} );

register( store );
