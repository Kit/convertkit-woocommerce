<?php

namespace Tests;

use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * Tests that abandoned cart data is only stored and sent to Kit when the cart has items.
 *
 * @since   2.2.6
 */
class AbandonedCartTest extends WPTestCase
{
	/**
	 * The testing implementation.
	 *
	 * @var \IntegrationTester
	 */
	protected $tester;

	/**
	 * Kit API requests made during the test.
	 *
	 * @since   2.2.6
	 *
	 * @var     array
	 */
	private $requests = [];

	/**
	 * Performs actions before each test.
	 *
	 * @since   2.2.6
	 */
	public function setUp(): void
	{
		parent::setUp();

		// Activate Plugin, to include the Plugin's constants in tests.
		activate_plugins('woocommerce/woocommerce.php');
		activate_plugins('convertkit-woocommerce/woocommerce-convertkit.php');

		// Enable integration and Abandoned Cart, connected via the Kit App Store, sending events for carts abandoned immediately.
		WP_CKWC_Integration()->update_option( 'enabled', 'yes' );
		WP_CKWC_Integration()->update_option( 'access_token', $_ENV['CONVERTKIT_OAUTH_ACCESS_TOKEN'] );
		WP_CKWC_Integration()->update_option( 'refresh_token', $_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN'] );
		WP_CKWC_Integration()->update_option( 'abandoned_cart', 'yes' );
		WP_CKWC_Integration()->update_option( 'abandoned_cart_threshold', '0' );
		WP_CKWC_Integration()->update_option( 'app_server_site_secret', 'test-site-secret' );

		// Record Kit API and Kit App Server requests instead of sending them.
		add_filter( 'pre_http_request', array( $this, 'mockKitAPIRequests' ), 10, 3 );
	}

	/**
	 * Performs actions after each test.
	 *
	 * @since   2.2.6
	 */
	public function tearDown(): void
	{
		remove_filter( 'pre_http_request', array( $this, 'mockKitAPIRequests' ) );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_doing_ajax' );

		// Reset request data.
		$_REQUEST = [];
		$_POST    = [];

		// Delete Plugin's settings.
		WP_CKWC_Integration()->update_option( 'enabled', 'no' );
		WP_CKWC_Integration()->update_option( 'access_token', '' );
		WP_CKWC_Integration()->update_option( 'refresh_token', '' );
		WP_CKWC_Integration()->update_option( 'abandoned_cart', 'no' );
		WP_CKWC_Integration()->update_option( 'abandoned_cart_threshold', '' );
		WP_CKWC_Integration()->update_option( 'app_server_site_secret', '' );

		parent::tearDown();
	}

	/**
	 * Test that the email address isn't stored when the cart is empty.
	 *
	 * @since   2.2.6
	 */
	public function testStoreEmailWhenCartEmpty()
	{
		$this->initializeCart();

		$response = $this->storeEmail( 'empty-cart@example.com' );

		$this->assertFalse( $response['success'] );
		$this->assertEquals( 'Cart is empty.', $response['data'] );
		$this->assertNull( WC()->session->get( 'ckwc_abandoned_cart_email' ) );
	}

	/**
	 * Test that the email address is stored when the cart has items.
	 *
	 * @since   2.2.6
	 */
	public function testStoreEmail()
	{
		$this->initializeCart();
		WC()->cart->add_to_cart( $this->createProduct() );

		$response = $this->storeEmail( 'cart@example.com' );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'cart@example.com', WC()->session->get( 'ckwc_abandoned_cart_email' ) );
	}

	/**
	 * Test that the abandoned cart action only tags email addresses whose session cart has items.
	 *
	 * @since   2.2.6
	 */
	public function testAbandonedCartActionSkipsEmptyCarts()
	{
		$this->insertSession(
			'with-cart@example.com',
			[
				'item' => [
					'product_id'    => $this->createProduct(),
					'quantity'      => 1,
					'line_subtotal' => 10,
				],
			]
		);
		$this->insertSession( 'empty-cart@example.com', [] );

		ckwc_abandoned_cart();

		$emails = implode( ' ', $this->requests );
		$this->assertStringContainsString( 'with-cart@example.com', $emails );
		$this->assertStringNotContainsString( 'empty-cart@example.com', $emails );
	}

	/**
	 * Records Kit API and Kit App Server requests, returning a successful response.
	 *
	 * @since   2.2.6
	 *
	 * @param   mixed  $response       Response.
	 * @param   array  $parsed_args    Request arguments.
	 * @param   string $url            Request URL.
	 * @return  mixed
	 */
	public function mockKitAPIRequests( $response, $parsed_args, $url )
	{
		$is_app_server_event = strpos( $url, '/api/automation-events' ) !== false;
		if ( strpos( $url, 'api.kit.com' ) === false && ! $is_app_server_event ) {
			return $response;
		}

		$this->requests[] = $url . ' ' . ( is_string( $parsed_args['body'] ) ? $parsed_args['body'] : '' );

		// Return the Kit App Server's response for a stored event.
		if ( $is_app_server_event ) {
			return [
				'headers'  => [],
				'body'     => wp_json_encode( [ 'id' => 1 ] ),
				'response' => [
					'code'    => 201,
					'message' => 'Created',
				],
				'cookies'  => [],
				'filename' => null,
			];
		}

		return [
			'headers'  => [],
			'body'     => wp_json_encode( [ 'subscriber' => [ 'id' => 1 ] ] ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * Initializes an empty WooCommerce session and cart for a logged out visitor.
	 *
	 * @since   2.2.6
	 */
	private function initializeCart()
	{
		wp_set_current_user( 0 );
		WC()->initialize_session();
		WC()->initialize_cart();
		WC()->cart->empty_cart();
	}

	/**
	 * Calls the AJAX action to store the abandoned cart email address, returning the decoded JSON response.
	 *
	 * @since   2.2.6
	 *
	 * @param   string $email  Email Address.
	 * @return  array
	 */
	private function storeEmail( $email )
	{
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new \Exception( 'wp_die' );
				};
			}
		);

		$request  = [
			'nonce' => wp_create_nonce( 'ckwc_abandoned_cart' ),
			'email' => $email,
		];
		$_POST    = $request;
		$_REQUEST = $request;

		ob_start();
		try {
			( new \CKWC_Abandoned_Cart() )->store_abandoned_cart_email();
		} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// wp_send_json_*() ends the request.
		}

		return json_decode( ob_get_clean(), true );
	}

	/**
	 * Inserts a WooCommerce session with an abandoned cart email address and the given cart.
	 *
	 * @since   2.2.6
	 *
	 * @param   string $email  Email Address.
	 * @param   array  $cart   Cart contents.
	 */
	private function insertSession( $email, $cart )
	{
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'woocommerce_sessions',
			[
				'session_key'    => wp_generate_password( 32, false ),
				'session_value'  => maybe_serialize(
					[
						'cart'                          => maybe_serialize( $cart ),
						'ckwc_abandoned_cart_email'     => $email,
						'ckwc_abandoned_cart_timestamp' => time() - MINUTE_IN_SECONDS,
					]
				),
				'session_expiry' => time() + DAY_IN_SECONDS,
			]
		);
	}

	/**
	 * Creates a simple WooCommerce Product, returning its ID.
	 *
	 * @since   2.2.6
	 *
	 * @return  int
	 */
	private function createProduct()
	{
		$product = new \WC_Product_Simple();
		$product->set_name( 'Abandoned Cart Product' );
		$product->set_regular_price( '10' );
		$product->set_status( 'publish' );

		return $product->save();
	}
}
