<?php
/**
 * Chunked AES-256-GCM zero-knowledge encryption engine for SafeVault Cloud Backup.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_Crypto {

    public const MAGIC          = 'SVT2';
    public const LEGACY_MAGIC   = 'DRM2';
    public const CIPHER         = 'aes-256-gcm';
    public const CHUNK_SIZE     = 8 * 1024 * 1024;
    public const TAG_LENGTH     = 16;
    public const BASE_IV_LENGTH = 12;
    public const SALT_LENGTH    = 16;
    public const PBKDF2_ROUNDS  = 100000;

    public static function derive_key(string $password, string $salt_bin): string {
        return hash_pbkdf2('sha256', $password, $salt_bin, self::PBKDF2_ROUNDS, 32, true);
    }

    public static function generate_salt_hex(): string {
        return bin2hex(random_bytes(self::SALT_LENGTH));
    }

    public static function encrypt_file(string $source, string $dest, string $key, string $salt_bin): string|WP_Error {
        if (!file_exists($source)) {
            return new WP_Error('file_missing', __('Source file not found for encryption.', 'safevault-cloud-backup-for-drime'));
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming AES-256-GCM encryption avoids loading full archives into memory.
        $handle_in  = @fopen($source, 'rb');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming AES-256-GCM ciphertext output handle.
        $handle_out = @fopen($dest, 'wb');
        if (!$handle_in || !$handle_out) {
            if ($handle_in) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing encryption input stream on open error.
                fclose($handle_in);
            }
            if ($handle_out) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing encryption output stream on open error.
                fclose($handle_out);
            }
            return new WP_Error('open_error', __('Unable to open files for encryption.', 'safevault-cloud-backup-for-drime'));
        }

        $base_iv = random_bytes(self::BASE_IV_LENGTH);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing encrypted header bytes to stream.
        fwrite($handle_out, self::MAGIC . $salt_bin . $base_iv);

        $counter    = 0;
        $total_size = (int) filesize($source);
        $read_total = 0;

        while (!feof($handle_in)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading 1 MB plaintext chunk for streaming encryption.
            $chunk = fread($handle_in, self::CHUNK_SIZE);
            if ($chunk === false || $chunk === '') {
                break;
            }

            $read_total += strlen($chunk);
            $is_last     = ($read_total >= $total_size || feof($handle_in));
            $chunk_iv    = substr($base_iv, 0, 8) . pack('N', $counter);
            $aad         = pack('N', $counter) . ($is_last ? "\x01" : "\x00");
            $tag         = '';
            $encrypted   = openssl_encrypt($chunk, self::CIPHER, $key, OPENSSL_RAW_DATA, $chunk_iv, $tag, $aad);

            if ($encrypted === false) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing streams on chunk encryption failure.
                fclose($handle_in);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing output stream on failure.
                fclose($handle_out);
                wp_delete_file($dest);
                return new WP_Error('encrypt_failed', __('Encryption failed during chunk processing.', 'safevault-cloud-backup-for-drime'));
            }

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing encrypted chunk frame to stream.
            fwrite($handle_out, pack('N', strlen($encrypted)) . $tag . ($is_last ? "\x01" : "\x00") . $encrypted);
            $counter++;
            if ($is_last) {
                break;
            }
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing encryption input stream.
        fclose($handle_in);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing encryption output stream.
        fclose($handle_out);

        return $dest;
    }

    public static function decrypt_file(string $source, string $dest, string $password): string|WP_Error {
        if (!file_exists($source)) {
            return new WP_Error('file_missing', __('Encrypted file not found.', 'safevault-cloud-backup-for-drime'));
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming AES-256-GCM decryption avoids loading full archives into memory.
        $handle_in = @fopen($source, 'rb');
        if (!$handle_in) {
            return new WP_Error('open_error', __('Unable to open encrypted file.', 'safevault-cloud-backup-for-drime'));
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading encrypted file header bytes.
        $magic = fread($handle_in, 4);
        if ($magic !== self::MAGIC && $magic !== self::LEGACY_MAGIC) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing stream after invalid magic header.
            fclose($handle_in);
            return new WP_Error('invalid_magic', __('Invalid encrypted file format.', 'safevault-cloud-backup-for-drime'));
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading salt header bytes.
        $salt_bin = fread($handle_in, self::SALT_LENGTH);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading base IV header bytes.
        $base_iv  = fread($handle_in, self::BASE_IV_LENGTH);

        if (strlen($salt_bin) !== self::SALT_LENGTH || strlen($base_iv) !== self::BASE_IV_LENGTH) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing stream after truncated header.
            fclose($handle_in);
            return new WP_Error('invalid_header', __('Truncated encrypted file header.', 'safevault-cloud-backup-for-drime'));
        }

        $key        = self::derive_key($password, $salt_bin);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Opening streaming decrypted ZIP output handle.
        $handle_out = @fopen($dest, 'wb');
        if (!$handle_out) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing input stream on output open failure.
            fclose($handle_in);
            return new WP_Error('open_error', __('Unable to create decrypted output file.', 'safevault-cloud-backup-for-drime'));
        }

        $counter = 0;
        while (!feof($handle_in)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading chunk length prefix.
            $len_bin = fread($handle_in, 4);
            if ($len_bin === false || strlen($len_bin) < 4) {
                break;
            }

            $chunk_len = unpack('N', $len_bin)[1];
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading GCM authentication tag.
            $tag       = fread($handle_in, self::TAG_LENGTH);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading chunk finality byte.
            $last_bin  = fread($handle_in, 1);

            if (strlen($tag) !== self::TAG_LENGTH || $last_bin === false || strlen($last_bin) < 1) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing decryption input stream.
                fclose($handle_in);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing decryption output stream.
                fclose($handle_out);
                wp_delete_file($dest);
                return new WP_Error('corrupt_frame', __('Corrupted chunk metadata in encrypted file.', 'safevault-cloud-backup-for-drime'));
            }

            $is_last    = ($last_bin === "\x01");
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Reading encrypted chunk ciphertext.
            $ciphertext = fread($handle_in, $chunk_len);

            if (strlen($ciphertext) !== $chunk_len) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing input stream on truncated chunk.
                fclose($handle_in);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing output stream on truncated chunk.
                fclose($handle_out);
                wp_delete_file($dest);
                return new WP_Error('truncated_chunk', __('Truncated ciphertext in encrypted file.', 'safevault-cloud-backup-for-drime'));
            }

            $chunk_iv  = substr($base_iv, 0, 8) . pack('N', $counter);
            $aad       = pack('N', $counter) . ($is_last ? "\x01" : "\x00");
            $decrypted = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $chunk_iv, $tag, $aad);

            if ($decrypted === false) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing input stream on auth failure.
                fclose($handle_in);
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing output stream on auth failure.
                fclose($handle_out);
                wp_delete_file($dest);
                return new WP_Error('decrypt_failed', __('Decryption failed: Incorrect password or data has been tampered with.', 'safevault-cloud-backup-for-drime'));
            }

            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing decrypted chunk to output stream.
            fwrite($handle_out, $decrypted);
            $counter++;
            if ($is_last) {
                break;
            }
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing decryption input stream.
        fclose($handle_in);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing decryption output stream.
        fclose($handle_out);

        return $dest;
    }
}
