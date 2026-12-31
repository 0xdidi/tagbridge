<?php
/**
 * Built-in consent banner appearance editor.
 *
 * @package Tagbridge\Platform\Admin
 */

namespace Tagbridge\Platform\Admin;

use Tagbridge\Platform\Privacy\BannerSettings;

/** Render the appearance editor and load its isolated preview. */
final class BannerEditor {

	const ACTION = 'tagbridge_save_banner';

	/**
	 * Get the editor URL.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=tagbridge&view=banner' );
	}

	/** Load the same renderer used for visitors, plus editor controls. */
	public static function enqueue() {
		wp_enqueue_style( 'tagbridge-consent', TAGBRIDGE_URL . 'assets/css/consent.css', array(), TAGBRIDGE_VERSION );
		wp_enqueue_style( 'tagbridge-banner-editor', TAGBRIDGE_URL . 'assets/css/banner-editor.css', array( 'tagbridge-admin', 'tagbridge-consent' ), TAGBRIDGE_VERSION );
		wp_enqueue_script( 'tagbridge-consent', TAGBRIDGE_URL . 'assets/js/consent.js', array(), TAGBRIDGE_VERSION, true );
		wp_enqueue_script( 'tagbridge-banner-editor', TAGBRIDGE_URL . 'assets/js/banner-editor.js', array( 'tagbridge-consent' ), TAGBRIDGE_VERSION, true );
	}

	/**
	 * Render a select control.
	 *
	 * @param string $key Setting key.
	 * @param string $label Control label.
	 * @param array  $choices Values and labels.
	 * @param array  $settings Saved settings.
	 */
	private static function select( $key, $label, array $choices, array $settings ) {
		?>
		<label class="tagbridge-banner-field">
			<span><?php echo esc_html( $label ); ?></span>
			<select class="tagbridge-input" data-banner-field="<?php echo esc_attr( $key ); ?>" name="tagbridge_banner[<?php echo esc_attr( $key ); ?>]">
				<?php foreach ( $choices as $value => $name ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings[ $key ], $value ); ?>><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * Render a bounded integer control.
	 *
	 * @param string $key Setting key.
	 * @param string $label Control label.
	 * @param int    $min Minimum.
	 * @param int    $max Maximum.
	 * @param array  $settings Saved settings.
	 */
	private static function number( $key, $label, $min, $max, array $settings ) {
		?>
		<label class="tagbridge-banner-field">
			<span><?php echo esc_html( $label ); ?></span>
			<input class="tagbridge-input" type="number" min="<?php echo esc_attr( $min ); ?>" max="<?php echo esc_attr( $max ); ?>" step="1" data-banner-field="<?php echo esc_attr( $key ); ?>" name="tagbridge_banner[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $settings[ $key ] ); ?>" required>
		</label>
		<?php
	}

	/** Render the editor form. */
	public static function render() {
		$settings  = BannerSettings::all();
		$defaults  = BannerSettings::defaults();
		$strings   = BannerSettings::default_strings();
		$positions = array(
			'bottom-center' => __( 'Bottom center', 'tagbridge' ),
			'top-center'    => __( 'Top center', 'tagbridge' ),
			'bottom-left'   => __( 'Bottom left', 'tagbridge' ),
			'bottom-right'  => __( 'Bottom right', 'tagbridge' ),
			'top-left'      => __( 'Top left', 'tagbridge' ),
			'top-right'     => __( 'Top right', 'tagbridge' ),
			'center'        => __( 'Center', 'tagbridge' ),
		);
		$labels    = array(
			'title'       => __( 'Heading', 'tagbridge' ),
			'description' => __( 'Description', 'tagbridge' ),
			'essential'   => __( 'Essential storage notice', 'tagbridge' ),
			'accept'      => __( 'Accept button', 'tagbridge' ),
			'reject'      => __( 'Reject button', 'tagbridge' ),
			'customize'   => __( 'Customize button', 'tagbridge' ),
			'save'        => __( 'Save preferences button', 'tagbridge' ),
			'manage'      => __( 'Manage preferences button', 'tagbridge' ),
			'policy'      => __( 'Privacy policy link label', 'tagbridge' ),
			'functional'  => __( 'Functional category', 'tagbridge' ),
			'preferences' => __( 'Preferences category', 'tagbridge' ),
			'statistics'  => __( 'Analytics category', 'tagbridge' ),
			'marketing'   => __( 'Marketing category', 'tagbridge' ),
		);
		?>
		<div class="tagbridge-banner-heading">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=tagbridge&view=settings' ) ); ?>">&larr; <?php esc_html_e( 'Privacy & Settings', 'tagbridge' ); ?></a>
			<h2><?php esc_html_e( 'Consent banner', 'tagbridge' ); ?></h2>
			<p><?php esc_html_e( 'Customize the built-in banner to match your site. Changes here do not alter consent choices or external consent banners.', 'tagbridge' ); ?></p>
		</div>
		<form id="tagbridge-banner-editor" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-defaults="<?php echo esc_attr( wp_json_encode( $defaults ) ); ?>" data-strings="<?php echo esc_attr( wp_json_encode( $strings ) ); ?>" data-policy="<?php echo esc_attr( get_privacy_policy_url() ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION, 'tagbridge_nonce' ); ?>
			<div class="tagbridge-banner-save">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save banner', 'tagbridge' ); ?></button>
				<button type="button" class="button" data-banner-defaults><?php esc_html_e( 'Restore defaults', 'tagbridge' ); ?></button>
			</div>
			<div class="tagbridge-banner-grid">
				<div class="tagbridge-banner-controls">
					<section class="tagbridge-card tagbridge-banner-section">
						<h3><?php esc_html_e( 'Layout', 'tagbridge' ); ?></h3>
						<?php
						self::select(
							'layout',
							__( 'Banner style', 'tagbridge' ),
							array(
								'card'  => __( 'Floating card', 'tagbridge' ),
								'bar'   => __( 'Full-width bar', 'tagbridge' ),
								'modal' => __( 'Centered dialog', 'tagbridge' ),
							),
							$settings
						);
						self::select( 'position', __( 'Banner position', 'tagbridge' ), $positions, $settings );
						?>
						<p class="tagbridge-help"><?php esc_html_e( 'Dialogs are centered. Full-width bars use the top or bottom edge.', 'tagbridge' ); ?></p>
						<?php
						self::select( 'manage_position', __( 'Preferences button position', 'tagbridge' ), array_intersect_key( $positions, array_flip( array( 'top-left', 'top-right', 'bottom-left', 'bottom-right' ) ) ), $settings );
						self::number( 'width', __( 'Card or dialog width (px)', 'tagbridge' ), 320, 800, $settings );
						?>
					</section>
					<section class="tagbridge-card tagbridge-banner-section">
						<h3><?php esc_html_e( 'Appearance', 'tagbridge' ); ?></h3>
						<?php
						self::select(
							'theme',
							__( 'Color theme', 'tagbridge' ),
							array(
								'light'  => __( 'Light', 'tagbridge' ),
								'dark'   => __( 'Dark', 'tagbridge' ),
								'custom' => __( 'Custom colors', 'tagbridge' ),
							),
							$settings
						);
						?>
						<div data-banner-palette class="tagbridge-banner-colors">
							<?php
							foreach ( array(
								'background'   => __( 'Background', 'tagbridge' ),
								'text'         => __( 'Text color', 'tagbridge' ),
								'primary'      => __( 'Primary button', 'tagbridge' ),
								'primary_text' => __( 'Primary button text', 'tagbridge' ),
								'border'       => __( 'Border color', 'tagbridge' ),
							) as $key => $label ) :
								?>
								<label class="tagbridge-banner-color">
									<span><?php echo esc_html( $label ); ?></span>
									<input type="color" data-banner-field="<?php echo esc_attr( $key ); ?>" name="tagbridge_banner[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $settings[ $key ] ); ?>">
								</label>
							<?php endforeach; ?>
							<p class="tagbridge-help" data-banner-contrast hidden role="status"><?php esc_html_e( 'Some selected colors have low text contrast. Choose more contrasting colors for readable controls.', 'tagbridge' ); ?></p>
						</div>
						<?php
						self::select(
							'font',
							__( 'Typeface', 'tagbridge' ),
							array(
								'system'  => __( 'System font', 'tagbridge' ),
								'inherit' => __( 'Inherit site font', 'tagbridge' ),
							),
							$settings
						);
						?>
						<div class="tagbridge-banner-pair">
							<?php
							self::number( 'font_size', __( 'Font size (px)', 'tagbridge' ), 12, 20, $settings );
							self::number( 'radius', __( 'Corner radius (px)', 'tagbridge' ), 0, 24, $settings );
							self::number( 'button_radius', __( 'Button radius (px)', 'tagbridge' ), 0, 24, $settings );
							self::select(
								'shadow',
								__( 'Shadow', 'tagbridge' ),
								array(
									'subtle' => __( 'Subtle', 'tagbridge' ),
									'none'   => __( 'None', 'tagbridge' ),
								),
								$settings
							);
							?>
						</div>
					</section>
					<section class="tagbridge-card tagbridge-banner-section">
						<h3><?php esc_html_e( 'Text & links', 'tagbridge' ); ?></h3>
						<p class="tagbridge-help"><?php esc_html_e( 'Leave a field blank to use its translated default. Custom wording applies site-wide.', 'tagbridge' ); ?></p>
						<?php foreach ( $labels as $key => $label ) : ?>
							<label class="tagbridge-banner-field">
								<span><?php echo esc_html( $label ); ?></span>
								<?php if ( in_array( $key, array( 'description', 'essential' ), true ) ) : ?>
									<textarea class="tagbridge-input" rows="3" data-banner-string="<?php echo esc_attr( $key ); ?>" name="tagbridge_banner[strings][<?php echo esc_attr( $key ); ?>]" maxlength="<?php echo esc_attr( BannerSettings::text_limits()[ $key ] ); ?>" placeholder="<?php echo esc_attr( $strings[ $key ] ); ?>"><?php echo esc_textarea( $settings['strings'][ $key ] ?? '' ); ?></textarea>
								<?php else : ?>
									<input class="tagbridge-input" data-banner-string="<?php echo esc_attr( $key ); ?>" name="tagbridge_banner[strings][<?php echo esc_attr( $key ); ?>]" maxlength="<?php echo esc_attr( BannerSettings::text_limits()[ $key ] ); ?>" value="<?php echo esc_attr( $settings['strings'][ $key ] ?? '' ); ?>" placeholder="<?php echo esc_attr( $strings[ $key ] ); ?>">
								<?php endif; ?>
							</label>
						<?php endforeach; ?>
						<label class="tagbridge-banner-field">
							<span><?php esc_html_e( 'Privacy policy URL', 'tagbridge' ); ?></span>
							<input class="tagbridge-input" type="url" data-banner-field="privacy_url" name="tagbridge_banner[privacy_url]" value="<?php echo esc_attr( $settings['privacy_url'] ); ?>" placeholder="<?php echo esc_attr( get_privacy_policy_url() ); ?>">
						</label>
						<p class="tagbridge-help"><?php esc_html_e( 'Leave blank to use the WordPress privacy policy page.', 'tagbridge' ); ?></p>
					</section>
					<details class="tagbridge-card tagbridge-banner-section">
						<summary><?php esc_html_e( 'Advanced styling', 'tagbridge' ); ?></summary>
						<label class="tagbridge-banner-field">
							<span><?php esc_html_e( 'CSS declarations', 'tagbridge' ); ?></span>
							<textarea class="tagbridge-input code" rows="5" maxlength="1000" data-banner-field="custom_css" name="tagbridge_banner[custom_css]" placeholder="letter-spacing: 0.5px;"><?php echo esc_textarea( $settings['custom_css'] ); ?></textarea>
						</label>
						<p class="tagbridge-help"><?php esc_html_e( 'Allowed panel properties: letter-spacing, line-height, font-weight, text-align, padding (12–40px), and border-width (0–3px). Selectors, URLs, and other properties are ignored.', 'tagbridge' ); ?></p>
					</details>
					<button type="submit" class="button button-primary tagbridge-banner-save-bottom"><?php esc_html_e( 'Save banner', 'tagbridge' ); ?></button>
				</div>
				<section class="tagbridge-card tagbridge-banner-preview">
					<div class="tagbridge-banner-toolbar">
						<h3><?php esc_html_e( 'Live preview', 'tagbridge' ); ?></h3>
						<div class="tagbridge-banner-preview-actions">
							<button class="button" type="button" data-banner-device="desktop" aria-pressed="true"><?php esc_html_e( 'Desktop', 'tagbridge' ); ?></button>
							<button class="button" type="button" data-banner-device="mobile" aria-pressed="false"><?php esc_html_e( 'Mobile', 'tagbridge' ); ?></button>
							<button class="button" type="button" data-banner-reset><?php esc_html_e( 'Reset preview', 'tagbridge' ); ?></button>
						</div>
					</div>
					<div id="tagbridge-banner-stage" class="tagbridge-banner-stage" data-device="desktop">
						<div class="tagbridge-banner-demo" aria-hidden="true"><div></div><div></div><div></div><div></div></div>
					</div>
					<p class="tagbridge-help"><?php esc_html_e( 'Try accepting, rejecting, and reopening preferences. Preview choices never set cookies or send events. Your site’s theme may affect inherited fonts.', 'tagbridge' ); ?></p>
				</section>
			</div>
		</form>
		<?php
	}
}
