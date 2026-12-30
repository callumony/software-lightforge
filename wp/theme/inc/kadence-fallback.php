<?php
/**
 * Keeps converted layouts readable while Kadence Blocks is inactive.
 *
 * Content is never changed. Reactivating Kadence Blocks restores full editing.
 *
 * @package LfThemeNs
 */

namespace LfThemeNs;

defined( 'ABSPATH' ) || exit;

add_filter( 'render_block', __NAMESPACE__ . '\\render_row_without_kadence', 10, 2 );
add_action( 'admin_notices', __NAMESPACE__ . '\\kadence_notice' );

/**
 * Whether Kadence Blocks is active.
 *
 * @return bool
 */
function kadence_active(): bool {
	return \WP_Block_Type_Registry::get_instance()->is_registered( 'kadence/rowlayout' );
}

/**
 * Rebuilds the wrapper that Kadence renders for a row, using the row's saved settings.
 *
 * @param string               $html  Rendered inner blocks.
 * @param array<string, mixed> $block Parsed block.
 * @return string Row HTML.
 */
function render_row_without_kadence( string $html, array $block ): string {
	if ( 'kadence/rowlayout' !== ( $block['blockName'] ?? '' ) || kadence_active() ) {
		return $html;
	}
	$a       = $block['attrs'];
	$tag     = in_array( $a['htmlTag'] ?? 'div', array( 'section', 'article', 'aside', 'main', 'header', 'footer' ), true ) ? $a['htmlTag'] : 'div';
	$columns = max( 1, min( 6, (int) ( $a['columns'] ?? 2 ) ) );
	$widths  = array();
	foreach ( array_slice( array( 'first', 'second', 'third', 'fourth', 'fifth', 'sixth' ), 0, $columns ) as $name ) {
		$widths[] = isset( $a[ "{$name}ColumnWidth" ] ) ? (float) $a[ "{$name}ColumnWidth" ] . 'fr' : '1fr';
	}
	$length = static fn( $value, $unit ) => is_numeric( $value ) ? (float) $value . ( in_array( $unit, array( 'px', 'rem', 'em', '%', 'vw' ), true ) ? $unit : 'px' ) : '0';
	$pad    = array_map( static fn( $v ) => $length( $v, $a['paddingUnit'] ?? 'px' ), array_pad( (array) ( $a['padding'] ?? array() ), 4, 0 ) );
	$style  = sprintf(
		'--lf-cols:%s;gap:%s %s;padding:%s;max-width:%s;align-items:%s',
		implode( ' ', $widths ),
		$length( $a['customRowGutter'][0] ?? 32, $a['rowGutterType'] ?? 'px' ),
		$length( $a['customGutter'][0] ?? 32, $a['gutterType'] ?? 'px' ),
		implode( ' ', $pad ),
		empty( $a['maxWidth'] ) ? 'none' : $length( $a['maxWidth'], $a['maxWidthUnit'] ?? 'px' ),
		array( 'middle' => 'center', 'bottom' => 'end' )[ $a['verticalAlignment'] ?? '' ] ?? 'start'
	);
	return sprintf(
		'<%1$s class="kb-row-layout-wrap lf-row-fallback %2$s"%3$s><div class="kt-row-column-wrap" style="%4$s">%5$s</div></%1$s>',
		$tag,
		esc_attr( $a['className'] ?? '' ),
		empty( $a['anchor'] ) ? '' : ' id="' . esc_attr( $a['anchor'] ) . '"',
		esc_attr( $style ),
		$html
	);
}

/**
 * Explains how to restore full editing when Kadence Blocks is missing.
 *
 * @return void
 */
function kadence_notice(): void {
	$manifest = get_template_directory() . '/content/manifest.json';
	if ( kadence_active() || ! current_user_can( 'activate_plugins' ) || ! file_exists( $manifest ) || ! get_option( 'lftheme_setup' ) ) {
		return;
	}
	printf(
		'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
		esc_html__( 'Kadence Blocks is not active. Your pages still display and nothing was deleted, but rows and accordions cannot be edited until you activate it.', 'lf-theme' ),
		esc_url( admin_url( 'plugins.php?s=kadence' ) ),
		esc_html__( 'Go to Plugins', 'lf-theme' )
	);
}
