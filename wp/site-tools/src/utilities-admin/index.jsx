/* @jsxRuntime classic */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Notice, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

const PATH = '/liteforge/v1/utilities/cleanup';

/** Counts unused data, and deletes it in small steps. */
function Cleanup() {
	const [ kinds, setKinds ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ asked, setAsked ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const stopped = useRef( false );
	useEffect( () => () => { stopped.current = true; }, [] );
	useEffect( () => { apiFetch( { path: PATH } ).then( setKinds, ( e ) => setError( e.message ) ); }, [] );
	const clean = async ( id ) => {
		setAsked( '' );
		setBusy( id );
		stopped.current = false;
		try {
			while ( ! stopped.current ) {
				const { done, left } = await apiFetch( { path: PATH, method: 'POST', data: { kind: id } } );
				setKinds( ( list ) => list.map( ( k ) => ( k.id === id ? { ...k, count: left } : k ) ) );
				if ( ! left ) break;
				if ( ! done ) throw new Error( __( 'Some of it could not be deleted.', 'liteforge-site-tools' ) );
			}
		} catch ( e ) {
			setError( e.message );
		}
		setBusy( '' );
	};
	return (
		<>
			<h3>{ __( 'Database cleanup', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'This cannot be undone and does not go to the trash. Make a backup first.', 'liteforge-site-tools' ) }</p>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			{ ! kinds && ! error && <Spinner /> }
			{ kinds && (
				<table className="widefat striped lfst-cleanup">
					<thead><tr><th scope="col">{ __( 'What', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Found', 'liteforge-site-tools' ) }</th><th scope="col">{ __( 'Action', 'liteforge-site-tools' ) }</th></tr></thead>
					<tbody>{ kinds.map( ( k ) => (
						<tr key={ k.id }>
							<th scope="row">{ k.title }<p>{ k.about }</p></th>
							<td aria-live="polite">{ k.count }</td>
							<td>{ asked === k.id
								? <span className="lfst-cleanup-ask"><Button variant="primary" isDestructive onClick={ () => clean( k.id ) }>{ sprintf( /* translators: %d: number of records. */ __( 'Delete %d for good', 'liteforge-site-tools' ), k.count ) }</Button><Button variant="tertiary" onClick={ () => setAsked( '' ) }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button></span>
								: busy === k.id ? <Button variant="secondary" isBusy onClick={ () => { stopped.current = true; } }>{ __( 'Stop', 'liteforge-site-tools' ) }</Button>
								: <Button variant="secondary" disabled={ !! busy || ! k.count } onClick={ () => setAsked( k.id ) } aria-label={ `${ __( 'Clean', 'liteforge-site-tools' ) }: ${ k.title }` }>{ __( 'Clean', 'liteforge-site-tools' ) }</Button> }</td>
						</tr>
					) ) }</tbody>
				</table>
			) }
		</>
	);
}

function Panel( props ) {
	const { SettingsForm } = window.lfst;
	return <><SettingsForm { ...props } /><Cleanup /></>;
}

window.lfst.registerPanel( 'utilities', Panel );
