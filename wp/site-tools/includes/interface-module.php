<?php
/**
 * Module contract.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools;

defined( 'ABSPATH' ) || exit;

/**
 * A self-contained feature that can be switched on or off.
 */
interface Module {

	/**
	 * Unique lowercase identifier, also used for the settings option and the REST route.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Translated name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string;

	/**
	 * Translated one-sentence description.
	 *
	 * @return string
	 */
	public function description(): string;

	/**
	 * JSON schema (type object) describing every setting, including defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array;

	/**
	 * Adds the module's hooks. Called only while the module is enabled.
	 *
	 * @return void
	 */
	public function register(): void;
}
