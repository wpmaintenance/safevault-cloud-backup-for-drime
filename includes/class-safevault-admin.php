<?php
/**
 * Administration Dashboard for SafeVault Cloud Backup for Drime.
 *
 * @package SafeVaultCloudBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

class SafeVault_Admin {

    public function __construct() {
        add_action('admin_menu',            [$this, 'register_menu']);
        add_action('admin_init',            [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        // AJAX endpoints
        add_action('wp_ajax_safevault_run_backup',      [$this, 'ajax_run_backup']);
        add_action('wp_ajax_safevault_run_cron_now',    [$this, 'ajax_run_cron_now']);
        add_action('wp_ajax_safevault_reschedule_cron', [$this, 'ajax_reschedule_cron']);
        add_action('wp_ajax_safevault_test_connection', [$this, 'ajax_test_connection']);
        add_action('wp_ajax_safevault_list_folders',    [$this, 'ajax_list_folders']);
        add_action('wp_ajax_safevault_verify_files',    [$this, 'ajax_verify_files']);
        add_action('wp_ajax_safevault_prune_missing',   [$this, 'ajax_prune_missing']);
        add_action('wp_ajax_safevault_delete_backup',   [$this, 'ajax_delete_backup']);
        add_action('wp_ajax_safevault_restore',         [$this, 'ajax_restore']);
        add_action('wp_ajax_safevault_restore_upload',  [$this, 'ajax_restore_upload']);
        add_action('wp_ajax_safevault_dry_run',         [$this, 'ajax_dry_run']);

        // Schedule resync hooks
        add_action('update_option_safevault_schedule',    [self::class, 'reschedule_cron']);
        add_action('update_option_safevault_backup_time', [self::class, 'reschedule_cron']);
        add_action('update_option_safevault_multi_times', [self::class, 'reschedule_cron']);
        add_action('add_option_safevault_schedule',       [self::class, 'reschedule_cron']);
        add_action('add_option_safevault_backup_time',    [self::class, 'reschedule_cron']);
        add_action('add_option_safevault_multi_times',    [self::class, 'reschedule_cron']);
    }

    public static function get_brand_svg(int $size = 38): string {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256" width="' . (int) $size . '" height="' . (int) $size . '" style="border-radius:8px;flex-shrink:0;">'
            . '<defs>'
            . '<linearGradient id="svBg" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#0f172a"/><stop offset="100%" stop-color="#0c4a6e"/></linearGradient>'
            . '<linearGradient id="svSh" x1="0%" y1="0%" x2="100%" y2="100%"><stop offset="0%" stop-color="#38bdf8"/><stop offset="100%" stop-color="#10b981"/></linearGradient>'
            . '</defs>'
            . '<rect width="256" height="256" rx="48" fill="url(#svBg)"/>'
            . '<path d="M128 34 L204 66 V124 C204 174 170 212 128 226 C86 212 52 174 52 124 V66 Z" fill="#0f172a" stroke="url(#svSh)" stroke-width="10" stroke-linejoin="round"/>'
            . '<path d="M164 134 C163 114 146 100 127 100 C112 100 99 109 93 122 C81 125 73 136 73 148 C73 163 85 175 100 175 H160 C172 175 182 165 182 153 C182 142 174 135 164 134 Z" fill="url(#svSh)"/>'
            . '<rect x="115" y="135" width="26" height="22" rx="4" fill="#0f172a"/>'
            . '<path d="M120 135 V127 C120 122 124 118 128 118 C132 118 136 122 136 127 V135" fill="none" stroke="#0f172a" stroke-width="5" stroke-linecap="round"/>'
            . '</svg>';
    }

    public function register_menu(): void {
        $menu_title = (string) apply_filters('safevault_menu_title', __('SafeVault Backup', 'safevault-cloud-backup-for-drime'));
        add_menu_page(
            $menu_title,
            $menu_title,
            'manage_options',
            'safevault-cloud-backup',
            [$this, 'render_dashboard'],
            'dashicons-shield',
            78
        );
    }

    public function register_settings(): void {
        $fields = [
            'safevault_token',
            'safevault_endpoint',
            'safevault_folder_id',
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
        ];

        $fields = (array) apply_filters('safevault_registered_settings', $fields);
        foreach ($fields as $field) {
            register_setting('safevault_settings_group', $field, ['sanitize_callback' => 'sanitize_text_field']);
        }

        register_setting('safevault_settings_group', 'safevault_folder_name', [
            'sanitize_callback' => [$this, 'sanitize_folder_name'],
        ]);
    }

    public static function reschedule_cron(): void {
        $schedule = (string) get_option('safevault_schedule', 'safevault_weekly');
        $time_str = (string) get_option('safevault_backup_time', '03:00');

        wp_clear_scheduled_hook('safevault_cron');

        if ($schedule === 'never') {
            SafeVault_Logger::info('Automated backup cron disabled (schedule = never)');
            return;
        }

        // Delegate custom/PRO intervals if an add-on handles this schedule
        $handled = (bool) apply_filters('safevault_reschedule_custom_schedule', false, $schedule, $time_str);
        if ($handled) {
            return;
        }

        $timezone = wp_timezone();
        $now      = new DateTimeImmutable('now', $timezone);
        $parts    = explode(':', $time_str);
        $hour     = isset($parts[0]) && is_numeric($parts[0]) ? max(0, min(23, (int) $parts[0])) : 3;
        $minute   = isset($parts[1]) && is_numeric($parts[1]) ? max(0, min(59, (int) $parts[1])) : 0;

        $target = $now->setTime($hour, $minute, 0);
        if ($target <= $now) {
            $target = $target->modify('+1 day');
        }

        $wp_schedule = ($schedule === 'safevault_daily') ? 'safevault_daily' : 'safevault_weekly';
        wp_schedule_event($target->getTimestamp(), $wp_schedule, 'safevault_cron');

        SafeVault_Logger::info('Automated backup cron scheduled', [
            'schedule'  => $wp_schedule,
            'next_run'  => $target->format('Y-m-d H:i:s P'),
            'timestamp' => $target->getTimestamp(),
        ]);
    }

    public static function get_schedule_label(string $schedule): string {
        $labels = (array) apply_filters('safevault_schedule_labels', [
            'never'            => __('Disabled / Manual Only', 'safevault-cloud-backup-for-drime'),
            'safevault_daily'  => __('Daily (Once a day)', 'safevault-cloud-backup-for-drime'),
            'safevault_weekly' => __('Weekly', 'safevault-cloud-backup-for-drime'),
        ]);
        return $labels[$schedule] ?? esc_html($schedule);
    }

    public function sanitize_folder_name(mixed $value): string {
        $folder_name = sanitize_text_field(is_string($value) ? $value : '');
        $trimmed     = trim($folder_name);

        if ($trimmed === '') {
            update_option('safevault_folder_id', '');
            return '';
        }

        $api = new SafeVault_API();
        $res = $api->get_or_create_folder($trimmed);
        if (!is_wp_error($res) && $res > 0) {
            update_option('safevault_folder_id', (string) $res);
        }

        return $folder_name;
    }

    public function enqueue_assets(string $hook): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checking admin screen slug before enqueueing assets.
        $current_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $is_page      = ($current_page === 'safevault-cloud-backup')
                   || (strpos($hook, 'safevault-cloud-backup') !== false);
        if (!$is_page) {
            return;
        }

        $css_ver = file_exists(SAFEVAULT_DIR . 'assets/css/admin.css') ? (string) filemtime(SAFEVAULT_DIR . 'assets/css/admin.css') : SAFEVAULT_VERSION;
        $js_ver  = file_exists(SAFEVAULT_DIR . 'assets/js/admin.js') ? (string) filemtime(SAFEVAULT_DIR . 'assets/js/admin.js') : SAFEVAULT_VERSION;

        wp_enqueue_media();
        wp_enqueue_style('safevault-admin-css', SAFEVAULT_URL . 'assets/css/admin.css', [], $css_ver);
        wp_enqueue_script('safevault-admin-js', SAFEVAULT_URL . 'assets/js/admin.js', ['jquery'], $js_ver, true);

        wp_localize_script('safevault-admin-js', 'SafeVaultAdmin', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('safevault_nonce'),
            'i18n'     => [
                'running'          => __('Backup in progress, please wait...', 'safevault-cloud-backup-for-drime'),
                'runBtn'           => __('Run Backup Now', 'safevault-cloud-backup-for-drime'),
                'testingConn'      => __('Testing connection...', 'safevault-cloud-backup-for-drime'),
                'testConnBtn'      => __('Test Cloud Connection', 'safevault-cloud-backup-for-drime'),
                'connectionOk'     => __('Connection to Drime.cloud verified successfully!', 'safevault-cloud-backup-for-drime'),
                'confirmRestore'   => __('WARNING: This will overwrite site files and database. Continue?', 'safevault-cloud-backup-for-drime'),
                'restoring'        => __('Restoring site from backup, please do not close this tab...', 'safevault-cloud-backup-for-drime'),
                'enterDecryptPwd'  => __('This backup is encrypted with AES-256-GCM. Enter decryption password (or leave empty to use saved password):', 'safevault-cloud-backup-for-drime'),
                'selectArchive'    => __('Please select a .zip or .enc backup archive.', 'safevault-cloud-backup-for-drime'),
                'uploadBtn'        => __('Upload & Restore Site', 'safevault-cloud-backup-for-drime'),
                'dryRunTesting'    => __('Running sandbox integrity test...', 'safevault-cloud-backup-for-drime'),
                'dryRunBtn'        => __('Sandbox Integrity Test', 'safevault-cloud-backup-for-drime'),
                'error'            => __('Operation failed', 'safevault-cloud-backup-for-drime'),
                'commError'        => __('Communication error with WordPress server.', 'safevault-cloud-backup-for-drime'),
                'verifyingFiles'   => __('Verifying cloud files...', 'safevault-cloud-backup-for-drime'),
                'verifyFilesBtn'   => __('Check Cloud Files Presence', 'safevault-cloud-backup-for-drime'),
                'pruningFiles'     => __('Cleaning missing records...', 'safevault-cloud-backup-for-drime'),
                'pruneFilesBtn'    => __('Clean Missing Files', 'safevault-cloud-backup-for-drime'),
                'confirmPrune'     => __('Remove all backup records from local history that are no longer present in Drime.cloud?', 'safevault-cloud-backup-for-drime'),
                'confirmDelete'    => __('Are you sure you want to permanently delete this backup from Drime.cloud and local history?', 'safevault-cloud-backup-for-drime'),
                'deleting'         => __('Deleting...', 'safevault-cloud-backup-for-drime'),
                'deleteBtn'        => __('Delete', 'safevault-cloud-backup-for-drime'),
                'testCronRunning'  => __('Running scheduled cron backup...', 'safevault-cloud-backup-for-drime'),
                'testCronBtn'      => __('Simulate / Run Scheduled Backup Now', 'safevault-cloud-backup-for-drime'),
                'browseFolders'    => __('Browse Folders', 'safevault-cloud-backup-for-drime'),
                'loadingFolders'   => __('Loading...', 'safevault-cloud-backup-for-drime'),
                'selectFolder'     => __('-- Select an existing folder --', 'safevault-cloud-backup-for-drime'),
                'rootFolder'       => __('Root Directory (/)', 'safevault-cloud-backup-for-drime'),
                'noFoldersFound'   => __('(No folders found)', 'safevault-cloud-backup-for-drime'),
                'syncing'          => __('Syncing...', 'safevault-cloud-backup-for-drime'),
                'synced'           => __('Synced!', 'safevault-cloud-backup-for-drime'),
                'syncBtn'          => __('Sync Queue', 'safevault-cloud-backup-for-drime'),
                'overduePrefix'    => __('Waiting for server trigger (overdue by', 'safevault-cloud-backup-for-drime'),
                'overdueSuffix'    => __('min - check hosting cron)', 'safevault-cloud-backup-for-drime'),
                'imminent'         => __('Starting soon (waiting for trigger)...', 'safevault-cloud-backup-for-drime'),
                'notScheduled'     => __('Not scheduled', 'safevault-cloud-backup-for-drime'),
            ],
        ]);

        do_action('safevault_enqueue_assets', $hook);
    }

    public function render_dashboard(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selecting display tab only.
        $active_tab       = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'overview';
        $history          = get_option('safevault_history', []);
        if (!is_array($history)) {
            $history = [];
        }
        $last_run         = (string) get_option('safevault_last_run', '');
        $next_run         = wp_next_scheduled('safevault_cron');
        $current_schedule = (string) get_option('safevault_schedule', 'safevault_weekly');

        if (!$next_run && $current_schedule !== 'never') {
            self::reschedule_cron();
            $next_run = wp_next_scheduled('safevault_cron');
        }

        $tabs = [
            'overview' => '📊 ' . __('Dashboard', 'safevault-cloud-backup-for-drime'),
            'history'  => '📦 ' . __('Backups & Restore', 'safevault-cloud-backup-for-drime'),
            'settings' => '⚙️ ' . __('Settings', 'safevault-cloud-backup-for-drime'),
            'storage'  => '☁️ ' . __('Drime.cloud Guide', 'safevault-cloud-backup-for-drime'),
        ];
        if (apply_filters('safevault_show_setup_service_tab', false)) {
            $tabs['setup'] = '🛠️ ' . __('Setup Service', 'safevault-cloud-backup-for-drime');
        }
        $tabs = (array) apply_filters('safevault_admin_tabs', $tabs);

        $brand_title = (string) apply_filters('safevault_brand_title', __('SafeVault Cloud Backup', 'safevault-cloud-backup-for-drime'));
        ?>
        <div class="wrap safevault-wrap">
            <div class="safevault-header">
                <div class="safevault-brand-row">
                    <?php echo self::get_brand_svg(44); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    <div>
                        <h1>
                            <?php echo esc_html($brand_title); ?>
                            <span class="safevault-badge safevault-badge-core"><?php echo esc_html((string) apply_filters('safevault_header_badge_text', __('FOR DRIME.CLOUD', 'safevault-cloud-backup-for-drime'))); ?></span>
                        </h1>
                        <p class="description"><?php esc_html_e('Zero-knowledge cloud backups & 1-click disaster recovery by WpMaintenance.', 'safevault-cloud-backup-for-drime'); ?></p>
                    </div>
                </div>
                <div class="safevault-header-actions">
                    <?php do_action('safevault_header_actions'); ?>
                    <?php if (apply_filters('safevault_show_sponsor_links', false)): ?>
                        <a href="https://github.com/sponsors/wpmaintenance" target="_blank" rel="noopener noreferrer" class="button button-secondary">
                            ❤️ <?php esc_html_e('Sponsor on GitHub', 'safevault-cloud-backup-for-drime'); ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php do_action('safevault_admin_notices'); ?>

            <nav class="nav-tab-wrapper safevault-nav-tabs">
                <?php foreach ($tabs as $slug => $label): ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=safevault-cloud-backup&tab=' . $slug)); ?>"
                       class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>">
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="safevault-tab-content">
                <?php
                switch ($active_tab) {
                    case 'overview':
                        $this->tab_overview($last_run, $next_run, $history);
                        break;
                    case 'history':
                        $this->tab_history($history);
                        break;
                    case 'settings':
                        $this->tab_settings();
                        break;
                    case 'storage':
                        $this->tab_storage_guide();
                        break;
                    case 'setup':
                        if (apply_filters('safevault_show_setup_service_tab', false)) {
                            $this->tab_setup_service();
                        } else {
                            $this->tab_overview($last_run, $next_run, $history);
                        }
                        break;
                    default:
                        $handled = (bool) apply_filters('safevault_render_tab', false, $active_tab);
                        if (!$handled) {
                            $this->tab_overview($last_run, $next_run, $history);
                        }
                        break;
                }
                ?>
            </div>

            <div id="safevault-status-box" class="safevault-terminal-card" style="display:none;">
                <div class="safevault-terminal-header">
                    <div class="safevault-terminal-dots">
                        <span class="dot dot-red"></span>
                        <span class="dot dot-yellow"></span>
                        <span class="dot dot-green"></span>
                    </div>
                    <div class="safevault-terminal-title">safevault ~ live console</div>
                    <div class="safevault-terminal-badge"><span class="safevault-live-dot"></span> LIVE</div>
                </div>
                <div id="safevault-status" class="safevault-terminal-body"></div>
            </div>
        </div>
        <?php
    }

    private function tab_overview(string $last_run, int|false $next_run, array $history): void {
        $max_allowed    = (int) apply_filters('safevault_max_retention', 10);
        $retention      = min($max_allowed, (int) get_option('safevault_retention', 5));
        $backups_count  = count($history);
        $formatted_next = $next_run ? get_date_from_gmt(gmdate('Y-m-d H:i:s', $next_run), 'd/m/Y H:i') : __('Disabled', 'safevault-cloud-backup-for-drime');
        $formatted_last = $last_run !== '' ? esc_html($last_run) : __('No recent backups', 'safevault-cloud-backup-for-drime');
        $folder_label   = (string) get_option('safevault_folder_name', '') ?: __('Root Directory', 'safevault-cloud-backup-for-drime');
        $sched          = (string) get_option('safevault_schedule', 'safevault_weekly');
        ?>
        <div class="safevault-kpi-grid">
            <div class="safevault-kpi-card">
                <div class="safevault-kpi-header">
                    <span class="safevault-kpi-label"><?php esc_html_e('Protection Status', 'safevault-cloud-backup-for-drime'); ?></span>
                    <span>🛡️</span>
                </div>
                <div class="safevault-kpi-value" style="color:#059669;">
                    <span class="safevault-live-dot" style="margin-right:8px;"></span><?php echo esc_html((string) apply_filters('safevault_status_kpi_text', __('Active', 'safevault-cloud-backup-for-drime'))); ?>
                </div>
                <div class="safevault-kpi-sub"><?php echo esc_html((string) apply_filters('safevault_status_kpi_sub', __('Core Backup & Encryption ready', 'safevault-cloud-backup-for-drime'))); ?></div>
            </div>

            <div class="safevault-kpi-card">
                <div class="safevault-kpi-header">
                    <span class="safevault-kpi-label"><?php esc_html_e('Cloud Backups', 'safevault-cloud-backup-for-drime'); ?></span>
                    <span>☁️</span>
                </div>
                <div class="safevault-kpi-value">
                    <?php echo (int) $backups_count; ?> <span style="font-size:14px; font-weight:500; color:#64748b;">/ <?php echo (int) $retention; ?> max</span>
                </div>
                <div class="safevault-kpi-sub">📁 <?php echo esc_html($folder_label); ?></div>
            </div>

            <div class="safevault-kpi-card">
                <div class="safevault-kpi-header">
                    <span class="safevault-kpi-label"><?php esc_html_e('Latest Snapshot', 'safevault-cloud-backup-for-drime'); ?></span>
                    <span>⏱️</span>
                </div>
                <div class="safevault-kpi-value" style="font-size:<?php echo $last_run !== '' ? '16px' : '20px'; ?>;">
                    <?php echo $formatted_last; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                </div>
                <div class="safevault-kpi-sub">
                    <?php echo $last_run !== '' ? esc_html__('Synced to Drime.cloud', 'safevault-cloud-backup-for-drime') : esc_html__('Awaiting first backup', 'safevault-cloud-backup-for-drime'); ?>
                </div>
            </div>

            <div class="safevault-kpi-card">
                <div class="safevault-kpi-header">
                    <span class="safevault-kpi-label"><?php esc_html_e('Next Scheduled Run', 'safevault-cloud-backup-for-drime'); ?></span>
                    <span>⏰</span>
                </div>
                <div class="safevault-kpi-value" style="font-size:18px;">
                    <?php echo esc_html($formatted_next); ?>
                </div>
                <div class="safevault-kpi-sub">
                    <?php
                    /* translators: %s: schedule label */
                    printf(esc_html__('Frequency: %s', 'safevault-cloud-backup-for-drime'), esc_html(self::get_schedule_label($sched)));
                    ?>
                </div>
            </div>
        </div>

        <div class="safevault-grid-cards">
            <div class="safevault-card" style="grid-column: span 2; border-top: 4px solid #0284c7;">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:12px;">
                    <h2 style="margin:0;">⚡ <?php esc_html_e('Automated Backup & Cron Diagnostics Center', 'safevault-cloud-backup-for-drime'); ?></h2>
                    <div>
                        <?php if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON): ?>
                            <span class="safevault-pill safevault-pill-success"><span class="safevault-live-dot"></span> <?php esc_html_e('Server Cron Mode (DISABLE_WP_CRON)', 'safevault-cloud-backup-for-drime'); ?></span>
                        <?php else: ?>
                            <span class="safevault-pill safevault-pill-warning">⚠️ <?php esc_html_e('WordPress Virtual Cron (Traffic Dependent)', 'safevault-cloud-backup-for-drime'); ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:14px; margin:16px 0;">
                    <div class="safevault-diag-box">
                        <div class="safevault-diag-label"><?php esc_html_e('Next Scheduled Run', 'safevault-cloud-backup-for-drime'); ?></div>
                        <div class="safevault-diag-val"><?php echo esc_html($formatted_next); ?></div>
                        <div style="font-size:12px; color:#0284c7; font-weight:600;">
                            ⏳ <?php esc_html_e('Countdown:', 'safevault-cloud-backup-for-drime'); ?>
                            <span id="safevault-cron-countdown" data-timestamp="<?php echo (int) $next_run; ?>">--:--:--</span>
                            <a href="#" id="safevault-sync-cron-btn" style="margin-left:8px; text-decoration:none; font-size:11px;">🔄 <?php esc_html_e('Sync Queue', 'safevault-cloud-backup-for-drime'); ?></a>
                        </div>
                        <div style="font-size:12px; color:#64748b; margin-top:4px;">
                            <?php echo esc_html(self::get_schedule_label($sched)); ?>
                        </div>
                    </div>

                    <div class="safevault-diag-box">
                        <div class="safevault-diag-label"><?php esc_html_e('Last Completed Automated Cron', 'safevault-cloud-backup-for-drime'); ?></div>
                        <?php
                        $last_cron_time   = (string) get_option('safevault_last_cron_time', '');
                        $last_cron_status = (string) get_option('safevault_last_cron_status', '');
                        $last_cron_size   = (int) get_option('safevault_last_cron_size', 0);
                        $last_cron_file   = (string) get_option('safevault_last_cron_file', '');
                        $last_cron_error  = (string) get_option('safevault_last_cron_error', '');
                        ?>
                        <?php if ($last_cron_time !== ''): ?>
                            <?php if ($last_cron_status === 'error'): ?>
                                <div style="font-size:14px; font-weight:600; color:#dc2626;">❌ <?php esc_html_e('Error in last cron run:', 'safevault-cloud-backup-for-drime'); ?></div>
                                <div style="font-size:12px; color:#b91c1c; word-break:break-word;"><code><?php echo esc_html($last_cron_error); ?></code></div>
                                <div style="font-size:11px; color:#64748b;">⏱️ <?php echo esc_html($last_cron_time); ?></div>
                            <?php else: ?>
                                <div style="font-size:15px; font-weight:600; color:#059669;">✅ <?php echo esc_html($last_cron_time); ?></div>
                                <div style="font-size:12px; color:#475569;">
                                    <?php
                                    /* translators: %s: formatted backup archive size wrapped in HTML strong tags. */
                                    printf(esc_html__('Size: %s', 'safevault-cloud-backup-for-drime'), '<strong>' . esc_html(size_format($last_cron_size)) . '</strong>');
                                    ?>
                                </div>
                                <div style="font-size:11px; color:#64748b; word-break:break-all;"><code><?php echo esc_html($last_cron_file); ?></code></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <div style="font-size:13px; color:#64748b; font-style:italic;"><?php esc_html_e('No automated cron runs completed yet.', 'safevault-cloud-backup-for-drime'); ?></div>
                        <?php endif; ?>
                    </div>

                    <div class="safevault-diag-box">
                        <div class="safevault-diag-label"><?php esc_html_e('Recommended Hosting Cron Command', 'safevault-cloud-backup-for-drime'); ?></div>
                        <code style="display:block; font-size:11px; padding:6px 8px; background:#fff; border:1px solid #cbd5e1; border-radius:4px; word-break:break-all; margin-bottom:6px;">
                            curl -s -L "<?php echo esc_url(site_url('wp-cron.php?doing_wp_cron')); ?>" >/dev/null 2>&1
                        </code>
                        <div style="font-size:11px; color:#64748b;">
                            <?php esc_html_e('Set your hosting cron every 5–15 minutes (*/5 * * * *) so WordPress runs queued jobs right on time.', 'safevault-cloud-backup-for-drime'); ?>
                        </div>
                    </div>
                </div>

                <div style="display:flex; gap:12px; align-items:center; flex-wrap:wrap; margin-top:12px; padding-top:12px; border-top:1px solid #f1f5f9;">
                    <button type="button" id="safevault-test-cron-btn" class="button button-primary">
                        ⚡ <?php esc_html_e('Simulate / Run Scheduled Backup Now', 'safevault-cloud-backup-for-drime'); ?>
                    </button>
                    <span style="font-size:12px; color:#64748b;"><?php esc_html_e('Runs the exact scheduled backup pipeline immediately and updates diagnostics.', 'safevault-cloud-backup-for-drime'); ?></span>
                </div>

                <?php $recent_logs = SafeVault_Logger::get_recent_file_logs(10); ?>
                <div style="margin-top:14px;">
                    <details style="background:#0f172a; color:#f8fafc; border-radius:6px; padding:10px 14px; font-family:monospace; font-size:11px;">
                        <summary style="cursor:pointer; color:#38bdf8; font-weight:600;">
                            📜 <?php esc_html_e('Server Cron Activity Log', 'safevault-cloud-backup-for-drime'); ?> (<?php echo (int) count($recent_logs); ?>)
                        </summary>
                        <div style="margin-top:8px; max-height:160px; overflow-y:auto; white-space:pre-wrap; line-height:1.5;">
                            <?php if (!empty($recent_logs)): ?>
                                <?php foreach ($recent_logs as $entry): ?>
                                    <div><?php echo esc_html($entry); ?></div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span style="color:#94a3b8;"><?php esc_html_e('No log entries recorded yet.', 'safevault-cloud-backup-for-drime'); ?></span>
                            <?php endif; ?>
                        </div>
                    </details>
                </div>
            </div>

            <div class="safevault-card">
                <h2>⚡ <?php esc_html_e('Quick Operations & Instant Backup', 'safevault-cloud-backup-for-drime'); ?></h2>
                <p><?php esc_html_e('Create an instant site snapshot (database + files) and upload it securely to Drime.cloud.', 'safevault-cloud-backup-for-drime'); ?></p>
                <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:14px; margin:16px 0; font-size:13px;">
                    <div style="display:flex; justify-content:space-between; margin-bottom:6px;">
                        <span style="color:#64748b;"><?php esc_html_e('Encryption:', 'safevault-cloud-backup-for-drime'); ?></span>
                        <strong><?php echo get_option('safevault_encrypt', 0) ? '🔒 AES-256-GCM' : esc_html__('Disabled', 'safevault-cloud-backup-for-drime'); ?></strong>
                    </div>
                    <div style="display:flex; justify-content:space-between;">
                        <span style="color:#64748b;"><?php esc_html_e('Destination:', 'safevault-cloud-backup-for-drime'); ?></span>
                        <strong>📁 <?php echo esc_html($folder_label); ?></strong>
                    </div>
                </div>
                <div class="safevault-actions-bar">
                    <button id="safevault-run-backup" class="button button-primary button-hero">▶ <?php esc_html_e('Run Backup Now', 'safevault-cloud-backup-for-drime'); ?></button>
                    <button id="safevault-test-connection" class="button button-hero">☁️ <?php esc_html_e('Test Cloud Connection', 'safevault-cloud-backup-for-drime'); ?></button>
                </div>
            </div>

            <div class="safevault-card">
                <h2>📥 <?php esc_html_e('Upload, Sandbox Test & Local Restore', 'safevault-cloud-backup-for-drime'); ?></h2>
                <p><?php esc_html_e('Upload a local .zip or .enc archive to verify its integrity in a safe sandbox or restore your site:', 'safevault-cloud-backup-for-drime'); ?></p>
                <form id="safevault-upload-restore-form" enctype="multipart/form-data">
                    <p><input type="file" id="safevault-file" accept=".zip,.enc" required style="max-width:100%;" /></p>
                    <p><input type="password" id="safevault-upload-pwd" class="regular-text" placeholder="<?php esc_attr_e('Decryption password (if encrypted with AES-256-GCM)', 'safevault-cloud-backup-for-drime'); ?>" /></p>
                    <p style="display:flex; gap:10px; flex-wrap:wrap;">
                        <button type="submit" id="safevault-upload-btn" class="button button-primary">📥 <?php esc_html_e('Upload & Restore Site', 'safevault-cloud-backup-for-drime'); ?></button>
                        <button type="button" id="safevault-sandbox-test-btn" class="button button-secondary">🧪 <?php esc_html_e('Sandbox Integrity Test', 'safevault-cloud-backup-for-drime'); ?></button>
                    </p>
                </form>
            </div>
        </div>
        <?php
    }

    public static function verify_history_presence(bool $purge_missing = false): array {
        $history = get_option('safevault_history', []);
        if (!is_array($history) || empty($history)) {
            return [
                'total'         => 0,
                'present_count' => 0,
                'missing_count' => 0,
                'missing_files' => [],
                'history'       => [],
                'purged'        => 0,
            ];
        }

        $api          = new SafeVault_API();
        $remote_files = $api->list_remote_backup_files();

        $remote_ids   = [];
        $remote_names = [];
        foreach ($remote_files as $rf) {
            if (!empty($rf['id'])) {
                $remote_ids[(int) $rf['id']] = true;
            }
            $rf_name = $rf['name'] ?? ($rf['clientName'] ?? ($rf['file_name'] ?? ''));
            if ($rf_name !== '') {
                $remote_names[strtolower(trim((string) $rf_name))] = (int) ($rf['id'] ?? 0);
            }
        }

        $present_count   = 0;
        $missing_count   = 0;
        $missing_files   = [];
        $updated_history = [];

        foreach ($history as $h) {
            $name       = (string) ($h['name'] ?? '');
            $remote_id  = (string) ($h['remote_id'] ?? '');
            $name_low   = strtolower(trim($name));
            $is_present = false;

            if (is_numeric($remote_id) && isset($remote_ids[(int) $remote_id])) {
                $is_present = true;
            }
            if (!$is_present && isset($remote_names[$name_low])) {
                $is_present = true;
                if ($remote_id === '' || !is_numeric($remote_id)) {
                    $h['remote_id'] = (string) $remote_names[$name_low];
                }
            }
            if (!$is_present && $remote_id !== '' && is_numeric($remote_id)) {
                $check = $api->get_file_entry($remote_id);
                if (!is_wp_error($check) && is_array($check) && !empty($check['id'])) {
                    $is_present = true;
                }
            }
            if (!$is_present && $name !== '') {
                $found = $api->find_file_by_name($name);
                if (!empty($found['id'])) {
                    $is_present     = true;
                    $h['remote_id'] = (string) $found['id'];
                }
            }

            $h['status']        = $is_present ? 'present' : 'missing';
            $h['last_verified'] = current_time('mysql');

            if ($is_present) {
                $present_count++;
                $updated_history[] = $h;
            } else {
                $missing_count++;
                $missing_files[] = $name;
                if (!$purge_missing) {
                    $updated_history[] = $h;
                }
            }
        }

        update_option('safevault_history', $updated_history);
        update_option('safevault_history_last_verified', current_time('d/m/Y H:i'));
        do_action('safevault_history_verified', $present_count, $missing_count, $purge_missing);

        return [
            'total'         => count($history),
            'present_count' => $present_count,
            'missing_count' => $missing_count,
            'missing_files' => $missing_files,
            'history'       => $updated_history,
            'purged'        => $purge_missing ? $missing_count : 0,
        ];
    }

    private function tab_history(array $history): void {
        $last_verified = (string) get_option('safevault_history_last_verified', '');
        ?>
        <div class="safevault-card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
                <div>
                    <h2 style="margin:0;">📦 <?php
                        /* translators: %d: number of stored cloud backups. */
                        printf(esc_html__('Stored Cloud Backups (%d)', 'safevault-cloud-backup-for-drime'), count($history));
                    ?></h2>
                    <p style="margin:4px 0 0; color:#64748b; font-size:13px;">
                        <?php esc_html_e('Verify real cloud presence on Drime.cloud, restore your site in 1 click, or remove deleted entries.', 'safevault-cloud-backup-for-drime'); ?>
                        <?php if ($last_verified !== ''): ?>
                            <br /><small style="color:#0284c7;">🕒 <?php
                                /* translators: %s: formatted date and time of the last cloud verification. */
                                printf(esc_html__('Last verified: %s', 'safevault-cloud-backup-for-drime'), esc_html($last_verified));
                            ?></small>
                        <?php endif; ?>
                    </p>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" id="safevault-verify-files-btn" class="button button-primary">
                        🔍 <?php esc_html_e('Check Cloud Files Presence', 'safevault-cloud-backup-for-drime'); ?>
                    </button>
                    <button type="button" id="safevault-prune-missing-btn" class="button button-secondary" style="color:#b91c1c;">
                        🧹 <?php esc_html_e('Clean Missing Files', 'safevault-cloud-backup-for-drime'); ?>
                    </button>
                </div>
            </div>

            <div id="safevault-verify-results-notice" style="display:none; margin-bottom:16px;"></div>

            <?php if (empty($history)): ?>
                <p><?php esc_html_e('No backups recorded yet. Run your first backup from the Dashboard.', 'safevault-cloud-backup-for-drime'); ?></p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped" id="safevault-history-table">
                    <thead><tr>
                        <th><?php esc_html_e('Archive Name', 'safevault-cloud-backup-for-drime'); ?></th>
                        <th><?php esc_html_e('Date & Time', 'safevault-cloud-backup-for-drime'); ?></th>
                        <th><?php esc_html_e('Size', 'safevault-cloud-backup-for-drime'); ?></th>
                        <th><?php esc_html_e('Encrypted', 'safevault-cloud-backup-for-drime'); ?></th>
                        <th><?php esc_html_e('Tag', 'safevault-cloud-backup-for-drime'); ?></th>
                        <th><?php esc_html_e('Cloud Status', 'safevault-cloud-backup-for-drime'); ?></th>
                        <th style="min-width:220px;"><?php esc_html_e('Actions', 'safevault-cloud-backup-for-drime'); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($history as $h): ?>
                        <tr>
                            <td><strong><?php echo esc_html($h['name'] ?? ''); ?></strong></td>
                            <td><?php echo esc_html($h['time'] ?? ''); ?></td>
                            <td><?php echo esc_html(size_format((int) ($h['size'] ?? 0))); ?></td>
                            <td><?php echo !empty($h['encrypted']) ? '🔒 AES-256' : '—'; ?></td>
                            <td><span class="safevault-pill safevault-pill-info"><?php echo esc_html($h['tag'] ?? 'Standard'); ?></span></td>
                            <td>
                                <?php
                                $status = $h['status'] ?? '';
                                if ($status === 'present') {
                                    echo '<span class="safevault-pill safevault-pill-success">✔ ' . esc_html__('Present', 'safevault-cloud-backup-for-drime') . '</span>';
                                } elseif ($status === 'missing') {
                                    echo '<span class="safevault-pill safevault-pill-error">❌ ' . esc_html__('Missing', 'safevault-cloud-backup-for-drime') . '</span>';
                                } else {
                                    echo '<span class="safevault-pill">⚪ ' . esc_html__('Unverified', 'safevault-cloud-backup-for-drime') . '</span>';
                                }
                                ?>
                            </td>
                            <td>
                                <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                    <?php if (($h['status'] ?? '') !== 'missing'): ?>
                                        <button class="button button-primary safevault-restore-btn"
                                                data-id="<?php echo esc_attr($h['remote_id'] ?? ''); ?>"
                                                data-name="<?php echo esc_attr($h['name'] ?? ''); ?>"
                                                data-encrypted="<?php echo !empty($h['encrypted']) ? '1' : '0'; ?>">
                                            <?php esc_html_e('1-Click Restore', 'safevault-cloud-backup-for-drime'); ?>
                                        </button>
                                        <?php do_action('safevault_history_row_actions', $h); ?>
                                    <?php else: ?>
                                        <span style="font-size:11px; color:#dc2626; font-style:italic;"><?php esc_html_e('Deleted from cloud', 'safevault-cloud-backup-for-drime'); ?></span>
                                    <?php endif; ?>

                                    <button type="button" class="button safevault-delete-backup-btn"
                                            data-id="<?php echo esc_attr($h['remote_id'] ?? ''); ?>"
                                            data-name="<?php echo esc_attr($h['name'] ?? ''); ?>"
                                            style="color:#b91c1c; border-color:#fca5a5;">
                                        🗑️ <?php esc_html_e('Delete', 'safevault-cloud-backup-for-drime'); ?>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    private function tab_settings(): void {
        $schedule     = (string) get_option('safevault_schedule', 'safevault_weekly');
        $backup_time  = (string) get_option('safevault_backup_time', '03:00');
        $max_ret      = (int) apply_filters('safevault_max_retention', 10);
        $folder_id    = (string) get_option('safevault_folder_id', '');
        $sched_groups = (array) apply_filters('safevault_schedule_options', [
            [
                'label'   => '',
                'options' => [
                    'never'            => __('Disabled / Manual Only', 'safevault-cloud-backup-for-drime'),
                    'safevault_daily'  => __('Daily (Once a day)', 'safevault-cloud-backup-for-drime'),
                    'safevault_weekly' => __('Weekly', 'safevault-cloud-backup-for-drime'),
                ],
            ],
        ]);
        ?>
        <div class="safevault-card">
            <h2>⚙️ <?php esc_html_e('Plugin Configuration', 'safevault-cloud-backup-for-drime'); ?></h2>
            <form method="post" action="options.php">
                <?php settings_fields('safevault_settings_group'); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="safevault_ui_language"><?php esc_html_e('Interface Language', 'safevault-cloud-backup-for-drime'); ?></label></th>
                        <td>
                            <select id="safevault_ui_language" name="safevault_ui_language" style="min-width:260px;">
                                <option value="auto" <?php selected(get_option('safevault_ui_language', 'auto'), 'auto'); ?>><?php esc_html_e('Auto (Follow WordPress Language)', 'safevault-cloud-backup-for-drime'); ?></option>
                                <option value="en_US" <?php selected(get_option('safevault_ui_language', 'auto'), 'en_US'); ?>>English (en_US)</option>
                                <option value="it_IT" <?php selected(get_option('safevault_ui_language', 'auto'), 'it_IT'); ?>>Italiano (it_IT)</option>
                                <option value="es_ES" <?php selected(get_option('safevault_ui_language', 'auto'), 'es_ES'); ?>>Español (es_ES)</option>
                                <option value="fr_FR" <?php selected(get_option('safevault_ui_language', 'auto'), 'fr_FR'); ?>>Français (fr_FR)</option>
                                <option value="de_DE" <?php selected(get_option('safevault_ui_language', 'auto'), 'de_DE'); ?>>Deutsch (de_DE)</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="safevault_token"><?php esc_html_e('Drime.cloud API Token', 'safevault-cloud-backup-for-drime'); ?></label></th>
                        <td>
                            <?php if (defined('SAFEVAULT_DRIME_TOKEN')): ?>
                                <p class="description" style="color:#059669;">✅ <?php esc_html_e('Token defined via SAFEVAULT_DRIME_TOKEN constant in wp-config.php.', 'safevault-cloud-backup-for-drime'); ?></p>
                            <?php else: ?>
                                <input type="password" id="safevault_token" name="safevault_token" value="<?php echo esc_attr((string) get_option('safevault_token', '')); ?>" class="regular-text" />
                                <p class="description">
                                    <?php
                                    /* translators: %s: HTML link to register a Drime.cloud account. */
                                    printf(esc_html__('Generate an API key in Drime.cloud Settings -> Developers. Need an account? %s', 'safevault-cloud-backup-for-drime'), '<a href="https://app.drime.cloud/register" target="_blank" rel="noopener noreferrer">' . esc_html__('Register on Drime.cloud', 'safevault-cloud-backup-for-drime') . '</a>');
                                    ?>
                                </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="safevault_endpoint"><?php esc_html_e('Drime API Endpoint', 'safevault-cloud-backup-for-drime'); ?></label></th>
                        <td>
                            <input type="url" id="safevault_endpoint" name="safevault_endpoint" value="<?php echo esc_attr((string) get_option('safevault_endpoint', 'https://app.drime.cloud/api/v1')); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th><label for="safevault_folder_name"><?php esc_html_e('Destination Folder', 'safevault-cloud-backup-for-drime'); ?></label></th>
                        <td>
                            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                <input type="text" id="safevault_folder_name" name="safevault_folder_name" value="<?php echo esc_attr((string) get_option('safevault_folder_name', '')); ?>" class="regular-text" placeholder="<?php esc_attr_e('e.g. WordPress Backups (empty = root)', 'safevault-cloud-backup-for-drime'); ?>" />
                                <button type="button" id="safevault-browse-folders-btn" class="button button-secondary">📁 <?php esc_html_e('Browse Folders', 'safevault-cloud-backup-for-drime'); ?></button>
                                <select id="safevault-folder-select" style="display:none; max-width:260px;"></select>
                            </div>
                            <p class="description" id="safevault-folder-id-badge">
                                <?php if ($folder_id !== ''): ?>
                                    <span class="safevault-pill safevault-pill-info">📁 <?php
                                        /* translators: %s: numeric Drime.cloud folder ID wrapped in HTML code tags. */
                                        printf(esc_html__('Resolved Folder ID: %s', 'safevault-cloud-backup-for-drime'), '<code>' . esc_html($folder_id) . '</code>');
                                    ?></span>
                                <?php else: ?>
                                    <span class="safevault-pill">📁 <?php esc_html_e('Destination: Root Directory', 'safevault-cloud-backup-for-drime'); ?></span>
                                <?php endif; ?>
                            </p>
                            <input type="hidden" id="safevault_folder_id" name="safevault_folder_id" value="<?php echo esc_attr($folder_id); ?>" />
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e('Backup Content & Encryption', 'safevault-cloud-backup-for-drime'); ?></th>
                        <td>
                            <label><input type="checkbox" name="safevault_include_db" value="1" <?php checked(get_option('safevault_include_db', 1), 1); ?> /> <?php esc_html_e('Database SQL Dump', 'safevault-cloud-backup-for-drime'); ?></label><br />
                            <label><input type="checkbox" name="safevault_include_files" value="1" <?php checked(get_option('safevault_include_files', 1), 1); ?> /> <?php esc_html_e('WordPress & Content Files', 'safevault-cloud-backup-for-drime'); ?></label><br />
                            <label><input type="checkbox" name="safevault_encrypt" value="1" <?php checked(get_option('safevault_encrypt', 0), 1); ?> /> <?php esc_html_e('Enable Zero-Knowledge AES-256-GCM Encryption', 'safevault-cloud-backup-for-drime'); ?></label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="safevault_encryption_password"><?php esc_html_e('Encryption Password', 'safevault-cloud-backup-for-drime'); ?></label></th>
                        <td>
                            <input type="password" id="safevault_encryption_password" name="safevault_encryption_password" value="<?php echo esc_attr((string) get_option('safevault_encryption_password', '')); ?>" class="regular-text" />
                            <p class="description"><?php esc_html_e('Never transmitted externally. Encrypted archives cannot be restored without this password.', 'safevault-cloud-backup-for-drime'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="safevault_schedule"><?php esc_html_e('Backup Schedule', 'safevault-cloud-backup-for-drime'); ?></label></th>
                        <td>
                            <select id="safevault_schedule" name="safevault_schedule" style="min-width:300px;">
                                <?php foreach ($sched_groups as $group): ?>
                                    <?php if (!empty($group['label'])): ?>
                                        <optgroup label="<?php echo esc_attr($group['label']); ?>">
                                    <?php endif; ?>
                                    <?php foreach ($group['options'] as $val => $label): ?>
                                        <option value="<?php echo esc_attr($val); ?>" <?php selected($schedule, $val); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                    <?php if (!empty($group['label'])): ?>
                                        </optgroup>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <?php do_action('safevault_settings_after_schedule', $schedule); ?>
                    <tr id="safevault-row-backup-time" style="<?php echo in_array($schedule, ['safevault_daily', 'safevault_weekly'], true) ? '' : 'display:none;'; ?>">
                        <th><label for="safevault_backup_time"><?php esc_html_e('Daily / Weekly Run Time', 'safevault-cloud-backup-for-drime'); ?></label></th>
                        <td>
                            <input type="time" id="safevault_backup_time" name="safevault_backup_time" value="<?php echo esc_attr($backup_time); ?>" style="max-width:140px;" />
                            <p class="description">
                                <?php
                                /* translators: 1: site timezone name wrapped in HTML strong tags, 2: current local site time wrapped in HTML strong tags. */
                                printf(esc_html__('Site timezone: %1$s (current time: %2$s).', 'safevault-cloud-backup-for-drime'), '<strong>' . esc_html(wp_timezone_string()) . '</strong>', '<strong>' . esc_html(current_time('H:i')) . '</strong>');
                                ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="safevault_retention"><?php esc_html_e('Retention Limit (Max Backups)', 'safevault-cloud-backup-for-drime'); ?></label></th>
                        <td>
                            <input type="number" id="safevault_retention" name="safevault_retention" value="<?php echo esc_attr((string) get_option('safevault_retention', 5)); ?>" min="1" max="<?php echo (int) $max_ret; ?>" />
                            <p class="description">
                                <?php
                                /* translators: %d: maximum number of retained backups. */
                                printf(esc_html__('Automatically rotates old backups in cloud storage (max %d).', 'safevault-cloud-backup-for-drime'), (int) $max_ret);
                                ?>
                            </p>
                        </td>
                    </tr>
                    <?php do_action('safevault_settings_extra_rows'); ?>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    private function tab_storage_guide(): void {
        ?>
        <div class="safevault-card">
            <h2>☁️ <?php esc_html_e('Connecting Drime.cloud External Storage', 'safevault-cloud-backup-for-drime'); ?></h2>
            <p><?php esc_html_e('SafeVault Cloud Backup is developed independently by WpMaintenance and uses your own Drime.cloud account as remote backup destination.', 'safevault-cloud-backup-for-drime'); ?></p>
            <ol style="line-height:1.8; color:#334155;">
                <li><?php esc_html_e('Sign in or create an account on Drime.cloud.', 'safevault-cloud-backup-for-drime'); ?></li>
                <li><?php esc_html_e('Open Settings -> Developers in your Drime dashboard and generate a personal API token.', 'safevault-cloud-backup-for-drime'); ?></li>
                <li><?php esc_html_e('Paste the token into SafeVault Settings, specify a destination folder (optional), and save.', 'safevault-cloud-backup-for-drime'); ?></li>
            </ol>
            <p style="margin-top:16px;">
                <a href="https://app.drime.cloud/register" target="_blank" rel="noopener noreferrer" class="button button-primary">
                    🚀 <?php esc_html_e('Open Drime.cloud', 'safevault-cloud-backup-for-drime'); ?>
                </a>
                <?php if (apply_filters('safevault_show_sponsor_links', false)): ?>
                    <a href="https://github.com/sponsors/wpmaintenance" target="_blank" rel="noopener noreferrer" class="button button-secondary" style="margin-left:8px;">
                        ❤️ <?php esc_html_e('Support SafeVault on GitHub Sponsors', 'safevault-cloud-backup-for-drime'); ?>
                    </a>
                <?php endif; ?>
            </p>
        </div>
        <?php
    }

    private function tab_setup_service(): void {
        $service_url = (string) apply_filters('safevault_setup_service_url', 'https://payhip.com/b/AIqGK');
        ?>
        <div class="safevault-card">
            <h2>🛠️ <?php esc_html_e('Done-For-You Setup & Hosting Cron Service', 'safevault-cloud-backup-for-drime'); ?></h2>
            <p><?php esc_html_e('SafeVault Cloud Backup already includes all core backup, AES-256-GCM encryption, and 1-click restore features for free. If you prefer a technician to configure everything for you safely, you can book our optional one-time setup service.', 'safevault-cloud-backup-for-drime'); ?></p>
            <ul style="line-height:1.8; color:#334155; list-style:disc; padding-left:20px;">
                <li><?php esc_html_e('Full connection of your Drime.cloud API key and dedicated remote folder.', 'safevault-cloud-backup-for-drime'); ?></li>
                <li><?php esc_html_e('Server-level Cron job setup on your hosting panel so scheduled backups run reliably on time.', 'safevault-cloud-backup-for-drime'); ?></li>
                <li><?php esc_html_e('Initial encrypted full backup test and sandbox integrity verification check.', 'safevault-cloud-backup-for-drime'); ?></li>
            </ul>
            <p style="margin-top:16px;">
                <a href="<?php echo esc_url($service_url); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary">
                    🚀 <?php esc_html_e('Book Configuration Service on Payhip', 'safevault-cloud-backup-for-drime'); ?>
                </a>
            </p>
        </div>
        <?php
    }

    /* -------------------------------------------------------------------------
     * AJAX Handlers
     * ------------------------------------------------------------------------- */

    public function ajax_run_backup(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $backup = new SafeVault_Backup();
        $ok     = $backup->run('manual');

        wp_send_json_success([
            'success'   => $ok,
            'remote_id' => $backup->get_last_remote_id(),
            'log'       => $backup->get_log(),
        ]);
    }

    public function ajax_run_cron_now(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $backup = new SafeVault_Backup();
        $ok     = $backup->run('scheduled');

        wp_send_json_success([
            'success'   => $ok,
            'remote_id' => $backup->get_last_remote_id(),
            'log'       => $backup->get_log(),
        ]);
    }

    public function ajax_reschedule_cron(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        self::reschedule_cron();
        $next_run = wp_next_scheduled('safevault_cron');

        wp_send_json_success([
            'next_run'  => (int) $next_run,
            'formatted' => $next_run ? get_date_from_gmt(gmdate('Y-m-d H:i:s', $next_run), 'd/m/Y H:i') : __('Disabled', 'safevault-cloud-backup-for-drime'),
        ]);
    }

    public function ajax_test_connection(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $api = new SafeVault_API();
        $res = $api->test_connection();

        if (is_wp_error($res)) {
            wp_send_json_error($res->get_error_message());
        }
        wp_send_json_success($res);
    }

    public function ajax_list_folders(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $api     = new SafeVault_API();
        $folders = $api->list_folders();

        if (is_wp_error($folders)) {
            wp_send_json_error($folders->get_error_message());
        }
        wp_send_json_success($folders);
    }

    public function ajax_restore(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $remote_id = sanitize_text_field(wp_unslash($_POST['remote_id'] ?? ''));
        $filename  = sanitize_text_field(wp_unslash($_POST['filename'] ?? ''));
        $password  = sanitize_text_field(wp_unslash($_POST['password'] ?? ''));
        $encrypted = !empty($_POST['encrypted']);
        $zero_loss = !empty($_POST['zero_loss']);

        if ($remote_id === '' && $filename === '') {
            wp_send_json_error(__('Missing backup identifier.', 'safevault-cloud-backup-for-drime'));
        }

        $restore = new SafeVault_Restore();
        $ok      = $restore->restore($remote_id ?: $filename, [
            'filename'  => $filename,
            'password'  => $password,
            'encrypted' => $encrypted,
            'zero_loss' => $zero_loss,
        ]);

        wp_send_json_success([
            'success' => $ok,
            'log'     => $restore->get_log(),
        ]);
    }

    public function ajax_restore_upload(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $validated = $this->validate_uploaded_archive();
        if (is_wp_error($validated)) {
            wp_send_json_error($validated->get_error_message());
        }

        $password = sanitize_text_field(wp_unslash($_POST['password'] ?? ''));
        $restore  = new SafeVault_Restore();
        $ok       = $restore->restore($validated['tmp_name'], [
            'is_local'  => true,
            'filename'  => $validated['name'],
            'password'  => $password,
            'zero_loss' => !empty($_POST['zero_loss']),
        ]);

        wp_send_json_success([
            'success' => $ok,
            'log'     => $restore->get_log(),
        ]);
    }

    public function ajax_dry_run(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $validated = $this->validate_uploaded_archive();
        if (is_wp_error($validated)) {
            wp_send_json_error($validated->get_error_message());
        }

        $password = sanitize_text_field(wp_unslash($_POST['password'] ?? ''));
        $res      = SafeVault_Staging::test_dry_run($validated['tmp_name'], $password);
        if ($res['success']) {
            wp_send_json_success($res);
        }
        wp_send_json_error($res['error']);
    }

    private function validate_uploaded_archive(): array|WP_Error {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (empty($_FILES['backup_file']) || !is_array($_FILES['backup_file'])) {
            return new WP_Error('no_file', __('No file was uploaded.', 'safevault-cloud-backup-for-drime'));
        }
        $error = isset($_FILES['backup_file']['error']) ? absint($_FILES['backup_file']['error']) : UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            return new WP_Error('upload_err', __('File upload failed.', 'safevault-cloud-backup-for-drime'));
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Temporary upload path checked via is_uploaded_file().
        $tmp_name = isset($_FILES['backup_file']['tmp_name']) ? (string) $_FILES['backup_file']['tmp_name'] : '';
        $name     = isset($_FILES['backup_file']['name']) ? sanitize_file_name(wp_unslash((string) $_FILES['backup_file']['name'])) : '';
        if ($tmp_name === '' || !is_uploaded_file($tmp_name)) {
            return new WP_Error('invalid_upload', __('Invalid uploaded file.', 'safevault-cloud-backup-for-drime'));
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['zip', 'enc'], true)) {
            return new WP_Error('invalid_ext', __('Only .zip or .enc backup archives are allowed.', 'safevault-cloud-backup-for-drime'));
        }
        return ['tmp_name' => $tmp_name, 'name' => $name];
    }

    public function ajax_verify_files(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $res = self::verify_history_presence(!empty($_POST['purge_missing']));
        wp_send_json_success([
            'message'       => sprintf(
                /* translators: 1: number of confirmed backups in cloud, 2: number of missing backups. */
                __('Verification completed: %1$d confirmed in cloud, %2$d missing.', 'safevault-cloud-backup-for-drime'),
                $res['present_count'],
                $res['missing_count']
            ),
            'present_count' => $res['present_count'],
            'missing_count' => $res['missing_count'],
            'missing_files' => $res['missing_files'],
        ]);
    }

    public function ajax_prune_missing(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $res = self::verify_history_presence(true);
        wp_send_json_success([
            /* translators: %d: number of missing backup records removed. */
            'message' => sprintf(__('Cleanup completed: %d missing record(s) removed.', 'safevault-cloud-backup-for-drime'), $res['purged']),
            'purged'  => $res['purged'],
        ]);
    }

    public function ajax_delete_backup(): void {
        check_ajax_referer('safevault_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Insufficient permissions.', 'safevault-cloud-backup-for-drime'));
        }

        $filename  = sanitize_text_field(wp_unslash($_POST['filename'] ?? ''));
        $remote_id = sanitize_text_field(wp_unslash($_POST['remote_id'] ?? ''));

        if ($filename === '' && $remote_id === '') {
            wp_send_json_error(__('Missing backup identifier.', 'safevault-cloud-backup-for-drime'));
        }

        $api = new SafeVault_API();
        if ($remote_id !== '') {
            $api->delete_file($remote_id);
        } elseif ($filename !== '') {
            $found = $api->find_file_by_name($filename);
            if (!empty($found['id'])) {
                $api->delete_file((string) $found['id']);
            }
        }

        $history = get_option('safevault_history', []);
        $updated = [];
        foreach ((array) $history as $h) {
            $match_name = ($filename !== '' && strcasecmp((string) ($h['name'] ?? ''), $filename) === 0);
            $match_id   = ($remote_id !== '' && !empty($h['remote_id']) && (string) $h['remote_id'] === $remote_id);
            if ($match_name || $match_id) {
                continue;
            }
            $updated[] = $h;
        }
        update_option('safevault_history', $updated);
        do_action('safevault_backup_deleted', $filename, $remote_id);

        wp_send_json_success([
            'message' => __('Backup removed from cloud storage and local history.', 'safevault-cloud-backup-for-drime'),
            'total'   => count($updated),
        ]);
    }
}
