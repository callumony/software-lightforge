<?php
/**
 * Shapes of optional third-party code that features check for before use. Never loaded by WordPress.
 */

namespace {
	/** WP-CLI entry points used by features. */
	class WP_CLI {
		/** @return mixed */
		public static function get_config( string $key = '' ) {}
		public static function log( string $message ): void {}
	}
	function get_woocommerce_currency(): string {}
}

namespace RankMath {
	/** Rank Math's module check. */
	class Helper {
		public static function is_module_active( string $id ): bool {}
	}
}
