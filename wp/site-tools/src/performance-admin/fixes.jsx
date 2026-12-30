import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { fileName } from './api.js';

const SWITCHES = [ 'lazy_pictures', 'no_emoji', 'no_embed', 'slow_heartbeat' ];
const SCREENS = { '(max-width: 767px)': __( 'phones', 'liteforge-site-tools' ), '(min-width: 768px)': __( 'large screens', 'liteforge-site-tools' ) };

/** Fixes that can be applied and undone with one click. */
export function Fixes( { module, settings, saveValues, saving, pages } ) {
	const props = module.schema.properties;
	const drop = ( entry ) => saveValues( { preload: settings.preload.filter( ( p ) => p !== entry ) } );
	return (
		<>
			<p>{ __( 'All fixes are off until you switch them on, and undoing one puts everything back as it was. Switch on one at a time, look at your site, and check the page again to see whether it helped. Clear your page cache after each change, if you use one.', 'liteforge-site-tools' ) }</p>
			<ul className="lfst-speed-fixes">
				{ SWITCHES.map( ( key ) => (
					<li key={ key } data-on={ settings[ key ] ? '1' : '' }>
						<div>
							<h3>{ props[ key ].title } { settings[ key ] && <span className="lfst-speed-on">{ __( 'On', 'liteforge-site-tools' ) }</span> }</h3>
							<p>{ props[ key ].description }</p>
						</div>
						<Button variant={ settings[ key ] ? 'secondary' : 'primary' } disabled={ saving } aria-label={ `${ settings[ key ] ? __( 'Undo', 'liteforge-site-tools' ) : __( 'Switch on', 'liteforge-site-tools' ) }: ${ props[ key ].title }` } onClick={ () => saveValues( { [ key ]: ! settings[ key ] } ) }>{ settings[ key ] ? __( 'Undo', 'liteforge-site-tools' ) : __( 'Switch on', 'liteforge-site-tools' ) }</Button>
					</li>
				) ) }
			</ul>
			<h3>{ __( 'Files loaded early', 'liteforge-site-tools' ) }</h3>
			<p>{ __( 'A page can load its main font or first picture before everything else. Check a page first: if this would help, the suggestion has a button for it.', 'liteforge-site-tools' ) }</p>
			{ settings.preload.length > 0 && (
				<ul className="lfst-speed-fixes">
					{ settings.preload.map( ( p ) => (
						<li key={ `${ p.page }|${ p.url }|${ p.media }` }>
							<div>
								<strong>{ fileName( p.url ) }</strong>
								<p>{ [ p.kind === 'font' ? __( 'Font', 'liteforge-site-tools' ) : __( 'Picture', 'liteforge-site-tools' ), pages[ p.page ] || p.page, SCREENS[ p.media ] ].filter( Boolean ).join( ', ' ) }</p>
							</div>
							<Button variant="secondary" disabled={ saving } onClick={ () => drop( p ) } aria-label={ sprintf( /* translators: %s: file name. */ __( 'Undo loading %s early', 'liteforge-site-tools' ), fileName( p.url ) ) }>{ __( 'Undo', 'liteforge-site-tools' ) }</Button>
						</li>
					) ) }
				</ul>
			) }
		</>
	);
}
