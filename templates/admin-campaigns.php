<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template included in function scope
$campaignsUrl = admin_url('admin.php?' . http_build_query(['page' => 'epic-tracking-campaigns', 'date_from' => $dateFrom, 'date_to' => $dateTo]));
$dash         = '—';
$epictrPageLink = static function (string $pageUrl) use ($dateFrom, $dateTo): string {
    return admin_url('admin.php?' . http_build_query([
        'page'      => 'epic-tracking-page-detail',
        'page_url'  => $pageUrl,
        'date_from' => $dateFrom,
        'date_to'   => $dateTo,
    ]));
};
?>
<div class="wrap">
    <div class="epictr-page-detail-header">
        <?php if ($isDrill) : ?>
            <a href="<?php echo esc_url($campaignsUrl); ?>" class="epictr-back-link">&larr; <?php echo esc_html__('Back to Campaigns', 'epic-tracking'); ?></a>
            <h1><?php
                $parts = [];
                foreach (['utm_source' => __('Source', 'epic-tracking'), 'utm_medium' => __('Medium', 'epic-tracking'), 'utm_campaign' => __('Campaign', 'epic-tracking'), 'utm_content' => __('Content', 'epic-tracking'), 'utm_term' => __('Term', 'epic-tracking')] as $key => $label) {
                    $parts[] = $label . ': ' . ($utm[$key] !== '' ? $utm[$key] : $dash);
                }
                echo esc_html(implode(' / ', $parts));
            ?></h1>
        <?php else : ?>
            <a href="<?php echo esc_url(admin_url('admin.php?' . http_build_query(['page' => 'epic-tracking', 'date_from' => $dateFrom, 'date_to' => $dateTo]))); ?>" class="epictr-back-link">&larr; <?php echo esc_html__('Back to Dashboard', 'epic-tracking'); ?></a>
            <h1><?php echo esc_html__('Campaigns', 'epic-tracking'); ?></h1>
        <?php endif; ?>
    </div>

    <?php $requestUri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')); ?>
    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="epictr-date-picker">
        <input type="hidden" name="page" value="epic-tracking-campaigns">
        <input type="hidden" name="date_from" value="<?php echo esc_attr($dateFrom); ?>">
        <input type="hidden" name="date_to" value="<?php echo esc_attr($dateTo); ?>">
        <?php if ($isDrill) : ?>
            <input type="hidden" name="drill" value="1">
            <?php foreach (['f_source' => 'utm_source', 'f_medium' => 'utm_medium', 'f_campaign' => 'utm_campaign', 'f_term' => 'utm_term', 'f_content' => 'utm_content'] as $arg => $key) : ?>
                <input type="hidden" name="<?php echo esc_attr($arg); ?>" value="<?php echo esc_attr($utm[$key]); ?>">
            <?php endforeach; ?>
        <?php endif; ?>

        <button type="button" class="epictr-date-picker__trigger">
            <span class="dashicons dashicons-calendar-alt"></span>
            <span class="epictr-date-picker__label"></span>
            <span class="dashicons dashicons-arrow-down-alt2"></span>
        </button>

        <div class="epictr-date-picker__dropdown">
            <?php
            $presets = [
                ['label' => __('Today', 'epic-tracking'),        'from' => gmdate('Y-m-d'),                                        'to' => gmdate('Y-m-d')],
                ['label' => __('Yesterday', 'epic-tracking'),     'from' => gmdate('Y-m-d', strtotime('-1 day')),                   'to' => gmdate('Y-m-d', strtotime('-1 day'))],
                ['label' => __('Last 7 days', 'epic-tracking'),   'from' => gmdate('Y-m-d', strtotime('-6 days')),                  'to' => gmdate('Y-m-d')],
                ['label' => __('Last 30 days', 'epic-tracking'),  'from' => gmdate('Y-m-d', strtotime('-29 days')),                 'to' => gmdate('Y-m-d')],
                ['label' => __('This month', 'epic-tracking'),    'from' => gmdate('Y-m-01'),                                      'to' => gmdate('Y-m-d')],
                ['label' => __('Last month', 'epic-tracking'),    'from' => gmdate('Y-m-01', strtotime('first day of last month')), 'to' => gmdate('Y-m-t', strtotime('last month'))],
            ];
            foreach ($presets as $preset) : ?>
                <button type="button" class="epictr-date-picker__preset"
                    data-label="<?php echo esc_attr($preset['label']); ?>"
                    data-from="<?php echo esc_attr($preset['from']); ?>"
                    data-to="<?php echo esc_attr($preset['to']); ?>">
                    <?php echo esc_html($preset['label']); ?>
                    <span class="dashicons dashicons-yes-alt epictr-date-picker__check"></span>
                </button>
            <?php endforeach; ?>

            <hr class="epictr-date-picker__separator">

            <button type="button" class="epictr-date-picker__preset" data-preset="custom" data-label="<?php echo esc_attr__('Custom range', 'epic-tracking'); ?>">
                <?php echo esc_html__('Custom range', 'epic-tracking'); ?>
                <span class="dashicons dashicons-yes-alt epictr-date-picker__check"></span>
            </button>

            <div class="epictr-date-picker__custom">
                <div class="epictr-date-picker__custom-fields">
                    <input type="date" class="epictr-date-picker__custom-from" value="<?php echo esc_attr($dateFrom); ?>" max="<?php echo esc_attr(gmdate('Y-m-d')); ?>">
                    <input type="date" class="epictr-date-picker__custom-to" value="<?php echo esc_attr($dateTo); ?>" max="<?php echo esc_attr(gmdate('Y-m-d')); ?>">
                </div>
                <button type="button" class="button button-primary epictr-date-picker__apply"><?php echo esc_html__('Apply', 'epic-tracking'); ?></button>
            </div>
        </div>
    </form>


    <?php if ($firstSessionDate === null) : ?>
        <div class="notice notice-info inline"><p><?php echo esc_html__('No campaign data has been collected yet.', 'epic-tracking'); ?></p></div>
    <?php elseif ($dateFrom < $firstSessionDate) : ?>
        <div class="notice notice-info inline"><p><?php
            /* translators: %s: date from which campaign data is available */
            echo esc_html(sprintf(__('Campaign data is available from %s.', 'epic-tracking'), date_i18n(get_option('date_format'), strtotime($firstSessionDate))));
        ?></p></div>
    <?php endif; ?>

    <?php if ($isDrill) : ?>
        <div class="epictr-section">
            <h2 class="epictr-section-title"><span class="dashicons dashicons-migrate"></span> <?php echo esc_html__('Landing pages', 'epic-tracking'); ?></h2>
            <?php if (empty($landingPages)) : ?>
                <div class="epictr-empty-state">
                    <span class="dashicons dashicons-migrate"></span>
                    <p><?php echo esc_html__('No campaign data for this period.', 'epic-tracking'); ?></p>
                </div>
            <?php else : ?>
                <table class="epictr-table">
                    <thead><tr>
                        <th><?php echo esc_html__('Page', 'epic-tracking'); ?></th>
                        <th class="epictr-col-num"><?php echo esc_html__('Sessions', 'epic-tracking'); ?></th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($landingPages as $row) : ?>
                            <tr>
                                <td><a href="<?php echo esc_url($epictrPageLink($row['page_url'])); ?>"><?php echo esc_html($row['page_url']); ?></a></td>
                                <td class="epictr-col-num"><?php echo esc_html(number_format_i18n($row['sessions'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="epictr-section">
            <h2 class="epictr-section-title"><span class="dashicons dashicons-visibility"></span> <?php echo esc_html__('Pages visited', 'epic-tracking'); ?></h2>
            <?php if (empty($pages)) : ?>
                <div class="epictr-empty-state">
                    <span class="dashicons dashicons-visibility"></span>
                    <p><?php echo esc_html__('No campaign data for this period.', 'epic-tracking'); ?></p>
                </div>
            <?php else : ?>
                <table class="epictr-table">
                    <thead><tr>
                        <th><?php echo esc_html__('Page', 'epic-tracking'); ?></th>
                        <th class="epictr-col-num"><?php echo esc_html__('Sessions', 'epic-tracking'); ?></th>
                        <th class="epictr-col-num"><?php echo esc_html__('Pageviews', 'epic-tracking'); ?></th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($pages as $row) : ?>
                            <tr>
                                <td><a href="<?php echo esc_url($epictrPageLink($row['page_url'])); ?>"><?php echo esc_html($row['page_url']); ?></a></td>
                                <td class="epictr-col-num"><?php echo esc_html(number_format_i18n($row['sessions'])); ?></td>
                                <td class="epictr-col-num"><?php echo esc_html(number_format_i18n($row['pageviews'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?php else : ?>
    <div class="epictr-section">
        <h2 class="epictr-section-title"><span class="dashicons dashicons-megaphone"></span> <?php echo esc_html__('Campaigns', 'epic-tracking'); ?></h2>
        <?php if (empty($campaignStats)) : ?>
            <div class="epictr-empty-state">
                <span class="dashicons dashicons-megaphone"></span>
                <p><?php echo esc_html__('No campaign data for this period.', 'epic-tracking'); ?></p>
            </div>
        <?php else : ?>
            <?php
            $sortColumns = [
                'utm_source'   => __('Source', 'epic-tracking'),
                'utm_medium'   => __('Medium', 'epic-tracking'),
                'utm_campaign' => __('Campaign', 'epic-tracking'),
                'utm_content'  => __('Content', 'epic-tracking'),
                'utm_term'     => __('Term', 'epic-tracking'),
                'sessions'     => __('Sessions', 'epic-tracking'),
                'visitors'     => __('Visitors', 'epic-tracking'),
                'pageviews'    => __('Pageviews', 'epic-tracking'),
            ];
            $sortable = ['utm_source', 'utm_campaign', 'sessions', 'visitors', 'pageviews'];
            $numeric  = ['sessions', 'visitors', 'pageviews'];
            ?>
            <table class="epictr-table">
                <thead>
                    <tr>
                        <?php foreach ($sortColumns as $col => $label) :
                            $classes = in_array($col, $numeric, true) ? 'epictr-col-num' : '';
                            if (!in_array($col, $sortable, true)) : ?>
                                <th class="<?php echo esc_attr($classes); ?>"><?php echo esc_html($label); ?></th>
                            <?php else :
                                $isActive  = ($sortBy === $col);
                                $nextOrder = $isActive && $sortOrder === 'DESC' ? 'ASC' : 'DESC';
                                $sortUrl   = add_query_arg(['csort' => $col, 'corder' => $nextOrder, 'paged' => 1], $requestUri);
                                $classes  .= ' epictr-sortable';
                                if ($isActive) {
                                    $classes .= $sortOrder === 'ASC' ? ' epictr-sort-asc' : ' epictr-sort-desc';
                                }
                            ?>
                                <th class="<?php echo esc_attr(trim($classes)); ?>"><a href="<?php echo esc_url($sortUrl); ?>"><?php echo esc_html($label); ?></a></th>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($campaignStats as $row) :
                        $drillUrl = admin_url('admin.php?' . http_build_query([
                            'page'       => 'epic-tracking-campaigns',
                            'drill'      => 1,
                            'f_source'   => $row['utm_source'],
                            'f_medium'   => $row['utm_medium'],
                            'f_campaign' => $row['utm_campaign'],
                            'f_term'     => $row['utm_term'],
                            'f_content'  => $row['utm_content'],
                            'date_from'  => $dateFrom,
                            'date_to'    => $dateTo,
                        ]));
                    ?>
                        <tr>
                            <?php foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $key) : ?>
                                <td><a href="<?php echo esc_url($drillUrl); ?>"><?php echo esc_html($row[$key] !== '' ? $row[$key] : $dash); ?></a></td>
                            <?php endforeach; ?>
                            <td class="epictr-col-num"><?php echo esc_html(number_format_i18n($row['sessions'])); ?></td>
                            <td class="epictr-col-num"><?php echo esc_html(number_format_i18n($row['visitors'])); ?></td>
                            <td class="epictr-col-num"><?php echo esc_html(number_format_i18n($row['pageviews'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($totalPages > 1) : ?>
                <div class="epictr-pagination">
                    <?php
                    echo wp_kses_post(paginate_links([
                        'base'      => add_query_arg('paged', '%#%', $requestUri),
                        'format'    => '',
                        'current'   => $currentPage,
                        'total'     => $totalPages,
                        'prev_text' => '&laquo;',
                        'next_text' => '&raquo;',
                    ]));
                    ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php // phpcs:enable ?>
