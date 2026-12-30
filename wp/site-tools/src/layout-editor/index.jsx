import { useEntityProp } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { PluginDocumentSettingPanel, store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { LevelFields } from './fields';

const { meta: KEY, regions } = window.lfstLayout;

function Panel() {
	const { type, id } = useSelect( ( select ) => ( { type: select( editorStore ).getCurrentPostType(), id: select( editorStore ).getCurrentPostId() } ), [] );
	const [ meta, setMeta ] = useEntityProp( 'postType', type, 'meta', id );
	// Post types without custom-fields support have no meta in the REST API, so nothing could be saved.
	if ( ! meta || ! ( KEY in meta ) ) return null;
	return (
		<PluginDocumentSettingPanel name="lfst-layout" title={ __( 'Layout regions', 'liteforge-site-tools' ) }>
			<LevelFields value={ meta[ KEY ] } onChange={ ( next ) => setMeta( { ...meta, [ KEY ]: next } ) } regions={ regions } />
		</PluginDocumentSettingPanel>
	);
}

registerPlugin( 'lfst-layout', { render: Panel, icon: null } );
