import { useState } from '@wordpress/element';
import { Button, Notice, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { call } from './api.js';

const STAGES = {
	lookup: __( 'Find the server', 'liteforge-site-tools' ),
	connect: __( 'Connect', 'liteforge-site-tools' ),
	encryption: __( 'Encrypt', 'liteforge-site-tools' ),
	signin: __( 'Sign in', 'liteforge-site-tools' ),
};
const STATES = {
	ok: __( 'OK', 'liteforge-site-tools' ),
	warning: __( 'Warning', 'liteforge-site-tools' ),
	failed: __( 'Failed', 'liteforge-site-tools' ),
	skipped: __( 'Not tested', 'liteforge-site-tools' ),
};

/** What the mail server itself said. */
function Reply( { text } ) {
	return text ? <p className="lfst-mail-reply">{ sprintf( /* translators: %s: answer of a mail server, usually in English. */ __( 'Answer: %s', 'liteforge-site-tools' ), text ) }</p> : null;
}

/** Connection test and test message. */
export function Test( { status, reload } ) {
	const [ to, setTo ] = useState( status.email );
	const [ busy, setBusy ] = useState( '' );
	const [ result, setResult ] = useState( null );
	const [ sent, setSent ] = useState( null );
	const [ error, setError ] = useState( null );
	const run = async ( name, action, done ) => {
		setBusy( name );
		setError( null );
		done( null );
		try {
			done( await action() );
			reload();
		} catch ( e ) {
			setError( { name, text: e.message } );
		}
		setBusy( '' );
	};
	const problem = ( name ) => error?.name === name && <Notice status="error" onRemove={ () => setError( null ) }>{ error.text }</Notice>;
	return (
		<>
			<p>{ __( 'Both tests use the saved settings. Save your changes first.', 'liteforge-site-tools' ) }</p>
			<section aria-labelledby="lfst-mail-connection">
				<h2 id="lfst-mail-connection">{ __( 'Connection', 'liteforge-site-tools' ) }</h2>
				<p>{ __( 'Goes through each step of reaching the mail server without sending anything. It works while the server is still turned off here, and can take up to a minute when a server does not answer.', 'liteforge-site-tools' ) }</p>
				<Button variant="secondary" isBusy={ busy === 'test' } disabled={ !! busy } onClick={ () => run( 'test', () => call( 'test', 'POST' ), setResult ) }>{ __( 'Test the connection', 'liteforge-site-tools' ) }</Button>
				<div role="status">
					{ problem( 'test' ) }
					{ result && (
						<ol className="lfst-mail-stages">
							{ result.stages.map( ( s ) => (
								<li key={ s.id } data-stage={ s.id } data-state={ s.state }>
									<strong>{ STAGES[ s.id ] }: { STATES[ s.state ] }</strong>
									<p>{ s.text }</p>
									<Reply text={ s.reply } />
								</li>
							) ) }
						</ol>
					) }
				</div>
			</section>
			<section aria-labelledby="lfst-mail-message">
				<h2 id="lfst-mail-message">{ __( 'Test message', 'liteforge-site-tools' ) }</h2>
				<p>{ __( 'Sends a short message the way this site sends all its email now, including any other mail plugin.', 'liteforge-site-tools' ) }</p>
				<form className="lfst-mail-row" onSubmit={ ( e ) => { e.preventDefault(); run( 'send', () => call( 'send', 'POST', { to } ), setSent ); } }>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="email" required label={ __( 'Send to', 'liteforge-site-tools' ) } value={ to } onChange={ setTo } />
					<Button __next40pxDefaultSize variant="secondary" type="submit" isBusy={ busy === 'send' } disabled={ !! busy }>{ __( 'Send test message', 'liteforge-site-tools' ) }</Button>
				</form>
				<div role="status">
					{ problem( 'send' ) }
					{ sent && <Notice className="lfst-mail-sent" status={ sent.ok ? 'success' : 'error' } onRemove={ () => setSent( null ) }>{ sent.text }<Reply text={ sent.reply } /></Notice> }
				</div>
			</section>
		</>
	);
}
