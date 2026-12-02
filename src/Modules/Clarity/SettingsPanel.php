<?php
/**
 * Microsoft Clarity settings panel.
 *
 * @package Tagbridge\Modules\Clarity
 */

namespace Tagbridge\Modules\Clarity;

/**
 * Renders the Microsoft Clarity settings UI.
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
	 * Render Clarity settings card.
	 *
	 * @return void
	 */
	public function render() {
		$configured = Settings::is_configured();
		$project_id = Settings::project_id();
		$identify   = Settings::identify_logged_in();
		$tags       = Settings::custom_tags();
		?>
		<section class="tagbridge-card">
			<div class="tagbridge-card__head">
				<h2 class="tagbridge-card__title"><?php esc_html_e( 'Microsoft Clarity', 'tagbridge' ); ?></h2>
				<?php if ( $configured ) : ?>
					<span class="tagbridge-status tagbridge-status--ok"><?php esc_html_e( 'Configured', 'tagbridge' ); ?></span>
				<?php else : ?>
					<span class="tagbridge-status"><?php esc_html_e( 'Not configured', 'tagbridge' ); ?></span>
				<?php endif; ?>
			</div>
			<div class="tagbridge-card__body">
				<p class="tagbridge-help">
					<?php esc_html_e( 'Connect Microsoft Clarity for heatmaps and session recordings with automatic WordPress Consent API gating.', 'tagbridge' ); ?>
				</p>

				<input type="hidden" name="<?php echo esc_attr( $this->field( '__present' ) ); ?>" value="1" />

				<div class="tagbridge-field">
					<label class="tagbridge-label" for="tagbridge-<?php echo esc_attr( $this->id ); ?>-pid"><?php esc_html_e( 'Clarity Project ID', 'tagbridge' ); ?></label>
					<input
						type="text"
						id="tagbridge-<?php echo esc_attr( $this->id ); ?>-pid"
						class="tagbridge-input tagbridge-input--mono regular-text"
						name="<?php echo esc_attr( $this->field( 'project_id' ) ); ?>"
						value="<?php echo esc_attr( $project_id ); ?>"
						spellcheck="false"
						autocomplete="off"
						placeholder="abc123def4"
					/>
					<p class="tagbridge-help tagbridge-help--field">
						<?php esc_html_e( 'Find this in Microsoft Clarity under Settings, Overview, Project ID.', 'tagbridge' ); ?>
					</p>
				</div>

				<?php
				$this->row(
					'identify_logged_in',
					__( 'Identify logged-in users', 'tagbridge' ),
					__( 'Call clarity("identify") with a stable hashed wp_ identifier (never raw user ID or email).', 'tagbridge' ),
					$identify
				);
				$this->row(
					'custom_tags',
					__( 'Send WordPress & WooCommerce session tags', 'tagbridge' ),
					__( 'Attach user_role, post_type, and WooCommerce cart_items tags to filter recordings in Clarity.', 'tagbridge' ),
					$tags
				);
				?>
			</div>
		</section>
		<?php
	}

	/**
	 * Build a namespaced field name.
	 *
	 * @param string $name Field key.
	 * @return string
	 */
	private function field( $name ) {
		return 'tagbridge[' . $this->id . '][' . $name . ']';
	}

	/**
	 * Render a toggle row.
	 *
	 * @param string $name    Field key.
	 * @param string $label   Label.
	 * @param string $help    Help text.
	 * @param bool   $checked Checked state.
	 * @return void
	 */
	private function row( $name, $label, $help, $checked ) {
		?>
		<label class="tagbridge-row">
			<span class="tagbridge-row__text">
				<span class="tagbridge-row__label"><?php echo esc_html( $label ); ?></span>
				<span class="tagbridge-help tagbridge-help--field"><?php echo esc_html( $help ); ?></span>
			</span>
			<input
				type="checkbox"
				class="tagbridge-switch__input"
				name="<?php echo esc_attr( $this->field( $name ) ); ?>"
				value="1"
				<?php checked( $checked ); ?>
			/>
			<span class="tagbridge-switch__track"><span class="tagbridge-switch__thumb"></span></span>
		</label>
		<?php
	}
}
