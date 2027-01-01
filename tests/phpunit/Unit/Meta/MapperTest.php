<?php
/**
 * Tests for shared Meta conversion mapping.
 *
 * @package Tagbridge\Tests
 */

namespace Tagbridge\Tests\Unit\Meta;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tagbridge\Core\Events\Event;
use Tagbridge\Core\Events\Schema;
use Tagbridge\Core\Meta\Mapper;

#[CoversClass( Mapper::class )]
final class MapperTest extends TestCase {

	public function test_add_to_cart_preserves_shared_id_and_uses_variation() {
		$event  = new Event(
			Schema::PRODUCT_ADDED_TO_CART,
			array(
				'product_id'   => 17,
				'variation_id' => 24,
				'quantity'     => 2,
				'price'        => 12.5,
				'currency'     => 'usd',
				'email'        => 'should-not-be-exported@example.test',
			),
			array(),
			'evt-cart',
			1730000000
		);
		$mapped = Mapper::map_event( $event );

		$this->assertSame( 'AddToCart', $mapped['event_name'] );
		$this->assertSame( 'evt-cart', $mapped['event_id'] );
		$this->assertSame( 1730000000, $mapped['event_time'] );
		$this->assertSame( array( '24' ), $mapped['custom_data']['content_ids'] );
		$this->assertSame( 25.0, $mapped['custom_data']['value'] );
		$this->assertSame( 'USD', $mapped['custom_data']['currency'] );
		$this->assertSame( 2, $mapped['custom_data']['contents'][0]['quantity'] );
		$this->assertArrayNotHasKey( 'email', $mapped['custom_data'] );
		$this->assertSame( $mapped, Mapper::map_event( $event->with_context( array( 'cookieless' => false ) ) ) );
	}

	public function test_catalog_id_strategies_and_missing_sku() {
		$event = new Event(
			Schema::PRODUCT_ADDED_TO_CART,
			array(
				'product_id'   => 17,
				'variation_id' => 24,
				'sku'          => 'SKU-24',
				'price'        => 5,
				'currency'     => 'USD',
			)
		);
		$this->assertSame( array( '24' ), Mapper::map_event( $event, 'variation' )['custom_data']['content_ids'] );
		$this->assertSame( array( '17' ), Mapper::map_event( $event, 'product' )['custom_data']['content_ids'] );
		$this->assertSame( array( 'SKU-24' ), Mapper::map_event( $event, 'sku' )['custom_data']['content_ids'] );
		$this->assertNull( Mapper::map_event( new Event( Schema::PRODUCT_ADDED_TO_CART, array( 'product_id' => 17 ) ), 'sku' ) );
		$this->assertNull( Mapper::map_event( $event, 'invalid' ) );
	}

	public function test_purchase_preserves_order_total_and_catalog_items() {
		$mapped = Mapper::map_event(
			new Event(
				Schema::ORDER_COMPLETED,
				array(
					'order_id' => 91,
					'value'    => 31.5,
					'currency' => 'GBP',
					'products' => array(
						array(
							'product_id'   => 17,
							'variation_id' => 24,
							'price'        => 10.0,
							'quantity'     => 2,
						),
						array(
							'product_id' => 37,
							'price'      => 5.0,
							'quantity'   => 1,
						),
					),
				)
			)
		);

		$this->assertSame( 'Purchase', $mapped['event_name'] );
		$this->assertSame( '91', $mapped['custom_data']['order_id'] );
		$this->assertSame( 31.5, $mapped['custom_data']['value'] );
		$this->assertSame( array( '24', '37' ), $mapped['custom_data']['content_ids'] );
		$this->assertSame( 3, $mapped['custom_data']['num_items'] );
	}

	public function test_missing_or_invalid_purchase_amount_is_not_a_conversion() {
		$this->assertNull( Mapper::map_event( new Event( Schema::ORDER_COMPLETED ) ) );
		$this->assertNull(
			Mapper::map_event(
				new Event(
					Schema::ORDER_COMPLETED,
					array(
						'order_id' => 9,
						'currency' => 'USD',
						'value'    => -1,
					)
				)
			)
		);
		$this->assertNotNull(
			Mapper::map_event(
				new Event(
					Schema::ORDER_COMPLETED,
					array(
						'order_id' => 9,
						'currency' => 'USD',
						'value'    => 0,
					)
				)
			)
		);
	}

	public function test_only_supported_events_map_to_conversions() {
		$this->assertSame( 'Lead', Mapper::map_event( new Event( Schema::FORM_SUBMITTED ) )['event_name'] );
		$this->assertSame( 'CompleteRegistration', Mapper::map_event( new Event( Schema::USER_REGISTERED ) )['event_name'] );
		$this->assertSame( 'InitiateCheckout', Mapper::map_event( new Event( Schema::CHECKOUT_STARTED ) )['event_name'] );
		$this->assertNull( Mapper::map_event( new Event( Schema::PRODUCT_VIEWED ) ) );
		$this->assertNull( Mapper::map_event( new Event( Schema::USER_LOGGED_IN ) ) );
		$this->assertNull( Mapper::map_event( new Event( Schema::ORDER_REFUNDED ) ) );
		$this->assertNull( Mapper::map_event( new Event( Schema::ORDER_CANCELLED ) ) );
		$this->assertNull( Mapper::map_event( new Event( Schema::PAYMENT_FAILED ) ) );
	}
}
