<?php
/**
 * Microsoft Clarity integration module.
 *
 * @package Tagbridge\Modules\Clarity
 */

namespace Tagbridge\Modules\Clarity;

use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Modules\Clarity\Frontend\Enqueue;
use Tagbridge\Platform\Modules\ConfigurableModule;

/**
 * Loads Microsoft Clarity with Consent API gating and WP/Woo session tags.
 */
final class Module implements ConfigurableModule {

	/**
	 * Stable module id.
	 *
	 * @var string
	 */
	const ID = 'clarity';

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id() {
		return self::ID;
	}

	/**
	 * Human-readable label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Microsoft Clarity', 'tagbridge' );
	}

	/**
	 * One-line description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Heatmaps and session recordings with user identity, WordPress tags, and consent gating.', 'tagbridge' );
	}

	/**
	 * Official icon path.
	 *
	 * @return string
	 */
	public function icon() {
		return 'assets/icons/clarity.svg';
	}

	/**
	 * Category slug.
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
	 * Wire runtime hooks when enabled.
	 *
	 * @return void
	 */
	public function boot() {
		( new Enqueue() )->register();
	}

	/**
	 * Default settings.
	 *
	 * @return array<string,mixed>
	 */
	public function default_settings() {
		return Settings::defaults();
	}

	/**
	 * Sanitize untrusted input.
	 *
	 * @param array<string,mixed> $raw Raw input.
	 * @return array<string,mixed>
	 */
	public function sanitize( array $raw ) {
		return Settings::sanitize( $raw );
	}

	/**
	 * Validate settings before saving.
	 *
	 * @param array<string,mixed> $sanitized Sanitized settings.
	 * @return array{ok:bool,message:string}
	 */
	public function before_save( array $sanitized ) {
		$project_id = isset( $sanitized['project_id'] ) ? (string) $sanitized['project_id'] : '';
		if ( '' !== $project_id && ! Settings::is_valid_project_id( $project_id ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Enter a valid alphanumeric Microsoft Clarity Project ID.', 'tagbridge' ),
			);
		}

		return array(
			'ok'      => true,
			'message' => __( 'Microsoft Clarity settings saved.', 'tagbridge' ),
		);
	}

	/**
	 * Whether configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return Settings::is_configured();
	}

	/**
	 * Render settings panel.
	 *
	 * @return void
	 */
	public function render_settings() {
		( new SettingsPanel( $this->id() ) )->render();
	}
}
