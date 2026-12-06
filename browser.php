<?php
if (!defined('ABSPATH')) exit;

final class WPRP_Browser {
    const ACTION = 'wprp_browser';

    public static function enqueue($id, $admin = false) {
        $config = array(
            'endpoint' => admin_url('admin-ajax.php', 'relative'),
            'id' => $id,
            'expires' => time() + 600,
            'admin' => $admin,
        );
        $config['nonce'] = self::signature($id, $config['expires'], $admin);
        wp_enqueue_script('wprp-browser', plugins_url('browser.js', __FILE__), array(), '0.5.0', false);
        wp_add_inline_script('wprp-browser', 'window.wprpCapture = ' . wp_json_encode($config, JSON_HEX_TAG) . ';', 'before');
    }

    public static function valid_id($id) {
        return is_string($id) && preg_match('/\A[0-9]{8}-[0-9]{6}-[a-zA-Z0-9]{5}\z/', $id);
    }

    public static function receive() {
        $id = $_POST['id'] ?? '';
        $expires = is_scalar($_POST['expires'] ?? null) ? (int) $_POST['expires'] : 0;
        $nonce = $_POST['nonce'] ?? null;
        $admin = ($_POST['admin'] ?? '') === '1';
        if (!self::valid_id($id) || $expires < time() || $expires > time() + 600 ||
            !is_string($nonce) || !hash_equals(self::signature($id, $expires, $admin), $nonce) ||
            ($admin && !WPRP_Admin_Capture::authorized()) ||
            get_transient('wprp_browser_' . $id)) wp_send_json_error(null, 403);
        if (!isset($_POST['data']) || !is_string($_POST['data']) || strlen($_POST['data']) > 200000) {
            wp_send_json_error(null, 400);
        }
        $input = json_decode(wp_unslash($_POST['data']), true);
        if (!is_array($input) || !isset($input['resources']) || !is_array($input['resources'])) wp_send_json_error(null, 400);

        $data = array('request_id' => $id, 'ttfb_scope' => 'PerformanceNavigationTiming.responseStart - startTime', 'resources' => array());
        foreach (array('ttfb_ms', 'dom_ms', 'load_ms') as $key) {
            $data[$key] = self::number($input[$key] ?? null, 3600000);
        }
        foreach (array_slice($input['resources'], 0, 170) as $entry) {
            if (!is_array($entry) || !isset($entry['url']) || !is_string($entry['url'])) continue;
            $url = WPRP_Diagnostics::resource_url(substr($entry['url'], 0, 750));
            if (!$url) continue;
            $data['resources'][] = array(
                'url' => $url,
                'file' => basename((string) wp_parse_url($url, PHP_URL_PATH)),
                'initiator' => sanitize_key(is_string($entry['initiator'] ?? null) ? $entry['initiator'] : ''),
                'duration_ms' => self::number($entry['duration_ms'] ?? null, 3600000),
                'transfer_bytes' => self::number($entry['transfer_bytes'] ?? null, 1000000000),
                'start_ms' => self::number($entry['start_ms'] ?? null, 3600000),
                'render_blocking' => true === ($entry['render_blocking'] ?? null),
            );
        }
        usort($data['resources'], static function ($a, $b) { return $b['duration_ms'] <=> $a['duration_ms']; });
        // The browser and the server request can finish in either order.
        set_transient('wprp_browser_' . $id, $data, 7 * DAY_IN_SECONDS);
        wp_send_json_success();
    }

    private static function number($value, $max) {
        return is_numeric($value) ? round(min($max, max(0, (float) $value)), 1) : null;
    }

    private static function signature($id, $expires, $admin) {
        return hash_hmac('sha256', self::ACTION . '|' . $id . '|' . $expires . ($admin ? '|admin' : ''), wp_salt('nonce'));
    }
}
