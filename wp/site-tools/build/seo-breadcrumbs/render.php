<?php
/**
 * Breadcrumbs block output.
 *
 * @package Liteforge\SiteTools
 */

defined( 'ABSPATH' ) || exit;

echo Liteforge\SiteTools\Seo\render_breadcrumbs( $attributes, $block ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while building.
