<?php
/**
 * Core Backup Orchestrator for SafeVault Cloud Backup.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_Backup {

    private SafeVault_API $api;
    private array $log = [];
    private ?string $last_remote_id = null;

    public function __construct() {
        $this->api = new SafeVault_API();
    }

    public function log(string $msg): void {
        $formatted   = '[' . current_time('mysql') . '] ' . $msg;
        $this->log[] = $formatted;
        SafeVault_Logger::info($msg);
    }

    public function get_log(): array {
        return $this->log;
    }

    public function get_last_remote_id(): ?string {
        return $this->last_remote_id;
    }

    /**
     * Run backup routine.
     *
     * @param string $type  'manual', 'scheduled', 'event', 'pre_update'
     * @param array  $extra Extra flags and metadata tags.
     */
    public function run(string $type = 'manual', array $extra = []): bool {
        if (!class_exists('ZipArchive')) {
            $msg = __('ERROR: PHP ZipArchive extension is required.', 'safevault-cloud-backup-for-drime');
            $this->log($msg);
            if ($type === 'scheduled') {
                update_option('safevault_last_cron_status', 'error');
                update_option('safevault_last_cron_error', $msg);
                update_option('safevault_last_cron_time', current_time('mysql'));
            }
            return false;
        }

        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('admin');
        }
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Archive compression and cloud upload require extended execution time when supported by host.
        @set_time_limit(0);

        $lock_key = 'safevault_backup_running';
        $running  = get_transient($lock_key);
        if ($running) {
            $msg = sprintf(
                /* translators: %s: start timestamp of active backup */
                __('Another backup is already in progress (started %s). Skipping cycle to protect server resources.', 'safevault-cloud-backup-for-drime'),
                $running
            );
            $this->log($msg);
            SafeVault_Logger::warn($msg);
            if ($type === 'scheduled') {
                update_option('safevault_last_cron_status', 'skipped');
                update_option('safevault_last_cron_error', $msg);
            }
            return false;
        }

        set_transient($lock_key, current_time('mysql'), 30 * MINUTE_IN_SECONDS);

        $cleanup_tmp = '';
        register_shutdown_function(static function () use ($lock_key, $type, &$cleanup_tmp): void {
            delete_transient($lock_key);
            if ($cleanup_tmp !== '' && is_dir($cleanup_tmp)) {
                SafeVault_Activator::delete_dir($cleanup_tmp);
            }
            $error = error_get_last();
            if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $err_msg = 'PHP Fatal Error: ' . $error['message'] . ' in ' . basename($error['file']) . ':' . $error['line'];
                SafeVault_Logger::error($err_msg, $error);
                if ($type === 'scheduled') {
                    update_option('safevault_last_cron_status', 'error');
                    update_option('safevault_last_cron_error', $err_msg);
                    update_option('safevault_last_cron_time', current_time('mysql'));
                }
            }
        });

        /* translators: %s: backup execution type */
        $this->log(sprintf(__('Starting %s backup...', 'safevault-cloud-backup-for-drime'), strtoupper($type)));
        do_action('safevault_backup_start', $type, $extra);

        $include_db    = isset($extra['include_db']) ? (bool) $extra['include_db'] : (bool) get_option('safevault_include_db', 1);
        $include_files = isset($extra['include_files']) ? (bool) $extra['include_files'] : (bool) get_option('safevault_include_files', 1);
        $encrypt       = (bool) get_option('safevault_encrypt', 0);

        $abs_root    = trailingslashit(wp_normalize_path(ABSPATH));
        $content_dir = SafeVault_Activator::get_content_dir();
        $upload_info = wp_upload_dir(null, false);
        $uploads_dir = !empty($upload_info['basedir']) ? trailingslashit(wp_normalize_path((string) $upload_info['basedir'])) : '';

        $user_exclude_files = (string) get_option('safevault_exclude_files', "wp-content/cache\nwp-content/upgrade");
        $raw_excludes       = array_filter(array_map('trim', explode("\n", $user_exclude_files)));
        $exclude_files      = [];
        foreach ($raw_excludes as $entry) {
            $norm = ltrim(wp_normalize_path((string) $entry), '/\\');
            if (str_starts_with($norm, 'wp-content/')) {
                $exclude_files[] = $content_dir . substr($norm, 11);
            }
            $exclude_files[] = $abs_root . $norm;
        }
        $exclude_files = array_unique(array_merge($exclude_files, [
            $content_dir . 'cache',
            $content_dir . 'upgrade',
            rtrim(SafeVault_Activator::get_storage_dir(), '/'),
            $content_dir . 'safevault-storage',
            $content_dir . 'drime-backups',
            $content_dir . 'drime-pro-storage',
        ]));
        $exclude_files = (array) apply_filters('safevault_backup_exclude_files', $exclude_files, $type);

        $user_exclude_tables = (string) get_option('safevault_exclude_tables', '');
        $exclude_tables      = array_filter(array_map('trim', explode("\n", $user_exclude_tables)));
        $exclude_tables      = (array) apply_filters('safevault_backup_exclude_tables', $exclude_tables, $type);

        $tmp = SafeVault_Activator::create_temp_dir('safevault-');
        if ($tmp === false) {
            $msg = __('ERROR: Unable to create protected temporary directory.', 'safevault-cloud-backup-for-drime');
            $this->log($msg);
            delete_transient($lock_key);
            if ($type === 'scheduled') {
                update_option('safevault_last_cron_status', 'error');
                update_option('safevault_last_cron_error', $msg);
                update_option('safevault_last_cron_time', current_time('mysql'));
            }
            return false;
        }
        $cleanup_tmp = $tmp;

        $ts        = current_time('Ymd-His');
        $site_slug = sanitize_title(get_bloginfo('name')) ?: 'wordpress';
        $zip_name  = "{$site_slug}-backup-{$ts}.zip";
        $zip_path  = trailingslashit($tmp) . $zip_name;

        $zip = new ZipArchive();
        if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $msg = __('ERROR: Could not create ZIP archive.', 'safevault-cloud-backup-for-drime');
            $this->log($msg);
            $this->cleanup($tmp);
            delete_transient($lock_key);
            if ($type === 'scheduled') {
                update_option('safevault_last_cron_status', 'error');
                update_option('safevault_last_cron_error', $msg);
                update_option('safevault_last_cron_time', current_time('mysql'));
            }
            return false;
        }

        // 1. Database dump
        if ($include_db) {
            $this->log(__('Dumping database tables...', 'safevault-cloud-backup-for-drime'));
            $sql_path = trailingslashit($tmp) . 'database.sql';
            if (SafeVault_DB::dump($sql_path, $exclude_tables)) {
                $zip->addFile($sql_path, 'database.sql');
                /* translators: %s: formatted SQL file size */
                $this->log(sprintf(__('Database included (%s)', 'safevault-cloud-backup-for-drime'), size_format((int) filesize($sql_path))));
            } else {
                $this->log(__('WARNING: Database dump failed.', 'safevault-cloud-backup-for-drime'));
            }
        }

        // 2. Site files
        if ($include_files) {
            $this->log(__('Adding files to archive...', 'safevault-cloud-backup-for-drime'));
            $file_count = $this->add_files($zip, $exclude_files, $tmp);
            /* translators: %d: number of files archived */
            $this->log(sprintf(__('Added %d files to archive.', 'safevault-cloud-backup-for-drime'), $file_count));
        }

        // 3. Manifest
        global $wpdb;
        $manifest = (array) apply_filters('safevault_manifest', [
            'site_url'       => site_url(),
            'home_url'       => home_url(),
            'wp_version'     => get_bloginfo('version'),
            'plugin_version' => SAFEVAULT_VERSION,
            'created_at'     => current_time('mysql'),
            'db_prefix'      => $wpdb->prefix,
            'php_version'    => PHP_VERSION,
            'encrypted'      => $encrypt,
            'type'           => $type,
            'tag'            => sanitize_text_field($extra['tag'] ?? ''),
        ]);

        $zip->addFromString('manifest.json', wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->log(__('Finalizing ZIP archive on disk...', 'safevault-cloud-backup-for-drime'));
        if (!$zip->close() || !file_exists($zip_path)) {
            $msg = __('ERROR: Failed to finalize ZIP archive.', 'safevault-cloud-backup-for-drime');
            $this->log($msg);
            $this->cleanup($tmp);
            delete_transient($lock_key);
            if ($type === 'scheduled') {
                update_option('safevault_last_cron_status', 'error');
                update_option('safevault_last_cron_error', $msg);
                update_option('safevault_last_cron_time', current_time('mysql'));
            }
            return false;
        }

        $archive_size = (int) filesize($zip_path);
        /* translators: %s: formatted ZIP size */
        $this->log(sprintf(__('Archive created successfully (%s)', 'safevault-cloud-backup-for-drime'), size_format($archive_size)));

        // 4. Optional AES-256-GCM encryption
        $upload_path = $zip_path;
        if ($encrypt) {
            $password = defined('SAFEVAULT_ENCRYPTION_KEY')
                ? (string) SAFEVAULT_ENCRYPTION_KEY
                : (string) get_option('safevault_encryption_password', '');

            if (!empty($password)) {
                $this->log(__('Encrypting archive with AES-256-GCM...', 'safevault-cloud-backup-for-drime'));
                $salt_hex = (string) get_option('safevault_encryption_salt', '');
                if (!$salt_hex) {
                    $salt_hex = SafeVault_Crypto::generate_salt_hex();
                    update_option('safevault_encryption_salt', $salt_hex);
                }
                $salt_bin       = hex2bin($salt_hex);
                $key            = SafeVault_Crypto::derive_key($password, $salt_bin);
                $encrypted_path = $zip_path . '.enc';
                $res            = SafeVault_Crypto::encrypt_file($zip_path, $encrypted_path, $key, $salt_bin);

                if (is_wp_error($res)) {
                    /* translators: %s: encryption error message */
                    $msg = sprintf(__('ERROR encrypting archive: %s', 'safevault-cloud-backup-for-drime'), $res->get_error_message());
                    $this->log($msg);
                    $this->cleanup($tmp);
                    delete_transient($lock_key);
                    if ($type === 'scheduled') {
                        update_option('safevault_last_cron_status', 'error');
                        update_option('safevault_last_cron_error', $msg);
                        update_option('safevault_last_cron_time', current_time('mysql'));
                    }
                    return false;
                }

                wp_delete_file($zip_path);
                $upload_path = $encrypted_path;
                $zip_name   .= '.enc';
                $this->log(__('Archive encrypted successfully.', 'safevault-cloud-backup-for-drime'));
            }
        }

        // 5. Upload to Drime.cloud
        $this->log(__('Uploading backup to Drime.cloud...', 'safevault-cloud-backup-for-drime'));
        $folder_name = trim((string) get_option('safevault_folder_name', ''));
        $folder_id   = null;

        if ($folder_name !== '') {
            $resolved_id = $this->api->get_or_create_folder($folder_name);
            if (!is_wp_error($resolved_id) && $resolved_id > 0) {
                $folder_id = (int) $resolved_id;
                update_option('safevault_folder_id', (string) $folder_id);
            } else {
                $cached    = (int) get_option('safevault_folder_id', 0);
                $folder_id = $cached > 0 ? $cached : null;
            }
        }

        $result = $this->api->upload_file($upload_path, $zip_name, $folder_id);

        if (is_wp_error($result)) {
            /* translators: %s: upload error message */
            $this->log(sprintf(__('ERROR during upload: %s', 'safevault-cloud-backup-for-drime'), $result->get_error_message()));
            $this->cleanup($tmp);
            delete_transient($lock_key);
            do_action('safevault_backup_failed', $result->get_error_message(), $type);
            if ($type === 'scheduled') {
                update_option('safevault_last_cron_status', 'error');
                update_option('safevault_last_cron_error', $result->get_error_message());
                update_option('safevault_last_cron_time', current_time('mysql'));
            }
            return false;
        }

        $this->last_remote_id = (string) ($result['id'] ?? ($result['file_id'] ?? ($result['fileEntry']['id'] ?? '')));
        $this->log(__('Upload completed successfully.', 'safevault-cloud-backup-for-drime'));

        // 6. Save record & apply retention
        $this->save_record($zip_name, $this->last_remote_id, $archive_size, $manifest);
        $this->apply_retention();

        // 7. Cleanup
        $this->cleanup($tmp);
        delete_transient($lock_key);

        update_option('safevault_last_run', current_time('mysql'));
        if ($type === 'scheduled') {
            update_option('safevault_last_cron_time', current_time('mysql'));
            update_option('safevault_last_cron_status', 'success');
            update_option('safevault_last_cron_size', $archive_size);
            update_option('safevault_last_cron_file', $zip_name);
        }

        do_action('safevault_backup_complete', [
            'name'      => $zip_name,
            'size'      => $archive_size,
            'remote_id' => $this->last_remote_id,
            'type'      => $type,
            'manifest'  => $manifest,
        ]);

        $this->log(__('Backup finished successfully! All tasks completed.', 'safevault-cloud-backup-for-drime'));
        return true;
    }

    private function add_files(ZipArchive $zip, array $exclude, string $tmp_dir = ''): int {
        $abs_root    = trailingslashit(wp_normalize_path(ABSPATH));
        $content_dir = SafeVault_Activator::get_content_dir();
        $plugins_dir = trailingslashit(dirname(untrailingslashit(wp_normalize_path(plugin_dir_path(SAFEVAULT_FILE)))));
        $themes_dir  = function_exists('get_theme_root') ? trailingslashit(wp_normalize_path((string) get_theme_root())) : '';
        $upload_info = wp_upload_dir(null, false);
        $uploads_dir = !empty($upload_info['basedir']) ? trailingslashit(wp_normalize_path((string) $upload_info['basedir'])) : '';

        $exclude_abs = [];
        foreach ($exclude as $item) {
            $norm = wp_normalize_path((string) $item);
            $exclude_abs[] = (str_starts_with($norm, '/') || preg_match('#^[a-zA-Z]:/#', $norm))
                ? rtrim($norm, '/')
                : rtrim($abs_root . ltrim($norm, '/'), '/');
        }
        if ($tmp_dir !== '') {
            $exclude_abs[] = rtrim(wp_normalize_path($tmp_dir), '/');
        }

        // Map WordPress core, content, themes, plugins, and uploads separately via public APIs so relocated directories are always captured cleanly.
        $external_children = array_filter([$content_dir, $uploads_dir, $themes_dir, $plugins_dir]);
        $scan_roots = [
            ['path' => $abs_root, 'prefix' => '', 'skip' => $external_children],
            ['path' => $content_dir, 'prefix' => '_safevault_content/', 'skip' => array_filter([$uploads_dir, $themes_dir, $plugins_dir])],
        ];
        if ($themes_dir !== '' && is_dir($themes_dir)) {
            $scan_roots[] = ['path' => $themes_dir, 'prefix' => '_safevault_themes/', 'skip' => []];
        }
        if ($plugins_dir !== '' && is_dir($plugins_dir)) {
            $scan_roots[] = ['path' => $plugins_dir, 'prefix' => '_safevault_plugins/', 'skip' => []];
        }
        if ($uploads_dir !== '' && is_dir($uploads_dir)) {
            $scan_roots[] = ['path' => $uploads_dir, 'prefix' => '_safevault_uploads/', 'skip' => []];
        }

        $count = 0;
        foreach ($scan_roots as $root_spec) {
            $scan_path = $root_spec['path'];
            if (!is_dir($scan_path)) {
                continue;
            }

            $filter = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($scan_path, RecursiveDirectoryIterator::SKIP_DOTS),
                static function (SplFileInfo $current) use ($root_spec, $exclude_abs): bool {
                    $p = wp_normalize_path($current->getPathname());
                    foreach ($root_spec['skip'] as $child_root) {
                        if ($p === rtrim($child_root, '/') || str_starts_with($p, $child_root)) {
                            return false;
                        }
                    }
                    foreach ($exclude_abs as $ep) {
                        if ($ep !== '' && ($p === $ep || str_starts_with($p, trailingslashit($ep)))) {
                            return false;
                        }
                    }
                    if (str_contains($p, '/safevault-') || str_contains($p, '/drime-pro-')) {
                        return false;
                    }
                    return true;
                }
            );
            $it = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::SELF_FIRST);

            foreach ($it as $file) {
                $path = wp_normalize_path($file->getPathname());

                $ext        = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $in_content = str_starts_with($path, $content_dir) || ($uploads_dir !== '' && str_starts_with($path, $uploads_dir));
                if (in_array($ext, ['zip', 'enc', 'tar', 'gz', 'bz2', 'sql', 'log'], true) && $in_content) {
                    continue;
                }

                $sub_rel = ltrim(str_replace($scan_path, '', $path), '/');
                if ($sub_rel === '') {
                    continue;
                }
                $rel = $root_spec['prefix'] . $sub_rel;

                if ($file->isDir()) {
                    $zip->addEmptyDir($rel);
                } elseif ($file->isFile()) {
                    $file_size = (int) $file->getSize();
                    if ($file_size > 120 * 1024 * 1024) {
                        SafeVault_Logger::warn('Skipping oversized file (>120 MB)', ['file' => $rel, 'size' => size_format($file_size)]);
                        continue;
                    }
                    if ($zip->addFile($path, $rel)) {
                        $count++;
                    }
                }
            }
        }

        return $count;
    }

    private function save_record(string $name, string $remote_id, int $size, array $manifest): void {
        $type = $manifest['type'] ?? 'manual';
        $tag  = !empty($manifest['tag']) ? $manifest['tag'] : match ($type) {
            'scheduled'  => __('Automated (Cron)', 'safevault-cloud-backup-for-drime'),
            'manual'     => __('Manual', 'safevault-cloud-backup-for-drime'),
            'event'      => __('Order Event (CDC)', 'safevault-cloud-backup-for-drime'),
            'pre_update' => __('Update Guard', 'safevault-cloud-backup-for-drime'),
            default      => __('Standard', 'safevault-cloud-backup-for-drime'),
        };

        $history = get_option('safevault_history', []);
        if (!is_array($history)) {
            $history = [];
        }
        array_unshift($history, [
            'name'      => $name,
            'time'      => current_time('mysql'),
            'size'      => $size,
            'remote_id' => $remote_id,
            'tag'       => $tag,
            'type'      => $type,
            'encrypted' => !empty($manifest['encrypted']),
            'status'    => 'present',
        ]);
        update_option('safevault_history', array_slice($history, 0, 200));
    }

    private function apply_retention(): void {
        $max_allowed = (int) apply_filters('safevault_max_retention', 10);
        $retention   = max(1, min($max_allowed, (int) get_option('safevault_retention', 5)));
        $history     = get_option('safevault_history', []);
        if (!is_array($history) || count($history) <= $retention) {
            return;
        }

        $keep   = array_slice($history, 0, $retention);
        $delete = array_slice($history, $retention);

        foreach ($delete as $old) {
            if (!empty($old['remote_id'])) {
                $this->api->delete_file((string) $old['remote_id']);
            }
        }
        update_option('safevault_history', $keep);
    }

    private function cleanup(string $dir): void {
        SafeVault_Activator::delete_dir($dir);
    }
}
