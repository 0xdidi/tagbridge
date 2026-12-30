<?php
/**
 * Meta admin settings.
 *
 * @package Tagbridge\Modules\Meta
 */

namespace Tagbridge\Modules\Meta;

use Tagbridge\Platform\Delivery\Store;

/** Configuration and recent delivery outcomes, without revealing credentials. */
final class SettingsPanel {

	/**
	 * Render the module settings.
	 *
	 * @return void
	 */
	public static function render() {
		$config = Settings::all();
		?>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head">
				<h2 class="tagbridge-card__title"><?php esc_html_e( 'Meta connection', 'tagbridge' ); ?></h2>
			</div>
			<div class="tagbridge-card__body">
				<?php if ( ! Consent::available() ) : ?>
					<p class="tagbridge-help"><?php esc_html_e( 'Tracking is blocked. Connect a WordPress Consent API provider and select a consent-enabled mode in Privacy & Settings. Meta always requires marketing consent.', 'tagbridge' ); ?></p>
				<?php endif; ?>
				<p class="tagbridge-help"><?php esc_html_e( 'Copy the dataset or Pixel ID and Conversions API access token from Meta Events Manager. The token stays on your server.', 'tagbridge' ); ?></p>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-meta-pixel"><?php esc_html_e( 'Pixel / dataset ID', 'tagbridge' ); ?></label>
					<input class="tagbridge-input regular-text" id="tagbridge-meta-pixel" name="tagbridge[meta-capi][pixel_id]" value="<?php echo esc_attr( $config['pixel_id'] ); ?>" inputmode="numeric" autocomplete="off" />
				</div>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-meta-token"><?php esc_html_e( 'Conversions API access token', 'tagbridge' ); ?></label>
					<input type="password" class="tagbridge-input regular-text" id="tagbridge-meta-token" name="tagbridge[meta-capi][access_token]" value="" autocomplete="new-password" />
					<p class="tagbridge-help"><?php echo esc_html( '' === $config['access_token'] ? __( 'No token stored.', 'tagbridge' ) : __( 'Token stored. Leave blank to keep it.', 'tagbridge' ) ); ?></p>
					<label><input type="checkbox" name="tagbridge[meta-capi][clear_token]" value="1" /> <?php esc_html_e( 'Remove saved token', 'tagbridge' ); ?></label>
				</div>
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-meta-test"><?php esc_html_e( 'Test Events code (optional)', 'tagbridge' ); ?></label>
					<input class="tagbridge-input regular-text" id="tagbridge-meta-test" name="tagbridge[meta-capi][test_event_code]" value="<?php echo esc_attr( $config['test_event_code'] ); ?>" autocomplete="off" />
					<p class="tagbridge-help"><?php esc_html_e( 'Use on an isolated test site. Server events include this code until removed; browser pageviews are disabled while it is set.', 'tagbridge' ); ?></p>
				</div>
			</div>
		</section>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head"><h2 class="tagbridge-card__title"><?php esc_html_e( 'Tracking', 'tagbridge' ); ?></h2></div>
			<div class="tagbridge-card__body">
				<input type="hidden" name="tagbridge[meta-capi][tracking_present]" value="1" />
				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-meta-catalog"><?php esc_html_e( 'Catalog content ID', 'tagbridge' ); ?></label>
					<select class="tagbridge-input" id="tagbridge-meta-catalog" name="tagbridge[meta-capi][catalog_ids]">
						<option value="variation" <?php selected( $config['catalog_ids'], 'variation' ); ?>><?php esc_html_e( 'Variation ID (product ID fallback)', 'tagbridge' ); ?></option>
						<option value="product" <?php selected( $config['catalog_ids'], 'product' ); ?>><?php esc_html_e( 'Parent product ID', 'tagbridge' ); ?></option>
						<option value="sku" <?php selected( $config['catalog_ids'], 'sku' ); ?>><?php esc_html_e( 'SKU', 'tagbridge' ); ?></option>
					</select>
					<p class="tagbridge-help"><?php esc_html_e( 'Choose the identifiers used in your Meta catalog. Missing SKUs are omitted rather than replaced with a different ID.', 'tagbridge' ); ?></p>
				</div>
				<?php
				self::toggle( 'pageviews', __( 'Browser pageviews', 'tagbridge' ), __( 'Load Pixel on public guest pages after marketing consent. Checkout, account, and cart pages are excluded.', 'tagbridge' ), ! empty( $config['pageviews'] ) );
				self::toggle( 'paired_views', __( 'Deduplicated product views', 'tagbridge' ), __( 'Pair browser ViewContent and server events using a shared event ID on public guest product pages. Requires a CAPI token and marketing consent; browser JavaScript is required for these views.', 'tagbridge' ), ! empty( $config['paired_views'] ) );
				self::toggle( 'advanced_match', __( 'Hashed email matching', 'tagbridge' ), __( 'Optionally include a SHA-256 hash of the customer email in consented server events. No raw email is sent.', 'tagbridge' ), ! empty( $config['advanced_match'] ) );
				?>
				<p class="tagbridge-help"><?php esc_html_e( 'Checkout, purchase, cart and other conversion events use the server only. Optional paired product views share the same browser and server event ID. Avoid enabling overlapping events in another Meta plugin.', 'tagbridge' ); ?></p>
				<?php foreach ( $config['events'] as $event => $enabled ) : ?>
					<?php self::toggle( 'events][' . $event, ucwords( str_replace( '_', ' ', $event ) ), '', $enabled ); ?>
				<?php endforeach; ?>
			</div>
		</section>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head"><h2 class="tagbridge-card__title"><?php esc_html_e( 'Delivery activity', 'tagbridge' ); ?></h2></div>
			<div class="tagbridge-card__body">
				<p class="tagbridge-help"><?php esc_html_e( 'Accepted means Meta acknowledged the event, not that it attributed an ad conversion. Delivery uses WP-Cron.', 'tagbridge' ); ?></p>
				<?php if ( get_transient( Queue::ERROR ) ) : ?>
					<p class="tagbridge-help"><?php esc_html_e( 'Recent delivery scheduling or queue storage failed. Check WP-Cron and database permissions.', 'tagbridge' ); ?></p>
				<?php endif; ?>
				<?php $rows = Store::recent( Module::ID ); ?>
				<?php if ( empty( $rows ) ) : ?>
					<p><?php esc_html_e( 'No recent server deliveries.', 'tagbridge' ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Event', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Status', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Attempts', 'tagbridge' ); ?></th><th><?php esc_html_e( 'HTTP', 'tagbridge' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td><?php echo esc_html( $row['event_name'] ); ?><br><code><?php echo esc_html( $row['event_id'] ); ?></code></td>
								<td><?php echo esc_html( $row['status'] ); ?></td>
								<td><?php echo esc_html( (string) $row['attempts'] ); ?></td>
								<td><?php echo esc_html( (string) $row['http_code'] ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Render a labeled setting switch.
	 *
	 * @param string $name Field key.
	 * @param string $label Label.
	 * @param string $help Help.
	 * @param bool   $enabled Checked state.
	 * @return void
	 */
	private static function toggle( $name, $label, $help, $enabled ) {
		?>
		<label class="tagbridge-row">
			<span class="tagbridge-row__text">
				<span class="tagbridge-row__label"><?php echo esc_html( $label ); ?></span>
				<?php
				if ( '' !== $help ) :
					?>
					<span class="tagbridge-help"><?php echo esc_html( $help ); ?></span><?php endif; ?>
			</span>
			<input type="checkbox" class="tagbridge-switch__input" name="<?php echo esc_attr( 'tagbridge[meta-capi][' . $name . ']' ); ?>" value="1" <?php checked( $enabled ); ?> />
			<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
		</label>
		<?php
	}
}
