import apiFetch from '@wordpress/api-fetch';
import { createRoot, useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal, Notice, SearchControl, SelectControl, Spinner } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import './index.css';

const PER_PAGE = 20;
const post = ( path, data ) => apiFetch( { path: `/liteforge/v1/trash${ path }`, method: 'POST', data } );

function bytes( n ) {
	if ( n === null ) return '';
	const units = [ 'B', 'KB', 'MB', 'GB' ];
	const i = n ? Math.min( units.length - 1, Math.floor( Math.log( n ) / Math.log( 1024 ) ) ) : 0;
	return `${ ( n / 1024 ** i ).toLocaleString( undefined, { maximumFractionDigits: i ? 1 : 0 } ) } ${ units[ i ] }`;
}

function List( { title, lines } ) {
	return lines.length > 0 && <><h4>{ title }</h4><ul>{ lines.map( ( l ) => <li key={ l }>{ l }</li> ) }</ul></>;
}

/** Shows what each item loses before it is deleted for good. */
function DeleteDialog( { items, onClose, onDelete } ) {
	const [ preview, setPreview ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ uninstall, setUninstall ] = useState( [] );
	useEffect( () => {
		apiFetch( { path: addQueryArgs( '/liteforge/v1/trash/preview', { items: items.map( ( i ) => i.id ) } ) } ).then( setPreview, ( e ) => setError( e.message ) );
	}, [] );
	const ready = preview?.filter( ( p ) => ! p.error ) || [];
	return (
		<Modal title={ sprintf( /* translators: %d: number of items. */ _n( 'Delete %d item permanently?', 'Delete %d items permanently?', items.length, 'liteforge-site-tools' ), items.length ) } onRequestClose={ onClose } size="medium">
			<p>{ __( 'This cannot be undone.', 'liteforge-site-tools' ) }</p>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! preview && ! error && <Spinner /> }
			{ preview?.map( ( p ) => (
				<section key={ p.id } className="lfst-trash-preview">
					<h3>{ p.name || items.find( ( i ) => i.id === p.id )?.name }</h3>
					{ p.error ? <p>{ p.error }</p> : <>
						<List title={ __( 'Removed', 'liteforge-site-tools' ) } lines={ p.removes } />
						<List title={ __( 'Kept', 'liteforge-site-tools' ) } lines={ p.keeps } />
						{ p.uninstall && <CheckboxControl __nextHasNoMarginBottom label={ __( 'Also remove the data this plugin saved', 'liteforge-site-tools' ) } help={ __( 'Runs the plugin’s own uninstall routine once. What it removes is up to the plugin.', 'liteforge-site-tools' ) } checked={ uninstall.includes( p.id ) } onChange={ ( on ) => setUninstall( on ? [ ...uninstall, p.id ] : uninstall.filter( ( id ) => id !== p.id ) ) } /> }
					</> }
				</section>
			) ) }
			<div className="lfst-trash-buttons">
				<Button variant="tertiary" onClick={ onClose }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button>
				<Button variant="primary" isDestructive disabled={ ! ready.length } onClick={ () => onDelete( ready.map( ( p ) => p.id ), uninstall ) }>{ __( 'Delete permanently', 'liteforge-site-tools' ) }</Button>
			</div>
		</Modal>
	);
}

function EmptyDialog( { types, type, onClose, onEmpty } ) {
	const shown = types.filter( ( t ) => ! type || t.value === type );
	return (
		<Modal title={ __( 'Empty the trash?', 'liteforge-site-tools' ) } onRequestClose={ onClose } size="medium">
			<p>{ __( 'These items will be deleted permanently. This cannot be undone.', 'liteforge-site-tools' ) }</p>
			<ul>{ shown.map( ( t ) => <li key={ t.value }>{ `${ t.label }: ${ t.count.toLocaleString() }` }</li> ) }</ul>
			<p>{ __( 'Only the items’ own files, image sizes and database records are removed. Images used in a deleted page stay in the Media Library. Data saved by plugins stays too. To remove that, delete the plugin from this list on its own.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-trash-buttons">
				<Button variant="tertiary" onClick={ onClose }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button>
				<Button variant="primary" isDestructive onClick={ onEmpty }>{ __( 'Empty trash', 'liteforge-site-tools' ) }</Button>
			</div>
		</Modal>
	);
}

function ConflictDialog( { conflicts, onClose, onAccept } ) {
	return (
		<Modal title={ __( 'Restore with changes?', 'liteforge-site-tools' ) } onRequestClose={ onClose } size="medium">
			<p>{ __( 'These items cannot go back exactly as they were. Nothing that exists now will be replaced.', 'liteforge-site-tools' ) }</p>
			{ conflicts.map( ( c ) => <List key={ c.id } title={ c.name } lines={ c.messages } /> ) }
			<div className="lfst-trash-buttons">
				<Button variant="tertiary" onClick={ onClose }>{ __( 'Leave in the trash', 'liteforge-site-tools' ) }</Button>
				<Button variant="primary" onClick={ onAccept }>{ __( 'Restore with these changes', 'liteforge-site-tools' ) }</Button>
			</div>
		</Modal>
	);
}

function daysLeft( n ) {
	if ( n === null ) return __( 'No date recorded', 'liteforge-site-tools' );
	/* translators: %d: number of days. */
	return n ? sprintf( _n( '%d day', '%d days', n, 'liteforge-site-tools' ), n ) : __( 'Due now', 'liteforge-site-tools' );
}

function Bin() {
	const [ data, setData ] = useState( null );
	const [ query, setQuery ] = useState( { type: '', search: '', page: 1 } );
	const [ typed, setTyped ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const [ dialog, setDialog ] = useState( null );
	const [ working, setWorking ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const latest = useRef( 0 );

	const load = useCallback( async () => {
		const n = ++latest.current;
		try {
			const next = await apiFetch( { path: addQueryArgs( '/liteforge/v1/trash', { ...query, per_page: PER_PAGE } ) } );
			if ( n !== latest.current ) return;
			const last = Math.max( 1, Math.ceil( next.total / PER_PAGE ) );
			if ( query.page > last ) return setQuery( { ...query, page: last } );
			setData( next );
			setSelected( [] );
		} catch ( e ) {
			setNotice( { status: 'error', lines: [ e.message ] } );
			setData( ( d ) => d || { items: [], total: 0, types: [] } );
		}
	}, [ query ] );
	useEffect( () => { load(); }, [ load ] );
	useEffect( () => {
		const t = setTimeout( () => setQuery( ( q ) => ( q.search === typed ? q : { ...q, search: typed, page: 1 } ) ), 300 );
		return () => clearTimeout( t );
	}, [ typed ] );

	const run = async ( label, action ) => {
		setDialog( null );
		setNotice( null );
		setWorking( label );
		try {
			await action();
		} catch ( e ) {
			setNotice( { status: 'error', lines: [ e.message ] } );
		}
		setWorking( '' );
		await load();
	};
	const nameOf = ( id ) => data.items.find( ( i ) => i.id === id )?.name || id;
	const report = ( done, failed ) => setNotice( { status: failed.length ? 'error' : 'success', lines: [ ...( done ? [ done ] : [] ), ...failed ] } );
	const failures = ( results ) => results.filter( ( r ) => r.status === 'error' ).map( ( r ) => `${ nameOf( r.id ) }: ${ r.messages.join( ' ' ) }` );

	const restore = ( ids, accept = false, before = [] ) => run( __( 'Restoring…', 'liteforge-site-tools' ), async () => {
		const results = await post( '/restore', { items: ids, accept } );
		const done = results.filter( ( r ) => r.status === 'restored' ).length;
		const conflicts = results.filter( ( r ) => r.status === 'conflict' ).map( ( r ) => ( { ...r, name: nameOf( r.id ) } ) );
		const failed = [ ...before, ...failures( results ) ];
		/* translators: %d: number of items. */
		if ( done || failed.length ) report( done ? sprintf( _n( '%d item restored.', '%d items restored.', done, 'liteforge-site-tools' ), done ) : '', failed );
		if ( conflicts.length ) setDialog( { kind: 'conflict', conflicts, failed } );
	} );

	const remove = ( ids, uninstall ) => run( __( 'Deleting…', 'liteforge-site-tools' ), async () => {
		const plain = ids.filter( ( id ) => ! uninstall.includes( id ) );
		let results = plain.length ? await post( '/delete', { items: plain } ) : [];
		// WordPress can run one uninstall routine per request.
		for ( const id of uninstall.filter( ( u ) => ids.includes( u ) ) ) {
			try {
				results = [ ...results, ...await post( '/delete', { items: [ id ], uninstall: true } ) ];
			} catch ( e ) {
				results = [ ...results, { id, status: 'error', messages: [ e.message ] } ];
			}
		}
		const done = results.filter( ( r ) => r.status === 'deleted' ).length;
		/* translators: %d: number of items. */
		report( done ? sprintf( _n( '%d item deleted permanently.', '%d items deleted permanently.', done, 'liteforge-site-tools' ), done ) : '', failures( results ) );
	} );

	const empty = () => run( __( 'Emptying…', 'liteforge-site-tools' ), async () => {
		let done = 0;
		let failed = [];
		for ( ;; ) {
			const r = await post( '/empty', { type: query.type, before: data.now, skip: failed.map( ( f ) => f.id ) } );
			done += r.deleted;
			failed = [ ...failed, ...r.failed ];
			/* translators: %d: number of items. */
			setWorking( sprintf( _n( 'Emptying… %d item left', 'Emptying… %d items left', r.remaining, 'liteforge-site-tools' ), r.remaining ) );
			if ( ! r.remaining || ( ! r.deleted && ! r.failed.length ) || failed.length >= 500 ) break;
		}
		/* translators: %d: number of items. */
		report( done ? sprintf( _n( '%d item deleted permanently.', '%d items deleted permanently.', done, 'liteforge-site-tools' ), done ) : '', failed.map( ( f ) => `${ f.name }: ${ f.message }` ) );
	} );

	if ( ! data ) return <Spinner />;
	const usable = data.items.filter( ( i ) => ! i.busy );
	const chosen = data.items.filter( ( i ) => selected.includes( i.id ) );
	const pages = Math.max( 1, Math.ceil( data.total / PER_PAGE ) );
	const formats = getSettings().formats;
	const locked = !! working;
	return (
		<div className="lfst-trash">
			{ notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.lines.map( ( l ) => <p key={ l }>{ l }</p> ) }</Notice> }
			{ data.problem && <Notice status="warning" isDismissible={ false }>{ data.problem }</Notice> }
			{ data.overdue && <Notice status="warning" isDismissible={ false }>{ __( 'Some items are past their date but have not been removed, so scheduled tasks are not running on this site. Ask your host to run WordPress cron, or empty the trash here.', 'liteforge-site-tools' ) }</Notice> }
			<p>
				{ data.days && sprintf( /* translators: %d: number of days. */ _n( 'Items are deleted permanently after %d day.', 'Items are deleted permanently after %d days.', data.days, 'liteforge-site-tools' ), data.days ) }
				{ ' ' }
				{ __( 'Files of deleted media stay at their web address until then, so pages that use them keep working. To take a file offline now, delete it permanently.', 'liteforge-site-tools' ) }
			</p>
			<div className="lfst-trash-bar">
				<SearchControl __nextHasNoMarginBottom label={ __( 'Search the trash by name', 'liteforge-site-tools' ) } value={ typed } onChange={ setTyped } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Type', 'liteforge-site-tools' ) } hideLabelFromVision value={ query.type } options={ [ { value: '', label: __( 'All types', 'liteforge-site-tools' ) }, ...data.types.map( ( t ) => ( { value: t.value, label: `${ t.label } (${ t.count })` } ) ) ] } onChange={ ( type ) => setQuery( { ...query, type, page: 1 } ) } />
				<Button __next40pxDefaultSize variant="secondary" disabled={ locked || ! chosen.some( ( i ) => i.canRestore ) } onClick={ () => restore( chosen.filter( ( i ) => i.canRestore ).map( ( i ) => i.id ) ) }>{ __( 'Restore selected', 'liteforge-site-tools' ) }</Button>
				<Button __next40pxDefaultSize variant="secondary" isDestructive disabled={ locked || ! chosen.length } onClick={ () => setDialog( { kind: 'delete', items: chosen } ) }>{ __( 'Delete selected', 'liteforge-site-tools' ) }</Button>
				<Button __next40pxDefaultSize variant="tertiary" isDestructive disabled={ locked || ! data.types.length || !! query.search } onClick={ () => setDialog( { kind: 'empty' } ) }>{ query.type ? __( 'Empty this type', 'liteforge-site-tools' ) : __( 'Empty trash', 'liteforge-site-tools' ) }</Button>
			</div>
			<p role="status" className="lfst-trash-status">{ working && <><Spinner />{ working }</> }</p>
			{ ! data.items.length ? <p>{ query.search || query.type ? __( 'Nothing in the trash matches.', 'liteforge-site-tools' ) : __( 'The trash is empty.', 'liteforge-site-tools' ) }</p> : (
				<div className="lfst-trash-scroll">
					<table className="widefat striped">
						<thead>
							<tr>
								<td className="lfst-trash-check"><CheckboxControl __nextHasNoMarginBottom aria-label={ __( 'Select all on this page', 'liteforge-site-tools' ) } checked={ usable.length > 0 && selected.length === usable.length } indeterminate={ selected.length > 0 && selected.length < usable.length } onChange={ ( on ) => setSelected( on ? usable.map( ( i ) => i.id ) : [] ) } /></td>
								<th scope="col">{ __( 'Name', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'Type', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'Deleted', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'Time left', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'File size', 'liteforge-site-tools' ) }</th>
								<th scope="col">{ __( 'Actions', 'liteforge-site-tools' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ data.items.map( ( i ) => (
								<tr key={ i.id }>
									<td className="lfst-trash-check"><CheckboxControl __nextHasNoMarginBottom aria-label={ /* translators: %s: item name. */ sprintf( __( 'Select %s', 'liteforge-site-tools' ), i.name ) } disabled={ i.busy } checked={ selected.includes( i.id ) } onChange={ ( on ) => setSelected( on ? [ ...selected, i.id ] : selected.filter( ( id ) => id !== i.id ) ) } /></td>
									<th scope="row">{ i.name }</th>
									<td>{ i.typeLabel }</td>
									<td>{ i.deleted ? dateI18n( `${ formats.date } ${ formats.time }`, i.deleted * 1000 ) : __( 'Not recorded', 'liteforge-site-tools' ) }<br /><span className="description">{ i.by }</span></td>
									<td>{ daysLeft( i.daysLeft ) }</td>
									<td>{ i.size === null ? __( 'No files', 'liteforge-site-tools' ) : bytes( i.size ) }</td>
									<td>
										{ i.busy ? __( 'In progress. If it stopped, it is put right within 15 minutes.', 'liteforge-site-tools' ) : <>
											{ i.canRestore && <Button variant="link" disabled={ locked } aria-label={ /* translators: %s: item name. */ sprintf( __( 'Restore %s', 'liteforge-site-tools' ), i.name ) } onClick={ () => restore( [ i.id ] ) }>{ __( 'Restore', 'liteforge-site-tools' ) }</Button> }
											{ ' ' }
											<Button variant="link" isDestructive disabled={ locked } aria-label={ /* translators: %s: item name. */ sprintf( __( 'Delete %s permanently', 'liteforge-site-tools' ), i.name ) } onClick={ () => setDialog( { kind: 'delete', items: [ i ] } ) }>{ __( 'Delete permanently', 'liteforge-site-tools' ) }</Button>
										</> }
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
			{ pages > 1 && (
				<nav className="lfst-trash-pages" aria-label={ __( 'Trash pages', 'liteforge-site-tools' ) }>
					<Button variant="secondary" disabled={ query.page < 2 } onClick={ () => setQuery( { ...query, page: query.page - 1 } ) }>{ __( 'Previous', 'liteforge-site-tools' ) }</Button>
					<span>{ /* translators: 1: page number, 2: number of pages. */ sprintf( __( 'Page %1$d of %2$d', 'liteforge-site-tools' ), query.page, pages ) }</span>
					<Button variant="secondary" disabled={ query.page >= pages } onClick={ () => setQuery( { ...query, page: query.page + 1 } ) }>{ __( 'Next', 'liteforge-site-tools' ) }</Button>
				</nav>
			) }
			{ dialog?.kind === 'delete' && <DeleteDialog items={ dialog.items } onClose={ () => setDialog( null ) } onDelete={ remove } /> }
			{ dialog?.kind === 'empty' && <EmptyDialog types={ data.types } type={ query.type } onClose={ () => setDialog( null ) } onEmpty={ empty } /> }
			{ dialog?.kind === 'conflict' && <ConflictDialog conflicts={ dialog.conflicts } onClose={ () => setDialog( null ) } onAccept={ () => restore( dialog.conflicts.map( ( c ) => c.id ), true, dialog.failed ) } /> }
		</div>
	);
}

if ( window.lfst ) {
	const { SettingsForm } = window.lfst;
	window.lfst.registerPanel( 'trash', ( props ) => (
		<>
			<Bin />
			<h2>{ __( 'Settings', 'liteforge-site-tools' ) }</h2>
			<SettingsForm { ...props } />
		</>
	) );
}
window.addEventListener( 'DOMContentLoaded', () => {
	const root = document.getElementById( 'lfst-trash' );
	if ( root ) createRoot( root ).render( <Bin /> );
} );
