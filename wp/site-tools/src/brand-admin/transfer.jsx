/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { Button, FormFileUpload } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { call } from './api.js';

/** A titled list of sentences, or nothing. */
function Report( { title, items } ) {
	return items.length > 0 && <><h4>{ title }</h4><ul className="lfst-brand-report">{ items.map( ( text ) => <li key={ text }>{ text }</li> ) }</ul></>;
}

/** The tab that exports and imports the whole kit. */
export function Transfer( { attempt, busy, setState, setSettings, setDraft } ) {
	const [ file, setFile ] = useState( null );
	const [ plan, setPlan ] = useState( null );
	/** Saves the kit as a file on the computer. */
	const download = async () => {
		const kit = await attempt( () => call( '/export' ) );
		if ( ! kit ) return;
		const url = URL.createObjectURL( new Blob( [ JSON.stringify( kit, null, 2 ) ], { type: 'application/json' } ) );
		Object.assign( document.createElement( 'a' ), { href: url, download: `brand-kit-${ kit.theme }-${ kit.created }.json` } ).click();
		setTimeout( () => URL.revokeObjectURL( url ), 1000 );
	};
	/** Reads a file and asks the server what it would change. */
	const choose = async ( chosen ) => {
		setPlan( null );
		setFile( null );
		if ( ! chosen ) return;
		const answer = await attempt( async () => {
			let kit;
			try {
				kit = JSON.parse( await chosen.text() );
			} catch {
				throw new Error( __( 'This is not a brand kit file. Choose the JSON file that was exported from this screen.', 'liteforge-site-tools' ) );
			}
			return { kit, plan: await call( '/import', { kit } ) };
		} );
		if ( answer ) {
			setFile( { name: chosen.name, kit: answer.kit } );
			setPlan( answer.plan );
		}
	};
	/** Applies the file. */
	const apply = async () => {
		const answer = await attempt( async () => {
			const result = await call( '/import', { kit: file.kit, apply: true } );
			return { result, settings: await apiFetch( { path: '/liteforge/v1/settings/brand' } ) };
		}, __( 'Brand kit imported.', 'liteforge-site-tools' ) );
		if ( ! answer ) return;
		setDraft( null );
		setState( answer.result.state );
		setSettings( answer.settings );
		setPlan( answer.result );
		setFile( null );
	};
	return (
		<>
			<h3>{ __( 'Export', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'Saves colors, palettes, font choices, sharing content and the login page in one file. Pictures and fonts are only named in it, so copy those files yourself.', 'liteforge-site-tools' ) }</p>
			<Button __next40pxDefaultSize variant="secondary" disabled={ busy } onClick={ download }>{ __( 'Export brand kit', 'liteforge-site-tools' ) }</Button>
			<h3>{ __( 'Import', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'Upload the pictures and fonts first. They are found by their file name. You see what will change before anything is saved.', 'liteforge-site-tools' ) }</p>
			<FormFileUpload __next40pxDefaultSize variant="secondary" accept=".json,application/json" onChange={ ( e ) => { choose( e.target.files[ 0 ] ); e.target.value = ''; } }>{ __( 'Choose brand kit file', 'liteforge-site-tools' ) }</FormFileUpload>
			<div role="status">
				{ file && <p><strong>{ file.name }</strong></p> }
				{ plan && <Report title={ plan.applied ? __( 'Changed', 'liteforge-site-tools' ) : __( 'This will be set', 'liteforge-site-tools' ) } items={ plan.changes } /> }
				{ plan && <Report title={ __( 'Needs your attention', 'liteforge-site-tools' ) } items={ plan.missing } /> }
			</div>
			{ file && plan && <Button __next40pxDefaultSize variant="primary" isBusy={ busy } disabled={ busy } onClick={ apply }>{ __( 'Import now', 'liteforge-site-tools' ) }</Button> }
		</>
	);
}
