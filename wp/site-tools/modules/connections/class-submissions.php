<?php
/**
 * Form messages for connected services.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Connections;

use Liteforge\SiteTools\Forms\Definition;
use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Picks the answers the owner mapped from delivered form messages and hands them to the queue.
 */
final class Submissions {

	/**
	 * Consent value that means every message is sent, because the form itself is the request.
	 */
	public const EVERYONE = '*';

	/**
	 * Clean answers of forms being processed in this request, by form.
	 *
	 * @var array<string, array<string, string|string[]>>
	 */
	private static array $values = array();

	/**
	 * Remembers the answers. This filter is the only place where the Forms feature gives them by field name.
	 *
	 * @param true|\WP_Error                 $ok      Whether the message is accepted.
	 * @param array<string, string|string[]> $values  Clean answers.
	 * @param string                         $form_id Form identifier.
	 * @return true|\WP_Error Unchanged.
	 */
	public static function remember( $ok, $values = array(), $form_id = '' ) {
		if ( true === $ok && is_array( $values ) ) {
			self::$values[ (string) $form_id ] = $values;
		}
		return $ok;
	}

	/**
	 * Queues a delivered message for every service it is mapped to. A problem here never reaches the visitor.
	 *
	 * @param string $form_id Form identifier.
	 * @return void
	 */
	public static function submitted( string $form_id ): void {
		$values = self::$values[ $form_id ] ?? null;
		unset( self::$values[ $form_id ] );
		if ( null === $values ) {
			return;
		}
		foreach ( Connections::settings()['forms'] as $mapping ) {
			if ( $mapping['form'] !== $form_id || 'none' === credential_status( $mapping['service'] )['state'] ) {
				continue;
			}
			try {
				$payload = self::payload( $mapping, $values );
				if ( $payload ) {
					Queue::add( $mapping['service'], $payload );
				}
			} catch ( \Throwable $error ) {
				Queue::log( $mapping['service'], 'internal' );
			}
		}
	}

	/**
	 * Builds the message for one service.
	 *
	 * @param array<string, mixed>           $mapping Keys: service, form, consent, fields.
	 * @param array<string, string|string[]> $values  Clean answers.
	 * @return array<string, mixed>|null Null when the person did not agree or gave no email address.
	 */
	private static function payload( array $mapping, array $values ): ?array {
		if ( self::EVERYONE !== $mapping['consent'] && in_array( $values[ $mapping['consent'] ] ?? '', array( '', array() ), true ) ) {
			return null;
		}
		$is_hubspot = 'hubspot' === $mapping['service'];
		$fields     = array();
		$email      = '';
		foreach ( $mapping['fields'] as $field ) {
			$value = $values[ $field['field'] ] ?? '';
			// HubSpot separates the choices of one answer with semicolons.
			$value = is_array( $value ) ? implode( $is_hubspot ? ';' : ', ', $value ) : (string) $value;
			if ( 'email' === $field['target'] && 'webhook' !== $mapping['service'] ) {
				$email = $value;
			} else {
				$fields[ $field['target'] ] = $value;
			}
		}
		if ( 'webhook' !== $mapping['service'] && ! is_email( $email ) ) {
			return null;
		}
		return array(
			'id'     => wp_generate_uuid4(),
			'time'   => time(),
			'form'   => $mapping['form'],
			'email'  => $email,
			'fields' => $fields,
		);
	}

	/**
	 * Forms on this site with their fields.
	 *
	 * @return array<int, array{id: string, title: string, fields: array<int, array{name: string, label: string, type: string}>}>
	 */
	public static function forms(): array {
		if ( ! Plugin::is_enabled( 'forms' ) ) {
			return array();
		}
		global $wpdb;
		$forms = array();
		$posts = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish','private','draft','future','pending') AND post_type <> 'revision' AND post_content LIKE %s ORDER BY post_status = 'publish' DESC, ID LIMIT 200", '%' . $wpdb->esc_like( '<!-- wp:liteforge/form ' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $posts as $id ) {
			$post = get_post( (int) $id );
			self::collect( $post->post_content, $forms, array( array( (int) $id, '' ) ), '' === $post->post_title ? $post->post_name : $post->post_title );
		}
		// A form in a template part or pattern is found through a template that uses it.
		$templates = get_block_templates();
		$sources   = array_map( static fn( $template ) => array( 0, $template->id ), $templates );
		foreach ( $templates as $template ) {
			self::collect( (string) $template->content, $forms, array( array( 0, $template->id ) ), (string) $template->title );
		}
		foreach ( get_block_templates( array(), 'wp_template_part' ) as $part ) {
			self::collect( (string) $part->content, $forms, $sources, (string) $part->title );
		}
		foreach ( \WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			self::collect( (string) $pattern['content'], $forms, $sources, (string) $pattern['title'] );
		}
		return array_values( $forms );
	}

	/**
	 * Adds the forms found in saved content.
	 *
	 * @param string                               $content Block markup.
	 * @param array<string, array<string, mixed>>  $forms   Forms by identifier.
	 * @param array<int, array{0: int, 1: string}> $sources Posts and templates to read the definition from.
	 * @param string                               $title   Title of the content.
	 * @return void
	 */
	private static function collect( string $content, array &$forms, array $sources, string $title ): void {
		if ( ! preg_match( '/<!-- wp:liteforge\/form[ \/]/', $content ) ) {
			return;
		}
		$blocks = parse_blocks( $content );
		while ( $blocks ) {
			$block = array_shift( $blocks );
			if ( 'liteforge/form' !== $block['blockName'] ) {
				array_push( $blocks, ...$block['innerBlocks'] );
				continue;
			}
			$id   = Definition::form_id( $block['attrs'] );
			$form = null;
			foreach ( isset( $forms[ $id ] ) ? array() : $sources as $source ) {
				$form = $form ?? Definition::locate( $id, $source[0], $source[1], true, 0 );
			}
			if ( ! $form ) {
				continue;
			}
			$fields       = array_filter( $form->fields, static fn( array $field ) => 'file' !== $field['fieldType'] );
			$forms[ $id ] = array(
				'id'     => $id,
				'title'  => html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ),
				'fields' => array_values(
					array_map(
						static fn( array $field ) => array(
							'name'  => $field['name'],
							'label' => Definition::label( $field ),
							'type'  => $field['fieldType'],
						),
						$fields
					)
				),
			);
		}
	}
}
