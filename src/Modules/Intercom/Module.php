<?php
/**
 * Intercom support Messenger module.
 *
 * @package Tagbridge\Modules\Intercom
 */

namespace Tagbridge\Modules\Intercom;

use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Modules\ConfigurableModule;

/** Optional visitor Messenger with signed, uncached identified-user sessions. */
final class Module implements ConfigurableModule {

	const ID = 'intercom';

	/**
	 * ID.
	 *
	 * @return string
	 */
	public function id() {
		return self::ID;
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Intercom', 'tagbridge' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Support Messenger with consent-aware guest sessions and signed logged-in identity.', 'tagbridge' );
	}

	/**
	 * Icon.
	 *
	 * @return string
	 */
	public function icon() {
		return 'assets/icons/intercom.svg';
	}

	/**
	 * Category.
	 *
	 * @return string
	 */
	public function category() {
		return 'support';
	}

	/**
	 * Consent category.
	 *
	 * @return string
	 */
	public function consent_category() {
		return ConsentCategory::FUNCTIONAL;
	}

	/**
	 * Register browser and first-party session endpoint.
	 *
	 * @return void
	 */
	public function boot() {
		add_action( 'wp_footer', array( Frontend::class, 'print_snippet' ), 2 );
		add_action( 'wp_ajax_' . Session::ACTION, array( Session::class, 'serve' ) );
		add_action( 'wp_ajax_nopriv_' . Session::ACTION, array( Session::class, 'serve' ) );
		add_action( 'wp_logout', array( Session::class, 'logout' ) );
	}

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public function default_settings() {
		return Settings::defaults();
	}

	/**
	 * Sanitize input.
	 *
	 * @param array $raw Input.
	 * @return array
	 */
	public function sanitize( array $raw ) {
		return Settings::sanitize( $raw );
	}

	/**
	 * Validate workspace and identified mode.
	 *
	 * @param array $sanitized Candidate settings.
	 * @return array
	 */
	public function before_save( array $sanitized ) {
		if ( ( '' !== $sanitized['app_id'] && ! Settings::valid_id( $sanitized['app_id'] ) ) || ( ! empty( $sanitized['identified'] ) && '' === $sanitized['secret'] ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter a valid Intercom workspace ID and a Messenger security secret when identified sessions are enabled.', 'tagbridge' ),
			);
		}
		return array(
			'ok'      => true,
			'message' => __( 'Intercom settings saved. Verify Messenger and JWTs in your test workspace.', 'tagbridge' ),
		);
	}

	/**
	 * Configuration status.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return Settings::configured();
	}

	/**
	 * Admin settings.
	 *
	 * @return void
	 */
	public function render_settings() {
		$config = Settings::all();
		?>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head"><h2 class="tagbridge-card__title"><?php esc_html_e( 'Intercom connection', 'tagbridge' ); ?></h2></div>
			<div class="tagbridge-card__body">
				<p class="tagbridge-help"><?php esc_html_e( 'Enter the workspace ID and data region. Identified sessions require a Messenger security secret, not an API access token. Test JWTs before enforcing Messenger Security in Intercom. Optional WooCommerce context sends only order count and the latest order status in signed claims; create tagbridge_order_count and tagbridge_last_order_status as protected custom data attributes in Intercom.', 'tagbridge' ); ?></p>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-intercom-app"><?php esc_html_e( 'Workspace ID', 'tagbridge' ); ?></label>
					<input class="tagbridge-input regular-text" id="tagbridge-intercom-app" name="tagbridge[intercom][app_id]" value="<?php echo esc_attr( $config['app_id'] ); ?>" />
				</div>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-intercom-region"><?php esc_html_e( 'Data region', 'tagbridge' ); ?></label>
					<select class="tagbridge-input" id="tagbridge-intercom-region" name="tagbridge[intercom][region]">
						<option value="us" <?php selected( $config['region'], 'us' ); ?>><?php esc_html_e( 'United States', 'tagbridge' ); ?></option>
						<option value="eu" <?php selected( $config['region'], 'eu' ); ?>><?php esc_html_e( 'Europe', 'tagbridge' ); ?></option>
						<option value="au" <?php selected( $config['region'], 'au' ); ?>><?php esc_html_e( 'Australia', 'tagbridge' ); ?></option>
					</select>
				</div>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-intercom-secret"><?php esc_html_e( 'Messenger security secret', 'tagbridge' ); ?></label>
					<input type="password" class="tagbridge-input regular-text" id="tagbridge-intercom-secret" name="tagbridge[intercom][secret]" autocomplete="new-password" value="" />
					<p class="tagbridge-help"><?php echo esc_html( '' === $config['secret'] ? __( 'No secret stored.', 'tagbridge' ) : __( 'Secret stored. Leave blank to keep it.', 'tagbridge' ) ); ?></p>
					<label><input type="checkbox" name="tagbridge[intercom][clear_secret]" value="1" /> <?php esc_html_e( 'Remove saved secret', 'tagbridge' ); ?></label>
				</div>
				<input type="hidden" name="tagbridge[intercom][tracking_present]" value="1" />
				<?php
				$flags = array(
					'guests'        => __( 'Guest Messenger', 'tagbridge' ),
					'identified'    => __( 'Signed logged-in Messenger', 'tagbridge' ),
					'account_pages' => __( 'Show on WooCommerce account pages', 'tagbridge' ),
					'woo_context'   => __( 'Include signed WooCommerce customer context', 'tagbridge' ),
				);
				foreach ( $flags as $key => $label ) :
					?>
					<label class="tagbridge-row">
						<span class="tagbridge-row__text"><span class="tagbridge-row__label"><?php echo esc_html( $label ); ?></span></span>
						<input type="checkbox" class="tagbridge-switch__input" name="<?php echo esc_attr( 'tagbridge[intercom][' . $key . ']' ); ?>" value="1" <?php checked( $config[ $key ] ); ?> />
						<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
					</label>
				<?php endforeach; ?>
				<p class="tagbridge-help"><?php esc_html_e( 'Checkout and cart pages are always excluded. Identified mode uses a site-scoped pseudonymous WordPress ID. It does not embed identity or credentials in cached pages, or automatically send email, order details or names.', 'tagbridge' ); ?></p>
			</div>
		</section>
		<?php
	}
}
