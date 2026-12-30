<?php
/**
 * Display tools for visitors.
 *
 * @package Liteforge\SiteTools
 */

namespace Liteforge\SiteTools\Accessibility;

defined( 'ABSPATH' ) || exit;

/**
 * A button and a panel in which visitors change how the site looks to them. Their choices stay in their own browser.
 */
final class Display {

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! Accessibility::settings()['tools'] ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( self::class, 'styles' ) );
		add_action( 'wp_head', array( self::class, 'script' ), 1 );
		add_action( 'wp_footer', array( self::class, 'panel' ), 5 );
		add_filter( 'lfst_consent_services', array( self::class, 'consent_services' ) );
	}

	/**
	 * Loads the styles. WordPress prints small style sheets inside the page, so this needs no request.
	 *
	 * @return void
	 */
	public static function styles(): void {
		$asset = require LFST_DIR . 'build/accessibility-display/view.asset.php';
		wp_enqueue_style( 'lfst-accessibility-display', LFST_URL . 'build/accessibility-display/style.css', array(), $asset['version'] );
		wp_style_add_data( 'lfst-accessibility-display', 'path', LFST_DIR . 'build/accessibility-display/style.css' );
	}

	/**
	 * Prints the script in the head, so that saved choices apply before the page is drawn.
	 *
	 * @return void
	 */
	public static function script(): void {
		// The checker looks at the page without anybody's choices. Its browser may hold those of the administrator.
		if ( Frame::is_active() ) {
			return;
		}
		ob_start();
		// The file is this feature's own built JavaScript and has no PHP in it, so including it prints it.
		include LFST_DIR . 'build/accessibility-display/view.js';
		wp_print_inline_script_tag( (string) ob_get_clean(), array( 'id' => 'lfst-accessibility-display-js' ) );
	}

	/**
	 * Prints the button and the panel. The style sheet hides both when the script does not run.
	 *
	 * @return void
	 */
	public static function panel(): void {
		$switches = array(
			'lines'     => __( 'More space between lines', 'liteforge-site-tools' ),
			'contrast'  => __( 'Stronger contrast', 'liteforge-site-tools' ),
			'underline' => __( 'Underline links', 'liteforge-site-tools' ),
			'focus'     => __( 'Highlight the selected link or button', 'liteforge-site-tools' ),
			'still'     => __( 'Stop movement', 'liteforge-site-tools' ),
			'images'    => __( 'Hide pictures', 'liteforge-site-tools' ),
		);
		$sizes    = array(
			''  => __( 'Normal', 'liteforge-site-tools' ),
			'1' => __( 'Larger', 'liteforge-site-tools' ),
			'2' => __( 'Much larger', 'liteforge-site-tools' ),
			'3' => __( 'Largest', 'liteforge-site-tools' ),
		);
		$start    = 'start' === Accessibility::settings()['tools_corner'] ? ' is-start' : '';
		?>
		<div class="lfst-display<?php echo esc_attr( $start ); ?>">
			<button type="button" class="lfst-display-button" popovertarget="lfst-display" aria-haspopup="dialog"><?php esc_html_e( 'Display options', 'liteforge-site-tools' ); ?></button>
			<div id="lfst-display" class="lfst-display-panel" popover role="dialog" aria-labelledby="lfst-display-title">
				<p id="lfst-display-title" class="lfst-display-title"><?php esc_html_e( 'Display options', 'liteforge-site-tools' ); ?></p>
				<label class="lfst-display-size"><?php esc_html_e( 'Size of text', 'liteforge-site-tools' ); ?>
					<select data-lfst-display="text">
						<?php foreach ( $sizes as $value => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $value ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<?php foreach ( $switches as $name => $label ) : ?>
					<label><input type="checkbox" value="1" data-lfst-display="<?php echo esc_attr( $name ); ?>"> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
				<p><?php esc_html_e( 'Your choices are saved only in this browser.', 'liteforge-site-tools' ); ?></p>
				<p class="lfst-display-actions">
					<button type="button" data-lfst-display-reset><?php esc_html_e( 'Reset', 'liteforge-site-tools' ); ?></button>
					<button type="button" popovertarget="lfst-display" popovertargetaction="hide"><?php esc_html_e( 'Close', 'liteforge-site-tools' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Lists the saved choices in the privacy settings and in generated policies.
	 *
	 * @param array $services Services registered so far.
	 * @return array
	 */
	public static function consent_services( $services ) {
		$services   = is_array( $services ) ? $services : array();
		$services[] = array(
			'id'       => 'lfst-display',
			'name'     => __( 'Display options', 'liteforge-site-tools' ),
			'provider' => get_bloginfo( 'name' ),
			'category' => 'necessary',
			'purpose'  => __( 'Remembers the display options you choose, such as larger text. They stay in your browser and are not sent anywhere.', 'liteforge-site-tools' ),
			'cookies'  => array( 'lfst-display' ),
			'duration' => __( 'Until you reset them or clear your browser data', 'liteforge-site-tools' ),
		);
		return $services;
	}
}
