<?php
/**
 * Share block output.
 *
 * @package Liteforge\SiteTools
 */

defined( 'ABSPATH' ) || exit;

echo Liteforge\SiteTools\Social\Share::render( $attributes, $block ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while building.
