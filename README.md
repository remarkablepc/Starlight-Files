# Starlight Files

[![License: GPL v2+](https://img.shields.io/badge/License-GPLv2%2B-blue.svg)](https://www.gnu.org/licenses/gpl-2.0)
[![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-21759b.svg?logo=wordpress)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4.svg?logo=php)](https://www.php.net/)
[![Release](https://img.shields.io/badge/version-2.12.0-green.svg)](https://github.com/remarkablepc/Starlight-Files/releases)
[![Sponsor @remarkablepc](https://img.shields.io/badge/Sponsor-GitHub%20Sponsors-ea4aaa?logo=githubsponsors)](https://github.com/sponsors/remarkablepc?utm_source=starlight-files&utm_medium=readme&utm_campaign=sponsor)
[![Donate PayPal](https://img.shields.io/badge/Donate-PayPal%20%2F%20Venmo-00457C?logo=paypal)](https://www.paypal.com/ncp/payment/EKH76RTYHH24S?utm_source=starlight-files&utm_medium=readme&utm_campaign=donate)

> **Download:** [starlight-files.zip (v2.12.0)](https://github.com/remarkablepc/Starlight-Files/releases/latest/download/starlight-files.zip)  
> *Install using the `starlight-files.zip` release asset rather than GitHub's "Code -> Download ZIP" button, which extracts into `Starlight-Files-main` instead of `starlight-files`.*

**Starlight Files** (**Star** for 1-click `★` pinned highlights + **Light** for its fast, zero-CPT footprint) is a lightweight, searchable public documents & records library for WordPress.

## Key Features

- **Zero-CPT Lightweight Footprint:** Native WordPress admin UI (`wp-list-table`, `form-table`, standard controls) with no bloated custom post types or CSS frameworks.
- **Local Server Folder Auto-Sync:** Automatically index files dropped into a configured server directory.
- **Scheduled Public Google Drive Sync:** Pull file listings from public Google Drive folder feeds with optional **Pull-to-Server** mirroring.
- **Bulk Dropzone & Manual Entries:** Upload files in bulk or add external/manual document records with **Edit Any Row**.
- **Categories, Tags & Smart Parsing:** Lightweight Category & Project/Tag manager with automatic filename parsing.
- **1-Click `★` Highlights & Responsive Layouts:** Pin key documents to the top and display them in clean table or mobile-friendly card views.

## Shortcode Usage

Place `[starlight_files]` on any page or post. Optional attributes:

| Attribute | Description |
| :--- | :--- |
| `category` | Filter by category slug |
| `tag` | Filter by project/tag slug |
| `feed` | Filter by source feed slug |
| `theme` | Override display layout (defaults to plugin setting, e.g. `table`) |
| `featured="true"` / `starred="true"` | Show only `★` pinned/highlighted files |

Example:

```text
[starlight_files category="minutes" theme="table" starred="true"]
```

## Build & Packaging

Build a release zip in `dist/starlight-files.zip` without bumping the version:

```powershell
powershell -NoProfile -File build.ps1 -NoBump
```

Build with a patch version bump:

```powershell
powershell -NoProfile -File build.ps1 -BumpPatch
```

## Installation

1. Download `starlight-files.zip` from the latest [GitHub Release](https://github.com/remarkablepc/Starlight-Files/releases/latest).
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the zip, and activate **Starlight Files**.
3. Future updates are delivered directly inside WordPress via the built-in GitHub Releases updater.

## Support Development

If Starlight Files saves you time, consider supporting ongoing maintenance:

- [Sponsor on GitHub](https://github.com/sponsors/remarkablepc?utm_source=starlight-files&utm_medium=readme&utm_campaign=sponsor)
- [Donate via PayPal / Venmo](https://www.paypal.com/ncp/payment/EKH76RTYHH24S?utm_source=starlight-files&utm_medium=readme&utm_campaign=donate)
