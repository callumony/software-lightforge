/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import { Button, FormFileUpload, Notice, ToggleControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

const RESULTS = {
	create: __( 'Add', 'liteforge-site-tools' ),
	update: __( 'Replace', 'liteforge-site-tools' ),
	skip: __( 'Skip', 'liteforge-site-tools' ),
	error: __( 'Error', 'liteforge-site-tools' ),
};

/** Reads UTF-8, and falls back to the encoding Excel uses for plain CSV on Windows. */
async function readFile( file ) {
	const bytes = await file.arrayBuffer();
	try {
		return new TextDecoder( 'utf-8', { fatal: true } ).decode( bytes );
	} catch {
		return new TextDecoder( 'windows-1252' ).decode( bytes );
	}
}

export function Transfer() {
	const [ file, setFile ] = useState( null );
	const [ replace, setReplace ] = useState( false );
	const [ plan, setPlan ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const run = async ( source, options, commit ) => {
		setBusy( true );
		setError( '' );
		try {
			setPlan( await apiFetch( { path: '/liteforge/v1/redirects/import', method: 'POST', data: { csv: source.text, replace: options, commit } } ) );
			if ( commit ) setFile( null );
		} catch ( e ) {
			setPlan( null );
			setError( e.message );
		}
		setBusy( false );
	};
	const choose = async ( chosen ) => {
		if ( ! chosen ) return;
		const next = { name: chosen.name, text: await readFile( chosen ) };
		setFile( next );
		run( next, replace, false );
	};
	const ready = plan && ! plan.committed ? plan.counts.create + plan.counts.update : 0;
	return (
		<>
			<h2>{ __( 'Import', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'Use a CSV file with the columns source, target and status. The columns match (exact, wildcard or regex), query (ignore, require or pass), ignore_case, ignore_slash and enabled are optional. Nothing is saved until you confirm.', 'liteforge-site-tools' ) }</p>
			<div className="lfst-form">
				<ToggleControl __nextHasNoMarginBottom label={ __( 'Replace redirects that have the same old address', 'liteforge-site-tools' ) } checked={ replace } onChange={ ( on ) => { setReplace( on ); if ( file ) run( file, on, false ); } } />
				<FormFileUpload __next40pxDefaultSize variant="secondary" accept=".csv,text/csv,text/plain" onChange={ ( e ) => { choose( e.target.files[ 0 ] ); e.target.value = ''; } }>{ __( 'Choose file', 'liteforge-site-tools' ) }</FormFileUpload>
			</div>
			<div role="status">
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				{ plan && (
					<p><strong>{ sprintf(
						plan.committed
							/* translators: 1: added, 2: replaced, 3: skipped, 4: rows with errors. */
							? __( 'Import finished. Added: %1$d. Replaced: %2$d. Skipped: %3$d. Errors: %4$d.', 'liteforge-site-tools' )
							/* translators: 1: to add, 2: to replace, 3: to skip, 4: rows with errors. */
							: __( 'Preview. To add: %1$d. To replace: %2$d. To skip: %3$d. Errors: %4$d.', 'liteforge-site-tools' ),
						plan.counts.create, plan.counts.update, plan.counts.skip, plan.counts.error
					) }</strong>{ file && ` (${ file.name })` }</p>
				) }
			</div>
			{ plan && (
				<>
					{ ! plan.committed && <Button __next40pxDefaultSize variant="primary" isBusy={ busy } disabled={ busy || ! ready } onClick={ () => run( file, replace, true ) }>{ plan.counts.error ? __( 'Import the rows without errors', 'liteforge-site-tools' ) : __( 'Import', 'liteforge-site-tools' ) }</Button> }
					{ plan.total > plan.rows.length && <p className="description">{ sprintf( /* translators: 1: rows shown, 2: all rows. */ __( 'Showing %1$d of %2$d rows. Rows that need attention come first.', 'liteforge-site-tools' ), plan.rows.length, plan.total ) }</p> }
					<table className="widefat striped lfst-redirect-table">
						<thead><tr><th scope="col">{ __( 'Line', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Old address', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'New address', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Result', 'liteforge-site-tools' ) }</th></tr></thead>
						<tbody>{ plan.rows.map( ( r ) => <tr key={ r.line }><td>{ r.line }</td><td><code>{ r.source }</code></td><td>{ r.target }</td><td><strong>{ RESULTS[ r.result ] }</strong>{ r.message && <div>{ r.message }</div> }</td></tr> ) }</tbody>
					</table>
				</>
			) }
			<h2>{ __( 'Export', 'liteforge-site-tools' ) }</h2>
			<p>{ __( 'Downloads every redirect as a CSV file that can be imported here or on another site.', 'liteforge-site-tools' ) }</p>
			<Button __next40pxDefaultSize variant="secondary" href={ window.lfstRedirects.exportUrl }>{ __( 'Export CSV', 'liteforge-site-tools' ) }</Button>
		</>
	);
}
