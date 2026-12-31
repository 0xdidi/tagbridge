<?php
/**
 * Tests for the Microsoft Clarity module.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Modules\Clarity;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Privacy\Policy;
use Tagbridge\Modules\Clarity\Frontend\Enqueue;
use Tagbridge\Modules\Clarity\Module;
use Tagbridge\Modules\Clarity\Settings;
use Tagbridge\Platform\Settings\GlobalSettings;
use Tagbridge\Platform\Settings\Options;

#[CoversClass( Module::class )]
#[CoversClass( Settings::class )]
#[CoversClass( Enqueue::class )]
final class ClarityTest extends TestCase {

	/**
	 * Captured inline scripts.
	 *
	 * @var array<int,array{js:string,attrs:array<string,string>}>
	 */
	private $printed = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Settings::flush_cache();
		$this->printed = array();

		Functions\when( '__' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_embed' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_post_type' )->justReturn( 'post' );
		Functions\when( 'wp_print_inline_script_tag' )->alias(
			function ( $js, $attrs = array() ) {
				$this->printed[] = array(
					'js'    => (string) $js,
					'attrs' => (array) $attrs,
				);
			}
		);
	}

	protected function tearDown(): void {
		Options::flush_cache();
		GlobalSettings::flush_cache();
		Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_enqueue_emits_clarity_loader_and_tags() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'clarity' => array(
					'project_id'         => 'abc123def4',
					'identify_logged_in' => true,
					'custom_tags'        => true,
				),
				'global'  => array(
					'consent_mode'   => Policy::CONSENT_OFF,
					'excluded_roles' => array(),
					'respect_dnt'    => false,
				),
			)
		);

		( new Enqueue() )->print_snippet();

		$this->assertCount( 1, $this->printed );
		$this->assertStringContainsString( 'clarity.ms/tag/', $this->printed[0]['js'] );
		$this->assertStringContainsString( 'abc123def4', $this->printed[0]['js'] );
		$this->assertStringContainsString( '"user_role","guest"', $this->printed[0]['js'] );
		$this->assertStringContainsString( '"post_type","post"', $this->printed[0]['js'] );
	}

	public function test_enqueue_respects_require_consent_mode() {
		Functions\when( 'get_option' )->justReturn(
			array(
				'clarity' => array( 'project_id' => 'abc123def4' ),
				'global'  => array(
					'consent_mode'   => Policy::CONSENT_REQUIRE,
					'excluded_roles' => array(),
					'respect_dnt'    => false,
				),
			)
		);
		Functions\when( 'wp_get_consent_type' )->justReturn( 'optin' );
		Functions\when( 'wp_has_consent' )->justReturn( false );

		( new Enqueue() )->print_snippet();

		$this->assertCount( 1, $this->printed );
		$this->assertSame( 'tagbridge-clarity-consent', $this->printed[0]['attrs']['id'] );
		$this->assertStringContainsString( 'wp_listen_for_consent_change', $this->printed[0]['js'] );
	}

	public function test_module_before_save_validates_project_id() {
		$module = new Module();
		$this->assertFalse( $module->before_save( array( 'project_id' => 'bad id!' ) )['ok'] );
		$this->assertTrue( $module->before_save( array( 'project_id' => 'abc123def4' ) )['ok'] );
		$this->assertTrue( $module->before_save( array( 'project_id' => '' ) )['ok'] );
	}
}
