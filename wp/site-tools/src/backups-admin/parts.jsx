import { CheckboxControl } from '@wordpress/components';

/** Checkboxes for the parts of a site. */
export function PartsField( { legend, parts, value, onChange, disabled } ) {
	return (
		<fieldset className="lfst-field lfst-backups-parts">
			<legend>{ legend }</legend>
			{ parts.map( ( p ) => (
				<div key={ p.id }>
					<CheckboxControl __nextHasNoMarginBottom label={ p.label } disabled={ disabled || !! p.blocked } help={ p.blocked || undefined } checked={ value.includes( p.id ) } onChange={ ( on ) => onChange( on ? [ ...value, p.id ] : value.filter( ( id ) => id !== p.id ) ) } />
					{ p.lines?.length > 0 && <ul>{ p.lines.map( ( line ) => <li key={ line }>{ line }</li> ) }</ul> }
				</div>
			) ) }
		</fieldset>
	);
}
