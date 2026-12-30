<?php
/**
 * Text model.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiBasedModel;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A failure only carries the name of a reason. It is never printed.

/**
 * Connects a model of any provider to the AI client of WordPress. Never declares tools.
 */
final class Model extends AbstractApiBasedModel implements TextGenerationModelInterface {

	/**
	 * Constructor.
	 *
	 * @param array{id: string, key: string, model: string, base: string, dialect: string} $connection Provider, key and model.
	 */
	public function __construct( private array $connection ) {
		parent::__construct(
			new ModelMetadata( $connection['model'], $connection['model'], array( CapabilityEnum::textGeneration() ), array() ),
			new ProviderMetadata( $connection['id'], Providers::name( $connection['id'] ), ProviderTypeEnum::cloud() )
		);
	}

	/**
	 * Asks the model.
	 *
	 * @param array $prompt Messages.
	 * @return GenerativeAiResult
	 * @throws Failure When there is no usable answer.
	 */
	public function generateTextResult( array $prompt ): GenerativeAiResult { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName -- Name of the interface.
		$text  = '';
		$image = null;
		foreach ( $prompt as $message ) {
			foreach ( $message->getParts() as $part ) {
				$text .= $part->getText() ?? '';
				$image = $part->getFile() ?? $image;
			}
		}
		$config = $this->getConfig();
		$ask    = Dialects::request( $this->connection['dialect'], $this->connection['model'], (string) $config->getSystemInstruction(), $text, $image, (int) $config->getMaxTokens() );
		$answer = $this->getHttpTransporter()->send(
			new Request(
				HttpMethodEnum::POST(),
				$this->connection['base'] . $ask['path'],
				Providers::headers( $this->connection['id'], $this->connection['key'] ) + array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				(string) wp_json_encode( $ask['body'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE )
			)
		);
		$data = $answer->getData();
		if ( ! $data ) {
			throw Failure::because( 'unreadable' );
		}
		$read = Dialects::read( $this->connection['dialect'], $data );
		if ( 'error' === $read['end'] ) {
			throw Failure::because( Reasons::of( 0, $data, (bool) $image ) );
		}
		$ends = array(
			'cut'     => FinishReasonEnum::length(),
			'refused' => FinishReasonEnum::contentFilter(),
		);
		return new GenerativeAiResult(
			'',
			array( new Candidate( new ModelMessage( array( new MessagePart( $read['text'] ) ) ), $ends[ $read['end'] ] ?? FinishReasonEnum::stop() ) ),
			new TokenUsage( $read['input'], $read['output'], $read['input'] + $read['output'] ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}
}
