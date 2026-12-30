<?php
/**
 * Finds forms and what they ask for.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

use Liteforge\SiteTools\Forms\Definition;
use Liteforge\SiteTools\Forms\Forms_Module;
use Liteforge\SiteTools\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the forms of this site and of common form plugins. What a plugin does not reveal is reported as unknown.
 */
final class Form_Scan {

	/**
	 * Form plugins that are recognized but whose forms are not read, by main file.
	 */
	private const UNREAD = array(
		'ninja-forms/ninja-forms.php'               => 'Ninja Forms',
		'formidable/formidable.php'                 => 'Formidable Forms',
		'fluentform/fluentform.php'                 => 'Fluent Forms',
		'forminator/forminator.php'                 => 'Forminator',
		'everest-forms/everest-forms.php'           => 'Everest Forms',
		'happyforms/happyforms.php'                 => 'Happyforms',
		'sureforms/sureforms.php'                   => 'SureForms',
		'metform/metform.php'                       => 'MetForm',
		'mailchimp-for-wp/mailchimp-for-wp.php'     => 'Mailchimp for WordPress',
		'mailpoet/mailpoet.php'                     => 'MailPoet',
		'newsletter/plugin.php'                     => 'Newsletter',
	);

	private const NEWSLETTER = array( 'mailchimp-for-wp/mailchimp-for-wp.php', 'mailpoet/mailpoet.php', 'newsletter/plugin.php' );

	/**
	 * Main files of plugins that only make forms and are read here, so they are not reported again as unknown plugins.
	 */
	public const HANDLED = array(
		'contact-form-7/wp-contact-form-7.php',
		'wpforms-lite/wpforms.php',
		'wpforms/wpforms.php',
		'gravityforms/gravityforms.php',
	);

	/**
	 * Forms found so far.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $forms = array();

	/**
	 * Creates the scan.
	 *
	 * @param Sources $sources Content to read.
	 */
	public function __construct( private Sources $sources ) {}

	/**
	 * Main files handled here.
	 *
	 * @return string[]
	 */
	public static function plugins(): array {
		return array_merge( self::HANDLED, array_keys( self::UNREAD ) );
	}

	/**
	 * Every form.
	 *
	 * Keys of each: title, plugin, fields (label, type, kind), stored (null when unknown), days (null when unknown),
	 * where, captcha, signup (looks like a newsletter form).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function run(): array {
		$this->content();
		$this->contact_form_7();
		$this->wpforms();
		$this->gravity_forms();
		$this->elementor();
		foreach ( self::UNREAD as $file => $name ) {
			if ( self::is_active( $file ) ) {
				$this->add( 'plugin:' . dirname( $file ), $name, $name, array(), array( Sources::screen_place( __( 'Plugins', 'liteforge-site-tools' ), 'plugins.php' ) ), array( 'signup' => in_array( $file, self::NEWSLETTER, true ) ) );
			}
		}
		return $this->forms;
	}

	/**
	 * Whether a plugin is active, also outside the admin area.
	 *
	 * @param string $file Main file.
	 * @return bool
	 */
	public static function is_active( string $file ): bool {
		return in_array( $file, (array) get_option( 'active_plugins', array() ), true ) || ( is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', array() ) )[ $file ] ) );
	}

	/**
	 * Records a form.
	 *
	 * @param string                                         $id     Identifier that stays the same between scans.
	 * @param string                                         $title  Name for people.
	 * @param string                                         $plugin What makes the form.
	 * @param array<int, array{label: string, type: string}> $fields Questions.
	 * @param array<int, array{label: string, url: string}>  $where  Places.
	 * @param array<string, mixed>                           $more   Facts that are known: stored, days, captcha, signup.
	 * @return void
	 */
	private function add( string $id, string $title, string $plugin, array $fields, array $where, array $more = array() ): void {
		if ( isset( $this->forms[ $id ] ) ) {
			$this->forms[ $id ]['where'] = array_values( array_unique( array_merge( $this->forms[ $id ]['where'], $where ), SORT_REGULAR ) );
			return;
		}
		$asked = array();
		foreach ( $fields as $field ) {
			$label = Answers::clean( html_entity_decode( wp_strip_all_tags( $field['label'] ), ENT_QUOTES, 'UTF-8' ) );
			if ( 'hidden' !== $field['type'] ) {
				$asked[] = array(
					'label' => '' === $label ? $field['type'] : mb_substr( $label, 0, 200 ),
					'type'  => $field['type'],
					'kind'  => self::kind( $field['type'], $label ),
				);
			}
		}
		$title              = Answers::clean( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' ) );
		$kinds              = array_diff( array_column( $asked, 'kind' ), array( '' ) );
		$this->forms[ $id ] = $more + array(
			'title'   => '' === $title ? $plugin : $title,
			'plugin'  => $plugin,
			'fields'  => $asked,
			'where'   => $where,
			'stored'  => null,
			'days'    => null,
			'captcha' => '',
			'signup'  => self::is_signup( $title, $asked ),
		);
	}

	/**
	 * Whether a form looks like a newsletter sign-up: it asks for an email address and at most a name, or says so.
	 *
	 * @param string                                                       $title  Name of the form.
	 * @param array<int, array{label: string, type: string, kind: string}> $fields Questions.
	 * @return bool
	 */
	private static function is_signup( string $title, array $fields ): bool {
		if ( ! in_array( 'email', array_column( $fields, 'kind' ), true ) ) {
			return false;
		}
		$others = array_filter( $fields, static fn( array $field ): bool => ! in_array( $field['kind'], array( 'email', 'name' ), true ) && ! in_array( $field['type'], array( 'checkbox', 'acceptance', 'consent' ), true ) );
		return ! $others || 1 === preg_match( '/newsletter|subscri|mailing list/i', $title );
	}

	/**
	 * Kind of personal data a field asks for, as far as its type and label tell.
	 *
	 * @param string $type  Field type.
	 * @param string $label Field label.
	 * @return string Key of Answers::data_kinds(), or an empty string.
	 */
	private static function kind( string $type, string $label ): string {
		$types = array(
			'email'    => 'email',
			'tel'      => 'phone',
			'phone'    => 'phone',
			'address'  => 'address',
			'file'     => 'files',
			'textarea' => 'message',
			'name'     => 'name',
		);
		if ( isset( $types[ $type ] ) ) {
			return $types[ $type ];
		}
		if ( in_array( $type, array( 'checkbox', 'checkbox-group', 'acceptance', 'consent' ), true ) ) {
			return '';
		}
		$words = array(
			'email'   => '/e-?mail/i',
			'phone'   => '/\b(?:tele)?phone|\bmobile\b/i',
			'birth'   => '/\bbirth|\bage\b/i',
			'address' => '/\baddress|\bstreet|\bpost ?code|\bzip\b|\bcity\b/i',
			'health'  => '/\bhealth|\ballerg|\bmedical/i',
			'name'    => '/name\b/i',
			'message' => '/\bmessage|\bcomment/i',
		);
		foreach ( $words as $kind => $pattern ) {
			if ( preg_match( $pattern, $label ) ) {
				return $kind;
			}
		}
		return '';
	}

	/**
	 * Forms made from blocks, and forms written as HTML that send answers to another website.
	 *
	 * @return void
	 */
	private function content(): void {
		foreach ( $this->sources->posts( array( array( 'wp:liteforge/form |wp:kadence/form |wp:jetpack/contact-form|<form' ) ) ) as $post ) {
			$this->blocks( $post->post_content, $post->post_title, array( Sources::post_place( $post ) ), $post->ID );
		}
		foreach ( Sources::templates() as $template ) {
			$this->blocks( (string) $template->content, (string) $template->title, array( Sources::template_place( $template ) ), 0, $template->id );
		}
		foreach ( post_type_exists( 'lfst_form' ) ? $this->sources->posts( array( array( 'wp:liteforge/form ' ) ), array( 'lfst_form' ) ) : array() as $post ) {
			$slug  = preg_quote( $post->post_name, '/' );
			$pages = $this->pages( "wp:liteforge/form-embed [{]\"ref\":{$post->ID}[^0-9]|\\[liteforge_form id=[\"']?({$post->ID}|{$slug})[\"' \\]]" );
			$this->blocks( $post->post_content, $post->post_title, array( Sources::post_place( $post ), ...$pages ), $post->ID );
		}
		foreach ( post_type_exists( 'kadence_form' ) ? $this->sources->posts( array( array( 'wp:kadence/advanced-form' ) ), array( 'kadence_form' ) ) : array() as $post ) {
			$fields  = array();
			$captcha = '';
			foreach ( Sources::walk( parse_blocks( $post->post_content ) ) as $block ) {
				if ( preg_match( '#^kadence/advanced-form-(text|textarea|email|telephone|file|date|number|select|radio|checkbox|accept|time|hidden)$#D', (string) $block['blockName'], $m ) ) {
					$fields[] = array(
						'label' => (string) ( $block['attrs']['label'] ?? '' ),
						'type'  => array(
							'telephone' => 'tel',
							'accept'    => 'checkbox',
						)[ $m[1] ] ?? $m[1],
					);
				} elseif ( 'kadence/advanced-form-captcha' === $block['blockName'] ) {
					$captcha = (string) ( $block['attrs']['type'] ?? 'googlev2' );
				}
			}
			$this->add( 'kadence:' . $post->ID, $post->post_title, 'Kadence', $fields, array( Sources::post_place( $post ), ...$this->pages( "wp:kadence/advanced-form [{]\"id\":{$post->ID}[^0-9]" ) ), array( 'captcha' => $captcha ) );
		}
	}

	/**
	 * Pages that show a saved form.
	 *
	 * @param string $pattern Regular expression for the database.
	 * @return array<int, array{label: string, url: string}>
	 */
	private function pages( string $pattern ): array {
		$places = array();
		foreach ( $this->sources->posts( array( array( $pattern ) ) ) as $post ) {
			$places[] = Sources::post_place( $post );
			if ( count( $places ) >= 20 ) {
				break;
			}
		}
		return $places;
	}

	/**
	 * Reads the forms in one piece of content.
	 *
	 * @param string                                        $content  Block markup or HTML.
	 * @param string                                        $title    Title of the content.
	 * @param array<int, array{label: string, url: string}> $where    Places.
	 * @param int                                           $post_id  Post, or 0.
	 * @param string                                        $template Template identifier, or an empty string.
	 * @return void
	 */
	private function blocks( string $content, string $title, array $where, int $post_id, string $template = '' ): void {
		$place = $post_id ? (string) $post_id : $template;
		$count = 0;
		foreach ( Sources::walk( parse_blocks( $content ) ) as $block ) {
			$name = (string) $block['blockName'];
			// Only forms are counted, so other changes on the page do not make a form look new.
			$key = $place . ':' . ( $count + 1 );
			if ( 'liteforge/form' === $name && Plugin::is_enabled( 'forms' ) && class_exists( Definition::class ) ) {
				$id   = Definition::form_id( $block['attrs'] );
				$form = Definition::locate( $id, $post_id, $template, true, 0 );
				if ( ! $form ) {
					continue;
				}
				$stored = ! empty( $form->attributes['storeEntries'] );
				$this->add(
					"liteforge:{$place}:{$id}",
					$title,
					__( 'Forms', 'liteforge-site-tools' ),
					array_map(
						static fn( array $field ): array => array(
							'label' => Definition::label( $field ),
							'type'  => $field['fieldType'],
						),
						$form->fields
					),
					$where,
					array(
						'form'   => $id,
						'stored' => $stored,
						'days'   => $stored ? (int) Forms_Module::settings()['retentionDays'] : null,
					)
				);
			} elseif ( 'kadence/form' === $name && \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				$default = \WP_Block_Type_Registry::get_instance()->get_registered( $name )->attributes['fields']['default'] ?? array();
				$fields  = array_map(
					static fn( $field ): array => array(
						'label' => (string) ( $field['label'] ?? '' ),
						'type'  => (string) ( $field['type'] ?? 'text' ),
					),
					array_filter( (array) ( $block['attrs']['fields'] ?? $default ), 'is_array' )
				);
				++$count;
				$this->add( "kadence:{$key}", $title, 'Kadence', $fields, $where, array( 'captcha' => empty( $block['attrs']['recaptcha'] ) ? '' : 'googlev3' ) );
			} elseif ( 'jetpack/contact-form' === $name && \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				$fields = array();
				foreach ( Sources::walk( $block['innerBlocks'] ) as $inner ) {
					if ( str_starts_with( (string) $inner['blockName'], 'jetpack/field-' ) ) {
						$type     = substr( $inner['blockName'], 14 );
						$fields[] = array(
							'label' => (string) ( $inner['attrs']['label'] ?? $type ),
							'type'  => 'telephone' === $type ? 'tel' : $type,
						);
					}
				}
				++$count;
				$this->add( "jetpack:{$key}", $title, 'Jetpack', $fields, $where );
			} elseif ( str_contains( $block['innerHTML'], '<form' ) ) {
				++$count;
				$this->html( $block['innerHTML'], $title, $where, $key );
			}
		}
	}

	/**
	 * Reads forms written as HTML, such as the ones newsletter services give out.
	 *
	 * @param string                                        $html  HTML.
	 * @param string                                        $title Title of the content.
	 * @param array<int, array{label: string, url: string}> $where Places.
	 * @param string                                        $key   Part of the identifier.
	 * @return void
	 */
	private function html( string $html, string $title, array $where, string $key ): void {
		$tags  = new \WP_HTML_Tag_Processor( $html );
		$forms = array();
		$open  = false;
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( 'FORM' === $tag ) {
				$open = ! $tags->is_tag_closer();
				if ( $open ) {
					$forms[] = array(
						'target' => Embed_Scan::host( (string) $tags->get_attribute( 'action' ) ),
						'fields' => array(),
					);
				}
			} elseif ( $open && ! $tags->is_tag_closer() && in_array( $tag, array( 'INPUT', 'TEXTAREA', 'SELECT' ), true ) ) {
				$type = 'INPUT' === $tag ? strtolower( (string) ( $tags->get_attribute( 'type' ) ?? 'text' ) ) : strtolower( $tag );
				if ( ! in_array( $type, array( 'submit', 'button', 'reset', 'image', 'search' ), true ) ) {
					$forms[ count( $forms ) - 1 ]['fields'][] = array(
						'label' => (string) ( $tags->get_attribute( 'aria-label' ) ?? $tags->get_attribute( 'placeholder' ) ?? $tags->get_attribute( 'name' ) ),
						'type'  => $type,
					);
				}
			}
		}
		foreach ( $forms as $number => $form ) {
			if ( $form['fields'] ) {
				$this->add( "html:{$key}:{$number}", $title, __( 'HTML form', 'liteforge-site-tools' ), $form['fields'], $where, array( 'target' => $form['target'] ) );
			}
		}
	}

	/**
	 * Contact Form 7.
	 *
	 * @return void
	 */
	private function contact_form_7(): void {
		foreach ( post_type_exists( 'wpcf7_contact_form' ) ? $this->saved( 'wpcf7_contact_form' ) : array() as $post ) {
			$fields = array();
			preg_match_all( '/\[(text|email|tel|url|number|range|date|textarea|select|checkbox|radio|acceptance|file)\*?\s+([\w-]+)/', (string) get_post_meta( $post->ID, '_form', true ), $found, PREG_SET_ORDER );
			foreach ( $found as $tag ) {
				$fields[] = array(
					'label' => ucfirst( str_replace( array( '-', '_' ), ' ', $tag[2] ) ),
					'type'  => $tag[1],
				);
			}
			$hash = preg_quote( substr( (string) get_post_meta( $post->ID, '_hash', true ), 0, 7 ), '/' );
			$ids  = $post->ID . ( '' === $hash ? '' : '|' . $hash );
			$this->add( 'cf7:' . $post->ID, $post->post_title, 'Contact Form 7', $fields, array( self::saved_place( $post, 'admin.php?page=wpcf7&action=edit&post=' . $post->ID ), ...$this->pages( "\\[contact-form-7 id=[\"']?({$ids})[\"' ]" ) ) );
		}
	}

	/**
	 * WPForms.
	 *
	 * @return void
	 */
	private function wpforms(): void {
		foreach ( post_type_exists( 'wpforms' ) ? $this->saved( 'wpforms' ) : array() as $post ) {
			$data   = json_decode( $post->post_content, true );
			$fields = array();
			foreach ( is_array( $data ) && is_array( $data['fields'] ?? null ) ? $data['fields'] : array() as $field ) {
				if ( is_array( $field ) && ! in_array( $field['type'] ?? '', array( 'divider', 'html', 'pagebreak', 'content', 'layout' ), true ) ) {
					$type     = (string) ( $field['type'] ?? 'text' );
					$fields[] = array(
						'label' => (string) ( $field['label'] ?? '' ),
						'type'  => 'file-upload' === $type ? 'file' : $type,
					);
				}
			}
			$this->add( 'wpforms:' . $post->ID, $post->post_title, 'WPForms', $fields, array( self::saved_place( $post, 'admin.php?page=wpforms-builder&view=fields&form_id=' . $post->ID ), ...$this->pages( "\\[wpforms id=[\"']?{$post->ID}[^0-9]|wp:wpforms/form-selector [{][^}]*\"formId\":\"?{$post->ID}[^0-9]" ) ) );
		}
	}

	/**
	 * Gravity Forms, through its own functions.
	 *
	 * @return void
	 */
	private function gravity_forms(): void {
		if ( ! is_callable( array( 'GFAPI', 'get_forms' ) ) ) {
			return;
		}
		foreach ( (array) call_user_func( array( 'GFAPI', 'get_forms' ) ) as $form ) {
			$fields = array();
			foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
				$field = (array) $field;
				if ( ! in_array( $field['type'] ?? '', array( 'html', 'section', 'page', 'captcha' ), true ) ) {
					$fields[] = array(
						'label' => (string) ( $field['label'] ?? '' ),
						'type'  => 'fileupload' === ( $field['type'] ?? '' ) ? 'file' : (string) ( $field['type'] ?? 'text' ),
					);
				}
			}
			$id = (int) ( $form['id'] ?? 0 );
			$this->add( 'gravity:' . $id, (string) ( $form['title'] ?? '' ), 'Gravity Forms', $fields, array( Sources::screen_place( 'Gravity Forms', 'admin.php?page=gf_edit_forms&id=' . $id ), ...$this->pages( "\\[gravityform[^\\]]* id=[\"']?{$id}[^0-9]|wp:gravityforms/form [{][^}]*\"formId\":\"?{$id}[^0-9]" ) ) );
		}
	}

	/**
	 * Forms made with Elementor. They are kept in post meta.
	 *
	 * @return void
	 */
	private function elementor(): void {
		if ( ! self::is_active( 'elementor-pro/elementor-pro.php' ) ) {
			return;
		}
		$posts = get_posts(
			array(
				'post_type'   => 'any',
				'numberposts' => 100,
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_elementor_data',
						'value'   => '"widgetType":"form"',
						'compare' => 'LIKE',
					),
				),
			)
		);
		foreach ( $posts as $post ) {
			$data  = get_post_meta( $post->ID, '_elementor_data', true );
			$queue = is_string( $data ) ? (array) json_decode( $data, true ) : (array) $data;
			while ( $queue ) {
				$part = array_shift( $queue );
				if ( ! is_array( $part ) ) {
					continue;
				}
				array_push( $queue, ...array_values( (array) ( $part['elements'] ?? array() ) ) );
				if ( 'form' !== ( $part['widgetType'] ?? '' ) ) {
					continue;
				}
				$fields = array_map(
					static fn( $field ): array => array(
						'label' => (string) ( $field['field_label'] ?? '' ),
						'type'  => 'upload' === ( $field['field_type'] ?? '' ) ? 'file' : (string) ( $field['field_type'] ?? 'text' ),
					),
					array_filter( (array) ( $part['settings']['form_fields'] ?? array() ), 'is_array' )
				);
				$this->add( 'elementor:' . $post->ID . ':' . ( $part['id'] ?? '' ), (string) ( $part['settings']['form_name'] ?? $post->post_title ), 'Elementor', $fields, array( Sources::post_place( $post ) ) );
			}
		}
	}

	/**
	 * Published forms that a plugin keeps as posts.
	 *
	 * @param string $type Post type.
	 * @return \WP_Post[]
	 */
	private function saved( string $type ): array {
		return get_posts(
			array(
				'post_type'   => $type,
				'post_status' => 'publish',
				'numberposts' => 100,
			)
		);
	}

	/**
	 * Place of a form that has an editing screen of its own.
	 *
	 * @param \WP_Post $post Form.
	 * @param string   $path Address below wp-admin.
	 * @return array{label: string, url: string}
	 */
	private static function saved_place( \WP_Post $post, string $path ): array {
		return array( 'url' => admin_url( $path ) ) + Sources::post_place( $post );
	}
}
