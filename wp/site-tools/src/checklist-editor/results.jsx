/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, Notice, Spinner, TextareaControl } from '@wordpress/components';
import { store as noticesStore } from '@wordpress/notices';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { data, runAudit } from './content.js';
import { canFix, fix, goBack } from './fix.js';
import { publishAnyway } from './gate.js';
import { store } from './store.js';

/** One sentence about an audit. */
export function summary( audit ) {
	const parts = [];
	/* translators: %d: number of checks. */
	if ( audit.failed ) parts.push( sprintf( _n( '%d must-have missing', '%d must-haves missing', audit.failed, 'liteforge-site-tools' ), audit.failed ) );
	/* translators: %d: number of checks. */
	if ( audit.warnings ) parts.push( sprintf( _n( '%d suggestion', '%d suggestions', audit.warnings, 'liteforge-site-tools' ), audit.warnings ) );
	return parts.length ? parts.join( ', ' ) : __( 'All checks passed.', 'liteforge-site-tools' );
}

/** Sends a small change that is stored right away, then checks again. */
function useChange() {
	const [ busy, setBusy ] = useState( false );
	const { createErrorNotice } = useDispatch( noticesStore );
	const post = useSelect( ( select ) => select( editorStore ).getCurrentPostId(), [] );
	const change = async ( path, values ) => {
		setBusy( true );
		try {
			await apiFetch( { path: `/liteforge/v1/checklist/${ path }`, method: 'POST', data: { post, ...values } } );
			await runAudit( { force: true } );
		} catch ( error ) {
			createErrorNotice( error.message, { type: 'snackbar' } );
		}
		setBusy( false );
	};
	return [ busy, change ];
}

/** An item the author ticks by hand. */
function Tick( { check } ) {
	const [ busy, change ] = useChange();
	const done = check.status === 'pass';
	return <CheckboxControl __nextHasNoMarginBottom label={ check.title } help={ done ? check.message : undefined } checked={ done } disabled={ busy } onChange={ ( value ) => change( 'tick', { item: check.id, done: value } ) } />;
}

/** One problem with a link to its place. */
function Issue( { check, issue } ) {
	const [ busy, change ] = useChange();
	const name = issue.message || check.title;
	return (
		<li>
			{ issue.message && <span>{ issue.message }</span> }
			{ canFix( issue ) && <Button variant="link" onClick={ () => fix( issue ) } aria-label={ sprintf( /* translators: %s: problem. */ __( 'Fix: %s', 'liteforge-site-tools' ), name ) }>{ __( 'Fix', 'liteforge-site-tools' ) }</Button> }
			{ issue.image && <Button variant="link" disabled={ busy } onClick={ () => change( 'decorative', { image: issue.image, decorative: true } ) } aria-label={ sprintf( /* translators: %s: file name. */ __( 'Mark as decorative: %s', 'liteforge-site-tools' ), name ) }>{ __( 'Mark as decorative', 'liteforge-site-tools' ) }</Button> }
		</li>
	);
}

/** Checks that failed, with their problems. */
export function Checks( { checks } ) {
	return (
		<ul className="lfst-checklist">
			{ checks.map( ( check ) => (
				<li key={ check.id } className={ `lfst-checklist__check is-${ check.level }` }>
					{ check.kind === 'tick' ? <Tick check={ check } /> : (
						<>
							<strong>{ check.title }</strong>
							<p>{ check.message }</p>
							{ check.issues.some( ( issue ) => issue.message || canFix( issue ) ) && <ul>{ check.issues.map( ( issue, i ) => <Issue key={ i } check={ check } issue={ issue } /> ) }</ul> }
							{ check.more > 0 && <p>{ sprintf( /* translators: %d: number of problems. */ _n( 'and %d more', 'and %d more', check.more, 'liteforge-site-tools' ), check.more ) }</p> }
						</>
					) }
				</li>
			) ) }
		</ul>
	);
}

/** Everything the last audit found. The heading level depends on the place. */
export function Results( { heading: Heading = 'h3' } ) {
	const { audit, running, error } = useSelect( ( select ) => select( store ).get(), [] );
	const retry = () => runAudit( { force: true } ).catch( () => {} );
	if ( error ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				<p>{ __( 'The checks could not run. You can still save and publish.', 'liteforge-site-tools' ) }</p>
				<Button variant="secondary" isBusy={ running } disabled={ running } onClick={ retry }>{ __( 'Try again', 'liteforge-site-tools' ) }</Button>
			</Notice>
		);
	}
	if ( ! audit ) return <p><Spinner /> { __( 'Checking…', 'liteforge-site-tools' ) }</p>;
	const failed = ( level ) => audit.checks.filter( ( c ) => c.level === level && c.status === 'fail' );
	const must = failed( 'must' );
	const nice = failed( 'nice' );
	const ticked = audit.checks.filter( ( c ) => c.kind === 'tick' && c.status === 'pass' );
	const rest = audit.checks.filter( ( c ) => c.kind !== 'tick' && c.status !== 'fail' );
	return (
		<>
			{ must.length > 0 && <><Heading>{ __( 'Must have', 'liteforge-site-tools' ) }</Heading><Checks checks={ must } /></> }
			{ nice.length > 0 && <><Heading>{ __( 'Nice to have', 'liteforge-site-tools' ) }</Heading><Checks checks={ nice } /></> }
			{ ticked.length > 0 && <Checks checks={ ticked } /> }
			{ rest.length > 0 && (
				<details>
					<summary>{ sprintf( /* translators: %d: number of checks. */ _n( '%d check without a problem', '%d checks without a problem', rest.length, 'liteforge-site-tools' ), rest.length ) }</summary>
					<ul className="lfst-checklist">{ rest.map( ( c ) => <li key={ c.id }><strong>{ c.title }</strong>{ c.message && <p>{ c.message }</p> }</li> ) }</ul>
				</details>
			) }
		</>
	);
}

/** Button texts by what the author wanted to do. */
const ANYWAY = {
	publish: __( 'Publish anyway', 'liteforge-site-tools' ),
	schedule: __( 'Schedule anyway', 'liteforge-site-tools' ),
	update: __( 'Update anyway', 'liteforge-site-tools' ),
};

/** Asks what to do about missing must-haves. */
export function Decision( { event, status, asked, message } ) {
	const reason = useSelect( ( select ) => select( store ).get().reason, [] );
	const { set } = useDispatch( store );
	const [ problem, setProblem ] = useState( '' );
	const heading = useRef();
	const field = useRef();
	useEffect( () => {
		if ( asked ) heading.current?.focus();
	}, [ asked ] );
	const go = () => {
		if ( data.reasonRequired && ! reason.trim() ) {
			setProblem( __( 'Enter a short reason first.', 'liteforge-site-tools' ) );
			field.current?.querySelector( 'textarea' )?.focus();
			return;
		}
		publishAnyway( status, reason.trim() );
	};
	return (
		<div className="lfst-checklist-decision">
			<p ref={ heading } tabIndex={ -1 }><strong>{ event === 'update' ? __( 'Must-haves are missing. The page is not updated yet.', 'liteforge-site-tools' ) : __( 'Must-haves are missing. The page is not published yet.', 'liteforge-site-tools' ) }</strong></p>
			{ message && <p>{ message }</p> }
			<div ref={ field }>
				<TextareaControl
					__nextHasNoMarginBottom
					rows={ 2 }
					maxLength={ 500 }
					label={ data.reasonRequired ? __( 'Reason for going ahead (required)', 'liteforge-site-tools' ) : __( 'Reason for going ahead (optional)', 'liteforge-site-tools' ) }
					help={ __( 'Stored in the audit log with your name.', 'liteforge-site-tools' ) }
					value={ reason }
					onChange={ ( value ) => { set( { reason: value } ); setProblem( '' ); } }
				/>
				{ problem && <p className="lfst-checklist-problem" role="alert">{ problem }</p> }
			</div>
			<div className="lfst-checklist-buttons">
				<Button __next40pxDefaultSize variant="primary" onClick={ goBack }>{ __( 'Go back', 'liteforge-site-tools' ) }</Button>
				<Button __next40pxDefaultSize variant="secondary" onClick={ go }>{ ANYWAY[ event ] }</Button>
			</div>
		</div>
	);
}
