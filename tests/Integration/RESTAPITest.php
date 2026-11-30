<?php

namespace Tests;

use lucatume\WPBrowser\TestCase\WPRestApiTestCase;

/**
 * Tests for the REST API routes.
 *
 * @since   2.0.6
 */
class RESTAPITest extends WPRestApiTestCase
{
	/**
	 * The testing implementation.
	 *
	 * @var \IntegrationTester
	 */
	protected $tester;

	/**
	 * Performs actions before each test.
	 *
	 * @since   2.0.6
	 */
	public function setUp(): void
	{
		parent::setUp();

		// Activate Plugin, to include the Plugin's constants in tests.
		activate_plugins('woocommerce/woocommerce.php');
		activate_plugins('convertkit-woocommerce/woocommerce-convertkit.php');

		// Enable integration, storing Access Token and Refresh Token in Plugin's settings.
		WP_CKWC_Integration()->update_option( 'enabled', 'yes' );
		WP_CKWC_Integration()->update_option( 'access_token', $_ENV['CONVERTKIT_OAUTH_ACCESS_TOKEN'] );
		WP_CKWC_Integration()->update_option( 'refresh_token', $_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN'] );
	}

	/**
	 * Performs actions after each test.
	 *
	 * @since   2.0.6
	 */
	public function tearDown(): void
	{
		// Delete Credentials from Plugin's settings.
		WP_CKWC_Integration()->update_option( 'enabled', 'no' );
		WP_CKWC_Integration()->update_option( 'access_token', '' );
		WP_CKWC_Integration()->update_option( 'refresh_token', '' );
		WP_CKWC_Integration()->update_option( 'custom_field_phone', '' );

		parent::tearDown();
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/order/send REST API route returns a 401 when the user is not authorized.
	 *
	 * @since   2.0.6
	 */
	public function testSyncPastOrderWhenUnauthorized()
	{
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/order/send/123' );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/order/send REST API route returns a 404
	 * when the WooCommerce Order does not exist.
	 *
	 * @since   2.0.6
	 */
	public function testSyncPastOrderWithInvalidOrderID()
	{
		// Create and become administrator.
		$this->actAsAdministrator();

		// Send request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/order/send/123' );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is successful.
		$this->assertSame( 200, $response->get_status() );

		// Assert response data has the expected keys and data.
		$data = $response->get_data();
		$this->assertEquals( false, $data['success'] );
		$this->assertEquals( 'Order ID #123 could not be found in WooCommerce.', $data['data'] );
	}

	/**
	 * Test that the /wp-json/kit/v1/blocks REST API route returns blocks when the user is authorized.
	 *
	 * @since   3.1.0
	 */
	public function testSyncPastOrder()
	{
		// Create and become administrator.
		$this->actAsAdministrator();

		// Create a WooCommerce Product.
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( '29.99' );
		$product->set_price( '29.99' );
		$product->set_sku( 'test-product-' . wp_generate_uuid4() );
		$product->set_catalog_visibility( 'visible' );
		$product->set_status( 'publish' );
		$product->save();

		// Create a WooCommerce Order.
		$order = wc_create_order(
			[
				'status' => 'processing',
			]
		);
		$order->add_product( $product, 1 );
		$order->set_billing_email( $_ENV['CONVERTKIT_API_SUBSCRIBER_EMAIL'] );
		$order->calculate_totals();
		$order->save();

		// Send request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/order/send/' . $order->get_id() );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is successful.
		$this->assertSame( 200, $response->get_status() );

		// Assert response data contains the expected message.
		$data = $response->get_data();
		$this->assertEquals( true, $data['success'] );
		$this->assertStringContainsString( 'WooCommerce Order ID #' . $order->get_id() . ' added to Kit Purchase Data successfully. Kit Purchase ID: #' . get_post_meta( $order->get_id(), 'ckwc_purchase_data_id', true ), $data['data'] );
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/order/send REST API route returns a 403
	 * when the user cannot manage WooCommerce.
	 *
	 * @since   2.2.2
	 */
	public function testSyncPastOrderWhenEditor()
	{
		// Create and become editor.
		$this->actAsEditor();

		// Send request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/order/send/123' );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is unsuccessful.
		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/order/send REST API route sends the Order
	 * when the user is a WooCommerce Shop Manager.
	 *
	 * @since   2.2.2
	 */
	public function testSyncPastOrderWhenShopManager()
	{
		// Create and become shop manager.
		$this->actAsShopManager();

		// Create a WooCommerce Product.
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( '29.99' );
		$product->set_price( '29.99' );
		$product->set_sku( 'test-product-' . wp_generate_uuid4() );
		$product->set_catalog_visibility( 'visible' );
		$product->set_status( 'publish' );
		$product->save();

		// Create a WooCommerce Order.
		$order = wc_create_order(
			[
				'status' => 'processing',
			]
		);
		$order->add_product( $product, 1 );
		$order->set_billing_email( $_ENV['CONVERTKIT_API_SUBSCRIBER_EMAIL'] );
		$order->calculate_totals();
		$order->save();

		// Send request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/order/send/' . $order->get_id() );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is successful.
		$this->assertSame( 200, $response->get_status() );

		// Assert response data contains the expected message.
		$data = $response->get_data();
		$this->assertEquals( true, $data['success'] );
		$this->assertStringContainsString( 'WooCommerce Order ID #' . $order->get_id() . ' added to Kit Purchase Data successfully.', $data['data'] );
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/order/send REST API route returns a success response
	 * when the purchase data is sent, but updating the subscriber's custom fields fails.
	 *
	 * @since   2.2.2
	 */
	public function testSyncPastOrderWhenCustomFieldsUpdateFails()
	{
		// Create and become administrator.
		$this->actAsAdministrator();

		// Map the Order's phone number to a Custom Field.
		WP_CKWC_Integration()->update_option( 'custom_field_phone', 'phone_number' );

		// Make the Kit API reject requests to update a subscriber.
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( $args['method'] !== 'PUT' || strpos( $url, 'https://api.kit.com/v4/subscribers/' ) !== 0 ) {
					return $pre;
				}

				return [
					'headers'  => [],
					'body'     => wp_json_encode( [ 'errors' => [ 'Custom fields could not be updated.' ] ] ),
					'response' => [
						'code'    => 422,
						'message' => 'Unprocessable Entity',
					],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);

		// Create a WooCommerce Product.
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( '29.99' );
		$product->set_price( '29.99' );
		$product->set_sku( 'test-product-' . wp_generate_uuid4() );
		$product->set_catalog_visibility( 'visible' );
		$product->set_status( 'publish' );
		$product->save();

		// Create a WooCommerce Order.
		$order = wc_create_order(
			[
				'status' => 'processing',
			]
		);
		$order->add_product( $product, 1 );
		$order->set_billing_email( $_ENV['CONVERTKIT_API_SUBSCRIBER_EMAIL'] );
		$order->set_billing_phone( '123-123-1234' );
		$order->calculate_totals();
		$order->save();

		// Send request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/order/send/' . $order->get_id() );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is successful.
		$this->assertSame( 200, $response->get_status() );

		// Assert response data contains the expected message, as the purchase data was sent.
		$data = $response->get_data();
		$this->assertEquals( true, $data['success'] );
		$this->assertStringContainsString( 'WooCommerce Order ID #' . $order->get_id() . ' added to Kit Purchase Data successfully. Kit Purchase ID: #' . get_post_meta( $order->get_id(), 'ckwc_purchase_data_id', true ), $data['data'] );
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/resources/refresh REST API route returns a 401 when the user is not authorized.
	 *
	 * @since   2.0.6
	 */
	public function testRefreshResourcesWhenUnauthorized()
	{
		// Make request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/resources/refresh' );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is unsuccessful.
		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/resources/refresh REST API route returns a 403 when the user is a Contributor.
	 *
	 * @since   2.2.6
	 */
	public function testRefreshResourcesWhenContributor()
	{
		// Create and become contributor.
		$contributor_id = static::factory()->user->create( [ 'role' => 'contributor' ] );
		wp_set_current_user( $contributor_id );

		// Make request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/resources/refresh' );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is unsuccessful.
		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/resources/refresh REST API route returns a 403 when the user is an Editor,
	 * as Editors cannot edit WooCommerce Products or Coupons.
	 *
	 * @since   2.2.6
	 */
	public function testRefreshResourcesWhenEditor()
	{
		// Create and become editor.
		$this->actAsEditor();

		// Make request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/resources/refresh' );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is unsuccessful.
		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Test that the /wp-json/kit/v1/woocommerce/resources/refresh REST API route refreshes and returns resources when the user is authorized.
	 *
	 * @since   2.0.6
	 */
	public function testRefreshResources()
	{
		// Create and become shop manager.
		$this->actAsShopManager();

		// Send request.
		$request  = new \WP_REST_Request( 'POST', '/kit/v1/woocommerce/resources/refresh' );
		$response = rest_get_server()->dispatch( $request );

		// Assert response is successful.
		$this->assertSame( 200, $response->get_status() );

		// Assert response data has the expected keys.
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertArrayHasKeys( $data, [ 'forms', 'sequences', 'tags' ] );
	}

	/**
	 * Act as an administrator.
	 *
	 * @since   2.0.6
	 */
	private function actAsAdministrator()
	{
		$administrator_id = static::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $administrator_id );
	}

	/**
	 * Act as an editor.
	 *
	 * @since   2.0.6
	 */
	private function actAsEditor()
	{
		$editor_id = static::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor_id );
	}

	/**
	 * Act as a WooCommerce Shop Manager.
	 *
	 * @since   2.2.2
	 */
	private function actAsShopManager()
	{
		$shop_manager_id = static::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $shop_manager_id );
	}

	/**
	 * Assert that an array has the expected keys.
	 *
	 * @since   2.0.6
	 *
	 * @param   array $arr   The array to assert.
	 * @param   array $keys  The keys to assert.
	 * @return  void
	 */
	private function assertArrayHasKeys( $arr, $keys )
	{
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $arr );
		}
	}
}
