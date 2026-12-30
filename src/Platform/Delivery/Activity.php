<?php
/**
 * Shared metadata-only delivery activity panel.
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Delivery;

/** Admin presentation for a queued destination. */
final class Activity {

	/**
	 * Render recent delivery metadata. Never reveal credentials or queued data.
	 *
	 * @param string $destination Destination ID.
	 * @param string $note Provider-specific acknowledgement explanation.
	 * @return void
	 */
	public static function render( $destination, $note ) {
		$rows = Store::recent( $destination );
		?>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head"><h2 class="tagbridge-card__title"><?php esc_html_e( 'Delivery activity', 'tagbridge' ); ?></h2></div>
			<div class="tagbridge-card__body">
				<p class="tagbridge-help"><?php echo esc_html( $note ); ?></p>
				<?php if ( get_transient( Destination::error_key( $destination ) ) ) : ?>
					<p><?php esc_html_e( 'Recent scheduling or queue storage failed.', 'tagbridge' ); ?></p>
				<?php endif; ?>
				<?php if ( empty( $rows ) ) : ?>
					<p class="tagbridge-help"><?php esc_html_e( 'No recent deliveries.', 'tagbridge' ); ?></p>
				<?php else : ?>
					<div style="overflow-x:auto">
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Event', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Status', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Attempts', 'tagbridge' ); ?></th><th><?php esc_html_e( 'HTTP', 'tagbridge' ); ?></th><th><?php esc_html_e( 'Updated', 'tagbridge' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $rows as $row ) : ?>
								<tr><td><?php echo esc_html( $row['event_name'] ); ?><br><code><?php echo esc_html( $row['event_id'] ); ?></code></td><td><?php echo esc_html( $row['status'] ); ?></td><td><?php echo esc_html( (string) $row['attempts'] ); ?></td><td><?php echo esc_html( (string) $row['http_code'] ); ?></td><td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $row['updated_at'] ) ); ?></td></tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}
}
