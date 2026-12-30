/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import { Button, CheckboxControl, FormFileUpload, Notice, TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

/** Reads names and addresses from the WordPress plugin directory, one per line or separated by commas. */
export function parseList( text ) {
	const good = [];
	const bad = [];
	for ( const raw of text.split( /[\n,]+/ ).map( ( x ) => x.trim() ).filter( Boolean ) ) {
		const slug = /^https?:\/\/([a-z-]+\.)?wordpress\.org\/plugins\/([a-z0-9-]+)/i.exec( raw )?.[ 2 ]?.toLowerCase() || ( /^[a-z0-9]+(-[a-z0-9]+)*$/.test( raw ) ? raw : '' );
		if ( ! slug ) bad.push( raw );
		else if ( ! good.includes( slug ) ) good.push( slug );
	}
	return { good, bad };
}

const WORD = { waiting: __( 'Waiting', 'liteforge-site-tools' ), working: __( 'Installing', 'liteforge-site-tools' ), done: __( 'Installed', 'liteforge-site-tools' ), active: __( 'Installed and active', 'liteforge-site-tools' ), failed: __( 'Failed', 'liteforge-site-tools' ) };

/** Installs one item: a name through WordPress's own route, a ZIP through ours. */
async function install( item, activate ) {
	if ( item.file ) {
		const body = new FormData();
		body.append( 'file', item.file );
		body.append( 'activate', activate ? 'true' : 'false' );
		const r = await apiFetch( { path: '/liteforge/v1/plugins/upload', method: 'POST', body } );
		return { name: r.name || item.name, state: r.active ? 'active' : 'done', message: r.message };
	}
	const r = await apiFetch( { path: '/wp/v2/plugins', method: 'POST', data: { slug: item.name, status: activate ? 'active' : 'inactive' } } );
	return { name: r.name, state: r.status === 'inactive' ? 'done' : 'active', message: '' };
}

function Panel() {
	const [ text, setText ] = useState( '' );
	const [ files, setFiles ] = useState( [] );
	const [ activate, setActivate ] = useState( true );
	const [ rows, setRows ] = useState( [] );
	const [ busy, setBusy ] = useState( false );
	const { good, bad } = parseList( text );
	const total = good.length + files.length;
	const run = async () => {
		const list = [ ...good.map( ( name ) => ( { name, state: 'waiting' } ) ), ...files.map( ( file ) => ( { name: file.name, file, state: 'waiting' } ) ) ];
		setRows( list );
		setBusy( true );
		// One at a time: WordPress locks its files while it installs.
		for ( let i = 0; i < list.length; i++ ) {
			list[ i ] = { ...list[ i ], state: 'working' };
			setRows( [ ...list ] );
			try {
				list[ i ] = { ...list[ i ], ...( await install( list[ i ], activate ) ) };
			} catch ( e ) {
				list[ i ] = { ...list[ i ], state: 'failed', message: e.code === 'folder_exists' ? __( 'This plugin is already installed.', 'liteforge-site-tools' ) : e.message };
			}
			setRows( [ ...list ] );
		}
		setText( '' );
		setFiles( [] );
		setBusy( false );
	};
	return (
		<div className="lfst-plugins">
			<h2>{ __( 'Install several plugins', 'liteforge-site-tools' ) }</h2>
			<TextareaControl __nextHasNoMarginBottom label={ __( 'Plugins from WordPress.org', 'liteforge-site-tools' ) } help={ __( 'One per line: the address of the plugin page, or the last part of that address.', 'liteforge-site-tools' ) } placeholder={ 'https://wordpress.org/plugins/kadence-blocks/' } rows={ 5 } value={ text } onChange={ setText } disabled={ busy } />
			{ bad.length > 0 && <Notice status="warning" isDismissible={ false }>{ sprintf( /* translators: %s: list of entries. */ __( 'Not recognised and left out: %s', 'liteforge-site-tools' ), bad.join( ', ' ) ) }</Notice> }
			<div className="lfst-plugins-files">
				<FormFileUpload __next40pxDefaultSize variant="secondary" accept=".zip" multiple disabled={ busy } onChange={ ( e ) => setFiles( [ ...files, ...[ ...e.currentTarget.files ].filter( ( f ) => /\.zip$/i.test( f.name ) && ! files.some( ( x ) => x.name === f.name ) ) ] ) }>{ __( 'Add ZIP files', 'liteforge-site-tools' ) }</FormFileUpload>
				{ files.length > 0 && <ul>{ files.map( ( f ) => <li key={ f.name }>{ f.name } <Button variant="link" isDestructive disabled={ busy } onClick={ () => setFiles( files.filter( ( x ) => x !== f ) ) } aria-label={ sprintf( /* translators: %s: file name. */ __( 'Remove %s', 'liteforge-site-tools' ), f.name ) }>{ __( 'Remove', 'liteforge-site-tools' ) }</Button></li> ) }</ul> }
			</div>
			<p className="description">{ __( 'Install a ZIP only when you trust where it comes from. A plugin can do anything on your site.', 'liteforge-site-tools' ) }</p>
			<CheckboxControl __nextHasNoMarginBottom label={ __( 'Switch the plugins on after installing', 'liteforge-site-tools' ) } checked={ activate } onChange={ setActivate } disabled={ busy } />
			<Button variant="primary" onClick={ run } isBusy={ busy } disabled={ busy || ! total }>{ total > 1 ? sprintf( /* translators: %d: number of plugins. */ __( 'Install %d plugins', 'liteforge-site-tools' ), total ) : __( 'Install', 'liteforge-site-tools' ) }</Button>
			{ rows.length > 0 && (
				<table className="widefat striped" aria-live="polite">
					<thead><tr><th scope="col">{ __( 'Plugin', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Result', 'liteforge-site-tools' ) }</th></tr></thead>
					<tbody>{ rows.map( ( r, i ) => <tr key={ i }><td>{ r.name }</td><td className={ `is-${ r.state }` }>{ WORD[ r.state ] }{ r.message ? `. ${ r.message }` : '' }</td></tr> ) }</tbody>
				</table>
			) }
			<h2>{ __( 'What each plugin is used for', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'The plugin list has a column "Used for". It shows the blocks, shortcodes and content each plugin adds to your published pages. You can replace a line with your own words.', 'liteforge-site-tools' ) }</p>
			<Button variant="secondary" href="plugins.php">{ __( 'Open the plugin list', 'liteforge-site-tools' ) }</Button>
		</div>
	);
}

window.lfst.registerPanel( 'plugins', Panel );
