<?php
/**
 * Plugin Name:       SafeVault Cloud Backup for Drime
 * Plugin URI:        https://github.com/wpmaintenance/safevault-cloud-backup-for-drime
 * Description:       Reliable, zero-knowledge WordPress backups to Drime.cloud. Includes automated clock-aligned scheduling, streaming uploads, AES-256-GCM encryption, 1-click restore, and sandbox integrity testing.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            WpMaintenance
 * Author URI:        https://wpmaintenance.top
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       safevault-cloud-backup-for-drime
 * Domain Path:       /languages
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SAFEVAULT_VERSION', '1.0.0');
define('SAFEVAULT_FILE', __FILE__);
define('SAFEVAULT_DIR', plugin_dir_path(__FILE__));
define('SAFEVAULT_URL', plugin_dir_url(__FILE__));
define('SAFEVAULT_STORAGE', WP_CONTENT_DIR . '/safevault-storage/');
define('SAFEVAULT_BASENAME', plugin_basename(__FILE__));

/**
 * Autoloader for SafeVault_* core classes.
 */
spl_autoload_register(static function (string $class): void {
    if (strpos($class, 'SafeVault_') !== 0 || strpos($class, 'SafeVault_Pro_') === 0) {
        return;
    }

    $suffix = substr($class, 10); // Strip 'SafeVault_'
    $slug   = strtolower(str_replace('_', '-', $suffix));
    $file   = SAFEVAULT_DIR . 'includes/class-safevault-' . $slug . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, ['SafeVault_Activator', 'activate']);
register_deactivation_hook(__FILE__, ['SafeVault_Activator', 'deactivate']);

/**
 * Allow user-selected interface language override in plugin settings.
 */
add_filter('plugin_locale', static function (string $locale, string $domain): string {
    if ($domain === 'safevault-cloud-backup-for-drime') {
        $forced  = get_option('safevault_ui_language', 'auto');
        $allowed = ['en_US', 'it_IT', 'es_ES', 'fr_FR', 'de_DE'];
        if (in_array($forced, $allowed, true)) {
            return $forced;
        }
    }
    return $locale;
}, 10, 2);

/**
 * Bootstrap core modules.
 */
add_action('plugins_loaded', static function (): void {
    new SafeVault_Admin();
    do_action('safevault_loaded');
});

/**
 * Main cron scheduled backup runner.
 */
add_action('safevault_cron', static function (): void {
    if (function_exists('wp_raise_memory_limit')) {
        wp_raise_memory_limit('admin');
    }

    SafeVault_Logger::info('safevault_cron action triggered');
    try {
        $backup = new SafeVault_Backup();
        $ok     = $backup->run('scheduled');
        SafeVault_Logger::info('safevault_cron run completed', ['success' => $ok]);
    } catch (\Throwable $e) {
        SafeVault_Logger::error('safevault_cron uncaught exception: ' . $e->getMessage(), [
            'file' => basename($e->getFile()),
            'line' => $e->getLine(),
        ]);
        update_option('safevault_last_cron_status', 'error');
        update_option('safevault_last_cron_error', $e->getMessage());
        update_option('safevault_last_cron_time', current_time('mysql'));
    }
});

/**
 * Register core cron intervals (extensible via safevault_cron_schedules).
 */
add_filter('cron_schedules', static function (array $schedules): array {
    $schedules['safevault_daily']  = [
        'interval' => DAY_IN_SECONDS,
        'display'  => __('Daily (SafeVault)', 'safevault-cloud-backup-for-drime'),
    ];
    $schedules['safevault_weekly'] = [
        'interval' => WEEK_IN_SECONDS,
        'display'  => __('Weekly (SafeVault)', 'safevault-cloud-backup-for-drime'),
    ];

    return apply_filters('safevault_cron_schedules', $schedules);
});
