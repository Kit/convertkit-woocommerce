<?php
/**
 * Prevents the "Function _load_textdomain_just_in_time was called incorrectly"
 * notice from being output when WP_DEBUG is enabled, so tests checking for PHP
 * notices aren't affected by third party Plugins.
 *
 * Other calls to `_doing_it_wrong` still output their PHP notices.
 *
 * @package CKWC
 * @author Kit
 */

add_filter(
	'doing_it_wrong_trigger_error',
	function ( $trigger, $function_name ) {
		// Ignore notices for `_load_textdomain_just_in_time`.
		if ( $function_name === '_load_textdomain_just_in_time' ) {
			return false;
		}

		return $trigger;
	},
	10,
	2
);
