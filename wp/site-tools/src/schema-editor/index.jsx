/* The repository tsconfig.json sets Preact as the JSX runtime. @jsxRuntime classic @jsx lfEl @jsxFrag lfFrag */
import { useEffect, useState } from '@wordpress/element';
import { useDispatch, useSelect, select } from '@wordpress/data';
import { Button, Modal, SelectControl } from '@wordpress/components';
import { PluginDocumentSettingPanel, store as editorStore } from '@wordpress/editor';
import { registerPlugin } from '@wordpress/plugins';
import { addQueryArgs } from '@wordpress/url';
import { __, sprintf } from '@wordpress/i18n';
import { obj, TypeForm, useEnv } from '../schema-admin/fields.jsx';
import { Results, Summary, usePreview } from '../schema-admin/preview.jsx';
import '../schema-admin/index.css';

const META = '_lfst_schema';

/** Counts finished saves, so the saved page is read again after each one. */
function useSaves() {
	const saving = useSelect( ( s ) => s( editorStore ).isSavingPost() && ! s( editorStore ).isAutosavingPost(), [] );
	const [ saves, setSaves ] = useState( 0 );
	const [ was, setWas ] = useState( false );
	useEffect( () => {
		if ( was && ! saving ) {
			setSaves( ( n ) => n + 1 );
		}
		setWas( saving );
	}, [ saving ] );
	return saves;
}

function status( type, result ) {
	const state = result?.states[ type ];
	if ( state === 'printed' ) {
		return __( 'Printed on this page.', 'liteforge-site-tools' );
	}
	if ( state === 'owned' ) {
		/* translators: %s: name of the plugin that prints the data. */
		return sprintf( __( 'Printed by %s.', 'liteforge-site-tools' ), result.owners[ type ] );
	}
	if ( state === 'held' ) {
		return __( 'Not printed. See the checks.', 'liteforge-site-tools' );
	}
	return result ? __( 'Not printed on this page.', 'liteforge-site-tools' ) : '';
}

function SchemaPanel() {
	const { types, rules, entities } = window.lfstSchema;
	const { meta, postType, postId, link, isNew, isPublished, hasMeta } = useSelect( ( s ) => {
		const editor = s( editorStore );
		return {
			meta: editor.getEditedPostAttribute( 'meta' )?.[ META ],
			hasMeta: !! editor.getEditedPostAttribute( 'meta' ) && META in editor.getEditedPostAttribute( 'meta' ),
			postType: editor.getCurrentPostType(),
			postId: editor.getCurrentPostId(),
			link: editor.getCurrentPostAttribute( 'link' ),
			isNew: editor.isEditedPostNew(),
			isPublished: editor.isCurrentPostPublished(),
		};
	}, [] );
	const { editPost } = useDispatch( editorStore );
	const [ open, setOpen ] = useState( '' );
	const saves = useSaves();
	const env = useEnv( entities );
	const value = obj( meta );
	const readUrl = isNew ? '' : isPublished || ! link ? link || '' : addQueryArgs( link, { preview: 'true' } );
	const request = () => {
		const editor = select( editorStore );
		return {
			post: postId,
			override: value,
			title: editor.getEditedPostAttribute( 'title' ) || '',
			excerpt: editor.getEditedPostAttribute( 'excerpt' ) || '',
			content: editor.getEditedPostContent(),
			...( Number.isInteger( editor.getEditedPostAttribute( 'featured_media' ) ) ? { image: editor.getEditedPostAttribute( 'featured_media' ) } : {} ),
		};
	};
	const state = usePreview( request, JSON.stringify( [ value, open ] ), saves, readUrl );
	if ( ! hasMeta ) {
		return <p>{ __( 'This content type does not support custom fields, so its structured data can only be changed for the whole site, under Structured data in the settings.', 'liteforge-site-tools' ) }</p>;
	}
	const set = ( type, item ) => editPost( { meta: { [ META ]: { ...value, [ type ]: item } } } );
	const rule = ( type ) => rules.find( ( r ) => r.postType === postType && r.type === type );
	const automatic = ( type ) => !! rule( type ) || [ 'WebPage', 'BreadcrumbList', 'FAQPage' ].includes( type );
	const siteItem = ( type ) => [ 'Organization', 'LocalBusiness' ].includes( type ) && ! rule( type ) && entities.some( ( e ) => e.type === type );
	const change = ( type, item ) => set( type, { ...item, mode: item.mode || ( automatic( type ) ? '' : 'on' ) } );
	const pageTypes = Object.entries( types ).filter( ( [ , def ] ) => def.use.includes( 'page' ) );
	const base = ( type ) => ( siteItem( type ) ? {} : { ...obj( types[ type ].page || types[ type ].defaults ), ...obj( rule( type )?.fields ) } );
	return (
		<>
			<Summary state={ state } />
			<Button variant="secondary" onClick={ () => setOpen( 'preview' ) }>{ __( 'Preview and checks', 'liteforge-site-tools' ) }</Button>
			<div className="lfst-schema-fields">
				{ pageTypes.map( ( [ type, def ] ) => (
					<div className="lfst-schema-field" key={ type }>
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ def.label } help={ status( type, state.result ) } value={ obj( value[ type ] ).mode || '' } options={ [
							{ value: '', label: automatic( type ) ? __( 'Automatic', 'liteforge-site-tools' ) : __( 'Site default (off)', 'liteforge-site-tools' ) },
							{ value: 'on', label: __( 'On', 'liteforge-site-tools' ) },
							{ value: 'off', label: __( 'Off', 'liteforge-site-tools' ) },
						] } onChange={ ( mode ) => set( type, { ...obj( value[ type ] ), mode } ) } />
						{ /* translators: %s: structured data type. */ }
						<Button variant="link" onClick={ () => setOpen( type ) } aria-label={ sprintf( __( 'Edit fields: %s', 'liteforge-site-tools' ), def.label ) }>{ __( 'Edit fields', 'liteforge-site-tools' ) }</Button>
					</div>
				) ) }
			</div>
			{ open && (
				<Modal size="large" title={ open === 'preview' ? __( 'Structured data for this page', 'liteforge-site-tools' ) : types[ open ].label } onRequestClose={ () => setOpen( '' ) }>
					{ open !== 'preview' && (
						<>
							{ siteItem( open ) && <p>{ __( 'Values left unset come from the site-wide settings. Set a name here to describe a different organization or business.', 'liteforge-site-tools' ) }</p> }
							<TypeForm type={ open } item={ obj( value[ open ] ) } base={ base( open ) } env={ env } onChange={ ( item ) => change( open, item ) } />
						</>
					) }
					<Results state={ state } />
				</Modal>
			) }
		</>
	);
}

registerPlugin( 'lfst-schema', {
	render: () => (
		<PluginDocumentSettingPanel name="lfst-schema" title={ __( 'Structured data', 'liteforge-site-tools' ) } className="lfst-schema-panel">
			<SchemaPanel />
		</PluginDocumentSettingPanel>
	),
} );
