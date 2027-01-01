<?php
/**
 * SDK delivery rejection tests; no real provider traffic.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Events;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;
use PostHog\PostHog;
use Tagbridge\Core\Events\ServerClient;

#[CoversClass( ServerClient::class )]
final class ServerClientTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_nonthrowing_sdk_rejections_are_not_reported_as_success() {
		$client = new ServerClient();
		$this->assertTrue( $client->init( 'phc_test', 'https://example.invalid' ) );
		// Use the real SDK's no-op consumer, which explicitly rejects events.
		PostHog::init( 'phc_test', array( 'consumer' => 'noop' ) );
		$this->assertFalse( $client->capture( 'test-id', 'test-event' ) );
		$this->assertNotSame( '', $client->last_error() );
		$this->assertFalse( $client->identify( 'test-id' ) );
		$this->assertFalse( $client->alias( 'test-id', 'anonymous-id' ) );
		$this->assertFalse( $client->flush() );
	}
}
