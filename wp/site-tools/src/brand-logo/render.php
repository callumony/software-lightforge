<?php
/**
 * Brand logo block output.
 *
 * @package Liteforge\SiteTools
 */

defined( 'ABSPATH' ) || exit;

echo Liteforge\SiteTools\Brand\Pictures::render( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while building.
