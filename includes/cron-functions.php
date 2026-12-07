<?php
/**
 * ConvertKit for WooCommerce Cron functions.
 *
 * @package CKWC
 * @author ConvertKit
 */

/**
 * Send abandoned carts to Kit's Abandoned checkout automation event
 * by checking the WooCommerce sessions table.
 *
 * @since   2.0.5
 */
function ckwc_abandoned_cart() {

	// Bail if the integration is unavailable.
	if ( ! function_exists( 'WP_CKWC_Integration' ) ) {
		return;
	}

	// Bail if the integration is not enabled.
	if ( ! WP_CKWC_Integration()->is_enabled() ) {
		return;
	}

	// Bail if Abandoned Cart is not enabled.
	if ( ! WP_CKWC_Integration()->get_option_bool( 'abandoned_cart' ) ) {
		return;
	}

	// Bail if this site isn't registered with the Kit App Store app server.
	if ( empty( WP_CKWC_Integration()->get_option( 'app_server_site_secret' ) ) ) {
		return;
	}

	// Calculate the threshold.
	$threshold = time() - ( absint( WP_CKWC_Integration()->get_option( 'abandoned_cart_threshold' ) ) * MINUTE_IN_SECONDS );

	// Setup the API.
	$api = new CKWC_API(
		CKWC_OAUTH_CLIENT_ID,
		CKWC_OAUTH_CLIENT_REDIRECT_URI,
		WP_CKWC_Integration()->get_option( 'access_token' ),
		WP_CKWC_Integration()->get_option( 'refresh_token' ),
		WP_CKWC_Integration()->get_option_bool( 'debug' )
	);

	// Get WooCommerce sessions.
	// WooCommerce does not provide a public native function to fetch all sessions.
	// We must continue to use a direct query to the woocommerce_sessions table.
	global $wpdb;
	$results = $wpdb->get_results( "SELECT session_key, session_value FROM {$wpdb->prefix}woocommerce_sessions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	foreach ( $results as $row ) {
		// Get the session data.
		$session_data = maybe_unserialize( $row->session_value );

		// If no email or timestamp is set, continue.
		if ( empty( $session_data['ckwc_abandoned_cart_email'] ) || empty( $session_data['ckwc_abandoned_cart_timestamp'] ) ) {
			continue;
		}

		// If the cart is empty, continue.
		if ( empty( $session_data['cart'] ) || empty( maybe_unserialize( $session_data['cart'] ) ) ) {
			continue;
		}

		$email     = $session_data['ckwc_abandoned_cart_email'];
		$timestamp = intval( $session_data['ckwc_abandoned_cart_timestamp'] );

		// Check if cart looks abandoned.
		if ( $timestamp < $threshold ) {
			// Create subscriber, and send the abandoned checkout event for Kit's automation event node.
			$sent       = false;
			$subscriber = $api->create_subscriber( $email );
			if ( ! is_wp_error( $subscriber ) && isset( $subscriber['subscriber']['id'] ) ) {
				$sent = WP_CKWC_Integration()->send_automation_event( 'abandoned_checkout', $subscriber['subscriber']['id'], ckwc_get_abandoned_cart_context( $session_data ) );
				$sent = ! is_wp_error( $sent ) && $sent;

				// Remember the subscriber, to send the product purchased event if they complete checkout.
				if ( $sent ) {
					set_transient( ckwc_get_abandoned_cart_transient_name( $email ), $subscriber['subscriber']['id'], 30 * DAY_IN_SECONDS );
				}
			}

			// If sending failed (e.g. the App Server timed out), retry on the next run, up to 3 attempts.
			$attempts = ( isset( $session_data['ckwc_abandoned_cart_attempts'] ) ? absint( $session_data['ckwc_abandoned_cart_attempts'] ) : 0 ) + 1;
			if ( ! $sent && $attempts < 3 ) {
				$session_data['ckwc_abandoned_cart_attempts'] = $attempts;
			} else {
				// Remove session data so we don't trigger this email again.
				unset( $session_data['ckwc_abandoned_cart_email'] );
				unset( $session_data['ckwc_abandoned_cart_timestamp'] );
				unset( $session_data['ckwc_abandoned_cart_attempts'] );
			}

			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prefix . 'woocommerce_sessions',
				array( 'session_value' => maybe_serialize( $session_data ) ),
				array( 'session_key' => $row->session_key ),
				array( '%s' ),
				array( '%s' )
			);
		}
	}

}
add_action( 'ckwc_abandoned_cart', 'ckwc_abandoned_cart' );

/**
 * Send a daily heartbeat to the Kit App Store app server, so it knows the site is still connected,
 * with the Plugin, WordPress, PHP and WooCommerce versions.
 *
 * @since   2.3.0
 */
function ckwc_app_server_heartbeat() {

	// Bail if the integration is unavailable.
	if ( ! function_exists( 'WP_CKWC_Integration' ) ) {
		return;
	}

	// Bail if this site isn't registered with the Kit App Store app server.
	$site_secret = WP_CKWC_Integration()->get_option( 'app_server_site_secret' );
	if ( empty( $site_secret ) ) {
		return;
	}

	$result = ckwc_get_app_server()->heartbeat( $site_secret );

	// If the app server no longer recognises the site, forget its secret, so the creator is asked to reconnect.
	if ( is_wp_error( $result ) && 401 === ( $result->get_error_data()['status'] ?? 0 ) ) {
		WP_CKWC_Integration()->update_option( 'app_server_site_secret', '' );
	}

}

// Register action to run above function; this action is created by the Action Scheduler in ckwc_schedule_actions().
add_action( 'ckwc_app_server_heartbeat', 'ckwc_app_server_heartbeat' );

/**
 * Refresh the OAuth access token, triggered by WordPress' Cron.
 *
 * @since   1.9.8
 */
function ckwc_refresh_token() {

	// Bail if the integration is unavailable.
	if ( ! function_exists( 'WP_CKWC_Integration' ) ) {
		return;
	}

	// Bail if the integration is not enabled.
	if ( ! WP_CKWC_Integration()->is_enabled() ) {
		return;
	}

	// Bail if no access and refresh token exists.
	if ( empty( WP_CKWC_Integration()->get_option( 'access_token' ) ) ) {
		return;
	}
	if ( empty( WP_CKWC_Integration()->get_option( 'refresh_token' ) ) ) {
		return;
	}

	// Initialize the API.
	$api = new CKWC_API(
		CKWC_OAUTH_CLIENT_ID,
		CKWC_OAUTH_CLIENT_REDIRECT_URI,
		WP_CKWC_Integration()->get_option( 'access_token' ),
		WP_CKWC_Integration()->get_option( 'refresh_token' ),
		WP_CKWC_Integration()->get_option_bool( 'debug' )
	);

	// Refresh the token.
	$result = $api->refresh_token();

	// If an error occured, don't save the new tokens.
	// Logging is handled by the CKWC_API class.
	if ( is_wp_error( $result ) ) {
		return;
	}

	// Update settings with new tokens.
	WP_CKWC_Integration()->update_option( 'access_token', $result['access_token'] );
	WP_CKWC_Integration()->update_option( 'refresh_token', $result['refresh_token'] );
	WP_CKWC_Integration()->update_option( 'token_expires', ( time() + $result['expires_in'] ) );

}

// Register action to run above function; this action is created by WordPress' wp_schedule_event() function
// in ckwc_plugin_activate().
add_action( 'ckwc_refresh_token', 'ckwc_refresh_token' );
