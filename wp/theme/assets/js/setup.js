/* global wp, lfThemeSetup */
( function () {
	'use strict';

	const { apiFetch } = wp;
	const { __, _n, sprintf } = wp.i18n;
	const root = document.getElementById( 'lf-setup' );
	const base = '/' + lfThemeSetup.namespace;
	let data;

	/**
	 * Creates an element. Text is always set as text, never as HTML.
	 *
	 * @param {string}                tag      Tag name.
	 * @param {Object}                props    Properties and attributes.
	 * @param {...(Node|string|null)} children Child nodes.
	 * @return {HTMLElement} Element.
	 */
	function el( tag, props, ...children ) {
		const node = document.createElement( tag );
		Object.entries( props || {} ).forEach( ( [ key, value ] ) => {
			if ( key.startsWith( 'on' ) ) {
				node.addEventListener( key.slice( 2 ), value );
			} else if ( key in node && key !== 'list' ) {
				node[ key ] = value;
			} else {
				node.setAttribute( key, value );
			}
		} );
		children.flat().forEach( ( child ) => child !== null && child !== undefined && node.append( child ) );
		return node;
	}

	const request = ( path, method, body ) => apiFetch( { path: base + path, method: method || 'GET', data: body } );
	const section = ( title, ...children ) => el( 'section', { className: 'lf-setup__section' }, el( 'h2', {}, title ), ...children );
	const actions = { create: __( 'New page', 'lf-theme' ), update: __( 'Refresh', 'lf-theme' ), keep: __( 'Keep your edited version', 'lf-theme' ), rename: __( 'New page with a different address, because this one is taken', 'lf-theme' ) };
	const stages = { plugin: __( 'Installing plugins', 'lf-theme' ), check: __( 'Checking blocks', 'lf-theme' ), media: __( 'Adding images', 'lf-theme' ), page: __( 'Creating pages', 'lf-theme' ), menu: __( 'Creating menus', 'lf-theme' ), content: __( 'Filling pages', 'lf-theme' ), part: __( 'Saving the header and footer', 'lf-theme' ), options: __( 'Applying site settings', 'lf-theme' ), verify: __( 'Checking the result', 'lf-theme' ) };

	/**
	 * Builds a labelled checkbox with help text.
	 *
	 * @param {string} name Field name.
	 * @param {string} label Visible label.
	 * @param {string} help Help text.
	 * @param {boolean} checked Whether it starts checked.
	 * @param {boolean} [disabled] Whether it can be changed.
	 * @return {HTMLElement} Option row.
	 */
	function checkbox( name, label, help, checked, disabled ) {
		const id = 'lf-' + name;
		return el( 'div', { className: 'lf-setup__option' }, el( 'input', { type: 'checkbox', id, name, checked, disabled: Boolean( disabled ), 'aria-describedby': id + '-help' } ), el( 'div', {}, el( 'label', { htmlFor: id }, label ), el( 'p', { id: id + '-help', className: 'description' }, help ) ) );
	}

	/**
	 * Builds the row for one plugin, with what will happen to it.
	 *
	 * @param {Object} plugin Plugin status from the server.
	 * @return {HTMLElement} Option row.
	 */
	function pluginRow( plugin ) {
		let status = plugin.source === 'bundled' ? __( 'Included with this theme', 'lf-theme' ) : __( 'From WordPress.org', 'lf-theme' );
		if ( plugin.active ) {
			status = __( 'Active', 'lf-theme' );
		} else if ( plugin.installed ) {
			status = __( 'Installed, will be activated', 'lf-theme' );
		}
		if ( plugin.outdated ) {
			status = sprintf( /* translators: %s: version number */ __( 'Update to version %s or newer from Plugins first', 'lf-theme' ), plugin.minVersion );
		}
		const row = checkbox( 'plugin-' + plugin.slug, plugin.name + ( plugin.required ? ' ' + __( '(required)', 'lf-theme' ) : '' ), [ plugin.purpose, status ].filter( Boolean ).join( ' ' ) + '.', true, plugin.required );
		row.querySelector( 'input' ).dataset.plugin = plugin.slug;
		return row;
	}

	/**
	 * Builds a list of edit links.
	 *
	 * @param {Object[]} links Items with a label, help text and address.
	 * @return {HTMLElement} List.
	 */
	function linkGrid( links ) {
		return el( 'ul', { className: 'lf-setup__links' }, links.map( ( link ) => el( 'li', {}, el( 'a', { href: link.url }, link.label ), link.help ? el( 'p', {}, link.help ) : null ) ) );
	}

	/**
	 * Shows edit links after setup has finished.
	 */
	function renderHub() {
		const { links, progress } = data;
		const undo = el( 'button', { type: 'button', className: 'button', onclick: undoSetup }, __( 'Undo setup', 'lf-theme' ) );
		const again = el( 'button', { type: 'button', className: 'button', onclick: renderStart }, __( 'Run setup again', 'lf-theme' ) );
		root.replaceChildren(
			el( 'p', { className: 'lf-setup__lead' }, __( 'Your site is ready to edit.', 'lf-theme' ), ' ', el( 'a', { href: progress.home }, __( 'View site', 'lf-theme' ) ) ),
			progress.notes.length ? section( __( 'Notes from setup', 'lf-theme' ), el( 'ul', { className: 'ul-disc' }, progress.notes.map( ( note ) => el( 'li', {}, note ) ) ) ) : '',
			section( __( 'Pages', 'lf-theme' ), linkGrid( links.pages ) ),
			section( __( 'Header, footer and other parts', 'lf-theme' ), el( 'p', {}, __( 'A part appears on every page that uses it. Change it once here.', 'lf-theme' ) ), linkGrid( links.parts ) ),
			section( __( 'Brand and menus', 'lf-theme' ), linkGrid( links.look ) ),
			section( __( 'Setup', 'lf-theme' ), el( 'p', {}, __( 'Undo removes only what setup added and you have not changed. Your own edits stay.', 'lf-theme' ) ), el( 'p', {}, again, ' ', undo ) )
		);
	}

	/**
	 * Shows the options and a preview of what setup will add.
	 */
	function renderStart() {
		const { preview, plugins } = data;
		const blocked = preview.requires.filter( ( item ) => ! item.ok );
		const button = el( 'button', { type: 'submit', className: 'button button-primary button-hero', disabled: blocked.length > 0 }, __( 'Set up my site', 'lf-theme' ) );
		const form = el(
			'form',
			{ onsubmit: start },
			plugins.length ? section( __( 'Plugins', 'lf-theme' ), el( 'p', {}, __( 'Checked plugins are installed and activated for you.', 'lf-theme' ) ), plugins.map( pluginRow ) ) : '',
			section(
				__( 'Options', 'lf-theme' ),
				checkbox( 'publish', __( 'Publish the pages', 'lf-theme' ), __( 'Leave this off to review them as drafts first.', 'lf-theme' ), preview.fresh ),
				checkbox( 'homepage', __( 'Use the new Home page as the homepage', 'lf-theme' ), sprintf( /* translators: %s: current homepage */ __( 'The homepage is currently: %s.', 'lf-theme' ), preview.current.homepage ), preview.fresh ),
				checkbox( 'identity', __( 'Use the site name, logo and icon from the design', 'lf-theme' ), sprintf( /* translators: 1: current name, 2: new name */ __( 'The site name changes from "%1$s" to "%2$s".', 'lf-theme' ), preview.current.title, preview.site.title || preview.current.title ), preview.fresh ),
				checkbox( 'permalinks', __( 'Use readable page addresses if none are set', 'lf-theme' ), __( 'Applies only when permalinks are set to Plain.', 'lf-theme' ), true )
			),
			preview.email === null ? '' : section(
				__( 'Contact form', 'lf-theme' ),
				el( 'p', {}, el( 'label', { htmlFor: 'lf-email' }, __( 'Send messages to', 'lf-theme' ) ), ' ', el( 'input', { type: 'email', id: 'lf-email', name: 'email', className: 'regular-text', value: preview.email, autocomplete: 'email', maxLength: 254, 'aria-describedby': 'lf-email-help' } ) ),
				el( 'p', { id: 'lf-email-help', className: 'description' }, __( 'Visitors never see this address. You can change it later in Theme settings, Forms.', 'lf-theme' ) )
			),
			section(
				__( 'What will be added', 'lf-theme' ),
				el( 'table', { className: 'widefat striped' }, el( 'thead', {}, el( 'tr', {}, [ __( 'Page', 'lf-theme' ), __( 'Address', 'lf-theme' ), __( 'Action', 'lf-theme' ) ].map( ( h ) => el( 'th', { scope: 'col' }, h ) ) ) ), el( 'tbody', {}, preview.pages.map( ( p ) => el( 'tr', {}, el( 'td', {}, p.title ), el( 'td', {}, el( 'code', {}, p.path ) ), el( 'td', {}, actions[ p.action ] ) ) ) ) ),
				el( 'p', {}, sprintf( /* translators: %d: number of files */ _n( 'Also adds %d file to the Media Library, the menus, the header and the footer.', 'Also adds %d files to the Media Library, the menus, the header and the footer.', preview.media, 'lf-theme' ), preview.media ) )
			),
			blocked.length ? section( __( 'Fix these first', 'lf-theme' ), el( 'ul', { className: 'ul-disc' }, blocked.map( ( item ) => el( 'li', {}, item.label + '. ' + item.fix ) ) ) ) : '',
			el( 'p', {}, button )
		);
		root.replaceChildren( el( 'p', { className: 'lf-setup__lead' }, __( 'Setup adds the pages, images and menus from your design. Existing pages and posts are not changed.', 'lf-theme' ) ), form );
	}

	/**
	 * Shows progress, or an error with a way to continue.
	 *
	 * @param {Object} progress Progress from the server.
	 * @param {string} [error] Error message.
	 */
	function renderProgress( progress, error ) {
		const percent = progress.total ? Math.round( ( progress.done / progress.total ) * 100 ) : 0;
		let bar = root.querySelector( 'progress' );
		if ( ! bar ) {
			root.replaceChildren( section( __( 'Setting up your site', 'lf-theme' ), el( 'progress', { max: 100, value: 0, 'aria-label': __( 'Setup progress', 'lf-theme' ) } ), el( 'p', { className: 'lf-setup__stage', role: 'status' } ), el( 'div', { className: 'lf-setup__error' } ) ) );
			bar = root.querySelector( 'progress' );
		}
		bar.value = percent;
		const stage = root.querySelector( '.lf-setup__stage' );
		const text = stages[ progress.next ] || __( 'Finishing', 'lf-theme' );
		if ( stage.textContent !== text ) {
			stage.textContent = text;
		}
		root.querySelector( '.lf-setup__error' ).replaceChildren( ...( error ? [ el( 'div', { className: 'notice notice-error inline', role: 'alert' }, el( 'p', {}, error ) ), el( 'p', {}, el( 'button', { type: 'button', className: 'button button-primary', onclick: () => run( progress ) }, __( 'Continue', 'lf-theme' ) ), ' ', el( 'button', { type: 'button', className: 'button', onclick: renderStart }, __( 'Change options', 'lf-theme' ) ) ) ] : [] ) );
	}

	/**
	 * Runs setup steps until the server reports that it is done or something fails.
	 *
	 * @param {Object} progress Progress to continue from.
	 */
	async function run( progress ) {
		renderProgress( progress );
		while ( progress.status === 'running' ) {
			try {
				progress = await request( '/setup/step', 'POST' );
				renderProgress( progress );
			} catch ( error ) {
				renderProgress( progress, error.message || __( 'The server did not answer. Check your connection, then continue.', 'lf-theme' ) );
				return;
			}
		}
		await load();
		wp.a11y.speak( __( 'Setup is complete.', 'lf-theme' ), 'assertive' );
	}

	/**
	 * Starts setup with the chosen options.
	 *
	 * @param {Event} event Form submission.
	 */
	async function start( event ) {
		event.preventDefault();
		const form = event.target;
		const body = { plugins: [ ...form.querySelectorAll( '[data-plugin]:checked' ) ].map( ( input ) => input.dataset.plugin ) };
		[ 'publish', 'homepage', 'identity', 'permalinks' ].forEach( ( name ) => ( body[ name ] = form.elements[ name ].checked ) );
		if ( form.elements.email ) {
			body.email = form.elements.email.value.trim();
		}
		try {
			await run( await request( '/setup/start', 'POST', body ) );
		} catch ( error ) {
			form.prepend( el( 'div', { className: 'notice notice-error inline', role: 'alert' }, el( 'p', {}, error.message ) ) );
		}
	}

	/**
	 * Removes what setup added, after asking.
	 *
	 * @param {Event} event Button click.
	 */
	async function undoSetup( event ) {
		// eslint-disable-next-line no-alert -- A native confirmation is accessible and cannot be missed.
		if ( ! window.confirm( __( 'Remove the pages, images, menus and settings that setup added? Items you have edited are kept.', 'lf-theme' ) ) ) {
			return;
		}
		event.target.disabled = true;
		const result = await request( '/setup/undo', 'POST' );
		await load();
		root.prepend( el( 'div', { className: 'notice notice-success inline', role: 'status' }, el( 'p', {}, sprintf( /* translators: 1: number removed, 2: number kept */ __( 'Removed %1$d items. Kept %2$d that you had changed.', 'lf-theme' ), result.removed, result.kept.length ) ) ) );
	}

	/**
	 * Loads the current state and shows the matching view.
	 */
	async function load() {
		try {
			data = await request( '/setup' );
		} catch ( error ) {
			root.replaceChildren( el( 'div', { className: 'notice notice-error inline', role: 'alert' }, el( 'p', {}, error.message ) ) );
			return;
		} finally {
			root.removeAttribute( 'aria-busy' );
		}
		if ( data.progress.status === 'done' ) {
			renderHub();
		} else if ( data.progress.status === 'running' ) {
			renderProgress( data.progress, data.progress.error || __( 'Setup stopped before it finished. Continue where it left off.', 'lf-theme' ) );
		} else {
			renderStart();
		}
	}

	load();
}() );
