<?php
if (!defined('ABSPATH')) exit;

final class WPRP_Diagnostics {
    private static $callbacks = array();
    private static $wrappers = array();
    private static $stack = array();
    private static $active_callbacks = array();
    private static $assets = array();
    private static $skipped = 0;

    public static function wrap($name, WP_Hook $hook) {
        foreach ($hook->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $id => $entry) {
                $callback = $entry['function'];
                $key = serialize(array($name, $priority, $id));
                if (isset(self::$wrappers[$key]) && self::$wrappers[$key] === $callback) continue;
                if (is_array($callback) && in_array($callback[0], array('WPR_Request_Profiler', 'WPRP_Admin_Capture'), true)) continue;
                try {
                    $reflection = new ReflectionFunction(Closure::fromCallable($callback));
                } catch (Throwable $e) {
                    self::$skipped++;
                    continue;
                }
                foreach ($reflection->getParameters() as $parameter) {
                    if ($parameter->isPassedByReference()) {
                        self::$skipped++;
                        continue 2;
                    }
                }
                $file = wp_normalize_path($reflection->getFileName() ?: '');
                $line = $reflection->getStartLine() ?: 0;
                $label = is_array($callback)
                    ? (is_object($callback[0]) ? get_class($callback[0]) : $callback[0]) . '::' . $callback[1]
                    : (is_string($callback) ? $callback : ($callback instanceof Closure ? 'Closure' : get_class($callback) . '::__invoke'));
                $row = array(
                    'hook' => $name, 'priority' => $priority, 'callback' => $label,
                    'component' => self::file_owner($file), 'file' => self::relative_file($file), 'line' => $line,
                    'count' => 0, 'total_ms' => 0.0, 'self_ms' => 0.0, 'max_ms' => 0.0,
                );
                $group = serialize(array($key, $label, $file, $line));
                $row['id'] = hash('sha256', $group);
                self::$wrappers[$key] = static function (...$args) use ($callback, $group, $row) {
                    self::$stack[] = 0;
                    self::$active_callbacks[] = $row['id'];
                    $start = hrtime(true);
                    try {
                        return $callback(...$args);
                    } finally {
                        $end = hrtime(true);
                        $elapsed = $end - $start;
                        array_pop(self::$active_callbacks);
                        $children = array_pop(self::$stack);
                        $parent = count(self::$stack) - 1;
                        if ($parent >= 0) self::$stack[$parent] += $elapsed;
                        else WPRP_Observations::$spans[] = array($start, $end);
                        if (!isset(self::$callbacks[$group])) self::$callbacks[$group] = $row;
                        $stats = &self::$callbacks[$group];
                        $ms = $elapsed / 1e6;
                        $stats['count']++;
                        $stats['total_ms'] += $ms;
                        $stats['self_ms'] += max(0, $elapsed - $children) / 1e6;
                        $stats['max_ms'] = max($stats['max_ms'], $ms);
                    }
                };
                // WordPress retains the original ID, priority, and accepted_args.
                $hook->callbacks[$priority][$id]['function'] = self::$wrappers[$key];
            }
        }
    }

    public static function current_callback() {
        return end(self::$active_callbacks) ?: null;
    }

    public static function file_owner($file) {
        $roots = array(
            'Plugin' => WP_PLUGIN_DIR,
            'MU plugin' => WPMU_PLUGIN_DIR,
            'Theme' => WP_CONTENT_DIR . '/themes',
        );
        foreach ((array) ($GLOBALS['wp_plugin_paths'] ?? array()) as $link => $real) {
            $prefix = rtrim(wp_normalize_path($real), '/') . '/';
            if (strpos($file, $prefix) === 0) {
                $file = wp_normalize_path($link) . '/' . substr($file, strlen($prefix));
                break;
            }
        }
        foreach ($roots as $type => $root) {
            $prefix = rtrim(wp_normalize_path($root), '/') . '/';
            if (strpos($file, $prefix) === 0) return $type . ' / ' . strtok(substr($file, strlen($prefix)), '/');
        }
        if (strpos($file, wp_normalize_path(ABSPATH) . WPINC . '/') === 0 ||
            strpos($file, wp_normalize_path(ABSPATH) . 'wp-admin/') === 0) return 'WordPress core';
        return 'Unattributed';
    }

    public static function relative_file($file) {
        $root = wp_normalize_path(ABSPATH);
        return strpos($file, $root) === 0 ? substr($file, strlen($root)) : basename($file);
    }

    public static function clean_url($src) {
        $parts = wp_parse_url($src);
        if (!is_array($parts) || empty($parts['path'])) return '';
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme && !in_array($scheme, array('http', 'https'), true)) return '';
        return (isset($parts['host']) ? '//' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') : '') . $parts['path'];
    }

    public static function resource_url($src) {
        $url = self::clean_url($src);
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (preg_match('~/(?:wp-includes|wp-admin|wp-content/(?:plugins|themes|mu-plugins))/[a-z0-9._/-]+$~i', $path) &&
            preg_match('/\.(?:css|m?js|woff2?|ttf|svg|png|jpe?g|gif|webp|avif|ico)$/i', $path)) return $url;
        $host = wp_parse_url($url, PHP_URL_HOST);
        return $host ? '//' . $host . '/[path-hidden]' : '';
    }

    public static function script($src, $handle) { return self::asset($src, $handle, 'JS'); }
    public static function style($src, $handle) { return self::asset($src, $handle, 'CSS'); }

    private static function asset($src, $handle, $type) {
        if (!is_string($src) || count(self::$assets) >= 500) return $src;
        $url = self::clean_url($src);
        if (!$url) return $src;
        $owner = 'Unattributed';
        foreach (array('Plugin' => plugins_url(), 'MU plugin' => WPMU_PLUGIN_URL, 'Theme' => get_theme_root_uri()) as $label => $root) {
            $prefix = rtrim(self::clean_url($root), '/') . '/';
            if ($prefix !== '/' && strpos($url, $prefix) === 0) {
                $owner = $label . ' / ' . strtok(substr($url, strlen($prefix)), '/');
                break;
            }
        }
        $safe_url = self::resource_url($src);
        $path = strpos($safe_url, '[path-hidden]') === false ? (string) wp_parse_url($safe_url, PHP_URL_PATH) : '';
        self::$assets[$type . ':' . $handle] = array(
            'handle' => $handle, 'type' => $type,
            'file' => basename($path),
            'component' => $owner, 'url' => $safe_url,
        );
        return $src;
    }

    public static function snapshot() {
        $callbacks = array_values(self::$callbacks);
        usort($callbacks, static function ($a, $b) { return $b['self_ms'] <=> $a['self_ms']; });
        $components = array();
        foreach ($callbacks as $row) {
            $owner = $row['component'];
            if (!isset($components[$owner])) $components[$owner] = 0;
            $components[$owner] += $row['self_ms'];
        }
        arsort($components);
        return array(
            'callbacks' => $callbacks, 'components_ms' => $components, 'assets' => array_values(self::$assets),
            'skipped_callback_observations' => self::$skipped,
        );
    }
}
