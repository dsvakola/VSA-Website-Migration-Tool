<p align="center">
  <img src="vsa-website-migration-tool/admin/assets/img/logo.png" alt="Vidyasagar Academy - VSA Website Migration Tool" width="110">
</p>

# VSA Website Migration Tool

**Standalone, free, universal WordPress backup & migration plugin** with single-file `.vsabackup` export/restore, configurable server storage path, and Google Drive API v3 auto-backup integration.

* **Developers:** Prof. Dattaraj S. Vidyasagar & Prof. Yash Vidyasagar (for **Vidyasagar Academy**)
* **Website:** https://vsa.edu.in/
* **Support Email:** softinquiry@vsa.edu.in
* **License:** GNU General Public License v3.0 or later (`GPLv3 or later`)
* **Requires:** WordPress 6.2+, PHP 7.4+ (tested on PHP 8.3 & WordPress 7.2)

---

## Key Features

### 1. Simple File Backup (`.vsabackup`)
* Packages your **entire WordPress database** and **`wp-content`** (themes, plugins, uploads, languages, mu-plugins) into a **single `.vsabackup` archive**.
* **Two Backup Destinations:**
  1. **Direct Browser Download:** Streamed `Range`-capable download (`admin-post.php`) with low memory footprint.
  2. **Store on Server (Custom Path Selection):** Save to the default protected folder (a long, randomly named folder inside `wp-content/uploads/vsa-website-migration-tool/`) another folder inside `uploads` or `wp-content`, or a private folder outside the website (for example `/home/user/BACKUP`), so that backups survive a website crash. Several websites can share that folder. Backups always stay in the plugin's own sub-folder, secured with random folder and file names, `.htaccess`, `web.config`, and `index.php`.
* **Flexible Exclusions:** Optional `zlib` compression, cache directory exclusions, inactive themes/plugins exclusions, custom path exclusions, and per-table database exclusions.

### 2. Google Drive Backup & Auto-Backup
* **Direct OAuth 2.0 Connection (Your Own Google Cloud Credentials):** Includes an interactive 4-step in-plugin wizard with direct links to create a project, enable Drive API, add your Gmail as a Test User, copy the Redirect URI, and generate Client ID & Secret—no third-party proxy servers or paid add-ons.
* **Automatic Folder Creation:** If your target Google Drive folder (e.g., `/VSA-WP-Backups` or nested `/VSA-WP-Backups/mysite`) does not exist, it is created automatically.
* **Scheduled Automatic Backups:** Hourly, Twice Daily, Daily, or Weekly via WP-Cron **plus** a token-authenticated **cPanel / External Cron URL** (`/wp-json/vsa-wpm/v1/cron/run?token=...`) for 100% reliability on low-traffic shared hosts.
* **Retention Policies:** Automatically keep only the latest *N* backups locally and in Google Drive.

### 3. Safe Restore & Cross-Server Migration
* **Chunked Drag-and-Drop Upload:** JavaScript `File.slice()` uploads `.vsabackup` files in adaptive chunks (automatically sized below your server's `upload_max_filesize` and `post_max_size`), bypassing shared-host upload limits for multi-GB backups.
* **Restore from Server Storage or Google Drive Path:** Browse your Google Drive backup folder or enter a Drive file path directly to download and restore in 5 MB resumable chunks.
* **Atomic Shadow-Prefix Restore Engine:**
  * Verifies `.vsabackup` magic header (`VSABAK01`), EOF marker, CRC32 entry checksums, and available disk space before touching the live site.
  * Extracts and applies `wp-content` files safely without overwriting the active `vsa-website-migration-tool` plugin or local backup storage.
  * Checks every SQL statement of the backup and rebuilds it with `$wpdb->prepare()` for temporary shadow tables (`vsatmp_<id>_*`), in batches that respect strict `max_allowed_packet` limits (even `1 MB`).
  * Normalizes MySQL 8+ collations (`utf8mb4_0900_*`) when migrating onto MariaDB or older MySQL servers.
  * Runs **serialized-safe & JSON-safe Search & Replace** (preserving PHP serialized byte lengths without `unserialize()` object injection).
  * Automatically rewrites cross-prefix `user_roles` and `usermeta` keys (`<old_prefix>capabilities`, `<old_prefix>user_level`, etc.) when migrating between different database table prefixes.
  * Performs an atomic `RENAME TABLE` swap and keeps the maintenance lock refreshed across long (10–50 GB) restores.

### 4. Built for Every WordPress Hosting Stack
* **100% Pure PHP:** Does not require `exec()`, `mysqldump`, `ZipArchive`, or raw `curl_init()` (uses WordPress `WP_Http` / `wp_remote_request()`).
* **Resumable Time-Boxed State Machine:** Runs in 4–6 second HTTP slices with persistent atomic JSON job state, live animated progress bar, and accidental tab-close protection (`beforeunload`)—surviving shared hosting timeouts (e.g., BigRock cPanel), Nginx/FPM limits, and Cloudflare's 100s timeout.
* **Dual Transport:** Uses WordPress REST API (`vsa-wpm/v1`) with automatic fallback to `admin-ajax.php` if REST is restricted.

---

## The `.vsabackup` Binary Container (`VSABAK01`)

`.vsabackup` is an open, append-only, streamable binary container designed for O(1) memory and pause/resume on any PHP build:

```text
[16-byte File Header]  Magic "VSABAK01" | Flags (uint32) | Reserved (uint32)
[Entry Blocks]        Type ('M'|'D'|'F'|'E') | Compression Flag | PathLen | UncompressedSize (uint64) | StoredSize (uint64) | CRC32 | Mtime | Path | Payload
[36-byte EOF Marker]  Type 'E' + Total Entry Count
```

* Files `<= 4 MB` use `gzdeflate` compression when `zlib` is available (with automatic raw fallback).
* Files `> 4 MB` stream in 1 MB chunks with incremental CRC32 (`crc32b`) verification.

---

## Installation

### From ZIP
1. Download `vsa-website-migration-tool.zip` (or zip the `vsa-website-migration-tool/` folder).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**, select the `.zip`, and click **Install Now → Activate**.
3. Open **VSA Migration** in the WordPress admin sidebar.

### Repository Structure
```text
VSA-Website-Migration-Tool/
├── README.md
├── LICENSE
└── vsa-website-migration-tool/           # WordPress plugin root (ready to zip or upload to wp-content/plugins/)
    ├── vsa-website-migration-tool.php
    ├── uninstall.php
    ├── readme.txt
    ├── includes/
    │   ├── archive/            # Streaming .vsabackup writer & reader
    │   ├── database/           # Pure-PHP exporter, packet-safe importer, serialized search-replace
    │   ├── filesystem/         # Cursor scanner & path security (.htaccess/web.config/index.php)
    │   ├── gdrive/             # Google OAuth 2.0, Drive API v3 client, folder browser
    │   ├── jobs/               # Backup runner, restore runner, WP-Cron + cPanel scheduler
    │   └── api/                # REST + admin-ajax dual transport & Range download handler
    └── admin/                  # Dashboard UI, 4-step Google Drive wizard, JS runner & chunked uploader
```

---

## Support & Credits

Developed with care by **Prof. Dattaraj S. Vidyasagar** and **Prof. Yash Vidyasagar** for **Vidyasagar Academy** (https://vsa.edu.in/).  
For questions, bug reports, or support: **softinquiry@vsa.edu.in** or open an issue on [GitHub](https://github.com/dsvakola/VSA-Website-Migration-Tool/issues).
