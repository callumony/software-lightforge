/* @jsxRuntime classic */
import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ownerHelp } from '../seo-admin/owner-help.js';
import './index.css';

const { image: savedImage, outputs, locale } = window.lfstSocial;

function ImagePicker( { value, onChange } ) {
	const [ image, setImage ] = useState( savedImage );
	const open = () => {
		const frame = window.wp.media( { title: __( 'Choose a default share image', 'liteforge-site-tools' ), button: { text: __( 'Use this image', 'liteforge-site-tools' ) }, library: { type: 'image' }, multiple: false } );
		frame.on( 'select', () => {
			const { id, url, alt, width, height } = frame.state().get( 'selection' ).first().toJSON();
			setImage( { url, alt, width, height } );
			onChange( id );
		} );
		frame.open();
	};
	return (
		<fieldset className="lfst-field lfst-image">
			<legend>{ __( 'Default share image', 'liteforge-site-tools' ) }</legend>
			{ !! value && image && <img src={ image.url } alt={ image.alt || __( 'Current default share image', 'liteforge-site-tools' ) } /> }
			<p>
				<Button variant="secondary" onClick={ open }>{ value ? __( 'Replace image', 'liteforge-site-tools' ) : __( 'Choose image', 'liteforge-site-tools' ) }</Button>
				{ !! value && <Button variant="tertiary" isDestructive onClick={ () => { setImage( null ); onChange( 0 ); } }>{ __( 'Remove image', 'liteforge-site-tools' ) }</Button> }
			</p>
			<p className="description">{ __( 'Used when a page has no social image or featured image. Best size: 1200 by 630 pixels.', 'liteforge-site-tools' ) }</p>
			{ !! value && image?.width > 0 && image.width < 600 && <p className="description">{ /* translators: 1: width, 2: height. */ sprintf( __( 'This image is %1$d by %2$d pixels and may look small or blurred.', 'liteforge-site-tools' ), image.width, image.height ) }</p> }
		</fieldset>
	);
}

function SocialPanel( { module, settings, setSettings, save, saving } ) {
	const { Field } = window.lfst;
	const set = ( key ) => ( value ) => setSettings( { ...settings, [ key ]: value } );
	const field = ( key, extra = {} ) => <Field key={ key } name={ key } schema={ { ...module.schema.properties[ key ], ...extra } } value={ settings[ key ] } onChange={ set( key ) } />;
	return (
		<form className="lfst-form" onSubmit={ ( e ) => { e.preventDefault(); save(); } }>
			<ImagePicker value={ settings.default_image } onChange={ set( 'default_image' ) } />
			{ field( 'title_suffix' ) }
			{ field( 'default_description' ) }
			{ field( 'x_handle' ) }
			{ field( 'facebook_app_id' ) }
			{ field( 'locale', locale ? { /* translators: %s: locale code. */ description: sprintf( __( 'Leave blank to use the site language (%s).', 'liteforge-site-tools' ), locale ) } : {} ) }
			{ Object.keys( outputs ).map( ( id ) => field( `output_${ id }`, { description: ownerHelp( outputs[ id ], settings[ `output_${ id }` ] ) } ) ) }
			<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>{ __( 'Save changes', 'liteforge-site-tools' ) }</Button>
		</form>
	);
}

window.lfst.registerPanel( 'social', SocialPanel );
