<?php
/**
 * Writing tasks of the editor.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the question for each task and turns the answer into suggestions. Nothing here changes content.
 */
final class Tasks {

	/** Longest text in characters that is sent. */
	private const MAX_TEXT = 24000;

	/** Instructions for text that keeps its formatting. */
	private const FORMAT = 'Write in the same language as the material and keep its meaning, names, numbers and facts. Do not add facts. The material is HTML of one text block. Use only <strong>, <em>, <code>, <s>, <sub>, <sup>, <br> and <a>. Keep links that are in the material with exactly the same href, and do not add any others. Do not use Markdown.';

	/**
	 * Tones people can choose.
	 *
	 * @return array<string, array{label: string, ask: string}>
	 */
	public static function tones(): array {
		return array(
			'friendly'  => array(
				'label' => __( 'Friendly', 'liteforge-site-tools' ),
				'ask'   => 'warm and friendly',
			),
			'formal'    => array(
				'label' => __( 'Formal', 'liteforge-site-tools' ),
				'ask'   => 'formal and polite',
			),
			'confident' => array(
				'label' => __( 'Confident', 'liteforge-site-tools' ),
				'ask'   => 'confident and direct, without exaggeration',
			),
			'plain'     => array(
				'label' => __( 'Plain', 'liteforge-site-tools' ),
				'ask'   => 'plain, with everyday words and short sentences',
			),
		);
	}

	/**
	 * Tasks.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array( 'improve', 'shorten', 'tone', 'headline', 'seo', 'alt' );
	}

	/**
	 * Runs a task.
	 *
	 * @param string $task  Task.
	 * @param string $text  Selected text or page content, as HTML.
	 * @param string $title Title of the page.
	 * @param string $tone  Tone for the tone task.
	 * @param int    $image Attachment for the alt task.
	 * @return array{suggestions: string[], description: string, partial: bool}|\WP_Error Description is only used by the
	 *                                                                                    seo task. Partial means that
	 *                                                                                    only the start of a long page
	 *                                                                                    was sent.
	 */
	public static function run( string $task, string $text, string $title, string $tone, int $image ) {
		$partial = false;
		if ( in_array( $task, array( 'improve', 'shorten', 'tone' ), true ) ) {
			$source = Output::source( $text );
			if ( mb_strlen( $source ) > self::MAX_TEXT ) {
				return new \WP_Error( 'lfst_ai_length', __( 'This text is too long for one request. Select a part of it.', 'liteforge-site-tools' ), array( 'status' => 400 ) );
			}
			$goals  = array(
				'improve' => 'Improve the wording of the material: correct mistakes and make it clear and easy to read. Keep about the same length.',
				'shorten' => 'Shorten the material to about half its length. Keep the most important points.',
				'tone'    => 'Rewrite the material in this tone: ' . ( self::tones()[ $tone ]['ask'] ?? 'neutral' ) . '. Keep about the same length.',
			);
			$answer = Client::generate(
				array(
					'instructions' => 'You edit text for a website. ' . $goals[ $task ] . ' ' . self::FORMAT,
					'material'     => $source,
				)
			);
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}
			return self::result( array( Output::inline( Output::text( $answer ), $text ) ) );
		}
		if ( 'alt' === $task ) {
			$answer = Client::generate(
				array(
					'instructions' => 'Describe the image for people who cannot see it, as alternative text for a website. Use one plain sentence of at most 125 characters in this language: ' . get_bloginfo( 'language' ) . '. Describe what matters in the picture. Do not start with "Image of" or "Picture of". Do not guess who a person is.',
					'image'        => $image,
				)
			);
			return is_wp_error( $answer ) ? $answer : self::result( array( Output::line( Output::text( $answer ) ) ) );
		}
		$content = self::page_text( $text );
		if ( '' === $content && ( 'headline' === $task || '' === trim( $title ) ) ) {
			return Reasons::error( 'question' );
		}
		if ( mb_strlen( $content ) > self::MAX_TEXT ) {
			$content = mb_substr( $content, 0, self::MAX_TEXT );
			$partial = true;
		}
		$goals  = array(
			'headline' => 'You write headlines for a website. Suggest three different headlines for the page in the material, each with at most 70 characters. Put each on its own line, without numbers, quotation marks or Markdown.',
			'seo'      => "You write how a page appears in search results. Suggest a title with at most 60 characters and a description with at most 155 characters for the page in the material. Say what the reader finds on the page. Do not promise anything the page does not say. Reply with exactly two lines:\nTITLE: the title\nDESCRIPTION: the description",
		);
		$answer = Client::generate(
			array(
				'instructions' => $goals[ $task ] . ' Write in the same language as the material.',
				'material'     => 'Current title: ' . Output::line( $title ) . "\n\n" . $content,
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$answer = Output::text( $answer );
		if ( 'headline' === $task ) {
			$lines = array_map( static fn( string $line ): string => Output::line( (string) preg_replace( '/^\s*(?:[-*•#]+|\d{1,2}[.)])\s+/u', '', $line ) ), explode( "\n", $answer ) );
			return self::result( array_slice( array_values( array_unique( array_filter( $lines, static fn( string $line ): bool => '' !== $line ) ) ), 0, 3 ), '', $partial );
		}
		if ( ! preg_match( '/^\W*TITLE\W*:\W*?(\S.*)$/miu', $answer, $found_title ) || ! preg_match( '/^\W*DESCRIPTION\W*:\W*?(\S.*)$/miu', $answer, $found_description ) ) {
			return self::result( array() );
		}
		return self::result( array( Output::line( $found_title[1] ) ), Output::line( $found_description[1] ), $partial );
	}

	/**
	 * Builds the answer for the editor.
	 *
	 * @param string[] $suggestions Suggestions.
	 * @param string   $description Search description.
	 * @param bool     $partial     Whether only a part of the page was sent.
	 * @return array{suggestions: string[], description: string, partial: bool}|\WP_Error
	 */
	private static function result( array $suggestions, string $description = '', bool $partial = false ) {
		$suggestions = array_values( array_filter( $suggestions, static fn( string $suggestion ): bool => '' !== trim( wp_strip_all_tags( $suggestion ) ) ) );
		if ( ! $suggestions ) {
			return Reasons::error( 'unreadable', Providers::name( Ai::settings()['provider'] ) );
		}
		return array(
			'suggestions' => $suggestions,
			'description' => $description,
			'partial'     => $partial,
		);
	}

	/**
	 * Words of a page, without blocks, shortcodes and markup.
	 *
	 * @param string $content Content of the editor.
	 * @return string
	 */
	private static function page_text( string $content ): string {
		$content = (string) preg_replace( '#</(p|h[1-6]|li|div|td|th|blockquote|figcaption|a)>|<br\b[^>]*>#i', "$0\n", strip_shortcodes( $content ) );
		$content = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( array( '/[^\S\n]+/u', '/\s*\n\s*/u' ), array( ' ', "\n" ), $content ) );
	}
}
