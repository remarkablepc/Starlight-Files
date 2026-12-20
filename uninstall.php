<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
delete_option('starlight_files_items');
delete_option('starlight_files_sync_meta');
delete_option('starlight_files_settings');
delete_site_transient('slf_github_latest_release');
delete_transient('slf_gh_release');
wp_clear_scheduled_hook('slf_cron_sync_event');
