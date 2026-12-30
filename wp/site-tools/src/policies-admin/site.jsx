/* @jsxRuntime classic */
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/** Links to the places where something was found. */
export function Places( { where } ) {
	return (
		<ul className="lfst-policies-places">
			{ where.map( ( place, i ) => <li key={ i }>{ place.url ? <a href={ place.url }>{ place.label }</a> : place.label }</li> ) }
		</ul>
	);
}

/** Everything the scan found, and what it could not find out. */
export function Site( { state, run, busy } ) {
	const types = [ ...new Set( state.findings.map( ( finding ) => finding.typeLabel ) ) ];
	return (
		<>
			<p>{ __( 'This is read from the site each time you open this screen. It covers published content only.', 'liteforge-site-tools' ) }</p>
			<Button variant="secondary" isBusy={ busy } disabled={ busy } onClick={ () => run() }>{ __( 'Read the site again', 'liteforge-site-tools' ) }</Button>
			{ types.map( ( type ) => (
				<section key={ type } aria-label={ type }>
					<h2>{ type }</h2>
					<table className="widefat striped">
						<thead><tr><th scope="col">{ __( 'What', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Details', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Found in', 'liteforge-site-tools' ) }</th></tr></thead>
						<tbody>
							{ state.findings.filter( ( finding ) => finding.typeLabel === type ).map( ( finding ) => (
								<tr key={ finding.id }>
									<th scope="row">{ finding.title }</th>
									<td>{ finding.facts.join( ' ' ) }</td>
									<td><Places where={ finding.where } /></td>
								</tr>
							) ) }
						</tbody>
					</table>
				</section>
			) ) }
			<h2>{ __( 'What cannot be known from here', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'Find these out yourself. They are also listed at the start of every draft.', 'liteforge-site-tools' ) }</p>
			<ul className="lfst-policies-list">{ state.unknown.map( ( text ) => <li key={ text }>{ text }</li> ) }</ul>
		</>
	);
}
