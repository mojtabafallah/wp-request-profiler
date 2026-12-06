<?php
defined('ABSPATH') || exit;

final class WPRP_Elementor_CSS {
    const HOOK = 'elementor/css-file/post/parse';
    private static $rows = array();
    private static $updates = array();

    public static function begin($css) {
        $post_id = null;
        if ($css instanceof \Elementor\Core\Files\CSS\Post) {
            $id = $css->get_post_id();
            if (is_numeric($id) && (int) $id > 0) $post_id = (int) $id;
        }

        $row = count(self::$rows);
        self::$rows[] = array(
            'post_id' => $post_id, 'post_type' => null, 'template_type' => null,
            'duration_ms' => null, 'duration_scope' => 'hook_dispatch_to_tail_marker',
            'parent_callback_id' => WPRP_Diagnostics::current_callback(), 'parent_callback' => null,
            'generation' => null, 'generation_evidence' => null,
        );

        if ($post_id && self::frame_object('update_file', \Elementor\Core\Files\Base::class) === $css) {
            $path = $css->get_path();
            $local_path = is_string($path) && preg_match('~\A(?:[a-z]:)?[\\\\/]~i', $path) && !wp_is_stream($path);
            self::$updates[spl_object_id($css)][] = array(
                'object' => $css, 'row' => $row, 'path' => $local_path ? $path : null,
                'before' => $local_path ? self::file_state($path) : null,
            );
        }
        return $row;
    }

    public static function end($row, $ms) {
        self::$rows[$row]['duration_ms'] = $ms;
    }

    public static function metadata_written($meta_id, $post_id, $key, $value) {
        if ($key !== '_elementor_css' || !is_array($value) || !self::$updates) return;
        $css = self::frame_object('update_meta', \Elementor\Core\Files\CSS\Post::class);
        if (!$css) return;
        $object_id = spl_object_id($css);
        $pending = self::$updates[$object_id] ?? array();
        unset(self::$updates[$object_id]);
        if (count($pending) !== 1) return;
        $update = reset($pending);
        $row = &self::$rows[$update['row']];
        if ((int) $post_id !== $row['post_id'] || $row['duration_ms'] === null) return;

        $status = $value['status'] ?? null;
        if ($status === 'inline' && is_string($value['css'] ?? null) && trim($value['css']) !== '') {
            $row['generation'] = 'inline_css_generated';
            $row['generation_evidence'] = array('elementor_update_file_path', 'nonempty_inline_css_metadata_written');
        } elseif ($status === 'file' && $update['path']) {
            $after = self::file_state($update['path']);
            if ($after && $after['size'] > 0 && $after !== $update['before']) {
                $row['generation'] = $update['before'] ? 'css_file_regenerated' : 'css_file_created';
                $row['generation_evidence'] = array('elementor_update_file_path', 'file_status_metadata_written', 'nonempty_local_file_state_changed');
            }
        }
    }

    private static function frame_object($method, $class) {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 32) as $frame) {
            if (($frame['function'] ?? null) === $method && ($frame['class'] ?? null) === $class) {
                return $frame['object'] ?? null;
            }
        }
        return null;
    }

    private static function file_state($path) {
        clearstatcache(false, $path);
        $stat = @stat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000) return null;
        return array_intersect_key($stat, array_flip(array('dev', 'ino', 'size', 'mtime', 'ctime')));
    }

    public static function snapshot($callbacks) {
        $parents = array_column($callbacks, null, 'id');
        $types = array();
        foreach (self::$rows as &$row) {
            $id = $row['post_id'];
            if ($id && !isset($types[$id])) {
                $template = get_post_meta($id, '_elementor_template_type', true);
                $types[$id] = array(get_post_type($id) ?: null, is_string($template) && $template !== '' ? sanitize_key($template) ?: null : null);
            }
            if ($id) list($row['post_type'], $row['template_type']) = $types[$id];
            $parent = $parents[$row['parent_callback_id'] ?? ''] ?? null;
            if ($parent) $row['parent_callback'] = array_intersect_key($parent, array_flip(array('callback', 'hook', 'priority', 'component', 'file', 'line')));
        }
        unset($row);
        return self::$rows;
    }
}
