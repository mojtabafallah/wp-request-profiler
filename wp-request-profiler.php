<?php
/**
 * Plugin Name: پروفایلر درخواست وردپرس
 * Description: On-demand WordPress request profiler for admins. Captures request timings, hooks, تعداد پرس‌وجوها and included files.
 * Version: 0.3.0
 * Author: OpenAI
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/diagnostics.php';
require_once __DIR__ . '/browser.php';
require_once __DIR__ . '/dashboard.php';

final class WPR_Request_Profiler {
    const OPT = 'wprp_token';
    const CAP = 'manage_options';
    const TIMED_HOOKS = array(
        'plugins_loaded', 'setup_theme', 'after_setup_theme', 'init', 'wp_loaded',
        'wp', 'template_redirect', 'template_include', 'wp_head', 'wp_enqueue_scripts',
        'the_content', 'wp_footer', 'elementor/init', 'elementor/widgets/register',
        'elementor/css-file/post/parse', 'woocommerce_init',
        'woocommerce_before_calculate_totals', 'woocommerce_after_calculate_totals',
        'woocommerce_cart_loaded_from_session', 'woocommerce_shipping_packages',
        'woocommerce_package_rates',
    );
    private static $active = false;
    private static $started = 0.0;
    private static $marks = array();
    private static $hook_starts = array();
    private static $hooks = array();
    private static $report = array();
    private static $files_before = array();
    private static $report_dir = '';

    public static function boot() {
        // Profiling is opt-in per request. A random token is required; normal traffic is untouched.
        if (empty($_GET['wprp']) || !is_string($_GET['wprp'])) return;
        $saved = get_option(self::OPT);
        if (!$saved || !hash_equals((string)$saved, (string)$_GET['wprp'])) return;

        // Only a logged-in administrator can start a profiling request.
        if (!is_user_logged_in() || !current_user_can(self::CAP)) return;

        self::$active = true;
        self::$started = hrtime(true);
        self::$files_before = get_included_files();
        self::$report = array(
            'id' => gmdate('Ymd-His') . '-' . wp_generate_password(5, false, false),
            'time_utc' => gmdate('c'),
            'method' => isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field($_SERVER['REQUEST_METHOD']) : '',
            'uri' => self::safe_uri(),
            'request_type' => self::request_type(),
            'php_version' => PHP_VERSION,
            'wp_version' => isset($GLOBALS['wp_version']) ? $GLOBALS['wp_version'] : '',
            'memory_start' => memory_get_usage(true),
            'marks' => array(),
            'hooks' => array(),
            'queries' => array(),
            'files' => array(),
        );

        // SAVEQUERIES is enabled only on this token-protected request.
        if (!defined('SAVEQUERIES')) define('SAVEQUERIES', true);
        add_action('muplugins_loaded', array(__CLASS__, 'mark_muplugins_loaded'), PHP_INT_MAX);
        add_action('plugins_loaded', array(__CLASS__, 'mark_plugins_loaded'), PHP_INT_MAX);
        add_action('setup_theme', array(__CLASS__, 'mark_setup_theme'), PHP_INT_MAX);
        add_action('after_setup_theme', array(__CLASS__, 'mark_after_setup_theme'), PHP_INT_MAX);
        add_action('init', array(__CLASS__, 'mark_init'), PHP_INT_MAX);
        add_action('wp_loaded', array(__CLASS__, 'mark_wp_loaded'), PHP_INT_MAX);
        add_action('template_redirect', array(__CLASS__, 'mark_template_redirect'), PHP_INT_MAX);
        add_action('shutdown', array(__CLASS__, 'finish'), PHP_INT_MAX);
        add_filter('script_loader_src', array('WPRP_Diagnostics', 'script'), PHP_INT_MAX, 2);
        add_filter('style_loader_src', array('WPRP_Diagnostics', 'style'), PHP_INT_MAX, 2);
        add_action('wp_enqueue_scripts', array(__CLASS__, 'browser_capture'), PHP_INT_MAX);
        add_filter('wp_headers', array(__CLASS__, 'profile_headers'), PHP_INT_MAX);

        // 'all' fires at the beginning of each hook. Add a trailing marker to measure total hook wall time.
        add_action('all', array(__CLASS__, 'hook_begin'), -PHP_INT_MAX, 1);
    }

    public static function browser_capture() {
        WPRP_Browser::enqueue(self::$report['id']);
    }

    public static function profile_headers($headers) {
        $headers['Referrer-Policy'] = 'no-referrer';
        $headers['Cache-Control'] = 'private, no-store';
        return $headers;
    }

    private static function safe_uri() {
        $uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
        $uri = strtok($uri, '?');
        return substr(sanitize_text_field($uri), 0, 500);
    }

    private static function request_type() {
        if (defined('DOING_AJAX') && DOING_AJAX) return 'ajax';
        if (defined('REST_REQUEST') && REST_REQUEST) return 'rest';
        if (defined('WP_CLI') && WP_CLI) return 'cli';
        return 'web';
    }

    private static function mark($name) {
        self::$marks[$name] = round((hrtime(true) - self::$started) / 1e9, 6);
    }
    public static function mark_muplugins_loaded() { self::mark('muplugins_loaded'); }
    public static function mark_plugins_loaded() { self::mark('plugins_loaded'); }
    public static function mark_setup_theme() { self::mark('setup_theme'); }
    public static function mark_after_setup_theme() { self::mark('after_setup_theme'); }
    public static function mark_init() { self::mark('init'); }
    public static function mark_wp_loaded() { self::mark('wp_loaded'); }
    public static function mark_template_redirect() { self::mark('template_redirect'); }

    public static function hook_begin($hook_name) {
        if (!self::$active || !in_array($hook_name, self::TIMED_HOOKS, true)) return;
        $hook = $GLOBALS['wp_filter'][$hook_name] ?? null;
        if (!($hook instanceof WP_Hook)) return;

        $key = $hook_name . '#' . spl_object_id($hook);
        if (false === $hook->has_filter($hook_name, array(__CLASS__, 'hook_end'))) {
            $hook->add_filter($hook_name, array(__CLASS__, 'hook_end'), PHP_INT_MAX, 1);
        }
        WPRP_Diagnostics::wrap($hook_name, $hook);
        self::$hook_starts[$key][] = hrtime(true);
    }

    public static function hook_end($value = null) {
        if (!self::$active) return $value;
        $hook_name = current_filter();
        if (!$hook_name) return $value;
        $hook = $GLOBALS['wp_filter'][$hook_name] ?? null;
        $key = $hook_name . '#' . ( $hook instanceof WP_Hook ? spl_object_id($hook) : 0 );
        if (empty(self::$hook_starts[$key])) return $value;
        $start = array_pop(self::$hook_starts[$key]);
        $elapsed = (hrtime(true) - $start) / 1e9;
        if (!isset(self::$hooks[$hook_name])) self::$hooks[$hook_name] = array('count' => 0, 'total' => 0.0, 'max' => 0.0);
        self::$hooks[$hook_name]['count']++;
        self::$hooks[$hook_name]['total'] += $elapsed;
        self::$hooks[$hook_name]['max'] = max(self::$hooks[$hook_name]['max'], $elapsed);
        return $value;
    }

    public static function finish() {
        if (!self::$active) return;
        global $wpdb;

        self::$report['total_seconds'] = round((hrtime(true) - self::$started) / 1e9, 6);
        self::$report['marks'] = self::$marks;
        self::$report['schema_version'] = 3;
        self::$report += WPRP_Diagnostics::snapshot();
        self::$report['phases'] = self::phases(self::$marks, self::$report['total_seconds']);
        self::$report['peak_memory'] = memory_get_peak_usage(true);
        self::$report['memory_end'] = memory_get_usage(true);

        if (isset($wpdb) && !empty($wpdb->queries) && is_array($wpdb->queries)) {
            foreach ($wpdb->queries as $q) {
                self::$report['queries'][] = array(
                    'sql' => isset($q[0]) ? (string)$q[0] : '',
                    'seconds' => isset($q[1]) ? (float)$q[1] : 0,
                    'caller' => isset($q[2]) ? (string)$q[2] : '',
                );
            }
        }
        self::$report['query_count'] = count(self::$report['queries']);
        self::$report['query_seconds'] = array_sum(array_column(self::$report['queries'], 'seconds'));

        $files = get_included_files();
        $new_files = array_diff($files, self::$files_before);
        self::$report['files'] = array_values(array_map('strval', $new_files));
        self::$report['included_file_count'] = count($files);
        self::$report['hooks'] = self::$hooks;
        uasort(self::$report['hooks'], function($a, $b) { return $b['total'] <=> $a['total']; });

        $upload = wp_upload_dir();
        self::$report_dir = trailingslashit($upload['basedir']) . 'wp-request-profiler';
        if (!is_dir(self::$report_dir)) wp_mkdir_p(self::$report_dir);
        // Protect report directory from direct web access where Apache rules are honored.
        if (!file_exists(self::$report_dir . '/index.php')) @file_put_contents(self::$report_dir . '/index.php', "<?php\n// Silence is golden.\n");
        if (!file_exists(self::$report_dir . '/.htaccess')) @file_put_contents(self::$report_dir . '/.htaccess', "Deny from all\n");
        $path = self::$report_dir . '/' . self::$report['id'] . '.json';
        @file_put_contents($path, wp_json_encode(self::$report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private static function phases($marks, $total) {
        $phases = array();
        $previous_name = 'Profiler start';
        $previous_time = 0.0;
        foreach ($marks + array('Report snapshot' => $total) as $name => $time) {
            $phases[] = array(
                'from' => $previous_name,
                'to' => $name,
                'seconds' => round($time - $previous_time, 6),
            );
            $previous_name = $name;
            $previous_time = $time;
        }
        return $phases;
    }

    public static function admin_menu() {
        add_management_page('پروفایلر درخواست وردپرس', 'پروفایلر درخواست', self::CAP, 'wprp', array(__CLASS__, 'admin_page'));
    }

    public static function admin_page() {
        if (!current_user_can(self::CAP)) return;
        $token = get_option(self::OPT);
        if (isset($_POST['wprp_generate']) && check_admin_referer('wprp_generate_token')) {
            $token = wp_generate_password(40, false, false);
            update_option(self::OPT, $token, false);
            echo '<div class="notice notice-success"><p>کلید ثبت درخواست ساخته شد.</p></div>';
        }
        if (isset($_POST['wprp_delete']) && check_admin_referer('wprp_delete_reports')) {
            self::delete_reports();
            echo '<div class="notice notice-success"><p>گزارش‌ها حذف شدند.</p></div>';
        }
        $url = add_query_arg('wprp', rawurlencode((string)$token), home_url('/'));
        echo '<div class="wrap wprp-dashboard" dir="rtl" lang="fa"><header class="wprp-hero"><h1>پروفایلر درخواست وردپرس</h1><p>زمان پردازش وردپرس و بارگذاری فایل‌های مرورگر را بررسی کنید.</p></header>';
        echo '<section class="wprp-panel"><h2>ثبت درخواست</h2>';
        echo '<p>ثبت درخواست فقط زمانی انجام می‌شود که با حساب مدیر وارد شده باشید و نشانی صفحه کلید ثبت را داشته باشد. برای توقف ثبت، پارامتر را از نشانی حذف کنید.</p>';
        echo '<form method="post">';
        wp_nonce_field('wprp_generate_token');
        echo '<p><button class="button button-primary" name="wprp_generate" value="1">ساخت یا تعویض کلید</button></p></form>';
        if ($token) {
            echo '<p><strong>نشانی ثبت درخواست</strong><br><code style="word-break:break-all">' . esc_html($url) . '</code></p>';
            echo '<p>برای ثبت یک صفحه، <code>?wprp=TOKEN</code> را به پایان نشانی اضافه کنید. اگر نشانی از قبل پارامتر دارد، از این شکل استفاده کنید <code>&amp;wprp=TOKEN</code>.</p>';
        } else {
            echo '<p>ابتدا یک کلید بسازید.</p>';
        }
        echo '</section><section class="wprp-panel"><h2>گزارش‌های ذخیره‌شده</h2>';
        $reports = self::get_reports();
        if (!$reports) echo '<p>هنوز گزارشی ثبت نشده است.</p>';
        echo '<table class="widefat striped"><thead><tr><th>زمان گزارش (UTC)</th><th>مسیر</th><th>روش درخواست</th><th>زمان کل</th><th>پرس‌وجوها</th><th>عملیات</th></tr></thead><tbody>';
        foreach ($reports as $r) {
            $detail = admin_url('tools.php?page=wprp&report=' . rawurlencode($r['id']));
            echo '<tr><td>' . esc_html($r['time_utc']) . '</td><td>' . esc_html($r['uri']) . '</td><td>' . esc_html($r['method']) . '</td><td>' . esc_html($r['total_seconds']) . ' ثانیه</td><td>' . esc_html($r['query_count']) . '</td><td><a href="' . esc_url($detail) . '">مشاهده جزئیات</a></td></tr>';
        }
        echo '</tbody>';
        WPRP_Dashboard::totals(6, count($reports), 'جمع زمان درخواست‌ها: ' . number_format_i18n(array_sum(array_column($reports, 'total_seconds')), 3) . ' ثانیه | جمع پرس‌وجوها: ' . number_format_i18n(array_sum(array_column($reports, 'query_count'))));
        echo '</table>';
        echo '</section>';
        if (WPRP_Browser::valid_id($_GET['report'] ?? null)) self::render_report($_GET['report']);
        echo '<form method="post" style="margin-top:20px">';
        wp_nonce_field('wprp_delete_reports');
        echo '<button class="button" name="wprp_delete" value="1" onclick="return confirm(\'همه گزارش‌ها حذف شوند؟\')">حذف همه گزارش‌ها</button></form>';
        echo '<h2>محدودیت‌های اندازه‌گیری</h2><ul><li>فهرست فایل‌های PHP ثبت می‌شود. اندازه‌گیری دقیق زمان بارگذاری هر فایل به ابزار جداگانه نیاز دارد.</li><li>زمان‌سنجی بخشی از هوک‌ها را پوشش می‌دهد و خودش مقداری زمان مصرف می‌کند. داده‌های مرورگر پس از هفت روز منقضی می‌شوند.</li><li>ثبت پرس‌وجوهای دیتابیس با بارگذاری افزونه آغاز می‌شود. پرس‌وجوهای مراحل اولیه ممکن است ثبت نشوند.</li><li>گزارش‌ها ممکن است شامل مقادیر دیتابیس و مسیر فایل‌ها باشند. ابزار را فقط برای درخواست‌های آزمایشی به کار ببرید.</li></ul></div>';
    }

    private static function get_reports() {
        $upload = wp_upload_dir();
        $dir = trailingslashit($upload['basedir']) . 'wp-request-profiler';
        if (!is_dir($dir)) return array();
        $files = glob($dir . '/*.json');
        $out = array();
        foreach (array_slice((array)$files, -50) as $file) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (is_array($data)) $out[] = $data;
        }
        usort($out, function($a, $b) { return strcmp($b['time_utc'] ?? '', $a['time_utc'] ?? ''); });
        return $out;
    }

    private static function render_report($id) {
        $upload = wp_upload_dir();
        $file = trailingslashit($upload['basedir']) . 'wp-request-profiler/' . $id . '.json';
        if (!is_file($file)) { echo '<p>گزارش پیدا نشد.</p>'; return; }
        $r = json_decode((string)file_get_contents($file), true);
        if (!is_array($r)) { echo '<p>گزارش نامعتبر است.</p>'; return; }
        $r = self::attach_browser($r, $id);
        WPRP_Dashboard::findings($r);
        echo '<section class="wprp-panel"><h2>' . esc_html($r['uri']) . '</h2>';
        echo '<p>' . esc_html($r['method'] . ' / ' . $r['time_utc']) . '</p>';
        WPRP_Dashboard::metrics(array(
            'زمان پردازش PHP' => number_format_i18n($r['total_seconds'], 2) . ' ثانیه',
            'زمان دیتابیس' => number_format_i18n($r['query_seconds'] * 1000) . ' میلی‌ثانیه',
            'تعداد پرس‌وجوها' => number_format_i18n($r['query_count']),
            'بیشترین مصرف حافظه' => size_format($r['peak_memory'], 1),
        ));
        echo '<p><a class="button button-primary" href="' . esc_url(wp_nonce_url(admin_url('tools.php?page=wprp&download=' . rawurlencode($id)), 'wprp_download_' . $id)) . '">دانلود گزارش JSON</a></p></section>';
        echo '<details class="wprp-panel"><summary>جزئیات فنی گزارش</summary>';
        WPRP_Dashboard::diagnostics($r);
        $phases = $r['phases'] ?? self::phases((array) ($r['marks'] ?? array()), (float) $r['total_seconds']);
        echo '<section class="wprp-panel" id="wprp-phases"><h3>مراحل پردازش درخواست</h3>';
        echo '<p>هر ردیف زمان سپری‌شده بین دو مرحله پس از شروع ثبت را نشان می‌دهد.</p>';
        echo '<table class="widefat striped"><thead><tr><th>از</th><th>تا</th><th>زمان سپری‌شده</th></tr></thead><tbody>';
        foreach ($phases as $phase) {
            echo '<tr><td>' . esc_html($phase['from']) . '</td><td>' . esc_html($phase['to']) .
                '</td><td>' . esc_html(number_format($phase['seconds'], 3)) . ' ثانیه</td></tr>';
        }
        echo '</tbody>';
        WPRP_Dashboard::totals(3, count($phases), 'جمع زمان مراحل: ' . number_format_i18n(array_sum(array_column($phases, 'seconds')), 3) . ' ثانیه');
        echo '</table>';
        echo '<p>زمان هوک‌ها شامل اجرای توابع داخلی است و ممکن است بین ردیف‌ها هم‌پوشانی داشته باشد.</p>';
        echo '<h3>کندترین هوک‌ها</h3><table class="widefat striped"><thead><tr><th>هوک</th><th>دفعات اجرا</th><th>زمان کل</th><th>بیشترین زمان</th></tr></thead><tbody>';
        $hooks = array_slice((array)($r['hooks'] ?? array()), 0, 100, true);
        foreach ($hooks as $name => $h) {
            echo '<tr><td><code>' . esc_html($name) . '</code></td><td>' . esc_html($h['count']) . '</td><td>' . esc_html(number_format($h['total'], 6)) . ' ثانیه</td><td>' . esc_html(number_format($h['max'], 6)) . ' ثانیه</td></tr>';
        }
        echo '</tbody>';
        WPRP_Dashboard::totals(4, count($hooks), 'جمع دفعات اجرا: ' . number_format_i18n(array_sum(array_column($hooks, 'count'))));
        echo '</table>';
        echo '</section><section class="wprp-panel" id="wprp-sql"><h3>کندترین پرس‌وجوهای دیتابیس</h3><table class="widefat striped"><thead><tr><th>زمان</th><th>فراخواننده</th><th>SQL</th></tr></thead><tbody>';
        $queries = (array)($r['queries'] ?? array());
        usort($queries, function($a,$b){ return $b['seconds'] <=> $a['seconds']; });
        $queries = array_slice($queries, 0, 200);
        foreach ($queries as $q) {
            echo '<tr><td>' . esc_html(number_format($q['seconds'], 6)) . ' ثانیه</td><td><code>' . esc_html($q['caller']) . '</code></td><td><code style="white-space:pre-wrap">' . esc_html($q['sql']) . '</code></td></tr>';
        }
        echo '</tbody>';
        WPRP_Dashboard::totals(3, count($queries), 'جمع زمان ردیف‌ها: ' . number_format_i18n(array_sum(array_column($queries, 'seconds')), 6) . ' ثانیه');
        echo '</table>';
        echo '</section><details class="wprp-panel"><summary>فایل‌های بارگذاری‌شده پس از شروع ثبت (' . count((array)($r['files'] ?? array())) . ')</summary><textarea readonly style="width:100%;min-height:220px">' . esc_textarea(implode("\n", (array)($r['files'] ?? array()))) . '</textarea>';
        echo '</details></details>';
    }

    private static function delete_reports() {
        $upload = wp_upload_dir();
        $dir = trailingslashit($upload['basedir']) . 'wp-request-profiler';
        foreach ((array) glob($dir . '/*.json') as $file) {
            $id = basename($file, '.json');
            if (WPRP_Browser::valid_id($id) && @unlink($file)) delete_transient('wprp_browser_' . $id);
        }
    }

    private static function attach_browser($report, $id) {
        $browser = get_transient('wprp_browser_' . $id);
        if (is_array($browser) && !empty($report['schema_version']) && $report['schema_version'] >= 3) {
            $report['browser'] = $browser;
        }
        return $report;
    }

    public static function maybe_download() {
        if (!current_user_can(self::CAP) || !WPRP_Browser::valid_id($_GET['download'] ?? null)) return;
        $id = $_GET['download'];
        if (!wp_verify_nonce($_GET['_wpnonce'] ?? '', 'wprp_download_' . $id)) wp_die('اعتبار درخواست تأیید نشد');
        $upload = wp_upload_dir();
        $file = trailingslashit($upload['basedir']) . 'wp-request-profiler/' . $id . '.json';
        if (!is_file($file)) wp_die('گزارش پیدا نشد');
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $id . '.json"');
        $report = json_decode((string) file_get_contents($file), true);
        if (is_array($report)) {
            echo wp_json_encode(self::attach_browser($report, $id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        } else {
            readfile($file);
        }
        exit;
    }
}

add_action('plugins_loaded', array('WPR_Request_Profiler', 'boot'), -PHP_INT_MAX);
add_action('admin_menu', array('WPR_Request_Profiler', 'admin_menu'));
add_action('admin_init', array('WPR_Request_Profiler', 'maybe_download'));
add_action('admin_enqueue_scripts', array('WPRP_Dashboard', 'enqueue'));
add_action('wp_ajax_' . WPRP_Browser::ACTION, array('WPRP_Browser', 'receive'));
