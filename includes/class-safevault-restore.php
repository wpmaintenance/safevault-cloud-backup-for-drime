<?php
/**
 * Safe Restore Orchestrator for SafeVault Cloud Backup.
 *
 * Includes strict Zip-Slip path traversal protection and extensibility hooks
 * for optional WooCommerce Zero-Loss Order Recovery.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_Restore {

    private SafeVault_API $api;
    private array $log = [];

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

    public function restore(string $source_id, array $options = []): bool {
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('admin');
        }
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Site restoration requires extended execution time when supported by host.
        @set_time_limit(0);

        $this->log(__('Starting site restore procedure...', 'safevault-cloud-backup-for-drime'));
        do_action('safevault_restore_start', $source_id, $options);

        $tmp = SafeVault_Activator::create_temp_dir('safevault-restore-');
        if ($tmp === false) {
            $this->log(__('ERROR: Unable to create protected temporary directory.', 'safevault-cloud-backup-for-drime'));
            return false;
        }

        $filename         = (string) ($options['filename'] ?? '');
        $is_encrypted_opt = !empty($options['encrypted']) || str_ends_with(strtolower($filename), '.enc');
        $archive_ext      = $is_encrypted_opt ? '.enc' : '.zip';
        $archive_path     = $tmp . '/archive' . $archive_ext;
        $is_local         = !empty($options['is_local']);

        if ($is_local) {
            if (!file_exists($source_id)) {
                $this->log(__('ERROR: Uploaded backup file not found.', 'safevault-cloud-backup-for-drime'));
                $this->cleanup($tmp);
                return false;
            }
            $archive_path = $source_id;
        } else {
            $this->log(__('Downloading archive from Drime.cloud...', 'safevault-cloud-backup-for-drime'));
            $dl = $this->api->download_file($source_id, $archive_path, $filename);
            if (is_wp_error($dl)) {
                /* translators: %s: download error message */
                $this->log(sprintf(__('ERROR downloading backup: %s', 'safevault-cloud-backup-for-drime'), $dl->get_error_message()));
                $this->cleanup($tmp);
                return false;
            }
            $downloaded_size = file_exists($archive_path) ? (int) filesize($archive_path) : 0;
            if ($downloaded_size <= 0) {
                $this->log(__('ERROR: Downloaded archive is empty (0 bytes).', 'safevault-cloud-backup-for-drime'));
                $this->cleanup($tmp);
                return false;
            }
            /* translators: %s: formatted archive size */
            $this->log(sprintf(__('Archive downloaded successfully (%s).', 'safevault-cloud-backup-for-drime'), size_format($downloaded_size)));
        }

        $working_zip  = $archive_path;
        $header       = file_exists($archive_path) ? (string) @file_get_contents($archive_path, false, null, 0, 4) : '';
        $is_encrypted = $is_encrypted_opt
            || str_ends_with(strtolower($archive_path), '.enc')
            || $header === SafeVault_Crypto::MAGIC
            || $header === SafeVault_Crypto::LEGACY_MAGIC;

        if ($is_encrypted) {
            $this->log(__('Decrypting archive...', 'safevault-cloud-backup-for-drime'));
            $password = !empty($options['password'])
                ? (string) $options['password']
                : (defined('SAFEVAULT_ENCRYPTION_KEY') ? (string) SAFEVAULT_ENCRYPTION_KEY : (string) get_option('safevault_encryption_password', ''));

            if ($password === '') {
                $this->log(__('ERROR: Decryption password required but not provided.', 'safevault-cloud-backup-for-drime'));
                $this->cleanup($tmp);
                return false;
            }

            $decrypted = $tmp . '/archive_decrypted.zip';
            $res       = SafeVault_Crypto::decrypt_file($archive_path, $decrypted, $password);
            if (is_wp_error($res)) {
                /* translators: %s: decryption error message */
                $this->log(sprintf(__('ERROR decrypting archive: %s', 'safevault-cloud-backup-for-drime'), $res->get_error_message()));
                $this->cleanup($tmp);
                return false;
            }
            $working_zip = $decrypted;
            $this->log(__('Archive decrypted successfully.', 'safevault-cloud-backup-for-drime'));
        }

        $manifest         = $this->read_manifest($working_zip);
        $maintenance_file = ABSPATH . '.maintenance';
        $this->enable_maintenance($maintenance_file);

        // Hook for optional Zero-Loss Staging before database restore overwrites tables
        $zero_loss_context = apply_filters('safevault_before_restore_extract', [
            'staged_file' => '',
            'manifest'    => $manifest,
            'tmp_dir'     => $tmp,
            'logs'        => [],
        ], $options);

        if (!empty($zero_loss_context['logs']) && is_array($zero_loss_context['logs'])) {
            foreach ($zero_loss_context['logs'] as $ext_log) {
                $this->log((string) $ext_log);
            }
        }

        $this->log(__('Extracting archive safely...', 'safevault-cloud-backup-for-drime'));
        $extract_dir = $tmp . '/extracted';
        wp_mkdir_p($extract_dir);

        $zip      = new ZipArchive();
        $open_res = $zip->open($working_zip);
        if ($open_res !== true) {
            /* translators: %d: ZipArchive error code */
            $this->log(sprintf(__('ERROR opening ZIP archive (code %d).', 'safevault-cloud-backup-for-drime'), (int) $open_res));
            $this->disable_maintenance($maintenance_file);
            $this->cleanup($tmp);
            return false;
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string) $zip->getNameIndex($i);

            if (!$this->is_safe_zip_entry($entry)) {
                /* translators: %s: suspicious ZIP entry path */
                $this->log(sprintf(__('Blocked unsafe ZIP entry (path traversal): %s', 'safevault-cloud-backup-for-drime'), $entry));
                continue;
            }

            $target = wp_normalize_path($extract_dir . '/' . ltrim($entry, '/\\'));
            if (str_ends_with($entry, '/')) {
                wp_mkdir_p($target);
            } else {
                wp_mkdir_p(dirname($target));
                $zip->extractTo($extract_dir, $entry);
            }
        }
        $zip->close();

        $sql_file = $extract_dir . '/database.sql';
        if (file_exists($sql_file)) {
            $this->log(__('Restoring database tables...', 'safevault-cloud-backup-for-drime'));
            if (!SafeVault_DB::restore($sql_file)) {
                $this->log(__('ERROR restoring database.', 'safevault-cloud-backup-for-drime'));
                $this->disable_maintenance($maintenance_file);
                $this->cleanup($tmp);
                return false;
            }
            $this->log(__('Database restored successfully.', 'safevault-cloud-backup-for-drime'));
        }

        // Hook for optional Zero-Loss Order Merge after DB tables are restored
        do_action('safevault_after_db_restore', $zero_loss_context, $manifest, $this);

        $this->log(__('Restoring WordPress core and content files...', 'safevault-cloud-backup-for-drime'));
        $this->restore_files($extract_dir);

        if (!empty($manifest['db_prefix'])) {
            $this->sync_wp_config_prefix((string) $manifest['db_prefix']);
        }

        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        $this->disable_maintenance($maintenance_file);
        $this->cleanup($tmp);

        $this->log(__('Restore completed successfully! Your website is live.', 'safevault-cloud-backup-for-drime'));
        do_action('safevault_restore_complete', $source_id, $manifest);

        return true;
    }

    /**
     * Strict Zip-Slip validation rejecting traversal segments, null bytes, or drive prefixes.
     */
    private function is_safe_zip_entry(string $entry): bool {
        if ($entry === '' || str_contains($entry, "\0")) {
            return false;
        }
        $normalized = str_replace('\\', '/', $entry);
        if (str_starts_with($normalized, '/') || preg_match('#^[a-zA-Z]:#', $normalized)) {
            return false;
        }
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }
        return true;
    }

    private function restore_files(string $extract_dir): void {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
        global $wp_filesystem;

        $abs_root    = trailingslashit(wp_normalize_path(ABSPATH));
        $content_dir = SafeVault_Activator::get_content_dir();
        $plugins_dir = trailingslashit(dirname(untrailingslashit(wp_normalize_path(plugin_dir_path(SAFEVAULT_FILE)))));
        $themes_dir  = function_exists('get_theme_root') ? trailingslashit(wp_normalize_path((string) get_theme_root())) : '';
        $upload_info = wp_upload_dir(null, false);
        $uploads_dir = !empty($upload_info['basedir']) ? trailingslashit(wp_normalize_path((string) $upload_info['basedir'])) : '';
        $exclude     = ['database.sql', 'manifest.json', 'wp-config.php'];

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($extract_dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($it as $file) {
            $rel = ltrim(str_replace(wp_normalize_path($extract_dir), '', wp_normalize_path($file->getPathname())), '/\\');
            if (in_array($rel, $exclude, true) || str_contains($rel, '..')) {
                continue;
            }

            if ($rel === '_safevault_uploads') {
                if ($uploads_dir !== '') {
                    wp_mkdir_p($uploads_dir);
                }
                continue;
            }
            if ($rel === '_safevault_themes') {
                if ($themes_dir !== '') {
                    wp_mkdir_p($themes_dir);
                }
                continue;
            }
            if ($rel === '_safevault_plugins') {
                wp_mkdir_p($plugins_dir);
                continue;
            }
            if ($rel === '_safevault_content') {
                wp_mkdir_p($content_dir);
                continue;
            }

            if (str_starts_with($rel, '_safevault_uploads/') && $uploads_dir !== '') {
                $target = $uploads_dir . substr($rel, 19);
            } elseif (str_starts_with($rel, '_safevault_themes/') && $themes_dir !== '') {
                $target = $themes_dir . substr($rel, 18);
            } elseif (str_starts_with($rel, '_safevault_plugins/')) {
                $target = $plugins_dir . substr($rel, 19);
            } elseif (str_starts_with($rel, '_safevault_content/')) {
                $target = $content_dir . substr($rel, 19);
            } elseif (str_starts_with($rel, 'wp-content/uploads/') && $uploads_dir !== '') {
                $target = $uploads_dir . substr($rel, 19);
            } elseif (str_starts_with($rel, 'wp-content/themes/') && $themes_dir !== '') {
                $target = $themes_dir . substr($rel, 18);
            } elseif (str_starts_with($rel, 'wp-content/plugins/')) {
                $target = $plugins_dir . substr($rel, 19);
            } elseif (str_starts_with($rel, 'wp-content/')) {
                $target = $content_dir . substr($rel, 11);
            } else {
                $target = $abs_root . $rel;
            }

            if ($file->isDir()) {
                wp_mkdir_p($target);
            } elseif ($file->isFile()) {
                wp_mkdir_p(dirname($target));
                if ($wp_filesystem instanceof WP_Filesystem_Base) {
                    // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- Full-site restore overwrites WordPress root files from verified archive.
                    $wp_filesystem->copy($file->getPathname(), $target, true);
                } else {
                    // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- Fallback full-site restore copy when WP_Filesystem is unavailable.
                    copy($file->getPathname(), $target);
                }
            }
        }
    }

    private function sync_wp_config_prefix(string $new_prefix): void {
        global $wpdb, $wp_filesystem;
        if ($new_prefix === '' || $new_prefix === $wpdb->prefix || !preg_match('/^[a-zA-Z0-9_]+$/', $new_prefix)) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (!WP_Filesystem() || !($wp_filesystem instanceof WP_Filesystem_Base)) {
            return;
        }

        $config_file = ABSPATH . 'wp-config.php';
        if (!$wp_filesystem->exists($config_file) && $wp_filesystem->exists(dirname(ABSPATH) . '/wp-config.php')) {
            $config_file = dirname(ABSPATH) . '/wp-config.php';
        }
        if (!$wp_filesystem->exists($config_file) || !$wp_filesystem->is_writable($config_file)) {
            return;
        }

        $content = $wp_filesystem->get_contents($config_file);
        if (is_string($content) && preg_match('/\$table_prefix\s*=\s*[\'"][^\'"]+[\'"];/', $content)) {
            $updated = preg_replace(
                '/\$table_prefix\s*=\s*[\'"][^\'"]+[\'"];/',
                "\$table_prefix = '" . addcslashes($new_prefix, "'\\") . "';",
                $content
            );
            if ($updated && $updated !== $content) {
                // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- Syncs $table_prefix in wp-config.php to match restored database.
                $wp_filesystem->put_contents($config_file, $updated);
                /* translators: %s: database table prefix */
                $this->log(sprintf(__('Synchronized table prefix in wp-config.php to "%s".', 'safevault-cloud-backup-for-drime'), $new_prefix));
            }
        }
    }

    private function read_manifest(string $zip_path): array {
        $zip = new ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return [];
        }
        $raw = $zip->getFromName('manifest.json');
        $zip->close();
        return $raw ? (json_decode($raw, true) ?: []) : [];
    }

    private function enable_maintenance(string $file): void {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (WP_Filesystem()) {
            global $wp_filesystem;
            if ($wp_filesystem instanceof WP_Filesystem_Base) {
                $wp_filesystem->put_contents($file, "<?php\n\$upgrading = " . time() . ";\n");
            }
        }
    }

    private function disable_maintenance(string $file): void {
        if (file_exists($file)) {
            wp_delete_file($file);
        }
    }

    private function cleanup(string $dir): void {
        SafeVault_Activator::delete_dir($dir);
    }
}
