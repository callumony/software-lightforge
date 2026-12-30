import { __ } from '@wordpress/i18n';
import { bytes, count, ms, shift } from './api.js';
import { grade } from './findings.js';

const WORDS = { good: __( 'Good', 'liteforge-site-tools' ), fair: __( 'Could be better', 'liteforge-site-tools' ), poor: __( 'Slow', 'liteforge-site-tools' ) };
const JUMPS = { ...WORDS, poor: __( 'Jumps a lot', 'liteforge-site-tools' ) };

/** Names, formats and explanations of all figures. The first ones are the most important. */
export const ROWS = [
	[ 'lcp', ms, __( 'Largest element visible (LCP)', 'liteforge-site-tools' ), __( 'When the largest picture or text of the first screen appeared.', 'liteforge-site-tools' ) ],
	[ 'cls', shift, __( 'Jumping (CLS)', 'liteforge-site-tools' ), __( 'How much the content moved while loading. 0 is best.', 'liteforge-site-tools' ) ],
	[ 'load', ms, __( 'Everything loaded', 'liteforge-site-tools' ), __( 'When all files needed at the start had arrived.', 'liteforge-site-tools' ) ],
	[ 'longTime', ms, __( 'Busy time', 'liteforge-site-tools' ), __( 'Sum of all tasks that kept the page busy for more than 50 ms.', 'liteforge-site-tools' ) ],
	[ 'ttfb', ms, __( 'First answer of the server', 'liteforge-site-tools' ), '' ],
	[ 'fcp', ms, __( 'First text or picture visible', 'liteforge-site-tools' ), '' ],
	[ 'longCount', count, __( 'Long tasks', 'liteforge-site-tools' ), '' ],
	[ 'requests', count, __( 'Files', 'liteforge-site-tools' ), '' ],
	[ 'bytes', bytes, __( 'Size of all files', 'liteforge-site-tools' ), '' ],
	[ 'images', count, __( 'Pictures', 'liteforge-site-tools' ), '' ],
	[ 'imageBytes', bytes, __( 'Size of pictures', 'liteforge-site-tools' ), '' ],
	[ 'scripts', count, __( 'Scripts', 'liteforge-site-tools' ), '' ],
	[ 'scriptBytes', bytes, __( 'Size of scripts', 'liteforge-site-tools' ), '' ],
	[ 'styles', count, __( 'Style sheets', 'liteforge-site-tools' ), '' ],
	[ 'styleBytes', bytes, __( 'Size of style sheets', 'liteforge-site-tools' ), '' ],
	[ 'fonts', count, __( 'Fonts', 'liteforge-site-tools' ), '' ],
	[ 'fontBytes', bytes, __( 'Size of fonts', 'liteforge-site-tools' ), '' ],
	[ 'blocking', count, __( 'Files that hold back the page', 'liteforge-site-tools' ), '' ],
	[ 'cached', count, __( 'Files this browser already had', 'liteforge-site-tools' ), '' ],
	[ 'unknown', count, __( 'Files of unknown size', 'liteforge-site-tools' ), '' ],
	[ 'serverMs', ms, __( 'WordPress built the page in', 'liteforge-site-tools' ), '' ],
	[ 'queries', count, __( 'Database queries', 'liteforge-site-tools' ), '' ],
];

/** A word for a value, so that colour is not the only sign. */
export function Grade( { name, value } ) {
	const level = grade( name, value );
	return level ? <span className="lfst-speed-grade" data-grade={ level }>{ ( name === 'cls' ? JUMPS : WORDS )[ level ] }</span> : null;
}

/** The four most important figures of a check. */
export function Tiles( { figures } ) {
	return (
		<ul className="lfst-speed-tiles">
			{ ROWS.slice( 0, 4 ).map( ( [ name, format, label, help ] ) => (
				<li key={ name }>
					<span>{ label }</span>
					<strong>{ figures[ name ] === null || figures[ name ] === undefined ? __( 'Not available in this browser', 'liteforge-site-tools' ) : format( figures[ name ] ) }</strong>
					{ ( name === 'lcp' || name === 'cls' ) && <Grade name={ name } value={ figures[ name ] } /> }
					<small>{ help }</small>
				</li>
			) ) }
		</ul>
	);
}

/** Difference between two values in words. For every figure here, less is better or neutral. */
function Change( { name, format, from, to } ) {
	if ( from === null || from === undefined || to === null || to === undefined ) return '–';
	const step = to - from;
	if ( format( Math.abs( step ) ) === format( 0 ) ) return __( 'No change', 'liteforge-site-tools' );
	const neutral = name === 'cached' || name === 'unknown';
	return <span data-change={ neutral ? '' : step < 0 ? 'less' : 'more' }>{ step < 0 ? '−' : '+' }{ format( Math.abs( step ) ) }</span>;
}

/** Two checks side by side. */
export function Comparison( { before, after } ) {
	return (
		<table className="widefat striped lfst-speed-table">
			<thead><tr>
				<th scope="col">{ __( 'Figure', 'liteforge-site-tools' ) }</th>
				<th scope="col">{ __( 'Before', 'liteforge-site-tools' ) }</th>
				<th scope="col">{ __( 'After', 'liteforge-site-tools' ) }</th>
				<th scope="col">{ __( 'Difference', 'liteforge-site-tools' ) }</th>
			</tr></thead>
			<tbody>{ ROWS.map( ( [ name, format, label ] ) => (
				<tr key={ name }>
					<th scope="row">{ label }</th>
					<td>{ format( before[ name ] ) }</td>
					<td>{ format( after[ name ] ) }</td>
					<td><Change name={ name } format={ format } from={ before[ name ] } to={ after[ name ] } /></td>
				</tr>
			) ) }</tbody>
		</table>
	);
}
