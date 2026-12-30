import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { call, readLog } from './api.js';

const { SettingsForm } = window.lfst;
const RESULTS = {
	sent: __( 'Accepted', 'liteforge-site-tools' ),
	failed: __( 'Not sent', 'liteforge-site-tools' ),
	handed: __( 'Taken over by another plugin', 'liteforge-site-tools' ),
	open: __( 'Being sent', 'liteforge-site-tools' ),
	lost: __( 'Unknown: sending stopped before there was an answer', 'liteforge-site-tools' ),
};

/** Log entries and the settings of the log. */
export function Log( { status, ...props } ) {
	const { settings, saveValues } = props;
	const [ filter, setFilter ] = useState( { result: '', page: 1 } );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const load = useCallback( () => readLog( filter ).then( setData, ( e ) => setError( e.message ) ), [ filter ] );
	useEffect( () => { load(); }, [ load ] );
	const clear = () => {
		// eslint-disable-next-line no-alert
		if ( window.confirm( __( 'Delete the whole log? You cannot undo this.', 'liteforge-site-tools' ) ) ) call( 'log', 'DELETE' ).then( () => setFilter( { ...filter, page: 1 } ), ( e ) => setError( e.message ) );
	};
	return (
		<>
			<SettingsForm { ...props } only={ [ 'log', 'log_days' ] } save={ () => saveValues( { log: settings.log, log_days: settings.log_days } ) } />
			{ settings.log && status.cronOff && <Notice status="info" isDismissible={ false }>{ __( 'WordPress may not start scheduled tasks by itself on this site (DISABLE_WP_CRON). If your host does not start them, old entries disappear from this list at once but are deleted later, while new email is sent.', 'liteforge-site-tools' ) }</Notice> }
			<h2>{ __( 'Sent email', 'liteforge-site-tools' ) }</h2>
			<p>{ __( '“Accepted” means that the mail server took the message. It cannot show whether the message arrived or was read. Messages cannot be sent again from here, because that would mean storing their text, and with it password reset links, orders and private messages. Ask the person to repeat the step instead.', 'liteforge-site-tools' ) }</p>
			{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
			<div className="lfst-mail-row">
				<SelectControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Show', 'liteforge-site-tools' ) } value={ filter.result } options={ [ { value: '', label: __( 'All messages', 'liteforge-site-tools' ) }, { value: 'failed', label: __( 'Not sent', 'liteforge-site-tools' ) }, { value: 'sent', label: __( 'Accepted', 'liteforge-site-tools' ) }, { value: 'handed', label: RESULTS.handed }, { value: 'open', label: __( 'Without a result', 'liteforge-site-tools' ) } ] } onChange={ ( result ) => setFilter( { result, page: 1 } ) } />
				<Button __next40pxDefaultSize variant="secondary" onClick={ load }>{ __( 'Refresh', 'liteforge-site-tools' ) }</Button>
				{ data?.items.length > 0 && <Button __next40pxDefaultSize variant="secondary" isDestructive onClick={ clear }>{ __( 'Delete log', 'liteforge-site-tools' ) }</Button> }
			</div>
			{ data && ! data.items.length && <p>{ filter.result ? __( 'No messages with this result.', 'liteforge-site-tools' ) : __( 'Nothing recorded.', 'liteforge-site-tools' ) }</p> }
			{ data?.items.length > 0 && (
				<div className="lfst-mail-scroll" tabIndex="0" role="region" aria-label={ __( 'Sent email', 'liteforge-site-tools' ) }>
					<table className="widefat striped lfst-mail-log">
						<thead><tr>
							<th scope="col">{ __( 'Time', 'liteforge-site-tools' ) }</th>
							<th scope="col">{ __( 'Recipient', 'liteforge-site-tools' ) }</th>
							<th scope="col">{ __( 'Subject', 'liteforge-site-tools' ) }</th>
							<th scope="col">{ __( 'Sent by', 'liteforge-site-tools' ) }</th>
							<th scope="col">{ __( 'Result', 'liteforge-site-tools' ) }</th>
						</tr></thead>
						<tbody>
							{ data.items.map( ( row ) => (
								<tr key={ row.id }>
									<td>{ row.time }</td>
									<td>{ row.recipient }</td>
									<td>{ row.subject }</td>
									<td>{ row.source }{ row.caller && <code>{ row.caller }</code> }</td>
									<td className={ `is-${ row.result }` }><strong>{ RESULTS[ row.result ] }</strong>{ row.error && <span className="lfst-mail-reason">{ row.error }</span> }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
			{ data?.pages > 1 && (
				<nav className="lfst-mail-actions" aria-label={ __( 'Pages of the log', 'liteforge-site-tools' ) }>
					<Button variant="secondary" disabled={ filter.page <= 1 } onClick={ () => setFilter( { ...filter, page: filter.page - 1 } ) }>{ __( 'Newer', 'liteforge-site-tools' ) }</Button>
					<span>{ sprintf( /* translators: 1: current page, 2: number of pages. */ __( 'Page %1$d of %2$d', 'liteforge-site-tools' ), filter.page, data.pages ) }</span>
					<Button variant="secondary" disabled={ filter.page >= data.pages } onClick={ () => setFilter( { ...filter, page: filter.page + 1 } ) }>{ __( 'Older', 'liteforge-site-tools' ) }</Button>
				</nav>
			) }
		</>
	);
}
