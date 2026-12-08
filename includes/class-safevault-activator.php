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

        if (!file_exists(SAFEVAULT_STORAGE)) {
            wp_mkdir_p(SAFEVAULT_STORAGE);
        }

        $htaccess = SAFEVAULT_STORAGE . '.htaccess';
        if (!file_exists($htaccess)) {
            $content = "# Deny direct access on Apache 2.4 and 2.2\n"
                     . "<IfModule mod_authz_core.c>\n"
                     . "    Require all denied\n"
                     . "</IfModule>\n"
                     . "<IfModule !mod_authz_core.c>\n"
                     . "    Deny from all\n"
                     . "</IfModule>\n";
            file_put_contents($htaccess, $content);
        }

        $web_config = SAFEVAULT_STORAGE . 'web.config';
        if (!file_exists($web_config)) {
            $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                 . "<configuration>\n"
                 . "  <system.webServer>\n"
                 . "    <authorization>\n"
                 . "      <deny users=\"*\" />\n"
                 . "    </authorization>\n"
                 . "  </system.webServer>\n"
                 . "</configuration>\n";
            file_put_contents($web_config, $xml);
        }

        $index = SAFEVAULT_STORAGE . 'index.php';
        if (!file_exists($index)) {
            file_put_contents($index, "<?php\n// Silence is golden.\n");
        }

        if (class_exists('SafeVault_Admin')) {
            SafeVault_Admin::reschedule_cron();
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
