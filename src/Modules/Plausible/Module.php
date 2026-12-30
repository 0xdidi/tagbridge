<?php
/**
 * Plausible analytics integration.
 *
 * @package Tagbridge\Modules\Plausible
 */

namespace Tagbridge\Modules\Plausible;

use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Modules\ConfigurableModule;

/** Manually tracked pageviews and lightweight public product goals. */
final class Module implements ConfigurableModule {

	const ID = 'plausible';

	/**
	 * Module identifier.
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
		return __( 'Plausible Analytics', 'tagbridge' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Lightweight browser analytics with consent-aware public pageviews, product goals and an optional same-origin proxy.', 'tagbridge' );
	}

	/**
	 * Icon.
	 *
	 * @return string
	 */
	public function icon() {
		return 'assets/icons/plausible.svg';
	}

	/**
	 * Category.
	 *
	 * @return string
	 */
	public function category() {
		return 'analytics';
	}

	/**
	 * Consent category.
	 *
	 * @return string
	 */
	public function consent_category() {
		return ConsentCategory::STATISTICS;
	}

	/**
	 * Register the frontend.
	 *
	 * @return void
	 */
	public function boot() {
		add_action( 'wp_head', array( Frontend::class, 'print_snippet' ), 2 );
		add_action( 'woocommerce_checkout_order_processed', array( Revenue::class, 'classic_checkout' ), 15, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( Revenue::class, 'checkout' ), 15, 1 );
		add_action( 'woocommerce_thankyou', array( Revenue::class, 'receipt' ), 20 );
		add_action( 'wp_ajax_nopriv_' . Revenue::ACTION, array( Revenue::class, 'serve' ) );
	}

	/**
	 * Default settings.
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
	 * Validate cloud script or same-origin proxy paths.
	 *
	 * @param array $sanitized Candidate settings.
	 * @return array
	 */
	public function before_save( array $sanitized ) {
		if ( ! empty( $sanitized['purchase_goal'] ) && ! Settings::revenue_configured( $sanitized ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Purchase revenue requires a direct Plausible Cloud script and a valid site domain, without a proxy.', 'tagbridge' ),
			);
		}
		if ( '' !== $sanitized['script_url'] && ! Settings::valid( $sanitized ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter your personalized Plausible script URL, or a same-origin JavaScript path with a same-origin event endpoint.', 'tagbridge' ),
			);
		}
		return array(
			'ok'      => true,
			'message' => __( 'Plausible settings saved. Verify pageviews and goals in your dashboard.', 'tagbridge' ),
		);
	}

	/**
	 * Configuration status.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return Settings::valid( Settings::all() );
	}

	/**
	 * Settings panel.
	 *
	 * @return void
	 */
	public function render_settings() {
		$config = Settings::all();
		?>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head"><h2 class="tagbridge-card__title"><?php esc_html_e( 'Plausible connection', 'tagbridge' ); ?></h2></div>
			<div class="tagbridge-card__body">
				<p class="tagbridge-help"><?php esc_html_e( 'Copy the personalized JavaScript URL from Plausible Site Installation. For a self-managed first-party proxy, use relative paths. Tagbridge does not create a proxy server.', 'tagbridge' ); ?></p>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-plausible-script"><?php esc_html_e( 'Personalized script URL', 'tagbridge' ); ?></label>
					<input class="tagbridge-input regular-text" id="tagbridge-plausible-script" name="tagbridge[plausible][script_url]" value="<?php echo esc_attr( $config['script_url'] ); ?>" placeholder="https://plausible.io/js/pa-XXXXX.js" />
				</div>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-plausible-proxy"><?php esc_html_e( 'Optional proxy event path', 'tagbridge' ); ?></label>
					<input class="tagbridge-input regular-text" id="tagbridge-plausible-proxy" name="tagbridge[plausible][proxy_endpoint]" value="<?php echo esc_attr( $config['proxy_endpoint'] ); ?>" placeholder="/api/event" />
				</div>
				<input type="hidden" name="tagbridge[plausible][tracking_present]" value="1" />
				<label class="tagbridge-row">
					<span class="tagbridge-row__text"><span class="tagbridge-row__label"><?php esc_html_e( 'Pageviews', 'tagbridge' ); ?></span><span class="tagbridge-help"><?php esc_html_e( 'One manual pageview on an eligible public guest page. Query strings and referrer URLs are stripped.', 'tagbridge' ); ?></span></span>
					<input type="checkbox" class="tagbridge-switch__input" name="tagbridge[plausible][pageviews]" value="1" <?php checked( $config['pageviews'] ); ?> />
					<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
				</label>
				<label class="tagbridge-row">
					<span class="tagbridge-row__text"><span class="tagbridge-row__label"><?php esc_html_e( 'Product Viewed goal', 'tagbridge' ); ?></span><span class="tagbridge-help"><?php esc_html_e( 'Create a custom event goal named Product Viewed in Plausible. No product IDs or customer details are sent.', 'tagbridge' ); ?></span></span>
					<input type="checkbox" class="tagbridge-switch__input" name="tagbridge[plausible][product_goal]" value="1" <?php checked( $config['product_goal'] ); ?> />
					<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
				</label>
				<label class="tagbridge-row">
					<span class="tagbridge-row__text"><span class="tagbridge-row__label"><?php esc_html_e( 'Purchase revenue goal (Plausible Cloud)', 'tagbridge' ); ?></span><span class="tagbridge-help"><?php esc_html_e( 'Create a Purchase revenue goal in Plausible. Track only paid guest receipts from the same consented checkout browser within 30 minutes. No retries, order ID, or customer contact data is sent. Requires a Plausible plan with revenue tracking and no configured proxy.', 'tagbridge' ); ?></span></span>
					<input type="checkbox" class="tagbridge-switch__input" name="tagbridge[plausible][purchase_goal]" value="1" <?php checked( $config['purchase_goal'] ); ?> />
					<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
				</label>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-plausible-domain"><?php esc_html_e( 'Plausible site domain for revenue tracking', 'tagbridge' ); ?></label>
					<input class="tagbridge-input regular-text" id="tagbridge-plausible-domain" name="tagbridge[plausible][site_domain]" value="<?php echo esc_attr( $config['site_domain'] ); ?>" placeholder="example.com" />
				</div>

			</div>
		</section>
		<?php
	}
}
