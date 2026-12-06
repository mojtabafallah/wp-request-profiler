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

    private static function table($headers, $rows) {
        if (!$rows) return;
        echo '<div class="wprp-scroll"><table class="widefat striped"><thead><tr>';
        foreach ($headers as $header) echo '<th scope="col">' . esc_html($header) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($row as $value) echo '<td>' . esc_html((string) $value) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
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
        echo '<nav class="wprp-nav" aria-label="Report sections"><a href="#wprp-components">PHP callbacks</a><a href="#wprp-assets">Browser assets</a><a href="#wprp-phases">Request phases</a><a href="#wprp-sql">Database</a></nav>';
        echo '<section class="wprp-panel" id="wprp-components"><h3>PHP callbacks by plugin and theme</h3>';
        $rows = array();
        foreach ($report['components_ms'] ?? array() as $name => $ms) {
            $rows[] = array($name, number_format_i18n($ms, 1));
        }
        if ($rows) {
            echo '<p>Ranked by time after subtracting nested measured callbacks. Work in unmeasured calls is counted with its measured caller.</p>';
            self::table(array('Component', 'Measured self time (ms)'), $rows);
            $rows = array();
            foreach ($report['callbacks'] as $row) {
                $rows[] = array(
                    $row['component'], $row['callback'], $row['hook'], $row['count'],
                    number_format_i18n($row['self_ms'], 1), number_format_i18n($row['total_ms'], 1),
                    $row['file'] ? $row['file'] . ':' . $row['line'] : '',
                );
            }
            echo '<details open><summary>Individual callbacks, slowest first</summary>';
            self::table(array('Component', 'Callback', 'Hook', 'Calls', 'Self (ms)', 'Total (ms)', 'PHP source'), $rows);
            echo '</details>';
        } else {
            echo '<p>No individual callbacks were recorded. Run a fresh capture on the page you want to inspect.</p>';
        }
        if (!empty($report['skipped_callback_observations'])) {
            echo '<p>Unsupported callback observations skipped: ' . esc_html($report['skipped_callback_observations']) . '</p>';
        }
        echo '</section><section class="wprp-panel" id="wprp-assets"><h3>Browser resources and WordPress assets</h3>';
        self::assets($report);
        echo '</section>';
    }

    private static function assets($report) {
        $browser = $report['browser'] ?? array();
        $assets = array();
        foreach ($report['assets'] ?? array() as $asset) $assets[$asset['url']][] = $asset;
        if ($browser) {
            $metrics = array();
            foreach (array('ttfb_ms' => 'Browser TTFB', 'dom_ms' => 'DOM ready', 'load_ms' => 'Page load') as $key => $label) {
                if (isset($browser[$key])) $metrics[$label] = number_format_i18n($browser[$key]) . ' ms';
            }
            self::metrics($metrics);
            echo '<p>Sorted by request duration. Requests may overlap. Blocking uses the browser signal when available. A dash means transfer size was unavailable or zero.</p>';
            $rows = array();
            foreach ($browser['resources'] as $resource) {
                $registered = $assets[$resource['url']] ?? array();
                $rows[] = array(
                    $resource['file'], $resource['url'], implode(', ', array_unique(array_column($registered, 'component'))) ?: 'Unattributed',
                    implode(', ', array_column($registered, 'handle')), $resource['initiator'],
                    number_format_i18n($resource['duration_ms'], 1),
                    isset($resource['transfer_bytes']) ? size_format($resource['transfer_bytes'], 1) : '?',
                    $resource['render_blocking'] ? 'Blocking' : '',
                );
            }
            self::table(array('File', 'URL path', 'Component', 'WP handle', 'Initiator', 'Duration (ms)', 'Transferred', 'Rendering'), $rows);
        } else {
            echo '<p>Browser data is unavailable. Leave the profiled tab open until it loads, then refresh this report. Browser captures expire after seven days.</p>';
        }
        if ($assets) {
            echo '<details><summary>CSS and JS emitted by WordPress</summary>';
            $rows = array();
            foreach ($report['assets'] as $asset) {
                $rows[] = array($asset['file'], $asset['type'], $asset['handle'], $asset['component'], $asset['url']);
            }
            self::table(array('File', 'Type', 'Handle', 'Component', 'URL path'), $rows);
            echo '</details>';
        }
    }
}
