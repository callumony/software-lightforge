import { Button, ExternalLink, Notice } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/** Facts every connection explains: what it does, what it shares, where to find the value and how it is used here. */
export function Card( { card, action, children } ) {
	const { message, setMessage } = action;
	return (
		<details className="lfst-connection" data-connection={ card.id }>
			<summary>
				<strong>{ card.name }</strong>
				<span className={ `lfst-connection-state is-${ card.state }` }>{ card.status }</span>
			</summary>
			<div className="lfst-connection-body">
				<dl className="lfst-connection-facts">
					<dt>{ __( 'What it does', 'liteforge-site-tools' ) }</dt>
					<dd>{ card.what }</dd>
					{ card.data && <><dt>{ __( 'What it shares', 'liteforge-site-tools' ) }</dt><dd>{ card.data }</dd></> }
					<dt>{ __( 'Where to find it', 'liteforge-site-tools' ) }</dt>
					<dd>{ card.where } { card.url && <ExternalLink href={ card.url }>{ /* translators: %s: platform name. */ sprintf( __( 'Open %s', 'liteforge-site-tools' ), new URL( card.url ).hostname ) }</ExternalLink> }</dd>
					{ card.note && <><dt>{ __( 'Good to know', 'liteforge-site-tools' ) }</dt><dd>{ card.note }</dd></> }
					{ card.usage.length > 0 && <><dt>{ __( 'On this site', 'liteforge-site-tools' ) }</dt><dd><ul>{ card.usage.map( ( u ) => <li key={ u }>{ u }</li> ) }</ul></dd></> }
				</dl>
				{ children }
				{ message && <Notice status={ message.status } onRemove={ () => setMessage( null ) }>{ message.text }</Notice> }
			</div>
		</details>
	);
}

export function Actions( { card, action, hasTrash, onSave, onTest, onDisconnect, canDisconnect } ) {
	const { busy } = action;
	const disconnect = () => {
		const text = hasTrash
			/* translators: %s: platform name. */
			? __( 'Disconnect %s? Its settings go to the trash. A saved key and messages that are still waiting are deleted at once.', 'liteforge-site-tools' )
			/* translators: %s: platform name. */
			: __( 'Disconnect %s? Its settings, a saved key and messages that are still waiting are deleted. You cannot undo this, because the Trash feature is off.', 'liteforge-site-tools' );
		if ( window.confirm( sprintf( text, card.name ) ) ) onDisconnect(); // eslint-disable-line no-alert
	};
	return (
		<div className="lfst-connection-actions">
			{ onSave && <Button variant="primary" onClick={ onSave } isBusy={ busy === 'save' } disabled={ !! busy }>{ __( 'Save', 'liteforge-site-tools' ) }</Button> }
			{ onTest && <Button variant="secondary" onClick={ onTest } isBusy={ busy === 'test' } disabled={ !! busy }>{ __( 'Test', 'liteforge-site-tools' ) }</Button> }
			{ canDisconnect && <Button variant="tertiary" isDestructive onClick={ disconnect } isBusy={ busy === 'disconnect' } disabled={ !! busy }>{ __( 'Disconnect', 'liteforge-site-tools' ) }</Button> }
		</div>
	);
}
