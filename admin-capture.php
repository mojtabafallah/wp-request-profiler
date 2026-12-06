<?php
defined('ABSPATH') || exit;

final class WPRP_Admin_Capture {
    const COOKIE = 'wprp_admin_capture';
    const TTL = 900;
    const GROUP_HEADER = 'HTTP_X_WPRP_EDITOR';
    private static $grant = null;
    private static $request = null;
    private static $started = 0;
    private static $observed = false;

    public static function settings() {
        if (!isset($_POST['wprp_admin_control']) || !current_user_can('manage_options')) return;
        if (($_GET['page'] ?? null) !== 'wprp') return;
        check_admin_referer('wprp_admin_control');
        $type = self::key($_POST['wprp_admin_type'] ?? null);
        $scopes = array_intersect(array('list', 'editor', 'write'), array_filter((array) ($_POST['wprp_admin_scopes'] ?? array()), 'is_string'));
        $start = $_POST['wprp_admin_control'] === 'start';
        if ($start && (!$scopes || !isset(self::types()[$type]))) {
            wp_safe_redirect(admin_url('tools.php?page=wprp'));
            exit;
        }
        $token = self::secret($_COOKIE[self::COOKIE] ?? null);
        if ($token && self::authorized()) delete_transient(self::key_for('admin', $token));
        if ($start) {
            $token = wp_generate_password(48, false, false);
            set_transient(self::key_for('admin', $token), array(
                'binding' => self::binding(), 'type' => $type, 'scopes' => $scopes,
                'expires' => time() + self::TTL,
            ), self::TTL);
        }
        setcookie(self::COOKIE, $start ? $token : '', array(
            'expires' => $start ? time() + self::TTL : time() - HOUR_IN_SECONDS,
            'path' => COOKIEPATH ?: '/', 'domain' => COOKIE_DOMAIN ?: '',
            'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax',
        ));
        wp_safe_redirect(admin_url('tools.php?page=wprp'));
        exit;
    }

    private static function binding() {
        $session = wp_get_session_token();
        return $session ? hash_hmac('sha256', get_current_user_id() . ':' . $session, wp_salt('auth')) : null;
    }

    public static function authorized($fresh = false) {
        $token = self::secret($_COOKIE[self::COOKIE] ?? null);
        if (!$token || !current_user_can('manage_options')) return null;
        $key = self::key_for('admin', $token);
        if ($fresh && wp_using_ext_object_cache()) {
            $grant = wp_cache_get($key, 'transient', true);
        } elseif ($fresh && !wp_installing()) {
            global $wpdb;
            $stored = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . $key));
            $grant = maybe_unserialize($stored);
        } else {
            $grant = get_transient($key);
        }
        $binding = self::binding();
        if (!$binding || !is_array($grant) || $grant['expires'] <= time() ||
            !hash_equals($grant['binding'], $binding)) return null;
        $grant['session_key'] = $key;
        return $grant;
    }

    private static function secret($value) {
        return is_string($value) && preg_match('/\A[a-zA-Z0-9]{48}\z/', $value) ? $value : null;
    }

    private static function key_for($kind, $token) {
        return 'wprp_' . $kind . '_' . hash('sha256', $token);
    }

    private static function key($value) {
        return is_string($value) && preg_match('/\A[a-z0-9_-]{1,48}\z/', $value) ? $value : null;
    }

    private static function id($value) {
        return is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0 ? (int) $value : null;
    }

    private static function group($secret, $kind = 'group') {
        $token = self::secret($secret);
        if (!$token) return null;
        $group = get_transient(self::key_for($kind, $token));
        if (!is_array($group) || $group['session_key'] !== self::$grant['session_key']) return null;
        return $group;
    }

    public static function begin($path, $method) {
        if (empty($_COOKIE[self::COOKIE])) return null;
        $file = basename($path);
        $header = $_SERVER[self::GROUP_HEADER] ?? null;
        $admin = is_admin() && in_array($file, array('edit.php', 'post-new.php', 'post.php', 'admin-ajax.php', 'admin.php', 'revision.php'), true);
        if (!$admin && !self::secret($header)) return null;
        self::$grant = self::authorized();
        if (!self::$grant) return null;
        $type = self::$grant['type'];
        $group = self::group($header ?: ($_GET['wprp_editor'] ?? null));
        $id = null;
        $operation = null;
        $kind = 'admin_page';
        $scope = 'editor';
        $route = null;
        $flags = array();

        if ($admin && $file === 'edit.php' && $method === 'GET') {
            if (self::key($_GET['post_type'] ?? 'post') !== $type ||
                !in_array($_GET['action'] ?? '', array('', '-1'), true) || !in_array($_GET['action2'] ?? '', array('', '-1'), true)) return null;
            $operation = 'list';
            $scope = 'list';
            foreach (array('s' => 'search', 'paged' => 'pagination', 'orderby' => 'sort', 'order' => 'sort',
                'post_status' => 'status', 'm' => 'date', 'cat' => 'category', 'product_cat' => 'product_category',
                'product_type' => 'product_type', 'stock_status' => 'stock_status', 'product_brand' => 'brand',
                'product_shipping_class' => 'shipping_class', 'filter_action' => 'filter') as $key => $flag) {
                if (isset($_GET[$key]) && is_scalar($_GET[$key]) && (string) $_GET[$key] !== '') $flags[$flag] = true;
            }
        } elseif ($admin && $file === 'post-new.php' && $method === 'GET') {
            if (self::key($_GET['post_type'] ?? 'post') !== $type) return null;
            $operation = 'editor_new';
        } elseif ($admin && $file === 'post.php') {
            $id = self::id($method === 'GET' ? ($_GET['post'] ?? null) : ($_POST['post_ID'] ?? null));
            if (!$id || get_post_type($id) !== $type) return null;
            if ($method === 'GET' && ($_GET['action'] ?? '') === 'edit') {
                $operation = 'editor_open';
                $redirect = self::group($_GET['wprp_follow'] ?? null, 'follow');
                if ($redirect && $redirect['post_id'] === $id &&
                    delete_transient(self::key_for('follow', $_GET['wprp_follow']))) {
                    $group = $redirect;
                    $operation = 'editor_after_save';
                    if (in_array('write', self::$grant['scopes'], true)) $scope = 'write';
                }
            } elseif ($method === 'POST' && ($_POST['action'] ?? '') === 'editpost') {
                $operation = 'write_unconfirmed';
                $scope = 'write';
                $kind = 'admin_form';
            }
        } elseif ($admin && $file === 'revision.php' && $method === 'GET' && ($_GET['action'] ?? 'view') === 'view') {
            $revision = self::id($_GET['revision'] ?? null);
            $id = $revision ? wp_is_post_revision($revision) : null;
            if (!$id || get_post_type($id) !== $type) return null;
            $operation = 'revision_read';
        } elseif ($admin && $file === 'admin.php' && $method === 'GET' && $type === 'product' &&
            ($_GET['page'] ?? '') === 'woocommerce-products-dashboard') {
            $operation = 'list';
            $scope = 'list';
            $route = 'woocommerce-products-dashboard';
        } elseif ($admin && $file === 'admin.php' && $method === 'GET' && $type === 'product' &&
            ($_GET['page'] ?? '') === 'wc-admin' && is_string($_GET['path'] ?? null) &&
            preg_match('~\A/product(?:/(new|[1-9][0-9]*))?/?\z~', $_GET['path'], $match)) {
            $id = self::id($match[1] ?? null);
            if ($id && get_post_type($id) !== $type) return null;
            $operation = $id ? 'editor_open' : 'editor_new';
            $route = '/product' . ($id ? '/{id}' : '/new');
        } elseif ($admin && $file === 'admin-ajax.php' && $method === 'POST') {
            $kind = 'ajax';
            $action = $_POST['action'] ?? ($_GET['action'] ?? '');
            if ($type === 'product' && in_array($action, array('woocommerce_load_variations', 'woocommerce_save_variations'), true)) {
                $id = self::id($_POST['product_id'] ?? null);
                $operation = $action === 'woocommerce_load_variations' ? 'variations_load' : 'variations_save_request';
                $scope = $operation === 'variations_load' ? 'editor' : 'write';
                $route = $action;
            } elseif ($action === 'heartbeat' && isset($_POST['data']['wp_autosave']) && is_array($_POST['data']['wp_autosave'])) {
                $id = self::id($_POST['data']['wp_autosave']['post_id'] ?? null);
                $operation = 'autosave';
                $scope = 'write';
                $route = 'heartbeat.wp_autosave';
            }
            if (!$id || get_post_type($id) !== $type) return null;
        } elseif (!$admin && $group) {
            $route = $_GET['rest_route'] ?? null;
            if ($route === null) {
                $prefix = wp_parse_url(rest_url(), PHP_URL_PATH);
                if (is_string($prefix) && $prefix !== '/' && strpos($path, rtrim($prefix, '/') . '/') === 0) {
                    $route = substr($path, strlen(rtrim($prefix, '/')));
                }
            }
            if (!is_string($route)) return null;
            foreach ($group['rest'] as $base) {
                if (!preg_match('~\A' . preg_quote($base, '~') . '(?:/([1-9][0-9]*)(?:/(autosaves|variations|revisions)(?:/[1-9][0-9]*)?)?)?/?\z~', $route, $parts)) continue;
                $id = self::id($parts[1] ?? null);
                $suffix = $parts[2] ?? '';
                if ($id && get_post_type($id) !== $type) return null;
                if ($method === 'GET' && ($id || ($_GET['context'] ?? '') === 'edit' || $group['post_id'] === null)) {
                    $reads = array('variations' => 'variations_load', 'autosaves' => 'autosave_read', 'revisions' => 'revision_read');
                    $operation = $reads[$suffix] ?? ($group['operation'] === 'list' ? 'list_data' : 'editor_data');
                    if ($operation === 'list_data') $scope = 'list';
                } elseif ($suffix !== 'revisions' && in_array($method, array('POST', 'PUT', 'PATCH'), true)) {
                    $scope = 'write';
                    $operation = $suffix === 'autosaves' ? 'autosave' : ($suffix === 'variations' ? 'variations_save_request' : 'write_unconfirmed');
                }
                $kind = 'rest';
                $route = rtrim($route, '/');
                break;
            }
        }
        if (!$operation) return null;

        if ($group && ($id !== $group['post_id'] ||
            $kind === 'admin_page' && $operation !== 'editor_after_save')) $group = null;
        self::$request = array(
            'transport' => $kind, 'content_type' => $type, 'operation' => $operation,
            'screen' => null, 'post_id' => $id, 'route' => $route, 'list_signals' => array_keys($flags),
            'group_id' => $group['id'] ?? null, 'correlation' => $group ? 'page_token' : 'independent',
            'save_events' => array(), 'rest_handler_observed' => null,
            'request_start_epoch_ms' => ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)) * 1000,
        );
        if (!in_array($scope, self::$grant['scopes'], true)) {
            if ($kind === 'admin_page' && in_array('write', self::$grant['scopes'], true) &&
                $operation !== 'list') add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
            return null;
        }
        self::$started = hrtime(true);
        if ($kind === 'admin_page') add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        if ($kind === 'admin_form') add_filter('wp_redirect', array(__CLASS__, 'follow_redirect'), PHP_INT_MAX);
        add_action('wp_after_insert_post', array(__CLASS__, 'observe_write'), PHP_INT_MIN, 4);
        if ($operation === 'variations_save_request') {
            add_action('woocommerce_save_product_variation', array(__CLASS__, 'observe_variation_save'), PHP_INT_MIN);
        }
        if ($kind === 'rest') add_filter('rest_request_before_callbacks', array(__CLASS__, 'observe_rest'), PHP_INT_MIN, 3);
        return self::$request;
    }

    public static function set_report_id($id) {
        if (self::$request['transport'] === 'admin_page' && !self::$request['group_id']) {
            self::$request['group_id'] = $id;
            self::$request['correlation'] = 'page_root';
        }
    }

    public static function enqueue() {
        $screen = get_current_screen();
        if (!$screen) return;
        self::$request['screen'] = self::key($screen->id);
        if (self::$request['operation'] === 'list' && self::$request['route'] !== 'woocommerce-products-dashboard') return;
        if (self::$request['operation'] === 'revision_read') return;
        $post = $GLOBALS['post'] ?? null;
        if ($post instanceof WP_Post && $post->post_type === self::$grant['type'] && in_array($screen->base, array('post', 'post-new'), true)) {
            self::$request['post_id'] = (int) $post->ID;
            if ($post->post_status === 'auto-draft') self::$request['auto_draft_on_open'] = true;
        }
        $token = wp_generate_password(48, false, false);
        $rest = rest_get_route_for_post_type_items(self::$grant['type']);
        $bases = is_string($rest) && $rest !== '' ? array(rtrim($rest, '/')) : array();
        if (self::$grant['type'] === 'product') $bases = array_merge($bases, array('/wc/v3/products', '/wc-admin/products', '/wc-analytics/products', '/wc/v4/products'));
        $group_id = self::$request['group_id'] ?: wp_generate_password(20, false, false);
        set_transient(self::key_for('group', $token), array(
            'id' => $group_id, 'session_key' => self::$grant['session_key'],
            'post_id' => self::$request['post_id'], 'rest' => $bases, 'operation' => self::$request['operation'],
        ), max(1, self::$grant['expires'] - time()));
        wp_enqueue_script('wprp-admin-editor', plugins_url('admin-capture.js', __FILE__), array(), '0.5.0', false);
        wp_add_inline_script('wprp-admin-editor', 'window.wprpAdminCapture = ' . wp_json_encode(array(
            'token' => $token, 'expires' => self::$grant['expires'], 'ajax' => admin_url('admin-ajax.php', 'relative'),
            'post' => admin_url('post.php', 'relative'), 'rest' => rest_url(), 'bases' => $bases,
            'write' => in_array('write', self::$grant['scopes'], true),
        ), JSON_HEX_TAG) . ';', 'before');
    }

    public static function observe_rest($response, $handler, $request) {
        self::$request['rest_handler_observed'] = untrailingslashit($request->get_route()) === self::$request['route'];
        return $response;
    }

    public static function observe_write($id, $post, $update, $before) {
        $revision_parent = $post->post_type === 'revision' ? (int) $post->post_parent : null;
        $variation = self::$grant['type'] === 'product' && $post->post_type === 'product_variation';
        $related = $variation ? (int) $post->post_parent : ($revision_parent ?: (int) $id);
        if (self::$request['post_id'] && $related !== self::$request['post_id']) return;
        if ($post->post_type !== self::$grant['type'] && ((!$revision_parent && !$variation) || get_post_type($related) !== self::$grant['type'])) return;
        $old = $before instanceof WP_Post ? $before->post_status : null;
        $new = self::key($post->post_status);
        $event = $variation ? 'variation_written' : ($revision_parent ? (wp_is_post_autosave($id) ? 'autosave_revision' : 'revision') :
            ($new === 'auto-draft' ? 'auto_draft' : 'post_written'));
        self::$request['save_events'][] = array('event' => $event, 'from' => $old ? self::key($old) : null,
            'to' => $new, 'offset_ms' => (hrtime(true) - self::$started) / 1e6);
        if (self::$request['operation'] === 'autosave') return;
        if (self::$observed || self::$request['operation'] !== 'write_unconfirmed' || $event !== 'post_written') return;
        self::$observed = true;
        self::$request['post_id'] = $related;
        self::$request['first_save'] = !$update || $old === 'auto-draft';
        self::$request['operation'] = $new === 'publish' && $old !== 'publish' ? 'publish' :
            ($new === 'draft' ? 'save_draft' : (self::$request['first_save'] ? 'first_save' : 'update'));
    }

    public static function observe_variation_save($id) {
        $id = self::id($id);
        if (!$id || get_post_type($id) !== 'product_variation' ||
            wp_get_post_parent_id($id) !== self::$request['post_id']) return;
        self::$request['operation'] = 'variations_save';
        self::$request['save_events'][] = array('event' => 'woocommerce_save_product_variation',
            'related_post_id' => $id, 'from' => null, 'to' => null, 'offset_ms' => (hrtime(true) - self::$started) / 1e6);
    }

    public static function follow_redirect($location) {
        if (!self::$observed || !self::$request['group_id'] || !self::$request['post_id']) return $location;
        $url = wp_parse_url($location);
        $admin = wp_parse_url(admin_url('post.php'));
        if (($url['path'] ?? '') !== $admin['path'] || isset($url['user']) || isset($url['pass'])) return $location;
        if (isset($url['host']) && (strtolower($url['host']) !== strtolower($admin['host']) ||
            ($url['scheme'] ?? $admin['scheme']) !== $admin['scheme'] || ($url['port'] ?? null) !== ($admin['port'] ?? null))) return $location;
        parse_str($url['query'] ?? '', $args);
        if (($args['action'] ?? '') !== 'edit' || self::id($args['post'] ?? null) !== self::$request['post_id']) return $location;
        $token = wp_generate_password(48, false, false);
        set_transient(self::key_for('follow', $token), array(
            'id' => self::$request['group_id'], 'session_key' => self::$grant['session_key'],
            'post_id' => self::$request['post_id'], 'rest' => array(),
        ), min(60, max(1, self::$grant['expires'] - time())));
        return add_query_arg('wprp_follow', $token, $location);
    }

    public static function snapshot() {
        if (!self::authorized(true)) return null;
        self::$request['http_status'] = http_response_code() ?: null;
        $error = error_get_last();
        self::$request['fatal_error_observed'] = in_array($error['type'] ?? null, array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true);
        return self::$request;
    }

    public static function receive_duration() {
        self::$grant = self::authorized();
        $id = $_POST['id'] ?? null;
        if (!self::$grant || !WPRP_Browser::valid_id($id)) wp_send_json_error(null, 403);
        $group = self::group($_POST['editor'] ?? null);
        if (!$group) wp_send_json_error(null, 403);
        $report = get_option('wprp_report_' . $id);
        if (!$report) wp_send_json_error(null, 409);
        if (($report['admin']['group_id'] ?? null) !== $group['id'] ||
            !in_array($report['admin']['transport'] ?? '', array('ajax', 'rest'), true)) wp_send_json_error(null, 403);
        $duration = $_POST['duration'] ?? null;
        if (!is_string($duration) || !is_numeric($duration) || (float) $duration < 0 || (float) $duration > 3600000) wp_send_json_error(null, 400);
        set_transient('wprp_duration_' . $id, round((float) $duration, 1), 7 * DAY_IN_SECONDS);
        wp_send_json_success();
    }

    public static function types() {
        return get_post_types(array('show_ui' => true), 'objects');
    }
}
