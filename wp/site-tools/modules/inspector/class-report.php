<?php
/**
 * Prepares what the browser needs to explain the page.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Inspector;

defined( 'ABSPATH' ) || exit;

/**
 * Collects records, places, owners and stylesheets into one list for the script.
 */
final class Report {

	/**
	 * Creates the report.
	 *
	 * @param Owners   $owners   Owner lookup.
	 * @param Sources  $sources  Places.
	 * @param Types    $types    Block types.
	 * @param Recorder $recorder Recorder.
	 */
	public function __construct( private Owners $owners, private Sources $sources, private Types $types, private Recorder $recorder ) {}

	/**
	 * Everything the script needs.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		$result = $this->recorder->result();
		$data   = array(
			'records' => (object) $result['records'],
			'loose'   => $result['loose'],
			'full'    => $result['full'],
			'page'    => $this->page( $result['file'] ),
			'styles'  => (object) $this->styles(),
			'places'  => $this->sources->all(),
			'types'   => (object) $this->types->all(),
			'known'   => $this->owners->for_browser(),
			'urls'    => array(
				'off'    => Access::url( false, Access::current_url() ),
				'media'  => admin_url( 'post.php?action=edit&post=' ),
				'styles' => wp_is_block_theme() ? add_query_arg( 'p', rawurlencode( '/styles' ), admin_url( 'site-editor.php' ) ) : '',
				'css'    => wp_is_block_theme() ? '' : add_query_arg( 'autofocus[section]', 'custom_css', admin_url( 'customize.php' ) ),
			),
		);
		// Last, because the parts above add to it.
		$data['owners'] = $this->owners->all();
		return $data;
	}

	/**
	 * The page being shown.
	 *
	 * @param string $file Full path of its PHP template, or an empty string.
	 * @return array<string, mixed>
	 */
	private function page( string $file ): array {
		$page = array(
			'label' => Sources::text( wp_get_document_title() ),
			'edit'  => '',
		);
		$item = get_queried_object();
		if ( $item instanceof \WP_Post ) {
			$page = array(
				'label' => Sources::text( get_the_title( $item ) ),
				'edit'  => (string) get_edit_post_link( $item, 'raw' ),
			);
		} elseif ( $item instanceof \WP_Term ) {
			$page = array(
				'label' => Sources::text( $item->name ),
				'edit'  => (string) get_edit_term_link( $item ),
			);
		}
		return '' === $file ? $page : array_merge( $page, $this->owners->of_file( $file ) );
	}

	/**
	 * Owner and file of every stylesheet WordPress printed, keyed by handle.
	 *
	 * @return array<string, array{o: int|null, f: string}>
	 */
	private function styles(): array {
		$styles = array();
		$sheets = wp_styles();
		foreach ( array_unique( array_merge( $sheets->done, $sheets->queue ) ) as $handle ) {
			$item = $sheets->registered[ $handle ] ?? null;
			if ( ! $item ) {
				continue;
			}
			$src               = $item->src ? $item->src : ( $item->extra['inlined_src'] ?? '' );
			$styles[ $handle ] = is_string( $src ) && '' !== $src ? $this->owners->of_url( $src ) : $this->owners->of_file( (string) ( $item->extra['path'] ?? '' ) );
		}
		return $styles;
	}
}
