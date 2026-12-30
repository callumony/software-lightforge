import { SelectControl, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const WIDTH = /^\d{1,4}(\.\d{1,3})?(px|rem|em|ch|vw|%)$/;
const inherit = { value: '', label: __( 'Default', 'liteforge-site-tools' ) };
// PHP sends an empty object as [].
const asObject = ( value ) => ( value && ! Array.isArray( value ) ? value : {} );

/** Holds invalid text locally, so a half-typed width never blocks saving the post. */
function WidthField( { value, onChange } ) {
	const [ text, setText ] = useState( value );
	useEffect( () => { setText( value ); }, [ value ] );
	const valid = text === '' || WIDTH.test( text );
	return (
		<TextControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ __( 'Sidebar width', 'liteforge-site-tools' ) }
			placeholder={ __( 'Default', 'liteforge-site-tools' ) }
			help={ valid ? __( 'For example 300px or 25%. Leave empty for the default.', 'liteforge-site-tools' ) : __( 'Not saved yet. Enter a number with px, rem, em, ch, vw or %.', 'liteforge-site-tools' ) }
			value={ text }
			onChange={ ( next ) => { setText( next.trim() ); if ( next.trim() === '' || WIDTH.test( next.trim() ) ) onChange( next.trim() ); } }
		/>
	);
}

/** Fields for one override level (a post type or a page). */
export function LevelFields( { value, onChange, regions } ) {
	const level = asObject( value );
	const shown = asObject( level.regions );
	const set = ( key, next ) => {
		const { [ key ]: _, ...rest } = level;
		onChange( next === '' ? rest : { ...rest, [ key ]: next } );
	};
	const setRegion = ( slug, next ) => {
		const { [ slug ]: _, ...rest } = shown;
		set( 'regions', next === '' ? rest : { ...rest, [ slug ]: next } );
	};
	const select = ( key, label, options ) => <SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ label } value={ level[ key ] || '' } options={ [ inherit, ...options ] } onChange={ ( next ) => set( key, next ) } />;
	return (
		<div style={ { display: 'grid', gap: '16px' } }>
			{ select( 'side', __( 'Primary sidebar side', 'liteforge-site-tools' ), [
				{ value: 'left', label: __( 'Left', 'liteforge-site-tools' ) },
				{ value: 'right', label: __( 'Right', 'liteforge-site-tools' ) },
				{ value: 'none', label: __( 'No sidebars', 'liteforge-site-tools' ) },
			] ) }
			<WidthField value={ level.width || '' } onChange={ ( next ) => set( 'width', next ) } />
			{ select( 'sticky', __( 'Keep sidebars in view while scrolling', 'liteforge-site-tools' ), [
				{ value: 'on', label: __( 'Yes', 'liteforge-site-tools' ) },
				{ value: 'off', label: __( 'No', 'liteforge-site-tools' ) },
			] ) }
			{ select( 'mobile', __( 'Sidebars on small screens', 'liteforge-site-tools' ), [
				{ value: 'before', label: __( 'Before the content', 'liteforge-site-tools' ) },
				{ value: 'after', label: __( 'After the content', 'liteforge-site-tools' ) },
				{ value: 'hidden', label: __( 'Hidden', 'liteforge-site-tools' ) },
			] ) }
			{ Object.entries( regions ).map( ( [ slug, label ] ) => (
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize key={ slug } label={ label } value={ shown[ slug ] || '' } options={ [ inherit, { value: 'show', label: __( 'Show', 'liteforge-site-tools' ) }, { value: 'hide', label: __( 'Hide', 'liteforge-site-tools' ) } ] } onChange={ ( next ) => setRegion( slug, next ) } />
			) ) }
		</div>
	);
}
