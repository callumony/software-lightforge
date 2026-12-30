/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, RadioControl, Spinner, TextControl } from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

/** Writes a Unix time as date and time in the format of the site. */
const when = ( seconds ) => dateI18n( getSettings().formats.datetime, seconds * 1000 );

/** Calls one of the update routes. */
const call = ( path, method = 'GET', data ) => apiFetch( { path: `/liteforge/v1/updates${ path }`, method, data } );

const LAST = {
	/* translators: 1: old version, 2: new version, 3: date and time. */
	updated: __( 'Updated from version %1$s to %2$s on %3$s.', 'liteforge-site-tools' ),
	/* translators: 1: version that was replaced, 2: version that was put back, 3: date and time. */
	back: __( 'Went back from version %1$s to %2$s on %3$s.', 'liteforge-site-tools' ),
	/* translators: 1: installed version, 2: version that was tried, 3: date and time. */
	restored: __( 'Version %2$s broke the site on %3$s, so version %1$s was put back.', 'liteforge-site-tools' ),
	/* translators: 1: installed version, 2: version that was tried, 3: date and time. */
	failed: __( 'The change on %3$s did not work.', 'liteforge-site-tools' ),
};

/** Shows the installed version, what is available and how the last change ended. */
function Now( { status, act, busy } ) {
	const { theme, source, available, last, checked, error, blocked } = status;
	const has = source.kind !== 'none';
	return (
		<section>
			<p className="lfst-updates-version">{ sprintf( /* translators: 1: theme name, 2: version. */ __( '%1$s, version %2$s', 'liteforge-site-tools' ), theme.name, theme.version ) }</p>
			{ blocked && <Notice status="warning" isDismissible={ false }>{ blocked }</Notice> }
			{ ! status.verifiable && <Notice status="warning" isDismissible={ false }>{ __( 'The signed file list of this theme (integrity.json) is missing or damaged. Updates cannot be checked without it, so none are installed. Upload the original ZIP once under Appearance > Themes.', 'liteforge-site-tools' ) }</Notice> }
			{ ! has && (
				<Notice status="info" isDismissible={ false }>
					{ __( 'No update address is set, so this theme looks for nothing and gets no updates. Whoever makes the theme puts two files on a web server or in a GitHub release: the ZIP and update.json. Enter that address below.', 'liteforge-site-tools' ) }
				</Notice>
			) }
			{ available && (
				<Notice status={ available.unmet ? 'warning' : 'success' } isDismissible={ false }>
					<p><strong>{ sprintf( /* translators: 1: version, 2: date. */ __( 'Version %1$s of %2$s is available.', 'liteforge-site-tools' ), available.version, dateI18n( getSettings().formats.date, available.date * 1000 ) ) }</strong></p>
					{ available.unmet && <p>{ available.unmet }</p> }
					{ available.skipped && <p>{ __( 'It is not installed automatically, because it did not work before or you went back from it. You can still install it by hand.', 'liteforge-site-tools' ) }</p> }
					{ available.notes && <p className="lfst-updates-notes">{ available.notes }</p> }
					{ ! available.unmet && ! blocked && status.can_update && <Button variant="primary" href={ status.update_url }>{ __( 'Install it on the updates screen', 'liteforge-site-tools' ) }</Button> }
				</Notice>
			) }
			{ has && ! available && ! error && <p>{ checked ? __( 'This is the newest version.', 'liteforge-site-tools' ) : __( 'WordPress has not looked for updates yet.', 'liteforge-site-tools' ) }</p> }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ has && (
				<div className="lfst-updates-row">
					<Button variant="secondary" isBusy={ busy === 'check' } disabled={ !! busy } onClick={ () => act( 'check', () => call( '/check', 'POST' ) ) }>{ __( 'Look for updates now', 'liteforge-site-tools' ) }</Button>
					{ checked > 0 && <span>{ sprintf( /* translators: %s: date and time. */ __( 'Last looked: %s', 'liteforge-site-tools' ), when( checked ) ) }</span> }
				</div>
			) }
			{ last && LAST[ last.result ] && <p>{ sprintf( LAST[ last.result ], last.from, last.to, when( last.time ) ) }{ last.text && <span className="lfst-updates-reason">{ last.text }</span> }</p> }
		</section>
	);
}

/** Lets the owner choose which versions install on their own. */
function Automatic( { status, act, busy } ) {
	return (
		<section>
			<h2>{ __( 'Automatic updates', 'liteforge-site-tools' ) }</h2>
			{ status.manual && ! status.blocked && status.mode !== 'notify' && <Notice status="warning" isDismissible={ false }>{ status.manual }</Notice> }
			<RadioControl
				label={ __( 'Install new versions', 'liteforge-site-tools' ) }
				help={ __( 'This is the same switch as "Auto-updates" under Appearance > Themes. WordPress sends an email to the site administrator after each automatic update.', 'liteforge-site-tools' ) }
				selected={ status.mode }
				disabled={ !! busy || ! status.can_update }
				options={ [
					{ value: 'all', label: __( 'Automatically, every version', 'liteforge-site-tools' ) },
					{ value: 'minor', label: __( 'Automatically, only small ones (1.2 to 1.3, but not 1.9 to 2.0)', 'liteforge-site-tools' ) },
					{ value: 'notify', label: __( 'Only tell me by email, I install them myself', 'liteforge-site-tools' ) },
				] }
				onChange={ ( mode ) => act( 'auto', () => call( '/auto', 'POST', { mode } ) ) }
			/>
		</section>
	);
}

/** Stores, replaces or deletes the GitHub token. It is never shown again. */
function Token( { status, act, busy } ) {
	const [ value, setValue ] = useState( '' );
	const { state, last4, constant } = status.token;
	if ( state === 'missing' ) {
		return <p className="description">{ __( 'Only public repositories work here, because this theme was built without the Connections feature that stores tokens.', 'liteforge-site-tools' ) }</p>;
	}
	if ( state === 'constant' ) {
		return <p>{ sprintf( /* translators: %s: name of a constant. */ __( 'The token comes from %s in wp-config.php.', 'liteforge-site-tools' ), constant ) }</p>;
	}
	const saved = state !== 'none';
	return (
		<div>
			{ state === 'locked' && <Notice status="warning" isDismissible={ false }>{ __( 'The saved token can no longer be read, usually because the security keys in wp-config.php changed. Enter it again.', 'liteforge-site-tools' ) }</Notice> }
			<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="password" autoComplete="off" label={ __( 'Token for a private repository (optional)', 'liteforge-site-tools' ) } placeholder={ last4 ? `•••• ${ last4 }` : '' } value={ value } onChange={ setValue } help={ __( 'On GitHub, create a fine-grained token for this one repository with read-only access to "Contents". It is stored encrypted and only sent to GitHub.', 'liteforge-site-tools' ) } />
			<div className="lfst-updates-row">
				<Button variant="secondary" disabled={ ! value.trim() || !! busy } isBusy={ busy === 'token' } onClick={ () => act( 'token', () => call( '/token', 'POST', { value } ) ).then( ( ok ) => ok && setValue( '' ) ) }>{ __( 'Save token', 'liteforge-site-tools' ) }</Button>
				{ saved && <Button variant="tertiary" isDestructive disabled={ !! busy } onClick={ () => act( 'token', () => call( '/token', 'DELETE' ) ) }>{ __( 'Delete token', 'liteforge-site-tools' ) }</Button> }
			</div>
		</div>
	);
}

/** Lets the owner choose where updates come from. */
function Source( { status, act, busy } ) {
	const [ form, setForm ] = useState( status.settings );
	const change = ( part ) => setForm( { ...form, ...part } );
	const built = status.built_in;
	const save = () => act( 'source', async () => {
		setForm( await apiFetch( { path: '/liteforge/v1/settings/updates', method: 'POST', data: { source: form.source, address: form.address, repository: form.repository } } ) );
		return form.source === 'none' ? call( '' ) : call( '/check', 'POST' );
	} );
	return (
		<section>
			<h2>{ __( 'Where updates come from', 'liteforge-site-tools' ) }</h2>
			<RadioControl
				label={ __( 'Source', 'liteforge-site-tools' ) }
				hideLabelFromVision
				selected={ form.source }
				options={ [
					{ value: 'theme', label: built ? sprintf( /* translators: %s: address. */ __( 'The address built into the theme: %s', 'liteforge-site-tools' ), built.kind === 'github' ? `github.com/${ built.address }` : built.address ) : __( 'The address built into the theme (this theme has none)', 'liteforge-site-tools' ) },
					{ value: 'manifest', label: __( 'Another web address', 'liteforge-site-tools' ) },
					{ value: 'github', label: __( 'Releases of a GitHub repository', 'liteforge-site-tools' ) },
					{ value: 'none', label: __( 'Nowhere. Do not look for updates', 'liteforge-site-tools' ) },
				] }
				onChange={ ( source ) => change( { source } ) }
			/>
			{ form.source === 'manifest' && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="url" label={ __( 'Address of update.json', 'liteforge-site-tools' ) } placeholder="https://example.com/themes/update.json" value={ form.address } onChange={ ( address ) => change( { address } ) } help={ __( 'The ZIP must be in the same folder.', 'liteforge-site-tools' ) } /> }
			{ form.source === 'github' && <TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Repository', 'liteforge-site-tools' ) } placeholder="owner/name" value={ form.repository } onChange={ ( repository ) => change( { repository } ) } help={ __( 'The newest release must contain the ZIP and update.json.', 'liteforge-site-tools' ) } /> }
			<div className="lfst-updates-row">
				<Button variant="primary" isBusy={ busy === 'source' } disabled={ !! busy } onClick={ save }>{ __( 'Save source', 'liteforge-site-tools' ) }</Button>
			</div>
			{ ( form.source === 'github' || ( form.source === 'theme' && built?.kind === 'github' ) ) && <Token status={ status } act={ act } busy={ busy } /> }
			<p className="description">{ __( 'Whatever the address, only versions signed by the maker of the installed theme are accepted.', 'liteforge-site-tools' ) }</p>
		</section>
	);
}

/** Offers the last versions, and warns about files that somebody edited. */
function Versions( { status, act, busy } ) {
	const { copies, changed } = status;
	const back = ( version ) => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( /* translators: %s: version. */ __( 'Go back to version %s? Your pages, menus, media and settings stay as they are.', 'liteforge-site-tools' ), version ) ) ) return;
		act( version, async () => {
			await call( '/back', 'POST', { version } );
			// The screen itself may be another one in that version.
			window.location.reload();
			return status;
		} );
	};
	return (
		<section>
			<h2>{ __( 'Earlier versions', 'liteforge-site-tools' ) }</h2>
			{ copies.length ? (
				<ul className="lfst-updates-copies">{ copies.map( ( c ) => (
					<li key={ c.version }>
						<span>{ sprintf( /* translators: 1: version, 2: date and time. */ __( 'Version %1$s, saved on %2$s', 'liteforge-site-tools' ), c.version, when( c.time ) ) }</span>
						<Button variant="secondary" isDestructive isBusy={ busy === c.version } disabled={ !! busy || ! status.can_update } onClick={ () => back( c.version ) }>{ sprintf( /* translators: %s: version. */ __( 'Go back to version %s', 'liteforge-site-tools' ), c.version ) }</Button>
					</li>
				) ) }</ul>
			) : <p>{ __( 'Before each update the installed version is saved. The last two are listed here.', 'liteforge-site-tools' ) }</p> }
			<h2>{ __( 'What an update leaves alone', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'Pages, media, menus, brand colors, changes made in the Site Editor, all settings, child themes, and your own files in the "blocks" and "languages" folders of the theme.', 'liteforge-site-tools' ) }</p>
			{ changed.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					<p>{ __( 'These theme files were edited on the server. An update replaces them. Move the changes to a child theme or to the Site Editor. The saved copy of this version will still have them.', 'liteforge-site-tools' ) }</p>
					<ul className="lfst-updates-files">{ changed.slice( 0, 20 ).map( ( f ) => <li key={ f }><code>{ f }</code></li> ) }</ul>
					{ changed.length > 20 && <p>{ sprintf( /* translators: %d: number of files. */ __( 'And %d more.', 'liteforge-site-tools' ), changed.length - 20 ) }</p> }
				</Notice>
			) }
		</section>
	);
}

function Panel() {
	const [ status, setStatus ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( 'load' );
	/** Runs one action, shows its result and says whether it worked. */
	const act = async ( name, run ) => {
		setBusy( name );
		setError( '' );
		try {
			setStatus( await run() );
			return true;
		} catch ( e ) {
			setError( e.message );
			return false;
		} finally {
			setBusy( '' );
		}
	};
	useEffect( () => { act( 'load', () => call( '' ) ); }, [] );
	return (
		<div className="lfst-updates">
			<div aria-live="polite">{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }</div>
			{ ! status && ! error && <Spinner /> }
			{ status && ! status.ours && <Notice status="info" isDismissible={ false }>{ __( 'The active theme was not made with Liteforge, so it gets its updates the usual way.', 'liteforge-site-tools' ) }</Notice> }
			{ status?.ours && (
				<>
					<Now status={ status } act={ act } busy={ busy } />
					{ status.source.kind !== 'none' && <Automatic status={ status } act={ act } busy={ busy } /> }
					<Source status={ status } act={ act } busy={ busy } />
					<Versions status={ status } act={ act } busy={ busy } />
					<p><a href={ status.themes_url }>{ __( 'Open Appearance > Themes', 'liteforge-site-tools' ) }</a></p>
				</>
			) }
		</div>
	);
}

window.lfst.registerPanel( 'updates', Panel );
