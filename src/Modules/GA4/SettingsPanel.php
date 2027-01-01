<?php
/**
 * Google Analytics 4 settings panel.
 *
 * @package Tagbridge\Modules\GA4
 */

namespace Tagbridge\Modules\GA4;

use Tagbridge\Core\Events\Schema;
use Tagbridge\Modules\GA4\Events\Dispatcher;
use Tagbridge\Platform\Settings\Options;

/**
 * Renders the GA4 settings UI.
 */
final class SettingsPanel {

	/**
	 * Module id.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Constructor.
	 *
	 * @param string $id Module id.
	 */
	public function __construct( $id ) {
		$this->id = $id;
	}

	/**
	 * Tab definitions.
	 *
	 * @return array<string,string>
	 */
	public function tabs() {
		return array(
			'connection' => __( 'Connection', 'tagbridge' ),
			'tracking'   => __( 'Tracking', 'tagbridge' ),
			'server'     => __( 'Server events', 'tagbridge' ),
			'activity'   => __( 'Activity', 'tagbridge' ),
		);
	}

	/**
	 * Render tabs and panels.
	 *
	 * @return void
	 */
	public function render() {
		$configured     = Settings::is_configured();
		$mp_configured  = Settings::is_mp_configured();
		$enabled        = Options::is_module_enabled( $this->id );
		$measurement_id = Settings::measurement_id();
		$has_api_secret = '' !== Settings::api_secret();
		$client         = Settings::client();
		$server         = Settings::server_events();
		$last_test      = Dispatcher::last_test();
		?>
		<nav class="tagbridge-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Google Analytics 4 settings', 'tagbridge' ); ?>">
			<?php
			$first = true;
			foreach ( $this->tabs() as $key => $label ) {
				$scoped = $this->id . '-' . $key;
				printf(
					'<button type="button" class="tagbridge-tab%1$s" id="tagbridge-tab-%2$s" role="tab" aria-controls="tagbridge-panel-%2$s" aria-selected="%3$s" tabindex="%4$s" data-tagbridge-tab="%2$s">%5$s</button>',
					$first ? ' is-active' : '',
					esc_attr( $scoped ),
					$first ? 'true' : 'false',
					$first ? '0' : '-1',
					esc_html( $label )
				);
				$first = false;
			}
			?>
		</nav>

		<div class="tagbridge-panel is-active" id="tagbridge-panel-<?php echo esc_attr( $this->id ); ?>-connection" role="tabpanel" aria-labelledby="tagbridge-tab-<?php echo esc_attr( $this->id ); ?>-connection" tabindex="0">
			<section class="tagbridge-card">
				<div class="tagbridge-card__head">
					<h2 class="tagbridge-card__title"><?php esc_html_e( 'Connection', 'tagbridge' ); ?></h2>
					<?php if ( $configured ) : ?>
						<span class="tagbridge-status tagbridge-status--ok"><?php esc_html_e( 'Configured', 'tagbridge' ); ?></span>
					<?php else : ?>
						<span class="tagbridge-status"><?php esc_html_e( 'Not configured', 'tagbridge' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="tagbridge-card__body">
					<p class="tagbridge-help">
						<?php esc_html_e( 'Enter your GA4 Measurement ID for browser tracking (gtag.js) and optionally add a Measurement Protocol API secret for server-side WooCommerce and form events.', 'tagbridge' ); ?>
					</p>

					<div class="tagbridge-field">
						<label class="tagbridge-label" for="tagbridge-<?php echo esc_attr( $this->id ); ?>-mid"><?php esc_html_e( 'Measurement ID', 'tagbridge' ); ?></label>
						<input
							type="text"
							id="tagbridge-<?php echo esc_attr( $this->id ); ?>-mid"
							class="tagbridge-input tagbridge-input--mono regular-text"
							name="<?php echo esc_attr( $this->field( 'measurement_id' ) ); ?>"
							value="<?php echo esc_attr( $measurement_id ); ?>"
							spellcheck="false"
							autocomplete="off"
							placeholder="G-XXXXXXXXXX"
						/>
						<p class="tagbridge-help tagbridge-help--field">
							<?php esc_html_e( 'Find this in GA4 under Admin, Data Streams, Web stream details.', 'tagbridge' ); ?>
						</p>
					</div>

					<div class="tagbridge-field">
						<label class="tagbridge-label" for="tagbridge-<?php echo esc_attr( $this->id ); ?>-secret"><?php esc_html_e( 'Measurement Protocol API secret (optional)', 'tagbridge' ); ?></label>
						<input
							type="password"
							id="tagbridge-<?php echo esc_attr( $this->id ); ?>-secret"
							class="tagbridge-input tagbridge-input--mono regular-text"
							name="<?php echo esc_attr( $this->field( 'api_secret' ) ); ?>"
							value=""
							spellcheck="false"
							autocomplete="new-password"
							placeholder="<?php echo $has_api_secret ? esc_attr__( 'Saved — leave blank to keep it', 'tagbridge' ) : ''; ?>"
						/>
						<p class="tagbridge-help tagbridge-help--field">
							<?php esc_html_e( 'Create under Admin, Data Streams, Measurement Protocol API secrets. Required only for server-side events. The saved secret is never shown; enter a new one to replace it.', 'tagbridge' ); ?>
						</p>
						<?php if ( $has_api_secret ) : ?>
							<p class="tagbridge-help tagbridge-help--field"><label>
								<input type="checkbox" name="<?php echo esc_attr( $this->field( 'api_secret_clear' ) ); ?>" value="1" />
								<?php esc_html_e( 'Remove the saved API secret', 'tagbridge' ); ?>
							</label></p>
						<?php endif; ?>
					</div>
				</div>
			</section>

			<section class="tagbridge-card">
				<div class="tagbridge-card__head">
					<h2 class="tagbridge-card__title"><?php esc_html_e( 'Measurement Protocol check', 'tagbridge' ); ?></h2>
					<?php if ( is_array( $last_test ) && ! empty( $last_test['message'] ) ) : ?>
						<span class="tagbridge-status <?php echo ! empty( $last_test['ok'] ) ? 'tagbridge-status--ok' : ''; ?>">
							<?php echo esc_html( $last_test['message'] ); ?>
						</span>
					<?php endif; ?>
				</div>
				<div class="tagbridge-card__body">
					<p class="tagbridge-help">
						<?php esc_html_e( 'Check the event structure using the Google validation endpoint. It records no real event and does not verify your API secret.', 'tagbridge' ); ?>
					</p>
					<button
						type="submit"
						class="button button-secondary tagbridge-btn-secondary"
						form="tagbridge-ga4-test-form"
						formnovalidate
						<?php disabled( ! ( $mp_configured && $enabled ) ); ?>
					>
						<?php esc_html_e( 'Validate Measurement Protocol', 'tagbridge' ); ?>
					</button>
					<?php
					add_action( 'tagbridge_after_module_form', array( $this, 'render_test_form' ), 10, 1 );
					if ( ! $mp_configured || ! $enabled ) :
						?>
						<p class="tagbridge-help tagbridge-help--field">
							<?php esc_html_e( 'Enable Google Analytics 4 and save both a Measurement ID and an API secret first.', 'tagbridge' ); ?>
						</p>
					<?php endif; ?>
				</div>
			</section>
		</div>

		<div class="tagbridge-panel" id="tagbridge-panel-<?php echo esc_attr( $this->id ); ?>-tracking" role="tabpanel" aria-labelledby="tagbridge-tab-<?php echo esc_attr( $this->id ); ?>-tracking" tabindex="0" hidden>
			<section class="tagbridge-card">
				<div class="tagbridge-card__head">
					<h2 class="tagbridge-card__title"><?php esc_html_e( 'Browser tracking', 'tagbridge' ); ?></h2>
				</div>
				<div class="tagbridge-card__body">
					<p class="tagbridge-card__lead">
						<?php esc_html_e( 'Google Consent Mode v2 automatically follows your global Privacy & Settings consent policy.', 'tagbridge' ); ?>
					</p>
					<input type="hidden" name="<?php echo esc_attr( $this->field( 'client', '__present' ) ); ?>" value="1" />
					<?php
					$this->row(
						'client',
						'pageviews',
						__( 'Track pageviews', 'tagbridge' ),
						__( 'Send automatic page_view events on every front-end page load.', 'tagbridge' ),
						! empty( $client['pageviews'] )
					);
					$this->row(
						'client',
						'user_id',
						__( 'Send hashed User-ID', 'tagbridge' ),
						__( 'Attach a stable hashed wp_ identifier for logged-in WordPress users (never raw user IDs or email).', 'tagbridge' ),
						! empty( $client['user_id'] )
					);
					?>
				</div>
			</section>
		</div>

		<div class="tagbridge-panel" id="tagbridge-panel-<?php echo esc_attr( $this->id ); ?>-server" role="tabpanel" aria-labelledby="tagbridge-tab-<?php echo esc_attr( $this->id ); ?>-server" tabindex="0" hidden>
			<section class="tagbridge-card">
				<div class="tagbridge-card__head">
					<h2 class="tagbridge-card__title"><?php esc_html_e( 'Server-side Measurement Protocol events', 'tagbridge' ); ?></h2>
					<?php
					$this->head_switch(
						'server_events',
						'enabled',
						'ga4-server',
						__( 'Enable GA4 Measurement Protocol events', 'tagbridge' ),
						! empty( $server['enabled'] )
					);
					?>
				</div>
				<div class="tagbridge-card__body tagbridge-dependent" data-tagbridge-dependent="ga4-server">
					<p class="tagbridge-card__lead">
						<?php esc_html_e( 'Requires a Measurement Protocol API secret. Events stitch to the visitor _ga client_id automatically.', 'tagbridge' ); ?>
					</p>
					<input type="hidden" name="<?php echo esc_attr( $this->field( 'server_events', '__present' ) ); ?>" value="1" />
					<?php
					$events_map = array(
						Schema::USER_LOGGED_IN        => array( __( 'User logged in (login)', 'tagbridge' ), __( 'WordPress sign-in.', 'tagbridge' ) ),
						Schema::USER_REGISTERED       => array( __( 'User registered (sign_up)', 'tagbridge' ), __( 'New WordPress account.', 'tagbridge' ) ),
						Schema::FORM_SUBMITTED        => array( __( 'Form submitted (generate_lead)', 'tagbridge' ), __( 'Contact Form 7, WPForms, or Gravity Forms submission.', 'tagbridge' ) ),
						Schema::PRODUCT_VIEWED        => array( __( 'Product viewed (view_item)', 'tagbridge' ), __( 'WooCommerce single product view.', 'tagbridge' ) ),
						Schema::PRODUCT_ADDED_TO_CART => array( __( 'Added to cart (add_to_cart)', 'tagbridge' ), __( 'WooCommerce add to cart.', 'tagbridge' ) ),
						Schema::CART_VIEWED           => array( __( 'Cart viewed (view_cart)', 'tagbridge' ), __( 'WooCommerce cart page view.', 'tagbridge' ) ),
						Schema::CHECKOUT_STARTED      => array( __( 'Checkout started (begin_checkout)', 'tagbridge' ), __( 'WooCommerce checkout submission.', 'tagbridge' ) ),
						Schema::ORDER_COMPLETED       => array( __( 'Order completed (purchase)', 'tagbridge' ), __( 'WooCommerce paid/completed order with items[] and transaction_id.', 'tagbridge' ) ),
						Schema::ORDER_REFUNDED        => array( __( 'Order refunded (refund)', 'tagbridge' ), __( 'WooCommerce full or partial refund.', 'tagbridge' ) ),
					);

					foreach ( $events_map as $key => $copy ) {
						$this->row( 'server_events', $key, $copy[0], $copy[1], ! empty( $server[ $key ] ) );
					}
					?>
				</div>
			</section>
		</div>
		<div class="tagbridge-panel" id="tagbridge-panel-<?php echo esc_attr( $this->id ); ?>-activity" role="tabpanel" aria-labelledby="tagbridge-tab-<?php echo esc_attr( $this->id ); ?>-activity" tabindex="0" hidden>
			<?php \Tagbridge\Platform\Delivery\Activity::render( $this->id, __( 'Accepted means the HTTP request was received, not that Google processed the event. Only explicit rate limits are retried; ambiguous failures are not resent.', 'tagbridge' ) ); ?>
		</div>
		<?php
	}

	/**
	 * Render standalone test form outside main settings form.
	 *
	 * @param string $module_id Rendered module id.
	 * @return void
	 */
	public function render_test_form( $module_id ) {
		if ( $this->id !== $module_id ) {
			return;
		}
		?>
		<form id="tagbridge-ga4-test-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
			<input type="hidden" name="action" value="<?php echo esc_attr( Module::ACTION_TEST ); ?>" />
			<?php wp_nonce_field( Module::NONCE_TEST, 'tagbridge_ga4_test_nonce' ); ?>
		</form>
		<?php
	}

	/**
	 * Build a namespaced field name.
	 *
	 * @param string      $group Group key.
	 * @param string|null $name  Optional sub-key.
	 * @return string
	 */
	private function field( $group, $name = null ) {
		$field = 'tagbridge[' . $this->id . '][' . $group . ']';
		if ( null !== $name ) {
			$field .= '[' . $name . ']';
		}
		return $field;
	}

	/**
	 * Render a settings row with a toggle switch.
	 *
	 * @param string $group   Settings group.
	 * @param string $name    Setting key.
	 * @param string $label   Visible label.
	 * @param string $help    Help text.
	 * @param bool   $checked Whether checked.
	 * @return void
	 */
	private function row( $group, $name, $label, $help, $checked ) {
		?>
		<label class="tagbridge-row">
			<span class="tagbridge-row__text">
				<span class="tagbridge-row__label"><?php echo esc_html( $label ); ?></span>
				<span class="tagbridge-help tagbridge-help--field"><?php echo esc_html( $help ); ?></span>
			</span>
			<input
				type="checkbox"
				class="tagbridge-switch__input"
				name="<?php echo esc_attr( $this->field( $group, $name ) ); ?>"
				value="1"
				<?php checked( $checked ); ?>
			/>
			<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
		</label>
		<?php
	}

	/**
	 * Render a master switch for a card header.
	 *
	 * @param string $group      Settings group.
	 * @param string $name       Setting key.
	 * @param string $master_key Master key.
	 * @param string $aria_label Accessible label.
	 * @param bool   $checked    Whether checked.
	 * @return void
	 */
	private function head_switch( $group, $name, $master_key, $aria_label, $checked ) {
		?>
		<label class="tagbridge-headswitch" data-tagbridge-master="<?php echo esc_attr( $master_key ); ?>">
			<span class="screen-reader-text"><?php echo esc_html( $aria_label ); ?></span>
			<input
				type="checkbox"
				class="tagbridge-switch__input"
				name="<?php echo esc_attr( $this->field( $group, $name ) ); ?>"
				value="1"
				<?php checked( $checked ); ?>
			/>
			<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
		</label>
		<?php
	}
}
