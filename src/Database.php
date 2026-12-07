<?php

namespace EpicTracking;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Database
{
    // Must only ever increase: maybeUpgrade() compares with version_compare '<'.
    const DB_VERSION = '1.5.0';
    const DB_VERSION_OPTION = 'epictr_db_version';
    const LOCK_OPTION = 'epictr_db_upgrading';
    const LOCK_TTL = 600;

    public static function init(): void
    {
        self::maybeUpgrade();
    }

    public static function activate(): void
    {
        self::migrateOldTables();
        self::createTables();
        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    public static function maybeUpgrade(): void
    {
        $installed = get_option(self::DB_VERSION_OPTION, '0');
        if (!version_compare($installed, self::DB_VERSION, '<')) {
            return;
        }

        // Lock so concurrent requests don't run the migration at the same time.
        if (!add_option(self::LOCK_OPTION, time(), '', 'no')) {
            $lockedAt = (int) get_option(self::LOCK_OPTION, 0);
            if (time() - $lockedAt < self::LOCK_TTL) {
                return;
            }
            // Stale lock from a crashed migration: take it over.
            update_option(self::LOCK_OPTION, time(), false);
        }

        try {
            self::migrateOldTables();
            self::createTables();
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
        } finally {
            delete_option(self::LOCK_OPTION);
        }
    }

    /**
     * Migrate old ept_ prefixed tables to epictr_ prefix, preserving all data.
     */
    private static function migrateOldTables(): void
    {
        global $wpdb;

        $old_tables = [
            "{$wpdb->prefix}ept_events"    => "{$wpdb->prefix}epictr_events",
            "{$wpdb->prefix}ept_visits"    => "{$wpdb->prefix}epictr_visits",
            "{$wpdb->prefix}ept_event_log" => "{$wpdb->prefix}epictr_event_log",
        ];

        foreach ($old_tables as $old_name => $new_name) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
            $old_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old_name));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
            $new_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $new_name));

            if ($old_exists && !$new_exists) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are hardcoded above
                $wpdb->query("RENAME TABLE `{$old_name}` TO `{$new_name}`");
            } elseif ($old_exists && $new_exists) {
                // New table exists but may be empty — drop it and rename the old one with data
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
                $new_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$new_name}`");
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
                $old_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$old_name}`");

                if ($old_count > 0 && $new_count === 0) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
                    $wpdb->query("DROP TABLE `{$new_name}`");
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $wpdb->query("RENAME TABLE `{$old_name}` TO `{$new_name}`");
                }
            }
        }

        // Migrate old option name
        $old_version = get_option('ept_db_version');
        if ($old_version !== false) {
            delete_option('ept_db_version');
        }
    }

    private static function createTables(): void
    {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$wpdb->prefix}epictr_events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            page_url varchar(500) NOT NULL,
            selector varchar(500) NOT NULL,
            reference_name varchar(255) NOT NULL,
            event_tag varchar(100) NOT NULL,
            event_type varchar(50) NOT NULL DEFAULT 'click',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY page_url (page_url(191))
        ) $charset;

        CREATE TABLE {$wpdb->prefix}epictr_visits (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            visitor_id varchar(64) NOT NULL,
            page_url varchar(500) NOT NULL,
            referrer varchar(500) DEFAULT '',
            user_agent varchar(500) DEFAULT '',
            device_type varchar(20) NOT NULL DEFAULT '',
            browser varchar(50) NOT NULL DEFAULT '',
            os varchar(50) NOT NULL DEFAULT '',
            country varchar(100) NOT NULL DEFAULT '',
            country_code varchar(2) NOT NULL DEFAULT '',
            session_id varchar(36) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY visitor_id (visitor_id),
            KEY session_id (session_id),
            KEY page_url (page_url(191)),
            KEY created_at (created_at),
            KEY device_type (device_type),
            KEY browser (browser),
            KEY os (os),
            KEY country_code (country_code)
        ) $charset;

        CREATE TABLE {$wpdb->prefix}epictr_event_log (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint(20) unsigned NOT NULL,
            visitor_id varchar(64) NOT NULL,
            page_url varchar(500) NOT NULL,
            session_id varchar(36) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY event_id (event_id),
            KEY visitor_id (visitor_id),
            KEY session_id (session_id),
            KEY created_at (created_at)
        ) $charset;

        CREATE TABLE {$wpdb->prefix}epictr_sessions (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            session_id varchar(36) NOT NULL,
            visitor_id varchar(64) NOT NULL,
            landing_page varchar(500) NOT NULL,
            referrer varchar(500) DEFAULT '',
            utm_source varchar(255) NOT NULL DEFAULT '',
            utm_medium varchar(255) NOT NULL DEFAULT '',
            utm_campaign varchar(255) NOT NULL DEFAULT '',
            utm_term varchar(255) NOT NULL DEFAULT '',
            utm_content varchar(255) NOT NULL DEFAULT '',
            device_type varchar(20) NOT NULL DEFAULT '',
            browser varchar(50) NOT NULL DEFAULT '',
            os varchar(50) NOT NULL DEFAULT '',
            country varchar(100) NOT NULL DEFAULT '',
            country_code varchar(2) NOT NULL DEFAULT '',
            pageviews int(10) unsigned NOT NULL DEFAULT 1,
            started_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_activity_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY session_id (session_id),
            KEY visitor_id (visitor_id),
            KEY started_at (started_at),
            KEY utm_source (utm_source(191)),
            KEY utm_campaign (utm_campaign(191))
        ) $charset;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        dbDelta($sql);
    }

    public static function getEventsForPage(string $pageUrl): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}epictr_events WHERE page_url = %s ORDER BY id ASC",
                $pageUrl
            ),
            ARRAY_A
        );
    }

    public static function saveEvent(array $data): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert("{$wpdb->prefix}epictr_events", [
            'page_url'       => $data['page_url'],
            'selector'       => $data['selector'],
            'reference_name' => $data['reference_name'],
            'event_tag'      => $data['event_tag'],
            'event_type'     => $data['event_type'] ?? 'click',
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function updateEvent(int $id, array $data): bool
    {
        global $wpdb;
        $update = [];
        foreach (['reference_name', 'event_tag', 'selector'] as $field) {
            if (isset($data[$field])) {
                $update[$field] = $data[$field];
            }
        }
        if (empty($update)) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->update("{$wpdb->prefix}epictr_events", $update, ['id' => $id]);
    }

    public static function deleteEvent(int $id): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->delete("{$wpdb->prefix}epictr_events", ['id' => $id]);
    }

    public static function logVisit(string $visitorId, string $pageUrl, string $referrer, string $userAgent, string $deviceType = '', string $browser = '', string $os = '', string $country = '', string $countryCode = '', string $sessionId = ''): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert("{$wpdb->prefix}epictr_visits", [
            'visitor_id'   => $visitorId,
            'page_url'     => $pageUrl,
            'referrer'     => $referrer,
            'user_agent'   => $userAgent,
            'device_type'  => $deviceType,
            'browser'      => $browser,
            'os'           => $os,
            'country'      => $country,
            'country_code' => $countryCode,
            'session_id'   => $sessionId,
        ]);
    }

    public static function logEvent(int $eventId, string $visitorId, string $pageUrl, string $sessionId = ''): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert("{$wpdb->prefix}epictr_event_log", [
            'event_id'   => $eventId,
            'visitor_id' => $visitorId,
            'page_url'   => $pageUrl,
            'session_id' => $sessionId,
        ]);
    }

    public static function upsertSession(string $sessionId, string $visitorId, string $landingPage, string $referrer, array $utm, string $deviceType, string $browser, string $os, string $country, string $countryCode): void
    {
        if ($sessionId === '') {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$wpdb->prefix}epictr_sessions
                    (session_id, visitor_id, landing_page, referrer, utm_source, utm_medium, utm_campaign, utm_term, utm_content,
                     device_type, browser, os, country, country_code, pageviews, started_at, last_activity_at)
                 VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, 1, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE pageviews = pageviews + 1, last_activity_at = NOW()",
                $sessionId, $visitorId, $landingPage, $referrer,
                $utm['utm_source'] ?? '', $utm['utm_medium'] ?? '', $utm['utm_campaign'] ?? '', $utm['utm_term'] ?? '', $utm['utm_content'] ?? '',
                $deviceType, $browser, $os, $country, $countryCode,
            )
        );
    }

    public static function touchSession(string $sessionId): void
    {
        if ($sessionId === '') {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->prefix}epictr_sessions SET last_activity_at = NOW() WHERE session_id = %s",
                $sessionId
            )
        );
    }

    public static function getVisitSummary(string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) as total_visits,
                        COUNT(DISTINCT visitor_id) as unique_visitors
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE created_at >= %s AND created_at < %s",
                $dateFrom, $dateTo
            ),
            ARRAY_A
        );
        return $row ?: ['total_visits' => 0, 'unique_visitors' => 0];
    }

    public static function getVisitStatsCount(string $dateFrom, string $dateTo): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT page_url)
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE created_at >= %s AND created_at < %s",
                $dateFrom, $dateTo
            )
        );
    }

    public static function getVisitStats(string $dateFrom, string $dateTo, int $perPage = 20, int $page = 1, string $orderBy = 'total_visits', string $order = 'DESC'): array
    {
        global $wpdb;
        $allowed = ['page_url', 'total_visits', 'unique_visitors'];
        if (!in_array($orderBy, $allowed, true)) {
            $orderBy = 'total_visits';
        }
        $order = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';
        $offset = ($page - 1) * $perPage;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $orderBy and $order are whitelisted above.
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT page_url,
                        COUNT(*) as total_visits,
                        COUNT(DISTINCT visitor_id) as unique_visitors
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE created_at >= %s AND created_at < %s
                 GROUP BY page_url
                 ORDER BY {$orderBy} {$order}
                 LIMIT %d OFFSET %d",
                $dateFrom, $dateTo, $perPage, $offset
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Build a prepared WHERE fragment matching a session's five UTM values exactly.
     *
     * @param array<string,string> $utm Keyed by Session::UTM_KEYS; missing keys match ''.
     * @return string Fragment starting with " AND ", values already prepared.
     */
    private static function utmWhere(array $utm): string
    {
        global $wpdb;
        $sql = '';
        foreach (Session::UTM_KEYS as $key) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $key comes from a constant whitelist.
            $sql .= $wpdb->prepare(" AND s.{$key} = %s", (string) ($utm[$key] ?? ''));
        }
        return $sql;
    }

    public static function getCampaignStatsCount(string $dateFrom, string $dateTo): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM (
                    SELECT 1
                    FROM {$wpdb->prefix}epictr_sessions s
                    WHERE s.started_at >= %s AND s.started_at < %s
                          AND CONCAT(s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.utm_content) != ''
                    GROUP BY s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.utm_content
                 ) g",
                $dateFrom, $dateTo
            )
        );
    }

    public static function getCampaignStats(string $dateFrom, string $dateTo, int $perPage = 25, int $page = 1, string $orderBy = 'sessions', string $order = 'DESC'): array
    {
        global $wpdb;
        $allowed = ['sessions', 'visitors', 'pageviews', 'utm_source', 'utm_campaign'];
        if (!in_array($orderBy, $allowed, true)) {
            $orderBy = 'sessions';
        }
        $order = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';
        $offset = (max(1, $page) - 1) * $perPage;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $orderBy and $order are whitelisted above.
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.utm_content,
                        COUNT(DISTINCT s.session_id) as sessions,
                        COUNT(DISTINCT s.visitor_id) as visitors,
                        COUNT(v.id) as pageviews
                 FROM {$wpdb->prefix}epictr_sessions s
                 LEFT JOIN {$wpdb->prefix}epictr_visits v ON v.session_id = s.session_id
                 WHERE s.started_at >= %s AND s.started_at < %s
                       AND CONCAT(s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.utm_content) != ''
                 GROUP BY s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.utm_content
                 ORDER BY {$orderBy} {$order}, s.utm_source ASC, s.utm_campaign ASC
                 LIMIT %d OFFSET %d",
                $dateFrom, $dateTo, $perPage, $offset
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    public static function getCampaignLandingPages(array $utm, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- UTM fragment is prepared in utmWhere().
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT s.landing_page as page_url, COUNT(*) as sessions
                 FROM {$wpdb->prefix}epictr_sessions s
                 WHERE s.started_at >= %s AND s.started_at < %s",
                $dateFrom, $dateTo
            ) . self::utmWhere($utm) . " GROUP BY s.landing_page ORDER BY sessions DESC, page_url ASC",
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function getCampaignPages(array $utm, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- UTM fragment is prepared in utmWhere().
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT v.page_url, COUNT(DISTINCT s.session_id) as sessions, COUNT(v.id) as pageviews
                 FROM {$wpdb->prefix}epictr_sessions s
                 INNER JOIN {$wpdb->prefix}epictr_visits v ON v.session_id = s.session_id
                 WHERE s.started_at >= %s AND s.started_at < %s",
                $dateFrom, $dateTo
            ) . self::utmWhere($utm) . " GROUP BY v.page_url ORDER BY sessions DESC, pageviews DESC, page_url ASC",
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function getFirstSessionDate(): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $min = $wpdb->get_var("SELECT MIN(started_at) FROM {$wpdb->prefix}epictr_sessions");
        return $min ? substr((string) $min, 0, 10) : null;
    }

    public static function getPageCampaigns(string $pageUrl, string $dateFrom, string $dateTo, int $limit = 10): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.utm_source, t.utm_medium, t.utm_campaign, t.utm_term, t.utm_content,
                        SUM(t.landed) as landed, SUM(1 - t.landed) as later
                 FROM (
                    SELECT s.session_id, s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.utm_content,
                           (s.landing_page = %s) as landed
                    FROM {$wpdb->prefix}epictr_sessions s
                    WHERE s.started_at >= %s AND s.started_at < %s
                          AND CONCAT(s.utm_source, s.utm_medium, s.utm_campaign, s.utm_term, s.utm_content) != ''
                          AND EXISTS (SELECT 1 FROM {$wpdb->prefix}epictr_visits v WHERE v.session_id = s.session_id AND v.page_url = %s)
                 ) t
                 GROUP BY t.utm_source, t.utm_medium, t.utm_campaign, t.utm_term, t.utm_content
                 ORDER BY (SUM(t.landed) + SUM(1 - t.landed)) DESC, t.utm_source ASC, t.utm_campaign ASC
                 LIMIT %d",
                $pageUrl, $dateFrom, $dateTo, $pageUrl, $limit
            ),
            ARRAY_A
        );
    }

    public static function getEventSummary(string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(l.id) as total_triggers,
                        COUNT(DISTINCT l.visitor_id) as unique_visitors
                 FROM {$wpdb->prefix}epictr_event_log l
                 WHERE l.created_at >= %s AND l.created_at < %s",
                $dateFrom, $dateTo
            ),
            ARRAY_A
        );
        return $row ?: ['total_triggers' => 0, 'unique_visitors' => 0];
    }

    public static function getEventStatsCount(string $pageUrl = ''): int
    {
        global $wpdb;
        if ($pageUrl !== '') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            return (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}epictr_events WHERE page_url = %s",
                    $pageUrl
                )
            );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}epictr_events");
    }

    public static function getEventStats(string $dateFrom, string $dateTo, int $perPage = 20, int $page = 1, string $pageUrl = '', string $orderBy = 'total_triggers', string $order = 'DESC'): array
    {
        global $wpdb;
        $allowed = ['reference_name', 'event_tag', 'total_triggers', 'unique_visitors'];
        if (!in_array($orderBy, $allowed, true)) {
            $orderBy = 'total_triggers';
        }
        $order = strtoupper($order) === 'ASC' ? 'ASC' : 'DESC';
        $offset = ($page - 1) * $perPage;
        $where = '';
        $params = [$dateFrom, $dateTo];
        if ($pageUrl !== '') {
            $where = 'WHERE e.page_url = %s';
            $params[] = $pageUrl;
        }
        $params[] = $perPage;
        $params[] = $offset;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $orderBy, $order, and $where are whitelisted/controlled above; $params is built dynamically.
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT e.id, e.reference_name, e.event_tag, e.event_type, e.page_url,
                        COUNT(l.id) as total_triggers,
                        COUNT(DISTINCT l.visitor_id) as unique_visitors
                 FROM {$wpdb->prefix}epictr_events e
                 LEFT JOIN {$wpdb->prefix}epictr_event_log l ON e.id = l.event_id
                    AND l.created_at >= %s AND l.created_at < %s
                 $where
                 GROUP BY e.id
                 ORDER BY {$orderBy} {$order}
                 LIMIT %d OFFSET %d",
                $params
            ),
            ARRAY_A
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    // ── Page detail & daily breakdown queries ──────────────────────────

    public static function getDailyVisits(string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DATE(created_at) as visit_date,
                        COUNT(*) as total_visits,
                        COUNT(DISTINCT visitor_id) as unique_visitors
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE created_at >= %s AND created_at < %s
                 GROUP BY visit_date
                 ORDER BY visit_date ASC",
                $dateFrom, $dateTo
            ),
            ARRAY_A
        );
    }

    public static function getPageVisitSummary(string $pageUrl, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) as total_visits,
                        COUNT(DISTINCT visitor_id) as unique_visitors
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE page_url = %s AND created_at >= %s AND created_at < %s",
                $pageUrl, $dateFrom, $dateTo
            ),
            ARRAY_A
        );
        return $row ?: ['total_visits' => 0, 'unique_visitors' => 0];
    }

    public static function getPageDailyVisits(string $pageUrl, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT DATE(created_at) as visit_date,
                        COUNT(*) as total_visits,
                        COUNT(DISTINCT visitor_id) as unique_visitors
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE page_url = %s AND created_at >= %s AND created_at < %s
                 GROUP BY visit_date
                 ORDER BY visit_date ASC",
                $pageUrl, $dateFrom, $dateTo
            ),
            ARRAY_A
        );
    }

    public static function getPageReferrers(string $pageUrl, string $dateFrom, string $dateTo, int $limit = 10): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT referrer, COUNT(*) as visits
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE page_url = %s AND created_at >= %s AND created_at < %s
                       AND referrer != ''
                 GROUP BY referrer
                 ORDER BY visits DESC
                 LIMIT %d",
                $pageUrl, $dateFrom, $dateTo, $limit
            ),
            ARRAY_A
        );
    }

    public static function getPageDeviceBreakdown(string $pageUrl, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT device_type, COUNT(*) as visits
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE page_url = %s AND created_at >= %s AND created_at < %s
                       AND device_type != ''
                 GROUP BY device_type
                 ORDER BY visits DESC",
                $pageUrl, $dateFrom, $dateTo
            ),
            ARRAY_A
        );
    }

    public static function getPageBrowserBreakdown(string $pageUrl, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT browser, COUNT(*) as visits
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE page_url = %s AND created_at >= %s AND created_at < %s
                       AND browser != ''
                 GROUP BY browser
                 ORDER BY visits DESC",
                $pageUrl, $dateFrom, $dateTo
            ),
            ARRAY_A
        );
    }

    public static function getPageOsBreakdown(string $pageUrl, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT os, COUNT(*) as visits
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE page_url = %s AND created_at >= %s AND created_at < %s
                       AND os != ''
                 GROUP BY os
                 ORDER BY visits DESC",
                $pageUrl, $dateFrom, $dateTo
            ),
            ARRAY_A
        );
    }

    public static function getPageEvents(string $pageUrl, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT e.id, e.reference_name, e.event_tag, e.event_type,
                        COUNT(l.id) as total_triggers,
                        COUNT(DISTINCT l.visitor_id) as unique_visitors
                 FROM {$wpdb->prefix}epictr_events e
                 LEFT JOIN {$wpdb->prefix}epictr_event_log l ON e.id = l.event_id
                    AND l.created_at >= %s AND l.created_at < %s
                 WHERE e.page_url = %s
                 GROUP BY e.id
                 ORDER BY total_triggers DESC",
                $dateFrom, $dateTo, $pageUrl
            ),
            ARRAY_A
        );
    }

    public static function getPageCountryBreakdown(string $pageUrl, string $dateFrom, string $dateTo): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT country, COUNT(*) as visits
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE page_url = %s AND created_at >= %s AND created_at < %s
                       AND country != ''
                 GROUP BY country
                 ORDER BY visits DESC",
                $pageUrl, $dateFrom, $dateTo
            ),
            ARRAY_A
        );
    }

    public static function getTopCountries(string $dateFrom, string $dateTo, int $limit = 10): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT country, country_code, COUNT(*) as visits
                 FROM {$wpdb->prefix}epictr_visits
                 WHERE created_at >= %s AND created_at < %s
                       AND country != ''
                 GROUP BY country, country_code
                 ORDER BY visits DESC
                 LIMIT %d",
                $dateFrom, $dateTo, $limit
            ),
            ARRAY_A
        );
    }
}
