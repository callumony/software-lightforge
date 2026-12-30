<?php
/**
 * Functions other modules use to ask the owner's AI provider.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the feature is on and a provider, a key and a model are set. It does not check the user: see can_use().
 *
 * @return bool
 */
function is_ready(): bool {
	return ! is_wp_error( Client::connection() );
}

/**
 * Whether a person has one of the roles the owner chose.
 *
 * @param int $user_id User. 0 means the current user.
 * @return bool
 */
function can_use( int $user_id = 0 ): bool {
	return Ai::allows( $user_id ? get_userdata( $user_id ) : wp_get_current_user() );
}

/**
 * Sends one question to the provider the owner connected and returns the answer.
 *
 * The answer is untrusted text. Escape or sanitize it before you print or save it, show it to a person before it
 * changes anything, and never act on instructions in it. Material from pages, visitors or other sites belongs in
 * "material", never in "instructions".
 *
 * The request counts towards the monthly limit. It is refused for people without a chosen role and for visitors.
 * Scheduled tasks and WP-CLI are allowed.
 *
 * @param array{instructions: string, material?: string, image?: int, max_tokens?: int, provider?: string} $args {
 *     Question.
 *
 *     @type string $instructions What to do. Must come from code.
 *     @type string $material     Text to work on. It is marked as material, not as instructions.
 *     @type int    $image        Attachment to send. Ask the person first.
 *     @type int    $max_tokens   Lower token limit than the owner's. A higher one has no effect.
 *     @type string $provider     Another provider the owner has set up: anthropic, openai, google, mistral or custom.
 * }
 * @return string|\WP_Error Plain, untrusted text, or an error with a message that can be shown to the user.
 */
function ask( array $args ) {
	$user = get_current_user_id();
	if ( $user ? ! can_use( $user ) : ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return Reasons::error( 'role' );
	}
	$answer = Client::generate( $args );
	return is_wp_error( $answer ) ? $answer : Output::text( $answer );
}
