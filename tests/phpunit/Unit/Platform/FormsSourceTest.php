<?php
/**
 * Tests for FormsSource (Contact Form 7, WPForms, Gravity Forms).
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Platform;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Privacy\ConsentCategory;
use Tagbridge\Platform\Events\EventBus;
use Tagbridge\Platform\Events\Sources\FormsSource;
use Tagbridge\Platform\Modules\EventSubscriberInterface;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( FormsSource::class )]
final class FormsSourceTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias(
			static function ( $k ) {
				return strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $k ) );
			}
		);
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $v ) {
				return trim( (string) $v );
			}
		);
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_dispatches_normalized_form_submitted_for_all_three_providers() {
		$events = array();
		$bus    = new EventBus();
		$bus->subscribe(
			new class( $events ) implements EventSubscriberInterface {
				/**
				 * Collected events.
				 *
				 * @var array<int,Event>
				 */
				private $events;

				public function __construct( array &$events ) {
					$this->events = &$events;
				}

				public function id() {
					return 'collector';
				}

				public function label() {
					return 'Collector';
				}

				public function description() {
					return '';
				}

				public function icon() {
					return '';
				}

				public function category() {
					return 'automation';
				}

				public function consent_category() {
					return ConsentCategory::FUNCTIONAL;
				}

				public function boot() {
				}

				public function handle_event( Event $event ) {
					$this->events[] = $event;
				}
			}
		);

		$source = new FormsSource( $bus );

		$cf7_form = new class() {
			public function id() {
				return 12;
			}

			public function title() {
				return 'Contact Us';
			}
		};
		$source->on_cf7_submitted( $cf7_form );

		$source->on_wpforms_submitted(
			array(),
			array(),
			array(
				'id'       => 34,
				'settings' => array( 'form_title' => 'Newsletter' ),
			),
			101
		);

		$source->on_gravity_forms_submitted(
			array( 'id' => 99 ),
			array(
				'id'    => 56,
				'title' => 'Quote Request',
			)
		);

		$this->assertCount( 3, $events );
		$this->assertSame( Schema::FORM_SUBMITTED, $events[0]->name() );
		$this->assertSame(
			array(
				'form_provider' => 'contact_form_7',
				'form_id'       => '12',
				'form_name'     => 'Contact Us',
			),
			$events[0]->properties()
		);
		$this->assertSame( 'wpforms', $events[1]->properties()['form_provider'] );
		$this->assertSame( 'Newsletter', $events[1]->properties()['form_name'] );
		$this->assertSame( 'gravity_forms', $events[2]->properties()['form_provider'] );
		$this->assertSame( 'Quote Request', $events[2]->properties()['form_name'] );
	}
}
