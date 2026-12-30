<?php
/**
 * Banner and dialog markup, inert until the script clones it.
 *
 * @package Liteforge\SiteTools
 *
 * @var Consent  $this       Module.
 * @var string   $style      Colour custom properties.
 * @var string   $view       What to show: consent or notice.
 * @var string   $position   Banner position.
 * @var string   $policy     Policy URL or an empty string.
 * @var string[] $categories Categories to show.
 * @var array[]  $services   Services.
 * @var string[] $names      Category names.
 */

namespace Liteforge\SiteTools\Consent;

defined( 'ABSPATH' ) || exit;
?>
<noscript><style>.lfst-consent-open{display:none}</style></noscript>
<template id="lfst-consent-template">
<?php if ( 'notice' === $view ) : ?>
	<section class="lfst-consent-banner is-notice is-<?php echo esc_attr( $position ); ?>" aria-label="<?php esc_attr_e( 'Cookie notice', 'liteforge-site-tools' ); ?>" data-nosnippet style="<?php echo esc_attr( $style ); ?>">
		<p><?php echo nl2br( esc_html( $this->text( 'notice_text' ) ) ); ?>
		<?php if ( $policy ) : ?>
			<a href="<?php echo esc_url( $policy ); ?>"><?php esc_html_e( 'Read the policy', 'liteforge-site-tools' ); ?></a>
		<?php endif; ?>
		</p>
		<div class="lfst-consent-actions"><button type="button" data-lfst-consent-action="dismiss"><?php echo esc_html( $this->text( 'notice_label' ) ); ?></button></div>
	</section>
<?php else : ?>
	<section class="lfst-consent-banner is-<?php echo esc_attr( $position ); ?>" aria-labelledby="lfst-consent-title" data-nosnippet style="<?php echo esc_attr( $style ); ?>">
		<div class="lfst-consent-copy">
			<h2 id="lfst-consent-title"><?php echo esc_html( $this->text( 'banner_title' ) ); ?></h2>
			<p><?php echo nl2br( esc_html( $this->text( 'banner_text' ) ) ); ?>
			<?php if ( $policy ) : ?>
				<a href="<?php echo esc_url( $policy ); ?>"><?php esc_html_e( 'Read the policy', 'liteforge-site-tools' ); ?></a>
			<?php endif; ?>
			</p>
		</div>
		<div class="lfst-consent-actions">
			<button type="button" data-lfst-consent-action="accept"><?php echo esc_html( $this->text( 'accept_label' ) ); ?></button>
			<button type="button" data-lfst-consent-action="reject"><?php echo esc_html( $this->text( 'reject_label' ) ); ?></button>
			<button type="button" data-lfst-consent-action="customize" aria-haspopup="dialog"><?php echo esc_html( $this->text( 'customize_label' ) ); ?></button>
		</div>
	</section>
	<dialog class="lfst-consent-dialog" aria-labelledby="lfst-consent-dialog-title" data-nosnippet style="<?php echo esc_attr( $style ); ?>">
		<div class="lfst-consent-inner">
			<div class="lfst-consent-head">
				<h2 id="lfst-consent-dialog-title" tabindex="-1" autofocus><?php echo esc_html( $this->text( 'reopen_label' ) ); ?></h2>
				<button type="button" class="lfst-consent-close" data-lfst-consent-action="close" aria-label="<?php esc_attr_e( 'Close without saving', 'liteforge-site-tools' ); ?>"><span aria-hidden="true">&times;</span></button>
			</div>
			<?php foreach ( $categories as $category ) : ?>
				<?php
				$listed   = array_filter( $services, static fn( array $s ) => $s['category'] === $category );
				$input_id = "lfst-consent-{$category}";
				?>
				<div class="lfst-consent-category">
					<div class="lfst-consent-choice">
						<input type="checkbox" id="<?php echo esc_attr( $input_id ); ?>" value="<?php echo esc_attr( $category ); ?>" aria-describedby="<?php echo esc_attr( $input_id ); ?>-text" <?php echo 'necessary' === $category ? 'checked disabled' : ''; ?>>
						<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $names[ $category ] ); ?></label>
					</div>
					<div id="<?php echo esc_attr( $input_id ); ?>-text">
						<p><?php echo nl2br( esc_html( $this->text( "{$category}_text" ) ) ); ?></p>
						<?php if ( 'marketing' === $category ) : ?>
							<p data-lfst-consent-gpc hidden><strong><?php esc_html_e( 'Off because your browser sends a Global Privacy Control signal.', 'liteforge-site-tools' ); ?></strong></p>
						<?php endif; ?>
					</div>
					<?php if ( $listed ) : ?>
						<details>
							<?php /* translators: %d: number of services. */ ?>
							<summary><?php echo esc_html( sprintf( _n( '%d service', '%d services', count( $listed ), 'liteforge-site-tools' ), count( $listed ) ) ); ?><span class="lfst-consent-sr"> <?php echo esc_html( $names[ $category ] ); ?></span></summary>
							<ul>
								<?php foreach ( $listed as $service ) : ?>
									<li>
										<strong><?php echo esc_html( $service['name'] ); ?></strong><?php echo $service['provider'] ? esc_html( ' (' . $service['provider'] . ')' ) : ''; ?>
										<?php if ( $service['purpose'] ) : ?>
											<br><?php echo esc_html( $service['purpose'] ); ?>
										<?php endif; ?>
										<?php if ( $service['cookies'] ) : ?>
											<br><?php esc_html_e( 'Cookies:', 'liteforge-site-tools' ); ?> <code><?php echo esc_html( implode( ', ', $service['cookies'] ) ); ?></code>
										<?php endif; ?>
										<?php if ( $service['duration'] ) : ?>
											<br><?php esc_html_e( 'Kept for:', 'liteforge-site-tools' ); ?> <?php echo esc_html( $service['duration'] ); ?>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php elseif ( 'necessary' !== $category ) : ?>
						<p><?php esc_html_e( 'No services are listed here at the moment.', 'liteforge-site-tools' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			<div class="lfst-consent-actions">
				<button type="button" data-lfst-consent-action="save"><?php echo esc_html( $this->text( 'save_label' ) ); ?></button>
				<button type="button" data-lfst-consent-action="accept"><?php echo esc_html( $this->text( 'accept_label' ) ); ?></button>
				<button type="button" data-lfst-consent-action="reject"><?php echo esc_html( $this->text( 'reject_label' ) ); ?></button>
			</div>
		</div>
	</dialog>
<?php endif; ?>
</template>
