<?php
/**
 * Uninstall cleanup for SafeVault Cloud Backup for Drime.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$safevault_options = [
    'safevault_token',
    'safevault_endpoint',
    'safevault_folder_id',
    'safevault_folder_name',
    'safevault_workspace_id',
    'safevault_include_db',
    'safevault_include_files',
    'safevault_exclude_files',
    'safevault_exclude_tables',
    'safevault_schedule',
    'safevault_backup_time',
    'safevault_multi_times',
    'safevault_retention',
    'safevault_encrypt',
    'safevault_encryption_password',
    'safevault_encryption_salt',
    'safevault_alert_email',
    'safevault_ui_language',
    'safevault_history',
    'safevault_history_last_verified',
    'safevault_last_run',
    'safevault_last_cron_time',
    'safevault_last_cron_status',
    'safevault_last_cron_size',
    'safevault_last_cron_file',
    'safevault_last_cron_error',
    'safevault_log_dir_token',
];

foreach ($safevault_options as $safevault_opt) {
    delete_option($safevault_opt);
}

delete_transient('safevault_backup_running');
wp_clear_scheduled_hook('safevault_cron');

$safevault_upload = wp_upload_dir(null, false);
$safevault_dir    = !empty($safevault_upload['basedir'])
    ? trailingslashit((string) $safevault_upload['basedir']) . 'safevault-cloud-backup-for-drime/'
    : '';
if ($safevault_dir !== '' && is_dir($safevault_dir)) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    if (WP_Filesystem()) {
        global $wp_filesystem;
        if ($wp_filesystem instanceof WP_Filesystem_Base && $wp_filesystem->is_dir($safevault_dir)) {
            $wp_filesystem->delete($safevault_dir, true);
        }
    }
}
