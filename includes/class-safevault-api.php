<?php
/**
 * Drime.cloud REST API client for SafeVault Cloud Backup.
 *
 * Uses WordPress HTTP API exclusively, including http_api_curl streaming via CURLFile
 * to avoid loading multi-hundred-megabyte backup archives into PHP memory.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_API {

    private string $endpoint;
    private string $token;
    private int $workspace_id;

    public function __construct(?string $endpoint = null, ?string $token = null) {
        $this->endpoint = $endpoint ?: (string) get_option('safevault_endpoint', 'https://app.drime.cloud/api/v1');

        if (defined('SAFEVAULT_DRIME_TOKEN') && SAFEVAULT_DRIME_TOKEN) {
            $this->token = (string) SAFEVAULT_DRIME_TOKEN;
        } else {
            $this->token = $token ?: (string) get_option('safevault_token', '');
        }

        $this->workspace_id = (int) get_option('safevault_workspace_id', 0);
    }

    public function request(string $method, string $path, array $args = []): array|string|WP_Error {
        if (empty($this->token)) {
            return new WP_Error('no_token', __('Drime.cloud API token is not configured.', 'safevault-cloud-backup-for-drime'));
        }

        $url = rtrim($this->endpoint, '/') . '/' . ltrim($path, '/');

        $defaults = [
            'method'  => $method,
            'timeout' => 120,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Accept'        => 'application/json',
                'User-Agent'    => 'SafeVaultBackup/' . SAFEVAULT_VERSION . '; ' . home_url(),
            ],
        ];

        $args     = wp_parse_args($args, $defaults);
        $response = wp_safe_remote_request($url, $args);

        if (is_wp_error($response)) {
            SafeVault_Logger::error('HTTP request failed to Drime API', [
                'url'   => $url,
                'error' => $response->get_error_message(),
            ]);
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($code >= 400) {
            $msg = is_array($data) ? ($data['message'] ?? $body) : $body;
            SafeVault_Logger::error('Drime API returned error code', ['code' => $code, 'body' => $msg]);
            /* translators: 1: HTTP status code, 2: API error message. */
            return new WP_Error('api_error', sprintf(__('Drime API error (%1$d): %2$s', 'safevault-cloud-backup-for-drime'), $code, wp_strip_all_tags((string) $msg)));
        }

        return $data !== null ? $data : $body;
    }

    public function test_connection(): array|WP_Error {
        $res = $this->request('GET', '/user');
        if (is_wp_error($res)) {
            $res = $this->request('GET', '/users/me');
        }
        return $res;
    }

    public function upload_file(string $file_path, string $remote_name, ?int $folder_id = null): array|WP_Error {
        if (!file_exists($file_path)) {
            return new WP_Error('missing_file', __('File does not exist for upload.', 'safevault-cloud-backup-for-drime'));
        }

        if ($folder_id === null) {
            $configured_name = trim((string) get_option('safevault_folder_name', ''));
            if ($configured_name !== '') {
                $resolved = $this->get_or_create_folder($configured_name);
                if (!is_wp_error($resolved) && $resolved > 0) {
                    $folder_id = (int) $resolved;
                    update_option('safevault_folder_id', (string) $folder_id);
                } else {
                    $cached    = (int) get_option('safevault_folder_id', 0);
                    $folder_id = $cached > 0 ? $cached : null;
                }
            } else {
                $folder_id = null;
            }
        } elseif ($folder_id <= 0) {
            $folder_id = null;
        }

        $size = (int) filesize($file_path);
        SafeVault_Logger::info('Starting upload to Drime.cloud', [
            'name'      => $remote_name,
            'size'      => size_format($size),
            'folder_id' => $folder_id ?: 'root',
        ]);

        return $this->upload_single($file_path, $remote_name, $folder_id);
    }

    /**
     * Multipart upload using WP HTTP API + http_api_curl CURLFile streaming when supported.
     */
    private function upload_single(string $file_path, string $remote_name, ?int $folder_id): array|WP_Error {
        if (empty($this->token)) {
            return new WP_Error('no_token', __('Drime.cloud API token is not configured.', 'safevault-cloud-backup-for-drime'));
        }

        $path = '/uploads';
        if ($this->workspace_id > 0) {
            $path .= '?workspaceId=' . $this->workspace_id;
        }

        // Stream directly via CURLFile inside WordPress's http_api_curl hook (0 MB RAM spike)
        if (class_exists('CURLFile')) {
            $post_fields = [
                'file' => new CURLFile($file_path, 'application/octet-stream', $remote_name),
            ];
            if ($folder_id) {
                $post_fields['parentId'] = (string) $folder_id;
            }

            $streaming_hook = static function ($handle) use ($post_fields): void {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
                curl_setopt($handle, CURLOPT_POSTFIELDS, $post_fields);
            };

            add_action('http_api_curl', $streaming_hook, 10, 1);
            $res = wp_safe_remote_post(rtrim($this->endpoint, '/') . $path, [
                'timeout' => 900,
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->token,
                    'Accept'        => 'application/json',
                    'User-Agent'    => 'SafeVaultBackup/' . SAFEVAULT_VERSION . '; ' . home_url(),
                ],
                'body'    => '',
            ]);
            remove_action('http_api_curl', $streaming_hook, 10);

            if (!is_wp_error($res)) {
                $code = wp_remote_retrieve_response_code($res);
                $body = wp_remote_retrieve_body($res);
                $data = json_decode($body, true);

                if ($code >= 200 && $code < 300) {
                    return $data !== null ? $data : ['body' => $body];
                }

                // Fallback candidate: /file-entries
                if ($code === 404 || $code === 405) {
                    add_action('http_api_curl', $streaming_hook, 10, 1);
                    $res2 = wp_safe_remote_post(rtrim($this->endpoint, '/') . '/file-entries', [
                        'timeout' => 900,
                        'headers' => [
                            'Authorization' => 'Bearer ' . $this->token,
                            'Accept'        => 'application/json',
                            'User-Agent'    => 'SafeVaultBackup/' . SAFEVAULT_VERSION . '; ' . home_url(),
                        ],
                        'body'    => '',
                    ]);
                    remove_action('http_api_curl', $streaming_hook, 10);

                    if (!is_wp_error($res2)) {
                        $c2 = wp_remote_retrieve_response_code($res2);
                        $b2 = wp_remote_retrieve_body($res2);
                        $d2 = json_decode($b2, true);
                        if ($c2 >= 200 && $c2 < 300) {
                            return $d2 !== null ? $d2 : ['body' => $b2];
                        }
                    }
                }

                $msg = is_array($data) ? ($data['message'] ?? $body) : $body;
                SafeVault_Logger::error('Drime upload error', ['code' => $code, 'body' => $msg]);
                /* translators: 1: HTTP status code, 2: upload error message. */
                return new WP_Error('api_error', sprintf(__('Drime upload error (%1$d): %2$s', 'safevault-cloud-backup-for-drime'), $code, wp_strip_all_tags((string) $msg)));
            }
        }

        // Standard WP HTTP API fallback for hosts without CURLFile
        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
        global $wp_filesystem;
        $boundary = wp_generate_password(24, false);
        $content  = ($wp_filesystem instanceof WP_Filesystem_Base) ? $wp_filesystem->get_contents($file_path) : false;
        if ($content === false) {
            return new WP_Error('open_failed', __('Failed to read file for upload.', 'safevault-cloud-backup-for-drime'));
        }

        $body  = "--{$boundary}\r\n";
        $body .= "Content-Disposition: form-data; name=\"file\"; filename=\"{$remote_name}\"\r\n";
        $body .= "Content-Type: application/octet-stream\r\n\r\n";
        $body .= $content . "\r\n";
        if ($folder_id) {
            $body .= "--{$boundary}\r\n";
            $body .= "Content-Disposition: form-data; name=\"parentId\"\r\n\r\n{$folder_id}\r\n";
        }
        $body .= "--{$boundary}--\r\n";

        $res = $this->request('POST', $path, [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
            ],
            'body'    => $body,
            'timeout' => 900,
        ]);

        if (is_wp_error($res)) {
            $res = $this->request('POST', '/file-entries', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->token,
                    'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
                ],
                'body'    => $body,
                'timeout' => 900,
            ]);
        }

        return $res;
    }

    public function delete_file(string $file_id): array|string|WP_Error {
        $clean_id = trim($file_id);
        if ($clean_id === '') {
            return new WP_Error('empty_id', __('Empty file ID.', 'safevault-cloud-backup-for-drime'));
        }

        if (!is_numeric($clean_id)) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Drime.cloud entry hash IDs are base64-encoded numeric IDs.
            $decoded = base64_decode($clean_id, true);
            if ($decoded !== false && preg_match('/^(\d+)\|?/', $decoded, $m)) {
                $clean_id = $m[1];
            }
        }

        $res = $this->request('DELETE', '/file-entries/' . rawurlencode($clean_id));

        if (is_wp_error($res)) {
            $res = $this->request('DELETE', '/file-entries', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->token,
                    'Content-Type'  => 'application/json',
                ],
                'body'    => wp_json_encode(['entryIds' => [(int) $clean_id]]),
            ]);
        }

        if (is_wp_error($res)) {
            $res = $this->request('DELETE', '/drive/file-entries/' . rawurlencode($clean_id));
        }

        return $res;
    }

    public function get_file_entry(string|int $file_id): array|WP_Error {
        $clean_id = trim((string) $file_id);
        if ($clean_id === '') {
            return new WP_Error('empty_id', __('Empty file ID.', 'safevault-cloud-backup-for-drime'));
        }

        if (!is_numeric($clean_id)) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding Drime.cloud base64 entry hash ID.
            $decoded = base64_decode($clean_id, true);
            if ($decoded !== false && preg_match('/^(\d+)\|?/', $decoded, $m)) {
                $clean_id = $m[1];
            }
        }

        $res = $this->request('GET', '/file-entries/' . rawurlencode($clean_id));
        if (is_wp_error($res)) {
            $res = $this->request('GET', '/drive/file-entries/' . rawurlencode($clean_id));
        }

        if (is_wp_error($res)) {
            return $res;
        }

        $entry = $res['fileEntry'] ?? ($res['data'] ?? ($res['entry'] ?? $res));
        return is_array($entry) ? $entry : new WP_Error('invalid_entry', __('Invalid entry response.', 'safevault-cloud-backup-for-drime'));
    }

    public function list_remote_backup_files(): array {
        $folder_id = (int) get_option('safevault_folder_id', 0);
        $ws_param  = $this->workspace_id > 0 ? '&workspaceId=' . $this->workspace_id : '';
        $endpoints = [];

        if ($folder_id > 0) {
            $endpoints[] = '/file-entries?parent_id=' . $folder_id . '&perPage=250' . $ws_param;
            $endpoints[] = '/drive/file-entries?parent_id=' . $folder_id . '&perPage=250' . $ws_param;
            $endpoints[] = '/file-entries?parentId=' . $folder_id . '&perPage=250' . $ws_param;
        }

        $endpoints[] = '/file-entries?perPage=250' . $ws_param;

        $files = [];
        foreach ($endpoints as $path) {
            $res = $this->request('GET', $path);
            if (is_wp_error($res) || !is_array($res)) {
                continue;
            }

            $entries = $this->extract_entries_array($res);
            foreach ($entries as $e) {
                if (!is_array($e) || empty($e['id'])) {
                    continue;
                }
                $type = $e['type'] ?? '';
                if ($type === 'folder' || !empty($e['is_dir'])) {
                    continue;
                }
                $files[(int) $e['id']] = $e;
            }

            if (!empty($files) && $folder_id > 0) {
                break;
            }
        }

        return $files;
    }

    private function extract_entries_array(array $response): array {
        if (isset($response['data']) && is_array($response['data'])) {
            return $response['data'];
        }
        if (isset($response['fileEntries']) && is_array($response['fileEntries'])) {
            return $response['fileEntries'];
        }
        return !empty($response) && array_keys($response) === range(0, count($response) - 1) ? $response : [];
    }

    private function should_include_auth_header(string $url): bool {
        if (stripos($url, 'X-Amz-Signature') !== false || stripos($url, 'Signature=') !== false) {
            return false;
        }

        $api_host = wp_parse_url($this->endpoint, PHP_URL_HOST);
        $url_host = wp_parse_url($url, PHP_URL_HOST);
        if (!empty($url_host) && !empty($api_host) && strcasecmp((string) $url_host, (string) $api_host) !== 0) {
            return false;
        }

        return true;
    }

    private function perform_stream_download(string $url, string $dest_path): bool|WP_Error {
        if (file_exists($dest_path)) {
            wp_delete_file($dest_path);
        }

        $current_url    = $url;
        $max_redirects  = 5;
        $redirect_count = 0;

        while ($redirect_count < $max_redirects) {
            $headers = ['Accept' => '*/*'];
            if ($this->should_include_auth_header($current_url)) {
                $headers['Authorization'] = 'Bearer ' . $this->token;
            }

            $response = wp_safe_remote_get($current_url, [
                'headers'     => $headers,
                'timeout'     => 900,
                'stream'      => true,
                'filename'    => $dest_path,
                'redirection' => 0,
            ]);

            if (is_wp_error($response)) {
                wp_delete_file($dest_path);
                return $response;
            }

            $code = wp_remote_retrieve_response_code($response);

            if ($code >= 300 && $code < 400) {
                $location = wp_remote_retrieve_header($response, 'location');
                wp_delete_file($dest_path);

                if (empty($location)) {
                    /* translators: %d: HTTP redirect status code. */
                    return new WP_Error('empty_redirect', sprintf(__('HTTP %d redirect without Location header.', 'safevault-cloud-backup-for-drime'), $code));
                }

                if (str_starts_with($location, '/')) {
                    $parsed   = wp_parse_url($this->endpoint);
                    $scheme   = $parsed['scheme'] ?? 'https';
                    $host     = $parsed['host'] ?? 'app.drime.cloud';
                    $port     = isset($parsed['port']) ? ':' . $parsed['port'] : '';
                    $location = "{$scheme}://{$host}{$port}" . $location;
                }

                $current_url = $location;
                $redirect_count++;
                continue;
            }

            if ($code === 200 && file_exists($dest_path) && filesize($dest_path) > 0) {
                $filesize = (int) filesize($dest_path);
                if ($filesize < 32768) {
                    require_once ABSPATH . 'wp-admin/includes/file.php';
                    WP_Filesystem();
                    global $wp_filesystem;
                    $preview = ($wp_filesystem instanceof WP_Filesystem_Base) ? $wp_filesystem->get_contents($dest_path) : false;
                    if (is_string($preview) && $preview !== '') {
                        $trimmed = trim($preview);
                        if (str_starts_with($trimmed, '{') && str_ends_with($trimmed, '}')) {
                            $json = json_decode($trimmed, true);
                            if (is_array($json)) {
                                $download_url = $json['downloadUrl'] ?? ($json['url'] ?? ($json['data']['url'] ?? ''));
                                if (!empty($download_url) && filter_var($download_url, FILTER_VALIDATE_URL)) {
                                    wp_delete_file($dest_path);
                                    $current_url = $download_url;
                                    $redirect_count++;
                                    continue;
                                }
                                if (isset($json['message']) || isset($json['error'])) {
                                    wp_delete_file($dest_path);
                                    return new WP_Error('api_payload_error', (string) ($json['message'] ?? $json['error']));
                                }
                            }
                        }
                        if (stripos($preview, '<!doctype html>') !== false || stripos($preview, '<html') !== false) {
                            wp_delete_file($dest_path);
                            return new WP_Error('html_error', __('Server returned HTML instead of backup archive.', 'safevault-cloud-backup-for-drime'));
                        }
                    }
                }
                return true;
            }

            wp_delete_file($dest_path);
            /* translators: %d: HTTP status code returned by download endpoint. */
            return new WP_Error('download_http_error', sprintf(__('Download failed with HTTP %d.', 'safevault-cloud-backup-for-drime'), $code));
        }

        wp_delete_file($dest_path);
        return new WP_Error('too_many_redirects', __('Too many redirects during download.', 'safevault-cloud-backup-for-drime'));
    }

    public function download_file(string $file_id, string $dest_path, string $filename = ''): string|WP_Error {
        if (empty($this->token)) {
            return new WP_Error('no_token', __('Drime.cloud API token is not configured.', 'safevault-cloud-backup-for-drime'));
        }

        $clean_id   = trim($file_id);
        $hash       = '';
        $numeric_id = null;
        $direct_url = null;

        if (is_numeric($clean_id)) {
            $numeric_id = (int) $clean_id;
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Building Drime.cloud hash identifier from numeric file entry ID.
            $hash       = rtrim(base64_encode($clean_id . '|'), '=');
        } else {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding Drime.cloud hash identifier to extract numeric file entry ID.
            $decoded = base64_decode($clean_id, true);
            if ($decoded !== false && preg_match('/^(\d+)\|?/', $decoded, $matches)) {
                $numeric_id = (int) $matches[1];
                $hash       = $clean_id;
            } elseif (str_ends_with(strtolower($clean_id), '.zip') || str_ends_with(strtolower($clean_id), '.enc')) {
                $found = $this->find_file_by_name($clean_id);
                if ($found) {
                    $numeric_id = isset($found['id']) ? (int) $found['id'] : null;
                    $hash       = (string) ($found['hash'] ?? '');
                    $direct_url = $found['url'] ?? null;
                }
            } else {
                $hash = $clean_id;
            }
        }

        if ((!$numeric_id || empty($hash)) && !empty($filename)) {
            $found = $this->find_file_by_name($filename);
            if ($found) {
                $numeric_id = $numeric_id ?: (isset($found['id']) ? (int) $found['id'] : null);
                $hash       = $hash ?: (string) ($found['hash'] ?? '');
                $direct_url = $direct_url ?: ($found['url'] ?? null);
            }
        }

        if ($numeric_id && empty($direct_url)) {
            $entry_info = $this->request('GET', '/file-entries/' . $numeric_id);
            if (!is_wp_error($entry_info) && is_array($entry_info)) {
                $fe = $entry_info['fileEntry'] ?? ($entry_info['data'] ?? $entry_info);
                if (is_array($fe)) {
                    $hash       = $hash ?: (string) ($fe['hash'] ?? '');
                    $direct_url = $fe['url'] ?? null;
                }
            }
        }

        $candidate_urls = [];
        $base           = rtrim($this->endpoint, '/');

        if (!empty($hash)) {
            $candidate_urls[] = $base . '/file-entries/download/' . rawurlencode($hash);
            $unpadded         = rtrim($hash, '=');
            if ($unpadded !== $hash) {
                $candidate_urls[] = $base . '/file-entries/download/' . rawurlencode($unpadded);
            }
            $candidate_urls[] = $base . '/file-entries/download?hashes=' . rawurlencode($hash);
        }

        if (!empty($direct_url) && filter_var($direct_url, FILTER_VALIDATE_URL) && !str_contains($direct_url, '/files/')) {
            $candidate_urls[] = $direct_url;
        }

        if ($numeric_id) {
            $candidate_urls[] = $base . '/file-entries/download/' . $numeric_id;
            $candidate_urls[] = $base . '/file-entries/download?entryIds=' . $numeric_id;
        }

        $candidate_urls = array_unique($candidate_urls);

        $last_error = null;
        foreach ($candidate_urls as $url) {
            $result = $this->perform_stream_download($url, $dest_path);
            if ($result === true && file_exists($dest_path) && filesize($dest_path) > 0) {
                return $dest_path;
            }
            if (is_wp_error($result)) {
                $last_error = $result;
            }
        }

        return $last_error ?: new WP_Error('download_failed', __('Failed to download backup archive from Drime.cloud.', 'safevault-cloud-backup-for-drime'));
    }

    public function find_file_by_name(string $filename): ?array {
        $filename_clean = trim($filename);
        if ($filename_clean === '') {
            return null;
        }

        $ws_param  = $this->workspace_id > 0 ? '&workspaceId=' . $this->workspace_id : '';
        $endpoints = [
            '/file-entries?query=' . rawurlencode($filename_clean) . $ws_param,
            '/drive/file-entries?query=' . rawurlencode($filename_clean) . $ws_param,
        ];

        foreach ($endpoints as $path) {
            $response = $this->request('GET', $path);
            if (is_wp_error($response) || !is_array($response)) {
                continue;
            }

            foreach ($this->extract_entries_array($response) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $name = $entry['name'] ?? ($entry['clientName'] ?? ($entry['file_name'] ?? ''));
                if (strcasecmp($name, $filename_clean) === 0) {
                    return $entry;
                }
            }
        }

        return null;
    }

    public function list_folders(): array|WP_Error {
        $ws_param  = $this->workspace_id > 0 ? '&workspaceId=' . $this->workspace_id : '';
        $endpoints = [
            '/file-entries?type=folder&perPage=100' . $ws_param,
            '/drive/file-entries?type=folder&perPage=100' . $ws_param,
            '/file-entries?perPage=100' . $ws_param,
        ];

        $res = null;
        foreach ($endpoints as $path) {
            $res = $this->request('GET', $path);
            if (!is_wp_error($res) && is_array($res)) {
                break;
            }
        }

        if (is_wp_error($res)) {
            return $res;
        }
        if (!is_array($res)) {
            return [];
        }

        $folders = [];
        foreach ($this->extract_entries_array($res) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $type   = $entry['type'] ?? '';
            $is_dir = !empty($entry['is_dir']) || $type === 'folder' || empty($type);
            if ($is_dir && !empty($entry['id']) && !empty($entry['name'])) {
                $name = (string) $entry['name'];
                $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (in_array($ext, ['zip', 'enc', 'sql', 'gz', 'tar', 'json', 'pdf'], true)) {
                    continue;
                }
                $folders[(int) $entry['id']] = [
                    'id'        => (int) $entry['id'],
                    'name'      => $name,
                    'parent_id' => !empty($entry['parent_id']) ? (int) $entry['parent_id'] : null,
                ];
            }
        }

        $folders = array_values($folders);
        usort($folders, static fn($a, $b) => strcasecmp($a['name'], $b['name']));

        return $folders;
    }

    public function find_folder_by_name(string $name): ?int {
        $name_clean = trim($name);
        if ($name_clean === '') {
            return null;
        }

        $ws_param  = $this->workspace_id > 0 ? '&workspaceId=' . $this->workspace_id : '';
        $endpoints = [
            '/file-entries?query=' . rawurlencode($name_clean) . $ws_param,
            '/drive/file-entries?query=' . rawurlencode($name_clean) . $ws_param,
            '/file-entries?type=folder&perPage=100' . $ws_param,
        ];

        foreach ($endpoints as $path) {
            $response = $this->request('GET', $path);
            if (is_wp_error($response) || !is_array($response)) {
                continue;
            }
            foreach ($this->extract_entries_array($response) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $entry_name = $entry['name'] ?? '';
                $entry_type = $entry['type'] ?? '';
                if (strcasecmp(trim($entry_name), $name_clean) === 0 && ($entry_type === 'folder' || !empty($entry['is_dir']) || empty($entry_type))) {
                    if (!empty($entry['id'])) {
                        return (int) $entry['id'];
                    }
                }
            }
        }

        return null;
    }

    public function get_or_create_folder(string $name): int|WP_Error {
        $name = trim($name);
        if (empty($name)) {
            return 0;
        }

        $existing_id = $this->find_folder_by_name($name);
        if ($existing_id) {
            return $existing_id;
        }

        $created = $this->create_folder($name);
        if (is_wp_error($created)) {
            return $created;
        }

        $folder_id = $created['folder']['id']
            ?? ($created['fileEntry']['id']
            ?? ($created['data']['id']
            ?? ($created['id'] ?? null)));

        if (!$folder_id) {
            return new WP_Error('folder_id_missing', __('Folder created but could not retrieve its ID.', 'safevault-cloud-backup-for-drime'));
        }

        return (int) $folder_id;
    }

    public function create_folder(string $name, ?int $parent_id = null): array|WP_Error {
        $path = '/folders';
        if ($this->workspace_id > 0) {
            $path .= '?workspaceId=' . $this->workspace_id;
        }

        return $this->request('POST', $path, [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode([
                'name'        => $name,
                'parentId'    => $parent_id,
                'workspaceId' => $this->workspace_id,
            ]),
        ]);
    }
}
