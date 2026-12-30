<?php
/**
 * Reads what the site does with personal data.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Policies;

use Liteforge\SiteTools\Backups\Offsite;
use Liteforge\SiteTools\Connections\Catalog;
use Liteforge\SiteTools\Connections\Connections;
use Liteforge\SiteTools\Connections\Front;
use Liteforge\SiteTools\Consent\Consent;
use Liteforge\SiteTools\Forms\Forms_Module;
use Liteforge\SiteTools\Gtm\Gtm;
use Liteforge\SiteTools\Mail\Mail;
use Liteforge\SiteTools\Plugin;
use Liteforge\SiteTools\Security\Security;
use Liteforge\SiteTools\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A scan: findings with the place each was found, and a list of what cannot be known from here.
 *
 * Keys of a finding: id, type (see types()), title, facts (sentences for the owner), where (label and url), data (for the
 * policies) and mark (what has to change for the finding to count as changed).
 */
final class Scan {

	/**
	 * Findings by identifier.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $findings = array();

	/**
	 * What cannot be known, by identifier.
	 *
	 * @var array<string, string>
	 */
	private array $unknown = array();

	/**
	 * Use Scan::run().
	 */
	private function __construct() {}

	/**
	 * Kinds of findings, in the order they are shown.
	 *
	 * @return array<string, string>
	 */
	public static function types(): array {
		return array(
			'form'     => __( 'Forms', 'liteforge-site-tools' ),
			'service'  => __( 'Services and cookies', 'liteforge-site-tools' ),
			'connect'  => __( 'Connections', 'liteforge-site-tools' ),
			'embed'    => __( 'Content from other websites', 'liteforge-site-tools' ),
			'comments' => __( 'Comments', 'liteforge-site-tools' ),
			'accounts' => __( 'Accounts', 'liteforge-site-tools' ),
			'shop'     => __( 'Payments', 'liteforge-site-tools' ),
			'uploads'  => __( 'Files from visitors', 'liteforge-site-tools' ),
			'mail_log' => __( 'Email log', 'liteforge-site-tools' ),
			'plugin'   => __( 'Other plugins', 'liteforge-site-tools' ),
		);
	}

	/**
	 * Policies that depend on a kind of finding.
	 *
	 * @param string $type Kind.
	 * @return string[]
	 */
	public static function docs( string $type ): array {
		return array(
			'service'  => array( 'privacy', 'cookies' ),
			'embed'    => array( 'privacy', 'cookies', 'terms' ),
			'comments' => array( 'privacy', 'cookies', 'terms' ),
			'accounts' => array( 'privacy', 'cookies', 'terms' ),
			'shop'     => array( 'privacy', 'cookies', 'terms' ),
			'uploads'  => array( 'privacy', 'terms' ),
			'plugin'   => array( 'privacy', 'cookies' ),
		)[ $type ] ?? array( 'privacy' );
	}

	/**
	 * Reads the site.
	 *
	 * @return self
	 */
	public static function run(): self {
		$scan    = new self();
		$sources = new Sources();
		$forms   = ( new Form_Scan( $sources ) )->run();
		$scan->connections( $forms );
		$scan->forms( $forms );
		$scan->services();
		foreach ( ( new Embed_Scan( $sources ) )->run( $forms ) as $name => $embed ) {
			$scan->add(
				'embed',
				$name,
				$embed['name'],
				/* translators: %s: company or website. */
				array( sprintf( __( 'Pages with this content contact %s from the visitor’s browser.', 'liteforge-site-tools' ), $embed['provider'] ) ),
				$embed['where'],
				$embed
			);
		}
		$scan->people();
		$scan->shop();
		$scan->mail();
		$scan->plugins();
		$scan->unknowns( $sources->is_cut() );
		/**
		 * Filters what was found on the site, before it is shown to the owner and used in policy drafts.
		 *
		 * @param array<string, array<string, mixed>> $findings Keyed by identifier. Keys of each: id, type (form, service,
		 *                                                      connect, embed, comments, accounts, shop, uploads, mail_log
		 *                                                      or plugin), title, facts (sentences), where (list of label
		 *                                                      and url), data and mark (any value; a different one counts
		 *                                                      as a change of the site).
		 */
		$findings = apply_filters( 'lfst_policy_findings', $scan->findings );
		$scan->accept( is_array( $findings ) ? $findings : $scan->findings );
		return $scan;
	}

	/**
	 * Takes the findings after other code could change them. Incomplete ones are dropped, missing data gets a default.
	 *
	 * @param array<string, mixed> $findings Findings.
	 * @return void
	 */
	private function accept( array $findings ): void {
		$types          = self::types();
		$this->findings = array();
		foreach ( $findings as $one ) {
			if ( ! is_array( $one ) || ! isset( $one['id'], $one['type'], $one['title'], $types[ $one['type'] ] ) ) {
				continue;
			}
			$title    = (string) $one['title'];
			$defaults = array(
				'form'     => array(
					'fields'  => array(),
					'stored'  => null,
					'days'    => null,
					'sent_to' => array(),
					'signup'  => false,
				),
				'service'  => array(
					'runs'     => true,
					'before'   => false,
					'name'     => $title,
					'provider' => '',
					'category' => 'marketing',
					'purpose'  => '',
					'cookies'  => array(),
					'duration' => '',
				),
				'connect'  => array( 'name' => $title ),
				'embed'    => array(
					'name'     => $title,
					'provider' => $title,
				),
				'comments' => array(
					'avatars' => false,
					'akismet' => false,
				),
			);
			$id       = (string) $one['id'];

			$this->findings[ $id ] = array(
				'id'    => $id,
				'type'  => $one['type'],
				'title' => $title,
				'facts' => (array) ( $one['facts'] ?? array() ),
				'where' => (array) ( $one['where'] ?? array() ),
				'data'  => (array) ( $one['data'] ?? array() ) + ( $defaults[ $one['type'] ] ?? array() ),
				'mark'  => $one['mark'] ?? '',
			);
		}
	}

	/**
	 * Findings of one kind, or all of them in order.
	 *
	 * @param string $type Kind, or an empty string.
	 * @return array<int, array<string, mixed>>
	 */
	public function findings( string $type = '' ): array {
		$list = array();
		foreach ( '' === $type ? array_keys( self::types() ) : array( $type ) as $wanted ) {
			foreach ( $this->findings as $finding ) {
				if ( $wanted === $finding['type'] ) {
					$list[] = $finding;
				}
			}
		}
		return $list;
	}

	/**
	 * What cannot be known from inside WordPress.
	 *
	 * @return array<string, string>
	 */
	public function unknown(): array {
		return $this->unknown;
	}

	/**
	 * Services that run, for the cookie list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function running_services(): array {
		return array_values( array_filter( $this->findings( 'service' ), static fn( array $one ): bool => $one['data']['runs'] ) );
	}

	/**
	 * What is kept with a draft, to notice later changes.
	 *
	 * @param string $doc Policy.
	 * @return array<string, array{title: string, mark: string}>
	 */
	public function snapshot( string $doc ): array {
		$out = array();
		foreach ( $this->findings as $id => $finding ) {
			if ( in_array( $doc, self::docs( $finding['type'] ), true ) ) {
				$out[ $id ] = array(
					'title' => self::types()[ $finding['type'] ] . ': ' . $finding['title'],
					'mark'  => md5( (string) wp_json_encode( $finding['mark'] ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Compares two snapshots.
	 *
	 * @param array<string, array{title: string, mark: string}> $before Older one.
	 * @param array<string, array{title: string, mark: string}> $after  Newer one.
	 * @return array<int, array{what: string, title: string}>
	 */
	public static function compare( array $before, array $after ): array {
		$changes = array();
		foreach ( $after as $id => $item ) {
			if ( ! isset( $before[ $id ] ) || $before[ $id ]['mark'] !== $item['mark'] ) {
				$changes[] = array(
					'what'  => isset( $before[ $id ] ) ? 'changed' : 'added',
					'title' => $item['title'],
				);
			}
		}
		foreach ( array_diff_key( $before, $after ) as $item ) {
			$changes[] = array(
				'what'  => 'removed',
				'title' => $item['title'],
			);
		}
		return $changes;
	}

	/**
	 * Records a finding.
	 *
	 * @param string                                        $type  Kind.
	 * @param string                                        $id    Identifier within the kind.
	 * @param string                                        $title Name for people.
	 * @param string[]                                      $facts Sentences.
	 * @param array<int, array{label: string, url: string}> $where Places.
	 * @param array<string, mixed>                          $data  Data for the policies.
	 * @param mixed                                         $mark  What has to differ to count as a change.
	 * @return void
	 */
	private function add( string $type, string $id, string $title, array $facts, array $where, array $data = array(), $mark = '' ): void {
		$this->findings[ "{$type}:{$id}" ] = array(
			'id'    => "{$type}:{$id}",
			'type'  => $type,
			'title' => $title,
			'facts' => array_values( array_filter( $facts ) ),
			'where' => $where,
			'data'  => $data,
			'mark'  => $mark,
		);
	}

	/**
	 * Name of the site as plain text.
	 *
	 * @return string
	 */
	public static function site_name(): string {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Name of a period.
	 *
	 * @param int $days Number of days.
	 * @return string
	 */
	public static function days( int $days ): string {
		/* translators: %s: number of days. */
		return sprintf( _n( '%s day', '%s days', $days, 'liteforge-site-tools' ), number_format_i18n( $days ) );
	}

	/**
	 * Services this server sends data to.
	 *
	 * @param array<string, array<string, mixed>> $forms Forms, which get the names of the services they are sent to.
	 * @return void
	 */
	private function connections( array &$forms ): void {
		foreach ( $forms as $id => $form ) {
			$forms[ $id ]['sent_to'] = array();
		}
		$module = Plugin::module( 'connections' );
		if ( ! $module instanceof Connections || ! Plugin::is_enabled( 'connections' ) ) {
			return;
		}
		$names    = Catalog::services();
		$settings = Connections::settings();
		$targets  = array();
		foreach ( $settings['forms'] as $mapping ) {
			$service = $mapping['service'];
			// A webhook can lead anywhere, so its host is the only name there is.
			$name = 'webhook' === $service ? (string) wp_parse_url( $settings['webhook']['url'], PHP_URL_HOST ) : $names[ $service ]['name'];
			if ( '' === $name ) {
				continue;
			}
			$targets[ $name ]['service'] = $service;
			$targets[ $name ]['forms']   = $targets[ $name ]['forms'] ?? array();
			foreach ( $forms as $id => $form ) {
				if ( ( $form['form'] ?? '' ) === $mapping['form'] ) {
					$forms[ $id ]['sent_to'][] = $name;
					$targets[ $name ]['forms'][] = $form['title'];
				}
			}
			$targets[ $name ]['fields'] = array_merge( $targets[ $name ]['fields'] ?? array(), array_column( $mapping['fields'], 'field' ) );
		}
		foreach ( $targets as $name => $target ) {
			$list = array_values( array_unique( $target['forms'] ) );
			$this->add(
				'connect',
				$target['service'],
				$name,
				array(
					$list
						/* translators: %s: names of forms. */
						? sprintf( __( 'Receives answers from: %s.', 'liteforge-site-tools' ), implode( ', ', $list ) )
						: __( 'Set up for a form that was not found on a published page.', 'liteforge-site-tools' ),
				),
				array( Sources::module_place( $module ) ),
				array(
					'name'  => $name,
					'forms' => $list,
				),
				array( $name, $target['fields'] )
			);
		}
	}

	/**
	 * Turns forms into findings.
	 *
	 * @param array<string, array<string, mixed>> $forms Forms from Form_Scan.
	 * @return void
	 */
	private function forms( array $forms ): void {
		$uploads = array();
		foreach ( $forms as $id => $form ) {
			$labels = array_column( $form['fields'], 'label' );
			if ( null === $form['stored'] ) {
				/* translators: 1: name of a plugin, 2: name of a form. */
				$this->unknown[ 'store:' . $id ] = sprintf( __( 'Whether %1$s keeps the answers of “%2$s” on this site, and for how long. Look in the settings of that plugin.', 'liteforge-site-tools' ), $form['plugin'], $form['title'] );
			}
			if ( ! $labels ) {
				/* translators: %s: name of a plugin. */
				$this->unknown[ 'fields:' . $id ] = sprintf( __( 'What the forms of %s ask for. This screen cannot read them.', 'liteforge-site-tools' ), $form['plugin'] );
			}
			$facts = array(
				/* translators: %s: questions of a form. */
				$labels ? sprintf( __( 'Asks for: %s.', 'liteforge-site-tools' ), implode( ', ', $labels ) ) : __( 'What it asks for cannot be read here.', 'liteforge-site-tools' ),
				/* translators: %s: period, such as 30 days. */
				$form['stored'] ? sprintf( __( 'Messages are stored on this site for %s and sent to you by email.', 'liteforge-site-tools' ), self::days( $form['days'] ) ) : '',
				false === $form['stored'] ? __( 'Messages are sent by email and not stored on this site.', 'liteforge-site-tools' ) : '',
				null === $form['stored'] ? __( 'Whether answers are stored cannot be read here.', 'liteforge-site-tools' ) : '',
				/* translators: %s: names of services. */
				$form['sent_to'] ? sprintf( __( 'Answers also go to: %s.', 'liteforge-site-tools' ), implode( ', ', array_unique( $form['sent_to'] ) ) ) : '',
				/* translators: %s: address of a website. */
				empty( $form['target'] ) ? '' : sprintf( __( 'Answers go straight to %s.', 'liteforge-site-tools' ), $form['target'] ),
			);
			$this->add( 'form', $id, $form['title'], $facts, $form['where'], $form, array( $form['fields'], $form['stored'], $form['days'], $form['captcha'], $form['target'] ?? '' ) );
			if ( in_array( 'files', array_column( $form['fields'], 'kind' ), true ) ) {
				$uploads[ $form['title'] ] = $form['where'];
			}
		}
		if ( $uploads ) {
			$facts = array();
			if ( array_filter( $forms, static fn( array $form ): bool => isset( $form['form'] ) ) ) {
				$settings = Forms_Module::settings();
				/* translators: 1: list of file types, 2: number of megabytes. */
				$facts[] = sprintf( __( 'The Forms feature accepts %1$s, up to %2$d MB.', 'liteforge-site-tools' ), implode( ', ', $settings['uploadTypes'] ), $settings['uploadMaxMb'] );
			}
			$this->add( 'uploads', 'forms', implode( ', ', array_keys( $uploads ) ), $facts, array_merge( ...array_values( $uploads ) ), array(), array_keys( $uploads ) );
		}
	}

	/**
	 * Services and cookies.
	 *
	 * @return void
	 */
	private function services(): void {
		$consent = Plugin::module( 'consent' );
		$names   = array(
			'necessary'  => __( 'Necessary', 'liteforge-site-tools' ),
			'functional' => __( 'Functional', 'liteforge-site-tools' ),
			'analytics'  => __( 'Analytics', 'liteforge-site-tools' ),
			'marketing'  => __( 'Marketing', 'liteforge-site-tools' ),
		);
		if ( $consent instanceof Consent ) {
			$connections = Plugin::module( 'connections' );
			$gtm         = Plugin::module( 'gtm' );
			$blocked     = $connections instanceof Connections ? Front::blocker() : '';
			$loads_gtm   = $gtm instanceof Gtm && ! empty( $gtm->diagnostics()['loads'] );
			foreach ( $consent->services() as $service ) {
				// Forms are listed as forms.
				if ( 'lfst-forms' === $service['id'] ) {
					continue;
				}
				$service['provider'] = wp_specialchars_decode( $service['provider'], ENT_QUOTES );
				$is_tag = str_starts_with( $service['id'], 'connection-' );
				$is_gtm = str_starts_with( $service['id'], 'gtm-' );
				$place  = $is_tag && $connections ? $connections : ( $is_gtm && $gtm ? $gtm : $consent );
				$runs   = ! ( $is_tag && '' !== $blocked ) && ! ( $is_gtm && ! $loads_gtm );
				$before = $is_gtm && $gtm && 'before' === ( Settings::get( $gtm )['load_mode'] ?? '' );
				$this->add(
					'service',
					$service['id'],
					$service['name'],
					array(
						/* translators: 1: company, 2: category such as Analytics. */
						'' === $service['provider'] ? $names[ $service['category'] ] . '.' : sprintf( __( 'From %1$s. Category: %2$s.', 'liteforge-site-tools' ), $service['provider'], $names[ $service['category'] ] ),
						/* translators: %s: cookie names. */
						$service['cookies'] ? sprintf( __( 'Cookies: %s.', 'liteforge-site-tools' ), implode( ', ', $service['cookies'] ) ) : __( 'No cookies are listed for it.', 'liteforge-site-tools' ),
						$before ? __( 'It is loaded before the visitor has chosen.', 'liteforge-site-tools' ) : '',
						/* translators: %s: reason. */
						$is_tag && ! $runs ? sprintf( __( 'It is set up but does not run now. %s', 'liteforge-site-tools' ), $blocked ) : '',
						$is_gtm && ! $runs ? __( 'It is set up but does not run now. Its own screen says why.', 'liteforge-site-tools' ) : '',
					),
					array( Sources::module_place( $place ) ),
					array(
						'runs'   => $runs,
						'before' => $before,
					) + $service,
					array( $service['category'], $service['cookies'], $runs, $before, str_starts_with( $service['id'], 'custom-' ) ? $service['name'] : '' )
				);
				if ( $is_gtm ) {
					$this->unknown['gtm'] = __( 'Which tags are inside your Google Tag Manager container. Look in Tag Manager, and name each one in the policies.', 'liteforge-site-tools' );
				}
			}
		}
		$cookie = function ( string $id, string $title, array $cookies, string $purpose, string $duration, array $where ): void {
			$this->add(
				'service',
				$id,
				$title,
				array(
					$purpose,
					/* translators: %s: cookie names. */
					sprintf( __( 'Cookies: %s.', 'liteforge-site-tools' ), implode( ', ', $cookies ) ),
				),
				$where,
				array(
					'runs'     => true,
					'before'   => false,
					'id'       => $id,
					'name'     => $title,
					'provider' => self::site_name(),
					'category' => 'necessary',
					'purpose'  => $purpose,
					'cookies'  => $cookies,
					'duration' => $duration,
				)
			);
		};
		$cookie( 'WordPress', __( 'Signing in', 'liteforge-site-tools' ), array( 'wordpress_test_cookie', 'wordpress_logged_in_*', 'wordpress_sec_*', 'wp-settings-*' ), __( 'Keeps people signed in who have an account. Not set for other visitors.', 'liteforge-site-tools' ), __( 'Until the browser is closed, or 14 days with “Remember me”. Screen settings: 1 year.', 'liteforge-site-tools' ), array( Sources::screen_place( __( 'Part of WordPress', 'liteforge-site-tools' ), 'users.php' ) ) );
		$security = Plugin::module( 'security' );
		if ( $security instanceof Security && Plugin::is_enabled( 'security' ) && Security::settings()['login_limit'] ) {
			$cookie( 'security', __( 'Sign-in protection', 'liteforge-site-tools' ), array( 'lfst_device' ), __( 'Recognizes a browser that has signed in before. Not set for other visitors.', 'liteforge-site-tools' ), self::days( 180 ), array( Sources::module_place( $security ) ) );
		}
		if ( $this->commented_posts() && get_option( 'show_comments_cookies_opt_in' ) ) {
			$cookie( 'comments', __( 'Comment details', 'liteforge-site-tools' ), array( 'comment_author_*', 'comment_author_email_*', 'comment_author_url_*' ), __( 'Fills in the name and email address for the next comment. Set only when the person ticks the box.', 'liteforge-site-tools' ), self::days( (int) floor( apply_filters( 'comment_cookie_lifetime', 30000000 ) / DAY_IN_SECONDS ) ), array( Sources::screen_place( __( 'Settings, Discussion', 'liteforge-site-tools' ), 'options-discussion.php' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
		}
	}

	/**
	 * Number of published posts that accept comments.
	 *
	 * @return int
	 */
	private function commented_posts(): int {
		global $wpdb;
		$types = array_filter( get_post_types_by_support( 'comments' ), 'is_post_type_viewable' );
		if ( ! $types ) {
			return 0;
		}
		$slots = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND comment_status = 'open' AND post_type IN ({$slots})", array_values( $types ) ) );
	}

	/**
	 * Comments and accounts.
	 *
	 * @return void
	 */
	private function people(): void {
		$open = $this->commented_posts();
		if ( $open ) {
			$avatars = (bool) get_option( 'show_avatars' );
			$akismet = Form_Scan::is_active( 'akismet/akismet.php' );
			$this->add(
				'comments',
				'open',
				__( 'Visitors can comment', 'liteforge-site-tools' ),
				array(
					/* translators: %s: number of posts. */
					sprintf( _n( 'Open on %s published page or post.', 'Open on %s published pages and posts.', $open, 'liteforge-site-tools' ), number_format_i18n( $open ) ),
					__( 'WordPress stores the name, email address, network address and browser name with each comment until you delete it.', 'liteforge-site-tools' ),
					$avatars ? __( 'Pictures next to comments come from Gravatar, which receives a scrambled form of the email address.', 'liteforge-site-tools' ) : '',
					$akismet ? __( 'Akismet checks comments for spam.', 'liteforge-site-tools' ) : '',
				),
				array( Sources::screen_place( __( 'Settings, Discussion', 'liteforge-site-tools' ), 'options-discussion.php' ) ),
				array(
					'avatars' => $avatars,
					'akismet' => $akismet,
				),
				array( $avatars, $akismet )
			);
		}
		if ( get_option( 'users_can_register' ) ) {
			$this->add( 'accounts', 'WordPress', __( 'Anyone can register', 'liteforge-site-tools' ), array( __( 'WordPress stores the user name, email address and profile until the account is deleted.', 'liteforge-site-tools' ) ), array( Sources::screen_place( __( 'Settings, General', 'liteforge-site-tools' ), 'options-general.php' ) ) );
		}
	}

	/**
	 * Shops and payment plugins.
	 *
	 * @return void
	 */
	private function shop(): void {
		$plugins = Sources::screen_place( __( 'Plugins', 'liteforge-site-tools' ), 'plugins.php' );
		foreach ( self::shops() as $file => $name ) {
			if ( ! Form_Scan::is_active( $file ) ) {
				continue;
			}
			$this->add( 'shop', dirname( $file ), $name, array( __( 'Takes orders or payments. Which payment services it uses is not read here.', 'liteforge-site-tools' ) ), array( $plugins ) );
			/* translators: %s: name of a plugin. */
			$this->unknown[ 'shop:' . $file ] = sprintf( __( 'Which payment services and cookies %s uses, and how long it keeps orders. Look in its settings.', 'liteforge-site-tools' ), $name );
			if ( 'WooCommerce' === $name && ( 'yes' === get_option( 'woocommerce_enable_myaccount_registration' ) || 'yes' === get_option( 'woocommerce_enable_signup_and_login_from_checkout' ) ) ) {
				$this->add( 'accounts', 'woocommerce', __( 'Customers can make an account', 'liteforge-site-tools' ), array(), array( Sources::screen_place( 'WooCommerce', 'admin.php?page=wc-settings&tab=account' ) ) );
			}
		}
	}

	/**
	 * Shop and payment plugins by main file.
	 *
	 * @return array<string, string>
	 */
	private static function shops(): array {
		return array(
			'woocommerce/woocommerce.php'                       => 'WooCommerce',
			'easy-digital-downloads/easy-digital-downloads.php' => 'Easy Digital Downloads',
			'easy-digital-downloads-pro/easy-digital-downloads.php' => 'Easy Digital Downloads Pro',
			'surecart/surecart.php'                             => 'SureCart',
			'stripe-payments/accept-stripe-payments.php'        => 'Accept Stripe Payments',
			'wp-simple-pay/simple-pay.php'                      => 'WP Simple Pay',
			'stripe/stripe-checkout.php'                        => 'WP Simple Pay',
			'give/give.php'                                     => 'GiveWP',
		);
	}

	/**
	 * Mail server, mail log and copies of backups.
	 *
	 * @return void
	 */
	private function mail(): void {
		$mail = Plugin::module( 'mail' );
		if ( $mail instanceof Mail && Plugin::is_enabled( 'mail' ) ) {
			$settings = Mail::settings();
			if ( $settings['smtp'] && '' !== $settings['host'] ) {
				/* translators: %s: name of a mail server. */
				$this->add( 'connect', 'smtp', sprintf( __( 'Mail server %s', 'liteforge-site-tools' ), $settings['host'] ), array( __( 'All email from this site passes through it, including form messages.', 'liteforge-site-tools' ) ), array( Sources::module_place( $mail ) ), array( 'name' => $settings['host'] ), $settings['host'] );
			}
			if ( $settings['log'] ) {
				/* translators: %s: period, such as 30 days. */
				$this->add( 'mail_log', 'liteforge', __( 'Sent email is logged', 'liteforge-site-tools' ), array( sprintf( __( 'Keeps the time, the subject and a shortened recipient for %s. The text is not kept.', 'liteforge-site-tools' ), self::days( (int) $settings['log_days'] ) ) ), array( Sources::module_place( $mail ) ), array( 'days' => (int) $settings['log_days'] ), $settings['log_days'] );
			}
		}
		$backups = Plugin::module( 'backups' );
		if ( $backups && Plugin::is_enabled( 'backups' ) && class_exists( Offsite::class ) ) {
			foreach ( Offsite::ready() as $id => $place ) {
				$this->add( 'connect', 'backup-' . $id, $place->title(), array( __( 'Receives copies of backups, which hold everything stored on this site.', 'liteforge-site-tools' ) ), array( Sources::module_place( $backups ) ), array( 'name' => $place->title() ), $id );
			}
		}
	}

	/**
	 * Active plugins that this screen does not know.
	 *
	 * @return void
	 */
	private function plugins(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$known = array_merge( Form_Scan::plugins(), array_keys( self::shops() ), array( 'liteforge-site-tools/liteforge-site-tools.php', 'kadence-blocks/kadence-blocks.php', 'akismet/akismet.php' ) );
		$names = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( Form_Scan::is_active( $file ) && ! in_array( $file, $known, true ) ) {
				$names[] = $data['Name'];
				$this->add( 'plugin', $file, $data['Name'], array( __( 'This screen does not know what this plugin does with personal data.', 'liteforge-site-tools' ) ), array( Sources::screen_place( __( 'Plugins', 'liteforge-site-tools' ), 'plugins.php' ) ) );
			}
		}
		if ( $names ) {
			/* translators: %s: names of plugins. */
			$this->unknown['plugins'] = sprintf( __( 'What these plugins collect and which cookies they set: %s. Look in their settings or ask their makers.', 'liteforge-site-tools' ), implode( ', ', $names ) );
		}
	}

	/**
	 * Lists what no scan of WordPress can tell.
	 *
	 * @param bool $cut Whether part of the content was not read.
	 * @return void
	 */
	private function unknowns( bool $cut ): void {
		if ( $cut ) {
			/* translators: %s: number of pages. */
			$this->unknown['cut'] = sprintf( __( 'What is on the rest of your pages. Only the first %s pages with forms or embeds were read.', 'liteforge-site-tools' ), number_format_i18n( Sources::LIMIT ) );
		}
		if ( null === Answers::value( 'hosting' ) ) {
			$this->unknown['hosting'] = __( 'Who hosts the site, and how long the server keeps logs with network addresses. Your hosting company can tell you.', 'liteforge-site-tools' );
		}
		if ( $this->findings( 'embed' ) ) {
			$this->unknown['embeds'] = __( 'Which cookies the content from other websites sets. Their own policies say so.', 'liteforge-site-tools' );
		}
		$this->unknown['mailbox']  = __( 'What happens to messages after they reach your mailbox, and who can read it.', 'liteforge-site-tools' );
		$this->unknown['theme']    = __( 'Fonts, scripts and cookies that a theme, a plugin or your hosting adds by itself. Open the site in a private browser window and look at its cookies and network requests.', 'liteforge-site-tools' );
		$this->unknown['transfer'] = __( 'In which countries the companies you use keep the data.', 'liteforge-site-tools' );
		$this->unknown['grounds']  = __( 'The legal ground for each use of data. Some laws want it named, and it is not something a website can tell.', 'liteforge-site-tools' );
	}
}
