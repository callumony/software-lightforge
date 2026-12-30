import { useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { bytes, count } from './api.js';
import { Finding } from './check.jsx';
import { serverFindings } from './findings.js';

const SERVERS = { apache: 'Apache / LiteSpeed', nginx: 'nginx', caddy: 'Caddy', iis: 'IIS' };

/** Rules that let browsers keep files, with a button to copy them. */
function Rules( { server } ) {
	const [ copied, setCopied ] = useState( '' );
	const copy = () => navigator.clipboard.writeText( server.rules ).then( () => setCopied( __( 'Copied.', 'liteforge-site-tools' ) ), () => setCopied( __( 'Select the text and copy it yourself.', 'liteforge-site-tools' ) ) );
	return (
		<>
			<h3>{ __( 'Browser caching rules', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'These rules let browsers keep pictures, style sheets and scripts for a month and fonts for a year. Pages are not affected. If you replace a file without changing its name, visitors who came before can see the old one for up to a month.', 'liteforge-site-tools' ) }</p>
			<p>{ server.kind === 'apache'
				? __( 'This screen does not change server files. Make a copy of the .htaccess file in the main folder of your site, then add the rules at the top of the file. If the site shows an error afterwards, put the copy back.', 'liteforge-site-tools' )
				: __( 'This screen does not change server files. Give the rules to your host or to the person who looks after the server.', 'liteforge-site-tools' ) }</p>
			<h4>{ SERVERS[ server.kind ]
				/* translators: %s: name of a web server. */
				? sprintf( __( 'Rules for %s', 'liteforge-site-tools' ), SERVERS[ server.kind ] )
				: __( 'Rules for nginx. Your server could not be recognised, so ask your host for the right form.', 'liteforge-site-tools' ) }</h4>
			<pre tabIndex="0">{ server.rules }</pre>
			{ navigator.clipboard && <Button variant="secondary" onClick={ copy }>{ __( 'Copy', 'liteforge-site-tools' ) }</Button> } <span role="status">{ copied }</span>
		</>
	);
}

/** Facts about the server that are the same for every page. */
export function Server( { server } ) {
	const findings = serverFindings( server );
	const { objectCache: memory, opcache, autoload } = server;
	const state = { on: __( 'On', 'liteforge-site-tools' ), off: __( 'Off', 'liteforge-site-tools' ), unknown: __( 'Your host does not allow this to be read', 'liteforge-site-tools' ) };
	const rows = [
		[ 'PHP', server.php.version, sprintf( /* translators: %s: amount of memory. */ __( 'Memory limit: %s', 'liteforge-site-tools' ), server.php.memory ) ],
		[ __( 'Database', 'liteforge-site-tools' ), `${ server.database.name } ${ server.database.version }`, '' ],
		[ __( 'Compiled PHP code (OPcache)', 'liteforge-site-tools' ), opcache.full ? __( 'On, but full', 'liteforge-site-tools' ) : state[ opcache.state ], __( 'Keeps translated code in memory. It should be on.', 'liteforge-site-tools' ) ],
		[ __( 'Object cache', 'liteforge-site-tools' ), memory.on ? state.on : state.off, memory.on || ! memory.possible.length ? __( 'Keeps results of database queries in memory. It helps on sites with many queries per page.', 'liteforge-site-tools' ) : sprintf( /* translators: %s: names of programs. */ __( 'Your server seems to offer %s. Ask your host how to use it with WordPress.', 'liteforge-site-tools' ), memory.possible.join( ', ' ) ) ],
		[ __( 'Page cache in WordPress', 'liteforge-site-tools' ), server.pageCache ? state.on : __( 'None found', 'liteforge-site-tools' ), __( 'Your host may have one of its own. A page check looks for signs of it.', 'liteforge-site-tools' ) ],
		[ __( 'Active plugins', 'liteforge-site-tools' ), count( server.plugins ), '' ],
		[ __( 'Settings read for every page', 'liteforge-site-tools' ), bytes( autoload.bytes ), sprintf( /* translators: %s: number of entries. */ __( '%s entries', 'liteforge-site-tools' ), count( autoload.count ) ) ],
	];
	return (
		<>
			{ findings.length > 0 && <ul className="lfst-speed-list">{ findings.map( ( f ) => <Finding key={ f.id } item={ f } /> ) }</ul> }
			<table className="widefat striped lfst-speed-table"><tbody>{ rows.map( ( [ name, value, note ] ) => <tr key={ name }><th scope="row">{ name }</th><td>{ value }</td><td>{ note }</td></tr> ) }</tbody></table>
			<details className="lfst-speed-largest">
				<summary>{ __( 'Largest settings read for every page', 'liteforge-site-tools' ) }</summary>
				<table className="widefat striped"><tbody>{ autoload.largest.map( ( o ) => <tr key={ o.name }><td><code>{ o.name }</code></td><td>{ bytes( o.bytes ) }</td></tr> ) }</tbody></table>
			</details>
			<Rules server={ server } />
		</>
	);
}
