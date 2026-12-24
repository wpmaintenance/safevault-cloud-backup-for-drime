<?php
/**
 * Structured file and debug logger for SafeVault Cloud Backup.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_Logger {

    private static ?string $log_file = null;
    private static array $memory_logs = [];

    public static function get_log_file(): string {
        if (self::$log_file === null) {
            $token = (string) get_option('safevault_log_dir_token', '');
            if ($token === '' || !preg_match('/^[a-f0-9]{32}$/', $token)) {
                $token = bin2hex(random_bytes(16));
                update_option('safevault_log_dir_token', $token, false);
            }

            $storage = SafeVault_Activator::get_storage_dir();
            $dir     = trailingslashit($storage) . 'logs-' . $token . '/';
            SafeVault_Activator::protect_dir($storage);
            SafeVault_Activator::protect_dir($dir);
            self::$log_file = $dir . 'safevault-' . substr($token, 0, 12) . '.log';
        }
        return self::$log_file;
    }

    public static function log(string $level, string $message, array $context = []): void {
        $timestamp   = current_time('mysql');
        $level_upper = strtoupper($level);

        $context_str = '';
        if (!empty($context)) {
            $safe_context = $context;
            foreach (['token', 'password', 'key', 'secret', 'user_license'] as $k) {
                if (isset($safe_context[$k])) {
                    $safe_context[$k] = '***REDACTED***';
                }
            }
            $context_str = ' ' . wp_json_encode($safe_context, JSON_UNESCAPED_SLASHES);
        }

        $formatted           = sprintf('[%s] [%s] %s%s', $timestamp, $level_upper, $message, $context_str);
        self::$memory_logs[] = $formatted;

        if (count(self::$memory_logs) > 500) {
            array_shift(self::$memory_logs);
        }

        $file = self::get_log_file();
        @file_put_contents($file, $formatted . "\n", FILE_APPEND | LOCK_EX);

        if (defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log('[SafeVault] ' . $message . $context_str);
        }
    }

    public static function info(string $message, array $context = []): void {
        self::log('info', $message, $context);
    }

    public static function warn(string $message, array $context = []): void {
        self::log('warn', $message, $context);
    }

    public static function error(string $message, array $context = []): void {
        self::log('error', $message, $context);
    }

    public static function get_memory_logs(): array {
        return self::$memory_logs;
    }

    public static function get_recent_file_logs(int $lines = 100): array {
        $file = self::get_log_file();
        if (!file_exists($file)) {
            return [];
        }
        $content = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$content) {
            return [];
        }
        return array_slice($content, -$lines);
    }

    public static function clear_file_logs(): void {
        $file = self::get_log_file();
        if (file_exists($file)) {
            @file_put_contents($file, '');
        }
    }
}
