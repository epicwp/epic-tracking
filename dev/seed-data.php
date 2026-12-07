<?php
/**
 * Seed dummy data for screenshot creation.
 *
 * Usage: wp eval-file dev/seed-data.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$events_table    = $wpdb->prefix . 'epictr_events';
$visits_table    = $wpdb->prefix . 'epictr_visits';
$event_log_table = $wpdb->prefix . 'epictr_event_log';
$sessions_table  = $wpdb->prefix . 'epictr_sessions';

// Check tables exist.
if ( ! $wpdb->get_var( "SHOW TABLES LIKE '{$events_table}'" ) ) {
	WP_CLI::error( 'Tables do not exist. Activate the plugin first.' );
}

// Check if data already exists.
$existing = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$events_table}" );
if ( $existing > 0 ) {
	WP_CLI::error( 'Tables already contain data. Run cleanup-data.php first.' );
}

WP_CLI::log( 'Seeding dummy data...' );

// ─── Events ───────────────────────────────────────────────────────────

$events = array(
	array( '/',                      'a.btn-buy-now',        'Buy Now Button',      'buy-now' ),
	array( '/',                      'form#newsletter .btn', 'Newsletter Signup',   'newsletter-signup' ),
	array( '/pricing/',              'a.btn-start-trial',    'Start Free Trial',    'start-trial' ),
	array( '/pricing/',              'a.compare-plans',      'Compare Plans',       'compare-plans' ),
	array( '/contact/',              'form#contact .submit', 'Submit Contact Form', 'contact-submit' ),
	array( '/blog/getting-started/', 'a.download-guide',     'Download Guide',      'download-guide' ),
	array( '/products/',             'button.add-to-cart',   'Add to Cart',         'add-to-cart' ),
	array( '/products/',             'a.view-details',       'View Details',        'view-details' ),
);

$event_ids = array();
$now       = current_time( 'mysql' );

foreach ( $events as $event ) {
	$wpdb->insert(
		$events_table,
		array(
			'page_url'       => $event[0],
			'selector'       => $event[1],
			'reference_name' => $event[2],
			'event_tag'      => $event[3],
			'event_type'     => 'click',
			'created_at'     => $now,
			'updated_at'     => $now,
		),
		array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
	);
	$event_ids[] = $wpdb->insert_id;
}

WP_CLI::log( sprintf( '  Inserted %d events.', count( $event_ids ) ) );

// ─── Visitor IDs ──────────────────────────────────────────────────────

$visitor_ids = array();
for ( $i = 0; $i < 150; $i++ ) {
	$visitor_ids[] = hash( 'sha256', 'visitor_' . $i . '_seed' );
}

// Subset for event triggers.
$event_visitor_ids = array_slice( $visitor_ids, 0, 50 );

// ─── Visit data config ───────────────────────────────────────────────

$pages = array(
	'/'                       => 25,
	'/about/'                 => 8,
	'/pricing/'               => 15,
	'/contact/'               => 8,
	'/blog/'                  => 10,
	'/blog/getting-started/'  => 7,
	'/products/'              => 12,
	'/products/widget-pro/'   => 6,
	'/docs/'                  => 5,
	'/careers/'               => 4,
);

$referrers = array(
	''                            => 30,
	'https://www.google.com'      => 35,
	'https://twitter.com'         => 10,
	'https://www.facebook.com'    => 10,
	'https://github.com'          => 8,
	'https://www.reddit.com'      => 7,
);

$devices = array(
	'desktop' => 60,
	'mobile'  => 30,
	'tablet'  => 10,
);

$browsers = array(
	'Chrome'  => 55,
	'Safari'  => 20,
	'Firefox' => 15,
	'Edge'    => 10,
);

$os_list = array(
	'Windows' => 40,
	'macOS'   => 25,
	'iOS'     => 15,
	'Android' => 15,
	'Linux'   => 5,
);

$countries = array(
	'Netherlands'    => 25,
	'United States'  => 20,
	'Germany'        => 15,
	'United Kingdom' => 12,
	'France'         => 8,
	'Belgium'        => 7,
	'Canada'         => 5,
	'Australia'      => 4,
	'Spain'          => 2,
	'Brazil'         => 2,
);

$country_codes = array(
	'Netherlands'    => 'NL',
	'United States'  => 'US',
	'Germany'        => 'DE',
	'United Kingdom' => 'GB',
	'France'         => 'FR',
	'Belgium'        => 'BE',
	'Canada'         => 'CA',
	'Australia'      => 'AU',
	'Spain'          => 'ES',
	'Brazil'         => 'BR',
);

/**
 * Pick a random item from a weighted array.
 */
function epictr_weighted_random( $items ) {
	$total = array_sum( $items );
	$rand  = wp_rand( 1, $total );
	$sum   = 0;
	foreach ( $items as $item => $weight ) {
		$sum += $weight;
		if ( $rand <= $sum ) {
			return $item;
		}
	}
	return array_key_first( $items );
}

// ─── Campaigns (UTM) ─────────────────────────────────────────────────

// Roughly 30% of sessions carry UTM parameters. Format: source|medium|campaign|term|content => weight.
$utm_month = strtolower( gmdate( 'F-Y' ) );
$utm_sets  = array(
	'youtube|video|product-demo||video-a'          => 14,
	'youtube|video|product-demo||video-b'          => 9,
	'youtube|video|product-demo||video-c'          => 5,
	'newsletter|email|' . $utm_month . '||'        => 22,
	'facebook|social|spring-promo||carousel-ad'    => 10,
	'facebook|social|spring-promo||video-ad'       => 6,
	'google|cpc|brand-search|epic tracking|'       => 12,
	'twitter|social|launch-week||'                 => 8,
	'github|referral|readme||'                     => 4,
);

// Referrer matching a UTM source (empty for e-mail).
$utm_referrers = array(
	'youtube'    => 'https://www.youtube.com',
	'newsletter' => '',
	'facebook'   => 'https://www.facebook.com',
	'google'     => 'https://www.google.com',
	'twitter'    => 'https://twitter.com',
	'github'     => 'https://github.com',
);

$pageview_counts = array(
	1 => 45,
	2 => 25,
	3 => 18,
	4 => 12,
);

// ─── Visits ───────────────────────────────────────────────────────────

$total_visits = wp_rand( 800, 1200 );
$base_per_day = $total_visits / 30;
$raw_visits   = array();

for ( $day = 29; $day >= 0; $day-- ) {
	$date = gmdate( 'Y-m-d', strtotime( "-{$day} days" ) );
	$dow  = (int) gmdate( 'N', strtotime( $date ) ); // 1=Mon, 7=Sun.

	// Weekday multiplier (weekdays get more traffic).
	$multiplier = ( $dow <= 5 ) ? wp_rand( 100, 140 ) / 100 : wp_rand( 50, 80 ) / 100;

	// Slight upward trend: newer days get slightly more visits.
	$trend = 1 + ( ( 29 - $day ) * 0.01 );

	$remaining = max( 5, (int) round( $base_per_day * $multiplier * $trend ) );

	// Generate the day's visits as browsing sessions of 1-4 pageviews.
	while ( $remaining > 0 ) {
		$pv = min( $remaining, epictr_weighted_random( $pageview_counts ) );
		$remaining -= $pv;

		$ts = strtotime( sprintf( '%s %02d:%02d:%02d', $date, wp_rand( 6, 23 ), wp_rand( 0, 59 ), wp_rand( 0, 59 ) ) );

		$utm = array_fill_keys( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ), '' );
		if ( wp_rand( 1, 100 ) <= 30 ) {
			$parts = explode( '|', epictr_weighted_random( $utm_sets ) );
			$utm   = array(
				'utm_source'   => $parts[0],
				'utm_medium'   => $parts[1],
				'utm_campaign' => $parts[2],
				'utm_term'     => $parts[3],
				'utm_content'  => $parts[4],
			);
			$referrer = $utm_referrers[ $parts[0] ];
		} else {
			$referrer = epictr_weighted_random( $referrers );
		}

		$country = epictr_weighted_random( $countries );
		$attrs   = array_merge(
			$utm,
			array(
				'referrer'     => $referrer,
				'device_type'  => epictr_weighted_random( $devices ),
				'browser'      => epictr_weighted_random( $browsers ),
				'os'           => epictr_weighted_random( $os_list ),
				'country'      => $country,
				'country_code' => $country_codes[ $country ],
			)
		);

		$visitor = $visitor_ids[ wp_rand( 0, count( $visitor_ids ) - 1 ) ];

		for ( $i = 0; $i < $pv; $i++ ) {
			$raw_visits[] = array(
				'visitor_id' => $visitor,
				'page_url'   => epictr_weighted_random( $pages ),
				'ts'         => $ts,
				'attrs'      => $attrs,
			);
			$ts += wp_rand( 10, 300 );
		}
	}
}

// Group visits into sessions: same visitor, gaps < 30 minutes share a session.
usort(
	$raw_visits,
	function ( $a, $b ) {
		return strcmp( $a['visitor_id'], $b['visitor_id'] ) ?: ( $a['ts'] <=> $b['ts'] );
	}
);

$session_timeout = 30 * 60;
$sessions        = array();
$visit_rows      = array();
$current         = null;
$prev_visitor    = null;
$prev_ts         = 0;

foreach ( $raw_visits as $raw ) {
	$new_session = ( $raw['visitor_id'] !== $prev_visitor || ( $raw['ts'] - $prev_ts ) >= $session_timeout );

	if ( $new_session ) {
		if ( null !== $current ) {
			$sessions[] = $current;
		}
		$current = array_merge(
			$raw['attrs'],
			array(
				'session_id'       => wp_generate_uuid4(),
				'visitor_id'       => $raw['visitor_id'],
				'landing_page'     => $raw['page_url'],
				'pageviews'        => 0,
				'started_at'       => gmdate( 'Y-m-d H:i:s', $raw['ts'] ),
				'last_activity_at' => '',
			)
		);
	}

	// Later pageviews of a session carry no external referrer.
	$visit_rows[] = array(
		'visitor_id'   => $raw['visitor_id'],
		'session_id'   => $current['session_id'],
		'page_url'     => $raw['page_url'],
		'referrer'     => $new_session ? $current['referrer'] : '',
		'user_agent'   => '',
		'device_type'  => $current['device_type'],
		'browser'      => $current['browser'],
		'os'           => $current['os'],
		'country'      => $current['country'],
		'country_code' => $current['country_code'],
		'created_at'   => gmdate( 'Y-m-d H:i:s', $raw['ts'] ),
		'ts'           => $raw['ts'],
	);

	++$current['pageviews'];
	$current['last_activity_at'] = gmdate( 'Y-m-d H:i:s', $raw['ts'] );
	$prev_visitor                = $raw['visitor_id'];
	$prev_ts                     = $raw['ts'];
}
if ( null !== $current ) {
	$sessions[] = $current;
}
unset( $raw_visits );

// Batch insert sessions.
$batch_size = 50;

foreach ( array_chunk( $sessions, $batch_size ) as $chunk ) {
	$values       = array();
	$placeholders = array();

	foreach ( $chunk as $row ) {
		$placeholders[] = '(%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s)';
		$values[]       = $row['session_id'];
		$values[]       = $row['visitor_id'];
		$values[]       = $row['landing_page'];
		$values[]       = $row['referrer'];
		$values[]       = $row['utm_source'];
		$values[]       = $row['utm_medium'];
		$values[]       = $row['utm_campaign'];
		$values[]       = $row['utm_term'];
		$values[]       = $row['utm_content'];
		$values[]       = $row['device_type'];
		$values[]       = $row['browser'];
		$values[]       = $row['os'];
		$values[]       = $row['country'];
		$values[]       = $row['country_code'];
		$values[]       = $row['pageviews'];
		$values[]       = $row['started_at'];
		$values[]       = $row['last_activity_at'];
	}

	$sql = "INSERT INTO {$sessions_table} (session_id, visitor_id, landing_page, referrer, utm_source, utm_medium, utm_campaign, utm_term, utm_content, device_type, browser, os, country, country_code, pageviews, started_at, last_activity_at) VALUES " . implode( ', ', $placeholders );

	$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

$utm_session_count = count(
	array_filter(
		$sessions,
		function ( $s ) {
			return '' !== $s['utm_source'] . $s['utm_medium'] . $s['utm_campaign'] . $s['utm_term'] . $s['utm_content'];
		}
	)
);

WP_CLI::log( sprintf( '  Inserted %d sessions (%d with UTM parameters).', count( $sessions ), $utm_session_count ) );

// Batch insert visits.
$chunks = array_chunk( $visit_rows, $batch_size );

foreach ( $chunks as $chunk ) {
	$values       = array();
	$placeholders = array();

	foreach ( $chunk as $row ) {
		$placeholders[] = '(%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)';
		$values[]       = $row['visitor_id'];
		$values[]       = $row['session_id'];
		$values[]       = $row['page_url'];
		$values[]       = $row['referrer'];
		$values[]       = $row['user_agent'];
		$values[]       = $row['device_type'];
		$values[]       = $row['browser'];
		$values[]       = $row['os'];
		$values[]       = $row['country'];
		$values[]       = $row['country_code'];
		$values[]       = $row['created_at'];
	}

	$sql = "INSERT INTO {$visits_table} (visitor_id, session_id, page_url, referrer, user_agent, device_type, browser, os, country, country_code, created_at) VALUES " . implode( ', ', $placeholders );

	$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

WP_CLI::log( sprintf( '  Inserted %d visits over 30 days.', count( $visit_rows ) ) );

// ─── Event log ────────────────────────────────────────────────────────

// Build a map of page_url => event IDs for linking.
$page_event_map = array();
foreach ( $events as $idx => $event ) {
	$page_url = $event[0];
	if ( ! isset( $page_event_map[ $page_url ] ) ) {
		$page_event_map[ $page_url ] = array();
	}
	$page_event_map[ $page_url ][] = $event_ids[ $idx ];
}

$total_triggers = wp_rand( 200, 350 );
$event_log_rows = array();

// Triggers happen during real visits: pool of visits by event visitors on pages that have events.
$event_visitor_lookup = array_flip( $event_visitor_ids );
$trigger_pool         = array();
foreach ( $visit_rows as $visit ) {
	if ( isset( $event_visitor_lookup[ $visit['visitor_id'] ] ) && isset( $page_event_map[ $visit['page_url'] ] ) ) {
		$trigger_pool[] = $visit;
	}
}

if ( empty( $trigger_pool ) ) {
	WP_CLI::warning( '  No eligible visits for event triggers; skipping event log.' );
	$total_triggers = 0;
}

for ( $t = 0; $t < $total_triggers; $t++ ) {
	$visit    = $trigger_pool[ wp_rand( 0, count( $trigger_pool ) - 1 ) ];
	$ev_ids   = $page_event_map[ $visit['page_url'] ];
	$event_id = $ev_ids[ wp_rand( 0, count( $ev_ids ) - 1 ) ];

	$event_log_rows[] = array(
		'event_id'   => $event_id,
		'visitor_id' => $visit['visitor_id'],
		'session_id' => $visit['session_id'],
		'page_url'   => $visit['page_url'],
		'created_at' => gmdate( 'Y-m-d H:i:s', $visit['ts'] + wp_rand( 1, 30 ) ),
	);
}

// Batch insert event log.
$chunks = array_chunk( $event_log_rows, $batch_size );

foreach ( $chunks as $chunk ) {
	$values       = array();
	$placeholders = array();

	foreach ( $chunk as $row ) {
		$placeholders[] = '(%d, %s, %s, %s, %s)';
		$values[]       = $row['event_id'];
		$values[]       = $row['visitor_id'];
		$values[]       = $row['session_id'];
		$values[]       = $row['page_url'];
		$values[]       = $row['created_at'];
	}

	$sql = "INSERT INTO {$event_log_table} (event_id, visitor_id, session_id, page_url, created_at) VALUES " . implode( ', ', $placeholders );

	$wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

WP_CLI::log( sprintf( '  Inserted %d event triggers.', count( $event_log_rows ) ) );

WP_CLI::success( 'Dummy data seeded successfully!' );
