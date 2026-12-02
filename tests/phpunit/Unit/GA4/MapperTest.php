<?php
/**
 * Tests for the platform-agnostic GA4 Mapper.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\GA4;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\GA4\Mapper;

#[CoversClass( Mapper::class )]
final class MapperTest extends TestCase {

	public function test_measurement_id_validation() {
		$this->assertTrue( Mapper::is_valid_measurement_id( 'G-ABC1234567' ) );
		$this->assertTrue( Mapper::is_valid_measurement_id( 'g-test99' ) );
		$this->assertFalse( Mapper::is_valid_measurement_id( 'UA-12345-1' ) );
		$this->assertFalse( Mapper::is_valid_measurement_id( '' ) );
	}

	public function test_parse_client_id_extracts_from_ga_cookie() {
		$this->assertSame( '123456789.1700000000', Mapper::parse_client_id( 'GA1.1.123456789.1700000000' ) );
		$this->assertSame( '98765.43210', Mapper::parse_client_id( 'GA1.2.98765.43210' ) );
		$this->assertNull( Mapper::parse_client_id( 'invalid' ) );
		$this->assertNull( Mapper::parse_client_id( null ) );
	}

	public function test_maps_order_completed_to_ga4_purchase_with_items() {
		$event  = new Event(
			Schema::ORDER_COMPLETED,
			array(
				'order_id' => 401,
				'value'    => 115.0,
				'currency' => 'EUR',
				'shipping' => 10.0,
				'tax'      => 15.0,
				'coupon'   => 'SAVE10',
				'products' => array(
					array(
						'product_id' => 12,
						'sku'        => 'HD-01',
						'name'       => 'Hoodie',
						'category'   => 'Apparel',
						'price'      => 50.0,
						'quantity'   => 2,
					),
				),
			)
		);
		$mapped = Mapper::map_event( $event );

		$this->assertSame( 'purchase', $mapped['name'] );
		$this->assertSame( '401', $mapped['params']['transaction_id'] );
		$this->assertSame( 115.0, $mapped['params']['value'] );
		$this->assertSame( 'EUR', $mapped['params']['currency'] );
		$this->assertSame( 'SAVE10', $mapped['params']['coupon'] );
		$this->assertSame( 'HD-01', $mapped['params']['items'][0]['item_id'] );
		$this->assertSame( 'Apparel', $mapped['params']['items'][0]['item_category'] );
	}

	public function test_maps_form_submitted_to_generate_lead() {
		$event  = new Event(
			Schema::FORM_SUBMITTED,
			array(
				'form_provider' => 'wpforms',
				'form_id'       => '42',
				'form_name'     => 'Contact',
			)
		);
		$mapped = Mapper::map_event( $event );

		$this->assertSame( 'generate_lead', $mapped['name'] );
		$this->assertSame( 'wpforms', $mapped['params']['form_provider'] );
	}
}
