<?php

/**
 * Plugin Name: المنتور فارسی
 * Plugin URI: 
 * Description: بسته کامل فارسی‌ساز المنتور با 13 فونت ایرانی، ترجمه المنتور و المنتور پرو، آیکون‌های ایرانی، تقویم شمسی، ویجت‌های نقشه نشان و آپارات.
 * Version: 2.8.5
 * Author: المنتور فارسی
 * Author URI: 
 * Text Domain: persian-elementor
 * License: GPL2
 * Elementor tested up to: 4.2.0
 * Elementor Pro tested up to: 4.2.0
 */
if (!defined('ABSPATH')) {
    exit;
}

final class Persian_Elementor
{
    private static $instance = null;
    private $options = [];

    public static function get_instance()
    {
        if (is_null(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        add_action('plugins_loaded', [$this, 'init']);

        // Clear cleanup cron on plugin deactivation
        register_deactivation_hook(__FILE__, function () {
            wp_clear_scheduled_hook('persian_elementor_cleanup_transactions');
        });
    }

    public function init()
    {
        $this->define_constants();
        if (!did_action('elementor/loaded')) {
            return;
        }
        $this->load_textdomain();
        $this->include_files();
        $this->register_hooks();
    }

    private function define_constants()
    {
        define('PERSIAN_ELEMENTOR', plugin_dir_path(__FILE__));
        define('PERSIAN_ELEMENTOR_URL', plugin_dir_url(__FILE__));
        define('PERSIAN_ELEMENTOR_VERSION', '2.8.4');
    }

    public function load_textdomain()
    {
        load_plugin_textdomain('persian-elementor');
    }

    private function include_files()
    {
        $includes = [
            'plugin.php',
            'includes/translate.php',
            'includes/fonts.php',
            'includes/icon.php',
            'includes/options.php',
            'includes/submissions.php',
        ];

        // Load optional components based on settings
        $options = get_option('persian_elementor', []);

        $is_active = function ($key) use ($options) {
            if (!array_key_exists($key, $options)) {
                return true;
            }
            return !empty($options[$key]) && $options[$key] !== '0' && $options[$key] !== 0;
        };

        // Add datepicker and form fields if enabled
        if ($is_active('efa-datepicker')) {
            $includes[] = 'includes/datepicker.php';
            $includes[] = 'widget/form-fields/form-fields.php';
        }

        // Add Aparat video integration if enabled
        if ($is_active('efa-aparat-video')) {
            $includes[] = 'widget/aparat/aparat-video.php';
        }

        // Add Neshan map widget if enabled
        if ($is_active('efa-neshan-map')) {
            $includes[] = 'widget/neshan/neshan-map.php';
        }

        // Add typography control if enabled
        if ($is_active('efa-all-font')) {
            $includes[] = 'widget/class-group-control-typography.php';
        }

        // Add ZarinPal payment button if enabled
        if ($is_active('efa-zarinpal-button')) {
            $includes[] = 'widget/zarinpal/zarinpal-handler.php';
            $includes[] = 'widget/zarinpal/zarinpal-register.php';
        }

        foreach ($includes as $file) {
            $path = PERSIAN_ELEMENTOR . $file;
            if (file_exists($path)) {
                require_once $path;
            } else {
                error_log("File missing: " . esc_html($path));
            }
        }
    }

    public function register_hooks()
    {
        $this->options = get_option('persian_elementor', []);
    }
}

Persian_Elementor::get_instance();
