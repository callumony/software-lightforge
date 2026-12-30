import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';

const initial = window.lfstMediaFolders || { folders: [], total: 0, unsorted: 0, canManage: false, colours: [ '' ], folder: 0, listUrl: '' };
const API = '/liteforge/v1/media/folders';
const listeners = new Set();
let tree = { folders: initial.folders, total: initial.total, unsorted: initial.unsorted };

export const UNSORTED = -1;
export const { canManage, colours, listUrl } = initial;
export const startFolder = initial.folder;

function accept( next ) {
	tree = { folders: next.folders, total: next.total, unsorted: next.unsorted };
	listeners.forEach( ( listener ) => listener( tree ) );
	return next;
}

export function useTree() {
	const [ value, setValue ] = useState( tree );
	useEffect( () => {
		listeners.add( setValue );
		setValue( tree );
		return () => listeners.delete( setValue );
	}, [] );
	return value;
}

export const refresh = () => apiFetch( { path: API } ).then( accept );
export const createFolder = ( name, parent ) => apiFetch( { path: API, method: 'POST', data: { name, parent } } ).then( accept );
export const changeFolder = ( id, data ) => apiFetch( { path: `${ API }/${ id }`, method: 'POST', data } ).then( accept );
export const deleteFolder = ( id ) => apiFetch( { path: `${ API }/${ id }`, method: 'DELETE' } ).then( accept );
export const moveFiles = ( ids, folder ) => apiFetch( { path: `${ API }/assign`, method: 'POST', data: { ids, folder } } ).then( accept );

/** Whether a folder is the given one or inside it. */
export function isInside( id, ancestor ) {
	for ( let folder = id; folder; folder = tree.folders.find( ( f ) => f.id === folder )?.parent ) {
		if ( folder === ancestor ) {
			return true;
		}
	}
	return false;
}

/** Folders in display order with their depth. */
export function flatten( folders, parent = 0, depth = 0 ) {
	return folders.filter( ( f ) => f.parent === parent ).flatMap( ( f ) => [ { ...f, depth }, ...flatten( folders, f.id, depth + 1 ) ] );
}
