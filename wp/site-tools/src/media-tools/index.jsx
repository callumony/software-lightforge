import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, FormFileUpload, Notice, SearchControl, SelectControl, Spinner, TabPanel, TextareaControl } from '@wordpress/components';
import { createRoot, useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { bytes, JobProgress, useJob } from '../media-admin/job.jsx';
import '../media-admin/index.css';
import './index.css';

const { item, pageUrl, canScan, canList, places, blindSpots } = window.lfstMediaTools;
const API = '/liteforge/v1/media';

const STATES = {
	generated: __( 'Generated from the title or file name', 'liteforge-site-tools' ),
	missing: __( 'No alt text', 'liteforge-site-tools' ),
	decorative: __( 'Decorative', 'liteforge-site-tools' ),
	written: __( 'Written by a person', 'liteforge-site-tools' ),
};

function Pages( { page, pages, setPage } ) {
	if ( pages < 2 ) {
		return null;
	}
	return (
		<nav className="lfst-media-buttons" aria-label={ __( 'Pages', 'liteforge-site-tools' ) }>
			<Button __next40pxDefaultSize variant="secondary" disabled={ page < 2 } onClick={ () => setPage( page - 1 ) }>{ __( 'Previous', 'liteforge-site-tools' ) }</Button>
			<span className="lfst-media-page">{ /* translators: 1: page number, 2: number of pages. */ sprintf( __( 'Page %1$d of %2$d', 'liteforge-site-tools' ), page, pages ) }</span>
			<Button __next40pxDefaultSize variant="secondary" disabled={ page >= pages } onClick={ () => setPage( page + 1 ) }>{ __( 'Next', 'liteforge-site-tools' ) }</Button>
		</nav>
	);
}

function AltRow( { image } ) {
	const [ text, setText ] = useState( image.alt );
	const [ decorative, setDecorative ] = useState( image.decorative );
	const [ state, setState ] = useState( image.state );
	const [ message, setMessage ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const save = async ( event ) => {
		event.preventDefault();
		setBusy( true );
		try {
			const saved = await apiFetch( { path: `${ API }/alt/${ image.id }`, method: 'POST', data: { alt: text, decorative } } );
			setText( saved.alt );
			setState( saved.state );
			setMessage( { text: __( 'Saved.', 'liteforge-site-tools' ) } );
		} catch ( e ) {
			setMessage( { text: e.message, error: true } );
		}
		setBusy( false );
	};
	return (
		<li className="lfst-alt-row">
			<img src={ image.image } alt="" loading="lazy" />
			<form onSubmit={ save }>
				<p className="lfst-alt-name"><a href={ addQueryArgs( pageUrl, { item: image.id } ) }>{ image.title || image.file }</a> <span className={ `lfst-alt-state is-${ state }` }>{ STATES[ state ] }</span></p>
				<TextareaControl __nextHasNoMarginBottom rows={ 2 } label={ __( 'Alt text', 'liteforge-site-tools' ) } disabled={ decorative } value={ decorative ? '' : text } onChange={ setText } />
				<CheckboxControl __nextHasNoMarginBottom label={ __( 'Decorative: leave the alt text empty', 'liteforge-site-tools' ) } checked={ decorative } onChange={ setDecorative } />
				<div className="lfst-media-buttons">
					<Button __next40pxDefaultSize variant="secondary" type="submit" isBusy={ busy } disabled={ busy }>{ state === 'generated' && ! decorative && text === image.alt ? __( 'Text is right as it is', 'liteforge-site-tools' ) : __( 'Save', 'liteforge-site-tools' ) }</Button>
					<span role="status" className={ message?.error ? 'lfst-media-error' : '' }>{ message?.text }</span>
				</div>
			</form>
		</li>
	);
}

function AltText() {
	const [ group, setGroup ] = useState( 'generated' );
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => {
		let current = true;
		const timer = setTimeout( () => {
			setResult( null );
			apiFetch( { path: addQueryArgs( `${ API }/alt`, { group, search, page } ) } ).then( ( r ) => current && ( setResult( r ), setError( '' ) ), ( e ) => current && setError( e.message ) );
		}, search ? 300 : 0 );
		return () => { current = false; clearTimeout( timer ); };
	}, [ group, search, page ] );
	const options = [
		{ value: 'generated', label: __( 'Generated, needs a check', 'liteforge-site-tools' ) },
		{ value: 'missing', label: __( 'No alt text', 'liteforge-site-tools' ) },
		{ value: 'decorative', label: __( 'Decorative', 'liteforge-site-tools' ) },
		{ value: 'all', label: __( 'All images', 'liteforge-site-tools' ) },
	];
	return (
		<>
			<p>{ __( 'Alt text is read aloud to people who cannot see the image, and shown when it does not load. Describe what the image shows and why it is there, in one short sentence. Generated texts are only a starting point. If an image adds nothing but atmosphere, mark it as decorative.', 'liteforge-site-tools' ) }</p>
			<p>{ __( 'WordPress copies the alt text when you place an image. Changes here apply to featured images and to images you place from now on. Change images that are already on a page in the page itself.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-media-filter">
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Show', 'liteforge-site-tools' ) } value={ group } options={ options } onChange={ ( v ) => { setGroup( v ); setPage( 1 ); } } />
				<SearchControl __nextHasNoMarginBottom label={ __( 'Search images', 'liteforge-site-tools' ) } value={ search } onChange={ ( v ) => { setSearch( v ); setPage( 1 ); } } />
			</div>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! result && ! error && <Spinner /> }
			{ result && (
				<>
					<p role="status">{ result.total ? /* translators: %d: number of images. */ sprintf( _n( '%d image', '%d images', result.total, 'liteforge-site-tools' ), result.total ) : __( 'No images in this group.', 'liteforge-site-tools' ) }</p>
					<ul className="lfst-alt-list">{ result.items.map( ( image ) => <AltRow key={ image.id } image={ image } /> ) }</ul>
					<Pages page={ page } pages={ result.pages } setPage={ setPage } />
				</>
			) }
		</>
	);
}

function Unused() {
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( '' );
	const wanted = useRef( page );
	wanted.current = page;
	const load = useCallback( () => apiFetch( { path: addQueryArgs( `${ API }/unused`, { page } ) } ).then( ( r ) => wanted.current === page && setResult( r ), ( e ) => wanted.current === page && setError( e.message ) ), [ page ] );
	const control = useJob( null );
	const { job, start, busy } = control;
	const ours = job?.kind === 'unused' ? job : null;
	useEffect( () => { load(); }, [ load, ours?.state ] );
	useEffect( () => { if ( canScan ) apiFetch( { path: `${ API }/job` } ).then( ( r ) => r.job && control.adopt( r.job ), () => {} ); }, [] ); // eslint-disable-line react-hooks/exhaustive-deps
	return (
		<>
			<Notice status="warning" isDismissible={ false }>{ __( 'This list is an estimate. Check each file before you delete it.', 'liteforge-site-tools' ) }</Notice>
			<div className="lfst-media-columns">
				<div><h3>{ __( 'Searched', 'liteforge-site-tools' ) }</h3><ul>{ places.map( ( p ) => <li key={ p }>{ p }</li> ) }</ul></div>
				<div><h3>{ __( 'Not searched', 'liteforge-site-tools' ) }</h3><ul>{ blindSpots.map( ( p ) => <li key={ p }>{ p }</li> ) }</ul></div>
			</div>
			{ ours && <JobProgress control={ control } title={ __( 'Looking for unused files', 'liteforge-site-tools' ) } /> }
			{ ! ours && control.error && <Notice status="error" isDismissible={ false }>{ control.error }</Notice> }
			{ canScan && ( ! ours || ours.state === 'done' ) && <Button __next40pxDefaultSize variant="primary" disabled={ busy } onClick={ () => start( 'unused' ) }>{ __( 'Look for unused files', 'liteforge-site-tools' ) }</Button> }
			{ ! canScan && <p>{ __( 'An administrator can start a new search.', 'liteforge-site-tools' ) }</p> }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ result && (
				<>
					<p role="status">{ result.total ? /* translators: %d: number of files. */ sprintf( _n( '%d file looked unused in the last search.', '%d files looked unused in the last search.', result.total, 'liteforge-site-tools' ), result.total ) : __( 'No files are listed as unused.', 'liteforge-site-tools' ) }</p>
					<ul className="lfst-unused-list">
						{ result.items.map( ( file ) => (
							<li key={ file.id }>
								{ file.image && <img src={ file.image } alt="" loading="lazy" /> }
								<div><a href={ addQueryArgs( pageUrl, { item: file.id } ) }>{ file.title || file.file }</a><br />{ file.file } · { bytes( file.bytes ) } · { /* translators: %s: date. */ sprintf( __( 'checked %s', 'liteforge-site-tools' ), new Date( file.checked * 1000 ).toLocaleDateString() ) }</div>
								{ file.url && <a href={ file.url }>{ __( 'Edit or delete', 'liteforge-site-tools' ) }</a> }
							</li>
						) ) }
					</ul>
					<Pages page={ page } pages={ result.pages } setPage={ setPage } />
				</>
			) }
		</>
	);
}

function File( { id } ) {
	const [ file, setFile ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ chosen, setChosen ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const heading = useRef();
	useEffect( () => { apiFetch( { path: `${ API }/item/${ id }` } ).then( setFile, ( e ) => setNotice( { status: 'error', text: e.message } ) ); }, [ id ] );
	const act = async ( action, body, done ) => {
		setBusy( true );
		setNotice( null );
		try {
			const next = await apiFetch( { path: `${ API }/item/${ id }/${ action }`, method: 'POST', body } );
			setFile( next );
			setChosen( null );
			setNotice( { status: 'success', text: action === 'optimize' && next.status !== 'optimized' ? next.reason : done } );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		setBusy( false );
		heading.current?.focus();
	};
	const replace = () => {
		const body = new window.FormData();
		body.append( 'file', chosen );
		act( 'replace', body, __( 'File replaced. Browsers and page caches may show the old one for a while. Check that the alt text still fits.', 'liteforge-site-tools' ) );
	};
	const stamp = file ? `${ file.bytes }-${ file.width }-${ file.height }` : '';
	return (
		<section>
			<p><a href={ pageUrl }>{ __( 'Back to alt text and files', 'liteforge-site-tools' ) }</a></p>
			<h2 ref={ heading } tabIndex={ -1 }>{ file ? file.title || file.file : __( 'File', 'liteforge-site-tools' ) }</h2>
			{ notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.text }</Notice> }
			{ ! file && ! notice && <Spinner /> }
			{ file && (
				<div className="lfst-file">
					{ file.image && <img src={ addQueryArgs( file.image, { v: stamp } ) } alt="" /> }
					<div>
						<p><a href={ file.url }>{ file.file }</a><br />{ [ file.type, bytes( file.bytes ), file.width ? `${ file.width } × ${ file.height }` : '' ].filter( Boolean ).join( ' · ' ) }</p>
						<p><a href={ file.editUrl }>{ __( 'Edit title, alt text and caption', 'liteforge-site-tools' ) }</a></p>
						{ file.status === 'optimized' && <p>{ /* translators: 1: size before, 2: size after. */ sprintf( __( 'Converted to WebP. All sizes together: %1$s before, %2$s now.', 'liteforge-site-tools' ), bytes( file.before ), bytes( file.after ) ) }</p> }
						{ file.reason && <p>{ file.reason }</p> }
						<div className="lfst-media-buttons">
							{ file.optimize && <Button __next40pxDefaultSize variant="secondary" disabled={ busy } onClick={ () => act( 'optimize', undefined, __( 'Image converted.', 'liteforge-site-tools' ) ) }>{ __( 'Convert to WebP', 'liteforge-site-tools' ) }</Button> }
							{ file.restore && <Button __next40pxDefaultSize variant="secondary" disabled={ busy } onClick={ () => act( 'restore', undefined, __( 'Original restored.', 'liteforge-site-tools' ) ) }>{ __( 'Restore original', 'liteforge-site-tools' ) }</Button> }
						</div>
						<h3>{ __( 'Where it is used', 'liteforge-site-tools' ) }</h3>
						{ file.uses.length ? (
							<ul>{ file.uses.map( ( use, i ) => <li key={ i }>{ use.url ? <a href={ use.url }>{ use.label }</a> : use.label } <span>{ [ use.kind, use.detail ].filter( Boolean ).join( ' · ' ) }</span></li> ) }</ul>
						) : <p>{ __( 'No use was found. This is an estimate.', 'liteforge-site-tools' ) }</p> }
						<details><summary>{ __( 'What was searched', 'liteforge-site-tools' ) }</summary><ul>{ places.map( ( p ) => <li key={ p }>{ p }</li> ) }</ul><p>{ __( 'Not searched:', 'liteforge-site-tools' ) }</p><ul>{ blindSpots.map( ( p ) => <li key={ p }>{ p }</li> ) }</ul></details>
						<h3>{ __( 'Replace the file', 'liteforge-site-tools' ) }</h3>
						<p>{ __( 'The new file appears everywhere this one is used, under the same address. For images, all sizes are made again; old sizes with another shape are cropped to fit. The current file cannot be brought back, so download it first if you may need it.', 'liteforge-site-tools' ) }</p>
						<div className="lfst-media-buttons">
							<FormFileUpload __next40pxDefaultSize variant="secondary" accept={ file.accept } onChange={ ( e ) => setChosen( e.target.files[ 0 ] || null ) }>{ __( 'Choose file', 'liteforge-site-tools' ) }</FormFileUpload>
							{ chosen && <Button __next40pxDefaultSize variant="primary" isBusy={ busy } disabled={ busy } onClick={ replace }>{ /* translators: %s: file name. */ sprintf( __( 'Replace with %s', 'liteforge-site-tools' ), chosen.name ) }</Button> }
						</div>
						<p className="description">{ /* translators: %s: file size. */ sprintf( __( 'Largest upload on this server: %s.', 'liteforge-site-tools' ), bytes( file.maxUpload ) ) }</p>
					</div>
				</div>
			) }
		</section>
	);
}

function App() {
	if ( item ) {
		return <File id={ item } />;
	}
	const tabs = [ { name: 'alt', title: __( 'Alt text', 'liteforge-site-tools' ) }, ...( canList ? [ { name: 'unused', title: __( 'Unused files', 'liteforge-site-tools' ) } ] : [] ) ];
	return <TabPanel tabs={ tabs }>{ ( tab ) => <div className="lfst-media-tab">{ tab.name === 'alt' ? <AltText /> : <Unused /> }</div> }</TabPanel>;
}

window.addEventListener( 'DOMContentLoaded', () => {
	const root = document.getElementById( 'lfst-media-tools' );
	if ( root ) {
		createRoot( root ).render( <App /> );
	}
} );
