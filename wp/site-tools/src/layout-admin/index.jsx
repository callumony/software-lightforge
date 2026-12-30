import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, SelectControl, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { LevelFields } from '../layout-editor/fields';

const { SettingsForm } = window.lfst;
const asObject = ( value ) => ( value && ! Array.isArray( value ) ? value : {} );

function partText( part ) {
	if ( ! part ) return __( 'Not created', 'liteforge-site-tools' );
	if ( part.empty ) return __( 'Empty', 'liteforge-site-tools' );
	return part.origin === 'theme' ? __( 'From the theme', 'liteforge-site-tools' ) : __( 'Edited on this site', 'liteforge-site-tools' );
}

function inUse( region ) {
	if ( region.source === 'widgets' ) return __( 'Widgets', 'liteforge-site-tools' );
	if ( region.source === 'part' && ! region.part.empty ) return __( 'Template part', 'liteforge-site-tools' );
	return __( 'Nothing', 'liteforge-site-tools' );
}

function RegionTable( { status, reload } ) {
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const create = async ( region ) => {
		setBusy( region.slug );
		setError( '' );
		try {
			await apiFetch( { path: '/wp/v2/template-parts', method: 'POST', data: { slug: region.slug, title: region.label, area: region.area, content: '' } } );
			await reload();
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( '' );
	};
	return (
		<>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<table className="widefat striped">
				<thead>
					<tr>
						<th scope="col">{ __( 'Region', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'In use', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'Template part', 'liteforge-site-tools' ) }</th>
						{ status.legacy && <th scope="col">{ __( 'Widgets', 'liteforge-site-tools' ) }</th> }
					</tr>
				</thead>
				<tbody>
					{ status.regions.map( ( region ) => (
						<tr key={ region.slug } data-region={ region.slug }>
							<th scope="row">{ region.label }<br /><code>{ region.slug }</code></th>
							<td>{ inUse( region ) }</td>
							<td>
								{ partText( region.part ) }{ ' ' }
								{ region.part && status.blockTheme && (
									/* translators: %s: Region name. */
									<a href={ region.part.editUrl } aria-label={ sprintf( __( 'Edit template part: %s', 'liteforge-site-tools' ), region.label ) }>{ __( 'Edit', 'liteforge-site-tools' ) }</a>
								) }
								{ ! region.part && status.blockTheme && (
									/* translators: %s: Region name. */
									<Button variant="link" isBusy={ busy === region.slug } disabled={ !! busy } onClick={ () => create( region ) } aria-label={ sprintf( __( 'Create template part: %s', 'liteforge-site-tools' ), region.label ) }>{ __( 'Create', 'liteforge-site-tools' ) }</Button>
								) }
							</td>
							{ status.legacy && (
								<td>
									{ /* translators: %d: Number of widgets. */ sprintf( _n( '%d widget', '%d widgets', region.widgets, 'liteforge-site-tools' ), region.widgets ) }{ ' ' }
									<a href={ status.widgetsUrl } aria-label={ /* translators: %s: Region name. */ sprintf( __( 'Edit widgets: %s', 'liteforge-site-tools' ), region.label ) }>{ __( 'Edit', 'liteforge-site-tools' ) }</a>
								</td>
							) }
						</tr>
					) ) }
				</tbody>
			</table>
		</>
	);
}

function Panel( props ) {
	const { settings, setSettings, save, saving } = props;
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ type, setType ] = useState( 'page' );
	const reload = () => apiFetch( { path: '/liteforge/v1/layout/status' } ).then( setStatus, ( e ) => setError( e.message ) );
	useEffect( () => { if ( ! saving ) reload(); }, [ saving ] );
	const types = asObject( settings.postTypes );
	const labels = status && Object.fromEntries( status.regions.map( ( r ) => [ r.slug, r.label ] ) );
	return (
		<>
			<h2>{ __( 'Where to edit regions', 'liteforge-site-tools' ) }</h2>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ status && ! status.blockTheme && <Notice status="warning" isDismissible={ false }>{ __( 'The active theme has no Site Editor support, so template parts cannot be edited. Turn on widget areas below instead.', 'liteforge-site-tools' ) }</Notice> }
			<p>
				{ __( 'Each region is a template part with the name shown below. Edit it in the Site Editor.', 'liteforge-site-tools' ) }{ ' ' }
				{ status?.blockTheme && <a href={ status.editorUrl }>{ __( 'Open the Site Editor', 'liteforge-site-tools' ) }</a> }
			</p>
			{ status?.legacy && (
				<p>
					{ __( 'Widget areas are on. A region that contains widgets shows them instead of its template part.', 'liteforge-site-tools' ) }{ ' ' }
					<a href={ status.widgetsUrl }>{ __( 'Open Widgets', 'liteforge-site-tools' ) }</a>
				</p>
			) }
			<p>{ __( 'A region appears only where a template contains its Layout region block. If your theme has none, add the block, or the “Content with sidebars” or “Footer columns” pattern, to a template.', 'liteforge-site-tools' ) }</p>
			{ status ? <RegionTable status={ status } reload={ reload } /> : ! error && <Spinner /> }

			<h2>{ __( 'Whole site', 'liteforge-site-tools' ) }</h2>
			<SettingsForm { ...props } />

			{ status && (
				<>
					<h2>{ __( 'One post type', 'liteforge-site-tools' ) }</h2>
					<p>{ __( 'These choices replace the site settings on single entries and archives of the post type. A single page can replace them again under “Layout regions” in the editor sidebar.', 'liteforge-site-tools' ) }</p>
					<div className="lfst-form" style={ { maxWidth: '360px' } }>
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Post type', 'liteforge-site-tools' ) } value={ type } options={ status.postTypes.map( ( t ) => ( { value: t.name, label: t.label } ) ) } onChange={ setType } />
						<LevelFields key={ type } value={ types[ type ] } regions={ labels } onChange={ ( next ) => setSettings( { ...settings, postTypes: { ...types, [ type ]: next } } ) } />
						<Button variant="primary" onClick={ save } isBusy={ saving } disabled={ saving }>{ __( 'Save post type settings', 'liteforge-site-tools' ) }</Button>
					</div>
				</>
			) }
		</>
	);
}

window.lfst.registerPanel( 'layout', Panel );
