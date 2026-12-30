<?php
/**
 * SEO module entry point.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Seo;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/breadcrumbs.php';

return new Seo();
