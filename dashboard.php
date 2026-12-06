<?php
if (!defined('ABSPATH')) exit;

final class WPRP_Dashboard {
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
            $rows = array();
            $callbacks = $report['callbacks'] ?? array();
            foreach ($callbacks as $row) {
                $rows[] = array(
                    $row['component'], $row['callback'], $row['hook'], $row['count'],
                    number_format_i18n($row['self_ms'], 1), number_format_i18n($row['total_ms'], 1),
                    $row['file'] ? $row['file'] . ':' . $row['line'] : '',
                );
            }
            echo '<details open><summary>توابع به ترتیب بیشترین زمان</summary>';
            self::table(array('جزء', 'تابع', 'هوک', 'دفعات اجرا', 'زمان مستقیم (میلی‌ثانیه)', 'زمان کل (میلی‌ثانیه)', 'مسیر فایل PHP'), $rows,
                'جمع اجراها: ' . number_format_i18n(array_sum(array_column($callbacks, 'count'))) .
                ' | جمع زمان مستقیم: ' . number_format_i18n(array_sum(array_column($callbacks, 'self_ms')), 1) . ' میلی‌ثانیه');
            echo '</details>';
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
        foreach ($report['assets'] ?? array() as $asset) $assets[$asset['url']][] = $asset;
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
        if ($assets) {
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
