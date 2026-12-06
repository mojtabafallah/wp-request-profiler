<?php
/**
 * Plugin Name: پروفایلر درخواست وردپرس
 * Description: On-demand WordPress request profiler for admins. Captures request timings, hooks, تعداد پرس‌وجوها and included files.
 * Version: 0.5.0
 * Author: OpenAI
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/diagnostics.php';
require_once __DIR__ . '/browser.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/observations.php';
require_once __DIR__ . '/admin-capture.php';

final class WPR_Request_Profiler {
    const OPT = 'wprp_token';
    const CAP = 'manage_options';
    const TIMED_HOOKS = array(
        'plugins_loaded', 'setup_theme', 'after_setup_theme', 'init', 'wp_loaded',
        'wp', 'template_redirect', 'template_include', 'wp_head', 'wp_enqueue_scripts',
        'the_content', 'wp_body_open', 'wp_footer', 'elementor/init', 'elementor/widgets/register',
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
    private static $request_offset = 0.0;
    private static $admin_capture = null;
    private static $admin_hooks = array();

    public static function boot() {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!empty($_COOKIE[WPRP_Admin_Capture::COOKIE])) {
            $admin = WPRP_Admin_Capture::begin(self::safe_uri(), $method);
            if ($admin) {
                self::$admin_capture = $admin;
                self::$admin_hooks = array('admin_init', 'current_screen', 'load-edit.php', 'load-post-new.php', 'load-post.php',
                    'admin_enqueue_scripts', 'admin_head', 'admin_footer', 'pre_get_posts', 'pre_post_update',
                    'wp_insert_post_data', 'transition_post_status', 'save_post', 'save_post_' . $admin['content_type'],
                    'wp_insert_post', 'post_updated', 'wp_after_insert_post', 'rest_api_init', 'rest_request_before_callbacks',
                    'rest_request_after_callbacks', 'rest_pre_dispatch', 'wp_ajax_heartbeat',
                    'wp_ajax_woocommerce_load_variations', 'wp_ajax_woocommerce_save_variations',
                    'woocommerce_process_product_meta', 'woocommerce_admin_process_product_object',
                    'woocommerce_before_product_object_save', 'woocommerce_after_product_object_save',
                    'woocommerce_ajax_save_product_variations', 'woocommerce_update_product', 'woocommerce_new_product',
                    'woocommerce_update_product_variation', 'woocommerce_new_product_variation', 'woocommerce_save_product_variation',
                    'rest_after_insert_' . $admin['content_type'], 'rest_insert_' . $admin['content_type']);
                self::start(array('profiling' => true, 'series' => 'admin'));
                return;
            }
        }
        if (!is_string($_GET['wprp'] ?? null) || !preg_match('/\A[a-zA-Z0-9]{40}\z/', $_GET['wprp'])) return;
        if ($method !== 'GET' || is_admin() || count($_GET) !== 1) return;
        $saved = get_option(self::OPT);
        if (!is_array($saved) || $saved['expires'] < time() || $saved['path'] !== self::safe_uri() ||
            !hash_equals($saved['hash'], hash('sha256', $_GET['wprp'])) || !self::consume_token($saved)) return;
        self::start($saved);
    }

    private static function start($saved) {
        self::$active = true;
        self::$started = hrtime(true);
        self::$request_offset = max(0, (microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000);
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        if (!headers_sent()) {
            nocache_headers();
            header('Referrer-Policy: no-referrer');
        }
        self::$files_before = get_included_files();
        self::$report = array(
            'id' => gmdate('Ymd-His') . '-' . wp_generate_password(5, false, false),
            'time_utc' => gmdate('c'),
            'method' => isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field($_SERVER['REQUEST_METHOD']) : '',
            'uri' => self::safe_uri(),
            'url' => self::site_origin() . self::safe_uri(),
            'request_type' => self::$admin_capture['transport'] ?? self::request_type(),
            'profiling' => $saved['profiling'],
            'series' => $saved['series'],
            'session' => is_user_logged_in() ? 'logged_in' : 'guest',
            'php_to_profiler_ms' => self::$request_offset,
            'php_version' => PHP_VERSION,
            'wp_version' => isset($GLOBALS['wp_version']) ? $GLOBALS['wp_version'] : '',
            'memory_start' => memory_get_usage(true),
            'marks' => array(),
            'hooks' => array(),
            'queries' => array(),
            'files' => array(),
        );
        if (self::$admin_capture) WPRP_Admin_Capture::set_report_id(self::$report['id']);
        if (!headers_sent()) header('X-WPRP-Request-ID: ' . self::$report['id']);
        add_action('shutdown', array(__CLASS__, 'finish'), PHP_INT_MAX);
        if (self::$admin_capture) {
            if (self::$admin_capture['transport'] === 'admin_page') add_action('admin_enqueue_scripts', array(__CLASS__, 'browser_capture'), PHP_INT_MAX);
        } else {
            add_action('wp_enqueue_scripts', array(__CLASS__, 'browser_capture'), PHP_INT_MAX);
            add_filter('wp_headers', array(__CLASS__, 'profile_headers'), PHP_INT_MAX);
        }
        if (!$saved['profiling']) return;

        // SAVEQUERIES is enabled only on this token-protected request.
        if (!defined('SAVEQUERIES')) define('SAVEQUERIES', true);
        add_action('muplugins_loaded', array(__CLASS__, 'mark_muplugins_loaded'), PHP_INT_MAX);
        add_action('plugins_loaded', array(__CLASS__, 'mark_plugins_loaded'), PHP_INT_MAX);
        add_action('setup_theme', array(__CLASS__, 'mark_setup_theme'), PHP_INT_MAX);
        add_action('after_setup_theme', array(__CLASS__, 'mark_after_setup_theme'), PHP_INT_MAX);
        add_action('init', array(__CLASS__, 'mark_init'), PHP_INT_MAX);
        add_action('wp_loaded', array(__CLASS__, 'mark_wp_loaded'), PHP_INT_MAX);
        add_action('template_redirect', array(__CLASS__, 'mark_template_redirect'), PHP_INT_MAX);
        add_filter('script_loader_src', array('WPRP_Diagnostics', 'script'), PHP_INT_MAX, 2);
        add_filter('style_loader_src', array('WPRP_Diagnostics', 'style'), PHP_INT_MAX, 2);
        add_filter('log_query_custom_data', array('WPRP_Observations', 'query_data'));
        add_filter('http_request_args', array('WPRP_Observations', 'http_start'), PHP_INT_MIN, 2);
        add_filter('pre_http_request', array('WPRP_Observations', 'http_pre'), PHP_INT_MAX, 3);
        add_action('http_api_debug', array('WPRP_Observations', 'http_finish'), PHP_INT_MIN, 5);
        add_filter('template_include', array(__CLASS__, 'observe_template'), PHP_INT_MAX);

        // 'all' fires at the beginning of each hook. Add a trailing marker to measure total hook wall time.
        require_once __DIR__ . '/elementor-css.php';
        add_action('added_post_meta', array('WPRP_Elementor_CSS', 'metadata_written'), PHP_INT_MAX, 4);
        add_action('updated_post_meta', array('WPRP_Elementor_CSS', 'metadata_written'), PHP_INT_MAX, 4);
        add_action('all', array(__CLASS__, 'hook_begin'), -PHP_INT_MAX, 2);
    }

    private static function consume_token($saved) {
        global $wpdb;
        // Consume only the validated grant, even if an administrator rotates it concurrently.
        $removed = $wpdb->delete($wpdb->options, array('option_name' => self::OPT, 'option_value' => maybe_serialize($saved)));
        wp_cache_delete(self::OPT, 'options');
        return $removed === 1;
    }

    public static function browser_capture() {
        WPRP_Browser::enqueue(self::$report['id'], (bool) self::$admin_capture);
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

    private static function site_origin() {
        $parts = wp_parse_url(home_url('/'));
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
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

    public static function hook_begin($hook_name, $argument = null) {
        if ($hook_name === 'shutdown') WPRP_Observations::event('آغاز هوک shutdown');
        if (!self::$active || (!in_array($hook_name, self::TIMED_HOOKS, true) && !in_array($hook_name, self::$admin_hooks, true))) return;
        WPRP_Observations::event('آغاز هوک ' . $hook_name);
        $css_run = null;
        if ($hook_name === WPRP_Elementor_CSS::HOOK) {
            $css_run = WPRP_Elementor_CSS::begin($argument);
            // An action can fire without subscribers.
            if (!isset($GLOBALS['wp_filter'][$hook_name])) {
                add_action($hook_name, array(__CLASS__, 'hook_end'), PHP_INT_MAX);
            }
        }
        $hook = $GLOBALS['wp_filter'][$hook_name] ?? null;
        if (!($hook instanceof WP_Hook)) return;

        $key = $hook_name . '#' . spl_object_id($hook);
        if (false === $hook->has_filter($hook_name, array(__CLASS__, 'hook_end'))) {
            $hook->add_filter($hook_name, array(__CLASS__, 'hook_end'), PHP_INT_MAX, 1);
        }
        WPRP_Diagnostics::wrap($hook_name, $hook);
        self::$hook_starts[$key][] = array(hrtime(true), $css_run);
    }

    public static function observe_template($template) {
        WPRP_Observations::$template = WPRP_Diagnostics::relative_file(wp_normalize_path($template));
        WPRP_Observations::event('مشاهده انتخاب قالب');
        return $template;
    }

    public static function hook_end($value = null) {
        if (!self::$active) return $value;
        $hook_name = current_filter();
        if (!$hook_name) return $value;
        $hook = $GLOBALS['wp_filter'][$hook_name] ?? null;
        $key = $hook_name . '#' . ( $hook instanceof WP_Hook ? spl_object_id($hook) : 0 );
        if (empty(self::$hook_starts[$key])) return $value;
        list($start, $css_run) = array_pop(self::$hook_starts[$key]);
        $elapsed = (hrtime(true) - $start) / 1e9;
        if ($css_run !== null) WPRP_Elementor_CSS::end($css_run, $elapsed * 1000);
        WPRP_Observations::event('نشانگر پایانی ' . $hook_name);
        if (!isset(self::$hooks[$hook_name])) self::$hooks[$hook_name] = array('count' => 0, 'total' => 0.0, 'max' => 0.0);
        self::$hooks[$hook_name]['count']++;
        self::$hooks[$hook_name]['total'] += $elapsed;
        self::$hooks[$hook_name]['max'] = max(self::$hooks[$hook_name]['max'], $elapsed);
        return $value;
    }

    public static function finish() {
        if (!self::$active) return;
        global $wpdb;

        $snapshot = hrtime(true);
        $snapshot_wall = microtime(true);
        if (self::$admin_capture) {
            $admin = WPRP_Admin_Capture::snapshot();
            if (!$admin) return;
            self::$report['admin'] = $admin;
        }
        WPRP_Observations::event('شروع تهیه گزارش');
        self::$report['total_seconds'] = round(($snapshot - self::$started) / 1e9, 6);
        self::$report['php_to_snapshot_ms'] = self::$request_offset + self::$report['total_seconds'] * 1000;
        self::$report['page_type'] = self::$admin_capture ? 'admin' : (is_front_page() ? 'front_page' : (is_singular() ? 'singular' : (is_archive() ? 'archive' : 'other')));
        self::$report['admin_bar_enabled'] = is_admin_bar_showing();
        self::$report['admin_bar_observed'] = did_action('wp_before_admin_bar_render') > 0;
        self::$report['cache'] = array('status' => null, 'source' => null, 'observations' => array());
        foreach (headers_list() as $header) {
            if (preg_match('/^(x-cache|x-cache-status|cf-cache-status|x-litespeed-cache):\s*(HIT|MISS|BYPASS|DYNAMIC)\s*$/i', $header, $match)) {
                self::$report['cache']['observations'][strtolower($match[1])] = strtoupper($match[2]);
            }
        }
        ksort(self::$report['cache']['observations']);
        $statuses = array_unique(array_values(self::$report['cache']['observations']));
        if (count($statuses) === 1) {
            self::$report['cache']['status'] = reset($statuses);
            self::$report['cache']['source'] = implode(', ', array_keys(self::$report['cache']['observations']));
        }
        self::$report['marks'] = self::$marks;
        self::$report['schema_version'] = 4;
        self::$report['sql_capture_enabled'] = self::$report['profiling'] && defined('SAVEQUERIES') && SAVEQUERIES;
        self::$report += WPRP_Diagnostics::snapshot();
        self::$report['phases'] = self::phases(self::$marks, self::$report['total_seconds']);
        self::$report['peak_memory'] = memory_get_peak_usage(true);
        self::$report['memory_end'] = memory_get_usage(true);

        if (self::$report['sql_capture_enabled'] && isset($wpdb) && !empty($wpdb->queries) && is_array($wpdb->queries)) {
            foreach ($wpdb->queries as $q) {
                if (isset($q[3]) && ($q[3] > $snapshot_wall ||
                    $q[3] < ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0) + self::$request_offset / 1000)) continue;
                self::$report['queries'][] = array(
                    'sql' => WPRP_Observations::safe_query((string) ($q[0] ?? '')),
                    'seconds' => isset($q[1]) ? (float)$q[1] : 0,
                    'caller' => isset($q[2]) ? (string)$q[2] : '',
                    'callback_id' => $q[4]['wprp_callback'] ?? null,
                );
            }
        }
        self::$report['query_count'] = count(self::$report['queries']);
        self::$report['query_seconds'] = array_sum(array_column(self::$report['queries'], 'seconds'));

        $files = get_included_files();
        $new_files = array_diff($files, self::$files_before);
        self::$report['file_components'] = array();
        self::$report['all_file_components'] = array();
        if (self::$report['profiling']) foreach ($files as $file) {
            $owner = WPRP_Diagnostics::file_owner(wp_normalize_path($file));
            self::$report['all_file_components'][$owner] = (self::$report['all_file_components'][$owner] ?? 0) + 1;
        }
        if (self::$report['profiling']) foreach ($new_files as $file) {
            $file = wp_normalize_path($file);
            self::$report['files'][] = WPRP_Diagnostics::relative_file($file);
            $owner = WPRP_Diagnostics::file_owner($file);
            self::$report['file_components'][$owner] = (self::$report['file_components'][$owner] ?? 0) + 1;
        }
        self::$report['included_file_count'] = count($files);
        self::$report['hooks'] = self::$hooks;
        uasort(self::$report['hooks'], function($a, $b) { return $b['total'] <=> $a['total']; });

        self::$report['timeline'] = self::$report['profiling'] ? WPRP_Observations::timeline(self::$started, self::$request_offset) : array();
        self::$report['template'] = WPRP_Observations::$template;
        self::$report['http'] = WPRP_Observations::$http;
        self::$report['http_pending'] = WPRP_Observations::pending_http_count();
        self::$report['summary'] = WPRP_Observations::summary(self::$report);
        if (self::$report['profiling']) self::$report['elementor_css_parse'] = WPRP_Elementor_CSS::snapshot(self::$report['callbacks']);
        self::$report['report_prepare_ms'] = (hrtime(true) - $snapshot) / 1e6;
        $write = hrtime(true);
        $id = self::$report['id'];
        if (add_option('wprp_report_' . $id, self::$report, '', false)) {
            self::index_report(self::$report);
            add_option('wprp_write_' . $id, (hrtime(true) - $write) / 1e6, '', false);
        }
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
        $token = '';
        if (isset($_POST['wprp_generate']) && check_admin_referer('wprp_generate_token')) {
            $path = is_string($_POST['wprp_path'] ?? null) ? wp_unslash($_POST['wprp_path']) : '';
            if (preg_match('~\A/(?!/)[a-zA-Z0-9/%._\~-]{0,499}\z~', $path)) {
                $token = wp_generate_password(40, false, false);
                update_option(self::OPT, array(
                    'hash' => hash('sha256', $token), 'expires' => time() + 300, 'path' => $path,
                    'profiling' => ($_POST['wprp_mode'] ?? '') !== 'baseline',
                    'series' => ($_POST['wprp_series'] ?? '') === 'after' ? 'after' : 'before',
                ), false);
                $url = add_query_arg('wprp', $token, self::site_origin() . $path);
            } else {
                echo '<div class="notice notice-error"><p>مسیر صفحه باید با / شروع شود و پارامتر نداشته باشد.</p></div>';
            }
        }
        if (isset($_POST['wprp_delete']) && check_admin_referer('wprp_delete_reports')) {
            self::delete_reports();
            echo '<div class="notice notice-success"><p>گزارش‌ها حذف شدند.</p></div>';
        }
        echo '<div class="wrap wprp-dashboard" dir="rtl" lang="fa"><header class="wprp-hero"><h1>پروفایلر درخواست وردپرس</h1><p>زمان پردازش وردپرس و بارگذاری فایل‌های مرورگر را بررسی کنید.</p></header>';
        echo '<section class="wprp-panel"><h2>ثبت درخواست</h2>';
        echo '<p>نشانی ثبت فقط برای یک درخواست، مسیر انتخاب‌شده و پنج دقیقه معتبر است. برای ثبت مهمان آن را در پنجره خصوصی باز کنید. کش کامل صفحه را در لایه هاست برای مسیر آزمایش کنار بگذارید.</p>';
        echo '<form method="post">';
        wp_nonce_field('wprp_generate_token');
        echo '<p><label>مسیر صفحه <input dir="ltr" name="wprp_path" value="/" required></label> ';
        echo '<label>مرحله <select name="wprp_series"><option value="before">قبل از اصلاح</option><option value="after">بعد از اصلاح</option></select></label> ';
        echo '<label>حالت <select name="wprp_mode"><option value="profile">پروفایلر روشن</option><option value="baseline">اندازه‌گیری سبک با پروفایلر خاموش</option></select></label> ';
        echo '<button class="button button-primary" name="wprp_generate" value="1">ساخت نشانی یک‌بارمصرف</button></p></form>';
        if ($token) {
            echo '<p><a class="button" rel="noreferrer" target="_blank" href="' . esc_url($url) . '">باز کردن صفحه آزمایش</a><br><code dir="ltr" style="word-break:break-all">' . esc_html($url) . '</code></p>';
        }
        echo '</section>';
        WPRP_Dashboard::admin_session();
        $reports = self::get_reports();
        WPRP_Dashboard::admin_reports($reports);
        $reports = array_filter($reports, static function ($report) { return empty($report['admin']); });
        echo '<section class="wprp-panel"><h2>گزارش‌های سمت سایت</h2>';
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
        WPRP_Dashboard::comparison($reports);
        if (WPRP_Browser::valid_id($_GET['report'] ?? null)) self::render_report($_GET['report']);
        echo '<form method="post" style="margin-top:20px">';
        wp_nonce_field('wprp_delete_reports');
        echo '<button class="button" name="wprp_delete" value="1" onclick="return confirm(\'همه گزارش‌ها حذف شوند؟\')">حذف همه گزارش‌ها</button></form>';
        echo '<h2>محدودیت‌های اندازه‌گیری</h2><ul><li>فهرست فایل‌های PHP زمان بارگذاری فایل‌ها را مشخص نمی‌کند.</li><li>زمان‌سنجی بخشی از هوک‌ها را پوشش می‌دهد و خودش زمان مصرف می‌کند. داده‌های مرورگر پس از هفت روز منقضی می‌شوند.</li><li>ثبت پرس‌وجوهای دیتابیس از آغاز پروفایلر شروع می‌شود. گزارش فقط نوع و شناسه الگوی SQL را نمایش می‌دهد.</li><li>کش‌هایی که پیش از وردپرس پاسخ می‌دهند باید در لایه هاست برای مسیر آزمایش دور زده شوند.</li></ul></div>';
    }

    private static function get_reports() {
        global $wpdb;
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name DESC LIMIT 50", $wpdb->esc_like('wprp_report_') . '%'));
        $out = array();
        foreach ($names as $name) {
            $id = substr($name, strlen('wprp_report_'));
            if (!WPRP_Browser::valid_id($id)) continue;
            $data = get_option('wprp_index_' . $id);
            if (!is_array($data)) {
                $report = get_option($name);
                if (!is_array($report)) continue;
                $data = self::index_report($report);
            }
            $out[] = self::attach_browser($data, $id, true);
        }
        foreach (self::legacy_files() as $file) {
            $id = basename($file, '.json');
            if (!WPRP_Browser::valid_id($id)) continue;
            if (get_option('wprp_report_' . $id)) {
                @unlink($file);
                continue;
            }
            $data = self::read_report($id);
            if ($data) {
                if (add_option('wprp_report_' . $id, $data, '', false)) {
                    $data = self::index_report($data);
                    @unlink($file);
                }
                $out[] = self::attach_browser($data, $id, true);
            }
        }
        usort($out, function($a, $b) { return strcmp($b['time_utc'] ?? '', $a['time_utc'] ?? ''); });
        return array_slice($out, 0, 50);
    }

    private static function index_report($report) {
        $keys = array('id', 'time_utc', 'uri', 'url', 'method', 'query_count', 'total_seconds',
            'php_to_snapshot_ms', 'schema_version', 'session', 'cache', 'admin_bar_observed', 'profiling', 'series');
        $index = array_intersect_key($report, array_fill_keys($keys, true));
        if (isset($report['admin'])) {
            $admin_keys = array('content_type', 'operation', 'transport', 'route', 'http_status', 'group_id', 'request_start_epoch_ms');
            $index['admin'] = array_intersect_key($report['admin'], array_fill_keys($admin_keys, true));
        }
        if (isset($report['browser']['ttfb_ms'])) $index['browser'] = array('ttfb_ms' => $report['browser']['ttfb_ms']);
        add_option('wprp_index_' . $report['id'], $index, '', false);
        return $index;
    }

    private static function legacy_files() {
        $upload = wp_upload_dir();
        return (array) glob(trailingslashit($upload['basedir']) . 'wp-request-profiler/*.json');
    }

    private static function read_report($id) {
        $report = get_option('wprp_report_' . $id);
        if (!is_array($report)) {
            $upload = wp_upload_dir();
            $file = trailingslashit($upload['basedir']) . 'wp-request-profiler/' . $id . '.json';
            $report = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        }
        if (!is_array($report)) return null;
        return self::attach_browser(self::redact_legacy($report), $id);
    }

    private static function redact_legacy($report) {
        if (($report['schema_version'] ?? 0) < 4 && empty($report['sql_redacted'])) {
            foreach ($report['queries'] ?? array() as $key => $query) {
                $report['queries'][$key]['sql'] = WPRP_Observations::safe_query((string) ($query['sql'] ?? ''));
            }
            $report['sql_redacted'] = true;
        }
        return $report;
    }

    private static function render_report($id) {
        $r = self::read_report($id);
        if (!$r) { echo '<p>گزارش معتبر پیدا نشد.</p>'; return; }
        WPRP_Dashboard::findings($r);
        WPRP_Dashboard::admin_request($r);
        WPRP_Dashboard::observations($r);
        echo '<section class="wprp-panel"><h2>' . esc_html($r['uri']) . '</h2>';
        echo '<p>' . esc_html($r['method'] . ' / ' . $r['time_utc']) . '</p>';
        $metrics = array(
            'زمان پردازش PHP' => number_format_i18n($r['total_seconds'], 2) . ' ثانیه',
            'بیشترین مصرف حافظه' => size_format($r['peak_memory'], 1),
        );
        if ($r['sql_capture_enabled'] ?? true) {
            $metrics['زمان دیتابیس'] = number_format_i18n($r['query_seconds'] * 1000) . ' میلی‌ثانیه';
            $metrics['تعداد پرس‌وجوها'] = number_format_i18n($r['query_count']);
        }
        WPRP_Dashboard::metrics($metrics);
        echo '<p><a class="button button-primary" href="' . esc_url(wp_nonce_url(admin_url('tools.php?page=wprp&download=' . rawurlencode($id)), 'wprp_download_' . $id)) . '">دانلود گزارش JSON</a></p></section>';
        if (($r['profiling'] ?? true) === false) return;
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
        $names = array_column($r['callbacks'] ?? array(), 'callback', 'id');
        usort($queries, function($a,$b){ return $b['seconds'] <=> $a['seconds']; });
        $queries = array_slice($queries, 0, 200);
        foreach ($queries as $q) {
            $caller = $names[$q['callback_id'] ?? ''] ?? $q['caller'];
            echo '<tr><td>' . esc_html(number_format($q['seconds'], 6)) . ' ثانیه</td><td><code>' . esc_html($caller) . '</code></td><td><code style="white-space:pre-wrap">' . esc_html($q['sql']) . '</code></td></tr>';
        }
        echo '</tbody>';
        WPRP_Dashboard::totals(3, count($queries), 'جمع زمان ردیف‌ها: ' . number_format_i18n(array_sum(array_column($queries, 'seconds')), 6) . ' ثانیه');
        echo '</table>';
        echo '</section><details class="wprp-panel"><summary>فایل‌های بارگذاری‌شده پس از شروع ثبت (' . count((array)($r['files'] ?? array())) . ')</summary><textarea readonly style="width:100%;min-height:220px">' . esc_textarea(implode("\n", (array)($r['files'] ?? array()))) . '</textarea>';
        echo '</details></details>';
    }

    private static function delete_reports() {
        global $wpdb;
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('wprp_report_') . '%'));
        foreach ($names as $name) {
            $id = substr($name, strlen('wprp_report_'));
            delete_option($name);
            delete_option('wprp_index_' . $id);
            delete_option('wprp_write_' . $id);
            delete_transient('wprp_browser_' . $id);
            delete_transient('wprp_duration_' . $id);
        }
        $upload = wp_upload_dir();
        $dir = trailingslashit($upload['basedir']) . 'wp-request-profiler';
        foreach ((array) glob($dir . '/*.json') as $file) {
            $id = basename($file, '.json');
            if (WPRP_Browser::valid_id($id) && @unlink($file)) delete_transient('wprp_browser_' . $id);
        }
    }

    private static function attach_browser($report, $id, $listing = false) {
        $browser = get_transient('wprp_browser_' . $id);
        if (is_array($browser) && !empty($report['schema_version']) && $report['schema_version'] >= 3) {
            $report['browser'] = $listing ? array_intersect_key($browser, array('ttfb_ms' => true)) : $browser;
        }
        if (!$listing && ($report['schema_version'] ?? 0) >= 4) {
            $report['report_store_ms'] = get_option('wprp_write_' . $id, null);
            $ttfb = $report['browser']['ttfb_ms'] ?? null;
            $report['ttfb_minus_php_snapshot_ms'] = is_numeric($ttfb) ? $ttfb - $report['php_to_snapshot_ms'] : null;
        }
        if (isset($report['admin']) && in_array($report['admin']['transport'], array('ajax', 'rest'), true)) {
            $duration = get_transient('wprp_duration_' . $id);
            $report['admin']['browser_headers_ms'] = is_numeric($duration) ? (float) $duration : null;
            $report['admin']['browser_duration_scope'] = is_numeric($duration) ? 'browser_dispatch_to_response_headers' : null;
        }
        return $report;
    }

    public static function maybe_download() {
        if (!current_user_can(self::CAP) || !WPRP_Browser::valid_id($_GET['download'] ?? null)) return;
        $id = $_GET['download'];
        if (!wp_verify_nonce($_GET['_wpnonce'] ?? '', 'wprp_download_' . $id)) wp_die('اعتبار درخواست تأیید نشد');
        $report = self::read_report($id);
        if (!$report) wp_die('گزارش پیدا نشد');
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $id . '.json"');
        echo wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

add_action('plugins_loaded', array('WPR_Request_Profiler', 'boot'), -PHP_INT_MAX);
add_action('admin_menu', array('WPR_Request_Profiler', 'admin_menu'));
add_action('admin_init', array('WPR_Request_Profiler', 'maybe_download'));
add_action('admin_init', array('WPRP_Admin_Capture', 'settings'));
add_action('admin_enqueue_scripts', array('WPRP_Dashboard', 'enqueue'));
add_action('wp_ajax_' . WPRP_Browser::ACTION, array('WPRP_Browser', 'receive'));
add_action('wp_ajax_nopriv_' . WPRP_Browser::ACTION, array('WPRP_Browser', 'receive'));
add_action('wp_ajax_wprp_admin_duration', array('WPRP_Admin_Capture', 'receive_duration'));
