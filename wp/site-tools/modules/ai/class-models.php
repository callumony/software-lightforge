<?php
/**
 * Lists of models.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;

defined( 'ABSPATH' ) || exit;

/**
 * Asks providers which models the owner's account can use, and remembers the answer. No name is built in.
 */
final class Models {

	private const OPTION = 'lfst_ai_models';

	/** Models a provider lists without saying what they are for. OpenAI only sends their names. */
	private const NOT_FOR_TEXT = '/embedding|whisper|tts|audio|realtime|transcribe|image|dall-e|sora|moderation|speech|(^|[\/-])live(-|$)/i';

	/**
	 * Models found last time.
	 *
	 * @param string $id Provider.
	 * @return array<int, array{id: string, name: string, image: bool|null, low: bool}> Image is null when the provider
	 *                                                                                    does not say whether the model
	 *                                                                                    can read images.
	 */
	public static function known( string $id ): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) && is_array( $all[ $id ] ?? null ) ? $all[ $id ] : array();
	}

	/**
	 * Forgets the models of a provider.
	 *
	 * @param string $id Provider.
	 * @return void
	 */
	public static function forget( string $id ): void {
		$all = get_option( self::OPTION, array() );
		if ( is_array( $all ) && isset( $all[ $id ] ) ) {
			unset( $all[ $id ] );
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Whether a model can be told to think less.
	 *
	 * @param string $id    Provider.
	 * @param string $model Model.
	 * @return bool
	 */
	public static function has_low_effort( string $id, string $model ): bool {
		return in_array( $model, array_column( array_filter( self::known( $id ), static fn( array $known ): bool => $known['low'] ), 'id' ), true );
	}

	/**
	 * Asks a provider for its models. This also shows whether the key works.
	 *
	 * @param string $id  Provider.
	 * @param string $key Key.
	 * @return true|\WP_Error
	 */
	public static function load( string $id, string $key ) {
		$provider = Providers::all()[ $id ];
		$name     = Providers::name( $id );
		if ( '' === $provider['base'] ) {
			return Reasons::error( 'setup' );
		}
		if ( ! Client::prepare() ) {
			return Reasons::error( 'prevented' );
		}
		$query = array(
			'anthropic' => '?limit=1000',
			'google'    => '?pageSize=1000',
		)[ $id ] ?? '';
		try {
			$answer = ( new Transport( 'custom' === $id ) )->send( new Request( HttpMethodEnum::GET(), $provider['base'] . '/models' . $query, Providers::headers( $id, $key ) + array( 'Accept' => 'application/json' ) ) );
		} catch ( Failure $failure ) {
			list( $reason, $wait ) = Failure::read( $failure->getMessage() );
			return Reasons::error( $reason, $name, $wait );
		}
		$data   = $answer->getData() ?? array();
		$models = array();
		foreach ( Dialects::rows( $data['data'] ?? $data['models'] ?? null ) as $row ) {
			$model = self::describe( $id, $row );
			if ( $model ) {
				$models[ $model['id'] ] = $model;
			}
		}
		if ( ! $models ) {
			return Reasons::error( 'unreadable', $name );
		}
		$all        = get_option( self::OPTION, array() );
		$all        = is_array( $all ) ? $all : array();
		$all[ $id ] = array_slice( array_values( $models ), 0, 2000 );
		update_option( self::OPTION, $all, false );
		return true;
	}

	/**
	 * Reads one entry of a list.
	 *
	 * @param string               $id  Provider.
	 * @param array<string, mixed> $row Entry.
	 * @return array{id: string, name: string, image: bool|null, low: bool}|null Null when the model does not write text.
	 */
	private static function describe( string $id, array $row ): ?array {
		$model = 'google' === $id ? preg_replace( '#^models/#', '', is_string( $row['name'] ?? null ) ? $row['name'] : '' ) : $row['id'] ?? '';
		$model = is_string( $model ) ? $model : '';
		if ( ! self::is_name( $model ) || preg_match( self::NOT_FOR_TEXT, $model ) ) {
			return null;
		}
		$title   = $row['display_name'] ?? $row['displayName'] ?? $row['name'] ?? '';
		$can     = is_array( $row['capabilities'] ?? null ) ? $row['capabilities'] : array();
		$inputs  = $row['architecture']['input_modalities'] ?? null;
		$outputs = $row['architecture']['output_modalities'] ?? null;
		if ( ( 'google' === $id && ! in_array( 'generateContent', (array) ( $row['supportedGenerationMethods'] ?? array() ), true ) )
			|| ( 'mistral' === $id && empty( $can['completion_chat'] ) )
			|| ( is_array( $outputs ) && ! in_array( 'text', $outputs, true ) ) ) {
			return null;
		}
		return array(
			'id'    => $model,
			'name'  => is_string( $title ) && ! str_starts_with( $title, 'models/' ) && '' !== $title ? sanitize_text_field( mb_substr( $title, 0, 150 ) ) : $model,
			'image' => $can['image_input']['supported'] ?? $can['vision'] ?? ( is_array( $inputs ) ? in_array( 'image', $inputs, true ) : null ),
			'low'   => true === ( $can['effort']['low']['supported'] ?? false ),
		);
	}

	/**
	 * Whether text can be the name of a model.
	 *
	 * @param string $model Text.
	 * @return bool
	 */
	public static function is_name( string $model ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9~][A-Za-z0-9._:\/@+~-]{0,199}$/D', $model );
	}
}
