/* @jsxRuntime classic */
import { registerPlugin } from '@wordpress/plugins';
import { Modal } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { PluginDocumentSettingPanel, PluginPrePublishPanel, store as editorStore } from '@wordpress/editor';
import { useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { data, runAudit } from './content.js';
import { goBack } from './fix.js';
import { connect, eventOf, stopsAt } from './gate.js';
import { Decision, Results, summary } from './results.jsx';
import { store } from './store.js';
import './index.css';

/** Quiet time after the last change before the content is checked again. */
const PAUSE = 1500;

/** Whether a place that shows the results is open. Publishing always asks for a new check, see gate.js. */
function isShown( select ) {
	const areas = select( 'core/interface' );
	return ! areas || select( editorStore ).isPublishSidebarOpened() || areas.getActiveComplementaryArea( 'core' ) === 'edit-post/document';
}

/** Checks again shortly after each change, while somebody can see the results. */
function useLiveResults( type, id ) {
	const shown = useSelect( isShown, [] );
	const record = useSelect( ( select ) => select( coreStore ).getEditedEntityRecord( 'postType', type, id ), [ type, id ] );
	useEffect( () => {
		if ( ! shown ) return undefined;
		const timer = setTimeout( () => runAudit().catch( () => {} ), PAUSE );
		return () => clearTimeout( timer );
	}, [ record, shown ] );
}

/** The question in the pre-publish step. */
function PrePublish() {
	const { audit, error, decision, status, before, scheduled } = useSelect( ( select ) => {
		const { getCurrentPost, getEditedPostAttribute, isEditedPostBeingScheduled } = select( editorStore );
		return { ...select( store ).get(), status: getEditedPostAttribute( 'status' ), before: getCurrentPost().status, scheduled: isEditedPostBeingScheduled() };
	}, [] );
	// "Private" is the author's own choice. Otherwise the button publishes or schedules.
	const after = decision?.status || ( status === 'private' ? 'private' : scheduled ? 'future' : 'publish' );
	const event = eventOf( before, after );
	return (
		<>
			{ ( audit?.failed > 0 || decision ) && ( stopsAt( event )
				? <Decision event={ event } status={ after } asked={ decision?.asked } message={ error ? decision?.message : '' } />
				: <p>{ __( 'Must-haves are missing. You can go ahead; this is only recorded.', 'liteforge-site-tools' ) }</p> ) }
			<Results />
		</>
	);
}

/** Panels for one piece of content. */
function Panels( { type, id } ) {
	useLiveResults( type, id );
	const { audit, error, decision } = useSelect( ( select ) => select( store ).get(), [] );
	const count = ( audit?.failed || 0 ) + ( audit?.warnings || 0 );
	/* translators: %d: number of problems. */
	const title = count ? sprintf( __( 'Publishing checks (%d)', 'liteforge-site-tools' ), count ) : __( 'Publishing checks', 'liteforge-site-tools' );
	return (
		<>
			<PluginDocumentSettingPanel name="lfst-checklist" title={ title } className="lfst-checklist-panel">
				<p role="status">{ audit ? summary( audit ) : '' }</p>
				<Results />
			</PluginDocumentSettingPanel>
			<PluginPrePublishPanel title={ title } initialOpen className="lfst-checklist-prepublish">
				<PrePublish />
			</PluginPrePublishPanel>
			{ decision?.modal && (
				<Modal title={ __( 'Publishing checks', 'liteforge-site-tools' ) } onRequestClose={ goBack } size="medium" className="lfst-checklist-modal">
					<Decision event={ decision.event } status={ decision.status } message={ error ? decision.message : '' } />
					<Results heading="h2" />
				</Modal>
			) }
		</>
	);
}

/** Shows the panels while content with checks is open. */
function Checklist() {
	const { type, id } = useSelect( ( select ) => {
		const { getCurrentPostId, getCurrentPostType } = select( editorStore );
		return { type: getCurrentPostType(), id: getCurrentPostId() };
	}, [] );
	return id && data.types.includes( type ) ? <Panels key={ id } type={ type } id={ id } /> : null;
}

connect();
registerPlugin( 'lfst-checklist', { render: Checklist } );
