<?php

namespace Tests;

use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * Tests for the CKWC_API class.
 *
 * @since   1.5.7
 */
class APITest extends \Codeception\TestCase\WPTestCase
{
	/**
	 * The testing implementation.
	 *
	 * @var \WpunitTester.
	 */
	protected $tester;

	/**
	 * Holds the ConvertKit API class.
	 *
	 * @since   1.5.7
	 *
	 * @var     CKWC_API
	 */
	private $api;

	/**
	 * Performs actions before each test.
	 *
	 * @since   1.5.7
	 */
	public function setUp(): void
	{
		parent::setUp();

		// Activate Plugin, to include the Plugin's constants in tests.
		activate_plugins('woocommerce/woocommerce.php');
		activate_plugins('convertkit-woocommerce/woocommerce-convertkit.php');

		// Initialize the classes we want to test.
		$this->api = new \CKWC_API(
			$_ENV['CONVERTKIT_OAUTH_CLIENT_ID'],
			$_ENV['KIT_OAUTH_REDIRECT_URI'],
			$_ENV['CONVERTKIT_OAUTH_ACCESS_TOKEN'],
			$_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN']
		);
	}

	/**
	 * Performs actions after each test.
	 *
	 * @since   1.5.7
	 */
	public function tearDown(): void
	{
		// Destroy the classes we tested.
		unset($this->api);

		parent::tearDown();
	}

	/**
	 * Test that the Access Token is refreshed when a call is made to the API
	 * using an expired Access Token, and that the new tokens are saved in
	 * the Plugin settings.
	 *
	 * @since   1.8.0
	 */
	public function testAccessTokenRefreshedAndSavedWhenExpired()
	{
		// Confirm no Access or Refresh Token exists in the Plugin settings.
		$this->assertEquals( '', WP_CKWC_Integration()->get_access_token() );
		$this->assertEquals( '', WP_CKWC_Integration()->get_refresh_token() );

		// Filter requests to mock the token expiry and refreshing the token.
		add_filter( 'pre_http_request', array( $this, 'mockAccessTokenExpiredResponse' ), 10, 3 );
		add_filter( 'pre_http_request', array( $this, 'mockTokenResponse' ), 10, 3 );

		// Run request, which will trigger the above filters as if the token expired and refreshes automatically.
		$result = $this->api->get_account();

		// Confirm "new" tokens now exist in the Plugin's settings, which confirms the `convertkit_api_refresh_token` hook was called when
		// the tokens were refreshed.
		$this->assertEquals( $_ENV['CONVERTKIT_OAUTH_ACCESS_TOKEN'], WP_CKWC_Integration()->get_access_token() );
		$this->assertEquals( $_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN'], WP_CKWC_Integration()->get_refresh_token() );
	}

	/**
	 * Test that the Access Token, Refresh Token and Token Expiry are deleted from the Plugin's settings
	 * when the Access Token used is invalid.
	 *
	 * @since   2.0.2
	 */
	public function testAccessTokenDeletedWhenInvalid()
	{
		// Save an invalid access token and refresh token in the Plugin's settings.
		WP_CKWC_Integration()->update_option( 'access_token', 'invalidAccessToken' );
		WP_CKWC_Integration()->update_option( 'refresh_token', $_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN'] );
		WP_CKWC_Integration()->update_option( 'token_expires', time() + 10000 );

		// Confirm the tokens saved.
		$this->assertEquals( 'invalidAccessToken', WP_CKWC_Integration()->get_access_token() );
		$this->assertEquals( $_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN'], WP_CKWC_Integration()->get_refresh_token() );

		// Initialize the API using the invalid access token.
		$api = new \CKWC_API(
			$_ENV['CONVERTKIT_OAUTH_CLIENT_ID'],
			$_ENV['KIT_OAUTH_REDIRECT_URI'],
			WP_CKWC_Integration()->get_access_token(),
			WP_CKWC_Integration()->get_refresh_token()
		);

		// Run request.
		$result = $api->get_account();

		// Confirm a WP_Error is returned.
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertEquals( 'convertkit_api_error', $result->get_error_code() );
		$this->assertEquals( 'The access token is invalid', $result->get_error_message() );

		// Confirm tokens removed from the Plugin's settings, which confirms the `convertkit_api_access_token_invalid` hook was called when the tokens were deleted.
		$this->assertEmpty( WP_CKWC_Integration()->get_access_token() );
		$this->assertEmpty( WP_CKWC_Integration()->get_refresh_token() );
	}

	/**
	 * Test that credentials aren't deleted when a request using the previous access token fails
	 * with a 401, as another request has already refreshed the tokens.
	 *
	 * @since   2.3.1
	 */
	public function testCredentialsNotDeletedWhenPreviousAccessTokenInvalid()
	{
		$this->saveTokens( 'newAccessToken' );

		ckwc_maybe_delete_credentials( $this->getInvalidAccessTokenError(), CKWC_OAUTH_CLIENT_ID, 'oldAccessToken' );

		// Confirm the tokens remain, and no notice was added.
		$this->assertEquals( 'newAccessToken', WP_CKWC_Integration()->get_access_token() );
		$this->assertEquals( 'newRefreshToken', WP_CKWC_Integration()->get_refresh_token() );
		$this->assertNotContains( 'authorization_failed', (array) WP_CKWC()->get_class( 'admin_notices' )->get() );
	}

	/**
	 * Test that credentials aren't deleted when a request using the previous access token fails
	 * with a 401, and that request's settings still hold the previous access token.
	 *
	 * @since   2.3.1
	 */
	public function testCredentialsNotDeletedWhenPreviousAccessTokenInvalidAndSettingsCached()
	{
		global $wpdb;

		// Save the previous tokens, loading them into the integration's settings and the options cache.
		$this->saveTokens( 'oldAccessToken' );
		$option_key = WP_CKWC_Integration()->get_option_key();

		// Save the new tokens directly in the database, as another request would, leaving the settings stale.
		$wpdb->update(
			$wpdb->options,
			[
				'option_value' => maybe_serialize(
					array_merge(
						get_option( $option_key ),
						[
							'access_token'  => 'newAccessToken',
							'refresh_token' => 'newRefreshToken',
						]
					)
				),
			],
			[ 'option_name' => $option_key ]
		);
		$this->assertEquals( 'oldAccessToken', WP_CKWC_Integration()->get_access_token() );

		ckwc_maybe_delete_credentials( $this->getInvalidAccessTokenError(), CKWC_OAUTH_CLIENT_ID, 'oldAccessToken' );

		// Confirm the new tokens remain in the database.
		$stored = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option_key ) ) );
		$this->assertEquals( 'newAccessToken', $stored['access_token'] );
		$this->assertEquals( 'newRefreshToken', $stored['refresh_token'] );
	}

	/**
	 * Test that credentials are deleted, and the authorization failed notice added, when a request
	 * using the stored access token fails with a 401.
	 *
	 * @since   2.3.1
	 */
	public function testCredentialsDeletedWhenCurrentAccessTokenInvalid()
	{
		$this->saveTokens( 'newAccessToken' );

		ckwc_maybe_delete_credentials( $this->getInvalidAccessTokenError(), CKWC_OAUTH_CLIENT_ID, 'newAccessToken' );

		// Confirm the tokens were deleted, and the notice added.
		$this->assertEmpty( WP_CKWC_Integration()->get_access_token() );
		$this->assertEmpty( WP_CKWC_Integration()->get_refresh_token() );
		$this->assertContains( 'authorization_failed', (array) WP_CKWC()->get_class( 'admin_notices' )->get() );
	}

	/**
	 * Test that credentials are deleted when a 401 occurs and the access token used isn't known,
	 * as before the access token was passed.
	 *
	 * @since   2.3.1
	 */
	public function testCredentialsDeletedWhenAccessTokenNotSpecified()
	{
		$this->saveTokens( 'newAccessToken' );

		ckwc_maybe_delete_credentials( $this->getInvalidAccessTokenError(), CKWC_OAUTH_CLIENT_ID );

		$this->assertEmpty( WP_CKWC_Integration()->get_access_token() );
	}

	/**
	 * Test that credentials aren't deleted when a resource refresh fails with a 401 using the access
	 * token the resource was initialized with, and another request refreshed the tokens in between.
	 *
	 * @since   2.3.1
	 */
	public function testCredentialsNotDeletedWhenResourceRefreshUsesPreviousAccessToken()
	{
		// Initialize the resource with the previous tokens.
		WP_CKWC_Integration()->update_option( 'enabled', 'yes' );
		$this->saveTokens( 'oldAccessToken' );
		$resource = new \CKWC_Resource_Tags();

		// Save the new tokens, as another request would, so they're read if the resource reads the settings again.
		WP_CKWC_Integration()->update_option( 'access_token', 'newAccessToken' );

		// Refresh the resource, which fails with a 401 using the previous access token.
		add_filter( 'pre_http_request', array( $this, 'mockAccessTokenInvalidResponse' ), 10, 3 );
		$result = $resource->refresh();
		remove_filter( 'pre_http_request', array( $this, 'mockAccessTokenInvalidResponse' ) );
		WP_CKWC_Integration()->update_option( 'enabled', 'no' );
		$this->assertInstanceOf( 'WP_Error', $result );

		// Confirm the new tokens remain.
		$this->assertEquals( 'newAccessToken', WP_CKWC_Integration()->get_access_token() );
		$this->assertEquals( 'newRefreshToken', WP_CKWC_Integration()->get_refresh_token() );
	}

	/**
	 * Mocks an API response as if the access token used is invalid.
	 *
	 * @since   2.3.1
	 *
	 * @param   mixed  $response       HTTP Response.
	 * @param   array  $parsed_args    Request arguments.
	 * @param   string $url            Request URL.
	 * @return  mixed
	 */
	public function mockAccessTokenInvalidResponse( $response, $parsed_args, $url )
	{
		// Only mock requests made to the Kit API.
		if ( strpos( $url, 'https://api.kit.com/v4/' ) === false ) {
			return $response;
		}

		return array(
			'headers'       => array(),
			'body'          => wp_json_encode(
				array(
					'errors' => array(
						'The access token is invalid',
					),
				)
			),
			'response'      => array(
				'code'    => 401,
				'message' => 'The access token is invalid',
			),
			'cookies'       => array(),
			'http_response' => null,
		);
	}

	/**
	 * Saves the given access token, with a refresh token and expiry, in the Plugin's settings.
	 *
	 * @since   2.3.1
	 *
	 * @param   string $accessToken    Access Token.
	 */
	private function saveTokens( $accessToken )
	{
		delete_option( 'ckwc-admin-notices' );

		WP_CKWC_Integration()->update_option( 'access_token', $accessToken );
		WP_CKWC_Integration()->update_option( 'refresh_token', 'newRefreshToken' );
		WP_CKWC_Integration()->update_option( 'token_expires', time() + 10000 );
	}

	/**
	 * Returns the error the API returns when an invalid access token is used.
	 *
	 * @since   2.3.1
	 *
	 * @return  \WP_Error
	 */
	private function getInvalidAccessTokenError()
	{
		return new \WP_Error( 'convertkit_api_error', 'The access token is invalid', 401 );
	}

	/**
	 * Test that the Access Token, Refresh Token and Token Expiry are saved in the Plugin's settings
	 * when an access token is obtained.
	 *
	 * @since   2.2.5
	 */
	public function testAccessTokenSavedWhenObtained()
	{
		// Confirm no Access or Refresh Token exists in the Plugin settings.
		$this->assertEmpty( WP_CKWC_Integration()->get_access_token() );
		$this->assertEmpty( WP_CKWC_Integration()->get_refresh_token() );

		// Mock request as if the API returned an access and refresh token.
		add_filter( 'pre_http_request', array( $this, 'mockTokenResponse' ), 10, 3 );

		// Run request, as if the access token was obtained successfully.
		$this->api->get_access_token( 'mockAuthCode' );

		// Confirm the tokens and expiry were saved by the `convertkit_api_get_access_token` hook.
		$this->assertEquals( $_ENV['CONVERTKIT_OAUTH_ACCESS_TOKEN'], WP_CKWC_Integration()->get_access_token() );
		$this->assertEquals( $_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN'], WP_CKWC_Integration()->get_refresh_token() );
		$this->assertGreaterThanOrEqual( time() + 10000 - 5, (int) WP_CKWC_Integration()->get_option( 'token_expires' ) );
	}

	/**
	 * Test that a WordPress Cron event is created when an access token is obtained.
	 *
	 * @since   1.9.8
	 */
	public function testCronEventCreatedWhenAccessTokenObtained()
	{
		// Mock request as if the API returned an access and refresh token when a request
		// was made to refresh the token.
		add_filter( 'pre_http_request', array( $this, 'mockTokenResponse' ), 10, 3 );

		// Run request, as if the access token was obtained successfully.
		$result = $this->api->get_access_token( 'mockAuthCode' );

		// Confirm the Cron event to refresh the access token was created, and the timestamp to
		// run the refresh token call matches the expiry of the access token.
		$nextScheduledTimestamp = wp_next_scheduled( 'ckwc_refresh_token' );
		$this->assertGreaterThanOrEqual( $nextScheduledTimestamp, time() + 10000 );
	}

	/**
	 * Test that a WordPress Cron event is created when an access token is refreshed.
	 *
	 * @since   1.9.8
	 */
	public function testCronEventCreatedWhenTokenRefreshed()
	{
		// Mock request as if the API returned an access and refresh token when a request
		// was made to refresh the token.
		add_filter( 'pre_http_request', array( $this, 'mockTokenResponse' ), 10, 3 );

		// Run request, as if the token was refreshed.
		$result = $this->api->refresh_token();

		// Confirm the Cron event to refresh the access token was created, and the timestamp to
		// run the refresh token call matches the expiry of the access token.
		$nextScheduledTimestamp = wp_next_scheduled( 'ckwc_refresh_token' );
		$this->assertGreaterThanOrEqual( $nextScheduledTimestamp, time() + 10000 );
	}

	/**
	 * Test that the access token and refresh token are deleted from the Plugin's settings
	 * when the access token is revoked.
	 *
	 * @since   2.1.3
	 */
	public function testCredentialsDeletedAndInvalidWhenRevoked()
	{
		// Initialize the API without an access token or refresh token.
		$api = new \CKWC_API(
			$_ENV['CONVERTKIT_OAUTH_CLIENT_ID'],
			$_ENV['KIT_OAUTH_REDIRECT_URI']
		);

		// Generate an access token by API key and secret.
		$result = $api->get_access_token_by_api_key_and_secret(
			$_ENV['CONVERTKIT_API_KEY'],
			$_ENV['CONVERTKIT_API_SECRET'],
			wp_generate_password( 10, false ) // Random tenant name to produce a token for this request only.
		);

		// Store the access token in the Plugin's settings.
		WP_CKWC_Integration()->update_option( 'access_token', $result['oauth']['access_token'] );
		WP_CKWC_Integration()->update_option( 'refresh_token', $result['oauth']['refresh_token'] );
		WP_CKWC_Integration()->update_option( 'token_expires', $result['oauth']['expires_at'] );

		// Initialize the API with the access token and refresh token.
		$api = new \CKWC_API(
			$_ENV['CONVERTKIT_OAUTH_CLIENT_ID'],
			$_ENV['KIT_OAUTH_REDIRECT_URI'],
			WP_CKWC_Integration()->get_access_token(),
			WP_CKWC_Integration()->get_refresh_token()
		);

		// Confirm the token works when making an authenticated request.
		$this->assertNotInstanceOf( 'WP_Error', $api->get_account() );

		// Revoke the access and refresh tokens.
		$api->revoke_tokens();

		// Confirm the access token and refresh token are deleted from the Plugin's settings.
		$this->assertEmpty( WP_CKWC_Integration()->get_access_token() );
		$this->assertEmpty( WP_CKWC_Integration()->get_refresh_token() );

		// Initialize the API with the (now revoked) access token and refresh token.
		// revoke_tokens() will have removed the access token and refresh token from the API class, so we need to provide them again
		// to test they're revoked.
		$api = new \CKWC_API(
			$_ENV['CONVERTKIT_OAUTH_CLIENT_ID'],
			$_ENV['CONVERTKIT_OAUTH_REDIRECT_URI'],
			$result['oauth']['access_token'],
			$result['oauth']['refresh_token']
		);

		// Confirm attempting to use the revoked access token no longer works.
		$this->assertInstanceOf( 'WP_Error', $api->get_account() );

		// Confirm attempting to use the revoked refresh token no longer works.
		$this->assertInstanceOf( 'WP_Error', $api->refresh_token() );
	}

	/**
	 * Test that the User Agent string is in the expected format and
	 * includes the Plugin's name and version number.
	 *
	 * @since   1.5.7
	 */
	public function testUserAgent()
	{
		// When an API call is made, inspect the user-agent argument.
		add_filter(
			'http_request_args',
			function($args, $url) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
				$this->assertStringContainsString(
					CKWC_PLUGIN_NAME . '/' . CKWC_PLUGIN_VERSION,
					$args['user-agent']
				);
				return $args;
			},
			10,
			2
		);

		// Perform a request.
		$result = $this->api->get_account();
	}

	/**
	 * Mocks an API response as if the Access Token expired.
	 *
	 * @since   1.8.0
	 *
	 * @param   mixed  $response       HTTP Response.
	 * @param   array  $parsed_args    Request arguments.
	 * @param   string $url            Request URL.
	 * @return  mixed
	 */
	public function mockAccessTokenExpiredResponse( $response, $parsed_args, $url )
	{
		// Only mock requests made to the /account endpoint.
		if ( strpos( $url, 'https://api.kit.com/v4/account' ) === false ) {
			return $response;
		}

		// Remove this filter, so we don't end up in a loop when retrying the request.
		remove_filter( 'pre_http_request', array( $this, 'mockAccessTokenExpiredResponse' ) );

		// Return a 401 unauthorized response with the errors body as if the API
		// returned "The access token expired".
		return array(
			'headers'       => array(),
			'body'          => wp_json_encode(
				array(
					'errors' => array(
						'The access token expired',
					),
				)
			),
			'response'      => array(
				'code'    => 401,
				'message' => 'The access token expired',
			),
			'cookies'       => array(),
			'http_response' => null,
		);
	}

	/**
	 * Mocks an API response as if a refresh token was used to fetch new tokens.
	 *
	 * @since   1.8.0
	 *
	 * @param   mixed  $response       HTTP Response.
	 * @param   array  $parsed_args    Request arguments.
	 * @param   string $url            Request URL.
	 * @return  mixed
	 */
	public function mockTokenResponse( $response, $parsed_args, $url )
	{
		// Only mock requests made to the /token endpoint.
		if ( strpos( $url, 'https://api.kit.com/oauth/token' ) === false ) {
			return $response;
		}

		// Remove this filter, so we don't end up in a loop when retrying the request.
		remove_filter( 'pre_http_request', array( $this, 'mockTokenResponse' ) );

		// Return a mock access and refresh token for this API request, as calling
		// refresh_token results in a new access and refresh token being provided,
		// which would result in other tests breaking due to changed tokens.
		return array(
			'headers'       => array(),
			'body'          => wp_json_encode(
				array(
					'access_token'  => $_ENV['CONVERTKIT_OAUTH_ACCESS_TOKEN'],
					'refresh_token' => $_ENV['CONVERTKIT_OAUTH_REFRESH_TOKEN'],
					'token_type'    => 'bearer',
					'created_at'    => 1735660800, // When the access token was created.
					'expires_in'    => 10000, // When the access token will expire, relative to the time the request was made.
					'scope'         => 'public',
				)
			),
			'response'      => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'       => array(),
			'http_response' => null,
		);
	}
}
