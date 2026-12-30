/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useCopyToClipboard } from '@wordpress/compose';
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

/** Copies a text, and says so. */
function Copy( { text } ) {
	const [ done, setDone ] = useState( false );
	const ref = useCopyToClipboard( text, () => setDone( true ) );
	return <Button ref={ ref } variant="secondary" size="compact">{ done ? __( 'Copied', 'liteforge-site-tools' ) : __( 'Copy', 'liteforge-site-tools' ) }</Button>;
}

/** Lists the shortcodes made here and the ones other code provides. */
function Panel() {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const load = () => apiFetch( { path: '/liteforge/v1/shortcodes' } ).then( setData, ( e ) => setError( e.message ) );
	useEffect( () => { load(); }, [] );
	const remove = ( id ) => apiFetch( { path: `/wp/v2/lfst_shortcode/${ id }`, method: 'DELETE' } ).then( load, ( e ) => setError( e.message ) );
	if ( error ) return <Notice status="error" isDismissible={ false }>{ error }</Notice>;
	if ( ! data ) return <Spinner />;
	return (
		<>
			<Button variant="primary" href={ data.create }>{ __( 'Add shortcode', 'liteforge-site-tools' ) }</Button>
			{ data.own.length > 0 ? (
				<table className="widefat striped lfst-shortcodes">
					<thead><tr><th scope="col">{ __( 'Name', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Shortcode', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Pages using it', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Actions', 'liteforge-site-tools' ) }</th></tr></thead>
					<tbody>{ data.own.map( ( s ) => (
						<tr key={ s.id }>
							<th scope="row"><a href={ s.edit }>{ s.title || __( '(no title)', 'liteforge-site-tools' ) }</a></th>
							<td>{ s.code ? <code>{ s.code }</code> : __( 'Not published yet', 'liteforge-site-tools' ) }{ s.taken && <p className="lfst-shortcodes-taken">{ __( 'Something else on this site uses this name, so this one does not work. Change its address (slug).', 'liteforge-site-tools' ) }</p> }</td>
							<td>{ s.used }</td>
							<td className="lfst-shortcodes-do">
								{ s.code && <Copy text={ s.code } /> }
								<Button variant="link" isDestructive onClick={ () => remove( s.id ) } aria-label={ sprintf( /* translators: %s: name. */ __( 'Move %s to the trash', 'liteforge-site-tools' ), s.title ) }>{ __( 'Trash', 'liteforge-site-tools' ) }</Button>
							</td>
						</tr>
					) ) }</tbody>
				</table>
			) : <p>{ __( 'No shortcodes yet. Add one, build it like a page, then place its code anywhere.', 'liteforge-site-tools' ) }</p> }
			<h3>{ __( 'Also available on this site', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'These come from WordPress, this theme and your plugins.', 'liteforge-site-tools' ) }</p>
			<ul className="lfst-shortcodes-others">{ data.others.map( ( name ) => <li key={ name }><code>{ `[${ name }]` }</code></li> ) }</ul>
		</>
	);
}

window.lfst.registerPanel( 'shortcodes', Panel );
