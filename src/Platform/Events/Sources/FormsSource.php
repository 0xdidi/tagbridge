<?php
/**
 * WordPress Forms Event Source (Contact Form 7, WPForms, Gravity Forms).
 *
 * @package Tagbridge\Platform
 */

namespace Tagbridge\Platform\Events\Sources;

use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Platform\Events\EventBus;

/**
 * Emits normalized form_submitted events from supported form plugins.
 */
final class FormsSource {

	/**
	 * Shared event bus.
	 *
	 * @var EventBus
	 */
	private $bus;

	/**
	 * Constructor.
	 *
	 * @param EventBus $bus Shared event bus.
	 */
	public function __construct( EventBus $bus ) {
		$this->bus = $bus;
	}

	/**
	 * List active supported form provider names.
	 *
	 * @return string[]
	 */
	public static function active_providers() {
		$providers = array();

		if ( defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7_ContactForm' ) ) {
			$providers[] = 'Contact Form 7';
		}
		if ( function_exists( 'wpforms' ) || class_exists( 'WPForms' ) ) {
			$providers[] = 'WPForms';
		}
		if ( class_exists( 'GFForms' ) ) {
			$providers[] = 'Gravity Forms';
		}

		return $providers;
	}

	/**
	 * Whether at least one supported form plugin is active.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return ! empty( self::active_providers() );
	}

	/**
	 * Register hooks for active form plugins.
	 *
	 * @return void
	 */
	public function register() {
		if ( defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7_ContactForm' ) ) {
			add_action( 'wpcf7_mail_sent', array( $this, 'on_cf7_submitted' ), 10, 1 );
		}

		if ( function_exists( 'wpforms' ) || class_exists( 'WPForms' ) ) {
			add_action( 'wpforms_process_complete', array( $this, 'on_wpforms_submitted' ), 10, 4 );
		}

		if ( class_exists( 'GFForms' ) ) {
			add_action( 'gform_after_submission', array( $this, 'on_gravity_forms_submitted' ), 10, 2 );
		}
	}

	/**
	 * Handle a Contact Form 7 submission.
	 *
	 * @param object $contact_form WPCF7_ContactForm instance.
	 * @return void
	 */
	public function on_cf7_submitted( $contact_form ) {
		if ( ! is_object( $contact_form ) ) {
			return;
		}

		$form_id   = method_exists( $contact_form, 'id' ) ? (string) $contact_form->id() : '';
		$form_name = method_exists( $contact_form, 'title' ) ? (string) $contact_form->title() : '';

		$this->dispatch_submission( 'contact_form_7', $form_id, $form_name );
	}

	/**
	 * Handle a WPForms submission.
	 *
	 * @param array<int|string,mixed> $fields    Submitted fields.
	 * @param array<string,mixed>     $entry     Raw entry array.
	 * @param array<string,mixed>     $form_data Form configuration.
	 * @param int                     $entry_id  Entry id.
	 * @return void
	 */
	public function on_wpforms_submitted( $fields, $entry, $form_data, $entry_id = 0 ) {
		unset( $fields, $entry, $entry_id );
		if ( ! is_array( $form_data ) ) {
			return;
		}

		$form_id   = isset( $form_data['id'] ) ? (string) $form_data['id'] : '';
		$form_name = isset( $form_data['settings']['form_title'] ) ? (string) $form_data['settings']['form_title'] : '';

		$this->dispatch_submission( 'wpforms', $form_id, $form_name );
	}

	/**
	 * Handle a Gravity Forms submission.
	 *
	 * @param array<string,mixed> $entry Entry array.
	 * @param array<string,mixed> $form  Form array.
	 * @return void
	 */
	public function on_gravity_forms_submitted( $entry, $form ) {
		if ( ! is_array( $form ) || ( is_array( $entry ) && 'spam' === ( $entry['status'] ?? '' ) ) ) {
			return;
		}

		$form_id   = isset( $form['id'] ) ? (string) $form['id'] : '';
		$form_name = isset( $form['title'] ) ? (string) $form['title'] : '';

		$this->dispatch_submission( 'gravity_forms', $form_id, $form_name );
	}

	/**
	 * Dispatch a normalized form_submitted event without raw field PII.
	 *
	 * @param string $provider  Provider slug.
	 * @param string $form_id   Form identifier.
	 * @param string $form_name Human-readable form title.
	 * @return void
	 */
	private function dispatch_submission( $provider, $form_id, $form_name ) {
		$properties = array(
			'form_provider' => sanitize_key( (string) $provider ),
		);

		$form_id = sanitize_text_field( (string) $form_id );
		if ( '' !== $form_id ) {
			$properties['form_id'] = $form_id;
		}

		$form_name = sanitize_text_field( (string) $form_name );
		if ( '' !== $form_name ) {
			$properties['form_name'] = $form_name;
		}

		$this->bus->dispatch(
			new Event(
				Schema::FORM_SUBMITTED,
				$properties,
				array(
					'source' => 'forms',
				)
			)
		);
	}
}
