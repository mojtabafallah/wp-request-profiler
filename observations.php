<?php
defined('ABSPATH') || exit;

final class WPRP_Observations {
    public static $events = array();
    public static $spans = array();
    public static $template = '';
    public static $http = array();
    private static $pending = array();

    public static function event($name) {
        self::$events[] = array('point' => $name, 'tick' => hrtime(true));
    }

    public static function timeline($start, $request_offset) {
        $rows = array(array(
            'from' => 'آغاز درخواست PHP (REQUEST_TIME_FLOAT)', 'to' => 'آغاز پروفایلر',
            'seconds' => $request_offset / 1000, 'covered_ms' => 0,
            'uncovered_ms' => $request_offset, 'since_php_ms' => $request_offset,
        ));
        $previous = $start;
        $point = 'آغاز پروفایلر';
        $cursor = 0;
        $span_count = count(self::$spans);
        foreach (self::$events as $event) {
            $tick = $event['tick'];
            $covered = 0;
            while ($cursor < $span_count) {
                list($from, $to) = self::$spans[$cursor];
                if ($from >= $tick) break;
                $covered += max(0, min($to, $tick) - max($from, $previous));
                if ($to > $tick) break;
                $cursor++;
            }
            $rows[] = array(
                'from' => $point, 'to' => $event['point'],
                'seconds' => ($tick - $previous) / 1e9,
                'covered_ms' => $covered / 1e6,
                'uncovered_ms' => max(0, $tick - $previous - $covered) / 1e6,
                'since_php_ms' => $request_offset + ($tick - $start) / 1e6,
            );
            $point = $event['point'];
            $previous = $tick;
        }
        return $rows;
    }

    public static function query_data($data) {
        $data['wprp_callback'] = WPRP_Diagnostics::current_callback();
        return $data;
    }

    public static function safe_query($sql) {
        // Only a verb and one-way grouping ID leave this function.
        preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE|SHOW|SET|WITH|ALTER|CREATE|DROP)\b/i', $sql, $verb);
        $shape = preg_replace(
            <<<'REGEX'
~'(?:\\.|''|[^'\\])*'|"(?:\\.|""|[^"\\])*"|/\*[\s\S]*?\*/|(?:--\s|#)[^\r\n]*|\b(?:0x[0-9a-f]+|\d+(?:\.\d+)?)\b~i
REGEX
            , '?', $sql);
        $shape = strtolower(trim(preg_replace('/\s+/', ' ', $shape ?? '')));
        return strtoupper($verb[1] ?? 'SQL') . ' · ' . substr(hash_hmac('sha256', $shape, wp_salt('auth')), 0, 16);
    }

    public static function http_start($args, $url) {
        self::$pending[$url][] = array(hrtime(true), WPRP_Diagnostics::current_callback());
        return $args;
    }

    public static function http_pre($result, $args, $url) {
        if ($result !== false) self::http_finish($result, 'response', 'short_circuit', $args, $url);
        return $result;
    }

    public static function http_finish($result, $context, $transport, $args, $url) {
        if ($context !== 'response' || empty(self::$pending[$url])) return;
        list($start, $callback) = array_pop(self::$pending[$url]);
        $ms = (hrtime(true) - $start) / 1e6;
        $error = is_wp_error($result);
        self::$http[] = array(
            'destination' => (string) wp_parse_url($url, PHP_URL_HOST),
            'ms' => $ms, 'callback_id' => $callback,
            'result' => $error ? (preg_match('/timed out|timeout|cURL error 28/i', $result->get_error_message()) ? 'timeout' : 'error') : (int) wp_remote_retrieve_response_code($result),
            'short_circuit' => $transport === 'short_circuit',
        );
    }

    public static function pending_http_count() {
        return array_sum(array_map('count', self::$pending));
    }

    public static function summary($report) {
        $sql = array();
        $patterns = array();
        $http = array();
        foreach ($report['queries'] as $query) {
            $id = $query['callback_id'] ?? '';
            $sql[$id][] = $query['seconds'];
            $key = $query['sql'];
            $patterns[$key] = ($patterns[$key] ?? 0) + 1;
        }
        foreach ($report['http'] as $request) $http[$request['callback_id'] ?? ''][] = $request;
        $slow = array();
        foreach (array_slice($report['callbacks'], 0, 10) as $row) {
            $id = $row['id'];
            $row['scope'] = 'callback_self_excluding_measured_children';
            $row['sql_count'] = count($sql[$id] ?? array());
            $row['sql_ms'] = array_sum($sql[$id] ?? array()) * 1000;
            $row['http'] = $http[$id] ?? array();
            $slow[] = $row;
        }
        arsort($patterns);
        return array(
            'slow_callbacks' => $slow, 'query_patterns' => $patterns,
            'sql_without_callback' => count($sql[''] ?? array()),
            'http_without_callback' => count($http[''] ?? array()),
            'scope' => 'Locations of observed work; operation durations may already be included in callback times.',
            'limitations' => array(
                'Late hook markers are observation points and can precede callbacks registered later at the same priority.',
                'Self time includes unmeasured work. Template selection is a filter observation, not an execution boundary.',
                'HTTP coverage requires observed WordPress HTTP API hooks; direct transport calls are outside scope.',
                'Cache state is unknown without an observed header. Headers added upstream after PHP are not available here.',
            ),
        );
    }
}
