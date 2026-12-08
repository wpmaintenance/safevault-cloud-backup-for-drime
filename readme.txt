=== SafeVault Cloud Backup for Drime ===
Contributors: wpmaintenance
Donate link: https://github.com/sponsors/wpmaintenance
Tags: backup, cloud backup, drime, encrypted backup, restore
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Zero-knowledge WordPress cloud backups to Drime.cloud with AES-256-GCM encryption, automated clock-aligned cron, 1-click restore, and sandbox testing.

== Description ==

**SafeVault Cloud Backup for Drime** is a fast, open-source WordPress backup and disaster recovery plugin developed independently by WpMaintenance to store encrypted site snapshots safely on your Drime.cloud account.

Designed for reliability on shared hosting and VPS environments, SafeVault streams backups directly from disk with minimal RAM overhead and verifies remote cloud file presence in real time.

### Key Features

* **Full Site & Database Backups**: Binary-safe SQL export combined with WordPress core, themes, plugins, and uploads archiving.
* **Zero-Knowledge AES-256-GCM Encryption**: Client-side chunked encryption (PBKDF2 100,000 rounds + unique per-chunk IV + AAD integrity binding) before data leaves your server.
* **Clock-Aligned Automated Scheduling**: Daily or weekly off-site backups with a built-in Server Cron Diagnostics Center and live countdown timer.
* **1-Click Cloud & Local Restore**: Restore directly from your Drime.cloud storage or upload a local `.zip` / `.enc` archive with Zip-Slip path traversal protection.
* **Local Sandbox Integrity Test**: Run a dry-run validation on `.zip` or `.enc` archives (decrypt, inspect manifest, check SQL presence) without touching your live site.
* **Cloud Presence Verification**: Check whether backup files still exist on your Drime.cloud account and clean up missing records from local history.
* **Multilingual Interface**: Built-in support for English, Italian, Spanish, French, and German.

### Disclaimer

SafeVault Cloud Backup for Drime is an independent third-party integration developed by WpMaintenance and is not officially affiliated with or endorsed by Drime.cloud.

== External services ==

This plugin connects to external third-party APIs only when you configure your credentials and trigger backups, folder browsing, connection tests, file verification, or restores. No background telemetry or tracking is performed automatically.

1. **Drime.cloud API** (`https://app.drime.cloud/api/v1` or a user-configured endpoint)
   * **Data sent**: Your Drime API Bearer token (in `Authorization` headers), destination folder names/IDs, and backup `.zip` or `.enc` archives uploaded/downloaded upon your explicit action or scheduled backup rule.
   * **Purpose**: To list/create destination folders, upload encrypted or standard site backups, verify file presence, download archives for restore, and delete rotated/removed backups.
   * **Service Provider**: Drime.cloud — [Terms & Privacy](https://drime.cloud/privacy-policy)

== Installation ==

1. Upload the `safevault-cloud-backup-for-drime` folder to `/wp-content/plugins/` or install directly through the WordPress Plugins screen.
2. Activate the plugin via the **Plugins** menu in WordPress.
3. Open **SafeVault Backup** in your WordPress admin sidebar.
4. Go to **Settings**, paste your Drime.cloud API token, choose your destination folder and backup schedule, and click **Save Changes**.
5. Test your connection and run your first snapshot from the **Dashboard**.

== Frequently Asked Questions ==

= Do I need a Drime.cloud account? =
Yes. You need a free or paid Drime.cloud account and an API token generated in your Drime developer settings.

= Is my encryption password ever sent to Drime.cloud? =
No. All AES-256-GCM encryption and decryption happens locally on your WordPress server before upload and after download. If you lose your encryption password, encrypted archives cannot be recovered.

= How should I configure hosting cron (e.g. StackCP / cPanel)? =
If `DISABLE_WP_CRON` is enabled on your server, schedule a cron job every 5–15 minutes calling `https://yoursite.com/wp-cron.php?doing_wp_cron` via cURL or CLI. Use the Diagnostics Center on the Dashboard to inspect server cron logs.

= How can I support development? =
This core plugin is 100% open source under GPLv2+. You can support maintenance via [GitHub Sponsors](https://github.com/sponsors/wpmaintenance).

== Screenshots ==

1. Dashboard Overview & Automated Backup Cron Diagnostics Center.
2. Cloud Backups History, Remote File Verification & 1-Click Restore.
3. Plugin Configuration, Multilingual Selector & Scheduling.
4. Cryptographic Audit & Reporting Extensions (available with optional add-on).

== Changelog ==

= 1.0.0 =
* Initial public open-source release for WordPress.org.
* Full database + files backup with streaming CURLFile upload via WordPress HTTP API.
* AES-256-GCM chunked client-side encryption.
* Automated Cron Diagnostics Center and remote cloud file presence verification.
* Local sandbox dry-run verification and 1-click Zip-Slip-safe restore.
