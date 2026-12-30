<?php
/**
 * Forms module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Forms;

defined( 'ABSPATH' ) || exit;

// Stored messages must still expire, and be found by privacy requests, while the module is switched off.
Privacy::register();

return new Forms_Module();
