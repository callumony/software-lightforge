<?php
/**
 * Private provider registry.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use WordPress\AiClient\Providers\Http\Contracts\WithHttpTransporterInterface;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\ProviderRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the prompt builder of WordPress use a model with this module's connection.
 *
 * The shared registry is left alone: providers added there would appear on the Connectors screen with a second place
 * for the same key, and other plugins could spend the owner's credit without the limits of this module.
 */
final class Registry extends ProviderRegistry {

	/**
	 * Constructor.
	 *
	 * @param Transport $transport Connection.
	 */
	public function __construct( private Transport $transport ) {}

	/**
	 * Gives a model its connection. The model already knows its key.
	 *
	 * @param ModelInterface $modelInstance Model. The name is set by WordPress.
	 * @return void
	 */
	public function bindModelDependencies( ModelInterface $modelInstance ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName, WordPress.NamingConventions.ValidVariableName -- Names of the parent class.
		if ( $modelInstance instanceof WithHttpTransporterInterface ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- See above.
			$modelInstance->setHttpTransporter( $this->transport ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- See above.
		}
	}
}
