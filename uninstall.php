<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
delete_option('starlight_files_items');
delete_option('starlight_files_sync_meta');
delete_option('starlight_files_settings');
wp_clear_scheduled_hook('slf_cron_sync_event');
