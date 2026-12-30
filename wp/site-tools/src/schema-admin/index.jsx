/* The repository tsconfig.json sets Preact as the JSX runtime. @jsxRuntime classic @jsx lfEl @jsxFrag lfFrag */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { Button, CheckboxControl, ComboboxControl, PanelBody, SelectControl, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { obj, TypeForm, useEnv } from './fields.jsx';
import { Results, usePreview } from './preview.jsx';
import './index.css';

const usable = ( use ) => Object.entries( window.lfstSchema.types ).filter( ( [ , type ] ) => type.use.includes( use ) ).map( ( [ value, type ] ) => ( { value, label: type.label } ) );
const replace = ( list, index, item ) => list.map( ( old, i ) => ( i === index ? item : old ) );

function Entities( { list, onChange } ) {
	const env = useEnv( list, true );
	const [ type, setType ] = useState( 'LocalBusiness' );
	const add = () => {
		const stem = type.toLowerCase();
		let id = stem;
		for ( let n = 2; list.some( ( entity ) => entity.id === id ); n++ ) {
			id = `${ stem }-${ n }`;
		}
		onChange( [ ...list, { id, type, subtype: '', scope: 'front', fields: {} } ] );
	};
	return (
		<section className="lfst-schema-section" aria-labelledby="lfst-schema-entities">
			<h3 id="lfst-schema-entities">{ __( 'About this site', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'Who runs the site. The first item is used as the publisher. A local business with the same name as the organization becomes one item with it.', 'liteforge-site-tools' ) }</p>
			{ list.map( ( entity, index ) => (
				<div className="lfst-schema-card" key={ entity.id }>
					{ /* translators: 1: type, 2: identifier. */ }
					<PanelBody title={ sprintf( __( '%1$s (%2$s)', 'liteforge-site-tools' ), env.types[ entity.type ].label, entity.id ) } initialOpen={ false }>
						<TypeForm type={ entity.type } item={ entity } base={ obj( env.types[ entity.type ].defaults ) } env={ env } onChange={ ( next ) => onChange( replace( list, index, next ) ) } />
						<div className="lfst-schema-section">
							<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Where to print every field', 'liteforge-site-tools' ) } help={ __( 'Other pages get only the name, URL and logo. Choose every page if details such as the phone number are visible on all of them, for example in the footer.', 'liteforge-site-tools' ) } value={ entity.scope || 'front' } options={ [ { value: 'front', label: __( 'Home page only', 'liteforge-site-tools' ) }, { value: 'site', label: __( 'Every page', 'liteforge-site-tools' ) } ] } onChange={ ( scope ) => onChange( replace( list, index, { ...entity, scope } ) ) } />
							<div className="lfst-schema-actions">
								{ index > 0 && <Button variant="secondary" onClick={ () => onChange( [ entity, ...list.filter( ( e ) => e !== entity ) ] ) }>{ __( 'Make this the publisher', 'liteforge-site-tools' ) }</Button> }
								<Button variant="secondary" isDestructive onClick={ () => onChange( list.filter( ( e ) => e !== entity ) ) }>{ __( 'Remove item', 'liteforge-site-tools' ) }</Button>
							</div>
						</div>
					</PanelBody>
				</div>
			) ) }
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Type of site item to add', 'liteforge-site-tools' ) } value={ type } options={ usable( 'entity' ) } onChange={ setType } />
			<Button variant="secondary" onClick={ add }>{ __( 'Add site item', 'liteforge-site-tools' ) }</Button>
		</section>
	);
}

function Rules( { list, onChange, entities } ) {
	const env = useEnv( entities );
	const { postTypes } = window.lfstSchema;
	const [ postType, setPostType ] = useState( Object.keys( postTypes )[ 0 ] );
	const [ type, setType ] = useState( 'Article' );
	const exists = list.some( ( rule ) => rule.postType === postType && rule.type === type );
	return (
		<section className="lfst-schema-section" aria-labelledby="lfst-schema-rules">
			<h3 id="lfst-schema-rules">{ __( 'Types by content type', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'Every page is described as a web page already. Add a rule to describe its content as well. Each page can change its own values in the editor.', 'liteforge-site-tools' ) }</p>
			{ list.map( ( rule, index ) => (
				<div className="lfst-schema-card" key={ `${ rule.postType }-${ rule.type }` }>
					{ /* translators: 1: content type, 2: structured data type. */ }
					<PanelBody title={ sprintf( __( '%1$s: %2$s', 'liteforge-site-tools' ), postTypes[ rule.postType ] || rule.postType, env.types[ rule.type ].label ) } initialOpen={ false }>
						<TypeForm type={ rule.type } item={ rule } base={ obj( env.types[ rule.type ].page || env.types[ rule.type ].defaults ) } env={ env } onChange={ ( next ) => onChange( replace( list, index, next ) ) } />
						<div className="lfst-schema-actions"><Button variant="secondary" isDestructive onClick={ () => onChange( list.filter( ( r ) => r !== rule ) ) }>{ __( 'Remove rule', 'liteforge-site-tools' ) }</Button></div>
					</PanelBody>
				</div>
			) ) }
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Content type', 'liteforge-site-tools' ) } value={ postType } options={ Object.entries( postTypes ).map( ( [ value, label ] ) => ( { value, label } ) ) } onChange={ setPostType } />
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Structured data type', 'liteforge-site-tools' ) } help={ exists ? __( 'This rule exists already.', 'liteforge-site-tools' ) : undefined } value={ type } options={ usable( 'rule' ) } onChange={ setType } />
			<Button variant="secondary" disabled={ exists } accessibleWhenDisabled onClick={ () => onChange( [ ...list, { postType, type, subtype: '', fields: {} } ] ) }>{ __( 'Add rule', 'liteforge-site-tools' ) }</Button>
		</section>
	);
}

function Providers( { providers, settings, set } ) {
	const list = Object.entries( providers || {} ).filter( ( [ id ] ) => id !== 'kadence' );
	return (
		<>
			{ ! providers && <Spinner /> }
			{ providers && list.length === 0 && <p>{ __( 'No other plugin that prints structured data was detected on the previewed page.', 'liteforge-site-tools' ) }</p> }
			{ list.map( ( [ id, provider ] ) => {
				const ignored = settings.ignoreProviders.includes( id );
				return (
					<CheckboxControl __nextHasNoMarginBottom key={ id } label={
						/* translators: %s: plugin name. */
						sprintf( __( 'Leave these types to %s', 'liteforge-site-tools' ), provider.label )
					} help={
						/* translators: %s: list of types. */
						sprintf( __( 'It normally prints: %s. Clear this only if you turned its structured data off.', 'liteforge-site-tools' ), provider.types.map( ( type ) => window.lfstSchema.types[ type ]?.label || type ).join( ', ' ) )
					} checked={ ! ignored } onChange={ ( on ) => set( 'ignoreProviders', on ? settings.ignoreProviders.filter( ( p ) => p !== id ) : [ ...settings.ignoreProviders, id ] ) } />
				);
			} ) }
		</>
	);
}

function PagePicker( { page, onChange } ) {
	const home = { value: '0', label: __( 'Home page', 'liteforge-site-tools' ) };
	const [ options, setOptions ] = useState( [ home ] );
	const [ search, setSearch ] = useState( '' );
	useEffect( () => {
		const timer = setTimeout( () => {
			apiFetch( { path: `/wp/v2/search?type=post&per_page=20&search=${ encodeURIComponent( search ) }` } ).then( ( found ) => {
				setOptions( ( old ) => [ home, ...old.filter( ( o ) => o.value === page && o.value !== '0' && ! found.some( ( f ) => String( f.id ) === page ) ), ...found.map( ( item ) => ( { value: String( item.id ), label: item.title || item.url } ) ) ] );
			}, () => {} );
		}, 250 );
		return () => clearTimeout( timer );
	}, [ search ] );
	return <ComboboxControl __nextHasNoMarginBottom __next40pxDefaultSize allowReset={ false } label={ __( 'Page to preview', 'liteforge-site-tools' ) } value={ page } options={ options } onFilterValueChange={ setSearch } onChange={ ( value ) => onChange( value || '0' ) } />;
}

function Panel( { module, settings, setSettings, save, saving } ) {
	const { Field } = window.lfst;
	const { properties } = module.schema;
	const set = ( key, value ) => setSettings( { ...settings, [ key ]: value } );
	const [ page, setPage ] = useState( '0' );
	const [ refresh, setRefresh ] = useState( 0 );
	const key = JSON.stringify( [ settings, page ] );
	const state = usePreview( () => ( { post: Number( page ), settings } ), key, refresh );
	const siteEnv = useEnv( settings.entities );
	const field = ( name ) => <Field name={ name } schema={ properties[ name ] } value={ settings[ name ] } onChange={ ( value ) => set( name, value ) } />;
	const submit = async ( event ) => {
		event.preventDefault();
		await save();
		setRefresh( refresh + 1 );
	};
	return (
		<form className="lfst-schema" onSubmit={ submit }>
			<Entities list={ settings.entities } onChange={ ( list ) => set( 'entities', list ) } />
			<div className="lfst-schema-card">
				<PanelBody title={ __( 'Website', 'liteforge-site-tools' ) } initialOpen={ false }>
					<TypeForm type="WebSite" item={ { fields: settings.website } } base={ obj( siteEnv.types.WebSite.defaults ) } env={ siteEnv } onChange={ ( next ) => set( 'website', next.fields ) } />
				</PanelBody>
			</div>
			<Rules list={ settings.rules } onChange={ ( list ) => set( 'rules', list ) } entities={ settings.entities } />
			<section className="lfst-schema-section" aria-labelledby="lfst-schema-auto">
				<h3 id="lfst-schema-auto">{ __( 'Added automatically', 'liteforge-site-tools' ) }</h3>
				{ field( 'breadcrumbs' ) }
				{ field( 'faq' ) }
				{ field( 'replaceKadenceFaq' ) }
			</section>
			<section className="lfst-schema-section" aria-labelledby="lfst-schema-others">
				<h3 id="lfst-schema-others">{ __( 'Other plugins', 'liteforge-site-tools' ) }</h3>
				<Providers providers={ state.result?.providers } settings={ settings } set={ set } />
				{ field( 'skipTypes' ) }
			</section>
			<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
			<section className="lfst-schema-section" aria-labelledby="lfst-schema-preview">
				<h3 id="lfst-schema-preview">{ __( 'Preview and checks', 'liteforge-site-tools' ) }</h3>
				<p>{ __( 'Shows the result of the settings above, including changes that are not saved yet.', 'liteforge-site-tools' ) }</p>
				<PagePicker page={ page } onChange={ setPage } />
				<Results state={ state } />
			</section>
		</form>
	);
}

window.lfst.registerPanel( 'schema', Panel );
