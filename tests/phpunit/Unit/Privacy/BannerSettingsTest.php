<?php
/**
 * Banner settings validation and isolation.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Privacy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Tagbridge\Platform\Privacy\BannerSettings;
use Tagbridge\Platform\Settings\Options;

final class BannerSettingsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::flush_cache();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( 'strip_tags' );
		Functions\when( 'wp_html_excerpt' )->alias(
			static function ( $text, $limit ) {
				return substr( $text, 0, $limit );
			}
		);
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'get_privacy_policy_url' )->justReturn( 'https://example.test/privacy' );
	}

	protected function tearDown(): void {
		Options::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_validates_layout_sizes_colors_copy_and_css() {
		$settings = BannerSettings::sanitize(
			array(
				'layout'      => 'modal',
				'position'    => 'invalid',
				'font_size'   => '99',
				'width'       => '100',
				'background'  => 'url(https://example.test)',
				'primary'     => '#ABCDEF',
				'privacy_url' => 'javascript:alert(1)',
				'strings'     => array(
					'title'   => '<b>Privacy</b>',
					'accept'  => '',
					'unknown' => 'not allowed',
				),
				'custom_css'  => 'padding: 24px; display: none; background: url(https://example.test); text-align: center; line-height: 1.5;',
			)
		);
		$this->assertSame( 'modal', $settings['layout'] );
		$this->assertSame( 'bottom-center', $settings['position'] );
		$this->assertSame( '20', $settings['font_size'] );
		$this->assertSame( '320', $settings['width'] );
		$this->assertSame( '#ffffff', $settings['background'] );
		$this->assertSame( '#abcdef', $settings['primary'] );
		$this->assertSame( '', $settings['privacy_url'] );
		$this->assertSame( array( 'title' => 'Privacy' ), $settings['strings'] );
		$this->assertSame( "padding: 24px;\ntext-align: center;\nline-height: 1.5;", $settings['custom_css'] );
	}

	public function test_appearance_is_separate_from_policy_and_defaults_are_translatable() {
		$stored = array(
			'global' => array(
				'consent_provider' => 'native',
				'consent_mode'     => 'require',
			),
		);
		Functions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);
		$global = $stored['global'];
		BannerSettings::save(
			array(
				'strings' => array( 'title' => 'Your choices' ),
				'layout'  => 'bar',
			)
		);
		$this->assertSame( $global, $stored['global'] );
		$config = BannerSettings::presentation();
		$this->assertSame( 'bar', $config['appearance']['layout'] );
		$this->assertSame( 'Your choices', $config['strings']['title'] );
		$this->assertSame( 'Reject optional', $config['strings']['reject'] );
		$this->assertSame( 'https://example.test/privacy', $config['privacyUrl'] );
	}
}
