<?php
/**
 * Slack and Discord alert configuration.
 *
 * @package Tagbridge\Modules\Alerts
 */

namespace Tagbridge\Modules\Alerts;

use Tagbridge\Platform\Delivery\Destination;
use Tagbridge\Platform\Delivery\Store;

/** Provider-specific secrets, event routing and metadata-only receipts. */
final class SettingsPanel {

	/**
	 * Render both alert destinations.
	 *
	 * @return void
	 */
	public static function render() {
		$config = Settings::all();
		foreach ( Settings::providers() as $provider ) :
			$label       = 'slack' === $provider ? 'Slack' : 'Discord';
			$prefix      = 'tagbridge[slack][' . $provider . ']';
			$destination = $provider . '-alerts';
			?>
			<section class="tagbridge-card">
				<div class="tagbridge-card__head"><h2 class="tagbridge-card__title"><?php echo esc_html( $label ); ?></h2></div>
				<div class="tagbridge-card__body">
					<p class="tagbridge-help"><?php esc_html_e( 'Create an incoming webhook in the destination channel. Messages contain the event type and, for order events, the order ID and amount. No customer names, email addresses or form answers are sent.', 'tagbridge' ); ?></p>
					<input type="hidden" name="<?php echo esc_attr( $prefix . '[present]' ); ?>" value="1" />
					<div class="tagbridge-field">
						<label class="tagbridge-label" for="tagbridge-<?php echo esc_attr( $provider ); ?>-webhook"><?php esc_html_e( 'Webhook URL', 'tagbridge' ); ?></label>
						<input type="password" class="tagbridge-input regular-text" id="tagbridge-<?php echo esc_attr( $provider ); ?>-webhook" name="<?php echo esc_attr( $prefix . '[url]' ); ?>" value="" autocomplete="new-password" />
						<p class="tagbridge-help"><?php echo esc_html( '' === $config[ $provider ]['url'] ? __( 'No URL stored.', 'tagbridge' ) : __( 'URL stored. Leave blank to keep it.', 'tagbridge' ) ); ?></p>
						<label><input type="checkbox" name="<?php echo esc_attr( $prefix . '[clear_url]' ); ?>" value="1" /> <?php esc_html_e( 'Remove saved URL', 'tagbridge' ); ?></label>
					</div>
					<?php foreach ( $config[ $provider ]['events'] as $name => $enabled ) : ?>
						<label class="tagbridge-row">
							<span class="tagbridge-row__text"><span class="tagbridge-row__label"><?php echo esc_html( ucwords( str_replace( '_', ' ', $name ) ) ); ?></span></span>
							<input type="checkbox" class="tagbridge-switch__input" name="<?php echo esc_attr( $prefix . '[events][' . $name . ']' ); ?>" value="1" <?php checked( $enabled ); ?> />
							<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
						</label>
					<?php endforeach; ?>
					<h3><?php esc_html_e( 'Delivery activity', 'tagbridge' ); ?></h3>
					<?php if ( get_transient( Destination::error_key( $destination ) ) ) : ?>
						<p><?php esc_html_e( 'Recent scheduling or queue storage failed.', 'tagbridge' ); ?></p>
					<?php endif; ?>
					<?php $rows = Store::recent( $destination ); ?>
					<?php if ( empty( $rows ) ) : ?>
						<p class="tagbridge-help"><?php esc_html_e( 'No recent deliveries.', 'tagbridge' ); ?></p>
					<?php else : ?>
						<table class="widefat striped">
							<thead><tr><th><?php esc_html_e( 'Event', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Status', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Attempts', 'tagbridge' ); ?></th><th><?php esc_html_e( 'HTTP', 'tagbridge' ); ?></th></tr></thead>
							<tbody>
								<?php foreach ( $rows as $row ) : ?>
									<tr><td><?php echo esc_html( $row['event_name'] ); ?></td><td><?php echo esc_html( $row['status'] ); ?></td><td><?php echo esc_html( (string) $row['attempts'] ); ?></td><td><?php echo esc_html( (string) $row['http_code'] ); ?></td></tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</section>
			<?php
		endforeach;
	}
}
