<?php
/**
 * Check: session write layer and input sanitizing.
 *
 * Run: ddev wp eval-file wp-content/plugins/epic-tracking/dev/tests/session-write-check.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/assert.php';

use EpicTracking\Database;
use EpicTracking\Session;

global $wpdb;

$tables = array(
	$wpdb->prefix . 'epictr_sessions',
	$wpdb->prefix . 'epictr_visits',
	$wpdb->prefix . 'epictr_event_log',
);
$cleanup = static function () use ( $wpdb, $tables ): void {
	foreach ( $tables as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE visitor_id LIKE %s", 'epictr-test-%' ) );
	}
};
$cleanup();

epictr_assert( Session::sanitizeId( '3F2504E0-4F89-41D3-9A0C-0305E82C3301' ) === '3f2504e0-4f89-41d3-9a0c-0305e82c3301', 'uppercase uuid normalised' );
epictr_assert( Session::sanitizeId( "'; DROP TABLE x;--" ) === '', 'garbage id rejected' );
epictr_assert( Session::sanitizeId( str_repeat( 'a', 200 ) ) === '', 'long id rejected' );
epictr_assert( Session::sanitizeId( '' ) === '', 'empty id stays empty' );
epictr_assert( Session::sanitizeUtm( '  <b>Video X</b> ' ) === 'Video X', 'utm sanitized + trimmed' );
epictr_assert( mb_strlen( Session::sanitizeUtm( str_repeat( 'x', 400 ) ) ) === 255, 'utm truncated to 255' );

$sid  = '11111111-1111-4111-8111-111111111111';
$utmA = array( 'utm_source' => 'youtube', 'utm_medium' => 'video', 'utm_campaign' => 'c1', 'utm_term' => '', 'utm_content' => 'video-x' );
$utmB = array( 'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'c2', 'utm_term' => '', 'utm_content' => '' );

Database::upsertSession( $sid, 'epictr-test-1', '/landing/', 'https://youtube.com/', $utmA, 'desktop', 'Chrome', 'macOS', 'Netherlands', 'NL' );
$first = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tables[0]} WHERE session_id = %s", $sid ), ARRAY_A );
epictr_assert( $first && $first['started_at'] === $first['last_activity_at'], 'started_at equals last_activity_at on insert' );
$dbNow = $wpdb->get_var( 'SELECT NOW()' );
epictr_assert( abs( strtotime( $first['started_at'] ) - strtotime( $dbNow ) ) < 120, 'started_at uses the DB clock (NOW())' );

Database::upsertSession( $sid, 'epictr-test-1', '/second/', '', $utmB, 'desktop', 'Chrome', 'macOS', 'Netherlands', 'NL' );

$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tables[0]} WHERE session_id = %s", $sid ) );
$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tables[0]} WHERE session_id = %s", $sid ), ARRAY_A );
epictr_assert( $count === 1, 'race: exactly one session row' );
epictr_assert( (int) $row['pageviews'] === 2, 'pageviews incremented' );
epictr_assert( $row['landing_page'] === '/landing/' && $row['utm_source'] === 'youtube', 'first-insert attributes kept' );

// touchSession bumps last_activity_at only.
$wpdb->update( $tables[0], array( 'last_activity_at' => '2001-01-01 00:00:00' ), array( 'session_id' => $sid ) );
Database::touchSession( $sid );
$touched = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tables[0]} WHERE session_id = %s", $sid ), ARRAY_A );
epictr_assert( $touched['last_activity_at'] > '2001-01-01 00:00:00' && (int) $touched['pageviews'] === 2, 'touchSession updates last_activity_at only' );
Database::touchSession( '' );

Database::upsertSession( '', 'epictr-test-2', '/x/', '', $utmA, '', '', '', '', '' );
$none = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tables[0]} WHERE visitor_id = %s", 'epictr-test-2' ) );
epictr_assert( $none === 0, 'empty session id writes nothing' );

Database::logVisit( 'epictr-test-1', '/landing/', '', 'UA', 'desktop', 'Chrome', 'macOS', 'Netherlands', 'NL', $sid );
$v = $wpdb->get_var( $wpdb->prepare( "SELECT session_id FROM {$tables[1]} WHERE visitor_id = %s", 'epictr-test-1' ) );
epictr_assert( $v === $sid, 'visit linked to session' );

Database::logEvent( 1, 'epictr-test-1', '/landing/', $sid );
$e = $wpdb->get_var( $wpdb->prepare( "SELECT session_id FROM {$tables[2]} WHERE visitor_id = %s", 'epictr-test-1' ) );
epictr_assert( $e === $sid, 'event linked to session' );

Database::logVisit( 'epictr-test-3', '/old/', '', 'UA' );
$old = $wpdb->get_var( $wpdb->prepare( "SELECT session_id FROM {$tables[1]} WHERE visitor_id = %s", 'epictr-test-3' ) );
epictr_assert( (string) $old === '', 'logVisit without session id still works' );

$cleanup();

WP_CLI::success( 'session-write-check passed' );
