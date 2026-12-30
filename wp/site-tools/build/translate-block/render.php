<?php
/**
 * Translate block.
 *
 * @package Liteforge\SiteTools
 */

defined( 'ABSPATH' ) || exit;

$lfst_translate = Liteforge\SiteTools\Plugin::module( 'translate' );
if ( $lfst_translate instanceof Liteforge\SiteTools\Translate\Translate ) {
	echo $lfst_translate->render( get_block_wrapper_attributes() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render().
}
