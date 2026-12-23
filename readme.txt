=== Starlight Files ===
Contributors: remarkablepc
Tags: documents, files, google-drive, dropbox, onedrive, library, lightweight
Requires at least: 6.0
Tested up to: 6.8
Stable tag: 2.13.2
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight, zero-CPT searchable public documents & records library with Local Folder sync, Google Drive/Dropbox/OneDrive feeds, â˜… Starred highlights, and responsive layouts.

== Description ==

**Starlight Files** is a fast, zero-CPT public documents and records library for WordPress. It uses native WordPress admin tables and controls with no bloated custom post types or heavy frontend CSS frameworks.

Key features:

* **Zero-CPT Lightweight Footprint:** Manage documents in a clean WordPress admin UI with Edit Any Row support.
* **Local Folder Auto-Sync:** Automatically index files placed into a configured server uploads directory.
* **Cloud Folder Feeds:** Sync listings from public Google Drive folders, Dropbox shared folders (with permanent OAuth 2.0 refresh-token auto-renewal or public ZIP fallback), and OneDrive / SharePoint folders.
* **Optional Pull-to-Server Mirroring:** Mirror remote cloud files locally for fast, reliable downloads.
* **Categories, Tags & Smart Filename Parsing:** Auto-detect ISO (`YYYY-MM-DD`) and compact (`YYYYMMDD`) dates, categories, and project tags from filenames.
* **Exclusion Rules:** Hide draft or internal files using wildcard and source-prefix rules (for example, `G:Draft*`).
* **â˜… Starred Highlights & Responsive Views:** Pin important documents to the top and render them in `table`, `cards`, or `minimal` layouts with instant client-side search and category filtering.

== Installation ==

1. Download `starlight-files.zip` from the latest GitHub Release.
2. In WordPress, go to **Plugins â†’ Add New â†’ Upload Plugin**, upload `starlight-files.zip`, and activate **Starlight Files**.
3. Open **Starlight Files â†’ Settings & Feeds** to configure categories, tags, exclusion rules, and cloud feeds.
4. Place `[starlight_files]` on any page or post to display your document library.

== Shortcode Usage ==

Add `[starlight_files]` to any page or post. Optional attributes:

* `category` â€” Filter by category name (e.g. `category="Agendas & Minutes"`).
* `tag` â€” Filter by project/tag name or slug (e.g. `tag="project-river"`).
* `feed` â€” Filter by source feed slug.
* `theme` â€” Override display layout: `table`, `cards`, or `minimal`.
* `starred="true"` (or `featured="true"`) â€” Show only â˜… pinned/highlighted files.

Example:

`[starlight_files category="Agendas & Minutes" theme="cards" starred="true"]`

== Frequently Asked Questions ==

= Does Starlight Files create custom post types? =
No. All document metadata, settings, and feed records are stored cleanly in WordPress options with zero CPT overhead.

= What file types are allowed for uploads? =
Safe document extensions (such as PDF, Office documents, CSV, TXT, and common images) are allowlisted; executable and double-extension scripts (e.g. `.php`, `.php.pdf`, `.exe`, `.sh`) are blocked.

= Do I need an API token for Dropbox? =
No. Public Dropbox shared folders work via automatic ZIP fallback, and permanent OAuth 2.0 refresh-token auto-renewal is available via the built-in 1-click Connect Dropbox wizard for large folders.

== Changelog ==

= 2.12.0 =
* Added permanent Dropbox OAuth 2.0 refresh-token auto-renewal and 1-click Connect Dropbox wizard.
* Expanded unit test coverage for cloud-sync feed parsing (Google Drive, Dropbox, OneDrive) and shortcode escaping/rendering.
* Expanded `readme.txt` to full WordPress.org format and fixed UTF-8 star character encoding.

= 2.7.0 =
* Added Click to Copy Shortcode, Refresh Preview, floating Save All Settings, mobile stacked cards, GitHub updater, and global color/radius controls.
