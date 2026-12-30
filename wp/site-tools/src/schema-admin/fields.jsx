/* The repository tsconfig.json sets Preact as the JSX runtime. @jsxRuntime classic @jsx lfEl @jsxFrag lfFrag */
import { useMemo, useState } from '@wordpress/element';
import { Button, CheckboxControl, ExternalLink, SelectControl, TextareaControl, TextControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { __, sprintf } from '@wordpress/i18n';

/** PHP sends an empty object as []. */
export const obj = ( value ) => ( value && ! Array.isArray( value ) ? value : {} );
const without = ( object, key ) => Object.fromEntries( Object.entries( object ).filter( ( [ k ] ) => k !== key ) );
const isNested = ( def ) => def.kind === 'group' || def.kind === 'entity';

function levelLabel( def ) {
	if ( def.level === 'required' ) {
		/* translators: %s: field name. */
		return sprintf( __( '%s (required)', 'liteforge-site-tools' ), def.label );
	}
	if ( def.level === 'recommended' ) {
		/* translators: %s: field name. */
		return sprintf( __( '%s (recommended)', 'liteforge-site-tools' ), def.label );
	}
	return def.label;
}

/** Short description of an inherited value, such as "Default: Page title". */
function baseLabel( node, bindings ) {
	if ( ! node ) {
		return __( 'Not set', 'liteforge-site-tools' );
	}
	const text = node.bind ? bindings[ node.bind ]?.label : node.value;
	/* translators: %s: where the value comes from. */
	return text ? sprintf( __( 'Default: %s', 'liteforge-site-tools' ), text ) : __( 'Default', 'liteforge-site-tools' );
}

function ImageInput( { label, value, onChange } ) {
	const id = /^\d+$/.test( value ) ? Number( value ) : 0;
	const url = useSelect( ( select ) => ( id ? select( coreStore ).getEntityRecord( 'postType', 'attachment', id )?.source_url : value ), [ id, value ] );
	const open = () => {
		const frame = window.wp.media( { title: label, library: { type: 'image' }, multiple: false } );
		frame.on( 'select', () => onChange( String( frame.state().get( 'selection' ).first().id ) ) );
		frame.open();
	};
	return (
		<div className="lfst-schema-image">
			{ url && <img src={ url } alt="" /> }
			<Button variant="secondary" onClick={ open }>{ value ? __( 'Replace image', 'liteforge-site-tools' ) : __( 'Choose image', 'liteforge-site-tools' ) }</Button>
			{ ! id && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="url" label={ __( 'Or image URL', 'liteforge-site-tools' ) } value={ value } onChange={ onChange } /> }
		</div>
	);
}

function ValueInput( { def, value, onChange } ) {
	const label = sprintf(
		/* translators: %s: field name. */
		__( '%s value', 'liteforge-site-tools' ),
		def.label
	);
	if ( def.kind === 'image' ) {
		return <ImageInput label={ def.label } value={ value } onChange={ onChange } />;
	}
	if ( def.kind === 'enum' ) {
		const options = [ { value: '', label: __( 'Choose', 'liteforge-site-tools' ) }, ...Object.entries( def.options ).map( ( [ v, l ] ) => ( { value: v, label: l } ) ) ];
		return <SelectControl __nextHasNoMarginBottom __next40pxDefaultSize hideLabelFromVision label={ label } value={ value } options={ options } onChange={ onChange } />;
	}
	if ( def.kind === 'longtext' || def.kind === 'html' ) {
		return <TextareaControl __nextHasNoMarginBottom hideLabelFromVision label={ label } value={ value } onChange={ onChange } />;
	}
	const types = { url: 'url', email: 'email', phone: 'tel', date: 'date', time: 'time' };
	return <TextControl __nextHasNoMarginBottom __next40pxDefaultSize hideLabelFromVision type={ types[ def.kind ] || 'text' } label={ label } value={ value } onChange={ onChange } />;
}

/** One value: typed in, read from the site, or left at its default. */
function LeafField( { def, node, base, onChange, env, label } ) {
	const source = ! node ? 'inherit' : node.bind ? `bind:${ node.bind }` : base && node.value === '' ? 'none' : 'value';
	const [ typing, setTyping ] = useState( false );
	const current = typing && source === 'none' ? 'value' : source;
	const options = [ { value: 'inherit', label: baseLabel( base, env.bindings ) } ];
	if ( ! def.bind_only ) {
		options.push( { value: 'value', label: __( 'Enter a value', 'liteforge-site-tools' ) } );
	}
	Object.entries( env.bindings ).forEach( ( [ name, binding ] ) => {
		if ( ( ! binding.kinds.length || binding.kinds.includes( def.kind ) ) && ( ! env.siteOnly || name.startsWith( 'site_' ) ) ) {
			options.push( { value: `bind:${ name }`, label: binding.label } );
		}
	} );
	if ( base ) {
		options.push( { value: 'none', label: __( 'Leave out', 'liteforge-site-tools' ) } );
	}
	const change = ( next ) => {
		setTyping( next === 'value' );
		if ( next === 'inherit' ) {
			onChange( undefined );
		} else if ( next.startsWith( 'bind:' ) ) {
			onChange( { bind: next.slice( 5 ), ...( next === 'bind:post_meta' ? { arg: '' } : {} ) } );
		} else {
			onChange( { value: '' } );
		}
	};
	return (
		<div className="lfst-schema-field">
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ label } help={ def.help } value={ current } options={ options } onChange={ change } />
			{ current === 'value' && <ValueInput def={ def } value={ node?.value ?? '' } onChange={ ( value ) => onChange( { value } ) } /> }
			{ node?.bind === 'post_meta' && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Custom field name', 'liteforge-site-tools' ) } help={ __( 'Names that start with an underscore are private and cannot be used.', 'liteforge-site-tools' ) } value={ node.arg ?? '' } onChange={ ( arg ) => onChange( { bind: 'post_meta', arg } ) } /> }
		</div>
	);
}

/** A nested item, or a link to one that is set up for the whole site. */
function NestedField( { def, node, base, onChange, env, label } ) {
	const choices = [ { value: 'inherit', label: base ? __( 'Default', 'liteforge-site-tools' ) : __( 'Not set', 'liteforge-site-tools' ) }, { value: 'props', label: __( 'Enter details', 'liteforge-site-tools' ) } ];
	if ( def.kind === 'entity' ) {
		choices.push( { value: 'ref:identity', label: __( 'First site item', 'liteforge-site-tools' ) } );
		env.entities.forEach( ( entity ) => choices.push( {
			value: `ref:${ entity.id }`,
			/* translators: 1: type, 2: identifier. */
			label: sprintf( __( 'Site item: %1$s (%2$s)', 'liteforge-site-tools' ), env.types[ entity.type ].label, entity.id ),
		} ) );
	}
	if ( base ) {
		choices.push( { value: 'none', label: __( 'Leave out', 'liteforge-site-tools' ) } );
	}
	const value = ! node ? 'inherit' : node.ref ? `ref:${ node.ref }` : node.props ? 'props' : 'none';
	const change = ( next ) => {
		if ( next === 'inherit' ) {
			onChange( undefined );
		} else if ( next === 'props' ) {
			onChange( { props: obj( base?.props ) } );
		} else {
			onChange( next === 'none' ? { value: '' } : { ref: next.slice( 4 ) } );
		}
	};
	return (
		<div className="lfst-schema-field">
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ label } help={ def.help } value={ value } options={ choices } onChange={ change } />
			{ node?.props && (
				<fieldset className="lfst-schema-group">
					<legend>{ def.label }</legend>
					<FieldsForm fields={ def.fields } values={ obj( node.props ) } onChange={ ( props ) => onChange( { props } ) } env={ env } />
				</fieldset>
			) }
		</div>
	);
}

function RepeatField( { def, node, base, onChange, env, label } ) {
	const single = { ...def, repeat: false, help: undefined };
	const items = node ? node.items || [ node ] : [];
	const set = ( next ) => onChange( next.length || base ? { items: next } : undefined );
	const blank = isNested( def ) ? { props: {} } : { value: '' };
	const move = ( from, to ) => {
		const next = [ ...items ];
		next.splice( to, 0, next.splice( from, 1 )[ 0 ] );
		set( next );
	};
	if ( def.kind === 'enum' ) {
		const chosen = items.map( ( item ) => item.value );
		return (
			<fieldset className="lfst-schema-group">
				<legend>{ label }</legend>
				<div className="lfst-schema-checks">
					{ Object.entries( def.options ).map( ( [ value, text ] ) => <CheckboxControl __nextHasNoMarginBottom key={ value } label={ text } checked={ chosen.includes( value ) } onChange={ ( on ) => set( Object.keys( def.options ).filter( ( v ) => ( v === value ? on : chosen.includes( v ) ) ).map( ( v ) => ( { value: v } ) ) ) } /> ) }
				</div>
			</fieldset>
		);
	}
	return (
		<fieldset className="lfst-schema-group">
			<legend>{ label }</legend>
			{ def.help && <p className="description">{ def.help }</p> }
			{ ! node && base && <p>{ __( 'Using the default.', 'liteforge-site-tools' ) }</p> }
			{ items.map( ( item, index ) => {
				/* translators: 1: field name, 2: position. */
				const name = sprintf( __( '%1$s %2$d', 'liteforge-site-tools' ), def.label, index + 1 );
				const Item = isNested( def ) ? NestedField : LeafField;
				return (
					<div className="lfst-schema-item" key={ index } role="group" aria-label={ name }>
						<Item def={ single } node={ item } onChange={ ( next ) => set( items.map( ( old, i ) => ( i === index ? next || { value: '' } : old ) ) ) } env={ env } label={ name } />
						<div className="lfst-schema-actions">
							{ /* translators: %s: item name. */ }
							<Button size="small" variant="tertiary" disabled={ index === 0 } accessibleWhenDisabled onClick={ () => move( index, index - 1 ) } aria-label={ sprintf( __( 'Move up: %s', 'liteforge-site-tools' ), name ) }>{ __( 'Move up', 'liteforge-site-tools' ) }</Button>
							{ /* translators: %s: item name. */ }
							<Button size="small" variant="tertiary" disabled={ index === items.length - 1 } accessibleWhenDisabled onClick={ () => move( index, index + 1 ) } aria-label={ sprintf( __( 'Move down: %s', 'liteforge-site-tools' ), name ) }>{ __( 'Move down', 'liteforge-site-tools' ) }</Button>
							{ /* translators: %s: item name. */ }
							<Button size="small" variant="tertiary" isDestructive onClick={ () => set( items.filter( ( x, i ) => i !== index ) ) } aria-label={ sprintf( __( 'Remove: %s', 'liteforge-site-tools' ), name ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button>
						</div>
					</div>
				);
			} ) }
			<div className="lfst-schema-actions">
				{ /* translators: %s: field name. */ }
				<Button variant="secondary" onClick={ () => set( [ ...items, blank ] ) } aria-label={ sprintf( __( 'Add to %s', 'liteforge-site-tools' ), def.label ) }>{ __( 'Add', 'liteforge-site-tools' ) }</Button>
				{ node && base && <Button variant="tertiary" onClick={ () => onChange( undefined ) }>{ __( 'Use the default', 'liteforge-site-tools' ) }</Button> }
			</div>
		</fieldset>
	);
}

/** Typed form for one item. Optional fields appear once added or set. */
export function FieldsForm( { fields, values, base = {}, onChange, env } ) {
	const [ added, setAdded ] = useState( [] );
	const entries = Object.entries( fields );
	const visible = ( [ key, def ] ) => def.level !== 'optional' || values[ key ] || base[ key ] || added.includes( key );
	const hidden = entries.filter( ( entry ) => ! visible( entry ) );
	return (
		<div className="lfst-schema-fields">
			{ entries.filter( visible ).map( ( [ key, def ] ) => {
				const Control = def.repeat ? RepeatField : isNested( def ) ? NestedField : LeafField;
				return <Control key={ key } def={ def } node={ values[ key ] } base={ base[ key ] } label={ levelLabel( def ) } env={ env } onChange={ ( node ) => onChange( node ? { ...values, [ key ]: node } : without( values, key ) ) } />;
			} ) }
			{ hidden.length > 0 && (
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Add an optional field', 'liteforge-site-tools' ) } value="" options={ [ { value: '', label: __( 'Choose a field', 'liteforge-site-tools' ) }, ...hidden.map( ( [ key, def ] ) => ( { value: key, label: def.label } ) ) ] } onChange={ ( key ) => key && setAdded( [ ...added, key ] ) } />
			) }
		</div>
	);
}

/** Specific type, guidance and fields for one item. */
export function TypeForm( { type, item, base, onChange, env } ) {
	const def = env.types[ type ];
	return (
		<div className="lfst-schema-fields">
			{ def.note && <p>{ def.note }</p> }
			<p><ExternalLink href={ def.docs }>{
				/* translators: %s: structured data type. */
				sprintf( __( 'Documentation for %s', 'liteforge-site-tools' ), def.label )
			}</ExternalLink></p>
			{ def.subtypes && <SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Specific type', 'liteforge-site-tools' ) } value={ item.subtype || '' } options={ [ { value: '', label: __( 'Default', 'liteforge-site-tools' ) }, ...def.subtypes.map( ( value ) => ( { value, label: value } ) ) ] } onChange={ ( subtype ) => onChange( { ...item, subtype } ) } /> }
			<FieldsForm fields={ def.fields } values={ obj( item.fields ) } base={ base } env={ env } onChange={ ( fields ) => onChange( { ...item, fields } ) } />
		</div>
	);
}

/** Shared lookups for the form controls. */
export function useEnv( entities, siteOnly = false ) {
	return useMemo( () => ( { types: window.lfstSchema.types, bindings: window.lfstSchema.bindings, entities, siteOnly } ), [ entities, siteOnly ] );
}
