/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, ComboboxControl, Notice, RadioControl, SelectControl, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { KINDS, QUERIES, STATUSES } from './labels.js';

const { home } = window.lfstRedirects;

export const EMPTY = { id: 0, kind: 'exact', source: '', target: '', postId: 0, postTitle: '', status: 301, query: 'ignore', ignoreSlash: true, ignoreCase: true, enabled: true };

const SOURCE_HELP = {
	exact: __( 'For example /about.html or /shop/item?id=3. Paste a full address if that is easier.', 'liteforge-site-tools' ),
	wildcard: __( 'Put * where the address varies, as in /blog/*. The new address can reuse that part as $1, a second * as $2.', 'liteforge-site-tools' ),
	regex: __( 'A regular expression for the path, starting with ^/. For example ^/news/(\\d+)$. Groups are available as $1 to $9.', 'liteforge-site-tools' ),
};

/** Name of the other site when the address leaves this one. */
function externalHost( target ) {
	try {
		const url = new URL( target );
		const bare = ( host ) => host.replace( /^www\./, '' );
		return bare( url.host ) === bare( new URL( home ).host ) ? '' : url.host;
	} catch {
		return '';
	}
}

function PagePicker( { value, title, onChange } ) {
	const [ options, setOptions ] = useState( value ? [ { value: String( value ), label: title } ] : [] );
	const [ error, setError ] = useState( '' );
	const timer = useRef();
	const search = ( text ) => {
		clearTimeout( timer.current );
		timer.current = setTimeout( () => {
			apiFetch( { path: addQueryArgs( '/wp/v2/search', { type: 'post', search: text, per_page: 20, _fields: 'id,title,url' } ) } ).then(
				( found ) => { setError( '' ); setOptions( found.map( ( p ) => ( { value: String( p.id ), label: `${ p.title || p.id } (${ decodeURI( p.url ).replace( home, '' ) || '/' })` } ) ) ); },
				( e ) => setError( e.message )
			);
		}, 250 );
	};
	useEffect( () => { search( '' ); return () => clearTimeout( timer.current ); }, [] );
	const list = value && ! options.some( ( o ) => o.value === String( value ) ) ? [ { value: String( value ), label: title || String( value ) }, ...options ] : options;
	return (
		<>
			<ComboboxControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'New page', 'liteforge-site-tools' ) } help={ __( 'Type to search. The redirect follows this page if its address changes.', 'liteforge-site-tools' ) } value={ value ? String( value ) : null } options={ list } onFilterValueChange={ search } onChange={ ( v ) => onChange( Number( v ) || 0, list.find( ( o ) => o.value === v )?.label || '' ) } />
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
		</>
	);
}

export function Editor( { initial, onSaved, onCancel } ) {
	const [ rule, setRule ] = useState( initial );
	const [ typed, setTyped ] = useState( ! initial.postId && !! ( initial.target || initial.id ) );
	const [ fixes, setFixes ] = useState( { remove: [], retarget: false } );
	const [ problem, setProblem ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const messages = useRef();
	// A change makes earlier findings out of date.
	const update = ( change ) => { setRule( { ...rule, ...change } ); setProblem( null ); setFixes( { remove: [], retarget: false } ); };
	useEffect( () => { if ( problem ) messages.current?.focus(); }, [ problem ] );

	const submit = async ( values = rule, extra = fixes, force = false ) => {
		setBusy( true );
		setProblem( null );
		const { id, kind, source, target, postId, status, query, ignoreSlash, ignoreCase, enabled } = values;
		const pick = ! typed || values !== rule ? postId : 0;
		try {
			const saved = await apiFetch( {
				path: `/liteforge/v1/redirects${ id ? `/${ id }` : '' }`,
				method: 'POST',
				data: { kind, source, target: pick ? '' : target, postId: pick, status: Number( status ), query, ignoreSlash, ignoreCase, enabled, force, ...extra },
			} );
			onSaved( saved );
		} catch ( e ) {
			setProblem( { message: e.message, issues: e.data?.issues || [] } );
			setBusy( false );
		}
	};
	const fix = ( { values, remove, retarget } ) => {
		const next = values ? { ...rule, ...values } : rule;
		const extra = { remove: [ ...fixes.remove, ...( remove || [] ) ], retarget: fixes.retarget || !! retarget };
		setRule( next );
		setFixes( extra );
		if ( values ) setTyped( ! values.postId );
		submit( next, extra );
	};
	const gone = Number( rule.status ) === 410;
	const host = typed && ! gone ? externalHost( rule.target ) : '';
	const onlyWarnings = problem?.issues.length > 0 && problem.issues.every( ( i ) => i.level === 'warning' );

	return (
		<form className="lfst-form lfst-redirect-editor" onSubmit={ ( e ) => { e.preventDefault(); submit(); } }>
			<h2>{ rule.id ? __( 'Edit redirect', 'liteforge-site-tools' ) : __( 'Add redirect', 'liteforge-site-tools' ) }</h2>
			<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ rule.kind === 'regex' ? __( 'Pattern for old addresses', 'liteforge-site-tools' ) : __( 'Old address', 'liteforge-site-tools' ) } help={ SOURCE_HELP[ rule.kind ] } value={ rule.source } spellCheck={ false } autoComplete="off" onChange={ ( source ) => update( { source, ...( rule.kind === 'exact' && source.includes( '*' ) ? { kind: 'wildcard' } : {} ) } ) } />
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Match', 'liteforge-site-tools' ) } value={ rule.kind } options={ KINDS } onChange={ ( kind ) => update( { kind } ) } />
			<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'What happened to it', 'liteforge-site-tools' ) } value={ String( rule.status ) } options={ STATUSES } onChange={ ( status ) => update( { status: Number( status ) } ) } />
			{ ! gone && (
				<>
					<RadioControl label={ __( 'Send visitors to', 'liteforge-site-tools' ) } selected={ typed ? 'url' : 'page' } options={ [ { value: 'page', label: __( 'A page on this site', 'liteforge-site-tools' ) }, { value: 'url', label: __( 'An address', 'liteforge-site-tools' ) } ] } onChange={ ( v ) => { setTyped( v === 'url' ); update( {} ); } } />
					{ typed
						? <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'New address', 'liteforge-site-tools' ) } help={ __( 'Start with / for this site or https:// for another site.', 'liteforge-site-tools' ) } value={ rule.target } spellCheck={ false } autoComplete="off" onChange={ ( target ) => update( { target } ) } />
						: <PagePicker value={ rule.postId } title={ rule.postTitle } onChange={ ( postId, postTitle ) => update( { postId, postTitle } ) } /> }
					{ host && <p className="lfst-redirect-external"><strong>{ __( 'Another site:', 'liteforge-site-tools' ) }</strong> { sprintf( /* translators: %s: site name. */ __( 'visitors leave this site and go to %s.', 'liteforge-site-tools' ), host ) }</p> }
				</>
			) }
			<details>
				<summary>{ __( 'More options', 'liteforge-site-tools' ) }</summary>
				<div className="lfst-form">
					<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Parameters after ?', 'liteforge-site-tools' ) } help={ __( 'An old address that contains ? always uses Require.', 'liteforge-site-tools' ) } value={ rule.kind !== 'regex' && rule.source.includes( '?' ) ? 'require' : rule.query } options={ QUERIES.filter( ( q ) => rule.kind !== 'regex' || q.value !== 'require' ) } onChange={ ( query ) => update( { query } ) } />
					<CheckboxControl __nextHasNoMarginBottom label={ __( 'Ignore capital letters', 'liteforge-site-tools' ) } checked={ rule.ignoreCase } onChange={ ( ignoreCase ) => update( { ignoreCase } ) } />
					{ rule.kind !== 'regex' && <CheckboxControl __nextHasNoMarginBottom label={ __( 'Ignore a slash at the end', 'liteforge-site-tools' ) } checked={ rule.ignoreSlash } onChange={ ( ignoreSlash ) => update( { ignoreSlash } ) } /> }
					<CheckboxControl __nextHasNoMarginBottom label={ __( 'Active', 'liteforge-site-tools' ) } checked={ rule.enabled } onChange={ ( enabled ) => update( { enabled } ) } />
				</div>
			</details>
			{ problem && (
				<div ref={ messages } tabIndex={ -1 } className="lfst-redirect-issues">
					{ ( ! problem.issues.length || problem.issues.length > 1 ) && <p>{ problem.message }</p> }
					{ problem.issues.map( ( issue ) => (
						<Notice key={ issue.code } status={ issue.level } isDismissible={ false } actions={ [
							...( issue.fix ? [ { label: issue.fix.label, onClick: () => fix( issue.fix ), variant: 'secondary' } ] : [] ),
							...( issue.link ? [ { label: issue.link.label, url: issue.link.url } ] : [] ),
						] }>{ issue.message }</Notice>
					) ) }
				</div>
			) }
			<div className="lfst-redirect-row">
				{ onlyWarnings
					? <Button __next40pxDefaultSize variant="primary" isBusy={ busy } disabled={ busy } onClick={ () => submit( rule, fixes, true ) }>{ __( 'Save anyway', 'liteforge-site-tools' ) }</Button>
					: <Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy }>{ __( 'Save redirect', 'liteforge-site-tools' ) }</Button> }
				<Button __next40pxDefaultSize variant="tertiary" onClick={ onCancel }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button>
			</div>
		</form>
	);
}
