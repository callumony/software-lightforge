<?php
/**
 * Builds the graph for one page.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Combines site settings, post type rules and page overrides into one graph.
 */
final class Builder {

	/** Types that a rule or a page can add, in output order. */
	private const PAGE_TYPES = array( 'Article', 'Product', 'LocalBusiness', 'Person', 'Organization' );

	/**
	 * Items collected so far.
	 *
	 * @var Graph
	 */
	private Graph $graph;

	/**
	 * Identifiers that references can point to.
	 *
	 * @var array<string, string>
	 */
	private array $refs = array();

	/**
	 * Type mapped to the tool that already outputs it.
	 *
	 * @var array<string, string>
	 */
	private array $owners;

	/**
	 * Problems found.
	 *
	 * @var array<int, array<string, string>>
	 */
	private array $issues = array();

	/**
	 * What happened to each type: printed, owned or held.
	 *
	 * @var array<string, string>
	 */
	private array $states = array();

	/**
	 * Prepares a build.
	 *
	 * @param Context              $context   Page being described.
	 * @param array<string, mixed> $settings  Module settings.
	 * @param array<string, mixed> $overrides Page overrides keyed by type.
	 */
	public function __construct( private Context $context, private array $settings, private array $overrides ) {
		$this->graph  = new Graph();
		$this->owners = Providers::owners( $context, $settings );
	}

	/**
	 * Builds the graph.
	 *
	 * @return array{nodes: array<int, array<string, mixed>>, issues: array<int, array<string, string>>, owners: array<string, string>, states: array<string, string>}
	 */
	public function build(): array {
		$home       = Context::home_url();
		$this->refs = array(
			'website' => $home . '#website',
			'webpage' => $this->context->url . '#webpage',
		);
		$this->entities();
		$this->website();
		if ( 'search' !== $this->context->kind ) {
			$trail = $this->breadcrumbs();
			$this->webpage( $trail );
			foreach ( self::PAGE_TYPES as $type ) {
				$this->page_type( $type );
			}
			$this->faq();
		}
		$bases = array( $home, $this->context->url );
		$nodes = $this->graph->nodes( $bases );
		/**
		 * Filters the items in the structured data graph. Items that share an "@id" are merged afterwards, and an empty list prints nothing.
		 *
		 * @param array   $nodes   Items, each with "@type" and "@id".
		 * @param Context $context Page being described.
		 */
		$filtered = apply_filters( 'lfst_schema_graph', $nodes, $this->context );
		if ( $filtered !== $nodes ) {
			$graph = new Graph();
			foreach ( is_array( $filtered ) ? $filtered : array() as $node ) {
				if ( is_array( $node ) && $node ) {
					$graph->add( $node );
				}
			}
			$nodes = $graph->nodes( $bases );
		}
		return array(
			'nodes'  => $nodes,
			'issues' => $this->issues,
			'owners' => $this->owners,
			'states' => $this->states,
		);
	}

	/**
	 * Resolves one item and records its problems.
	 *
	 * @param string               $type    Type key.
	 * @param array<string, mixed> $fields  Stored fields.
	 * @param Context              $context Page that dynamic values are read from.
	 * @param bool                 $report  Whether to record problems.
	 * @return array<string, mixed>|null Null when the item lacks something it needs.
	 */
	private function resolve( string $type, array $fields, Context $context, bool $report = true ): ?array {
		$resolver = new Fields( $context, $this->refs );
		$props    = $resolver->group( Fields::rules()['types'][ $type ], $fields, $type );
		if ( $report ) {
			$this->issues = array_merge( $this->issues, $resolver->issues );
		}
		return $props;
	}

	/**
	 * Adds the organizations, businesses and people that describe the whole site.
	 *
	 * @return void
	 */
	private function entities(): void {
		$rules    = Fields::rules()['types'];
		$home     = Context::home_url();
		$site     = new Context( 'front', $home, Context::plain( get_bloginfo( 'name' ) ) );
		$entities = array();
		foreach ( $this->settings['entities'] as $entity ) {
			$fields   = array_merge( $rules[ $entity['type'] ]['defaults'], Fields::clean( $rules[ $entity['type'] ]['fields'], $entity['fields'] ?? array() ) );
			$override = 'Person' === $entity['type'] ? null : $this->site_override( $entity['type'] );
			$full     = 'site' === ( $entity['scope'] ?? 'front' ) || 'front' === $this->context->kind || null !== $override;
			$name     = isset( $fields['name'] ) ? ( new Fields( $site, array() ) )->group( array( 'fields' => array( 'name' => $rules[ $entity['type'] ]['fields']['name'] ) ), array( 'name' => $fields['name'] ), $entity['type'] )['name'] ?? '' : '';

			// A business and an organization with the same name are one thing, so they share an identifier.
			$family = 'Person' === $entity['type'] ? 'Person ' : 'Organization ';
			$key    = $family . strtolower( $name );
			$id     = '' !== $name && isset( $entities[ $key ] ) ? $entities[ $key ]['id'] : $home . '#' . $entity['id'];

			$this->refs[ $entity['id'] ] = $id;
			$this->refs['identity']    ??= $id;
			$entities[ isset( $entities[ $key ] ) ? $entity['id'] : $key ] = array(
				'id'      => $id,
				'type'    => $entity['type'],
				'subtype' => $override['subtype'] ?? '' ?: ( $entity['subtype'] ?? '' ?: $entity['type'] ),
				'fields'  => array_merge( $fields, $override['fields'] ?? array() ),
				'full'    => $full,
			);
		}
		foreach ( $entities as $entity ) {
			// The short form of a business is a plain organization, which another tool may already print.
			if ( isset( $this->owners[ $entity['type'] ] ) || ( ! $entity['full'] && 'LocalBusiness' === $entity['type'] && isset( $this->owners['Organization'] ) ) ) {
				$this->states[ $entity['type'] ] = 'owned';
				continue;
			}
			$props = $this->resolve( $entity['type'], $entity['fields'], $site, $entity['full'] );
			if ( null === $props ) {
				$this->states[ $entity['type'] ] = 'held';
				continue;
			}
			$type = $entity['subtype'];
			if ( ! $entity['full'] ) {
				$props = array_intersect_key( $props, array_flip( array( 'name', 'url', 'logo', 'image' ) ) );
				$type  = 'LocalBusiness' === $entity['type'] ? 'Organization' : $type;
			}
			$this->states[ $entity['type'] ] = 'printed';
			$this->graph->add(
				array(
					'@type' => $type,
					'@id'   => $entity['id'],
				) + $props
			);
		}
	}

	/**
	 * Page override that adjusts a site-wide organization or business instead of describing a new one.
	 *
	 * @param string $type Type key.
	 * @return array<string, mixed>|null
	 */
	private function site_override( string $type ): ?array {
		$override = $this->override( $type );
		if ( 'on' !== $override['mode'] || $this->rule( $type ) || isset( $override['fields']['name'] ) || ! in_array( $type, array_column( $this->settings['entities'], 'type' ), true ) ) {
			return null;
		}
		return $override;
	}

	/**
	 * Adds the website item.
	 *
	 * @return void
	 */
	private function website(): void {
		if ( isset( $this->owners['WebSite'] ) ) {
			$this->states['WebSite'] = 'owned';
			return;
		}
		$rules = Fields::rules()['types']['WebSite'];
		$props = $this->resolve( 'WebSite', array_merge( $rules['defaults'], Fields::clean( $rules['fields'], $this->settings['website'] ) ), $this->context, 'front' === $this->context->kind );

		$this->states['WebSite'] = $props ? 'printed' : 'held';
		if ( $props ) {
			$this->graph->add(
				array(
					'@type' => 'WebSite',
					'@id'   => $this->refs['website'],
				) + $props
			);
		}
	}

	/**
	 * Adds the breadcrumb trail.
	 *
	 * @return bool Whether a trail was added.
	 */
	private function breadcrumbs(): bool {
		$override = $this->override( 'BreadcrumbList' );
		if ( 'off' === $override['mode'] || ( ! $this->settings['breadcrumbs'] && 'on' !== $override['mode'] ) || 'front' === $this->context->kind ) {
			return false;
		}
		if ( isset( $this->owners['BreadcrumbList'] ) ) {
			$this->states['BreadcrumbList'] = 'owned';
			return false;
		}
		$props = $this->resolve( 'BreadcrumbList', $override['fields'], $this->context );
		$items = $props['itemListElement'] ?? array();
		if ( ! $items ) {
			foreach ( $this->trail() as $item ) {
				$items[] = array(
					'name' => $item['label'],
					'item' => $item['url'],
				);
			}
		}
		if ( count( $items ) < 2 ) {
			$this->states['BreadcrumbList'] = 'held';
			$this->issue( 'warning', 'too_few', 'BreadcrumbList', __( 'Breadcrumbs need at least two items, so none are printed.', 'liteforge-site-tools' ) );
			return false;
		}
		$list = array();
		foreach ( $items as $index => $item ) {
			$list[] = array_filter(
				array(
					'@type'    => 'ListItem',
					'position' => $index + 1,
					'name'     => $item['name'],
					'item'     => $item['item'],
				)
			);
		}
		$this->states['BreadcrumbList'] = 'printed';
		$this->graph->add(
			array(
				'@type'           => 'BreadcrumbList',
				'@id'             => $this->context->url . '#breadcrumb',
				'itemListElement' => $list,
			)
		);
		return true;
	}

	/**
	 * Path from the home page to this page.
	 *
	 * @return array<int, array{label: string, url: string}>
	 */
	private function trail(): array {
		$file = LFST_DIR . 'modules/seo/breadcrumbs.php';
		if ( is_file( $file ) ) {
			// The SEO module may be switched off. These functions add no hooks.
			require_once $file;
			$trail = \Liteforge\SiteTools\Seo\breadcrumb_trail( $this->context->post );
			$last  = count( $trail ) - 1;
			// Only the last item may lack an address.
			return array_values( array_filter( $trail, static fn( $item, $index ) => '' !== $item['label'] && ( '' !== $item['url'] || $index === $last ), ARRAY_FILTER_USE_BOTH ) );
		}
		$items = array( array( __( 'Home', 'liteforge-site-tools' ), Context::home_url() ) );
		$post  = $this->context->post;
		if ( $post && 'post' !== $post->post_type ) {
			$archive = get_post_type_archive_link( $post->post_type );
			if ( $archive ) {
				$items[] = array( Context::plain( get_post_type_object( $post->post_type )->labels->name ), $archive );
			}
		} elseif ( $post && 'page' === get_option( 'show_on_front' ) && get_option( 'page_for_posts' ) ) {
			$blog    = (int) get_option( 'page_for_posts' );
			$items[] = array( Context::plain( get_the_title( $blog ) ), (string) get_permalink( $blog ) );
		}
		foreach ( $post ? array_reverse( get_post_ancestors( $post ) ) : array() as $id ) {
			if ( is_post_publicly_viewable( $id ) ) {
				$items[] = array( Context::plain( get_the_title( $id ) ), (string) get_permalink( $id ) );
			}
		}
		$items[] = array( $this->context->title, $this->context->url );
		return array_map(
			static fn( array $item ) => array(
				'label' => $item[0],
				'url'   => $item[1],
			),
			array_values( array_filter( $items, static fn( array $item ) => '' !== $item[0] ) )
		);
	}

	/**
	 * Adds the page item and connects it to the site.
	 *
	 * @param bool $trail Whether the page has breadcrumbs in the graph.
	 * @return void
	 */
	private function webpage( bool $trail ): void {
		$override = $this->override( 'WebPage' );
		if ( 'off' === $override['mode'] ) {
			return;
		}
		if ( isset( $this->owners['WebPage'] ) ) {
			$this->states['WebPage'] = 'owned';
			return;
		}
		$rule    = $this->rule( 'WebPage' );
		$props   = $this->resolve( 'WebPage', $this->fields( 'WebPage', $rule, $override ), $this->context );
		$subtype = $override['subtype'] ?: ( $rule['subtype'] ?? '' ) ?: ( 'archive' === $this->context->kind ? 'CollectionPage' : 'WebPage' );

		$this->states['WebPage'] = $props ? 'printed' : 'held';
		if ( ! $props ) {
			return;
		}
		$node = array(
			'@type' => $subtype,
			'@id'   => $this->refs['webpage'],
		) + $props + array( 'isPartOf' => array( '@id' => $this->refs['website'] ) );
		if ( $trail ) {
			$node['breadcrumb'] = array( '@id' => $this->context->url . '#breadcrumb' );
		}
		if ( 'front' === $this->context->kind && isset( $this->refs['identity'] ) ) {
			$node['about'] = array( '@id' => $this->refs['identity'] );
		}
		$this->graph->add( $node );
	}

	/**
	 * Adds an item of a type that a rule or this page asks for.
	 *
	 * @param string $type Type key.
	 * @return void
	 */
	private function page_type( string $type ): void {
		$override = $this->override( $type );
		$rule     = $this->rule( $type );
		if ( 'off' === $override['mode'] || ( ! $rule && 'on' !== $override['mode'] ) || ! $this->context->has_public_content() || null !== $this->site_override( $type ) ) {
			return;
		}
		if ( isset( $this->owners[ $type ] ) ) {
			$this->states[ $type ] = 'owned';
			return;
		}
		$props = $this->resolve( $type, $this->fields( $type, $rule, $override ), $this->context );
		if ( ! $props ) {
			$this->states[ $type ] = 'held';
			return;
		}
		$organization = in_array( $type, array( 'Organization', 'LocalBusiness' ), true );
		$same         = $organization ? $this->graph->organization_named( $props['name'] ) : null;
		$node         = array(
			'@type' => $override['subtype'] ?: ( $rule['subtype'] ?? '' ) ?: $type,
			'@id'   => $same ?? $this->context->url . '#' . strtolower( $type ),
		) + $props;
		if ( 'Article' === $type ) {
			$node['isPartOf'] = array( '@id' => $this->refs['webpage'] );
		}
		if ( ! $organization ) {
			$node['mainEntityOfPage'] = array( '@id' => $this->refs['webpage'] );
		}
		$this->states[ $type ] = 'printed';
		$this->graph->add( $node );
	}

	/**
	 * Adds questions and answers from accordions and from the page settings.
	 *
	 * @return void
	 */
	private function faq(): void {
		$override = $this->override( 'FAQPage' );
		$rule     = $this->rule( 'FAQPage' );
		$asked    = $rule || 'on' === $override['mode'];
		if ( 'off' === $override['mode'] || ( ! $asked && 'off' === $this->settings['faq'] ) || ! $this->context->has_public_content() ) {
			return;
		}
		$content  = $this->context->post->post_content;
		$takeover = $this->settings['replaceKadenceFaq'] && Providers::kadence_faq( $content );
		$items    = Faq::find( $content, 'questions' === $this->settings['faq'] && ! $asked && ! $takeover );
		$props    = $this->resolve( 'FAQPage', array_merge( $rule['fields'] ?? array(), $override['fields'] ), $this->context );
		$items    = array_column( array_merge( $props['mainEntity'] ?? array(), $items ), null, 'name' );
		if ( isset( $this->owners['FAQPage'] ) ) {
			if ( $items || 'Kadence Accordion' === $this->owners['FAQPage'] ) {
				$this->states['FAQPage'] = 'owned';
			}
			return;
		}
		if ( ! $items ) {
			if ( $asked ) {
				$this->states['FAQPage'] = 'held';
				$this->issue( 'error', 'missing', 'FAQPage', __( 'No questions with answers were found. Add an accordion or details block to the page, or enter questions here.', 'liteforge-site-tools' ) );
			}
			return;
		}
		$questions = array();
		foreach ( array_values( $items ) as $item ) {
			$questions[] = array(
				'@type'          => 'Question',
				'name'           => $item['name'],
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $item['answer'],
				),
			);
		}
		$this->states['FAQPage'] = 'printed';
		$this->graph->add(
			array(
				'@type'      => 'FAQPage',
				'@id'        => $this->graph->has( $this->refs['webpage'] ) ? $this->refs['webpage'] : $this->context->url . '#faqpage',
				'mainEntity' => $questions,
			)
		);
	}

	/**
	 * Fields for a page item: type defaults, then the post type rule, then this page.
	 *
	 * @param string                    $type     Type key.
	 * @param array<string, mixed>|null $rule     Matching rule.
	 * @param array<string, mixed>      $override Page override.
	 * @return array<string, array<string, mixed>>
	 */
	private function fields( string $type, ?array $rule, array $override ): array {
		$definition = Fields::rules()['types'][ $type ];
		return array_merge( $definition['page'] ?? $definition['defaults'] ?? array(), $rule['fields'] ?? array(), $override['fields'] );
	}

	/**
	 * Rule that assigns a type to this page's post type.
	 *
	 * @param string $type Type key.
	 * @return array<string, mixed>|null
	 */
	private function rule( string $type ): ?array {
		foreach ( $this->settings['rules'] as $rule ) {
			if ( $this->context->post && $type === $rule['type'] && $this->context->post->post_type === $rule['postType'] ) {
				$rule['fields'] = Fields::clean( Fields::rules()['types'][ $type ]['fields'], $rule['fields'] ?? array() );
				return $rule;
			}
		}
		return null;
	}

	/**
	 * This page's choice for a type.
	 *
	 * @param string $type Type key.
	 * @return array{mode: string, subtype: string, fields: array<string, mixed>}
	 */
	private function override( string $type ): array {
		$stored = $this->overrides[ $type ] ?? array();
		return array(
			'mode'    => $stored['mode'] ?? '',
			'subtype' => $stored['subtype'] ?? '',
			'fields'  => Fields::clean( Fields::rules()['types'][ $type ]['fields'], $stored['fields'] ?? array() ),
		);
	}

	/**
	 * Records a problem with a whole item.
	 *
	 * @param string $level   One of error, warning, recommendation.
	 * @param string $code    Machine-readable reason.
	 * @param string $type    Type key.
	 * @param string $message Message for the editor.
	 * @return void
	 */
	private function issue( string $level, string $code, string $type, string $message ): void {
		$this->issues[] = compact( 'level', 'code', 'type', 'message' ) + array( 'field' => '' );
	}
}
