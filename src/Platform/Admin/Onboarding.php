<?php
/**
 * First-run integration selection and setup checklist.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Admin;

use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Platform\Modules\ConfigurableModule;
use Tagbridge\Platform\Modules\Registry;
use Tagbridge\Platform\Privacy\PrivacyGate;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

/** Site-wide, resumable onboarding. No external requests or credential changes. */
final class Onboarding {

	const ACTION = 'tagbridge_onboarding';

	/**
	 * Registry instance.
	 *
	 * @var Registry
	 */
	private $registry;

	/**
	 * Constructor.
	 *
	 * @param Registry $registry Active registry.
	 */
	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Canonical setup URL.
	 *
	 * @param bool $tools Return to tool selection.
	 * @return string
	 */
	public static function url( $tools = false ) {
		return admin_url( 'admin.php?page=' . SettingsPage::SLUG . '&view=setup' . ( $tools ? '&step=tools' : '' ) );
	}

	/**
	 * Whether the site has never stored plugin options.
	 *
	 * @return bool
	 */
	public static function is_fresh() {
		return ! Options::has_stored_settings();
	}

	/**
	 * Whether setup is active for this site.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return 'active' === ( Options::all()['onboarding']['status'] ?? '' );
	}

	/**
	 * Whether the site owner finished or skipped setup.
	 *
	 * @return bool
	 */
	public static function is_complete() {
		return 'complete' === ( Options::all()['onboarding']['status'] ?? '' );
	}

	/**
	 * Whether onboarding belongs in the primary navigation.
	 *
	 * Completed, skipped and pre-existing sites can reopen it from Settings.
	 *
	 * @return bool
	 */
	public static function should_show() {
		return self::is_fresh() || self::is_active();
	}

	/**
	 * Apply a tool selection without overwriting credentials or existing privacy settings.
	 * On a fresh site, selecting nothing leaves every offered module off.
	 * On a configured site, selection is additive; it cannot disable anything.
	 *
	 * @param array $options Existing settings.
	 * @param array $known Known module IDs.
	 * @param array $requested Requested IDs.
	 * @param array $enabled Already-enabled module IDs.
	 * @return array
	 */
	public static function apply_selection( array $options, array $known, array $requested, array $enabled ) {
		$fresh    = ! Options::has_stored_settings( $options );
		$selected = array_values( array_intersect( $known, array_filter( $requested, 'is_string' ) ) );
		$modules  = is_array( $options['modules'] ?? null ) ? $options['modules'] : array();
		if ( $fresh ) {
			$options['global'] = array(
				'consent_mode'     => Policy::CONSENT_REQUIRE,
				'consent_provider' => 'auto',
			);
			foreach ( $known as $id ) {
				$modules[ $id ] = in_array( $id, $selected, true );
			}
		} else {
			$selected = array_values( array_intersect( $known, array_unique( array_merge( $selected, $enabled ) ) ) );
			foreach ( $selected as $id ) {
				$modules[ $id ] = true;
			}
		}
		$options['modules']    = $modules;
		$options['onboarding'] = array(
			'status'   => 'active',
			'selected' => $selected,
		);
		if ( isset( $options['watchlist'] ) && is_array( $options['watchlist'] ) ) {
			$options['watchlist'] = array_values( array_diff( $options['watchlist'], $selected ) );
		}
		return $options;
	}

	/**
	 * Handle setup form submission.
	 *
	 * @return void
	 */
	public function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'tagbridge' ), 403 );
		}
		check_admin_referer( self::ACTION, 'tagbridge_nonce' );
		$operation = isset( $_POST['tagbridge_setup_operation'] ) && is_string( $_POST['tagbridge_setup_operation'] ) ? sanitize_key( wp_unslash( $_POST['tagbridge_setup_operation'] ) ) : '';
		Options::flush_cache();
		$options = Options::all();
		$target  = self::url();
		if ( 'select' === $operation ) {
			// Only exact, registry-known string IDs are used by apply_selection.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$requested = isset( $_POST['tagbridge_tools'] ) && is_array( $_POST['tagbridge_tools'] ) ? wp_unslash( $_POST['tagbridge_tools'] ) : array();
			$enabled   = array_filter( $this->registry->ids(), array( $this->registry, 'is_enabled' ) );
			$next      = self::apply_selection( $options, $this->registry->ids(), $requested, $enabled );
		} elseif ( 'finish' === $operation || 'skip' === $operation ) {
			$next               = $options;
			$next['onboarding'] = array(
				'status'   => 'complete',
				'selected' => array(),
			);
			$target             = admin_url( 'admin.php?page=' . SettingsPage::SLUG . '&view=hub' );
		} else {
			wp_die( esc_html__( 'Unknown setup action.', 'tagbridge' ), 400 );
		}
		if ( $next !== $options ) {
			$next['_autoload_migrated'] = 1;
		}
		if ( $next !== $options && ! update_option( Options::OPTION_KEY, $next, false ) ) {
			wp_die( esc_html__( 'Setup could not be saved. Please try again.', 'tagbridge' ), 500 );
		}
		Options::flush_cache();
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Render setup tool selection or checklist.
	 *
	 * @param bool $tools Always show tool selection.
	 * @return void
	 */
	public function render( $tools = false ) {
		if ( ! $tools && self::is_active() ) {
			$this->render_checklist();
			return;
		}
		$this->render_tools();
	}

	/**
	 * Render step indicator with accessible current step.
	 *
	 * @param int $step Current step.
	 * @return void
	 */
	private function steps( $step ) {
		?>
		<ol class="tagbridge-setup__steps" aria-label="<?php esc_attr_e( 'Setup progress', 'tagbridge' ); ?>">
			<li
			<?php
			if ( 1 === $step ) :
				?>
				aria-current="step"<?php endif; ?>><span>1</span> <?php esc_html_e( 'Choose tools', 'tagbridge' ); ?></li>
			<li
			<?php
			if ( 2 === $step ) :
				?>
				aria-current="step"<?php endif; ?>><span>2</span> <?php esc_html_e( 'Configure integrations', 'tagbridge' ); ?></li>
		</ol>
		<?php
	}

	/**
	 * Render the integration selection form.
	 *
	 * @return void
	 */
	private function render_tools() {
		$fresh = self::is_fresh();
		?>
		<section class="tagbridge-setup" aria-labelledby="tagbridge-setup-title">
			<?php $this->steps( 1 ); ?>
			<header class="tagbridge-setup__header">
				<h1 id="tagbridge-setup-title"><?php esc_html_e( 'Which tools do you use?', 'tagbridge' ); ?></h1>
				<p><?php esc_html_e( 'Select the services you already use or want to connect. We will enable them and show you where to finish setup.', 'tagbridge' ); ?></p>
			</header>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION, 'tagbridge_nonce' ); ?>
				<fieldset class="tagbridge-setup__grid">
					<legend class="screen-reader-text"><?php esc_html_e( 'Select integrations', 'tagbridge' ); ?></legend>
					<?php
					foreach ( $this->registry->ids() as $id ) :
						$meta = $this->registry->meta( $id );
						if ( ! $meta ) {
							continue;
						}
						$enabled = ! $fresh && $this->registry->is_enabled( $id );
						?>
						<label class="tagbridge-setup__tool">
							<input type="checkbox" name="tagbridge_tools[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( $enabled ); ?> <?php disabled( $enabled ); ?> />
							<span class="tagbridge-setup__tool-icon"><img src="<?php echo esc_url( TAGBRIDGE_URL . $meta['icon'] ); ?>" alt="" width="36" height="36" /></span>
							<span class="tagbridge-setup__tool-text">
								<strong><?php echo esc_html( $meta['label'] ); ?></strong>
								<span><?php echo esc_html( $meta['description'] ); ?></span>
								<?php
								if ( $enabled ) :
									?>
									<small><?php esc_html_e( 'Already enabled', 'tagbridge' ); ?></small><?php endif; ?>
							</span>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<div class="tagbridge-setup__actions">
					<button type="submit" class="button button-link" name="tagbridge_setup_operation" value="skip" formnovalidate><?php esc_html_e( 'Skip setup', 'tagbridge' ); ?></button>
					<button type="submit" class="button button-primary tagbridge-btn-primary" name="tagbridge_setup_operation" value="select"><?php esc_html_e( 'Continue', 'tagbridge' ); ?></button>
				</div>
			</form>
		</section>
		<?php
	}

	/**
	 * Show selected integrations with credential setup links and privacy review.
	 *
	 * @return void
	 */
	private function render_checklist() {
		$selected = (array) ( Options::all()['onboarding']['selected'] ?? array() );
		?>
		<section class="tagbridge-setup" aria-labelledby="tagbridge-setup-title">
			<?php $this->steps( 2 ); ?>
			<header class="tagbridge-setup__header">
				<h1 id="tagbridge-setup-title"><?php esc_html_e( 'Connect your tools', 'tagbridge' ); ?></h1>
				<p><?php esc_html_e( 'Your selected integrations are enabled. Add the connection details for each service now or come back later.', 'tagbridge' ); ?></p>
			</header>
			<div class="tagbridge-setup__checklist">
				<?php
				foreach ( array_intersect( $this->registry->ids(), $selected ) as $id ) :
					$meta       = $this->registry->meta( $id );
					$enabled    = $this->registry->is_enabled( $id );
					$module     = $enabled ? $this->registry->get( $id ) : null;
					$configured = $module instanceof ConfigurableModule && $module->is_configured();
					?>
					<div class="tagbridge-setup__check">
						<img src="<?php echo esc_url( TAGBRIDGE_URL . $meta['icon'] ); ?>" alt="" width="36" height="36" />
						<div class="tagbridge-setup__tool-text">
							<strong><?php echo esc_html( $meta['label'] ); ?></strong>
							<span><?php echo esc_html( ! $enabled ? __( 'Disabled', 'tagbridge' ) : ( $configured ? __( 'Configured', 'tagbridge' ) : __( 'Needs setup', 'tagbridge' ) ) ); ?></span>
						</div>
						<a class="button button-secondary" href="<?php echo esc_url( SettingsPage::module_url( $id ) ); ?>"><?php echo esc_html( $configured ? __( 'Review', 'tagbridge' ) : __( 'Configure', 'tagbridge' ) ); ?></a>
					</div>
				<?php endforeach; ?>
				<?php if ( empty( $selected ) ) : ?>
					<p class="tagbridge-help"><?php esc_html_e( 'No integrations selected. You can add tools from the Integrations Hub whenever you need them.', 'tagbridge' ); ?></p>
				<?php endif; ?>
				<div class="tagbridge-setup__check tagbridge-setup__privacy">
					<span class="dashicons dashicons-shield" aria-hidden="true"></span>
					<div class="tagbridge-setup__tool-text">
						<strong><?php esc_html_e( 'Review privacy settings', 'tagbridge' ); ?></strong>
						<span>
						<?php
						if ( Policy::CONSENT_OFF === GlobalSettings::consent_mode() ) {
							esc_html_e( 'Consent mode is Off. Review your site’s consent and tracking preferences before sending events.', 'tagbridge' );
						} elseif ( ! PrivacyGate::has_consent_provider() ) {
							esc_html_e( 'Select the built-in banner or connect an external consent provider.', 'tagbridge' );
						} else {
							esc_html_e( 'Your selected consent provider is available. Review your privacy preferences.', 'tagbridge' );
						}
						?>
						</span>
					</div>
					<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG . '&view=settings' ) ); ?>"><?php esc_html_e( 'Review', 'tagbridge' ); ?></a>
				</div>
			</div>
			<form class="tagbridge-setup__actions" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION, 'tagbridge_nonce' ); ?>
				<a class="button button-link" href="<?php echo esc_url( self::url( true ) ); ?>"><?php esc_html_e( 'Add more tools', 'tagbridge' ); ?></a>
				<button type="submit" class="button button-primary tagbridge-btn-primary" name="tagbridge_setup_operation" value="finish"><?php esc_html_e( 'Finish setup', 'tagbridge' ); ?></button>
			</form>
		</section>
		<?php
	}
}
