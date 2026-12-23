<?php

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Passes Elementor Pro Form Submissions dates through WordPress standard date
 * functions (date_i18n / wp_date), so Jalali plugins format them seamlessly.
 */
final class Persian_Elementor_Submissions
{

    const PAGE_SLUG   = 'e-form-submissions';
    const DATE_REGEX  = '/"(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})"/';

    private static $formats = null;   // formats resolved once
    private static $memo    = [];     // memoized formatted dates
    private static $script  = null;   // inline JS built once
    private static $printed = false;  // avoid printing the bridge twice

    public static function init()
    {
        add_filter('rest_post_dispatch', [self::class, 'filter_submissions_rest_response'], 10, 3);

        if (is_admin()) {
            add_action('admin_enqueue_scripts', [self::class, 'enqueue_submissions_admin_assets'], 999);
            add_action('admin_footer', [self::class, 'render_submissions_footer_script'], 999);
        }
    }

    /* ---------------------------------------------------------------- helpers */

    private static function formats()
    {
        if (null === self::$formats) {
            $date = get_option('date_format', 'Y-m-d');
            $time = get_option('time_format', 'H:i');

            self::$formats = [
                'date'     => $date,
                'time'     => $time,
                'datetime' => $date . ' ' . $time,
                'export'   => $date . ' ' . (get_option('time_format') ?: 'H:i:s'),
            ];
        }

        return self::$formats;
    }

    /**
     * Format a GMT datetime string (memoized).
     */
    public static function format_date($datetime_gmt, $format = null)
    {
        if (empty($datetime_gmt)) {
            return '';
        }

        if (null === $format) {
            $format = self::formats()['datetime'];
        }

        $key = $format . '|' . $datetime_gmt;
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }

        $timestamp = strtotime($datetime_gmt . ' UTC');
        if (! $timestamp) {
            return self::$memo[$key] = $datetime_gmt;
        }

        // date_i18n is hooked by WP-Parsidate, Persian Calendar, wp-jalali, ...
        $formatted = date_i18n($format, $timestamp);

        if ($formatted === gmdate($format, $timestamp) && function_exists('wp_date')) {
            $formatted = wp_date($format, $timestamp);
        }

        return self::$memo[$key] = $formatted;
    }

    private static function parts($datetime_gmt)
    {
        $f = self::formats();

        return [
            'date'     => self::format_date($datetime_gmt, $f['date']),
            'time'     => self::format_date($datetime_gmt, $f['time']),
            'datetime' => self::format_date($datetime_gmt, $f['datetime']),
        ];
    }

    /**
     * Collect (and optionally inject) formatted dates for one item, recursively
     * covering actions_log and form_actions_log entries.
     */
    private static function collect(&$item, array &$map, $write_back = true)
    {
        if (is_object($item)) {
            $item = (array) $item;
        }
        if (! is_array($item)) {
            return;
        }

        foreach (['created_at', 'updated_at'] as $field) {
            $gmt_field = $field . '_gmt';
            $val_gmt = ! empty($item[$gmt_field]) ? $item[$gmt_field] : (! empty($item[$field]) ? $item[$field] : '');
            if (empty($val_gmt)) {
                continue;
            }

            $parts = self::parts($val_gmt);

            if ($write_back) {
                $item[$field . '_formatted'] = $parts['datetime'];
            }

            if (! empty($item[$gmt_field])) {
                $map[$item[$gmt_field]] = $parts;
            }
            if (! empty($item[$field])) {
                $map[$item[$field]] = $parts;
            }
        }

        $logs = ! empty($item['actions_log']) ? $item['actions_log'] : (! empty($item['form_actions_log']) ? $item['form_actions_log'] : []);
        if (! empty($logs) && is_array($logs)) {
            foreach ($logs as &$log) {
                self::collect($log, $map, $write_back);
            }
            unset($log);
        }
    }

    public static function build_dates_map($items)
    {
        $map = [];
        foreach ((array) $items as $item) {
            self::collect($item, $map, false);
        }
        return $map;
    }

    /**
     * Preloaded map for the first page of submissions.
     */
    public static function get_preload_dates_map()
    {
        $map = [];

        if (class_exists('\ElementorPro\Modules\Forms\Submissions\Database\Query')) {
            try {
                $result = \ElementorPro\Modules\Forms\Submissions\Database\Query::get_instance()
                    ->get_submissions(['page' => 1, 'per_page' => 100]);

                if (! empty($result['data']) && is_array($result['data'])) {
                    $map = self::build_dates_map($result['data']);
                }
            } catch (\Throwable $e) {
                // Silently ignore.
            }
        }

        return $map;
    }

    /* ------------------------------------------------------------------- REST */

    public static function filter_submissions_rest_response($response, $server, $request)
    {
        if (! $response instanceof \WP_REST_Response) {
            return $response;
        }

        $route = $request->get_route();
        if (false === strpos($route, 'form-submissions')) {
            return $response;
        }

        $data = $response->get_data();
        if (empty($data) || ! is_array($data)) {
            return $response;
        }

        // 1) CSV export.
        $is_export = false !== strpos($route, 'form-submissions/export')
            || (isset($data['extension']) && 'csv' === $data['extension']);

        if ($is_export) {
            if (! empty($data['data']) && is_array($data['data'])) {
                $format = self::formats()['export'];

                foreach ($data['data'] as &$group) {
                    if (empty($group['content']) || ! is_array($group['content'])) {
                        continue;
                    }

                    $rows = $group['content'];
                    for ($i = 1, $len = count($rows); $i < $len; $i++) {
                        $rows[$i] = preg_replace_callback(
                            self::DATE_REGEX,
                            static function ($m) use ($format) {
                                return wp_json_encode(self::format_date($m[1], $format), JSON_UNESCAPED_UNICODE);
                            },
                            $rows[$i]
                        );
                    }
                    $group['content'] = $rows;
                }
                unset($group);

                $response->set_data($data);
            }

            return $response;
        }

        // 2) Collection or single item.
        $map = [];

        if (! empty($data['data']) && is_array($data['data'])) {
            if (isset($data['data'][0])) {
                // List of submissions
                foreach ($data['data'] as &$item) {
                    self::collect($item, $map);
                }
                unset($item);
            } else {
                // Single submission object inside 'data'
                self::collect($data['data'], $map);
            }

            if (empty($data['meta']) || ! is_array($data['meta'])) {
                $data['meta'] = [];
            }
            $data['meta']['wp_dates_map'] = $map;
            $data['wp_dates_map'] = $map;
            $response->set_data($data);
        } elseif (isset($data['id']) || isset($data['created_at_gmt'])) {
            self::collect($data, $map);
            $data['wp_dates_map'] = $map;
            $response->set_data($data);
        }

        return $response;
    }

    /* --------------------------------------------------------------- admin/JS */

    private static function is_submissions_screen()
    {
        return isset($_GET['page']) && self::PAGE_SLUG === $_GET['page'];
    }

    public static function get_inline_script()
    {
        if (null !== self::$script) {
            return self::$script;
        }

        $json = wp_json_encode(self::get_preload_dates_map(), JSON_UNESCAPED_UNICODE) ?: '{}';

        return self::$script = <<<JS
(function () {
	var map = window.persianSubmissionsDatesMap = Object.assign(window.persianSubmissionsDatesMap || {}, {$json});
	var TIME = /[HhmsaA]/, DATE = /[YyMDdL]/;

	function isTimeOnly(fmt) {
		if (!fmt) return false;
		if (fmt === 'LT' || fmt === 'LTS') return true;
		return TIME.test(fmt) && !DATE.test(fmt);
	}

	function absorb(data) {
		if (!data || typeof data !== 'object') return;
		if (data.meta && data.meta.wp_dates_map) Object.assign(map, data.meta.wp_dates_map);
		if (data.wp_dates_map) Object.assign(map, data.wp_dates_map);
		if (data.data && data.data.wp_dates_map) Object.assign(map, data.data.wp_dates_map);
	}

	function pick(entry, fmt, fallback) {
		if (!entry) return fallback();
		return (isTimeOnly(fmt) ? entry.time : entry.date) || fallback();
	}

	// 1) wp.apiFetch
	if (window.wp && window.wp.apiFetch && !window.wp.apiFetch._persianWrapped) {
		window.wp.apiFetch.use(function (options, next) {
			return next(options).then(function (res) { try { absorb(res); } catch (e) {} return res; });
		});
		window.wp.apiFetch._persianWrapped = true;
	}

	// 2) fetch fallback
	if (window.fetch && !window.fetch._persianWrapped) {
		var orig = window.fetch;
		window.fetch = function () {
			return orig.apply(this, arguments).then(function (res) {
				try { res.clone().json().then(absorb).catch(function () {}); } catch (e) {}
				return res;
			});
		};
		window.fetch._persianWrapped = true;
	}

	// 3) moment().format()
	if (window.moment && window.moment.fn && !window.moment.fn._persianWrapped) {
		var momentFormat = window.moment.fn.format;
		window.moment.fn.format = function (fmt) {
			var self = this, args = arguments;
			var entry = map[momentFormat.call(this, 'YYYY-MM-DD HH:mm:ss')] || map[momentFormat.call(this, 'YYYY-MM-DD')];
			return pick(entry, fmt, function () { return momentFormat.apply(self, args); });
		};
		window.moment.fn._persianWrapped = true;
	}

	// 4) wp.date.format()
	function wrapWpDate() {
		var d = window.wp && window.wp.date;
		if (!d || typeof d.format !== 'function' || d._persianWrapped) return;

		var origFormat = d.format;
		d.format = function (fmt, date) {
			if (!date) return '';
			var entry = (typeof date === 'string' ? map[date] : null);
			if (!entry && window.moment) entry = map[window.moment(date).format('YYYY-MM-DD HH:mm:ss')];

			return pick(entry, fmt, function () {
				try { return origFormat(fmt, date); } catch (e) { return date; }
			});
		};
		d._persianWrapped = true;
	}

	wrapWpDate();
	document.addEventListener('DOMContentLoaded', wrapWpDate);
	window.addEventListener('load', wrapWpDate);
})();
JS;
    }

    public static function enqueue_submissions_admin_assets()
    {
        if (! self::is_submissions_screen()) {
            return;
        }

        $script = self::get_inline_script();

        if (wp_script_is('form-submission-admin', 'registered')) {
            wp_add_inline_script('form-submission-admin', $script, 'before');
            self::$printed = true;
        } elseif (wp_script_is('wp-date', 'registered')) {
            wp_add_inline_script('wp-date', $script, 'after');
            self::$printed = true;
        }
    }

    public static function render_submissions_footer_script()
    {
        if (self::$printed || ! self::is_submissions_screen()) {
            return;
        }

        printf('<script id="persian-elementor-submissions-script">%s</script>', self::get_inline_script());
        self::$printed = true;
    }
}

Persian_Elementor_Submissions::init();
