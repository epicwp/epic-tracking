<?php

namespace EpicTracking;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin
{
    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'addMenuPages']);
        add_action('admin_init', [self::class, 'registerSettings']);
        add_action('admin_head', [self::class, 'hideSubmenuItems']);
    }

    public static function hideSubmenuItems(): void
    {
        $css = '#adminmenu a[href*="page=epic-tracking-page-detail"],#adminmenu a[href*="page=epic-tracking-all-visits"],#adminmenu a[href*="page=epic-tracking-all-events"]{display:none}';
        wp_add_inline_style('dashicons', $css);
    }

    public static function addMenuPages(): void
    {
        add_menu_page(
            __('Tracking', 'epic-tracking'),
            __('Tracking', 'epic-tracking'),
            'manage_options',
            'epic-tracking',
            [self::class, 'renderDashboard'],
            'dashicons-chart-bar',
            30
        );

        add_submenu_page(
            'epic-tracking',
            __('Campaigns', 'epic-tracking'),
            __('Campaigns', 'epic-tracking'),
            'manage_options',
            'epic-tracking-campaigns',
            [self::class, 'renderCampaigns']
        );

        add_submenu_page(
            'epic-tracking',
            __('Settings', 'epic-tracking'),
            __('Settings', 'epic-tracking'),
            'manage_options',
            'epic-tracking-settings',
            [self::class, 'renderSettings']
        );

        // Hidden pages — registered under parent for access, hidden via CSS
        add_submenu_page(
            'epic-tracking',
            __('Page Detail', 'epic-tracking'),
            '',
            'manage_options',
            'epic-tracking-page-detail',
            [self::class, 'renderPageDetail']
        );

        add_submenu_page(
            'epic-tracking',
            __('All Page Visits', 'epic-tracking'),
            '',
            'manage_options',
            'epic-tracking-all-visits',
            [self::class, 'renderAllVisits']
        );

        add_submenu_page(
            'epic-tracking',
            __('All Events', 'epic-tracking'),
            '',
            'manage_options',
            'epic-tracking-all-events',
            [self::class, 'renderAllEvents']
        );
    }

    public static function registerSettings(): void
    {
        register_setting('epictr_settings_group', 'epictr_settings', [
            'type'              => 'array',
            'sanitize_callback' => [self::class, 'sanitizeSettings'],
            'default'           => ['excluded_roles' => ['administrator']],
        ]);
    }

    public static function sanitizeSettings($input): array
    {
        $output = [];
        $output['excluded_roles'] = array_map('sanitize_text_field', $input['excluded_roles'] ?? []);
        return $output;
    }

    const PER_PAGE = 10;
    const PER_PAGE_FULL = 25;

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- admin page render, no form processing
    public static function renderDashboard(): void
    {
        wp_enqueue_style('epictr-admin', EPICTR_PLUGIN_URL . 'assets/css/admin.css', [], EPICTR_VERSION);
        wp_enqueue_script('epictr-admin', EPICTR_PLUGIN_URL . 'assets/js/admin.js', [], EPICTR_VERSION, true);

        // Date range — default to last 7 days
        $today    = gmdate('Y-m-d');
        $dateFrom = sanitize_text_field(wp_unslash($_GET['date_from'] ?? gmdate('Y-m-d', strtotime('-6 days'))));
        $dateTo   = sanitize_text_field(wp_unslash($_GET['date_to'] ?? $today));

        // Validate date format
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $dateFrom = gmdate('Y-m-d', strtotime('-6 days'));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $dateTo = $today;
        }

        // SQL boundaries: from start of dateFrom to start of day after dateTo
        $sqlFrom = $dateFrom . ' 00:00:00';
        $sqlTo   = gmdate('Y-m-d', strtotime($dateTo . ' +1 day')) . ' 00:00:00';

        // Pagination
        $visitPage = max(1, absint($_GET['vpage'] ?? 1));
        $eventPage = max(1, absint($_GET['epage'] ?? 1));

        // Sorting — visits
        $visitSort  = sanitize_text_field(wp_unslash($_GET['vsort'] ?? 'total_visits'));
        $visitOrder = sanitize_text_field(wp_unslash($_GET['vorder'] ?? 'DESC'));

        // Sorting — events
        $eventSort  = sanitize_text_field(wp_unslash($_GET['esort'] ?? 'total_triggers'));
        $eventOrder = sanitize_text_field(wp_unslash($_GET['eorder'] ?? 'DESC'));

        // URL filter for events
        $filterUrl = isset($_GET['filter_url']) ? sanitize_text_field(wp_unslash($_GET['filter_url'])) : '';

        // Summary totals
        $visitSummary = Database::getVisitSummary($sqlFrom, $sqlTo);
        $eventSummary = Database::getEventSummary($sqlFrom, $sqlTo);

        // Daily breakdown
        $dailyVisits = Database::getDailyVisits($sqlFrom, $sqlTo);

        // Top countries
        $topCountries = Database::getTopCountries($sqlFrom, $sqlTo);

        // Paginated table data
        $visitStats      = Database::getVisitStats($sqlFrom, $sqlTo, self::PER_PAGE, $visitPage, $visitSort, $visitOrder);
        $visitTotalPages = (int) ceil(Database::getVisitStatsCount($sqlFrom, $sqlTo) / self::PER_PAGE);

        $eventStats      = Database::getEventStats($sqlFrom, $sqlTo, self::PER_PAGE, $eventPage, $filterUrl, $eventSort, $eventOrder);
        $eventTotalPages = (int) ceil(Database::getEventStatsCount($filterUrl) / self::PER_PAGE);

        include EPICTR_PLUGIN_DIR . 'templates/admin-dashboard.php';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- admin page render, no form processing
    public static function renderPageDetail(): void
    {
        wp_enqueue_style('epictr-admin', EPICTR_PLUGIN_URL . 'assets/css/admin.css', [], EPICTR_VERSION);
        wp_enqueue_script('epictr-admin', EPICTR_PLUGIN_URL . 'assets/js/admin.js', [], EPICTR_VERSION, true);

        $pageUrl = sanitize_text_field(wp_unslash($_GET['page_url'] ?? ''));
        if ($pageUrl === '') {
            wp_die(esc_html__('Missing page URL.', 'epic-tracking'));
        }

        // Date range — same logic as dashboard
        $today    = gmdate('Y-m-d');
        $dateFrom = sanitize_text_field(wp_unslash($_GET['date_from'] ?? gmdate('Y-m-d', strtotime('-6 days'))));
        $dateTo   = sanitize_text_field(wp_unslash($_GET['date_to'] ?? $today));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $dateFrom = gmdate('Y-m-d', strtotime('-6 days'));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $dateTo = $today;
        }

        $sqlFrom = $dateFrom . ' 00:00:00';
        $sqlTo   = gmdate('Y-m-d', strtotime($dateTo . ' +1 day')) . ' 00:00:00';

        // All page-specific queries
        $summary    = Database::getPageVisitSummary($pageUrl, $sqlFrom, $sqlTo);
        $dailyVisits = Database::getPageDailyVisits($pageUrl, $sqlFrom, $sqlTo);
        $referrers  = Database::getPageReferrers($pageUrl, $sqlFrom, $sqlTo);
        $campaigns  = Database::getPageCampaigns($pageUrl, $sqlFrom, $sqlTo);
        $devices    = Database::getPageDeviceBreakdown($pageUrl, $sqlFrom, $sqlTo);
        $browsers   = Database::getPageBrowserBreakdown($pageUrl, $sqlFrom, $sqlTo);
        $osList     = Database::getPageOsBreakdown($pageUrl, $sqlFrom, $sqlTo);
        $countries  = Database::getPageCountryBreakdown($pageUrl, $sqlFrom, $sqlTo);
        $events     = Database::getPageEvents($pageUrl, $sqlFrom, $sqlTo);

        include EPICTR_PLUGIN_DIR . 'templates/admin-page-detail.php';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- admin page render, no form processing
    public static function renderAllVisits(): void
    {
        wp_enqueue_style('epictr-admin', EPICTR_PLUGIN_URL . 'assets/css/admin.css', [], EPICTR_VERSION);
        wp_enqueue_script('epictr-admin', EPICTR_PLUGIN_URL . 'assets/js/admin.js', [], EPICTR_VERSION, true);

        $today    = gmdate('Y-m-d');
        $dateFrom = sanitize_text_field(wp_unslash($_GET['date_from'] ?? gmdate('Y-m-d', strtotime('-6 days'))));
        $dateTo   = sanitize_text_field(wp_unslash($_GET['date_to'] ?? $today));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $dateFrom = gmdate('Y-m-d', strtotime('-6 days'));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $dateTo = $today;
        }

        $sqlFrom = $dateFrom . ' 00:00:00';
        $sqlTo   = gmdate('Y-m-d', strtotime($dateTo . ' +1 day')) . ' 00:00:00';

        $currentPage = max(1, absint($_GET['paged'] ?? 1));
        $sortBy      = sanitize_text_field(wp_unslash($_GET['vsort'] ?? 'total_visits'));
        $sortOrder   = sanitize_text_field(wp_unslash($_GET['vorder'] ?? 'DESC'));

        $visitStats      = Database::getVisitStats($sqlFrom, $sqlTo, self::PER_PAGE_FULL, $currentPage, $sortBy, $sortOrder);
        $totalPages      = (int) ceil(Database::getVisitStatsCount($sqlFrom, $sqlTo) / self::PER_PAGE_FULL);

        include EPICTR_PLUGIN_DIR . 'templates/admin-all-visits.php';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- admin page render, no form processing
    public static function renderCampaigns(): void
    {
        wp_enqueue_style('epictr-admin', EPICTR_PLUGIN_URL . 'assets/css/admin.css', [], EPICTR_VERSION);
        wp_enqueue_script('epictr-admin', EPICTR_PLUGIN_URL . 'assets/js/admin.js', [], EPICTR_VERSION, true);

        $range    = self::parseDateRange();
        $dateFrom = $range['dateFrom'];
        $dateTo   = $range['dateTo'];
        $sqlFrom  = $range['sqlFrom'];
        $sqlTo    = $range['sqlTo'];

        $firstSessionDate = Database::getFirstSessionDate();

        $isDrill = !empty($_GET['drill']);
        $utm     = [];
        if ($isDrill) {
            $argMap = [
                'f_source'   => 'utm_source',
                'f_medium'   => 'utm_medium',
                'f_campaign' => 'utm_campaign',
                'f_term'     => 'utm_term',
                'f_content'  => 'utm_content',
            ];
            foreach ($argMap as $arg => $key) {
                $utm[$key] = sanitize_text_field(wp_unslash($_GET[$arg] ?? ''));
            }
        }

        if ($isDrill) {
            $landingPages = Database::getCampaignLandingPages($utm, $sqlFrom, $sqlTo);
            $pages        = Database::getCampaignPages($utm, $sqlFrom, $sqlTo);
        } else {
            $currentPage = max(1, absint($_GET['paged'] ?? 1));
            $sortBy      = sanitize_text_field(wp_unslash($_GET['csort'] ?? 'sessions'));
            $sortOrder   = sanitize_text_field(wp_unslash($_GET['corder'] ?? 'DESC'));

            $campaignStats = Database::getCampaignStats($sqlFrom, $sqlTo, self::PER_PAGE_FULL, $currentPage, $sortBy, $sortOrder);
            $totalPages    = (int) ceil(Database::getCampaignStatsCount($sqlFrom, $sqlTo) / self::PER_PAGE_FULL);
        }

        include EPICTR_PLUGIN_DIR . 'templates/admin-campaigns.php';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    /**
     * @return array{dateFrom: string, dateTo: string, sqlFrom: string, sqlTo: string}
     */
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- admin page render, no form processing
    private static function parseDateRange(): array
    {
        $today    = gmdate('Y-m-d');
        $dateFrom = sanitize_text_field(wp_unslash($_GET['date_from'] ?? gmdate('Y-m-d', strtotime('-6 days'))));
        $dateTo   = sanitize_text_field(wp_unslash($_GET['date_to'] ?? $today));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $dateFrom = gmdate('Y-m-d', strtotime('-6 days'));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $dateTo = $today;
        }

        return [
            'dateFrom' => $dateFrom,
            'dateTo'   => $dateTo,
            'sqlFrom'  => $dateFrom . ' 00:00:00',
            'sqlTo'    => gmdate('Y-m-d', strtotime($dateTo . ' +1 day')) . ' 00:00:00',
        ];
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- admin page render, no form processing
    public static function renderAllEvents(): void
    {
        wp_enqueue_style('epictr-admin', EPICTR_PLUGIN_URL . 'assets/css/admin.css', [], EPICTR_VERSION);
        wp_enqueue_script('epictr-admin', EPICTR_PLUGIN_URL . 'assets/js/admin.js', [], EPICTR_VERSION, true);

        $today    = gmdate('Y-m-d');
        $dateFrom = sanitize_text_field(wp_unslash($_GET['date_from'] ?? gmdate('Y-m-d', strtotime('-6 days'))));
        $dateTo   = sanitize_text_field(wp_unslash($_GET['date_to'] ?? $today));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $dateFrom = gmdate('Y-m-d', strtotime('-6 days'));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $dateTo = $today;
        }

        $sqlFrom = $dateFrom . ' 00:00:00';
        $sqlTo   = gmdate('Y-m-d', strtotime($dateTo . ' +1 day')) . ' 00:00:00';

        $currentPage = max(1, absint($_GET['paged'] ?? 1));
        $sortBy      = sanitize_text_field(wp_unslash($_GET['esort'] ?? 'total_triggers'));
        $sortOrder   = sanitize_text_field(wp_unslash($_GET['eorder'] ?? 'DESC'));

        $eventStats      = Database::getEventStats($sqlFrom, $sqlTo, self::PER_PAGE_FULL, $currentPage, '', $sortBy, $sortOrder);
        $totalPages      = (int) ceil(Database::getEventStatsCount() / self::PER_PAGE_FULL);

        include EPICTR_PLUGIN_DIR . 'templates/admin-all-events.php';
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended

    public static function renderSettings(): void
    {
        wp_enqueue_style('epictr-admin', EPICTR_PLUGIN_URL . 'assets/css/admin.css', [], EPICTR_VERSION);

        $settings = get_option('epictr_settings', ['excluded_roles' => ['administrator']]);
        $allRoles = wp_roles()->role_names;

        include EPICTR_PLUGIN_DIR . 'templates/admin-settings.php';
    }
}
