<?php
/**
 * Plugin Name: Kit App Server Recorder
 * Description: Records automation event requests to the Kit App Store app server in an option, returning a successful response, for end to end tests to assert against. Heartbeat requests return a successful response.
 *
 * @package CKWC
 * @author ConvertKit
 */

// Record automation event requests to the app server, instead of sending them.
add_filter(
	'pre_http_request',
	function ( $response, $parsed_args, $url ) {

		// Return a successful heartbeat, so the live app server, which doesn't know this test site, doesn't
		// respond with a 401 that would remove the site secret.
		if ( strpos( $url, '/api/sites/heartbeat' ) !== false ) {
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( array() ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}

		// Bail if this isn't an automation event request to the app server.
		if ( strpos( $url, '/api/automation-events' ) === false ) {
			return $response;
		}

		// Fetch the existing log.
		$log = get_option( 'kit_app_server_log', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}

		// Append this request to the log.
		$log[] = array(
			'url'           => $url,
			'method'        => isset( $parsed_args['method'] ) ? $parsed_args['method'] : 'GET',
			'authorization' => isset( $parsed_args['headers']['Authorization'] ) ? $parsed_args['headers']['Authorization'] : '',
			'body'          => is_string( $parsed_args['body'] ) ? json_decode( $parsed_args['body'], true ) : array(),
		);

		update_option( 'kit_app_server_log', $log, false );

		// Return the app server's response for a stored event.
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'id' => count( $log ) ) ),
			'response' => array(
				'code'    => 201,
				'message' => 'Created',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);
