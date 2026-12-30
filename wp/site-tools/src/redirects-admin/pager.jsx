/* @jsxRuntime classic */
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

export function Pager( { page, pages, onChange } ) {
	if ( pages < 2 ) return null;
	return (
		<nav className="lfst-redirect-row" aria-label={ __( 'Pages of this list', 'liteforge-site-tools' ) }>
			<Button variant="secondary" disabled={ page <= 1 } onClick={ () => onChange( page - 1 ) }>{ __( 'Previous', 'liteforge-site-tools' ) }</Button>
			<span>{ sprintf( /* translators: 1: current page, 2: number of pages. */ __( 'Page %1$d of %2$d', 'liteforge-site-tools' ), page, pages ) }</span>
			<Button variant="secondary" disabled={ page >= pages } onClick={ () => onChange( page + 1 ) }>{ __( 'Next', 'liteforge-site-tools' ) }</Button>
		</nav>
	);
}
