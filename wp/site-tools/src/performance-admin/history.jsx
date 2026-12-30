import { useState } from '@wordpress/element';
import { Button, Notice, SelectControl } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ms, send, shift, when } from './api.js';
import { Comparison } from './figures.jsx';

const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

/** Earlier checks of a page and a comparison of two of them. */
export function History( { module, history, setHistory } ) {
	const [ chosen, setChosen ] = useState( '' );
	const [ pair, setPair ] = useState( {} );
	const [ error, setError ] = useState( '' );
	if ( ! history.length ) return <p>{ __( 'There are no checks yet. Each page check is added here by itself.', 'liteforge-site-tools' ) }</p>;
	const groups = {};
	history.forEach( ( c ) => { ( groups[ `${ c.device } ${ c.path }` ] ||= [] ).push( c ); } );
	const group = groups[ chosen ] ? chosen : Object.keys( groups )[ 0 ];
	const list = groups[ group ];
	const after = list.find( ( c ) => c.id === pair.after ) || list[ 0 ];
	const before = list.find( ( c ) => c.id === pair.before ) || list[ 1 ] || list[ 0 ];
	const names = module.schema.properties;
	const active = ( c ) => [ ...c.fixes.map( ( f ) => names[ f ]?.title || f ), ...( c.preload ? [ sprintf( /* translators: %d: number of files. */ _n( '%d file loaded early', '%d files loaded early', c.preload, 'liteforge-site-tools' ), c.preload ) ] : [] ) ].join( ', ' ) || __( 'None', 'liteforge-site-tools' );
	const options = list.map( ( c ) => ( { value: c.id, label: when( c.time ) } ) );
	const remove = ( id ) => send( '/checks/delete', { id } ).then( setHistory, ( e ) => setError( e.message ) );
	return (
		<>
			<p>{ __( 'The last 20 checks of each page and size are kept, and 200 in all. Older ones are removed.', 'liteforge-site-tools' ) }</p>
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			<SelectControl { ...field } label={ __( 'Page', 'liteforge-site-tools' ) } value={ group } options={ Object.entries( groups ).map( ( [ value, checks ] ) => ( { value, label: `${ checks[ 0 ].title || checks[ 0 ].path }, ${ checks[ 0 ].path || '/' } (${ checks[ 0 ].device === 'phone' ? __( 'phone size', 'liteforge-site-tools' ) : __( 'large screen', 'liteforge-site-tools' ) }, ${ checks.length })` } ) ) } onChange={ setChosen } />
			<div className="lfst-speed-scroll">
				<table className="widefat striped">
					<thead><tr>
						<th scope="col">{ __( 'Checked', 'liteforge-site-tools' ) }</th>
						<th scope="col">LCP</th>
						<th scope="col">CLS</th>
						<th scope="col">{ __( 'Loaded', 'liteforge-site-tools' ) }</th>
						<th scope="col">{ __( 'Fixes that were on', 'liteforge-site-tools' ) }</th>
						<td />
					</tr></thead>
					<tbody>{ list.map( ( c ) => <tr key={ c.id }>
						<th scope="row">{ when( c.time ) }</th>
						<td>{ ms( c.figures.lcp ) }</td>
						<td>{ shift( c.figures.cls ) }</td>
						<td>{ ms( c.figures.load ) }</td>
						<td>{ active( c ) }</td>
						<td><Button variant="link" isDestructive aria-label={ sprintf( /* translators: %s: date and time. */ __( 'Delete the check of %s', 'liteforge-site-tools' ), when( c.time ) ) } onClick={ () => remove( c.id ) }>{ __( 'Delete', 'liteforge-site-tools' ) }</Button></td>
					</tr> ) }</tbody>
				</table>
			</div>
			{ list.length < 2 ? <p>{ __( 'Check this page again to compare.', 'liteforge-site-tools' ) }</p> : <>
				<h3>{ __( 'Before and after', 'liteforge-site-tools' ) }</h3>
				<div className="lfst-speed-form">
					<SelectControl { ...field } label={ __( 'Before', 'liteforge-site-tools' ) } value={ before.id } options={ options } onChange={ ( id ) => setPair( { ...pair, before: id } ) } />
					<SelectControl { ...field } label={ __( 'After', 'liteforge-site-tools' ) } value={ after.id } options={ options } onChange={ ( id ) => setPair( { ...pair, after: id } ) } />
				</div>
				<p>{ __( 'Times differ from run to run, even when nothing has changed. Trust a difference only if it stays when you check again.', 'liteforge-site-tools' ) }{ before.runs !== after.runs && ` ${ __( 'One of these checks loaded the page once and the other three times, so their times cannot be compared well.', 'liteforge-site-tools' ) }` }</p>
				<Comparison before={ before.figures } after={ after.figures } />
			</> }
		</>
	);
}
