/* @jsxRuntime classic */
import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel, store as editorStore } from '@wordpress/editor';
import { Button, TextControl } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { select as dataSelect, useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

const KEY = 'lfst_shortcode_params';
const NONE = [];

/** A value that follows shortly after the last change, for work that is too slow for every key press. */
function useDebouncedValue( value ) {
	const [ later, setLater ] = useState( value );
	useEffect( () => {
		const timer = setTimeout( () => setLater( value ), 500 );
		return () => clearTimeout( timer );
	}, [ value ] );
	return later;
}

/** Copies a text, and says so. */
function Copy( { text } ) {
	const [ done, setDone ] = useState( false );
	const ref = useCopyToClipboard( text, () => setDone( true ) );
	return <Button ref={ ref } variant="secondary" size="compact">{ done ? __( 'Copied', 'liteforge-site-tools' ) : __( 'Copy', 'liteforge-site-tools' ) }</Button>;
}

/** Placeholders of the shortcode, and the code to copy. */
function Panel() {
	const { params, slug, status, blocks } = useSelect( ( select ) => {
		const s = select( editorStore );
		return { params: s.getEditedPostAttribute( 'meta' )?.[ KEY ] || NONE, slug: s.getCurrentPostAttribute( 'slug' ), status: s.getCurrentPostAttribute( 'status' ), blocks: s.getEditorBlocks() };
	}, [] );
	const later = useDebouncedValue( blocks );
	const words = useMemo( () => dataSelect( editorStore ).getEditedPostContent().includes( '{{content}}' ), [ later ] );
	const { editPost } = useDispatch( editorStore );
	const set = ( list ) => editPost( { meta: { [ KEY ]: list } } );
	const change = ( i, part ) => set( params.map( ( p, k ) => ( k === i ? { ...p, ...part } : p ) ) );
	const live = status === 'publish' && slug;
	const code = live ? `[${ slug }${ params.filter( ( p ) => p.name ).map( ( p ) => ` ${ p.name }="${ p.value.replace( /["[\]]/g, '' ) }"` ).join( '' ) }]${ words ? `…[/${ slug }]` : '' }` : '';
	return (
		<PluginDocumentSettingPanel name="lfst-shortcode" title={ __( 'Shortcode', 'liteforge-site-tools' ) } className="lfst-shortcode-panel">
			{ live
				? <div className="lfst-shortcode-code"><code>{ code }</code><Copy key={ code } text={ code } /></div>
				: <p>{ __( 'Publish to get the shortcode. Its name is made from the title and stays the same afterwards.', 'liteforge-site-tools' ) }</p> }
			<h3>{ __( 'Values you can change per page', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'Write a name between double braces in the content, such as {{price}}. In a link field, enter #param-price.', 'liteforge-site-tools' ) }</p>
			{ params.map( ( p, i ) => (
				<div className="lfst-shortcode-param" key={ i }>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name', 'liteforge-site-tools' ) } value={ p.name } onChange={ ( name ) => change( i, { name: name.toLowerCase().replace( /[^a-z0-9]+/g, '_' ).replace( /^[0-9_]+/, '' ) } ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Usual value', 'liteforge-site-tools' ) } value={ p.value } onChange={ ( value ) => change( i, { value } ) } />
					<Button variant="link" isDestructive onClick={ () => set( params.filter( ( x, k ) => k !== i ) ) } aria-label={ sprintf( /* translators: %s: name of the value. */ __( 'Remove %s', 'liteforge-site-tools' ), p.name || i + 1 ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button>
				</div>
			) ) }
			<Button variant="secondary" onClick={ () => set( [ ...params, { name: '', value: '' } ] ) } disabled={ params.length >= 30 }>{ __( 'Add a value', 'liteforge-site-tools' ) }</Button>
			<h3>{ __( 'Values filled in by the site', 'liteforge-site-tools' ) }</h3>
			<ul>{ window.lfstShortcodeValues.map( ( name ) => <li key={ name }><code>{ `{{${ name }}}` }</code></li> ) }</ul>
			<p>{ __( 'Use {{content}} to wrap text: whatever stands between [name] and [/name] appears there.', 'liteforge-site-tools' ) }</p>
		</PluginDocumentSettingPanel>
	);
}

registerPlugin( 'lfst-shortcodes', { render: Panel } );
