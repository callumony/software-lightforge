import { BlockControls, store as blockEditorStore } from '@wordpress/block-editor';
import { getBlockType } from '@wordpress/blocks';
import { Button, ToolbarDropdownMenu, ToolbarGroup } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { select, useDispatch, useSelect } from '@wordpress/data';
import { PluginDocumentSettingPanel, store as editorStore } from '@wordpress/editor';
import { useEffect, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { Suggestion } from './suggestion';
import { htmlOf, lengthOf, part, plain, replacePart, tidy } from './text';
import './index.css';

const data = window.lfstAi;

/** Blocks whose text is code, not prose. */
const CODE = [ 'core/code', 'core/html', 'core/shortcode', 'core/math', 'core/freeform' ];

/** Attributes that hold the main text of a block, used when the cursor is not in a field. */
const MAIN = [ 'content', 'text' ];

const icon = <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M4 18.5V20h16v-1.5H4ZM15.6 4.3a1 1 0 0 1 1.4 0l1.7 1.7a1 1 0 0 1 0 1.4L10.2 16l-3.9.8.8-3.9 8.5-8.6Zm.7 1.8-7.8 7.8-.3 1.3 1.3-.3 7.8-7.8-1-1Z" /></svg>;

/** Opens the suggestion window. Set by the one component that shows it. */
let ask = () => {};

/** Identifier of the post that is being edited. */
const postId = () => Number( select( editorStore ).getCurrentPostId() );

/** Starts a request for a part of a text field. */
function askForText( { task, tone, label, clientId, name, start, end, isRange, updateBlockAttributes, selectionChange } ) {
	/** Current HTML of the field, or an empty text when the block is gone. */
	const now = () => select( blockEditorStore ).getBlockAttributes( clientId )?.[ name ];
	const before = htmlOf( now() );
	const text = part( before, start, end );
	ask( {
		task,
		tone,
		label,
		text,
		post: postId(),
		isUnchanged: () => htmlOf( now() ) === before,
		accept: ( values ) => {
			const next = tidy( values.text, text );
			updateBlockAttributes( clientId, { [ name ]: replacePart( now(), next, start, end ) } );
			// The old selection would now cover other words.
			if ( isRange ) selectionChange( clientId, name, start, start + lengthOf( next ) );
		},
	} );
}

/** Starts a request for the description of an image. */
function askForAlt( { clientId, image, name, preview, updateBlockAttributes } ) {
	/** Current values of the block. */
	const now = () => select( blockEditorStore ).getBlockAttributes( clientId );
	const before = now()?.[ name ];
	const id = now()?.[ image ];
	ask( {
		task: 'alt',
		label: __( 'Describe this image', 'liteforge-site-tools' ),
		image: id,
		preview,
		post: postId(),
		isUnchanged: () => now()?.[ image ] === id && now()?.[ name ] === before,
		accept: ( values ) => updateBlockAttributes( clientId, { [ name ]: plain( values.text ) } ),
	} );
}

/** Finds the text field the cursor is in, or the only text of the block. */
function findText( { name, clientId, attributes }, start, end ) {
	if ( CODE.includes( name ) ) return null;
	const types = getBlockType( name )?.attributes || {};
	const inBlock = start.clientId === clientId && end.clientId === clientId && start.attributeKey === end.attributeKey;
	const key = inBlock && start.attributeKey ? start.attributeKey : MAIN.find( ( k ) => types[ k ] );
	const isText = types[ key ] && ( types[ key ].type === 'rich-text' || types[ key ].source === 'html' );
	if ( ! isText || attributes.metadata?.bindings?.[ key ] || attributes.metadata?.bindings?.__default ) return null;
	const html = htmlOf( attributes[ key ] );
	if ( ! plain( html ) ) return null;
	const isRange = inBlock && start.attributeKey && Number.isInteger( start.offset ) && Number.isInteger( end.offset ) && start.offset !== end.offset;
	const range = isRange ? [ Math.min( start.offset, end.offset ), Math.max( start.offset, end.offset ) ] : [ 0, lengthOf( html ) ];
	if ( isRange && ! plain( part( html, ...range ) ) ) return null;
	return { name: key, start: range[ 0 ], end: range[ 1 ], isRange };
}

/** Finds the attributes that hold an image from the media library and its description. */
function findImage( { name, attributes } ) {
	const types = getBlockType( name )?.attributes || {};
	const names = [ [ 'id', 'alt', 'url' ], [ 'mediaId', 'mediaAlt', 'mediaUrl' ] ].find( ( [ id, alt ] ) => types[ id ] && types[ alt ] && attributes[ id ] );
	const kind = attributes.mediaType || attributes.backgroundType || 'image';
	if ( ! names || kind !== 'image' || attributes.metadata?.bindings?.[ names[ 1 ] ] || attributes.metadata?.bindings?.__default ) return null;
	return { image: names[ 0 ], name: names[ 1 ], preview: attributes[ names[ 2 ] ] };
}

/** Menu in the toolbar of the selected block. */
function BlockMenu( props ) {
	const { clientId } = props;
	const { start, end, canEdit } = useSelect( ( from ) => {
		const { getSelectionStart, getSelectionEnd, getBlockEditingMode } = from( blockEditorStore );
		return { start: getSelectionStart(), end: getSelectionEnd(), canEdit: getBlockEditingMode( clientId ) !== 'disabled' };
	}, [ clientId ] );
	const { updateBlockAttributes, selectionChange } = useDispatch( blockEditorStore );
	const image = findImage( props );
	const text = image && ! start.attributeKey ? null : findText( props, start, end );
	if ( ! canEdit || ( ! image && ! text ) ) return null;
	/** Menu entry for a text task. */
	const entry = ( task, label, tone ) => ( { title: label, onClick: () => askForText( { task, tone, label, clientId, updateBlockAttributes, selectionChange, ...text } ) } );
	const controls = [];
	if ( text ) {
		controls.push( [
			entry( 'improve', text.isRange ? __( 'Improve the selected text', 'liteforge-site-tools' ) : __( 'Improve this text', 'liteforge-site-tools' ) ),
			entry( 'shorten', text.isRange ? __( 'Shorten the selected text', 'liteforge-site-tools' ) : __( 'Shorten this text', 'liteforge-site-tools' ) ),
		] );
		/* translators: %s: tone, such as Friendly. */
		controls.push( Object.entries( data.tones ).map( ( [ id, tone ] ) => entry( 'tone', sprintf( __( 'Change tone: %s', 'liteforge-site-tools' ), tone ), id ) ) );
	}
	if ( image ) controls.push( [ { title: __( 'Describe this image', 'liteforge-site-tools' ), onClick: () => askForAlt( { clientId, updateBlockAttributes, ...image } ) } ] );
	return (
		<BlockControls group="other">
			<ToolbarGroup>
				<ToolbarDropdownMenu icon={ icon } label={ __( 'Writing help', 'liteforge-site-tools' ) } controls={ controls } />
			</ToolbarGroup>
		</BlockControls>
	);
}

/** Adds the menu to every block that is selected on its own. */
const withMenu = createHigherOrderComponent( ( BlockEdit ) => ( props ) => (
	<>
		<BlockEdit key="edit" { ...props } />
		{ props.isSelected && <BlockMenu { ...props } /> }
	</>
), 'withWritingHelp' );

/** Panel for suggestions about the whole page, and the window for every suggestion. */
function WritingHelp() {
	const [ request, setRequest ] = useState( null );
	const { hasTitle, hasSeo } = useSelect( ( from ) => {
		const { getEditedPostAttribute } = from( editorStore );
		return { hasTitle: getEditedPostAttribute( 'title' ) !== undefined, hasSeo: data.seo && 'lfst_seo_title' in ( getEditedPostAttribute( 'meta' ) || {} ) };
	}, [] );
	const { editPost } = useDispatch( editorStore );
	useEffect( () => {
		ask = setRequest;
		return () => { ask = () => {}; };
	}, [] );
	/** Starts a request about the whole page. */
	const askForPage = ( task, label, read, write ) => {
		const { getEditedPostContent, getEditedPostAttribute } = select( editorStore );
		const before = read();
		setRequest( {
			task,
			label,
			text: getEditedPostContent().slice( 0, 900000 ),
			title: ( getEditedPostAttribute( 'title' ) || '' ).slice( 0, 2000 ),
			post: postId(),
			isUnchanged: () => read() === before,
			accept: ( values ) => editPost( write( values ) ),
		} );
	};
	const headline = () => askForPage( 'headline', __( 'Suggest a headline', 'liteforge-site-tools' ), () => select( editorStore ).getEditedPostAttribute( 'title' ), ( { text } ) => ( { title: plain( text ) } ) );
	const seo = () => askForPage(
		'seo',
		__( 'Suggest a search title and description', 'liteforge-site-tools' ),
		() => {
			const meta = select( editorStore ).getEditedPostAttribute( 'meta' ) || {};
			return JSON.stringify( [ meta.lfst_seo_title, meta.lfst_seo_description ] );
		},
		( { text, description } ) => ( { meta: { lfst_seo_title: plain( text ), lfst_seo_description: plain( description ) } } )
	);
	const receiver = data.provider === data.host ? data.host : `${ data.provider } (${ data.host })`;
	return (
		<>
			<PluginDocumentSettingPanel name="lfst-ai" title={ __( 'Writing help', 'liteforge-site-tools' ) } className="lfst-ai-panel">
				{ /* translators: %s: provider name and host. */ }
				<p>{ sprintf( __( 'When you ask for a suggestion, this site sends the text it is about to %s. Nothing is sent before that, and nothing on the page changes until you accept.', 'liteforge-site-tools' ), receiver ) }</p>
				<p>{ __( 'To rewrite a text or describe an image, select it and open Writing help in its toolbar.', 'liteforge-site-tools' ) }</p>
				{ hasTitle && <Button __next40pxDefaultSize variant="secondary" onClick={ headline }>{ __( 'Suggest a headline', 'liteforge-site-tools' ) }</Button> }
				{ hasSeo && <Button __next40pxDefaultSize variant="secondary" onClick={ seo }>{ __( 'Suggest a search title and description', 'liteforge-site-tools' ) }</Button> }
			</PluginDocumentSettingPanel>
			{ request && <Suggestion request={ request } onClose={ () => setRequest( null ) } /> }
		</>
	);
}

addFilter( 'editor.BlockEdit', 'liteforge/writing-help', withMenu );
registerPlugin( 'lfst-ai', { render: WritingHelp } );
