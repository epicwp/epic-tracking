<?php
/**
 * Schema check: sessions table and session_id columns.
 *
 * Run: ddev wp eval-file wp-content/plugins/epic-tracking/dev/tests/schema-check.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/assert.php';

global $wpdb;

\EpicTracking\Database::maybeUpgrade();

epictr_assert(
	get_option( 'epictr_db_version' ) === \EpicTracking\Database::DB_VERSION,
	'db version option equals Database::DB_VERSION'
);

$sessions = $wpdb->prefix . 'epictr_sessions';
epictr_assert(
	$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sessions ) ) === $sessions,
	'sessions table exists'
);

foreach ( array( 'epictr_visits', 'epictr_event_log' ) as $name ) {
	$table = $wpdb->prefix . $name;
	epictr_assert(
		(bool) $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'session_id'" ),
		"{$name} has session_id column"
	);
	epictr_assert(
		(bool) $wpdb->get_row( "SHOW INDEX FROM {$table} WHERE Key_name = 'session_id'" ),
		"{$name} has session_id index"
	);
}

$idx = $wpdb->get_row( "SHOW INDEX FROM {$sessions} WHERE Key_name = 'session_id'" );
epictr_assert( $idx && (int) $idx->Non_unique === 0, 'sessions.session_id index is UNIQUE' );

foreach ( array( 'visitor_id', 'started_at', 'utm_source', 'utm_campaign' ) as $key ) {
	epictr_assert(
		(bool) $wpdb->get_row( "SHOW INDEX FROM {$sessions} WHERE Key_name = '{$key}'" ),
		"sessions has {$key} index"
	);
}

// Migration lock: a fresh lock blocks migrating, a stale one is overridden.
update_option( 'epictr_db_version', '1.0.0' );
update_option( 'epictr_db_upgrading', time(), false );
\EpicTracking\Database::maybeUpgrade();
epictr_assert( get_option( 'epictr_db_version' ) === '1.0.0', 'fresh lock blocks migration' );

update_option( 'epictr_db_upgrading', time() - 700, false );
\EpicTracking\Database::maybeUpgrade();
epictr_assert( get_option( 'epictr_db_version' ) === \EpicTracking\Database::DB_VERSION, 'stale lock is overridden and migration runs' );
epictr_assert( get_option( 'epictr_db_upgrading', false ) === false, 'lock removed after migration' );

WP_CLI::success( 'schema-check passed' );
