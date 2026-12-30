import apiFetch from '@wordpress/api-fetch';
import { createRoot, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FolderPanel, startFileDrag } from './panel.jsx';
import { listUrl, refresh, startFolder, UNSORTED } from './store.js';
import './index.css';

/** Open media views with a folder tree, newest last. */
const views = [];
const onUploadScreen = document.body?.classList.contains( 'media-new-php' );

/** Folder for new uploads: the one open in the media view on screen. */
function uploadFolder() {
	const visible = views.filter( ( view ) => view.el.isConnected && view.el.offsetParent !== null ).pop();
	const folder = visible ? visible.folder() : onUploadScreen ? startFolder : 0;
	return folder > 0 ? folder : 0;
}

// Uploads that go through the REST API: the block editor, and images prepared by the browser on secure sites.
apiFetch.use( ( options, next ) => {
	const path = options.path || '';
	const folder = uploadFolder();
	if ( folder && options.method === 'POST' && /^\/?wp\/v2\/media(\?|$)/.test( path ) && options.body instanceof window.FormData ) {
		options.body.append( 'lfst_folder', folder );
	}
	return next( options );
} );

/** Makes tiles draggable only when a drag can start, so WordPress needs no changed markup. */
function enableDragging( element, itemSelector, getIds ) {
	element.addEventListener( 'pointerdown', ( event ) => {
		const item = event.pointerType === 'mouse' && event.target.closest( itemSelector );
		if ( item && ! event.target.closest( 'input, select, textarea' ) ) {
			item.draggable = true;
			// Otherwise the browser drags the picture or link inside instead.
			item.querySelectorAll( 'img, a' ).forEach( ( child ) => { child.draggable = false; } );
		}
	}, true );
	element.addEventListener( 'dragstart', ( event ) => {
		const item = event.target.closest?.( itemSelector );
		const ids = item ? getIds( item ) : [];
		if ( ids.length ) {
			startFileDrag( event, ids );
		}
	} );
}

function patchMediaViews() {
	const media = window.wp?.media;
	const Browser = media?.view?.AttachmentsBrowser;
	if ( ! Browser ) {
		return;
	}

	function Tree( { view } ) {
		const { collection, controller } = view;
		const [ folder, setFolder ] = useState( collection.props.get( 'lfst_folder' ) || 0 );
		const selection = view.options.selection;
		const read = () => ( selection?.pluck( 'id' ) || [] ).filter( Number.isInteger );
		const [ selected, setSelected ] = useState( read );
		useEffect( () => {
			const update = () => setSelected( read() );
			const changed = () => setFolder( collection.props.get( 'lfst_folder' ) || 0 );
			selection?.on( 'add remove reset', update );
			collection.props.on( 'change:lfst_folder', changed );
			return () => {
				selection?.off( 'add remove reset', update );
				collection.props.off( 'change:lfst_folder', changed );
			};
		}, [] ); // eslint-disable-line react-hooks/exhaustive-deps
		const openFolder = ( id ) => {
			if ( id ) {
				collection.props.set( 'lfst_folder', id );
			} else {
				collection.props.unset( 'lfst_folder' );
			}
			if ( controller.isModeActive( 'grid' ) ) {
				const url = new URL( window.location.href );
				if ( id ) {
					url.searchParams.set( 'lfst_folder', id );
				} else {
					url.searchParams.delete( 'lfst_folder' );
				}
				window.history.replaceState( window.history.state, '', url );
			}
		};
		return <FolderPanel current={ folder } onOpen={ openFolder } selected={ selected } onMoved={ ( ids ) => {
			ids.forEach( ( id ) => media.attachment( id ).unset( 'compat', { silent: true } ) );
			selection?.remove( ids.map( ( id ) => media.attachment( id ) ) );
			if ( folder ) {
				collection._requery( true );
			}
		} } selectHint={ controller.isModeActive( 'grid' ) ? __( 'Drag files onto a folder, or press “Bulk select” and choose files to move them.', 'liteforge-site-tools' ) : __( 'Drag files onto a folder, or select files to move them.', 'liteforge-site-tools' ) } />;
	}

	const initialize = Browser.prototype.initialize;
	const dispose = Browser.prototype.dispose;
	Browser.prototype.initialize = function( ...args ) {
		initialize.apply( this, args );
		const { collection } = this;
		// Galleries being arranged and similar fixed lists are not a view of the library.
		if ( ! collection?.props?.get( 'query' ) ) {
			return;
		}
		if ( this.controller.isModeActive( 'grid' ) && startFolder ) {
			collection.props.set( 'lfst_folder', startFolder );
		}
		const mount = new media.View( { className: 'lfst-folders-mount' } );
		this.views.add( mount, { at: 0 } );
		this.$el.addClass( 'has-lfst-folders' );
		const root = createRoot( mount.el );
		root.render( <Tree view={ this } /> );

		const entry = { el: this.el, folder: () => collection.props.get( 'lfst_folder' ) || 0 };
		views.push( entry );
		// WordPress shows running uploads only in unfiltered lists. They belong in the open folder as well.
		const observe = () => collection.props.get( 'lfst_folder' ) > 0 && window.wp.Uploader?.queue && collection.mirroring?.observe( window.wp.Uploader.queue );
		const uploaded = () => {
			refresh().catch( () => {} );
			if ( collection.props.get( 'lfst_folder' ) ) {
				collection._requery( true );
				observe();
			}
		};
		collection.props.on( 'change:lfst_folder', observe );
		window.wp.Uploader?.queue?.on( 'reset', uploaded );
		this.lfstCleanUp = () => {
			views.splice( views.indexOf( entry ), 1 );
			collection.props.off( 'change:lfst_folder', observe );
			window.wp.Uploader?.queue?.off( 'reset', uploaded );
			setTimeout( () => root.unmount() );
		};
		enableDragging( this.el, 'li.attachment', ( item ) => {
			const id = Number( item.dataset.id );
			const selected = this.options.selection?.pluck( 'id' ) || [];
			return Number.isInteger( id ) && id ? ( selected.includes( id ) ? selected : [ id ] ) : [];
		} );
	};
	Browser.prototype.dispose = function( ...args ) {
		this.lfstCleanUp?.();
		return dispose.apply( this, args );
	};

	const init = window.wp.Uploader?.prototype.init;
	if ( init ) {
		window.wp.Uploader.prototype.init = function( ...args ) {
			init.apply( this, args );
			this.uploader?.bind( 'BeforeUpload', ( up ) => { up.settings.multipart_params.lfst_folder = uploadFolder(); } );
		};
	}

	// The folder menu in the attachment details.
	const saveCompat = media.model.Attachment.prototype.saveCompat;
	media.model.Attachment.prototype.saveCompat = function( data, ...rest ) {
		const request = saveCompat.call( this, data, ...rest );
		if ( Object.keys( data || {} ).some( ( key ) => key.endsWith( '[lfst_folder]' ) ) ) {
			request.done( () => refresh().catch( () => {} ) );
		}
		return request;
	};
}

function ListTree() {
	const form = document.getElementById( 'posts-filter' );
	const boxes = () => [ ...form.querySelectorAll( 'input[name="media[]"]:checked' ) ].map( ( box ) => Number( box.value ) );
	const [ selected, setSelected ] = useState( boxes );
	useEffect( () => {
		// WordPress changes the boxes itself for “select all”, after its own click handler.
		const update = () => setTimeout( () => setSelected( boxes() ) );
		form.addEventListener( 'change', update );
		form.addEventListener( 'click', update );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps
	const open = ( id ) => {
		const url = new URL( listUrl, window.location.href );
		url.searchParams.set( 'mode', 'list' );
		if ( id ) {
			url.searchParams.set( 'lfst_folder', id );
		}
		window.location.assign( url );
	};
	return <FolderPanel current={ startFolder } onOpen={ open } selected={ selected } onMoved={ () => window.location.reload() } selectHint={ __( 'Drag rows onto a folder, or tick files to move them.', 'liteforge-site-tools' ) } />;
}

function mountList() {
	const form = document.getElementById( 'posts-filter' );
	if ( ! form || ! document.body.classList.contains( 'upload-php' ) || ! form.querySelector( '.wp-list-table.media' ) ) {
		return;
	}
	const layout = document.createElement( 'div' );
	layout.className = 'lfst-folders-list';
	const mount = document.createElement( 'div' );
	mount.className = 'lfst-folders-mount';
	form.before( layout );
	layout.append( mount, form );
	createRoot( mount ).render( <ListTree /> );
	enableDragging( form, 'tbody tr[id^="post-"]', ( row ) => {
		const id = Number( row.id.slice( 5 ) );
		const selected = [ ...form.querySelectorAll( 'input[name="media[]"]:checked' ) ].map( ( box ) => Number( box.value ) );
		return selected.includes( id ) ? selected : [ id ];
	} );
	if ( startFolder > 0 ) {
		document.querySelectorAll( 'a.page-title-action[href*="media-new.php"]' ).forEach( ( link ) => {
			const url = new URL( link.href );
			url.searchParams.set( 'lfst_folder', startFolder );
			link.href = url;
		} );
	}
}

patchMediaViews();
if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mountList );
} else {
	mountList();
}
