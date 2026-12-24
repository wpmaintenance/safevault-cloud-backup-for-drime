<?php
/**
 * Plugin activation and deactivation handler for SafeVault Cloud Backup.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_Activator {

    public static function activate(): void {
        if (version_compare(PHP_VERSION, '8.0', '<')) {
            deactivate_plugins(SAFEVAULT_BASENAME);
            wp_die(
                esc_html__('SafeVault Cloud Backup requires PHP 8.0 or higher.', 'safevault-cloud-backup-for-drime'),
                esc_html__('PHP Version Incompatible', 'safevault-cloud-backup-for-drime'),
                ['back_link' => true]
            );
        }

        self::protect_dir(self::get_storage_dir());

        if (class_exists('SafeVault_Admin')) {
            SafeVault_Admin::reschedule_cron();
        }
    }

    /**
     * Resolve plugin private storage directory inside WordPress uploads.
     */
    public static function get_storage_dir(): string {
        $upload_info = wp_upload_dir(null, false);
        if (!empty($upload_info['basedir'])) {
            return trailingslashit(wp_normalize_path((string) $upload_info['basedir'])) . 'safevault-cloud-backup-for-drime/';
        }
        return trailingslashit(wp_normalize_path(get_temp_dir())) . 'safevault-cloud-backup-for-drime/';
    }

    /**
     * Resolve content base directory via public WordPress APIs without using internal constants.
     */
    public static function get_content_dir(): string {
        if (function_exists('get_theme_root')) {
            $theme_root = wp_normalize_path((string) get_theme_root());
            if ($theme_root !== '') {
                return trailingslashit(dirname(untrailingslashit($theme_root)));
            }
        }
        $plugins_parent = dirname(untrailingslashit(wp_normalize_path(plugin_dir_path(SAFEVAULT_FILE))));
        return trailingslashit(dirname($plugins_parent));
    }

    /**
     * Create a directory if needed and write web-server deny rules (.htaccess, web.config, index.php) via WP_Filesystem.
     */
    public static function protect_dir(string $dir): bool {
        if ($dir === '') {
            return false;
        }

        $dir = trailingslashit(wp_normalize_path($dir));
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            self::log_fs_error('Failed to create protected directory: ' . $dir);
            return false;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (!WP_Filesystem()) {
            self::log_fs_error('WP_Filesystem initialization failed for directory: ' . $dir);
            return false;
        }

        global $wp_filesystem;
        if (!($wp_filesystem instanceof WP_Filesystem_Base)) {
            self::log_fs_error('WP_Filesystem unavailable for directory: ' . $dir);
            return false;
        }

        $rules = [
            '.htaccess'  => "# Deny direct access on Apache 2.4 and 2.2\n"
                          . "<IfModule mod_authz_core.c>\n"
                          . "    Require all denied\n"
                          . "</IfModule>\n"
                          . "<IfModule !mod_authz_core.c>\n"
                          . "    Deny from all\n"
                          . "</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                          . "<configuration>\n"
                          . "  <system.webServer>\n"
                          . "    <authorization>\n"
                          . "      <deny users=\"*\" />\n"
                          . "    </authorization>\n"
                          . "  </system.webServer>\n"
                          . "</configuration>\n",
            'index.php'  => "<?php\n// Silence is golden.\n",
        ];

        $chmod = defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644;
        $ok    = true;
        foreach ($rules as $filename => $content) {
            $path = $dir . $filename;
            if (!$wp_filesystem->exists($path) && !$wp_filesystem->put_contents($path, $content, $chmod)) {
                self::log_fs_error('Failed writing protection file: ' . $path);
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * Create an unguessable temporary working directory protected by deny rules and restrictive permissions.
     */
    public static function create_temp_dir(string $prefix = 'safevault-'): string|false {
        $token = bin2hex(random_bytes(16));
        $candidates = [
            trailingslashit(wp_normalize_path(get_temp_dir())) . $prefix . $token,
            trailingslashit(self::get_storage_dir()) . 'tmp-' . $token . '/' . $prefix . substr($token, 0, 12),
        ];

        foreach ($candidates as $candidate) {
            if (wp_mkdir_p($candidate) && self::protect_dir($candidate)) {
                global $wp_filesystem;
                if ($wp_filesystem instanceof WP_Filesystem_Base) {
                    $wp_filesystem->chmod($candidate, 0700);
                }
                return $candidate;
            }
        }

        return false;
    }

    private static function log_fs_error(string $message): void {
        if (defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Explicit filesystem protection error reporting without recursion into logger.
            error_log('[SafeVault] ' . $message);
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook('safevault_cron');
        do_action('safevault_deactivated');
    }

    /**
     * Recursively delete a temporary directory via WP_Filesystem.
     */
    public static function delete_dir(string $dir): void {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (WP_Filesystem()) {
            global $wp_filesystem;
            if ($wp_filesystem instanceof WP_Filesystem_Base && $wp_filesystem->exists($dir)) {
                $wp_filesystem->delete($dir, true);
            }
        }
    }
}
