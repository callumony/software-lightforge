/* @jsxRuntime classic */
import { Button } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const { suggestions } = window.lfstPolicies;

/** Button that copies one suggestion. */
function Copy( { name, text } ) {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard( text, () => setCopied( true ) );
	return <Button variant="secondary" ref={ ref }>{ copied ? __( 'Copied', 'liteforge-site-tools' ) : __( 'Copy', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { name }</span></Button>;
}

/** Text that WordPress and other plugins offer for the privacy policy. */
export function Suggestions() {
	return (
		<>
			<p>{ __( 'WordPress and your plugins offer this text for a privacy policy. It is not added to the drafts. Copy what fits into your page.', 'liteforge-site-tools' ) }</p>
			{ ! suggestions.length && <p>{ __( 'Nothing is offered at the moment.', 'liteforge-site-tools' ) }</p> }
			{ suggestions.map( ( { name, lines }, i ) => (
				<details key={ i }>
					<summary>{ name }</summary>
					{ lines.map( ( line, n ) => <p key={ n }>{ line }</p> ) }
					<Copy name={ name } text={ lines.join( '\n\n' ) } />
				</details>
			) ) }
		</>
	);
}
