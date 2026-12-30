/* @jsxRuntime classic */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Notice, ProgressBar, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { call } from './api.js';
import { StaleNote, TROUBLE } from './labels.jsx';
import { Results } from './results.jsx';
import { check, Trouble } from './runner.js';

/** Says what is known about a page. */
function State( { page } ) {
	if ( ! page.checked && ! page.trouble ) return __( 'Not checked yet', 'liteforge-site-tools' );
	return (
		<>
			{ page.trouble && <p><span className="lfst-level is-look">{ __( 'Could not be checked', 'liteforge-site-tools' ) }</span> { TROUBLE[ page.trouble ] }</p> }
			{ page.checked && (
				<p>
					<span className={ `lfst-level ${ page.problems ? 'is-problem' : '' }` }>{ page.problems ? sprintf( /* translators: %d: number of kinds of problem. */ _n( '%d kind of problem', '%d kinds of problem', page.problems, 'liteforge-site-tools' ), page.problems ) : __( 'No failure found', 'liteforge-site-tools' ) }</span>{ ' ' }
					{ page.reviews > 0 && sprintf( /* translators: %d: number of findings. */ _n( '%d thing needs a person to check.', '%d things need a person to check.', page.reviews, 'liteforge-site-tools' ), page.reviews ) }
				</p>
			) }
			{ page.checked && <p className="description">{ page.checked }. { page.stale && <StaleNote page={ page } /> }</p> }
		</>
	);
}

/** List of pages with their results, and the checker. */
export function Check() {
	const [ query, setQuery ] = useState( { search: '', state: '', page: 1 } );
	const [ search, setSearch ] = useState( '' );
	const [ list, setList ] = useState( null );
	const [ chosen, setChosen ] = useState( new Map() );
	const [ run, setRun ] = useState( null );
	const [ done, setDone ] = useState( null );
	const [ open, setOpen ] = useState( null );
	const [ error, setError ] = useState( '' );
	const stage = useRef();
	const stop = useRef( false );
	const here = useRef( true );
	const asked = useRef( 0 );

	const read = useCallback( () => {
		const turn = ++asked.current;
		const isLatest = () => here.current && turn === asked.current;
		return call( '/pages', undefined, query ).then( ( found ) => isLatest() && setList( found ), ( e ) => isLatest() && setError( e.message ) );
	}, [ query ] );
	useEffect( () => { read(); }, [ read ] );
	useEffect( () => {
		here.current = true;
		return () => { here.current = false; };
	}, [] );
	const stopped = () => stop.current || ! here.current;

	/** Checks one page and stores the result, or the reason why it did not work. */
	const checkOne = async ( page ) => {
		try {
			const result = await check( stage.current, page, stopped );
			if ( ! result ) return null;
			return await call( `/results/${ page.target }`, result );
		} catch ( e ) {
			// The page was taken offline in the meantime.
			if ( e.data?.status === 404 ) return { gone: true };
			// One result that the server refuses must not stop the check of the other pages.
			if ( ! ( e instanceof Trouble ) && e.data?.status !== 400 ) throw e;
			return call( `/results/${ page.target }/trouble`, { trouble: e.code in TROUBLE ? e.code : 'failed' } );
		}
	};

	/** Checks pages in small groups. more returns the next group and the number of pages that are left. */
	const start = async ( more ) => {
		stop.current = false;
		setError( '' );
		setDone( null );
		setOpen( null );
		const count = { checked: 0, failing: 0, trouble: 0 };
		setRun( { title: '', at: 0, total: 0 } );
		try {
			for ( let group = await more(); group.items.length && ! stopped(); group = await more( group.items.at( -1 ).target ) ) {
				const before = count.checked + count.trouble;
				for ( const [ i, page ] of group.items.entries() ) {
					if ( stopped() ) break;
					if ( new URL( page.url ).origin !== window.location.origin ) {
						throw new Error( sprintf( /* translators: 1: web address, 2: web address. */ __( 'The site opens at %1$s, but this screen is at %2$s. Browsers do not let the checker look across two addresses. Open the dashboard at the address of the site, or correct the addresses under Settings, General.', 'liteforge-site-tools' ), new URL( page.url ).origin, window.location.origin ) );
					}
					setRun( { title: page.title, at: before + i, total: before + group.left } );
					const saved = await checkOne( page );
					if ( ! saved ) break;
					if ( saved.gone ) continue;
					count[ saved.trouble ? 'trouble' : 'checked' ]++;
					if ( ! saved.trouble && saved.problems ) count.failing++;
				}
			}
		} catch ( e ) {
			if ( here.current ) setError( e.message );
		}
		if ( ! here.current ) return;
		setRun( null );
		setDone( { ...count, stopped: stop.current } );
		setChosen( new Map() );
		read();
	};
	const checkAll = ( changed ) => start( ( after = -1 ) => call( '/next', undefined, { after, changed } ) );
	const checkThese = ( pages ) => {
		let given = false;
		return start( async () => {
			if ( given ) return { items: [], left: 0 };
			given = true;
			return { items: pages, left: pages.length };
		} );
	};

	const choose = ( page, on ) => {
		const next = new Map( chosen );
		if ( on ) next.set( page.target, page );
		else next.delete( page.target );
		setChosen( next );
	};
	const isAll = list?.items.length > 0 && list.items.every( ( page ) => chosen.has( page.target ) );

	return (
		<>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<div role="status">
				{ run && <p>{ run.title ? sprintf( /* translators: 1: number, 2: number of pages, 3: title of a page. */ __( 'Checking page %1$d of %2$d: %3$s', 'liteforge-site-tools' ), run.at + 1, run.total, run.title ) : __( 'Looking for pages.', 'liteforge-site-tools' ) }</p> }
				{ done && (
					<p>
						{ done.stopped ? __( 'Stopped.', 'liteforge-site-tools' ) : __( 'Finished.', 'liteforge-site-tools' ) }{ ' ' }
						{ sprintf( /* translators: 1: number of pages, 2: number of pages. */ __( 'Pages checked: %1$d. With problems: %2$d.', 'liteforge-site-tools' ), done.checked, done.failing ) }{ ' ' }
						{ done.trouble > 0 && sprintf( /* translators: %d: number of pages. */ __( 'Could not be checked: %d. The list says why.', 'liteforge-site-tools' ), done.trouble ) }
					</p>
				) }
			</div>
			<div className="lfst-a11y-running" hidden={ ! run }>
				<ProgressBar className="lfst-a11y-progress" value={ run?.total ? ( run.at / run.total ) * 100 : 0 } />
				<div className="lfst-a11y-stage" ref={ stage } />
				<p>{ __( 'Keep this screen open and visible. Results are saved page by page, so you can stop at any time and go on later with “Check new and changed pages”.', 'liteforge-site-tools' ) }</p>
				<Button variant="secondary" onClick={ () => { stop.current = true; setRun( ( now ) => ( { ...now, stopping: true } ) ); } } disabled={ run?.stopping } accessibleWhenDisabled>{ run?.stopping ? __( 'Stopping after this step', 'liteforge-site-tools' ) : __( 'Stop', 'liteforge-site-tools' ) }</Button>
			</div>
			{ ! run && open !== null && <Results target={ open } onBack={ () => setOpen( null ) } onCheck={ ( page ) => checkThese( [ page ] ) } /> }
			{ ! run && open === null && (
				<>
					<p>{ __( 'Opens your published pages here, as a visitor sees them, and looks for things that break the rules of WCAG 2.2 levels A and AA. It finds only a part of all problems and cannot tell whether your site meets a law. Visitor statistics may count these visits.', 'liteforge-site-tools' ) }</p>
					<div className="lfst-a11y-row">
						<Button variant="primary" disabled={ ! chosen.size } accessibleWhenDisabled onClick={ () => checkThese( [ ...chosen.values() ] ) }>{ chosen.size ? sprintf( /* translators: %d: number of pages. */ _n( 'Check %d selected page', 'Check %d selected pages', chosen.size, 'liteforge-site-tools' ), chosen.size ) : __( 'Check selected pages', 'liteforge-site-tools' ) }</Button>
						<Button variant="secondary" onClick={ () => checkAll( true ) }>{ __( 'Check new and changed pages', 'liteforge-site-tools' ) }</Button>
						<Button variant="secondary" onClick={ () => checkAll( false ) }>{ __( 'Check all pages', 'liteforge-site-tools' ) }</Button>
					</div>
					<form className="lfst-a11y-row" role="search" onSubmit={ ( e ) => { e.preventDefault(); setQuery( { ...query, search, page: 1 } ); } }>
						<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="search" label={ __( 'Search by title', 'liteforge-site-tools' ) } value={ search } onChange={ setSearch } />
						<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Show', 'liteforge-site-tools' ) } value={ query.state } onChange={ ( state ) => setQuery( { ...query, state, page: 1 } ) } options={ [
							{ value: '', label: __( 'All pages', 'liteforge-site-tools' ) },
							{ value: 'problems', label: __( 'With problems', 'liteforge-site-tools' ) },
							{ value: 'reviews', label: __( 'Needs a person to check', 'liteforge-site-tools' ) },
							{ value: 'changed', label: __( 'Not checked or out of date', 'liteforge-site-tools' ) },
						] } />
						<Button variant="secondary" type="submit">{ __( 'Search', 'liteforge-site-tools' ) }</Button>
					</form>
					{ ! list && ! error && <Spinner /> }
					{ list && ! list.items.length && <p>{ __( 'No published page matches.', 'liteforge-site-tools' ) }</p> }
					{ list?.items.length > 0 && (
						<>
							<table className="widefat striped lfst-a11y-pages">
								<thead>
									<tr>
										<td><CheckboxControl __nextHasNoMarginBottom label={ <span className="screen-reader-text">{ __( 'Select all pages on this screen', 'liteforge-site-tools' ) }</span> } checked={ isAll } onChange={ ( on ) => setChosen( new Map( on ? [ ...chosen, ...list.items.map( ( page ) => [ page.target, page ] ) ] : [ ...chosen ].filter( ( [ id ] ) => ! list.items.some( ( page ) => page.target === id ) ) ) ) } /></td>
										<th scope="col">{ __( 'Page', 'liteforge-site-tools' ) }</th>
										<th scope="col">{ __( 'Latest result', 'liteforge-site-tools' ) }</th>
										<th scope="col">{ __( 'Details', 'liteforge-site-tools' ) }</th>
									</tr>
								</thead>
								<tbody>
									{ list.items.map( ( page ) => (
										<tr key={ page.target }>
											<td><CheckboxControl __nextHasNoMarginBottom label={ <span className="screen-reader-text">{ sprintf( /* translators: %s: title of a page. */ __( 'Select %s', 'liteforge-site-tools' ), page.title ) }</span> } checked={ chosen.has( page.target ) } onChange={ ( on ) => choose( page, on ) } /></td>
											<th scope="row">{ page.title }{ page.type && <span className="description"> ({ page.type })</span> }</th>
											<td><State page={ page } /></td>
											<td>{ page.checked && <Button variant="link" onClick={ () => { setDone( null ); setOpen( page.target ); } }>{ __( 'Show', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { page.title }</span></Button> }</td>
										</tr>
									) ) }
								</tbody>
							</table>
							{ list.pages > 1 && (
								<nav className="lfst-a11y-row" aria-label={ __( 'Screens of the list', 'liteforge-site-tools' ) }>
									<Button variant="secondary" disabled={ query.page <= 1 } accessibleWhenDisabled onClick={ () => setQuery( { ...query, page: query.page - 1 } ) }>{ __( 'Previous', 'liteforge-site-tools' ) }</Button>
									<span>{ sprintf( /* translators: 1: number, 2: number. */ __( '%1$d of %2$d', 'liteforge-site-tools' ), query.page, list.pages ) }</span>
									<Button variant="secondary" disabled={ query.page >= list.pages } accessibleWhenDisabled onClick={ () => setQuery( { ...query, page: query.page + 1 } ) }>{ __( 'Next', 'liteforge-site-tools' ) }</Button>
								</nav>
							) }
						</>
					) }
				</>
			) }
		</>
	);
}
