import { useState } from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { call } from './api.js';

const { SettingsForm } = window.lfst;
const NAMES = { spf: 'SPF', dkim: 'DKIM', dmarc: 'DMARC' };
const STATES = {
	ok: __( 'Found', 'liteforge-site-tools' ),
	warning: __( 'Needs attention', 'liteforge-site-tools' ),
	problem: __( 'Broken', 'liteforge-site-tools' ),
	missing: __( 'Missing', 'liteforge-site-tools' ),
	unknown: __( 'Not known', 'liteforge-site-tools' ),
};

/** SPF, DKIM and DMARC records of the sender's domain. */
export function Dns( props ) {
	const { settings, saveValues } = props;
	const [ report, setReport ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const read = () => {
		setBusy( true );
		setError( '' );
		call( 'dns' ).then( setReport, ( e ) => setError( e.message ) ).finally( () => setBusy( false ) );
	};
	return (
		<>
			<p>{ __( 'Receivers use three kinds of records at your domain to judge whether a message is really from you. You change them where your domain is managed, not here. Correct records help, but no record and no setting can guarantee that a message reaches the inbox.', 'liteforge-site-tools' ) }</p>
			<Button variant="secondary" isBusy={ busy } disabled={ busy } onClick={ read }>{ __( 'Read the records', 'liteforge-site-tools' ) }</Button>
			<div role="status">
				{ error && <Notice status="error" onRemove={ () => setError( '' ) }>{ error }</Notice> }
				{ report?.note && <Notice status="warning" isDismissible={ false }>{ report.note }</Notice> }
			</div>
			{ report?.readable && (
				<section aria-labelledby="lfst-mail-records">
					<h2 id="lfst-mail-records">{ sprintf( /* translators: %s: domain name. */ __( 'Records of %s', 'liteforge-site-tools' ), report.domain ) }</h2>
					<ul className="lfst-mail-stages">
						{ report.records.map( ( r ) => (
							<li key={ r.id + r.name } data-record={ r.id } data-state={ r.state }>
								<strong>{ NAMES[ r.id ] }: { STATES[ r.state ] }</strong>
								<p><code>{ r.name }</code></p>
								{ r.value.map( ( v ) => <p key={ v }><code>{ v }</code></p> ) }
								{ r.text.map( ( t ) => <p key={ t }>{ t }</p> ) }
							</li>
						) ) }
					</ul>
				</section>
			) }
			<h2>{ __( 'DKIM', 'liteforge-site-tools' ) }</h2>
			<SettingsForm { ...props } only={ [ 'dkim_selector' ] } save={ () => saveValues( { dkim_selector: settings.dkim_selector } ) } />
		</>
	);
}
