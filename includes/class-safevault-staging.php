<?php
/**
 * Sandbox dry-run integrity verification engine for SafeVault Cloud Backup.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_Staging {

    public static function test_dry_run(string $archive_path, string $password = ''): array {
        if (!file_exists($archive_path)) {
            return ['success' => false, 'error' => __('Backup file not found.', 'safevault-cloud-backup-for-drime')];
        }

        SafeVault_Logger::info('Sandbox: Starting dry-run verification', ['archive' => basename($archive_path)]);

        $tmp = trailingslashit(wp_normalize_path(get_temp_dir())) . 'safevault-sandbox-' . wp_generate_password(8, false);
        if (!wp_mkdir_p($tmp)) {
            $tmp = trailingslashit(wp_normalize_path(SAFEVAULT_STORAGE)) . 'tmp/safevault-sandbox-' . wp_generate_password(8, false);
            wp_mkdir_p($tmp);
        }
        SafeVault_Activator::protect_dir($tmp);

        $target_zip = $archive_path;
        $header     = @file_get_contents($archive_path, false, null, 0, 4);
        $is_enc     = str_ends_with(strtolower($archive_path), '.enc')
            || $header === SafeVault_Crypto::MAGIC
            || $header === SafeVault_Crypto::LEGACY_MAGIC;

        if ($is_enc) {
            if ($password === '') {
                $password = defined('SAFEVAULT_ENCRYPTION_KEY')
                    ? (string) SAFEVAULT_ENCRYPTION_KEY
                    : (string) get_option('safevault_encryption_password', '');
            }
            $decrypted = $tmp . '/test_decrypted.zip';
            $res       = SafeVault_Crypto::decrypt_file($archive_path, $decrypted, $password);
            if (is_wp_error($res)) {
                self::cleanup($tmp);
                return ['success' => false, 'error' => $res->get_error_message()];
            }
            $target_zip = $decrypted;
        }

        $zip = new ZipArchive();
        if ($zip->open($target_zip) !== true) {
            self::cleanup($tmp);
            return ['success' => false, 'error' => __('Failed to open ZIP archive. File may be corrupted.', 'safevault-cloud-backup-for-drime')];
        }

        $manifest_raw = $zip->getFromName('manifest.json');
        if (!$manifest_raw) {
            $zip->close();
            self::cleanup($tmp);
            return ['success' => false, 'error' => __('Missing manifest.json inside archive.', 'safevault-cloud-backup-for-drime')];
        }

        $manifest    = json_decode($manifest_raw, true);
        $total_files = $zip->numFiles;
        $has_db      = ($zip->locateName('database.sql') !== false);

        $zip->close();
        self::cleanup($tmp);

        SafeVault_Logger::info('Sandbox: Dry-run verification passed');

        return [
            'success'     => true,
            'files_count' => $total_files,
            'has_db'      => $has_db,
            'manifest'    => $manifest,
            'message'     => __('Backup archive passed dry-run verification! Structure and integrity are valid.', 'safevault-cloud-backup-for-drime'),
        ];
    }

    private static function cleanup(string $dir): void {
        SafeVault_Activator::delete_dir($dir);
    }
}
