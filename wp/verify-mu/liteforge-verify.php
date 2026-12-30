<?php
/**
 * Plugin Name: Liteforge Verification Helpers
 * Description: Installed only in disposable local test sites. Never shipped in an export.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'LITEFORGE_VERIFY' ) || ! LITEFORGE_VERIFY ) {
	return;
}

// Local mail sink: record the message and report success without contacting a server.
add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) {
		$line = wp_json_encode(
			array(
				'time'    => gmdate( 'c' ),
				'to'      => $atts['to'],
				'subject' => $atts['subject'],
				'message' => $atts['message'],
				'headers' => $atts['headers'],
			)
		);
		// A virus scanner or a test that reads the file can lock it for a moment.
		for ( $try = 0; $try < 40; $try++ ) {
			if ( false !== @file_put_contents( LITEFORGE_MAIL_SINK, $line . "\n", FILE_APPEND | LOCK_EX ) ) {
				return true;
			}
			usleep( 50000 );
		}
		return false;
	},
	10,
	2
);

// Update checks cannot succeed offline and would only add noise to the debug log.
foreach ( array( 'core', 'plugins', 'themes' ) as $lf_kind ) {
	add_filter(
		"pre_site_transient_update_{$lf_kind}",
		static function ( $value ) {
			return false === $value ? (object) array(
				'last_checked'    => time(),
				'checked'         => array(),
				'response'        => array(),
				'no_update'       => array(),
				'translations'    => array(),
				'updates'         => array(),
				'version_checked' => wp_get_wp_version(),
			) : $value;
		}
	);
}

// The test site is offline. Answer the plugin directory lookup with the pinned Kadence ZIP, so the real installer still runs.
add_filter(
	'plugins_api',
	static function ( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || 'kadence-blocks' !== ( $args->slug ?? '' ) || ! defined( 'LITEFORGE_KADENCE_ZIP' ) ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Kadence Blocks',
			'slug'          => 'kadence-blocks',
			'download_link' => LITEFORGE_KADENCE_ZIP,
		);
	},
	10,
	3
);

// Mark rendered blocks with their source node so geometry can be compared element by element.
add_filter(
	'render_block',
	static function ( $html, $block ) {
		$node = $block['attrs']['metadata']['lfNode'] ?? null;
		if ( ! is_string( $node ) || '' === trim( $html ) || isset( $_GET['lf_plain'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return $html;
		}
		$p = new WP_HTML_Tag_Processor( $html );
		while ( $p->next_tag() ) {
			if ( ! in_array( $p->get_tag(), array( 'STYLE', 'SCRIPT', 'LINK' ), true ) ) {
				$p->set_attribute( 'data-lf-node', $node );
				break;
			}
		}
		return $p->get_updated_html();
	},
	99,
	2
);
