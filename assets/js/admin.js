/**
 * SafeVault Cloud Backup for Drime - Admin Scripts
 */
jQuery(function ($) {
    'use strict';

    var $statusBox = $('#safevault-status-box');
    var $status    = $('#safevault-status');
    var i18n       = (window.SafeVaultAdmin && window.SafeVaultAdmin.i18n) ? window.SafeVaultAdmin.i18n : {};
    var ajaxUrl    = (window.SafeVaultAdmin && window.SafeVaultAdmin.ajax_url) ? window.SafeVaultAdmin.ajax_url : '';
    var nonce      = (window.SafeVaultAdmin && window.SafeVaultAdmin.nonce) ? window.SafeVaultAdmin.nonce : '';

    function escHtml(str) {
        return $('<div/>').text(String(str == null ? '' : str)).html();
    }

    function showLog(html) {
        $statusBox.show();
        $status.html(html);
        $('html, body').animate({
            scrollTop: $statusBox.offset().top - 40
        }, 300);
    }

    // 1. Run Backup
    $('#safevault-run-backup').on('click', function () {
        var $btn = $(this);
        $btn.prop('disabled', true).text('⏳ ' + i18n.running);
        showLog('<p><strong>' + escHtml(i18n.running) + '</strong></p>');

        $.post(ajaxUrl, { action: 'safevault_run_backup', nonce: nonce })
        .done(function (res) {
            if (res.success && res.data) {
                var lines = (res.data.log || []).map(escHtml).join('\n');
                showLog('<pre class="safevault-log">' + lines + '</pre>');
                setTimeout(function () { location.reload(); }, 2500);
            } else {
                showLog('<div class="notice notice-error"><p>' + escHtml(res.data || i18n.error) + '</p></div>');
            }
        })
        .fail(function () {
            showLog('<div class="notice notice-error"><p>' + escHtml(i18n.commError) + '</p></div>');
        })
        .always(function () {
            $btn.prop('disabled', false).text('▶ ' + i18n.runBtn);
        });
    });

    // 2. Test Connection
    $('#safevault-test-connection').on('click', function () {
        var $btn = $(this);
        $btn.prop('disabled', true).text('⏳ ' + i18n.testingConn);
        showLog('<p>' + escHtml(i18n.testingConn) + '</p>');

        $.post(ajaxUrl, { action: 'safevault_test_connection', nonce: nonce })
        .done(function (res) {
            if (res.success) {
                showLog('<div class="notice notice-success"><p><strong>✔ ' + escHtml(i18n.connectionOk) + '</strong></p></div>');
            } else {
                showLog('<div class="notice notice-error"><p><strong>❌ ' + escHtml(i18n.error) + ':</strong> ' + escHtml(res.data) + '</p></div>');
            }
        })
        .fail(function () {
            showLog('<div class="notice notice-error"><p>' + escHtml(i18n.commError) + '</p></div>');
        })
        .always(function () {
            $btn.prop('disabled', false).text('☁️ ' + i18n.testConnBtn);
        });
    });

    // 3. 1-Click Cloud Restore
    $(document).on('click', '.safevault-restore-btn', function () {
        var id          = $(this).data('id');
        var name        = $(this).data('name') || '';
        var isEncrypted = $(this).data('encrypted') == '1';
        var zeroLoss    = $(this).data('zeroloss') == '1' ? 1 : 0;
        var password    = '';

        if (isEncrypted) {
            var pwd = prompt(i18n.enterDecryptPwd);
            if (pwd === null) { return; }
            password = pwd;
        }

        if (!confirm(i18n.confirmRestore)) { return; }

        showLog('<p><strong>' + escHtml(i18n.restoring) + '</strong></p>');

        $.post(ajaxUrl, {
            action: 'safevault_restore',
            nonce: nonce,
            remote_id: id,
            filename: name,
            encrypted: isEncrypted ? 1 : 0,
            password: password,
            zero_loss: zeroLoss
        })
        .done(function (res) {
            if (res.success && res.data) {
                var lines = (res.data.log || []).map(escHtml).join('\n');
                showLog('<pre class="safevault-log">' + lines + '</pre>');
                setTimeout(function () { location.reload(); }, 3000);
            } else {
                showLog('<div class="notice notice-error"><p>' + escHtml(res.data || i18n.error) + '</p></div>');
            }
        });
    });

    // 4. Local Upload & Restore
    $('#safevault-upload-restore-form').on('submit', function (e) {
        e.preventDefault();
        var fileInput = document.getElementById('safevault-file');
        if (!fileInput || !fileInput.files.length) {
            alert(i18n.selectArchive);
            return;
        }
        if (!confirm(i18n.confirmRestore)) { return; }

        var $btn = $('#safevault-upload-btn');
        $btn.prop('disabled', true).text('⏳ ' + i18n.restoring);
        showLog('<p><strong>' + escHtml(i18n.restoring) + '</strong></p>');

        var formData = new FormData();
        formData.append('action', 'safevault_restore_upload');
        formData.append('nonce', nonce);
        formData.append('backup_file', fileInput.files[0]);
        formData.append('password', $('#safevault-upload-pwd').val() || '');

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            timeout: 0
        })
        .done(function (res) {
            if (res.success && res.data) {
                var lines = (res.data.log || []).map(escHtml).join('\n');
                showLog('<pre class="safevault-log">' + lines + '</pre>');
                setTimeout(function () { location.reload(); }, 3500);
            } else {
                showLog('<div class="notice notice-error"><p>' + escHtml(res.data || i18n.error) + '</p></div>');
            }
        })
        .fail(function () {
            showLog('<div class="notice notice-error"><p>' + escHtml(i18n.commError) + '</p></div>');
        })
        .always(function () {
            $btn.prop('disabled', false).text('📥 ' + i18n.uploadBtn);
        });
    });

    // 5. Sandbox Dry-Run Test
    $('#safevault-sandbox-test-btn').on('click', function () {
        var fileInput = document.getElementById('safevault-file');
        if (!fileInput || !fileInput.files.length) {
            alert(i18n.selectArchive);
            return;
        }

        var $btn = $(this);
        $btn.prop('disabled', true).text('⏳ ' + i18n.dryRunTesting);
        showLog('<p><strong>' + escHtml(i18n.dryRunTesting) + '</strong></p>');

        var formData = new FormData();
        formData.append('action', 'safevault_dry_run');
        formData.append('nonce', nonce);
        formData.append('backup_file', fileInput.files[0]);
        formData.append('password', $('#safevault-upload-pwd').val() || '');

        $.ajax({
            url: ajaxUrl,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            timeout: 0
        })
        .done(function (res) {
            if (res.success && res.data) {
                showLog('<div class="notice notice-success"><p><strong>✔ ' + escHtml(res.data.message) + '</strong></p></div>');
            } else {
                showLog('<div class="notice notice-error"><p>❌ ' + escHtml(res.data || i18n.error) + '</p></div>');
            }
        })
        .always(function () {
            $btn.prop('disabled', false).text('🧪 ' + i18n.dryRunBtn);
        });
    });

    // 6. Browse Drime.cloud Folders
    $('#safevault-browse-folders-btn').on('click', function () {
        var $btn    = $(this);
        var $select = $('#safevault-folder-select');
        $btn.prop('disabled', true).text('⏳ ' + i18n.loadingFolders);

        $.post(ajaxUrl, { action: 'safevault_list_folders', nonce: nonce })
        .done(function (res) {
            if (res.success) {
                $select.empty();
                $select.append('<option value="">' + escHtml(i18n.selectFolder) + '</option>');
                $select.append('<option value="__root__">📁 / ' + escHtml(i18n.rootFolder) + '</option>');
                if (res.data && res.data.length > 0) {
                    $.each(res.data, function (i, f) {
                        var $opt = $('<option/>').val(f.name).attr('data-id', f.id).text('📁 ' + f.name + ' (ID: ' + f.id + ')');
                        $select.append($opt);
                    });
                } else {
                    $select.append($('<option disabled/>').text(i18n.noFoldersFound));
                }
                $select.show().focus();
            } else {
                alert(res.data || i18n.error);
            }
        })
        .fail(function () {
            alert(i18n.commError);
        })
        .always(function () {
            $btn.prop('disabled', false).text('📁 ' + i18n.browseFolders);
        });
    });

    $('#safevault-folder-select').on('change', function () {
        var val    = $(this).val();
        var $badge = $('#safevault-folder-id-badge');
        if (val === '__root__') {
            $('#safevault_folder_name').val('');
            $('#safevault_folder_id').val('');
            $badge.html('<span class="safevault-pill">📁 ' + escHtml(i18n.rootFolder) + '</span>');
        } else if (val) {
            var fid = $(this).find('option:selected').data('id') || '';
            $('#safevault_folder_name').val(val);
            $('#safevault_folder_id').val(fid);
            $badge.html('<span class="safevault-pill safevault-pill-info">📁 ID: <code>' + escHtml(fid) + '</code></span>');
        }
    });

    // 7. Cron Countdown Timer & Sync
    var $cronCountdown = $('#safevault-cron-countdown');
    if ($cronCountdown.length) {
        var targetTs = parseInt($cronCountdown.data('timestamp'), 10);
        var renderCountdown = function () {
            if (!targetTs || targetTs <= 0) {
                $cronCountdown.text(i18n.notScheduled);
                return;
            }
            var now  = Math.floor(Date.now() / 1000);
            var diff = targetTs - now;
            if (diff <= 0) {
                if (diff < -120) {
                    var overdue = Math.floor(Math.abs(diff) / 60);
                    $cronCountdown.html('<span style="color:#d97706;">⚠️ ' + escHtml(i18n.overduePrefix) + ' ' + overdue + ' ' + escHtml(i18n.overdueSuffix) + '</span>');
                } else {
                    $cronCountdown.text(i18n.imminent);
                }
                return;
            }
            var h = Math.floor(diff / 3600);
            var m = Math.floor((diff % 3600) / 60);
            var s = diff % 60;
            var t = (h > 0 ? h + 'h ' : '') + (m < 10 && h > 0 ? '0' : '') + m + 'm ' + (s < 10 ? '0' : '') + s + 's';
            $cronCountdown.text(t);
        };
        renderCountdown();
        if (targetTs > 0) {
            setInterval(renderCountdown, 1000);
        }

        $('#safevault-sync-cron-btn').on('click', function (e) {
            e.preventDefault();
            var $btn = $(this);
            $btn.text('⏳ ' + i18n.syncing);
            $.post(ajaxUrl, { action: 'safevault_reschedule_cron', nonce: nonce })
            .done(function (res) {
                if (res.success && res.data && res.data.next_run) {
                    targetTs = parseInt(res.data.next_run, 10);
                    renderCountdown();
                    $btn.text('✔ ' + i18n.synced);
                    setTimeout(function () { $btn.text('🔄 ' + i18n.syncBtn); }, 2500);
                } else {
                    location.reload();
                }
            });
        });
    }

    // 8. Simulate Cron
    $('#safevault-test-cron-btn').on('click', function () {
        var $btn = $(this);
        $btn.prop('disabled', true).text('⏳ ' + i18n.testCronRunning);
        showLog('<p><strong>' + escHtml(i18n.testCronRunning) + '</strong></p>');

        $.post(ajaxUrl, { action: 'safevault_run_cron_now', nonce: nonce })
        .done(function (res) {
            if (res.success && res.data) {
                var lines = (res.data.log || []).map(escHtml).join('\n');
                showLog('<pre class="safevault-log">' + lines + '</pre>');
                setTimeout(function () { location.reload(); }, 2500);
            } else {
                showLog('<div class="notice notice-error"><p>' + escHtml(res.data || i18n.error) + '</p></div>');
            }
        })
        .always(function () {
            $btn.prop('disabled', false).text('⚡ ' + i18n.testCronBtn);
        });
    });

    // 9. Schedule Dynamic Row Toggle
    $('#safevault_schedule').on('change', function () {
        var val = $(this).val();
        if (val === 'safevault_daily' || val === 'safevault_weekly') {
            $('#safevault-row-backup-time').show();
            $('#safevault-row-multi-times').hide();
        } else if (val === 'safevault_custom_multi') {
            $('#safevault-row-backup-time').hide();
            $('#safevault-row-multi-times').show();
        } else {
            $('#safevault-row-backup-time').hide();
            $('#safevault-row-multi-times').hide();
        }
    });

    // 10. Verify / Prune / Delete Cloud Files
    $('#safevault-verify-files-btn').on('click', function () {
        var $btn = $(this);
        $btn.prop('disabled', true).text('⏳ ' + i18n.verifyingFiles);
        $.post(ajaxUrl, { action: 'safevault_verify_files', nonce: nonce })
        .done(function (res) {
            if (res.success && res.data) {
                var html = '<div class="notice notice-info inline"><p><strong>🔍 ' + escHtml(res.data.message) + '</strong></p></div>';
                $('#safevault-verify-results-notice').html(html).show();
                setTimeout(function () { location.reload(); }, 1800);
            } else {
                alert(res.data || i18n.error);
            }
        })
        .always(function () {
            $btn.prop('disabled', false).text('🔍 ' + i18n.verifyFilesBtn);
        });
    });

    $('#safevault-prune-missing-btn').on('click', function () {
        if (!confirm(i18n.confirmPrune)) { return; }
        var $btn = $(this);
        $btn.prop('disabled', true).text('⏳ ' + i18n.pruningFiles);
        $.post(ajaxUrl, { action: 'safevault_prune_missing', nonce: nonce })
        .done(function (res) {
            if (res.success && res.data) {
                $('#safevault-verify-results-notice').html('<div class="notice notice-success inline"><p><strong>✔ ' + escHtml(res.data.message) + '</strong></p></div>').show();
                setTimeout(function () { location.reload(); }, 1500);
            } else {
                alert(res.data || i18n.error);
            }
        })
        .always(function () {
            $btn.prop('disabled', false).text('🧹 ' + i18n.pruneFilesBtn);
        });
    });

    $(document).on('click', '.safevault-delete-backup-btn', function () {
        if (!confirm(i18n.confirmDelete)) { return; }
        var $btn = $(this);
        var $row = $btn.closest('tr');
        $btn.prop('disabled', true).text(i18n.deleting);

        $.post(ajaxUrl, {
            action: 'safevault_delete_backup',
            nonce: nonce,
            filename: $btn.data('name') || '',
            remote_id: $btn.data('id') || ''
        })
        .done(function (res) {
            if (res.success) {
                $row.fadeOut(300, function () { $(this).remove(); });
            } else {
                alert(res.data || i18n.error);
                $btn.prop('disabled', false).text('🗑️ ' + i18n.deleteBtn);
            }
        });
    });
});
