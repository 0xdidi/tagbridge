<?php
/**
 * Klaviyo settings.
 *
 * @package Tagbridge\Modules\Klaviyo
 */

namespace Tagbridge\Modules\Klaviyo;

use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Platform\Delivery\Store;

/** Private key configuration, consent notice, routing and receipt status. */
final class SettingsPanel {

	/**
	 * Render settings.
	 *
	 * @return void
	 */
	public static function render() {
		$config = Settings::all();
		?>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head"><h2 class="tagbridge-card__title"><?php esc_html_e( 'Klaviyo connection', 'tagbridge' ); ?></h2></div>
			<div class="tagbridge-card__body">
				<?php if ( ! Module::destination()->privacy_available() ) : ?>
					<p class="tagbridge-help"><?php esc_html_e( 'Delivery is blocked until a consent-enabled mode and WordPress Consent API provider are configured. Klaviyo always requires marketing consent.', 'tagbridge' ); ?></p>
				<?php endif; ?>
				<p class="tagbridge-help"><?php esc_html_e( 'Create a private API key with events:write scope. Events create or associate a Klaviyo profile by email. This integration does not subscribe anyone to email or SMS marketing lists. Avoid overlapping event tracking with another Klaviyo integration.', 'tagbridge' ); ?></p>
				<div class="tagbridge-field">
					<label for="tagbridge-klaviyo-key" class="tagbridge-label"><?php esc_html_e( 'Private API key', 'tagbridge' ); ?></label>
					<input type="password" class="tagbridge-input regular-text" id="tagbridge-klaviyo-key" name="tagbridge[klaviyo][private_key]" autocomplete="new-password" value="" />
					<p class="tagbridge-help"><?php echo esc_html( '' === $config['private_key'] ? __( 'No key stored.', 'tagbridge' ) : __( 'Key stored. Leave blank to keep it.', 'tagbridge' ) ); ?></p>
					<label><input type="checkbox" name="tagbridge[klaviyo][clear_key]" value="1" /> <?php esc_html_e( 'Remove saved key', 'tagbridge' ); ?></label>
				</div>
				<input type="hidden" name="tagbridge[klaviyo][events_present]" value="1" />
				<?php foreach ( $config['events'] as $event => $enabled ) : ?>
					<label class="tagbridge-row">
						<span class="tagbridge-row__text"><span class="tagbridge-row__label"><?php echo esc_html( ucwords( str_replace( '_', ' ', $event ) ) ); ?></span></span>
						<input type="checkbox" class="tagbridge-switch__input" name="<?php echo esc_attr( 'tagbridge[klaviyo][events][' . $event . ']' ); ?>" value="1" <?php checked( $enabled ); ?> />
						<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
					</label>
				<?php endforeach; ?>
				<label class="tagbridge-row">
					<span class="tagbridge-row__text"><span class="tagbridge-row__label"><?php esc_html_e( 'Ordered Product events', 'tagbridge' ); ?></span><span class="tagbridge-help"><?php esc_html_e( 'Send one additional event for each line of a paid order when order completion is enabled.', 'tagbridge' ); ?></span></span>
					<input type="checkbox" class="tagbridge-switch__input" name="tagbridge[klaviyo][ordered_product]" value="1" <?php checked( $config['ordered_product'] ); ?> />
					<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
				</label>
			</div>
		</section>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head"><h2 class="tagbridge-card__title"><?php esc_html_e( 'Delivery activity', 'tagbridge' ); ?></h2></div>
			<div class="tagbridge-card__body">
				<p class="tagbridge-help"><?php esc_html_e( 'Accepted means Klaviyo accepted the event for processing. Verify the event on the customer profile; processing may be delayed.', 'tagbridge' ); ?></p>
				<?php
				if ( get_transient( Destination::error_key( Module::ID ) ) ) :
					?>
					<p><?php esc_html_e( 'Recent scheduling or queue storage failed.', 'tagbridge' ); ?></p><?php endif; ?>
				<?php $rows = Store::recent( Module::ID ); ?>
				<?php if ( empty( $rows ) ) : ?>
					<p><?php esc_html_e( 'No recent deliveries.', 'tagbridge' ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Event', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Status', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Attempts', 'tagbridge' ); ?></th><th><?php esc_html_e( 'HTTP', 'tagbridge' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr><td><?php echo esc_html( $row['event_name'] ); ?><br><code><?php echo esc_html( $row['event_id'] ); ?></code></td><td><?php echo esc_html( $row['status'] ); ?></td><td><?php echo esc_html( (string) $row['attempts'] ); ?></td><td><?php echo esc_html( (string) $row['http_code'] ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}
}
