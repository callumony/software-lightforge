<?php
/**
 * Consent settings block. Prints nothing while there is nothing to consent to.
 *
 * @package Liteforge\SiteTools
 *
 * @var array $attributes Block attributes.
 */

defined( 'ABSPATH' ) || exit;

$lfst_consent = Liteforge\SiteTools\Plugin::module( 'consent' );
if ( ! $lfst_consent instanceof Liteforge\SiteTools\Consent\Consent ) {
	return;
}
echo $lfst_consent->button( (string) $attributes['label'], get_block_wrapper_attributes() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in button().
