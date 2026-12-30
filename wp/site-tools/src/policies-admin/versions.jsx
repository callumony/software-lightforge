/* @jsxRuntime classic */
import { Button, Notice, SelectControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { readDifference } from './api.js';

const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

/** Lines that were added and removed. Long stretches without a change are left out. */
function Lines( { lines } ) {
	const near = ( at ) => lines.slice( Math.max( 0, at - 1 ), at + 2 ).some( ( line ) => line.type !== 'same' );
	if ( ! lines.some( ( line ) => line.type !== 'same' ) ) return <p>{ __( 'The text is the same.', 'liteforge-site-tools' ) }</p>;
	return (
		<ul className="lfst-policies-lines">
			{ lines.map( ( line, i ) => {
				if ( line.type === 'same' && ! near( i ) ) return null;
				if ( line.type === 'same' ) return <li key={ i }>{ line.text }</li>;
				const isNew = line.type === 'added';
				const Tag = isNew ? 'ins' : 'del';
				return <li key={ i } className={ `is-${ line.type }` }><strong>{ isNew ? __( 'Added:', 'liteforge-site-tools' ) : __( 'Removed:', 'liteforge-site-tools' ) }</strong> <Tag>{ line.text }</Tag></li>;
			} ) }
		</ul>
	);
}

/** Kept versions, and what differs between two of them. */
export function Versions( { state } ) {
	const [ policy, setPolicy ] = useState( 'privacy' );
	const [ pair, setPair ] = useState( {} );
	const [ lines, setLines ] = useState( null );
	const [ error, setError ] = useState( '' );
	const list = state.versions.filter( ( version ) => version.policy === policy );
	if ( ! state.versions.length ) return <p>{ __( 'No versions yet. Make the first drafts under “Drafts and pages”.', 'liteforge-site-tools' ) }</p>;
	const current = state.policies.find( ( one ) => one.id === policy );
	const page = current.page || current.live;
	const options = [
		...( page ? [ { value: '0', label: sprintf( /* translators: %s: status of a page. */ __( 'Text of the page (%s)', 'liteforge-site-tools' ), page.status ) } ] : [] ),
		...list.map( ( version ) => ( { value: String( version.id ), label: sprintf( /* translators: 1: version number, 2: date. */ __( 'Version %1$d, %2$s', 'liteforge-site-tools' ), version.number, version.date ) } ) ),
	];
	const has = ( value ) => options.some( ( option ) => option.value === value );
	const newest = String( list[ 0 ]?.id ?? '' );
	const from = has( pair.from ) ? pair.from : String( ( list[ 1 ] || list[ 0 ] )?.id ?? '' );
	const to = has( pair.to ) ? pair.to : newest;
	const choose = ( next ) => { setPair( { from, to, ...next } ); setLines( null ); };
	const compare = async () => {
		setError( '' );
		try {
			setLines( await readDifference( policy, from, to ) );
		} catch ( e ) {
			setLines( null );
			setError( e.message );
		}
	};
	return (
		<>
			<div className="lfst-policies-row is-fields">
				<SelectControl { ...field } label={ __( 'Policy', 'liteforge-site-tools' ) } value={ policy } options={ state.policies.map( ( one ) => ( { value: one.id, label: one.title } ) ) } onChange={ ( value ) => { setPolicy( value ); setPair( {} ); setLines( null ); } } />
				<SelectControl { ...field } label={ __( 'Older text', 'liteforge-site-tools' ) } value={ from } options={ options } onChange={ ( value ) => choose( { from: value } ) } />
				<SelectControl { ...field } label={ __( 'Newer text', 'liteforge-site-tools' ) } value={ to } options={ options } onChange={ ( value ) => choose( { to: value } ) } />
				<Button __next40pxDefaultSize variant="primary" disabled={ ! list.length } onClick={ compare }>{ __( 'Compare', 'liteforge-site-tools' ) }</Button>
			</div>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<div role="status">{ lines && <Lines lines={ lines } /> }</div>
			<h2>{ __( 'Kept versions', 'liteforge-site-tools' ) }</h2>
			<table className="widefat striped">
				<thead><tr><th scope="col">{ __( 'Version', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Made on', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'By', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'File', 'liteforge-site-tools' ) }</th></tr></thead>
				<tbody>
					{ list.map( ( version ) => (
						<tr key={ version.id }>
							<th scope="row">{ version.number }</th>
							<td>{ version.date }</td>
							<td>{ version.author }</td>
							<td><a href={ version.download }>{ sprintf( /* translators: %d: version number. */ __( 'Download version %d', 'liteforge-site-tools' ), version.number ) }</a></td>
						</tr>
					) ) }
				</tbody>
			</table>
		</>
	);
}
