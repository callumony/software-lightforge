<?php
/**
 * Class loading shared by the plugin and the theme-embedded copy.
 *
 * @package Liteforge\SiteTools
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-autoloader.php';

\Liteforge\SiteTools\Autoloader::register();
