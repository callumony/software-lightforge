/* @jsxRuntime classic */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, ExternalLink, Notice, Spinner } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { call } from './api.js';
import { StaleNote, TROUBLE } from './labels.jsx';

const IMPACT = {
	critical: __( 'Shuts people out', 'liteforge-site-tools' ),
	serious: __( 'Serious barrier', 'liteforge-site-tools' ),
	moderate: __( 'Makes use harder', 'liteforge-site-tools' ),
	minor: __( 'Small nuisance', 'liteforge-site-tools' ),
};
const WIDTH = { desktop: __( 'only at computer width', 'liteforge-site-tools' ), phone: __( 'only at phone width', 'liteforge-site-tools' ) };

/** A colour with a sample beside its code. */
function Colour( { value } ) {
	return <><span className="lfst-a11y-colour" style={ { background: value } } /> <code>{ value }</code></>;
}

/** Explains the contrast that was measured. */
function Contrast( { value } ) {
	const [ found, needed, text, background ] = value.split( '|' );
	return (
		<p>
			{ sprintf( /* translators: 1: contrast, such as 2.9. 2: contrast, such as 4.5. */ __( 'The contrast is %1$s to 1. It needs at least %2$s to 1.', 'liteforge-site-tools' ), found, needed ) }{ ' ' }
			{ __( 'Text:', 'liteforge-site-tools' ) } <Colour value={ text } />. { __( 'Background:', 'liteforge-site-tools' ) } <Colour value={ background } />.
		</p>
	);
}

/** One element with its place, a link to the editor and its code. */
function Item( { item, name } ) {
	return (
		<li>
			<p>
				{ item.block && <strong>{ sprintf( /* translators: %s: name of a block. */ __( 'Block: %s.', 'liteforge-site-tools' ), item.block ) } </strong> }
				{ item.place.label }
				{ item.widths.length === 1 && `, ${ WIDTH[ item.widths[ 0 ] ] }` }.{ ' ' }
				{ item.place.edit && <a href={ item.place.edit }>{ __( 'Edit', 'liteforge-site-tools' ) }<span className="screen-reader-text"> { item.place.label }: { name }</span></a> }
			</p>
			{ item.contrast && <Contrast value={ item.contrast } /> }
			<pre className="lfst-a11y-code">{ item.html }</pre>
			<details>
				<summary>{ __( 'Where it is in the code', 'liteforge-site-tools' ) }</summary>
				<pre className="lfst-a11y-code">{ item.selector }</pre>
			</details>
		</li>
	);
}

/** One kind of finding: what is wrong, for whom, how to fix it, and where. */
function Finding( { finding, isReview } ) {
	const more = finding.total - finding.items.length;
	return (
		<li className="lfst-a11y-finding">
			<h4>{ finding.title }</h4>
			<p className="lfst-a11y-facts">
				{ ! isReview && IMPACT[ finding.impact ] && <span className={ `lfst-level ${ finding.impact === 'critical' || finding.impact === 'serious' ? 'is-problem' : 'is-look' }` }>{ IMPACT[ finding.impact ] }</span> }{ ' ' }
				{ sprintf( /* translators: %d: number of elements. */ _n( '%d place', '%d places', finding.total, 'liteforge-site-tools' ), finding.total ) }
				{ finding.criteria.length > 0 && `, WCAG ${ finding.criteria.join( ', ' ) }` }
			</p>
			<p><strong>{ __( 'Who it affects:', 'liteforge-site-tools' ) }</strong> { finding.who }</p>
			<p><strong>{ isReview ? __( 'If it is a problem:', 'liteforge-site-tools' ) : __( 'How to fix it:', 'liteforge-site-tools' ) }</strong> { finding.fix }</p>
			<details>
				<summary>{ __( 'Show the places', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { finding.title }</span></summary>
				<ol className="lfst-a11y-items">{ finding.items.map( ( item ) => <Item key={ item.selector } item={ item } name={ finding.title } /> ) }</ol>
				{ more > 0 && <p>{ sprintf( /* translators: %d: number of elements. */ _n( '%d more place is not listed. Fix these first and check the page again.', '%d more places are not listed. Fix these first and check the page again.', more, 'liteforge-site-tools' ), more ) }</p> }
			</details>
		</li>
	);
}

/** The latest result of one page. */
export function Results( { target, onBack, onCheck } ) {
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( '' );
	const heading = useRef();
	useEffect( () => {
		let here = true;
		call( `/results/${ target }` ).then( ( found ) => here && setResult( found ), ( e ) => here && setError( e.message ) );
		return () => { here = false; };
	}, [ target ] );
	useEffect( () => { heading.current?.focus(); }, [ result ] );
	const back = <Button variant="tertiary" onClick={ onBack }>{ __( 'Back to the list', 'liteforge-site-tools' ) }</Button>;
	if ( error ) return <>{ back }<Notice status="error" isDismissible={ false }>{ error }</Notice></>;
	if ( ! result ) return <>{ back }<Spinner /></>;
	const { page, problems, reviews } = result;
	return (
		<>
			{ back }
			<h3 ref={ heading } tabIndex={ -1 }>{ page.title }</h3>
			<p>
				{ page.checked && sprintf( /* translators: %s: date and time. */ __( 'Checked on %s at computer and phone width.', 'liteforge-site-tools' ), page.checked ) }{ ' ' }
				<ExternalLink href={ page.url }>{ __( 'View the page', 'liteforge-site-tools' ) }</ExternalLink>{ ' ' }
				{ page.edit && <a href={ page.edit }>{ __( 'Edit the page', 'liteforge-site-tools' ) }</a> }
			</p>
			{ page.trouble && <Notice status="warning" isDismissible={ false }>{ sprintf( /* translators: %s: date and time. */ __( 'The last try on %s did not work.', 'liteforge-site-tools' ), page.tried ) } { TROUBLE[ page.trouble ] }</Notice> }
			{ page.stale && <Notice status="warning" isDismissible={ false }><StaleNote page={ page } /></Notice> }
			<div className="lfst-a11y-row"><Button variant="secondary" onClick={ () => onCheck( page ) }>{ page.checked ? __( 'Check again', 'liteforge-site-tools' ) : __( 'Check this page', 'liteforge-site-tools' ) }</Button></div>
			{ page.checked && (
				<>
					<h3>{ __( 'Problems', 'liteforge-site-tools' ) }</h3>
					{ problems.length > 0
						? <ul className="lfst-a11y-findings">{ problems.map( ( finding ) => <Finding key={ finding.rule } finding={ finding } /> ) }</ul>
						: <p>{ __( 'The automatic check found no failure on this page. It finds only a part of all problems, so go through “Check by hand” too.', 'liteforge-site-tools' ) }</p> }
					<h3>{ __( 'Needs a person to check', 'liteforge-site-tools' ) }</h3>
					{ reviews.length > 0
						? <><p>{ __( 'The checker could not decide these. They may be fine. Look at each place yourself.', 'liteforge-site-tools' ) }</p><ul className="lfst-a11y-findings">{ reviews.map( ( finding ) => <Finding key={ finding.rule } finding={ finding } isReview /> ) }</ul></>
						: <p>{ __( 'The checker left nothing undecided on this page.', 'liteforge-site-tools' ) }</p> }
				</>
			) }
		</>
	);
}
