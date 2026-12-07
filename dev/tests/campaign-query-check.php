<?php
/**
 * Check: campaign report queries.
 *
 * Run: ddev wp eval-file wp-content/plugins/epic-tracking/dev/tests/campaign-query-check.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/assert.php';

use EpicTracking\Database;

global $wpdb;

$sessions_table = $wpdb->prefix . 'epictr_sessions';
$visits_table   = $wpdb->prefix . 'epictr_visits';

$cleanup = static function () use ( $wpdb, $sessions_table, $visits_table ): void {
	foreach ( array( $sessions_table, $visits_table ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE visitor_id LIKE %s", 'epictr-test-q%' ) );
	}
};
$cleanup();

$mk_session = static function ( string $sid, string $visitor, array $utm, string $landing, string $started ) use ( $wpdb, $sessions_table ): void {
	$wpdb->insert(
		$sessions_table,
		array_merge(
			array(
				'session_id'       => $sid,
				'visitor_id'       => $visitor,
				'landing_page'     => $landing,
				'started_at'       => $started,
				'last_activity_at' => $started,
			),
			$utm
		)
	);
};
$mk_visit = static function ( string $sid, string $visitor, string $url, string $at ) use ( $wpdb, $visits_table ): void {
	$wpdb->insert(
		$visits_table,
		array(
			'visitor_id' => $visitor,
			'page_url'   => $url,
			'session_id' => $sid,
			'created_at' => $at,
		)
	);
};

$none = array( 'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '', 'utm_term' => '', 'utm_content' => '' );
$vx   = array( 'utm_source' => 'youtube', 'utm_medium' => 'video', 'utm_campaign' => 'c', 'utm_term' => '', 'utm_content' => 'video-x' );
$vxc  = array_merge( $vx, array( 'utm_source' => 'YouTube' ) );
$vy   = array_merge( $vx, array( 'utm_content' => 'video-y' ) );

$s = static fn( int $n ): string => sprintf( '00000000-0000-4000-8000-%012d', $n );

$mk_session( $s( 1 ), 'epictr-test-q1', $vx, '/a/', '2001-01-01 10:00:00' );
$mk_visit( $s( 1 ), 'epictr-test-q1', '/a/', '2001-01-01 10:00:00' );
$mk_visit( $s( 1 ), 'epictr-test-q1', '/pricing/', '2001-01-01 10:05:00' );
$mk_session( $s( 2 ), 'epictr-test-q1', $vxc, '/a/', '2001-01-01 12:00:00' );
$mk_visit( $s( 2 ), 'epictr-test-q1', '/a/', '2001-01-01 12:00:00' );
$mk_session( $s( 3 ), 'epictr-test-q2', $vx, '/b/', '2001-01-01 23:50:00' );
$mk_visit( $s( 3 ), 'epictr-test-q2', '/b/', '2001-01-01 23:50:00' );
$mk_visit( $s( 3 ), 'epictr-test-q2', '/pricing/', '2001-01-02 00:10:00' );
$mk_session( $s( 4 ), 'epictr-test-q3', $vy, '/pricing/', '2001-01-01 09:00:00' );
$mk_visit( $s( 4 ), 'epictr-test-q3', '/pricing/', '2001-01-01 09:00:00' );
$mk_session( $s( 5 ), 'epictr-test-q4', $none, '/a/', '2001-01-01 09:00:00' );
$mk_visit( $s( 5 ), 'epictr-test-q4', '/a/', '2001-01-01 09:00:00' );
$mk_session( $s( 6 ), 'epictr-test-q5', $vx, '/a/', '2001-01-02 01:00:00' );
$mk_visit( $s( 6 ), 'epictr-test-q5', '/a/', '2001-01-02 01:00:00' );

$from = '2001-01-01 00:00:00';
$to   = '2001-01-02 00:00:00';

$by = static function ( array $rows, string $key, string $val ): ?array {
	foreach ( $rows as $r ) {
		if ( strtolower( (string) $r[ $key ] ) === $val ) {
			return $r;
		}
	}
	return null;
};

$stats = Database::getCampaignStats( $from, $to );
epictr_assert( count( $stats ) === 2, 'getCampaignStats returns 2 groups' );
$x = $by( $stats, 'utm_content', 'video-x' );
$y = $by( $stats, 'utm_content', 'video-y' );
epictr_assert( $x && (int) $x['sessions'] === 3, 'video-x sessions = 3 (case-insensitive grouping)' );
epictr_assert( $x && (int) $x['visitors'] === 2, 'video-x visitors = 2' );
epictr_assert( $x && (int) $x['pageviews'] === 5, 'video-x pageviews = 5' );
epictr_assert( $y && (int) $y['sessions'] === 1 && (int) $y['pageviews'] === 1, 'video-y sessions 1, pageviews 1' );

epictr_assert( Database::getCampaignStatsCount( $from, $to ) === 2, 'getCampaignStatsCount = 2' );

$landing = Database::getCampaignLandingPages( $vx, $from, $to );
$la      = $by( $landing, 'page_url', '/a/' );
$lb      = $by( $landing, 'page_url', '/b/' );
epictr_assert( count( $landing ) === 2, 'landing pages: 2 rows' );
epictr_assert( $la && (int) $la['sessions'] === 2, 'landing /a/ = 2' );
epictr_assert( $lb && (int) $lb['sessions'] === 1, 'landing /b/ = 1' );
epictr_assert( $landing[0]['page_url'] === '/a/', 'landing ordered by sessions DESC' );

$pages = Database::getCampaignPages( $vx, $from, $to );
$pa    = $by( $pages, 'page_url', '/a/' );
$pp    = $by( $pages, 'page_url', '/pricing/' );
$pb    = $by( $pages, 'page_url', '/b/' );
epictr_assert( $pa && (int) $pa['sessions'] === 2 && (int) $pa['pageviews'] === 2, 'pages /a/ sessions 2 pageviews 2' );
epictr_assert( $pp && (int) $pp['sessions'] === 2 && (int) $pp['pageviews'] === 2, 'pages /pricing/ sessions 2 pageviews 2' );
epictr_assert( $pb && (int) $pb['sessions'] === 1, 'pages /b/ sessions 1' );

$pc = Database::getPageCampaigns( '/pricing/', $from, $to );
$cx = $by( $pc, 'utm_content', 'video-x' );
$cy = $by( $pc, 'utm_content', 'video-y' );
epictr_assert( $cx && (int) $cx['landed'] === 0 && (int) $cx['later'] === 2, 'page campaigns video-x landed 0 later 2' );
epictr_assert( $cy && (int) $cy['landed'] === 1 && (int) $cy['later'] === 0, 'page campaigns video-y landed 1 later 0' );

$safe = Database::getCampaignStats( $from, $to, 25, 1, 'sessions; DROP', 'DESC' );
epictr_assert( count( $safe ) === 2, 'invalid orderBy falls back without error' );

$first = Database::getFirstSessionDate();
epictr_assert( is_string( $first ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $first ) && $first <= '2001-01-01', 'getFirstSessionDate <= 2001-01-01' );

$cleanup();
epictr_assert( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$sessions_table} WHERE visitor_id LIKE 'epictr-test-q%'" ) === 0, 'fixture cleaned up' );
WP_CLI::success( 'campaign-query-check passed' );
