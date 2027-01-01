=== VSA Website Migration Tool ===
Contributors: vsacad
Tags: backup, migration, google drive, restore, clone
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Standalone WordPress backup & migration plugin with single-file .vsabackup export/restore, custom server storage, and Google Drive integration.

== Description ==

Developed by **Prof. Dattaraj S. Vidyasagar** and **Prof. Yash Vidyasagar** for **Vidyasagar Academy** (https://vsa.edu.in/ | Support: softinquiry@vsa.edu.in | Source & Documentation: https://github.com/dsvakola/VSA-Website-Migration-Tool).

**VSA Website Migration Tool** is a 100% free, standalone WordPress backup and migration plugin built to work reliably on **any** server environment—shared hosting (cPanel, BigRock, DirectAdmin), VPS, dedicated servers, Nginx, Apache, LiteSpeed, IIS, and Cloudflare-proxied websites.

### Key Features

1. **Simple File Backup (`.vsabackup`):**
   * Packages your full WordPress database and `wp-content` (themes, plugins, uploads, languages) into a single self-verifying `.vsabackup` file.
   * **Download directly** via streamed download, or **store on the server** in the default protected folder, in another folder inside `uploads` or `wp-content`, or in a private folder outside the website, so that the backups survive a website crash. Several websites on one server can share that folder.
   * Backups are always kept in the plugin's own sub-folder. Its files and folders have long random names, in addition to `.htaccess`, `web.config` and `index.php` protection, so they cannot be guessed on servers such as Nginx that ignore those files.
2. **Google Drive Backup & Auto-Backup:**
   * Connect directly using your own Google Cloud OAuth 2.0 Client ID and Client Secret (no middleman proxy servers).
   * Manual one-click backup or **automatic scheduled backups** (Hourly, Twice Daily, Daily, Weekly) to your Google Drive folder.
   * Includes a token-authenticated cron URL for reliable cPanel/server cron execution on shared hosting.
3. **Easy File & Google Drive Restore:**
   * Drag-and-drop chunked `.vsabackup` upload that bypasses PHP `upload_max_filesize` and `post_max_size` limits.
   * Restore from backups stored on your server path.
   * Restore directly from Google Drive by browsing or entering your Google Drive `.vsabackup` file path.
   * Serialized-safe and JSON-safe URL/path Search & Replace plus atomic shadow-prefix database swap.
4. **Universal Server Compatibility:**
   * Pure-PHP streaming `.vsabackup` engine (`VSABAK01`)—does not require `exec()`, `mysqldump`, `ZipArchive`, or raw `curl_init()`.
   * Time-boxed resumable slices (REST API with automatic `admin-ajax.php` fallback) prevent timeouts on shared hosts and Cloudflare.

== External Services ==

When you choose to connect Google Drive for cloud backups or restores, this plugin communicates with Google's official OAuth 2.0 and Google Drive API v3 endpoints using your own Google Cloud OAuth Client credentials:

* `https://accounts.google.com/o/oauth2/v2/auth` — User OAuth 2.0 authorization consent.
* `https://oauth2.googleapis.com/token` and `https://oauth2.googleapis.com/revoke` — Exchanging, refreshing, and revoking OAuth tokens.
* `https://www.googleapis.com/drive/v3` and `https://www.googleapis.com/upload/drive/v3` — Creating backup folders, listing `.vsabackup` files, and performing chunked uploads/downloads.

No data is transmitted to Google unless you explicitly configure credentials and initiate a Google Drive connection, backup, browse, or restore. No data is sent to any developer-operated external server.

* Google Terms of Service: https://policies.google.com/terms
* Google Privacy Policy: https://policies.google.com/privacy

== Installation ==

1. Upload the `vsa-website-migration-tool` folder to `/wp-content/plugins/` or install via the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **VSA Migration** in the WordPress admin sidebar.

== Frequently Asked Questions ==

= What is a .vsabackup file? =
It is an open, streamable single-file archive format (`VSABAK01`) created in pure PHP with CRC32 checksums and optional zlib compression, containing `manifest.json`, `database.sql`, and `wp-content` files.

= Does this work on shared hosting with small PHP upload or timeout limits? =
Yes. Backups, Google Drive transfers, uploads, and restores execute in small resumable chunks so they work even with 30-second timeouts and 2 MB upload limits.

= Do I need to pay for any add-on for unlimited size or Google Drive? =
No. All features—including unlimited-size chunked restore, custom storage folder, and Google Drive backup/restore—are included free of charge.

= Where are backups stored on the server? =
In `uploads/vsa-website-migration-tool/`, inside a folder with a long random name. You may choose another folder inside `uploads` or `wp-content`, or a private folder outside the website, such as `/home/user/BACKUP`. The plugin then creates its own protected sub-folder there and never changes your other files. Plugin, theme, WordPress core and system folders, other websites and public web folders are not accepted. Files made with the "Download" option are deleted from the server after 24 hours.

= Can I keep the backups of all my websites in one folder outside the websites? =
Yes. Enter the folder, for example `/home/user/BACKUP`, as the storage path in each website. Nothing is ever written outside the website unless you enter such a folder yourself. Every website gets its own sub-folder there, named after its address. If a website crashes, install WordPress and this plugin again on the same address, enter the same folder, and its backups are listed on the Restore tab. PHP must have permission to write to the folder.

= What happens if a restore fails or is cancelled? =
The database is imported into temporary tables and checked first. Your live files are replaced only after that, and every replaced file is kept until the end, so a failed or cancelled restore puts your original files back and leaves your database unchanged.

== Changelog ==

= 1.1.0 =
* New: server backups can be stored in a private folder outside the website, so they survive a website crash. Several websites can share one folder; each gets its own protected sub-folder. Works in both storage path fields.
* New: "Reset to Default Path" button next to both storage path fields.
* New: choose between a professional HTML email and a plain text email for completion notifications.
* The Activity Log, backup file names and backup dates now use the time zone set under Settings > General.
* Advanced Backup Options are now shown above the backup buttons, because they apply to both backup types.
* The Restore tab lists the backups of every storage folder used by the website, and "Refresh List" confirms the result.
* A notice appears if the saved storage folder can no longer be used.
* Folders that hold server backups are always left out of new backups.
* Fixed the number of restored files in the restoration email.

= 1.0.10 =
* Requires WordPress 6.2 or later, because all table and column names are now passed through `$wpdb->prepare()`.
* Security: SQL from a backup file is never run as it is. Every statement is checked and rebuilt with prepared queries, and invalid table names stop the restore.
* Security: backups in a custom location are kept in the plugin's own protected folder with a long random name. Existing backups there are moved automatically.
* Security: a restore never writes through a symbolic link to a place outside the site folders.
* Folder locations are read only through WordPress functions.
* Fixed restoring a site onto its own database when tables use named foreign keys, as in WooCommerce.
* Fixed files with two dots in their name being skipped during a restore.
* Fixed database views when the table prefix changes.

= 1.0.9 =
* Security: every request parameter is sanitized by type as soon as it is received.
* Security: backup files and the storage folder now have long random names. Existing backups are moved automatically.
* Security: custom storage is limited to sub-folders of `uploads` or `wp-content`; plugin, theme and core folders are refused.
* Backups now include uploads, plugins and themes folders located outside `wp-content`.
* Restore: files are replaced only after the database is ready, with automatic rollback if a step fails or is cancelled.
* Backup: a full disk now stops the backup with a clear error, and an interrupted step can no longer leave partial or repeated data.
* Fixed the Download button shown after a backup, repeated upload parts, URL replacement in tables without a primary key, and replacement of similar domains such as `old.com.au`.
* Fixed scheduled backups not returning after the plugin is deactivated and activated again.
* Cancelled jobs remove their partial files and temporary tables; temporary downloads are deleted after 24 hours.
* Removed PHP 8.4 deprecation notices.

= 1.0.8 =
* Set distinct `Plugin URI` (`https://github.com/dsvakola/VSA-Website-Migration-Tool`) separate from `Author URI` (`https://vsa.edu.in/`) per WordPress.org Plugin Directory submission rules.

= 1.0.7 =
* Updated GitHub source & documentation URLs across plugin UI, emails, plugin list links, and READMEs to `https://github.com/dsvakola/VSA-Website-Migration-Tool`.

= 1.0.6 =
* Renamed plugin title and slug to **VSA Website Migration Tool** (`vsa-website-migration-tool`) for full WordPress.org Plugin Directory naming and trademark compliance (zero Plugin Check errors and zero warnings).

= 1.0.5 =
* Resolved all WordPress Plugin Check (PCP) errors: switched restore file application to `WP_Filesystem_Direct` and removed domain literals from input placeholder HTML.
* Resolved PCP warnings for missing `Domain Path` directory, `set_time_limit()`/`$_POST['payload']` phpcs annotations, and direct DB backup/restore query annotations.

= 1.0.4 =
* Added professional HTML email notifications (with Vidyasagar Academy footer) upon completion of automatic/manual Google Drive backups, simple file backups, and website restorations.
* Included YYYY-MM-DD date, completion time, duration, archive size, and direct Google Drive file & folder links in backup emails.
* Added notification toggle, custom recipient email setting, and one-click "Send Test Email" under Settings & Diagnostics.
* Removed deprecated `load_plugin_textdomain()` call for WordPress.org Plugin Check compliance.

= 1.0.3 =
* Added the official VSA Website Migration Tool plugin icon in the dashboard header alongside the Vidyasagar Academy crest.
* Updated readme.txt metadata (Tested up to WordPress 7.2, concise short description) and added `is_uploaded_file()` check for chunk uploads ahead of WordPress.org submission.

= 1.0.2 =
* Added one-click Google Cloud OAuth JSON (`client_secret_*.json`) import in Step 4 to auto-fill Client ID & Client Secret and check Redirect URI matching.
* Fixed ZIP archive UNIX file/directory permissions (`0755` folders, `0644` files) so shared Linux/cPanel hosts serve CSS, JS, and logo assets reliably.

= 1.0.1 =
* Added dismissible top confirmation notice strip with automatic scroll-to-top on all save, verify, copy, test, delete, and completion actions.
* Simplified Backup screen for beginners by moving advanced exclusions into a collapsed optional section with recommended defaults pre-selected.
* Added smart disabled/greyed-out button states until prerequisites are ready and locked conflicting actions while a backup/restore runs across tabs.
* Added instant Google Drive API pre-flight check, 50 GB+ maintenance-lock refresh, overlapping cron-backup guard, cross-prefix usermeta rewrite, and Vidyasagar Academy branding/GPL-3.0 alignment.

= 1.0.0 =
* Initial release of VSA Website Migration Tool.
