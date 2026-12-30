<?php
/**
 * Prints the sample block on the site.
 *
 * Every value comes from the page, so each is escaped for the place where it is printed.
 *
 * @package Liteforge\SiteTools
 *
 * @var array<string, mixed> $attributes Values from the editor.
 * @var string               $content    Inner blocks. This block has none.
 * @var WP_Block             $block      The block.
 */

defined( 'ABSPATH' ) || exit;

// The date is compared in the time zone of the site.
if ( '' !== $attributes['lastDay'] && wp_date( 'Y-m-d' ) > $attributes['lastDay'] ) {
	return;
}
?>
<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by WordPress. ?>>
	<?php
	if ( $attributes['imageId'] ) {
		echo wp_get_attachment_image( (int) $attributes['imageId'], 'large' );
	}
	if ( '' !== $attributes['heading'] ) {
		echo '<h2>' . esc_html( wp_strip_all_tags( $attributes['heading'] ) ) . '</h2>';
	}
	if ( '' !== $attributes['text'] ) {
		echo '<p>' . wp_kses(
			$attributes['text'],
			array(
				'strong' => array(),
				'em'     => array(),
				'br'     => array(),
			)
		) . '</p>';
	}
	if ( '' !== $attributes['url'] && '' !== $attributes['linkText'] ) {
		echo '<p><a href="' . esc_url( $attributes['url'] ) . '">' . esc_html( wp_strip_all_tags( $attributes['linkText'] ) ) . '</a></p>';
	}
	if ( $attributes['canClose'] ) {
		// The button works only with JavaScript, so view.js shows it.
		echo '<button type="button" hidden>' . esc_html__( 'Close', 'liteforge-site-tools' ) . '</button>';
	}
	?>
</div>
