<?php
/**
 * Social module.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Social;

use Liteforge\SiteTools\Module;
use Liteforge\SiteTools\Seo\Document;
use Liteforge\SiteTools\Seo\Head;
use Liteforge\SiteTools\Seo\Providers;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Open Graph and X card metadata, and the share block.
 */
final class Social implements Module {

	private const IMAGE_TYPES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/**
	 * Unique identifier.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'social';
	}

	/**
	 * Name shown in the admin screen.
	 *
	 * @return string
	 */
	public function title(): string {
		return __( 'Social sharing', 'liteforge-site-tools' );
	}

	/**
	 * One-sentence description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'The title, description and image shown when a page is shared, and a block with share links.', 'liteforge-site-tools' );
	}

	/**
	 * Settings schema.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'default_image'       => array(
					'type'    => 'integer',
					'title'   => __( 'Default share image', 'liteforge-site-tools' ),
					'default' => 0,
					'minimum' => 0,
					'hidden'  => true,
				),
				'title_suffix'        => array(
					'type'        => 'string',
					'title'       => __( 'Default title suffix', 'liteforge-site-tools' ),
					'description' => __( 'Added after the page title when a page has no title of its own for sharing. Example: | Site name', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'default_description' => array(
					'type'        => 'string',
					'title'       => __( 'Default description', 'liteforge-site-tools' ),
					'description' => __( 'Used when a page has no description or text.', 'liteforge-site-tools' ),
					'default'     => '',
					'multiline'   => true,
				),
				'x_handle'            => array(
					'type'        => 'string',
					'title'       => __( 'X username', 'liteforge-site-tools' ),
					'description' => __( 'Example: @example', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'facebook_app_id'     => array(
					'type'        => 'string',
					'title'       => __( 'Facebook app ID (optional)', 'liteforge-site-tools' ),
					'description' => __( 'Only needed for Facebook domain insights.', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'locale'              => array(
					'type'        => 'string',
					'title'       => __( 'Language and region', 'liteforge-site-tools' ),
					'description' => __( 'Leave blank to use the site language. Example: en_US', 'liteforge-site-tools' ),
					'default'     => '',
				),
				'output_open_graph'   => Providers::schema( __( 'Open Graph tags', 'liteforge-site-tools' ) ),
				'output_x_card'       => Providers::schema( __( 'X card tags', 'liteforge-site-tools' ) ),
			),
		);
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_action( 'wp', array( $this, 'setup_head' ) );
		add_filter( 'lfst_sanitize_settings', array( $this, 'sanitize_settings' ), 10, 2 );
		add_action( 'lfst_admin_assets', array( $this, 'admin_assets' ) );
	}

	/**
	 * Registers the share block.
	 *
	 * @return void
	 */
	public function register_blocks(): void {
		register_block_type( LFST_DIR . 'build/social-share' );
	}

	/**
	 * Cleans settings and explains values that cannot be used.
	 *
	 * @param array|\WP_Error $settings Settings after schema validation.
	 * @param Module          $module   Module being saved.
	 * @return array|\WP_Error
	 */
	public function sanitize_settings( $settings, Module $module ) {
		if ( $module->id() !== $this->id() || is_wp_error( $settings ) ) {
			return $settings;
		}
		foreach ( array( 'title_suffix', 'default_description', 'x_handle', 'facebook_app_id', 'locale' ) as $key ) {
			$settings[ $key ] = Document::sanitize_text( $settings[ $key ] );
		}
		$settings['x_handle'] = (string) preg_replace( '~^(?:https?://)?(?:www\.)?(?:x|twitter)\.com/|^@|/+$~i', '', $settings['x_handle'] );
		if ( ! preg_match( '/^[A-Za-z0-9_]{0,15}$/', $settings['x_handle'] ) ) {
			return self::invalid( __( 'Enter the X username without spaces: up to 15 letters, numbers or underscores.', 'liteforge-site-tools' ) );
		}
		if ( ! preg_match( '/^\d*$/', $settings['facebook_app_id'] ) ) {
			return self::invalid( __( 'The Facebook app ID contains only numbers. Copy it from the app dashboard.', 'liteforge-site-tools' ) );
		}
		if ( ! preg_match( '/^([a-z]{2,3}_[A-Z]{2})?$/', $settings['locale'] ) ) {
			return self::invalid( __( 'Enter the language and region like this: en_US.', 'liteforge-site-tools' ) );
		}
		if ( $settings['default_image'] && ! self::image( $settings['default_image'] ) ) {
			return self::invalid( __( 'Choose a JPEG, PNG, GIF or WebP image from the Media Library.', 'liteforge-site-tools' ) );
		}
		return $settings;
	}

	/**
	 * Validation error for the settings screen.
	 *
	 * @param string $message Translated message.
	 * @return \WP_Error
	 */
	private static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'lfst_invalid_setting', $message, array( 'status' => 400 ) );
	}

	/**
	 * Registers the head outputs for this request.
	 *
	 * @return void
	 */
	public function setup_head(): void {
		if ( is_admin() || is_404() ) {
			return;
		}
		$settings = Settings::get( $this );
		foreach ( array( 'open_graph', 'x_card' ) as $output ) {
			$mode = $settings[ "output_{$output}" ];
			if ( Providers::owns( $output, $mode ) ) {
				Head::add( $output, fn() => $this->render_tags( $output ), 'site-tools' === $mode && '' !== Providers::active( $output ) );
			}
		}
	}

	/**
	 * Renders one group of tags.
	 *
	 * @param string $output open_graph or x_card.
	 * @return string Escaped HTML.
	 */
	private function render_tags( string $output ): string {
		$tags = 'open_graph' === $output ? $this->open_graph() : $this->x_card();
		/**
		 * Filters social metadata before it is printed.
		 *
		 * @param array  $tags   Values keyed by tag name. Empty values are not printed.
		 * @param string $output open_graph or x_card.
		 */
		$tags      = apply_filters( 'lfst_social_tags', $tags, $output );
		$attribute = 'open_graph' === $output ? 'property' : 'name';
		$html      = '';
		foreach ( $tags as $name => $value ) {
			if ( '' !== (string) $value ) {
				$value = in_array( $name, array( 'og:url', 'og:image', 'twitter:image' ), true ) ? esc_url( $value ) : esc_attr( $value );
				$html .= '<meta ' . $attribute . '="' . esc_attr( $name ) . '" content="' . $value . "\" />\n";
			}
		}
		return $html;
	}

	/**
	 * Open Graph values for the current page.
	 *
	 * @return array<string, string|int>
	 */
	private function open_graph(): array {
		$settings = Settings::get( $this );
		$context  = Document::context();
		$object   = $context['object'];
		$image    = $this->page_image( $object );
		$article  = is_singular() && $object instanceof \WP_Post && 'post' === $object->post_type;
		return array(
			'og:locale'              => self::locale( $settings['locale'] ),
			'og:type'                => $article ? 'article' : ( $object instanceof \WP_User ? 'profile' : 'website' ),
			'og:title'               => $this->page_title( $context ),
			'og:description'         => $this->page_description( $context ),
			'og:url'                 => Document::canonical( $context ),
			'og:site_name'           => Document::plain( get_bloginfo( 'name' ) ),
			'og:image'               => $image['url'] ?? '',
			'og:image:width'         => $image['width'] ?? '',
			'og:image:height'        => $image['height'] ?? '',
			'og:image:type'          => $image['type'] ?? '',
			'og:image:alt'           => $image['alt'] ?? '',
			'article:published_time' => $article ? (string) get_post_time( DATE_W3C, true, $object ) : '',
			'article:modified_time'  => $article ? (string) get_post_modified_time( DATE_W3C, true, $object ) : '',
			'fb:app_id'              => $settings['facebook_app_id'],
		);
	}

	/**
	 * X card values for the current page.
	 *
	 * @return array<string, string>
	 */
	private function x_card(): array {
		$context = Document::context();
		$image   = $this->page_image( $context['object'] );
		$handle  = Settings::get( $this )['x_handle'];
		// X shows the large layout for landscape images of at least 300 by 157 pixels.
		$large = $image && $image['width'] >= 300 && $image['height'] >= 157 && $image['width'] > $image['height'];
		return array(
			'twitter:card'        => $large ? 'summary_large_image' : 'summary',
			'twitter:site'        => '' !== $handle ? '@' . $handle : '',
			'twitter:title'       => $this->page_title( $context ),
			'twitter:description' => $this->page_description( $context ),
			'twitter:image'       => $image['url'] ?? '',
			'twitter:image:alt'   => $image['alt'] ?? '',
		);
	}

	/**
	 * Title used when a page is shared: the social title, the SEO title, or the content title and the default suffix.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null} $context Page context.
	 * @return string Plain text.
	 */
	public function page_title( array $context ): string {
		foreach ( array( 'social_title', 'title' ) as $field ) {
			$override = Document::override( $context['object'], $field );
			if ( '' !== $override ) {
				return $override;
			}
		}
		$title  = Document::content_title( $context );
		$suffix = 'home' === $context['key'] ? '' : Settings::get( $this )['title_suffix'];
		return trim( $title . ' ' . $suffix );
	}

	/**
	 * Description used when a page is shared: the social description, the page description, or the site default.
	 *
	 * @param array{key: string, object: \WP_Post|\WP_Term|\WP_User|null} $context Page context.
	 * @return string Plain text.
	 */
	private function page_description( array $context ): string {
		foreach ( array( Document::override( $context['object'], 'social_description' ), Document::description( $context ) ) as $text ) {
			if ( '' !== $text ) {
				return $text;
			}
		}
		return Settings::get( $this )['default_description'];
	}

	/**
	 * Image used when a page is shared: the social image, the featured image, or the site default.
	 *
	 * @param \WP_Post|\WP_Term|\WP_User|null $object Described object.
	 * @return array{url: string, width: int, height: int, type: string, alt: string}|null
	 */
	public function page_image( $object ): ?array {
		$ids = array( (int) Document::override( $object, 'social_image_id' ) );
		if ( $object instanceof \WP_Post ) {
			$ids[] = 'attachment' === $object->post_type ? $object->ID : (int) get_post_thumbnail_id( $object );
		}
		$ids[] = (int) Settings::get( $this )['default_image'];
		foreach ( array_filter( $ids ) as $id ) {
			$image = self::image( $id );
			if ( $image ) {
				return $image;
			}
		}
		return null;
	}

	/**
	 * Reads an image that social networks can display.
	 *
	 * @param int $id Attachment ID.
	 * @return array{url: string, width: int, height: int, type: string, alt: string}|null
	 */
	private static function image( int $id ): ?array {
		$type   = (string) get_post_mime_type( $id );
		$source = in_array( $type, self::IMAGE_TYPES, true ) ? wp_get_attachment_image_src( $id, 'full' ) : false;
		return $source ? array(
			'url'    => $source[0],
			'width'  => (int) $source[1],
			'height' => (int) $source[2],
			'type'   => $type,
			'alt'    => Document::plain( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ),
		) : null;
	}

	/**
	 * Locale in the language_REGION form that Open Graph requires.
	 *
	 * @param string $setting Owner's setting.
	 * @return string Empty when the region is not known.
	 */
	private static function locale( string $setting ): string {
		$locale = '' !== $setting ? $setting : get_locale();
		// WordPress leaves the region out of these languages.
		$regions = array(
			'ar' => 'AR',
			'ca' => 'ES',
			'cy' => 'GB',
			'el' => 'GR',
			'et' => 'EE',
			'eu' => 'ES',
			'fi' => 'FI',
			'hr' => 'HR',
			'ja' => 'JP',
			'lv' => 'LV',
			'sq' => 'AL',
			'th' => 'TH',
			'uk' => 'UA',
			'vi' => 'VN',
		);
		if ( isset( $regions[ $locale ] ) ) {
			return "{$locale}_{$regions[ $locale ]}";
		}
		return preg_match( '/^[a-z]{2,3}_[A-Z]{2}(?=_|$)/', $locale, $m ) ? $m[0] : '';
	}

	/**
	 * Data for the social section of the editor panel.
	 *
	 * @return array<string, mixed>
	 */
	public function editor_data(): array {
		$settings = Settings::get( $this );
		return array(
			'suffix'      => $settings['title_suffix'],
			'description' => $settings['default_description'],
			'image'       => self::image( $settings['default_image'] )['url'] ?? '',
			'outputs'     => self::report( $settings ),
		);
	}

	/**
	 * Current owner of each output.
	 *
	 * @param array<string, mixed> $settings Module settings.
	 * @return array<string, array{provider: string, owned: bool}>
	 */
	private static function report( array $settings ): array {
		return Providers::report(
			array(
				'open_graph' => $settings['output_open_graph'],
				'x_card'     => $settings['output_x_card'],
			)
		);
	}

	/**
	 * Loads the media picker and panel data on the settings screen.
	 *
	 * @return void
	 */
	public function admin_assets(): void {
		wp_enqueue_media();
		$settings = Settings::get( $this );
		$data     = array(
			'image'   => self::image( $settings['default_image'] ),
			'outputs' => self::report( $settings ),
			'locale'  => self::locale( '' ),
		);
		wp_add_inline_script( 'lfst-social-admin', 'window.lfstSocial = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}
}
