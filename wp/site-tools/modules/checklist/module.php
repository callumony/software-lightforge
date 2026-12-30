<?php
/**
 * Publishing checks module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Checklist;

defined( 'ABSPATH' ) || exit;

// The log must still expire, and be found by privacy requests, while the module is switched off.
Privacy::register();

return new Checklist();
