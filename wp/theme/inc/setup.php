<?php
/**
 * Loads the guided setup.
 *
 * @package LfThemeNs
 */

namespace LfThemeNs;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-manifest.php';
require_once __DIR__ . '/class-plugins.php';
require_once __DIR__ . '/class-importer.php';
require_once __DIR__ . '/class-setup-screen.php';

Setup_Screen::register();
