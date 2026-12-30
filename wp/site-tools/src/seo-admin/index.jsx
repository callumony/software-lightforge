/* @jsxRuntime classic */
import { Button, CheckboxControl, Notice, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { ownerHelp } from './owner-help.js';
import './index.css';

const { types, outputs, hidden, environment, readingUrl, sitemapUrl } = window.lfstSeo;

const VARIABLES = [
	[ '%title%', __( 'Name of the page, term, author or archive', 'liteforge-site-tools' ) ],
	[ '%sitename%', __( 'Site title', 'liteforge-site-tools' ) ],
	[ '%tagline%', __( 'Site tagline', 'liteforge-site-tools' ) ],
	[ '%sep%', __( 'The separator. It is left out when the text next to it is empty.', 'liteforge-site-tools' ) ],
	[ '%excerpt%', __( 'Excerpt, term description or author biography. Without an excerpt, the start of the text is used.', 'liteforge-site-tools' ) ],
	[ '%page%', __( 'Page number, from the second page on', 'liteforge-site-tools' ) ],
	[ '%search%', __( 'Search words, on search results', 'liteforge-site-tools' ) ],
];

function OutputFields( { module, settings, setSettings } ) {
	const { Field } = window.lfst;
	return Object.keys( outputs ).map( ( id ) => {
		const key = `output_${ id }`;
		let help = ownerHelp( outputs[ id ], settings[ key ] );
		if ( id === 'sitemap' && outputs[ id ].provider && settings[ key ] === 'site-tools' ) {
			/* translators: %s: plugin name. */
			help = sprintf( __( 'The WordPress sitemap is turned on. %s may still publish its own sitemap at another address, so turn it off there.', 'liteforge-site-tools' ), outputs[ id ].provider );
		}
		return <Field key={ key } name={ key } schema={ { ...module.schema.properties[ key ], description: help } } value={ settings[ key ] } onChange={ ( v ) => setSettings( { ...settings, [ key ]: v } ) } />;
	} );
}

function SeoPanel( { module, settings, setSettings, save, saving } ) {
	const { Field } = window.lfst;
	// PHP sends an empty object as an empty array.
	const templates = Array.isArray( settings.templates ) ? { ...settings.templates } : settings.templates;
	const update = ( key, field, value ) => setSettings( { ...settings, templates: { ...templates, [ key ]: { ...templates[ key ], [ field ]: value } } } );
	return (
		<form onSubmit={ ( e ) => { e.preventDefault(); save(); } }>
			{ hidden === 'environment' && (
				<Notice status="warning" isDismissible={ false }>
					{ /* translators: %s: environment type, such as staging. */ sprintf( __( 'This copy of the site is set to “%s”, so every page is marked noindex and the sitemap is off. This is not a saved setting and does not move to the live site. If this is the live site, set WP_ENVIRONMENT_TYPE to production in wp-config.php.', 'liteforge-site-tools' ), environment ) }
				</Notice>
			) }
			{ hidden === 'private' && (
				<Notice status="warning" isDismissible={ false } actions={ [ { label: __( 'Open Reading settings', 'liteforge-site-tools' ), url: readingUrl } ] }>
					{ __( 'WordPress asks search engines not to index this site, and the sitemap is off.', 'liteforge-site-tools' ) }
				</Notice>
			) }
			<div className="lfst-seo-group">
				<h2>{ __( 'Titles and descriptions', 'liteforge-site-tools' ) }</h2>
				<p>{ __( 'These apply to pages without their own title or description. Leave a field blank to use the default shown in it.', 'liteforge-site-tools' ) }</p>
				<Field name="separator" schema={ module.schema.properties.separator } value={ settings.separator } onChange={ ( v ) => setSettings( { ...settings, separator: v } ) } />
				<details className="lfst-seo-type">
					<summary>{ __( 'Template variables', 'liteforge-site-tools' ) }</summary>
					<dl className="lfst-seo-variables">{ VARIABLES.map( ( [ name, text ] ) => <div key={ name }><dt><code>{ name }</code></dt><dd>{ text }</dd></div> ) }</dl>
				</details>
				{ types.map( ( type ) => (
					<details className="lfst-seo-type" key={ type.key } open={ type.key === 'home' || undefined }>
						<summary>{ type.label }</summary>
						<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Title template', 'liteforge-site-tools' ) } placeholder={ type.title } value={ templates[ type.key ]?.title || '' } onChange={ ( v ) => update( type.key, 'title', v ) } />
						<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Description template', 'liteforge-site-tools' ) } placeholder={ type.description || __( 'No description', 'liteforge-site-tools' ) } value={ templates[ type.key ]?.description || '' } onChange={ ( v ) => update( type.key, 'description', v ) } />
						{ type.noindex && <CheckboxControl __nextHasNoMarginBottom label={ __( 'Keep out of search results and the sitemap', 'liteforge-site-tools' ) } checked={ !! templates[ type.key ]?.noindex } onChange={ ( v ) => update( type.key, 'noindex', v ) } /> }
					</details>
				) ) }
			</div>
			<div className="lfst-seo-group">
				<h2>{ __( 'Who prints each tag', 'liteforge-site-tools' ) }</h2>
				<p>{ __( 'Automatic prints a tag unless another SEO plugin is active. Always replaces the tag of the other plugin. A tag that another plugin or the theme already prints is never repeated.', 'liteforge-site-tools' ) }</p>
				<OutputFields module={ module } settings={ settings } setSettings={ setSettings } />
				{ sitemapUrl && ! hidden && <p><a href={ sitemapUrl }>{ __( 'View the WordPress sitemap', 'liteforge-site-tools' ) }</a></p> }
			</div>
			<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
		</form>
	);
}

window.lfst.registerPanel( 'seo', SeoPanel );
