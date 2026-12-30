<?php
/**
 * Request and answer formats.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

use WordPress\AiClient\Files\DTO\File;

defined( 'ABSPATH' ) || exit;

/**
 * Writes requests and reads answers in the four formats that are in use. No format is ever asked for tools, and
 * providers that can keep conversations are told not to.
 */
final class Dialects {

	/**
	 * Writes a request.
	 *
	 * @param string    $dialect    Format: anthropic, openai, google or chat.
	 * @param string    $model      Model.
	 * @param string    $system     Instructions.
	 * @param string    $text       Text of the user.
	 * @param File|null $image      Image to send.
	 * @param int       $max_tokens Token limit for the answer.
	 * @return array{path: string, body: array<string, mixed>}
	 */
	public static function request( string $dialect, string $model, string $system, string $text, ?File $image, int $max_tokens ): array {
		$parts = array();
		switch ( $dialect ) {
			case 'anthropic':
				if ( $image ) {
					$parts[] = array(
						'type'   => 'image',
						'source' => array(
							'type'       => 'base64',
							'media_type' => $image->getMimeType(),
							'data'       => $image->getBase64Data(),
						),
					);
				}
				$parts[] = array(
					'type' => 'text',
					'text' => $text,
				);
				$body    = array(
					'model'      => $model,
					'max_tokens' => $max_tokens,
					'system'     => $system,
					'messages'   => array(
						array(
							'role'    => 'user',
							'content' => $parts,
						),
					),
				);
				// These are small tasks. Less thinking is faster, cheaper and leaves room for the answer.
				if ( Models::has_low_effort( 'anthropic', $model ) ) {
					$body['output_config'] = array( 'effort' => 'low' );
				}
				return array(
					'path' => '/messages',
					'body' => $body,
				);
			case 'openai':
				if ( $image ) {
					$parts[] = array(
						'type'      => 'input_image',
						'image_url' => $image->getDataUri(),
					);
				}
				$parts[] = array(
					'type' => 'input_text',
					'text' => $text,
				);
				return array(
					'path' => '/responses',
					'body' => array(
						'model'             => $model,
						'instructions'      => $system,
						'input'             => array(
							array(
								'role'    => 'user',
								'content' => $parts,
							),
						),
						'max_output_tokens' => $max_tokens,
						'store'             => false,
					),
				);
			case 'google':
				$parts[] = array(
					'type' => 'text',
					'text' => $text,
				);
				if ( $image ) {
					$parts[] = array(
						'type'      => 'image',
						'data'      => $image->getBase64Data(),
						'mime_type' => $image->getMimeType(),
					);
				}
				return array(
					'path' => '/interactions',
					'body' => array(
						'model'              => $model,
						'system_instruction' => $system,
						'input'              => $parts,
						'generation_config'  => array( 'max_output_tokens' => $max_tokens ),
						'store'              => false,
					),
				);
			default:
				if ( $image ) {
					$parts = array(
						array(
							'type' => 'text',
							'text' => $text,
						),
						array(
							'type'      => 'image_url',
							'image_url' => array( 'url' => $image->getDataUri() ),
						),
					);
				}
				return array(
					'path' => '/chat/completions',
					'body' => array(
						'model'      => $model,
						'messages'   => array(
							array(
								'role'    => 'system',
								'content' => $system,
							),
							array(
								'role'    => 'user',
								// Some small servers only understand plain text here.
								'content' => $parts ? $parts : $text,
							),
						),
						'max_tokens' => $max_tokens,
						'stream'     => false,
					),
				);
		}
	}

	/**
	 * Reads an answer.
	 *
	 * @param string               $dialect Format.
	 * @param array<string, mixed> $data    Decoded answer.
	 * @return array{text: string, end: string, input: int, output: int} End is done, cut, refused or error.
	 */
	public static function read( string $dialect, array $data ): array {
		$usage = is_array( $data['usage'] ?? null ) ? $data['usage'] : array();
		$count = static fn( string ...$keys ): int => (int) array_sum( array_map( static fn( string $key ): int => max( 0, is_numeric( $usage[ $key ] ?? null ) ? (int) $usage[ $key ] : 0 ), $keys ) );
		switch ( $dialect ) {
			case 'anthropic':
				$ends = array(
					'max_tokens'                    => 'cut',
					'model_context_window_exceeded' => 'cut',
					'refusal'                       => 'refused',
				);
				return array(
					'text'   => self::join( $data['content'] ?? null, 'text' ),
					'end'    => $ends[ self::word( $data['stop_reason'] ?? '' ) ] ?? 'done',
					'input'  => $count( 'input_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens' ),
					'output' => $count( 'output_tokens' ),
				);
			case 'openai':
				$text = '';
				$end  = 'done';
				foreach ( self::rows( $data['output'] ?? null ) as $item ) {
					if ( 'message' === ( $item['type'] ?? '' ) ) {
						$text .= self::join( $item['content'] ?? null, 'output_text' );
						$end   = in_array( 'refusal', array_column( self::rows( $item['content'] ?? null ), 'type' ), true ) ? 'refused' : $end;
					}
				}
				if ( 'incomplete' === ( $data['status'] ?? '' ) ) {
					$end = 'content_filter' === ( $data['incomplete_details']['reason'] ?? '' ) ? 'refused' : 'cut';
				}
				return array(
					'text'   => $text,
					'end'    => in_array( $data['status'] ?? '', array( 'failed', 'cancelled' ), true ) ? 'error' : $end,
					'input'  => $count( 'input_tokens' ),
					'output' => $count( 'output_tokens' ),
				);
			case 'google':
				$text = '';
				foreach ( self::rows( $data['steps'] ?? null ) as $step ) {
					$text .= 'model_output' === ( $step['type'] ?? '' ) ? self::join( $step['content'] ?? null, 'text' ) : '';
				}
				$ends = array(
					'incomplete'            => 'cut',
					'requires_continuation' => 'cut',
					'failed'                => 'error',
					'cancelled'             => 'error',
				);
				return array(
					'text'   => $text,
					'end'    => $ends[ self::word( $data['status'] ?? '' ) ] ?? 'done',
					'input'  => $count( 'total_input_tokens' ),
					'output' => $count( 'total_output_tokens', 'total_thought_tokens' ),
				);
			default:
				$choice  = self::rows( $data['choices'] ?? null )[0] ?? array();
				$message = is_array( $choice['message'] ?? null ) ? $choice['message'] : array();
				$content = $message['content'] ?? '';
				$ends    = array(
					'length'         => 'cut',
					'model_length'   => 'cut',
					'content_filter' => 'refused',
					'error'          => 'error',
				);
				$end     = $ends[ self::word( $choice['finish_reason'] ?? '' ) ] ?? 'done';
				return array(
					'text'   => is_string( $content ) ? $content : self::join( $content, 'text' ),
					'end'    => ! empty( $data['error'] ) ? 'error' : ( ! empty( $message['refusal'] ) ? 'refused' : $end ),
					'input'  => $count( 'prompt_tokens' ),
					'output' => $count( 'completion_tokens' ),
				);
		}
	}

	/**
	 * Joins the text of the parts of one type. Notes a model made while thinking have other types.
	 *
	 * @param mixed  $parts Parts.
	 * @param string $type  Type.
	 * @return string
	 */
	private static function join( $parts, string $type ): string {
		$text = '';
		foreach ( self::rows( $parts ) as $part ) {
			if ( ( $part['type'] ?? '' ) === $type && is_string( $part['text'] ?? null ) ) {
				$text .= $part['text'];
			}
		}
		return $text;
	}

	/**
	 * Keeps the arrays of a list.
	 *
	 * @param mixed $rows Value from an answer.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( $rows ): array {
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	/**
	 * Makes a value safe to use as an array key.
	 *
	 * @param mixed $value Value from an answer.
	 * @return string
	 */
	private static function word( $value ): string {
		return is_string( $value ) ? $value : '';
	}
}
