import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Notice, SelectControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { bytes, count, fileName, ms, read, send, when } from './api.js';
import { asVisitor, fileCaching, measure, reason, SIZES } from './measure.js';
import { findingsOf } from './findings.js';
import { Comparison, ROWS, Tiles } from './figures.jsx';
import { PagePicker } from './picker.jsx';

const LEVELS = { high: __( 'Important', 'liteforge-site-tools' ), medium: __( 'Worth fixing', 'liteforge-site-tools' ), low: __( 'Small gain', 'liteforge-site-tools' ) };
const KINDS = { page: __( 'Page', 'liteforge-site-tools' ), image: __( 'Picture', 'liteforge-site-tools' ), script: __( 'Script', 'liteforge-site-tools' ), style: __( 'Style sheet', 'liteforge-site-tools' ), font: __( 'Font', 'liteforge-site-tools' ), media: __( 'Video or sound', 'liteforge-site-tools' ), other: __( 'Other', 'liteforge-site-tools' ) };
const STAGES = {
	boot: __( 'Start WordPress and the plugins loaded first', 'liteforge-site-tools' ),
	init: __( 'Start the theme and remaining plugins', 'liteforge-site-tools' ),
	query: __( 'Find the content', 'liteforge-site-tools' ),
	build: __( 'Build the page', 'liteforge-site-tools' ),
};
const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

/** One suggestion with its reason, its fix and, where it is safe, a button that applies it. */
export function Finding( { item, apply, busy } ) {
	return (
		<li data-level={ item.level }>
			<details>
				<summary><strong>{ item.title }</strong> <span>({ LEVELS[ item.level ] })</span></summary>
				<div className="lfst-speed-body">
					<h4>{ __( 'Why it matters', 'liteforge-site-tools' ) }</h4>
					<p>{ item.why }</p>
					{ item.items?.length > 0 && <ul className="lfst-speed-items">{ item.items.map( ( text, i ) => <li key={ i }>{ text }</li> ) }</ul> }
					<h4>{ __( 'What to do', 'liteforge-site-tools' ) }</h4>
					<p>{ item.fix }</p>
					<div className="lfst-speed-actions">
						{ item.action && apply && <Button variant="primary" isBusy={ busy } disabled={ busy } onClick={ () => apply( item.action ) }>{ item.action.text || __( 'Switch on this fix', 'liteforge-site-tools' ) }</Button> }
						{ item.links?.map( ( l ) => <Button key={ l.url } variant="secondary" href={ l.url }>{ l.text }</Button> ) }
					</div>
					{ item.action && apply && <p className="description">{ __( 'You can undo it under Fixes. Clear your page cache afterwards, if you use one.', 'liteforge-site-tools' ) }</p> }
				</div>
			</details>
		</li>
	);
}

/** Table of files, for the largest and the slowest ones. */
function Files( { title, files } ) {
	return (
		<details>
			<summary>{ title }</summary>
			<div className="lfst-speed-scroll">
				<table className="widefat striped">
					<thead><tr>
						<th scope="col">{ __( 'File', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'Kind', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'Size', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'Time', 'liteforge-site-tools' ) }</th>
					</tr></thead>
					<tbody>{ files.slice( 0, 10 ).map( ( f, i ) => <tr key={ i }>
						<td title={ f.url }>{ f.kind === 'page' ? __( 'The page itself', 'liteforge-site-tools' ) : fileName( f.url ) }</td>
						<td>{ KINDS[ f.kind ] }</td>
						<td>{ f.size === null ? __( 'Hidden', 'liteforge-site-tools' ) : bytes( f.size ) }</td>
						<td>{ ms( f.time ) }{ f.cached && ` (${ __( 'kept by this browser', 'liteforge-site-tools' ) })` }</td>
					</tr> ) }</tbody>
				</table>
			</div>
		</details>
	);
}

/** How WordPress built the tested page. */
function Building( { facts, visitor } ) {
	return (
		<details>
			<summary>{ __( 'How the server built the page', 'liteforge-site-tools' ) }</summary>
			{ facts ? <>
				<p>{ sprintf( /* translators: 1: time, 2: number of queries, 3: time, 4: size. */ __( 'WordPress needed %1$s, with %2$s database queries that took %3$s, and up to %4$s of memory. It built the page fresh, as for a visitor who is not signed in. Watching the queries adds a little time.', 'liteforge-site-tools' ), ms( facts.ms ), count( facts.database.queries ), ms( facts.database.ms ), bytes( facts.memory ) ) }</p>
				<table className="widefat striped"><tbody>{ Object.entries( facts.stages ).map( ( [ name, time ] ) => <tr key={ name }><th scope="row">{ STAGES[ name ] }</th><td>{ ms( time ) }</td></tr> ) }</tbody></table>
				<p className="description">{ __( 'How much of this each plugin uses cannot be measured reliably, so it is not shown. To find out, switch a plugin off on a test copy of the site and check again.', 'liteforge-site-tools' ) }</p>
				{ facts.database.slowest.length > 0 && <>
					<h4>{ __( 'Slowest database queries', 'liteforge-site-tools' ) }</h4>
					<ul className="lfst-speed-queries">{ facts.database.slowest.map( ( q, i ) => <li key={ i }><strong>{ q.ms } ms</strong> <code>{ q.sql }</code> { q.by }</li> ) }</ul>
				</> }
				{ facts.database.repeated.length > 0 && <>
					<h4>{ __( 'Queries that were repeated', 'liteforge-site-tools' ) }</h4>
					<ul className="lfst-speed-queries">{ facts.database.repeated.map( ( q, i ) => <li key={ i }><strong>{ q.count } ×</strong> <code>{ q.sql }</code></li> ) }</ul>
				</> }
			</> : <p>{ __( 'WordPress did not measure this page. A cache may have answered instead, or the page stopped with an error.', 'liteforge-site-tools' ) }</p> }
			<h4>{ __( 'What a visitor gets', 'liteforge-site-tools' ) }</h4>
			{ visitor ? <ul>
				<li>{ sprintf( /* translators: 1: time, 2: time. */ __( 'Two requests in a row were answered after %1$s and %2$s.', 'liteforge-site-tools' ), ms( visitor.first ), ms( visitor.second ) ) }</li>
				{ visitor.status >= 400 && <li>{ sprintf( /* translators: %d: HTTP status. */ __( 'The server answered with error %d. The page may need a password.', 'liteforge-site-tools' ), visitor.status ) }</li> }
				<li>{ visitor.cache ? `${ visitor.cache.hit ? __( 'A page cache answered.', 'liteforge-site-tools' ) : __( 'There is a page cache, but it did not answer this time.', 'liteforge-site-tools' ) } (${ visitor.cache.by })` : __( 'No sign of a page cache. Some caches do not say that they are there.', 'liteforge-site-tools' ) }</li>
				<li>{ visitor.encoding ? sprintf( /* translators: %s: name of a compression method. */ __( 'The page is compressed (%s).', 'liteforge-site-tools' ), visitor.encoding ) : __( 'No compression was seen.', 'liteforge-site-tools' ) }</li>
				<li>{ visitor.control ? <>{ __( 'Caching rule for the page:', 'liteforge-site-tools' ) } <code>{ visitor.control }</code></> : __( 'The page has no caching rule.', 'liteforge-site-tools' ) }</li>
			</ul> : <p>{ __( 'The page could not be requested as a visitor.', 'liteforge-site-tools' ) }</p> }
		</details>
	);
}

/** Result of a check. */
function Result( { check, server, settings, apply, saving } ) {
	const findings = findingsOf( check, server, settings );
	const { files } = check.detail;
	const known = files.filter( ( f ) => f.size !== null );
	return (
		<section aria-label={ __( 'Result', 'liteforge-site-tools' ) }>
			<h3>{ sprintf( /* translators: 1: page title or address, 2: phone or large screen. */ __( '%1$s, %2$s', 'liteforge-site-tools' ), check.facts && check.facts.page !== 'other' ? check.facts.about.title : check.detail.landed, check.device === 'phone' ? __( 'phone size', 'liteforge-site-tools' ) : __( 'large screen', 'liteforge-site-tools' ) ) }</h3>
			{ check.detail.moved && <Notice status="info" isDismissible={ false }>{ sprintf( /* translators: %s: address. */ __( 'This address sends visitors on to %s. That page was measured, and the detour costs extra time.', 'liteforge-site-tools' ), check.detail.landed ) }</Notice> }
			{ check.facts?.status >= 400 && <Notice status="warning" isDismissible={ false }>{ sprintf( /* translators: %d: HTTP status. */ __( 'This is not a normal page. The site answered with error %d.', 'liteforge-site-tools' ), check.facts.status ) }</Notice> }
			<Tiles figures={ check.result } />
			{ check.runs > 1 && <p>{ sprintf( /* translators: %s: list of times. */ __( 'The page was loaded three times, complete after %s. The figures are from the middle one.', 'liteforge-site-tools' ), check.loads.map( ms ).join( ', ' ) ) }</p> }
			{ check.result.cached > 0 && <p>{ sprintf( /* translators: 1: number of files, 2: number of files. */ _n( '%1$d of %2$d files was already kept by this browser, so somebody who visits for the first time waits longer. Sizes are counted as if everything had to be downloaded.', '%1$d of %2$d files were already kept by this browser, so somebody who visits for the first time waits longer. Sizes are counted as if everything had to be downloaded.', check.result.cached, 'liteforge-site-tools' ), check.result.cached, check.result.requests ) }</p> }
			<h3>{ __( 'Suggestions', 'liteforge-site-tools' ) }</h3>
			{ findings.length ? <ul className="lfst-speed-list">{ findings.map( ( f ) => <Finding key={ f.id } item={ f } apply={ apply } busy={ saving } /> ) }</ul> : <p>{ __( 'Nothing that this check looks for needs fixing.', 'liteforge-site-tools' ) }</p> }
			<h3>{ __( 'Details', 'liteforge-site-tools' ) }</h3>
			<div className="lfst-speed-details">
				<details>
					<summary>{ __( 'All figures', 'liteforge-site-tools' ) }</summary>
					<table className="widefat striped"><tbody>{ ROWS.map( ( [ name, format, label ] ) => <tr key={ name }><th scope="row">{ label }</th><td>{ format( check.figures[ name ] ) }</td></tr> ) }</tbody></table>
					{ check.result.unknown > 0 && <p className="description">{ __( 'Other servers can hide the size of their files. Those files are counted, but their size is not included.', 'liteforge-site-tools' ) }</p> }
				</details>
				<Files title={ __( 'Largest files', 'liteforge-site-tools' ) } files={ [ ...known ].sort( ( a, b ) => b.size - a.size ) } />
				<Files title={ __( 'Slowest files', 'liteforge-site-tools' ) } files={ [ ...files ].sort( ( a, b ) => b.time - a.time ) } />
				<Building facts={ check.facts } visitor={ check.visitor } />
			</div>
			{ check.detail.pictures?.more > 0 && <p className="description">{ __( 'Only the first 150 pictures were looked at.', 'liteforge-site-tools' ) }</p> }
			{ check.earlier && <>
				<h3>{ __( 'Compared with the check before', 'liteforge-site-tools' ) }</h3>
				<p>{ sprintf( /* translators: %s: date and time. */ __( 'Earlier check: %s. Times differ from run to run, even when nothing has changed.', 'liteforge-site-tools' ), when( check.earlier.time ) ) }</p>
				<Comparison before={ check.earlier.figures } after={ check.figures } />
			</> }
		</section>
	);
}

/** Starts a check and shows its result. */
export function Check( { server, settings, check, setCheck, setHistory, form, setForm, apply, saving } ) {
	const [ step, setStep ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const place = useRef();
	const control = useRef();
	useEffect( () => () => control.current?.abort(), [] );
	const set = ( change ) => setForm( { ...form, ...change } );

	const run = async () => {
		const [ width, height ] = SIZES[ form.device ];
		// The window has to be opened during the click, otherwise the browser blocks it.
		const popup = form.popup ? window.open( 'about:blank', 'lfst-speed', `popup,width=${ width },height=${ height }` ) : null;
		setError( '' );
		if ( form.popup && ! popup ) {
			setError( __( 'The browser blocked the window. Allow pop-ups for this site and start again.', 'liteforge-site-tools' ) );
			return;
		}
		const stop = new AbortController();
		control.current = stop;
		setCheck( null );
		setStep( __( 'Starting…', 'liteforge-site-tools' ) );
		try {
			place.current.scrollIntoView( { block: 'nearest' } );
			const outcome = await measure( {
				prepare: () => send( '/start', { url: form.page } ),
				place: place.current, popup, device: form.device, runs: form.runs, signal: stop.signal,
				onStep: ( n ) => setStep( sprintf( /* translators: 1: number of this load, 2: number of loads. */ __( 'Loading the page, %1$d of %2$d. Keep it in view.', 'liteforge-site-tools' ), n, form.runs ) ),
			} );
			popup?.close();
			setStep( __( 'Looking at the answer of the server…', 'liteforge-site-tools' ) );
			const [ facts, visitor, caching ] = await Promise.all( [
				read( `/facts?id=${ outcome.probe.id }` ).catch( () => null ),
				asVisitor( outcome.probe.url ),
				fileCaching( outcome.detail.files ),
			] );
			const figures = {};
			ROWS.forEach( ( [ name ] ) => { figures[ name ] = outcome.result[ name ] ?? null; } );
			figures.serverMs = facts?.ms ?? null;
			figures.queries = facts?.database.queries ?? null;
			let list = null;
			try {
				list = await send( '/checks', { url: outcome.probe.url, page: facts?.page || 'other', device: form.device, runs: form.runs, figures } );
				setHistory( list );
			} catch ( e ) {
				setError( `${ __( 'The result could not be added to the history.', 'liteforge-site-tools' ) } ${ e.message }` );
			}
			const earlier = list?.slice( 1 ).find( ( c ) => c.path === list[ 0 ].path && c.device === list[ 0 ].device ) || null;
			setCheck( { ...outcome, facts, visitor, caching, figures, earlier } );
		} catch ( e ) {
			setError( reason( e ) );
		}
		popup?.close();
		control.current = null;
		setStep( '' );
	};

	return (
		<>
			<Notice status="info" isDismissible={ false }>{ __( 'This check loads the page in your own browser and measures it there. The figures are for this computer and this internet connection. They are not a Google score, and visitors with other devices get other results.', 'liteforge-site-tools' ) }</Notice>
			<div className="lfst-speed-form">
				<PagePicker value={ form.page } onChange={ ( page ) => set( { page } ) } disabled={ !! step } />
				<SelectControl { ...field } label={ __( 'Size', 'liteforge-site-tools' ) } help={ __( 'Only the size of the page changes. Speed is that of this computer.', 'liteforge-site-tools' ) } value={ form.device } disabled={ !! step } options={ [ { value: 'phone', label: __( 'Phone', 'liteforge-site-tools' ) }, { value: 'desktop', label: __( 'Large screen', 'liteforge-site-tools' ) } ] } onChange={ ( device ) => set( { device } ) } />
				<SelectControl { ...field } label={ __( 'Load the page', 'liteforge-site-tools' ) } help={ __( 'Three times is steadier and better for comparing.', 'liteforge-site-tools' ) } value={ String( form.runs ) } disabled={ !! step } options={ [ { value: '3', label: __( 'Three times, use the middle one', 'liteforge-site-tools' ) }, { value: '1', label: __( 'Once', 'liteforge-site-tools' ) } ] } onChange={ ( runs ) => set( { runs: Number( runs ) } ) } />
			</div>
			<CheckboxControl __nextHasNoMarginBottom label={ __( 'Open the page in its own window', 'liteforge-site-tools' ) } help={ __( 'Use this if your site does not allow its pages in a frame.', 'liteforge-site-tools' ) } checked={ form.popup } disabled={ !! step } onChange={ ( popup ) => set( { popup } ) } />
			<div className="lfst-speed-actions">
				{ step ? <Button variant="secondary" onClick={ () => control.current?.abort() }>{ __( 'Stop', 'liteforge-site-tools' ) }</Button> : <Button variant="primary" disabled={ ! server } onClick={ run }>{ check ? __( 'Check again', 'liteforge-site-tools' ) : __( 'Check this page', 'liteforge-site-tools' ) }</Button> }
				<span role="status">{ step }</span>
			</div>
			<p className="description">{ __( 'The page opens as a visitor sees it. Visitor counters on the page may count these loads. To measure a first visit, sign in from a new private window and choose "Once".', 'liteforge-site-tools' ) }</p>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<div className="lfst-speed-place" ref={ place } />
			{ check && server && <Result check={ check } server={ server } settings={ settings } apply={ apply } saving={ saving } /> }
		</>
	);
}
