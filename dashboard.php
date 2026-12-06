<?php
if (!defined('ABSPATH')) exit;

final class WPRP_Dashboard {
    public static function operations() {
        return array('list' => 'فهرست', 'list_data' => 'دریافت داده فهرست', 'editor_new' => 'باز کردن فرم افزودن', 'editor_open' => 'باز کردن ویرایشگر',
            'editor_after_save' => 'باز شدن پس از ذخیره', 'editor_data' => 'دریافت داده ویرایشگر',
            'save_draft' => 'ذخیره پیش‌نویس', 'publish' => 'انتشار', 'update' => 'به‌روزرسانی',
            'first_save' => 'اولین ذخیره', 'write_unconfirmed' => 'درخواست ذخیره با نتیجه نامشخص',
            'autosave' => 'ذخیره خودکار', 'autosave_read' => 'دریافت داده ذخیره خودکار', 'revision_read' => 'مشاهده بازبینی',
            'variations_load' => 'بارگذاری متغیرها', 'variations_save_request' => 'درخواست ذخیره متغیرها',
            'variations_save' => 'ذخیره متغیرها');
    }

    public static function admin_session() {
        echo '<section class="wprp-panel"><h2>نشست عیب‌یابی پیشخوان</h2>';
        $grant = WPRP_Admin_Capture::authorized();
        if ($grant) {
            $type = WPRP_Admin_Capture::types()[$grant['type']] ?? null;
            echo '<p>نشست فعال برای ' . esc_html($type->labels->name ?? $grant['type']) . '، با حداکثر ' . esc_html(ceil(($grant['expires'] - time()) / 60)) . ' دقیقه باقی‌مانده.</p>';
        } else {
            echo '<p>برای همین مرورگر و حساب، حداکثر ۱۵ دقیقه. بعد از شروع، صفحهٔ موردنظر را باز یا تازه کنید.</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('tools.php?page=wprp')) . '">';
        wp_nonce_field('wprp_admin_control');
        if ($grant) {
            echo '<button class="button" name="wprp_admin_control" value="stop">توقف نشست</button>';
        } else {
            echo '<label>نوع محتوا <select name="wprp_admin_type">';
            foreach (WPRP_Admin_Capture::types() as $name => $type) {
                echo '<option value="' . esc_attr($name) . '"' . selected($name, 'product', false) . '>' . esc_html($type->labels->name) . '</option>';
            }
            echo '</select></label> ';
            foreach (array('list' => 'فهرست', 'editor' => 'ویرایشگر و دریافت داده', 'write' => 'ذخیره و انتشار') as $scope => $label) {
                echo '<label><input type="checkbox" name="wprp_admin_scopes[]" value="' . esc_attr($scope) . '" checked> ' . esc_html($label) . '</label> ';
            }
            echo '<button class="button button-primary" name="wprp_admin_control" value="start">شروع نشست</button>';
        }
        echo '</form></section>';
    }

    public static function admin_reports($reports) {
        $type = is_string($_GET['wprp_type'] ?? null) ? sanitize_key($_GET['wprp_type']) : '';
        $operation = is_string($_GET['wprp_operation'] ?? null) ? sanitize_key($_GET['wprp_operation']) : '';
        $group = is_string($_GET['wprp_group'] ?? null) ? sanitize_text_field($_GET['wprp_group']) : '';
        $operations = self::operations();
        $types = WPRP_Admin_Capture::types();
        echo '<section class="wprp-panel"><h2>گزارش درخواست‌های پیشخوان</h2><form method="get" action="' . esc_url(admin_url('tools.php')) . '">';
        if ($group !== '') echo '<input type="hidden" name="wprp_group" value="' . esc_attr($group) . '">';
        echo '<input type="hidden" name="page" value="wprp"><label>نوع محتوا <select name="wprp_type"><option value="">همه</option>';
        foreach ($types as $name => $object) echo '<option value="' . esc_attr($name) . '"' . selected($type, $name, false) . '>' . esc_html($object->labels->name) . '</option>';
        echo '</select></label> <label>عملیات <select name="wprp_operation"><option value="">همه</option>';
        foreach ($operations as $name => $label) echo '<option value="' . esc_attr($name) . '"' . selected($operation, $name, false) . '>' . esc_html($label) . '</option>';
        echo '</select></label> <button class="button">فیلتر گزارش‌ها</button></form>';
        if ($group !== '') echo '<p>گروه ' . esc_html($group) . ' · <a href="' . esc_url(admin_url('tools.php?page=wprp')) . '">همه گروه‌ها</a></p>';
        $rows = array();
        $bounds = array();
        foreach ($reports as $r) {
            $a = $r['admin'] ?? null;
            if (!$a || ($group !== '' && $group !== $a['group_id'])) continue;
            if ($a['group_id']) {
                $start = $a['request_start_epoch_ms'];
                $end = $start + $r['php_to_snapshot_ms'];
                $key = $a['group_id'];
                $bounds[$key] = array(min($bounds[$key][0] ?? $start, $start), max($bounds[$key][1] ?? $end, $end), ($bounds[$key][2] ?? 0) + 1);
            }
            if (($type !== '' && $type !== $a['content_type']) || ($operation !== '' && $operation !== $a['operation'])) continue;
            $rows[] = array($r, $a);
        }
        if (!$rows) echo '<p>گزارشی با این شرایط ثبت نشده است.</p>';
        echo '<div class="wprp-scroll"><table class="widefat striped"><thead><tr><th>درخواست (UTC)</th><th>نوع محتوا</th><th>عملیات</th><th>مسیر</th><th>HTTP</th><th>زمان PHP (ms)</th><th>زمان مرورگر (ms)</th><th>گروه</th></tr></thead><tbody>';
        foreach ($rows as list($r, $a)) {
            $detail = add_query_arg('report', $r['id'], admin_url('tools.php?page=wprp'));
            $group_link = $a['group_id'] ? add_query_arg('wprp_group', $a['group_id'], admin_url('tools.php?page=wprp')) : null;
            echo '<tr><td><a href="' . esc_url($detail) . '">' . esc_html($r['id']) . '</a></td><td>' .
                esc_html($types[$a['content_type']]->labels->singular_name ?? $a['content_type']) . '</td><td>' .
                esc_html($operations[$a['operation']] ?? 'نامشخص') . '</td><td dir="ltr">' .
                esc_html($r['method'] . ' ' . ($a['route'] ?? $r['uri'])) . '</td><td>' . esc_html($a['http_status'] ?? '—') .
                '</td><td>' . esc_html(number_format_i18n($r['php_to_snapshot_ms'], 1)) . '</td><td>' .
                esc_html($r['browser']['ttfb_ms'] ?? $a['browser_headers_ms'] ?? '—') . '</td><td>' .
                ($group_link ? '<a href="' . esc_url($group_link) . '">' . esc_html($a['group_id']) . '</a>' : 'مستقل') . '</td></tr>';
        }
        echo '</tbody>';
        $summary = '';
        if ($group !== '' && isset($bounds[$group]) && $bounds[$group][2] > 1) {
            $summary = 'فاصله اولین شروع تا آخرین ثبت سرور: ' . number_format_i18n($bounds[$group][1] - $bounds[$group][0], 1) . ' میلی‌ثانیه';
        }
        self::totals(8, count($rows), $summary);
        echo '</table></div><p>زمان مرورگر تا رسیدن اولین پاسخ یا سربرگ پاسخ است. فاصله گروه شامل وقفه‌های بین درخواست‌هاست و از جمع زمان درخواست‌های موازی به دست نمی‌آید.</p></section>';
    }

    public static function admin_request($report) {
        $a = $report['admin'] ?? null;
        if (!$a) return;
        echo '<section class="wprp-panel"><h2>درخواست پیشخوان</h2>';
        self::metrics(array(
            'عملیات' => self::operations()[$a['operation']] ?? 'نامشخص',
            'صفحه یا مسیر' => $a['screen'] ?? $a['route'] ?? $report['uri'],
            'نوع محتوا' => $a['content_type'], 'شناسه محتوا' => $a['post_id'] ?? 'نامشخص',
            'وضعیت HTTP' => $a['http_status'] ?? 'نامشخص',
            'TTFB پیمایش (ms)' => $report['browser']['ttfb_ms'] ?? '—',
            'مرورگر تا سربرگ AJAX یا REST (ms)' => $a['browser_headers_ms'] ?? '—',
            'زمینه فهرست' => $a['list_signals'] ? implode('، ', $a['list_signals']) : '—',
        ));
        if (!empty($a['first_save'])) echo '<p>اولین ذخیرهٔ این محتوا مشاهده شد.</p>';
        if (!empty($a['auto_draft_on_open'])) echo '<p>ویرایشگر با یک پیش‌نویس خودکار باز شد.</p>';
        if (!empty($a['fatal_error_observed'])) echo '<p>خطای مهلک PHP هنگام ثبت مشاهده شد.</p>';
        if ($a['transport'] === 'rest' && empty($a['rest_handler_observed'])) echo '<p>رسیدن درخواست به فراخوانی REST مشاهده نشد.</p>';
        if ($a['group_id']) {
            $url = add_query_arg('wprp_group', $a['group_id'], admin_url('tools.php?page=wprp'));
            echo '<p><a href="' . esc_url($url) . '">درخواست‌های مرتبط با این گروه</a></p>';
        }
        echo '<p>وضعیت ذخیره از رویدادهای واقعی وردپرس ثبت می‌شود. در جزئیات فنی، هوک‌های ذخیره و پردازش ووکامرس و HTTP را جدا ببینید. زمان هوک‌های تودرتو هم‌پوشانی دارد.</p>';
        $rows = array();
        foreach ($a['save_events'] as $event) $rows[] = array($event['event'], $event['from'] ?? '—', $event['to'] ?? '—', number_format_i18n($event['offset_ms'], 1));
        self::table(array('رویداد مشاهده‌شده', 'وضعیت قبلی', 'وضعیت جدید', 'زمان از شروع ثبت (ms)'), $rows);
        $rows = array();
        $save_hooks = array(
            'pre_post_update' => 'پیش از به‌روزرسانی نوشته', 'save_post' => 'فراخوانی‌های ذخیره وردپرس',
            'wp_after_insert_post' => 'فراخوانی‌های پس از ثبت نوشته',
            'woocommerce_process_product_meta' => 'پردازش اطلاعات محصول',
            'woocommerce_before_product_object_save' => 'پیش از ذخیره شیء محصول',
            'woocommerce_after_product_object_save' => 'پس از ذخیره شیء محصول',
            'woocommerce_ajax_save_product_variations' => 'پس از پردازش متغیرها',
        );
        foreach ($save_hooks as $hook => $label) {
            $stats = $report['hooks'][$hook] ?? null;
            if ($stats) $rows[] = array($label, $hook, $stats['count'], number_format_i18n($stats['total'] * 1000, 1));
        }
        self::table(array('بخش مشاهده‌شده', 'هوک', 'تعداد اجرا', 'زمان شامل فراخوانی‌ها (ms)'), $rows);
        echo '</section>';
    }

    public static function enqueue($screen) {
        if ($screen !== 'tools_page_wprp') return;
        wp_enqueue_style('wprp-dashboard', plugins_url('dashboard.css', __FILE__), array(), '0.3.0');
    }

    public static function metrics($items) {
        echo '<dl class="wprp-metrics">';
        foreach ($items as $name => $value) {
            echo '<div><dt>' . esc_html($name) . '</dt><dd>' . esc_html($value) . '</dd></div>';
        }
        echo '</dl>';
    }

    public static function totals($columns, $count, $summary = '') {
        $label = sprintf('جمع کل ردیف‌های نمایش‌داده‌شده: %s', number_format_i18n($count));
        echo '<tfoot><tr><th colspan="' . (int) $columns . '">' . esc_html($label . ($summary ? ' | ' . $summary : '')) . '</th></tr></tfoot>';
    }

    private static function table($headers, $rows, $summary = '') {
        if (!$rows) return;
        echo '<div class="wprp-scroll"><table class="widefat striped"><thead><tr>';
        foreach ($headers as $header) echo '<th scope="col">' . esc_html($header) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($row as $value) echo '<td>' . esc_html((string) $value) . '</td>';
            echo '</tr>';
        }
        echo '</tbody>';
        self::totals(count($headers), count($rows), $summary);
        echo '</table></div>';
    }

    public static function findings($report) {
        if (($report['profiling'] ?? true) === false) return;
        require_once __DIR__ . '/findings.php';
        $findings = WPRP_Findings::from_report($report);
        echo '<section class="wprp-panel" dir="rtl" lang="fa"><h2>نتیجه و اقدام بعدی</h2>';
        if (!$findings) {
            echo '<p>در داده‌های این نمونه، قواعد فعلی مورد برجسته‌ای پیدا نکردند. اگر کندی تکرار می‌شود، همان عملیات را دوباره ثبت کنید.</p>';
        }
        foreach ($findings as list($title, $evidence, $action)) {
            echo '<article><h3>' . esc_html($title) . '</h3><p>' . esc_html($evidence) . '</p>';
            echo '<p><strong>اقدام پیشنهادی</strong> ' . esc_html($action) . '</p></article>';
        }
        echo '</section>';
    }

    public static function observations($report) {
        if (($report['schema_version'] ?? 0) < 4) {
            echo '<p>این گزارش قدیمی است. وضعیت کش، ورود کاربر و پوشش خط زمانی در آن ثبت نشده‌اند.</p>';
            return;
        }
        echo '<section class="wprp-panel"><h2>شرایط درخواست و محدوده اندازه‌گیری</h2>';
        $cache = $report['cache']['status'] ?? 'نامشخص';
        $page_types = array('front_page' => 'صفحه اصلی', 'singular' => 'صفحه تکی', 'archive' => 'بایگانی', 'admin' => 'پیشخوان', 'other' => 'سایر');
        self::metrics(array(
            'نوع صفحه' => $page_types[$report['page_type']] ?? 'نامشخص',
            'کاربر' => $report['session'] === 'guest' ? 'مهمان' : 'واردشده',
            'رندر نوار مدیریت' => $report['admin_bar_observed'] ? 'مشاهده شد' : 'مشاهده نشد',
            'وضعیت کش' => $cache . (isset($report['cache']['source']) ? ' · ' . $report['cache']['source'] : ''),
            'پروفایلر' => $report['profiling'] ? 'روشن' : 'خاموش، ثبت سبک',
            'آغاز PHP تا شروع ثبت' => number_format_i18n($report['php_to_profiler_ms'], 1) . ' میلی‌ثانیه',
            'ساخت گزارش' => number_format_i18n($report['report_prepare_ms'], 1) . ' میلی‌ثانیه',
            'ذخیره گزارش' => isset($report['report_store_ms']) ? number_format_i18n($report['report_store_ms'], 1) . ' میلی‌ثانیه' : 'نامشخص',
            'اختلاف TTFB و زمان PHP تا شروع تهیه گزارش' => isset($report['ttfb_minus_php_snapshot_ms']) ? number_format_i18n($report['ttfb_minus_php_snapshot_ms'], 1) . ' میلی‌ثانیه' : 'داده مرورگر در دسترس نیست',
        ));
        echo '<p>TTFB از آغاز پیمایش تا اولین بایت پاسخ، بر اساس Navigation Timing است. اختلاف آن با زمان PHP بیانگر تفاوت محدوده اندازه‌گیری است و ممکن است منفی باشد.</p>';
        if (empty($report['cache']['status']) && !empty($report['cache']['observations'])) {
            echo '<p>لایه‌های کش وضعیت‌های متفاوتی گزارش کرده‌اند.</p>';
            $rows = array();
            foreach ($report['cache']['observations'] as $header => $status) $rows[] = array($header, $status);
            self::table(array('سربرگ مشاهده‌شده', 'وضعیت'), $rows);
        }
        echo '<p>فایل مشاهده‌شده در فیلتر انتخاب قالب: <code>' . esc_html($report['template'] ?: 'ثبت نشد') . '</code></p>';
        $rows = array();
        foreach ($report['timeline'] as $point) {
            $rows[] = array($point['from'], $point['to'], number_format_i18n($point['since_php_ms'], 1),
                number_format_i18n($point['seconds'] * 1000, 1), number_format_i18n($point['covered_ms'], 1), number_format_i18n($point['uncovered_ms'], 1));
        }
        if ($rows) {
            echo '<details><summary>خط زمانی نقاط مشاهده‌شده</summary><p>نشانگر پایانی ممکن است قبل از توابعی اجرا شود که بعداً با همان اولویت ثبت شده‌اند. بازه‌ها مرز اجرای فایل قالب را مشخص نمی‌کنند.</p>';
            self::table(array('از', 'تا', 'از آغاز PHP (ms)', 'بازه (ms)', 'پوشش توابع (ms)', 'خارج از پوشش توابع (ms)'), $rows,
                'جمع بازه‌ها: ' . number_format_i18n(array_sum(array_column($report['timeline'], 'seconds')) * 1000, 1) .
                ' | پوشش توابع: ' . number_format_i18n(array_sum(array_column($report['timeline'], 'covered_ms')), 1) .
                ' | خارج از پوشش: ' . number_format_i18n(array_sum(array_column($report['timeline'], 'uncovered_ms')), 1) . ' میلی‌ثانیه');
            echo '</details>';
        }
        echo '</section>';
        if (!$report['profiling']) return;
        echo '<section class="wprp-panel"><h2>عملیات و محل مشاهده کندی</h2><p>زمان مستقیم می‌تواند شامل کار اندازه‌گیری‌نشده باشد. زمان SQL و HTTP ممکن است در زمان همان تابع حساب شده باشد.</p>';
        $rows = array();
        $names = array_column($report['callbacks'], 'callback', 'id');
        foreach ($report['summary']['slow_callbacks'] as $row) {
            $rows[] = array($row['callback'], $row['component'], $row['file'] . ':' . $row['line'], $row['hook'],
                number_format_i18n($row['self_ms'], 1), $row['sql_count'], number_format_i18n($row['sql_ms'], 1), count($row['http']));
        }
        self::table(array('تابع', 'مالک', 'فایل و خط', 'هوک', 'زمان مستقیم (ms)', 'تعداد SQL', 'زمان SQL (ms)', 'درخواست‌های HTTP'), $rows);
        echo '<h3>درخواست‌های خروجی HTTP وردپرس</h3><p>فقط فراخوانی‌های مشاهده‌شده از API وردپرس پوشش دارند. فراخوانی‌های بدون نتیجه مشاهده‌شده: ' . esc_html($report['http_pending']) . '</p>';
        $rows = array();
        foreach ($report['http'] as $http) {
            $labels = array('timeout' => 'پایان مهلت انتظار', 'error' => 'خطا');
            $result = $labels[$http['result']] ?? $http['result'];
            if ($http['short_circuit']) $result .= ' · پاسخ از فیلتر وردپرس';
            $rows[] = array($http['destination'], number_format_i18n($http['ms'], 1), $result, $names[$http['callback_id'] ?? ''] ?? 'نامشخص');
        }
        self::table(array('مقصد', 'زمان (ms)', 'نتیجه', 'تابع آغازکننده'), $rows,
            'جمع مدت عملیات ثبت‌شده: ' . number_format_i18n(array_sum(array_column($report['http'], 'ms')), 1) . ' میلی‌ثانیه');
        echo '<details><summary>الگوی تکرار پرس‌وجوها و مالکیت فایل‌ها</summary>';
        $rows = array();
        foreach ($report['summary']['query_patterns'] as $pattern => $count) $rows[] = array($pattern, $count);
        self::table(array('شناسه الگوی SQL', 'دفعات'), $rows, 'جمع پرس‌وجوها: ' . number_format_i18n($report['query_count']));
        $rows = array();
        foreach ($report['file_components'] as $owner => $count) $rows[] = array($owner, $count);
        self::table(array('مالک فایل PHP', 'فایل‌های اضافه‌شده پس از شروع ثبت'), $rows,
            'جمع فایل‌ها: ' . number_format_i18n(array_sum($report['file_components'])));
        $rows = array();
        foreach ($report['all_file_components'] ?? array() as $owner => $count) $rows[] = array($owner, $count);
        self::table(array('مالک فایل PHP', 'همه فایل‌های بارگذاری‌شده'), $rows,
            'جمع فایل‌ها: ' . number_format_i18n($report['included_file_count']));
        echo '</details></section>';
    }

    public static function comparison($reports) {
        $groups = array();
        foreach ($reports as $report) {
            if (($report['schema_version'] ?? 0) < 4) continue;
            $condition = array($report['url'] ?? $report['uri'], $report['session'],
                $report['cache']['observations'] ?? array(), $report['cache']['status'], $report['admin_bar_observed'], $report['profiling']);
            $groups[serialize($condition)][$report['series']][] = $report;
        }
        $rows = array();
        foreach ($groups as $series) foreach ($series as $label => $samples) {
            $r = reset($samples);
            $ttfb = array_filter(array_map(static function ($sample) { return $sample['browser']['ttfb_ms'] ?? null; }, $samples), 'is_numeric');
            $rows[] = array($r['url'] ?? $r['uri'], $r['session'] === 'guest' ? 'مهمان' : 'واردشده',
                ($r['cache']['status'] ?? 'نامشخص') . (isset($r['cache']['source']) ? ' · ' . $r['cache']['source'] : ''),
                $r['admin_bar_observed'] ? 'مشاهده شد' : 'مشاهده نشد', $r['profiling'] ? 'روشن' : 'خاموش',
                $label === 'after' ? 'بعد' : 'قبل', count($samples) === 1 ? '۱ نمونه' : count($samples),
                self::median(array_column($samples, 'php_to_snapshot_ms')), self::median($ttfb), count($ttfb));
        }
        if (!$rows) return;
        echo '<section class="wprp-panel"><h2>مقایسه قبل و بعد</h2><p>میانه‌ها برای شرایط ثبت‌شده یکسان محاسبه شده‌اند. کش نامشخص تأیید هم‌شرایط بودن کش نیست.</p>';
        $count = 0;
        foreach ($groups as $series) foreach ($series as $samples) $count += count($samples);
        self::table(array('نشانی', 'کاربر', 'کش مشاهده‌شده', 'نوار مدیریت', 'پروفایلر', 'مرحله', 'نمونه‌ها', 'میانه PHP (ms)', 'میانه TTFB (ms)', 'نمونه‌های TTFB'), $rows,
            'جمع نمونه‌ها: ' . number_format_i18n($count));
        echo '</section>';
    }

    private static function median($values) {
        if (!$values) return '—';
        sort($values, SORT_NUMERIC);
        $n = count($values);
        return number_format_i18n(($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2, 1);
    }

    public static function diagnostics($report) {
        echo '<nav class="wprp-nav" aria-label="بخش‌های گزارش"><a href="#wprp-components">توابع PHP</a><a href="#wprp-assets">فایل‌های مرورگر</a><a href="#wprp-phases">مراحل درخواست</a><a href="#wprp-sql">دیتابیس</a></nav>';
        echo '<section class="wprp-panel" id="wprp-components"><h3>توابع PHP بر اساس افزونه و قالب</h3>';
        $rows = array();
        foreach ($report['components_ms'] ?? array() as $name => $ms) {
            $rows[] = array($name, number_format_i18n($ms, 1));
        }
        if ($rows) {
            echo '<p>رده‌بندی بر اساس زمان مستقیم است. زمان توابع اندازه‌گیری‌نشده در زمان تابع فراخواننده حساب می‌شود.</p>';
            self::table(array('جزء', 'زمان مستقیم (میلی‌ثانیه)'), $rows, 'جمع زمان مستقیم: ' . number_format_i18n(array_sum($report['components_ms']), 1) . ' میلی‌ثانیه');
            $callbacks = $report['callbacks'] ?? array();
            $by_hook = array();
            foreach ($callbacks as $row) {
                $by_hook[$row['hook']][] = array(
                    $row['component'], $row['callback'], $row['hook'], $row['priority'] ?? '—', $row['count'],
                    number_format_i18n($row['self_ms'], 1), number_format_i18n($row['total_ms'], 1),
                    number_format_i18n($row['max_ms'] ?? 0, 1),
                    $row['file'] ? $row['file'] . ':' . $row['line'] : '',
                );
            }
            foreach ($by_hook as $hook => $rows) {
                echo '<details><summary>توابع هوک <code>' . esc_html($hook) . '</code></summary>';
                self::table(array('جزء', 'تابع', 'هوک', 'اولویت', 'دفعات اجرا', 'زمان مستقیم (میلی‌ثانیه)', 'زمان کل (میلی‌ثانیه)', 'بیشترین زمان (میلی‌ثانیه)', 'مسیر فایل PHP'), $rows,
                    'جمع اجراها: ' . number_format_i18n(array_sum(array_column($rows, 4))));
                echo '</details>';
            }
        } else {
            echo '<p>تابعی ثبت نشده است. صفحه موردنظر را دوباره ثبت کنید.</p>';
        }
        if (!empty($report['skipped_callback_observations'])) {
            echo '<p>تعداد موارد ثبت‌نشده به‌دلیل پشتیبانی‌نشدن: ' . esc_html($report['skipped_callback_observations']) . '</p>';
        }
        echo '</section><section class="wprp-panel" id="wprp-assets"><h3>فایل‌های مرورگر و وردپرس</h3>';
        self::assets($report);
        echo '</section>';
    }

    private static function assets($report) {
        $browser = $report['browser'] ?? array();
        $assets = array();
        $registered_assets = $report['assets'] ?? array();
        foreach ($registered_assets as $asset) {
            if ($asset['url'] && strpos($asset['url'], '[path-hidden]') === false) $assets[$asset['url']][] = $asset;
        }
        if ($browser) {
            $metrics = array();
            foreach (array('ttfb_ms' => 'انتظار تا اولین پاسخ', 'dom_ms' => 'آماده‌شدن ساختار صفحه', 'load_ms' => 'بارگذاری کامل صفحه') as $key => $label) {
                if (isset($browser[$key])) $metrics[$label] = number_format_i18n($browser[$key]) . ' ms';
            }
            self::metrics($metrics);
            echo '<p>مرتب‌شده بر اساس مدت درخواست. زمان درخواست‌ها ممکن است هم‌پوشانی داشته باشد. علامت سؤال یعنی حجم انتقال در دسترس نیست.</p>';
            $rows = array();
            $resources = $browser['resources'] ?? array();
            foreach ($resources as $resource) {
                $registered = $assets[$resource['url']] ?? array();
                $rows[] = array(
                    $resource['file'], $resource['url'], implode(', ', array_unique(array_column($registered, 'component'))) ?: 'منبع نامشخص',
                    implode(', ', array_column($registered, 'handle')), $resource['initiator'],
                    number_format_i18n($resource['duration_ms'], 1),
                    isset($resource['transfer_bytes']) ? size_format($resource['transfer_bytes'], 1) : '?',
                    $resource['render_blocking'] ? 'مانع نمایش' : '',
                );
            }
            $sizes = array_column($resources, 'transfer_bytes');
            $summary = $sizes ? 'جمع حجم انتقال ثبت‌شده: ' . size_format(array_sum($sizes), 1) : '';
            self::table(array('فایل', 'نشانی', 'جزء', 'شناسه وردپرس', 'آغازگر', 'مدت (میلی‌ثانیه)', 'حجم انتقال', 'رندر'), $rows, $summary);
        } else {
            echo '<p>داده مرورگر در دسترس نیست. زبانه صفحه را تا پایان بارگذاری باز بگذارید و سپس گزارش را تازه کنید. داده مرورگر پس از هفت روز منقضی می‌شود.</p>';
        }
        if ($registered_assets) {
            echo '<details><summary>فایل‌های CSS و JS خروجی وردپرس</summary>';
            $rows = array();
            foreach ($report['assets'] as $asset) {
                $rows[] = array($asset['file'], $asset['type'], $asset['handle'], $asset['component'], $asset['url']);
            }
            self::table(array('فایل', 'نوع', 'شناسه', 'جزء', 'نشانی'), $rows);
            echo '</details>';
        }
    }
}
