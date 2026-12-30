/* @jsxRuntime classic */
import { Button, ColorPicker, Dropdown, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { readColor, toHex } from './color-math.js';

/**
 * Whether a value can be used as a colour.
 *
 * @param {string} value Text from a field.
 * @return {boolean} False for anything the browser does not know as a colour.
 */
export function isColor( value ) {
	return !! value && window.CSS.supports( 'color', value );
}

/** A colour with a picker behind its swatch and a field for the value. */
export function ColorField( { name, value, vars = {}, text, onChange, plain = false, showLabel = false } ) {
	const wrong = !! value && ( plain ? ! /^#[0-9a-f]{6}$/i.test( value ) : ! isColor( value ) );
	return (
		<div className="lfst-brand-color">
			<Dropdown
				popoverProps={ { placement: 'bottom-start' } }
				renderToggle={ ( { isOpen, onToggle } ) => (
					<Button className="lfst-brand-swatch" onClick={ onToggle } aria-expanded={ isOpen } aria-label={ sprintf( /* translators: %s: color name. */ __( 'Pick the color of %s', 'liteforge-site-tools' ), name ) }>
						<span style={ { ...vars, color: text } }><span style={ { background: wrong ? 'none' : value } } /></span>
					</Button>
				) }
				renderContent={ () => <ColorPicker color={ toHex( readColor( value, vars, text ) ) } enableAlpha={ ! plain } copyFormat="hex" onChange={ onChange } /> }
			/>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ showLabel ? name : sprintf( /* translators: %s: color name. */ __( 'Value of %s', 'liteforge-site-tools' ), name ) }
				hideLabelFromVision={ ! showLabel }
				help={ wrong ? ( plain ? __( 'Use a value like #1a4f8b.', 'liteforge-site-tools' ) : __( 'This is not a color. Use a value like #1a4f8b.', 'liteforge-site-tools' ) ) : undefined }
				aria-invalid={ wrong || undefined }
				value={ value }
				spellCheck={ false }
				onChange={ onChange }
			/>
		</div>
	);
}
