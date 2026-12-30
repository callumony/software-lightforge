/* @jsxRuntime classic */
import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Opens the Media Library to choose one picture.
 *
 * @param {string}   title  Title of the window.
 * @param {Function} onPick Called with id, url, width, height, alt and file.
 */
export function pickPicture( title, onPick ) {
	const frame = window.wp.media( { title, button: { text: __( 'Use this picture', 'liteforge-site-tools' ) }, library: { type: 'image' }, multiple: false } );
	frame.on( 'select', () => {
		const { id, url, width, height, alt, filename } = frame.state().get( 'selection' ).first().toJSON();
		onPick( { id, url, width, height, alt, file: filename } );
	} );
	frame.open();
}

/** A picture with buttons to choose and remove it. */
export function PictureField( { title, help, value, onChange, dark = false, busy = false } ) {
	return (
		<fieldset className="lfst-field lfst-brand-picture">
			<legend>{ title }</legend>
			{ value && <div className={ dark ? 'is-dark' : '' }><img src={ value.url } alt={ value.alt || title } /></div> }
			<p className="description">{ help }</p>
			<p>
				<Button __next40pxDefaultSize variant="secondary" disabled={ busy } aria-label={ `${ value ? __( 'Replace', 'liteforge-site-tools' ) : __( 'Choose', 'liteforge-site-tools' ) }: ${ title }` } onClick={ () => pickPicture( title, onChange ) }>{ value ? __( 'Replace', 'liteforge-site-tools' ) : __( 'Choose', 'liteforge-site-tools' ) }</Button>
				{ value && <Button __next40pxDefaultSize variant="tertiary" isDestructive disabled={ busy } aria-label={ `${ __( 'Remove', 'liteforge-site-tools' ) }: ${ title }` } onClick={ () => onChange( null ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button> }
			</p>
			{ value && ! value.alt && <p className="description">{ __( 'This picture has no alternative text, so screen readers hear the name of the site instead.', 'liteforge-site-tools' ) }</p> }
		</fieldset>
	);
}

/** The site icon in the sizes where people see it. */
function IconPreview( { icon } ) {
	const sizes = [
		[ 16, __( 'Browser tab', 'liteforge-site-tools' ) ],
		[ 32, __( 'Browser tab on a sharp screen', 'liteforge-site-tools' ) ],
		[ 180, __( 'Home screen of a phone', 'liteforge-site-tools' ) ],
		[ 512, __( 'Installed app and start screen', 'liteforge-site-tools' ) ],
	];
	return (
		<ul className="lfst-brand-icons">
			{ sizes.map( ( [ size, use ] ) => (
				<li key={ size }>
					<img src={ icon.url } width={ size } height={ size } alt="" />
					<span>{ sprintf( /* translators: 1: size in pixels, 2: where the icon is used. */ __( '%1$d pixels: %2$s', 'liteforge-site-tools' ), size, use ) }</span>
				</li>
			) ) }
		</ul>
	);
}

/** Problems with a picture that is to become the site icon. */
function IconWarnings( { icon } ) {
	const side = Math.min( icon.width, icon.height );
	const warnings = [];
	/* translators: 1: width, 2: height. */
	if ( icon.width !== icon.height ) warnings.push( sprintf( __( 'This picture is not square (%1$d by %2$d pixels). Only the square in the middle is used, as shown below.', 'liteforge-site-tools' ), icon.width, icon.height ) );
	/* translators: %d: size in pixels. */
	if ( side < 512 ) warnings.push( sprintf( __( 'This picture is too small: %d pixels. It will look blurred on phones. Use at least 512 by 512 pixels.', 'liteforge-site-tools' ), side ) );
	return <div role="status" className="lfst-brand-warnings">{ warnings.map( ( text ) => <p key={ text }>{ text }</p> ) }</div>;
}

/** The part of the tab about the site icon. */
function SiteIcon( { icon, run, busy } ) {
	const [ next, setNext ] = useState( null );
	/** Saves an icon and closes the preview. */
	const save = async ( id, done ) => {
		if ( await run( '/icon', { id }, done ) ) setNext( null );
	};
	const shown = next || icon;
	return (
		<section>
			<h3>{ __( 'Site icon', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'The small picture in browser tabs, bookmarks and on phones. Use a square picture of at least 512 by 512 pixels with a simple shape. A see-through background can turn black on some phones.', 'liteforge-site-tools' ) }</p>
			{ next && <IconWarnings icon={ next } /> }
			{ shown && <IconPreview icon={ shown } /> }
			<p>
				{ next && <Button __next40pxDefaultSize variant="primary" isBusy={ busy } disabled={ busy } onClick={ () => save( next.id, __( 'Site icon saved.', 'liteforge-site-tools' ) ) }>{ __( 'Use as site icon', 'liteforge-site-tools' ) }</Button> }
				{ next && <Button __next40pxDefaultSize variant="tertiary" disabled={ busy } onClick={ () => setNext( null ) }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button> }
				{ ! next && <Button __next40pxDefaultSize variant="secondary" disabled={ busy } onClick={ () => pickPicture( __( 'Site icon', 'liteforge-site-tools' ), setNext ) }>{ icon ? __( 'Replace site icon', 'liteforge-site-tools' ) : __( 'Choose site icon', 'liteforge-site-tools' ) }</Button> }
				{ ! next && icon && <Button __next40pxDefaultSize variant="tertiary" isDestructive disabled={ busy } onClick={ () => save( 0, __( 'Site icon removed.', 'liteforge-site-tools' ) ) }>{ __( 'Remove site icon', 'liteforge-site-tools' ) }</Button> }
			</p>
		</section>
	);
}

/** The tab with logos and the site icon. */
export function Pictures( { state, settings, run, saveSettings, busy } ) {
	const saved = __( 'Logo saved. It changes everywhere it is used.', 'liteforge-site-tools' );
	/** Handler that saves one logo version. */
	const set = ( version ) => ( picture ) => saveSettings( { logos: { ...settings.logos, [ version ]: picture?.id || 0 } }, saved );
	return (
		<>
			<h3>{ __( 'Logos', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'To show a logo on a page or in the header, add the block “Brand logo” and choose a version. The main logo is also the site logo of WordPress.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-brand-logos">
				<PictureField title={ __( 'Main logo', 'liteforge-site-tools' ) } help={ __( 'Used by the theme and wherever no other version is set.', 'liteforge-site-tools' ) } value={ state.pictures.main } busy={ busy } onChange={ ( picture ) => run( '/logo', { id: picture?.id || 0 }, saved ) } />
				<PictureField title={ __( 'For dark backgrounds', 'liteforge-site-tools' ) } help={ __( 'A light version of the logo.', 'liteforge-site-tools' ) } value={ state.pictures.dark } dark busy={ busy } onChange={ set( 'dark' ) } />
				<PictureField title={ __( 'Icon only', 'liteforge-site-tools' ) } help={ __( 'The symbol without the name, for small places.', 'liteforge-site-tools' ) } value={ state.pictures.icon } busy={ busy } onChange={ set( 'icon' ) } />
				<PictureField title={ __( 'Wide', 'liteforge-site-tools' ) } help={ __( 'Symbol and name on one line.', 'liteforge-site-tools' ) } value={ state.pictures.wide } busy={ busy } onChange={ set( 'wide' ) } />
			</div>
			<SiteIcon icon={ state.pictures.siteIcon } run={ run } busy={ busy } />
		</>
	);
}
