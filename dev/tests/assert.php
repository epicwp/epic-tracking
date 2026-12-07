<?php
/**
 * Minimal assertion helper for WP-CLI check scripts (dev only).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'epictr_assert' ) ) {
	function epictr_assert( bool $cond, string $msg ): void {
		if ( $cond ) {
			WP_CLI::log( 'PASS: ' . $msg );
		} else {
			WP_CLI::error( 'FAIL: ' . $msg );
		}
	}
}
