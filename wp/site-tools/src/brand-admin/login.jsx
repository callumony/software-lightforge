/* @jsxRuntime classic */
import { Button, SelectControl, TextareaControl, TextControl, ToggleControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { ColorField } from './color-field.jsx';
import { PictureField } from './pictures.jsx';

/** The tab with the look of the login page. */
export function Login( { state, settings, saveSettings, busy } ) {
	const [ login, setLogin ] = useState( settings.login );
	const [ picture, setPicture ] = useState( state.login.picture );
	const [ round, setRound ] = useState( 0 );
	/** Handler that changes one value. */
	const set = ( key ) => ( value ) => setLogin( { ...login, [ key ]: value } );
	const wrong = [ login.background, login.button ].some( ( value ) => value && ! /^#[0-9a-f]{6}$/i.test( value ) );
	/** Saves and shows the page again. */
	const save = async ( event ) => {
		event.preventDefault();
		if ( await saveSettings( { login: { ...login, picture: picture?.id || 0 } }, login.enabled ? __( 'Login page saved.', 'liteforge-site-tools' ) : __( 'Saved. The login page has the standard WordPress look.', 'liteforge-site-tools' ) ) ) setRound( round + 1 );
	};
	return (
		<form className="lfst-form" onSubmit={ save }>
			<h3>{ __( 'Login page', 'liteforge-site-tools' ) }</h3>
			<ToggleControl __nextHasNoMarginBottom label={ __( 'Use my brand on the login page', 'liteforge-site-tools' ) } help={ __( 'When this is off, the page looks as WordPress makes it. Your choices below are kept.', 'liteforge-site-tools' ) } checked={ login.enabled } onChange={ set( 'enabled' ) } />
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Logo', 'liteforge-site-tools' ) }
				help={ __( 'Logos come from the tab “Logos and icon”. A version that is not set there shows the main logo.', 'liteforge-site-tools' ) }
				value={ login.logo }
				options={ [
					{ value: '', label: __( 'WordPress logo', 'liteforge-site-tools' ) },
					{ value: 'main', label: __( 'Main logo', 'liteforge-site-tools' ) },
					{ value: 'dark', label: __( 'Logo for dark backgrounds', 'liteforge-site-tools' ) },
					{ value: 'icon', label: __( 'Icon only', 'liteforge-site-tools' ) },
					{ value: 'wide', label: __( 'Wide logo', 'liteforge-site-tools' ) },
				] }
				onChange={ set( 'logo' ) }
			/>
			<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Link of the logo', 'liteforge-site-tools' ) } help={ __( 'Leave blank for the home page.', 'liteforge-site-tools' ) } value={ login.link } maxLength={ 500 } onChange={ set( 'link' ) } />
			<div className="lfst-brand-columns">
				<ColorField showLabel plain name={ __( 'Background color', 'liteforge-site-tools' ) } value={ login.background } onChange={ set( 'background' ) } />
				<ColorField showLabel plain name={ __( 'Button color', 'liteforge-site-tools' ) } value={ login.button } onChange={ set( 'button' ) } />
			</div>
			<p className="description">{ __( 'Leave a color blank for the standard one. The text on it becomes light or dark by itself, so it stays readable.', 'liteforge-site-tools' ) }</p>
			<PictureField title={ __( 'Background picture', 'liteforge-site-tools' ) } help={ __( 'Fills the page. The form and the links then stand on a panel in the background color. Use a picture smaller than 300 KB.', 'liteforge-site-tools' ) } value={ picture } onChange={ setPicture } />
			<TextareaControl __nextHasNoMarginBottom label={ __( 'Short text above the form', 'liteforge-site-tools' ) } help={ __( 'Everyone who opens the login page can read it. Do not put passwords or internal details here.', 'liteforge-site-tools' ) } value={ login.text } maxLength={ 300 } rows={ 3 } onChange={ set( 'text' ) } />
			<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy || wrong } accessibleWhenDisabled>{ __( 'Save login page', 'liteforge-site-tools' ) }</Button>
			<h3>{ __( 'How it looks now', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'This is the page for a lost password, with your saved choices. The login page looks the same.', 'liteforge-site-tools' ) }</p>
			{ /* Without scripts, the page in the frame cannot move the cursor into its own field. */ }
			<iframe key={ round } sandbox="allow-same-origin" className="lfst-brand-frame" src={ state.urls.login } title={ __( 'Login page', 'liteforge-site-tools' ) } />
		</form>
	);
}
