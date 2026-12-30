<?php

namespace Tests;

use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * Tests that the CKWC_Admin_Bulk_Edit and CKWC_Admin_Post_Type classes only save
 * the Kit subscription setting on Products and Coupons the user can edit.
 *
 * @since   2.2.6
 */
class AdminPermissionsTest extends WPTestCase
{
	/**
	 * The testing implementation.
	 *
	 * @var \IntegrationTester
	 */
	protected $tester;

	/**
	 * Vendor User ID, who can edit their own Products but not others' Products.
	 *
	 * @since   2.2.6
	 *
	 * @var     int
	 */
	private $vendor_id;

	/**
	 * Shop Manager User ID.
	 *
	 * @since   2.2.6
	 *
	 * @var     int
	 */
	private $shop_manager_id;

	/**
	 * Product ID authored by the vendor.
	 *
	 * @since   2.2.6
	 *
	 * @var     int
	 */
	private $vendor_product_id;

	/**
	 * Product ID authored by another user.
	 *
	 * @since   2.2.6
	 *
	 * @var     int
	 */
	private $other_product_id;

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

		// Enable integration, storing Access Token and Refresh Token in Plugin's settings.
		WP_CKWC_Integration()->update_option( 'enabled', 'yes' );
		WP_CKWC_Integration()->update_option( 'access_token', $_ENV['CONVERTKIT_OAUTH_ACCESS_TOKEN'] );
		WP_CKWC_Integration()->update_option( 'refresh_token', $_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN'] );

		// Load WordPress Administration functions, required for bulk editing.
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$GLOBALS['hook_suffix'] = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		// Create a vendor role, which can edit its own Products but not others' Products.
		add_role(
			'ckwc_vendor',
			'Vendor',
			[
				'read'                    => true,
				'edit_products'           => true,
				'edit_published_products' => true,
			]
		);

		// Create users.
		$this->vendor_id       = static::factory()->user->create( [ 'role' => 'ckwc_vendor' ] );
		$this->shop_manager_id = static::factory()->user->create( [ 'role' => 'shop_manager' ] );

		// Create Products.
		$this->vendor_product_id = static::factory()->post->create(
			[
				'post_type'   => 'product',
				'post_status' => 'publish',
				'post_author' => $this->vendor_id,
			]
		);
		$this->other_product_id  = static::factory()->post->create(
			[
				'post_type'   => 'product',
				'post_status' => 'publish',
				'post_author' => $this->shop_manager_id,
			]
		);
	}

	/**
	 * Performs actions after each test.
	 *
	 * @since   2.2.6
	 */
	public function tearDown(): void
	{
		// Remove vendor role.
		remove_role( 'ckwc_vendor' );

		// Reset request data.
		$_REQUEST = [];
		$_GET     = [];
		$_POST    = [];

		// Delete Credentials from Plugin's settings.
		WP_CKWC_Integration()->update_option( 'enabled', 'no' );
		WP_CKWC_Integration()->update_option( 'access_token', '' );
		WP_CKWC_Integration()->update_option( 'refresh_token', '' );

		parent::tearDown();
	}

	/**
	 * Test that a configuration file isn't imported by a user who can't manage WooCommerce settings,
	 * even with a valid nonce.
	 *
	 * @since   2.3.1
	 */
	public function testImportConfigurationRequiresCapability()
	{
		$this->importConfiguration( $this->vendor_id );

		$this->assertEquals( $_ENV['CONVERTKIT_OAUTH_ACCESS_TOKEN'], get_option( WP_CKWC_Integration()->get_option_key() )['access_token'] );
	}

	/**
	 * Test that a configuration file is imported by a user who can manage WooCommerce settings.
	 *
	 * @since   2.3.1
	 */
	public function testImportConfiguration()
	{
		$this->importConfiguration( $this->shop_manager_id );

		$this->assertEquals( 'imported', get_option( WP_CKWC_Integration()->get_option_key() )['access_token'] );
	}

	/**
	 * Test that bulk editing only saves the setting on Products the user can edit.
	 *
	 * @since   2.2.6
	 */
	public function testBulkEditOnlySavesProductsUserCanEdit()
	{
		$this->bulkEdit( $this->vendor_id, 'product', [ $this->vendor_product_id, $this->other_product_id ] );

		$this->assertEquals( 'tag:123', get_post_meta( $this->vendor_product_id, 'ckwc_subscription', true ) );
		$this->assertEmpty( get_post_meta( $this->other_product_id, 'ckwc_subscription', true ) );
	}

	/**
	 * Test that bulk editing doesn't save the setting on Posts that aren't of the requested Post Type.
	 *
	 * @since   2.2.6
	 */
	public function testBulkEditIgnoresPostsOfOtherPostType()
	{
		$this->bulkEdit( $this->shop_manager_id, 'post', [ $this->other_product_id ] );

		$this->assertEmpty( get_post_meta( $this->other_product_id, 'ckwc_subscription', true ) );
	}

	/**
	 * Test that bulk editing with an invalid Post Type doesn't error.
	 *
	 * @since   2.2.6
	 */
	public function testBulkEditWithInvalidPostType()
	{
		$this->bulkEdit( $this->shop_manager_id, 'invalid', [ $this->other_product_id ] );

		$this->assertEmpty( get_post_meta( $this->other_product_id, 'ckwc_subscription', true ) );
	}

	/**
	 * Test that bulk editing saves the setting on Products when the user can edit them.
	 *
	 * @since   2.2.6
	 */
	public function testBulkEdit()
	{
		$this->bulkEdit( $this->shop_manager_id, 'product', [ $this->vendor_product_id, $this->other_product_id ] );

		$this->assertEquals( 'tag:123', get_post_meta( $this->vendor_product_id, 'ckwc_subscription', true ) );
		$this->assertEquals( 'tag:123', get_post_meta( $this->other_product_id, 'ckwc_subscription', true ) );
	}

	/**
	 * Test that saving the meta box only saves the setting on Products the user can edit.
	 *
	 * @since   2.2.6
	 */
	public function testMetaBoxSaveOnlySavesProductsUserCanEdit()
	{
		wp_set_current_user( $this->vendor_id );
		$_POST = [
			'ckwc_nonce'        => wp_create_nonce( 'ckwc' ),
			'ckwc_subscription' => 'tag:123',
		];

		$admin = new \CKWC_Admin_Product();
		$admin->save( $this->vendor_product_id );
		$admin->save( $this->other_product_id );

		$this->assertEquals( 'tag:123', get_post_meta( $this->vendor_product_id, 'ckwc_subscription', true ) );
		$this->assertEmpty( get_post_meta( $this->other_product_id, 'ckwc_subscription', true ) );
	}

	/**
	 * Imports a configuration file setting the access token to `imported`, as the given user
	 * with a valid nonce.
	 *
	 * @since   2.3.1
	 *
	 * @param   int $user_id    User ID.
	 */
	private function importConfiguration( $user_id )
	{
		// WooCommerce only loads its settings class in the WordPress Administration.
		if ( ! class_exists( 'WC_Admin_Settings' ) ) {
			require_once WC_ABSPATH . 'includes/admin/class-wc-admin-settings.php';
		}

		// Write a configuration file, as uploaded.
		$file = wp_tempnam( 'ckwc-import' );
		file_put_contents( $file, wp_json_encode( [ 'settings' => [ 'access_token' => 'imported' ] ] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		// Submit the file as the user, with a valid nonce.
		wp_set_current_user( $user_id );
		$_REQUEST['_wpnonce']              = wp_create_nonce( 'woocommerce-settings' );
		$_FILES['woocommerce_ckwc_import'] = [
			'tmp_name' => $file,
			'error'    => 0,
		];

		$method = new \ReflectionMethod( WP_CKWC_Integration(), 'maybe_import_configuration' );
		$method->setAccessible( true );
		$method->invoke( WP_CKWC_Integration() );

		unset( $_FILES['woocommerce_ckwc_import'] );
		wp_delete_file( $file );
	}

	/**
	 * Runs a bulk edit request as the given user, setting the subscription to a Tag.
	 *
	 * @since   2.2.6
	 *
	 * @param   int    $user_id    User ID.
	 * @param   string $post_type  Post Type.
	 * @param   array  $post_ids   Post IDs.
	 */
	private function bulkEdit( $user_id, $post_type, $post_ids )
	{
		wp_set_current_user( $user_id );
		set_current_screen( 'edit-product' );

		$request  = [
			'action'            => 'edit',
			'bulk_edit'         => 'Update',
			'ckwc_nonce'        => wp_create_nonce( 'ckwc' ),
			'ckwc_subscription' => 'tag:123',
			'post_type'         => $post_type,
			'post'              => $post_ids,
		];
		$_REQUEST = $request;
		$_GET     = $request;

		$admin = new \CKWC_Admin_Bulk_Edit();
		$admin->bulk_edit_save();
	}
}
