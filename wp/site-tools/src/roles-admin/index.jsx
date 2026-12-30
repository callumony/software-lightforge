/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { Button, CheckboxControl, Modal, Notice, SearchControl, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import './index.css';

/** The rights of one role, grouped, with a warning before a powerful one is given away. */
function Editor( { role, state, busy, onSave, onDelete, onCopy } ) {
	const [ caps, setCaps ] = useState( role.capabilities );
	const [ name, setName ] = useState( role.name );
	const [ search, setSearch ] = useState( '' );
	const [ confirm, setConfirm ] = useState( false );
	const has = useMemo( () => new Set( caps ), [ caps ] );
	const fixed = ( id ) => role.id === 'administrator' && state.essential.includes( id );
	const groups = state.groups.map( ( g ) => ( { ...g, items: g.items.filter( ( i ) => `${ i.label } ${ i.id }`.toLowerCase().includes( search.trim().toLowerCase() ) ) } ) ).filter( ( g ) => g.items.length );
	const changed = name.trim() !== role.name || caps.length !== role.capabilities.length || role.capabilities.some( ( c ) => ! has.has( c ) );
	const given = role.id === 'administrator' ? [] : state.groups.flatMap( ( g ) => g.items ).filter( ( i ) => i.powerful && has.has( i.id ) && ! role.capabilities.includes( i.id ) );
	const flip = ( ids, on ) => setCaps( on ? [ ...new Set( [ ...caps, ...ids ] ) ] : caps.filter( ( c ) => ! ids.includes( c ) || fixed( c ) ) );
	const save = () => { setConfirm( false ); onSave( { name: name.trim(), capabilities: caps } ); };
	return (
		<form className="lfst-role" onSubmit={ ( e ) => { e.preventDefault(); if ( given.length ) setConfirm( true ); else save(); } }>
			<div className="lfst-role-head">
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Role name', 'liteforge-site-tools' ) } value={ name } maxLength={ 60 } onChange={ setName } />
				<Button __next40pxDefaultSize variant="secondary" onClick={ onCopy } disabled={ busy }>{ __( 'Copy role', 'liteforge-site-tools' ) }</Button>
				{ role.id !== 'administrator' && ! role.mine && <Button __next40pxDefaultSize variant="tertiary" isDestructive onClick={ onDelete } disabled={ busy }>{ __( 'Delete role', 'liteforge-site-tools' ) }</Button> }
			</div>
			<SearchControl __nextHasNoMarginBottom label={ __( 'Find a right', 'liteforge-site-tools' ) } value={ search } onChange={ setSearch } />
			{ groups.map( ( g ) => {
				const ids = g.items.map( ( i ) => i.id );
				const on = ids.filter( ( i ) => has.has( i ) ).length;
				return (
					<fieldset key={ g.title }>
						<legend>{ g.title }</legend>
						<CheckboxControl __nextHasNoMarginBottom label={ sprintf( /* translators: 1: number switched on, 2: total. */ __( 'All (%1$d of %2$d)', 'liteforge-site-tools' ), on, ids.length ) } checked={ on === ids.length } indeterminate={ on > 0 && on < ids.length } onChange={ ( v ) => flip( ids, v ) } />
						<div className="lfst-role-caps">
							{ g.items.map( ( i ) => <CheckboxControl __nextHasNoMarginBottom key={ i.id } label={ i.label } help={ <><code>{ i.id }</code>{ i.powerful && ` ${ __( 'Powerful', 'liteforge-site-tools' ) }` }</> } checked={ has.has( i.id ) } disabled={ fixed( i.id ) } onChange={ ( v ) => flip( [ i.id ], v ) } /> ) }
						</div>
					</fieldset>
				);
			} ) }
			{ ! groups.length && <p>{ __( 'No right matches your search.', 'liteforge-site-tools' ) }</p> }
			<div className="lfst-role-save"><Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! changed || ! name.trim() }>{ __( 'Save role', 'liteforge-site-tools' ) }</Button>{ changed && <span>{ __( 'You have unsaved changes.', 'liteforge-site-tools' ) }</span> }</div>
			{ confirm && (
				<Modal title={ __( 'Give this role more power?', 'liteforge-site-tools' ) } onRequestClose={ () => setConfirm( false ) } size="medium">
					<p>{ sprintf( /* translators: %s: role name. */ __( 'Everyone with the role "%s" will be able to:', 'liteforge-site-tools' ), role.name ) }</p>
					<ul className="lfst-role-list">{ given.map( ( i ) => <li key={ i.id }>{ i.label }</li> ) }</ul>
					<p>{ __( 'With some of these rights a person can take over the whole site.', 'liteforge-site-tools' ) }</p>
					<div className="lfst-role-buttons"><Button __next40pxDefaultSize variant="primary" onClick={ save }>{ __( 'Allow and save', 'liteforge-site-tools' ) }</Button><Button __next40pxDefaultSize variant="tertiary" onClick={ () => setConfirm( false ) }>{ __( 'Go back', 'liteforge-site-tools' ) }</Button></div>
				</Modal>
			) }
		</form>
	);
}

/** Asks for the name of a new role and what it starts from. */
function NewRole( { roles, copy, busy, onClose, onCreate } ) {
	const [ name, setName ] = useState( '' );
	const [ from, setFrom ] = useState( copy );
	return (
		<Modal title={ __( 'New role', 'liteforge-site-tools' ) } onRequestClose={ onClose }>
			<form className="lfst-role-new" onSubmit={ ( e ) => { e.preventDefault(); onCreate( { name: name.trim(), ...( from ? { copy: from } : {} ) } ); } }>
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name', 'liteforge-site-tools' ) } value={ name } maxLength={ 60 } onChange={ setName } />
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Start with the rights of', 'liteforge-site-tools' ) } value={ from } options={ [ { value: '', label: __( 'Nobody: can only sign in', 'liteforge-site-tools' ) }, ...roles.map( ( r ) => ( { value: r.id, label: r.name } ) ) ] } onChange={ setFrom } />
				<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! name.trim() }>{ __( 'Create role', 'liteforge-site-tools' ) }</Button>
			</form>
		</Modal>
	);
}

/** Asks which role the people of a deleted role get. */
function DeleteRole( { role, roles, busy, onClose, onDelete } ) {
	const others = roles.filter( ( r ) => r.id !== role.id && r.id !== 'administrator' );
	const [ move, setMove ] = useState( others.some( ( r ) => r.id === 'subscriber' ) ? 'subscriber' : others[ 0 ]?.id || '' );
	return (
		<Modal title={ sprintf( /* translators: %s: role name. */ __( 'Delete the role "%s"?', 'liteforge-site-tools' ), role.name ) } onRequestClose={ onClose }>
			<div className="lfst-role-new">
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ role.users ? sprintf( /* translators: %d: number of people. */ _n( 'New role for the %d person who has it', 'New role for the %d people who have it', role.users, 'liteforge-site-tools' ), role.users ) : __( 'New role for people who have it', 'liteforge-site-tools' ) } value={ move } options={ others.map( ( r ) => ( { value: r.id, label: r.name } ) ) } onChange={ setMove } />
				<Button __next40pxDefaultSize variant="primary" isDestructive isBusy={ busy } disabled={ busy || ! move } onClick={ () => onDelete( move ) }>{ __( 'Delete role', 'liteforge-site-tools' ) }</Button>
			</div>
		</Modal>
	);
}

function Panel() {
	const [ state, setState ] = useState( null );
	const [ current, setCurrent ] = useState( 'editor' );
	const [ round, setRound ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const [ dialog, setDialog ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	useEffect( () => { apiFetch( { path: '/liteforge/v1/roles' } ).then( setState, ( e ) => setNotice( { status: 'error', text: e.message } ) ); }, [] );
	const send = async ( path, method, data, text ) => {
		setBusy( true );
		try {
			const next = await apiFetch( { path, method, data } );
			setState( next );
			if ( next.created ) setCurrent( next.created );
			setRound( round + 1 );
			setDialog( null );
			setNotice( { status: 'success', text } );
		} catch ( e ) {
			setDialog( null );
			setNotice( { status: 'error', text: e.message } );
		}
		setBusy( false );
	};
	if ( ! state ) return notice ? <Notice status="error" isDismissible={ false }>{ notice.text }</Notice> : <Spinner />;
	const role = state.roles.find( ( r ) => r.id === current ) || state.roles[ 0 ];
	return (
		<div className="lfst-roles">
			{ notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) } actions={ state.undo && notice.status === 'success' ? [ { label: __( 'Undo', 'liteforge-site-tools' ), onClick: () => send( '/liteforge/v1/roles-undo', 'POST', {}, __( 'The last change was undone.', 'liteforge-site-tools' ) ) } ] : [] }>{ notice.text }</Notice> }
			<div className="lfst-roles-grid">
				<div>
					<ul className="lfst-roles-list" aria-label={ __( 'Roles', 'liteforge-site-tools' ) }>
						{ state.roles.map( ( r ) => <li key={ r.id }><button type="button" aria-current={ r.id === role.id } onClick={ () => { setCurrent( r.id ); setNotice( null ); } }><strong>{ r.name }</strong><span>{ sprintf( /* translators: %d: number of people. */ _n( '%d person', '%d people', r.users, 'liteforge-site-tools' ), r.users ) }{ r.default ? `, ${ __( 'given to new users', 'liteforge-site-tools' ) }` : '' }</span></button></li> ) }
					</ul>
					<Button __next40pxDefaultSize variant="secondary" onClick={ () => setDialog( { what: 'new', copy: '' } ) }>{ __( 'New role', 'liteforge-site-tools' ) }</Button>
				</div>
				<Editor key={ `${ role.id }-${ round }` } role={ role } state={ state } busy={ busy } onSave={ ( d ) => send( `/liteforge/v1/roles/${ role.id }`, 'PUT', d, __( 'Role saved.', 'liteforge-site-tools' ) ) } onCopy={ () => setDialog( { what: 'new', copy: role.id } ) } onDelete={ () => setDialog( { what: 'delete' } ) } />
			</div>
			{ dialog?.what === 'new' && <NewRole roles={ state.roles } copy={ dialog.copy } busy={ busy } onClose={ () => setDialog( null ) } onCreate={ ( d ) => send( '/liteforge/v1/roles', 'POST', d, __( 'Role created. Give it to people under Users.', 'liteforge-site-tools' ) ) } /> }
			{ dialog?.what === 'delete' && <DeleteRole role={ role } roles={ state.roles } busy={ busy } onClose={ () => setDialog( null ) } onDelete={ ( move ) => send( `/liteforge/v1/roles/${ role.id }?move=${ move }`, 'DELETE', undefined, __( 'Role deleted.', 'liteforge-site-tools' ) ) } /> }
		</div>
	);
}

window.lfst.registerPanel( 'roles', Panel );
