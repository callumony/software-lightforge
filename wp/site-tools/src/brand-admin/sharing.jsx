/* @jsxRuntime classic */
import { Button, TextareaControl, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { PictureField } from './pictures.jsx';

/** Says that the feature that owns these settings is off. */
function Off( { name, url } ) {
	return <p>{ sprintf( /* translators: %s: feature name. */ __( 'The feature “%s” is turned off, so there is nothing to set here.', 'liteforge-site-tools' ), name ) } <a href={ url }>{ __( 'Turn it on under Features', 'liteforge-site-tools' ) }</a></p>;
}

/** The tab with default sharing content. */
export function Sharing( { state, run, busy } ) {
	const { social, seo, image } = state.sharing;
	const [ values, setValues ] = useState( { social, seo } );
	const [ picture, setPicture ] = useState( image );
	/** Handler that changes one value. */
	const set = ( group, key ) => ( value ) => setValues( { ...values, [ group ]: { ...values[ group ], [ key ]: value } } );
	/** Saves the values of the features that are on. */
	const save = ( event ) => {
		event.preventDefault();
		run( '/sharing', { values: { ...( social && { social: values.social } ), ...( seo && { seo: values.seo } ) } }, __( 'Sharing content saved.', 'liteforge-site-tools' ) );
	};
	return (
		<form className="lfst-form" onSubmit={ save }>
			<h3>{ __( 'When a page is shared', 'liteforge-site-tools' ) }</h3>
			{ ! social && <Off name={ __( 'Social sharing', 'liteforge-site-tools' ) } url={ state.urls.features } /> }
			{ social && (
				<>
					<p>{ __( 'Used when a page has no picture, title or description of its own for sharing. These are the settings of the feature “Social sharing”.', 'liteforge-site-tools' ) }</p>
					<PictureField title={ __( 'Default picture', 'liteforge-site-tools' ) } help={ __( 'Best size: 1200 by 630 pixels.', 'liteforge-site-tools' ) } value={ picture } onChange={ ( next ) => { setPicture( next ); set( 'social', 'default_image' )( next?.id || 0 ); } } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Text after the page title', 'liteforge-site-tools' ) } help={ __( 'Example: | Name of your site', 'liteforge-site-tools' ) } value={ values.social.title_suffix } maxLength={ 300 } onChange={ set( 'social', 'title_suffix' ) } />
					<TextareaControl __nextHasNoMarginBottom label={ __( 'Default text', 'liteforge-site-tools' ) } value={ values.social.default_description } maxLength={ 1000 } onChange={ set( 'social', 'default_description' ) } />
				</>
			) }
			<h3>{ __( 'Page titles in search results and browser tabs', 'liteforge-site-tools' ) }</h3>
			{ ! seo && <Off name={ __( 'SEO', 'liteforge-site-tools' ) } url={ state.urls.features } /> }
			{ seo && (
				<>
					<p>{ /* translators: Words between percent signs stay as they are. */ __( 'These are the settings of the feature “SEO”. Leave a pattern blank for the standard one. You can use %title%, %sep%, %sitename% and %tagline%.', 'liteforge-site-tools' ) }</p>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Title pattern of pages', 'liteforge-site-tools' ) } placeholder="%title% %sep% %sitename%" value={ values.seo.page_title } maxLength={ 300 } onChange={ set( 'seo', 'page_title' ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Title pattern of posts', 'liteforge-site-tools' ) } placeholder="%title% %sep% %sitename%" value={ values.seo.post_title } maxLength={ 300 } onChange={ set( 'seo', 'post_title' ) } />
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ /* translators: %sep% stays as it is. */ __( 'Sign used for %sep%', 'liteforge-site-tools' ) } value={ values.seo.separator } maxLength={ 5 } onChange={ set( 'seo', 'separator' ) } />
				</>
			) }
			{ ( social || seo ) && <Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy }>{ __( 'Save sharing content', 'liteforge-site-tools' ) }</Button> }
		</form>
	);
}
