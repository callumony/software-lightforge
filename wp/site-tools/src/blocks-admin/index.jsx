/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { createInterpolateElement, useEffect, useState } from '@wordpress/element';
import { Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

function Panel( props ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	useEffect( () => { apiFetch( { path: '/liteforge/v1/blocks' } ).then( setData, ( e ) => setError( e.message ) ); }, [ props.saving ] );
	const { SettingsForm } = window.lfst;
	return (
		<>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! data && ! error && <Spinner /> }
			{ data && (
				<>
					<p>{ createInterpolateElement( sprintf( /* translators: 1: folder of the sample, 2: folder for own blocks. */ __( 'Copy the folder <code>%1$s</code> into <code>%2$s</code> and follow its README.', 'liteforge-site-tools' ), data.sample, data.folder ), { code: <code /> } ) }</p>
					{ ! data.child && <p>{ __( 'Installing a new version of the theme replaces its folders. Use a child theme to keep your blocks.', 'liteforge-site-tools' ) }</p> }
					{ data.found.length > 0
						? <table className="widefat striped">
							<thead><tr><th scope="col">{ __( 'Block', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Folder', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'State', 'liteforge-site-tools' ) }</th></tr></thead>
							<tbody>{ data.found.map( ( b ) => <tr key={ b.folder }><th scope="row">{ b.title || b.name || '–' }</th><td><code>{ b.folder }</code></td><td>{ b.problem || __( 'Loaded', 'liteforge-site-tools' ) }</td></tr> ) }</tbody>
						</table>
						: <p>{ __( 'No blocks of your own yet.', 'liteforge-site-tools' ) }</p> }
				</>
			) }
			<SettingsForm { ...props } />
		</>
	);
}

window.lfst.registerPanel( 'blocks', Panel );
