/* @jsxRuntime classic */
import { registerPlugin } from '@wordpress/plugins';
import { Button, Notice, PanelBody, ProgressBar } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { PluginSidebar, PluginSidebarMoreMenuItem, store as editorStore } from '@wordpress/editor';
import { useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { unsupported } from '../proofread-engine/labels.jsx';
import { data, forget, ignore, runCheck } from './check.js';
import { Findings } from './findings.jsx';
import { store } from './store.js';
import { contentBlocks } from './texts.js';
import './index.css';

/** Quiet time after the last change before the text is checked again. */
const PAUSE = 1500;

const NAME = 'lfst-proofread';
const TITLE = __( 'Spelling and grammar', 'liteforge-site-tools' );

const icon = (
	<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
		<path d="M4.2 14 7.6 5h1.7l3.4 9H11l-.8-2.2H6.7L5.9 14H4.2Zm3-3.6h2.5L8.4 6.9 7.2 10.4ZM13.6 19.4l-3.2-3.2 1.1-1.1 2.1 2.1 5.4-5.4 1.1 1.1-6.5 6.5Z" />
	</svg>
);

/** One sentence about the result. */
function summary( { busy, checked, done, total, findings } ) {
	/* translators: 1: number of texts done, 2: number of texts. */
	if ( busy && total ) return sprintf( __( 'Checking %1$d of %2$d texts…', 'liteforge-site-tools' ), done, total );
	if ( busy ) return __( 'Checking…', 'liteforge-site-tools' );
	if ( ! checked ) return '';
	const count = findings.length;
	/* translators: %d: number of findings. */
	return count ? sprintf( _n( '%d possible mistake', '%d possible mistakes', count, 'liteforge-site-tools' ), count ) : __( 'Nothing found.', 'liteforge-site-tools' );
}

/** Content of the panel. */
function Panel() {
	const state = useSelect( ( select ) => select( store ).get(), [] );
	const { createErrorNotice } = useDispatch( noticesStore );
	const status = useRef();
	const { busy, checked, findings, options, hidden, unread, failure, error } = state;
	useEffect( () => {
		if ( ! checked ) runCheck( { retry: true } );
	}, [] );
	const showIgnored = () => ignore( '' ).catch( ( problem ) => createErrorNotice( problem.message, { type: 'snackbar' } ) );
	return (
		<PanelBody className="lfst-proofread">
			{ options && ! options.variant && <Notice status="info" isDismissible={ false }>{ unsupported( options.language ) }</Notice> }
			{ failure && <Notice status="warning" isDismissible={ false }>{ sprintf( /* translators: %s: technical reason. */ __( 'Spelling and grammar were not checked, because the checker could not start in this browser. Only the simple checks ran. Reason: %s', 'liteforge-site-tools' ), failure ) }</Notice> }
			{ error && <Notice status="error" isDismissible={ false }>{ sprintf( /* translators: %s: reason. */ __( 'The text could not be checked. Reason: %s', 'liteforge-site-tools' ), error ) }</Notice> }
			<p ref={ status } tabIndex={ -1 } role="status"><strong>{ summary( state ) }</strong></p>
			{ busy && ! checked && (
				<>
					<ProgressBar className="lfst-proofread-progress" value={ state.total ? ( state.done / state.total ) * 100 : undefined } />
					<p>{ __( 'The first check takes longer, because the checker is downloaded from this site and started.', 'liteforge-site-tools' ) }</p>
				</>
			) }
			<Findings findings={ findings } onDone={ () => status.current?.focus() } />
			{ hidden > 0 && <p>{ sprintf( /* translators: %d: number of findings. */ _n( '%d ignored on this page.', '%d ignored on this page.', hidden, 'liteforge-site-tools' ), hidden ) } <Button variant="link" onClick={ showIgnored }>{ __( 'Show again', 'liteforge-site-tools' ) }</Button></p> }
			{ checked && unread > 0 && <p>{ sprintf( /* translators: %d: number of blocks. */ _n( '%d block was not read. HTML, classic and broken blocks cannot be checked here, and synced patterns are checked where you edit them.', '%d blocks were not read. HTML, classic and broken blocks cannot be checked here, and synced patterns are checked where you edit them.', unread, 'liteforge-site-tools' ), unread ) }</p> }
			<Button __next40pxDefaultSize variant="secondary" isBusy={ busy } disabled={ busy } accessibleWhenDisabled onClick={ () => runCheck( { retry: true } ) }>{ __( 'Check again', 'liteforge-site-tools' ) }</Button>
			<p className="lfst-proofread-note">{ __( 'The check runs in your browser. Suggestions can be wrong, so read them before you use them.', 'liteforge-site-tools' ) }</p>
		</PanelBody>
	);
}

/** Checks again shortly after each change, once a check has been started. */
function useLiveCheck() {
	const active = useSelect( ( select ) => select( store ).get().active, [] );
	const blocks = useSelect( contentBlocks, [] );
	const title = useSelect( ( select ) => select( editorStore ).getEditedPostAttribute( 'title' ), [] );
	const excerpt = useSelect( ( select ) => select( editorStore ).getEditedPostAttribute( 'excerpt' ), [] );
	useEffect( () => {
		if ( ! active ) return undefined;
		const timer = setTimeout( runCheck, PAUSE );
		return () => clearTimeout( timer );
	}, [ blocks, title, excerpt ] );
}

/** The panel for one piece of content. */
function Proofread() {
	const { enableComplementaryArea } = useDispatch( 'core/interface' );
	const ready = useSelect( ( select ) => select( editorStore ).__unstableIsEditorReady?.() ?? true, [] );
	useLiveCheck();
	useEffect( () => forget, [] );
	useEffect( () => {
		if ( ! ready ) return;
		// Links from the check of the whole site ask for the panel.
		if ( new URLSearchParams( window.location.search ).has( 'lfst-proofread' ) ) enableComplementaryArea( 'core', `${ NAME }/${ NAME }` );
		else if ( data.onOpen ) runCheck();
	}, [ ready ] );
	return (
		<>
			<PluginSidebarMoreMenuItem target={ NAME } icon={ icon }>{ TITLE }</PluginSidebarMoreMenuItem>
			<PluginSidebar name={ NAME } title={ TITLE } icon={ icon }><Panel /></PluginSidebar>
		</>
	);
}

/** Shows the panel while content that can be checked is open. */
function Plugin() {
	const { type, id } = useSelect( ( select ) => {
		const { getCurrentPostId, getCurrentPostType } = select( editorStore );
		return { type: getCurrentPostType(), id: getCurrentPostId() };
	}, [] );
	return id && data.types.includes( type ) ? <Proofread key={ id } /> : null;
}

registerPlugin( NAME, { render: Plugin } );
