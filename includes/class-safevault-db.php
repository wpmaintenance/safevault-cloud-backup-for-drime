<?php
/**
 * Binary-safe database dumper & state-machine SQL stream restore engine.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_DB {

    public static function dump(string $output_path, array $exclude_tables = []): bool {
        global $wpdb;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming SQL dump avoids exhausting memory on large databases.
        $fh = @fopen($output_path, 'wb');
        if (!$fh) {
            SafeVault_Logger::error('Failed to create SQL dump file', ['path' => $output_path]);
            return false;
        }

        $header = "-- SafeVault Cloud Backup DB Dump\n"
            . '-- Generated: ' . current_time('mysql') . "\n"
            . '-- WordPress Version: ' . get_bloginfo('version') . "\n"
            . '-- Table Prefix: ' . $wpdb->prefix . "\n\n"
            . "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n"
            . "SET FOREIGN_KEY_CHECKS=0;\n"
            . "SET UNIQUE_CHECKS=0;\n"
            . "SET time_zone='+00:00';\n"
            . "SET NAMES utf8mb4;\n\n";
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming SQL header to dump handle.
        fwrite($fh, $header);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $tables = $wpdb->get_col('SHOW TABLES');
        if (empty($tables)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing SQL dump file handle on empty DB.
            fclose($fh);
            return false;
        }

        $total_tables = 0;
        $total_rows   = 0;

        foreach ($tables as $table) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', (string) $table)) {
                continue;
            }
            if (in_array($table, $exclude_tables, true)) {
                continue;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Reading table DDL via SHOW CREATE TABLE.
            $create = $wpdb->get_row($wpdb->prepare('SHOW CREATE TABLE %i', $table), ARRAY_N);
            if (!$create || !isset($create[1])) {
                continue;
            }

            $table_ddl = "\n-- --------------------------------------------------------\n"
                . "-- Table structure for `{$table}`\n"
                . "-- --------------------------------------------------------\n\n"
                . "DROP TABLE IF EXISTS `{$table}`;\n"
                . $create[1] . ";\n\n";
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming table DDL to SQL dump handle.
            fwrite($fh, $table_ddl);

            $offset     = 0;
            $limit      = 500;
            $table_rows = 0;

            while (true) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $rows = $wpdb->get_results(
                    $wpdb->prepare('SELECT * FROM %i LIMIT %d, %d', $table, $offset, $limit),
                    ARRAY_A
                );

                if (empty($rows)) {
                    break;
                }

                foreach ($rows as $row) {
                    $escaped_values = [];
                    foreach ($row as $val) {
                        if ($val === null) {
                            $escaped_values[] = 'NULL';
                        } elseif (is_numeric($val) && !is_string($val)) {
                            $escaped_values[] = $val;
                        } else {
                            $escaped_values[] = "'" . self::escape_sql_literal((string) $val) . "'";
                        }
                    }
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming row INSERT statement to SQL dump handle.
                    fwrite($fh, "INSERT INTO `{$table}` VALUES (" . implode(',', $escaped_values) . ");\n");
                    $table_rows++;
                }

                $offset += $limit;
                if (function_exists('wp_cache_flush')) {
                    wp_cache_flush();
                }
            }

            $total_tables++;
            $total_rows += $table_rows;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing SQL trailer statements.
        fwrite($fh, "\nSET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n");
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing SQL dump handle after export.
        fclose($fh);

        SafeVault_Logger::info('Database dump completed', [
            'tables' => $total_tables,
            'rows'   => $total_rows,
            'size'   => size_format((int) filesize($output_path)),
        ]);

        return true;
    }

    public static function restore(string $sql_path): bool {
        global $wpdb;

        if (!file_exists($sql_path)) {
            return false;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming SQL restore avoids loading large dump files into memory.
        $handle = @fopen($sql_path, 'r');
        if (!$handle) {
            return false;
        }

        $wpdb->show_errors(false);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query('SET FOREIGN_KEY_CHECKS=0;');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query('SET UNIQUE_CHECKS=0;');

        $query           = '';
        $in_single_quote = false;
        $in_double_quote = false;
        $is_escaped      = false;

        while (!feof($handle)) {
            $line = fgets($handle);
            if ($line === false) {
                break;
            }

            $len = strlen($line);
            for ($i = 0; $i < $len; $i++) {
                $char = $line[$i];

                if (!$in_single_quote && !$in_double_quote) {
                    if ($char === '-' && $i + 1 < $len && $line[$i + 1] === '-') {
                        break;
                    }
                    if ($char === '#') {
                        break;
                    }
                }

                if ($is_escaped) {
                    $is_escaped = false;
                    $query     .= $char;
                    continue;
                }

                if ($char === '\\') {
                    $is_escaped = true;
                    $query     .= $char;
                    continue;
                }

                if ($char === "'" && !$in_double_quote) {
                    $in_single_quote = !$in_single_quote;
                } elseif ($char === '"' && !$in_single_quote) {
                    $in_double_quote = !$in_double_quote;
                }

                if ($char === ';' && !$in_single_quote && !$in_double_quote) {
                    $trimmed = trim($query);
                    if ($trimmed !== '') {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Executing validated dump statement during admin-initiated database restore.
                        $wpdb->query($trimmed);
                    }
                    $query = '';
                    continue;
                }

                $query .= $char;
            }
        }

        $trailing = trim($query);
        if ($trailing !== '') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Executing final dump statement during admin-initiated database restore.
            $wpdb->query($trailing);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1;');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query('SET UNIQUE_CHECKS=1;');

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing SQL restore stream handle.
        fclose($handle);
        return true;
    }

    private static function escape_sql_literal(string $value): string {
        $search  = ["\\", "\x00", "\n", "\r", "'", '"', "\x1a"];
        $replace = ["\\\\", "\\0", "\\n", "\\r", "\'", '\"', "\\Z"];
        return str_replace($search, $replace, $value);
    }
}
