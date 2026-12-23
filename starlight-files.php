<?php
/**
 * Plugin Name: Starlight Files
 * Plugin URI:  https://github.com/remarkablepc/Starlight-Files
 * Update URI:  https://github.com/remarkablepc/Starlight-Files
 * Description: Lightweight searchable documents & records library ([starlight_files]) with Google Drive, Dropbox, OneDrive & server folder sync, cloud-to-local mirroring, categories & tags, themes, and 1-click Ã¢Ëœâ€¦ highlights.
 * Version:     2.13.0
 * Author:      RemarkablePC
 * Author URI:  https://remarkablepc.com/
 * License:     GPL-2.0-or-later
 * Text Domain: starlight-files
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SLF_VERSION', '2.13.0');
define('SLF_PLUGIN_FILE', __FILE__);
define('SLF_OPTION_KEY', 'starlight_files_items');
define('SLF_META_KEY', 'starlight_files_sync_meta');
define('SLF_SETTINGS_KEY', 'starlight_files_settings');
define('SLF_CRON_HOOK', 'slf_cron_sync_event');

function slf_default_categories() {
    return array('Agendas & Minutes', 'Regulatory Filings', 'Maps & Studies', 'Ordinances & Court');
}

function slf_default_projects() {
    return array('Project River', 'Project MidSpan', 'General Stewardship');
}

function slf_get_settings() {
    $s = get_option(SLF_SETTINGS_KEY, array());
    if (!is_array($s)) $s = array();
    if (!isset($s['categories']) || !is_array($s['categories']) || empty($s['categories'])) {
        $s['categories'] = slf_default_categories();
    }
    if (!isset($s['projects']) || !is_array($s['projects']) || empty($s['projects'])) {
        $s['projects'] = slf_default_projects();
    }
    if (!isset($s['feeds']) || !is_array($s['feeds'])) {
        $s['feeds'] = array();
        if (!empty($s['gdrive_url'])) {
            $s['feeds'][] = array(
                'slug'     => 'google-drive',
                'name'     => 'Google Drive',
                'url'      => $s['gdrive_url'],
                'category' => 'Google Drive',
                'project'  => 'General Stewardship',
            );
        }
    }
    if (!isset($s['exclude_rules']))         $s['exclude_rules'] = '';
    if (!isset($s['sync_mode']) || !in_array($s['sync_mode'], array('direct', 'incremental', 'mirror'), true)) {
        $s['sync_mode'] = 'direct';
    }
    if (!isset($s['dropbox_token']))         $s['dropbox_token'] = '';
    if (!isset($s['dropbox_app_key']))       $s['dropbox_app_key'] = '';
    if (!isset($s['dropbox_app_secret']))    $s['dropbox_app_secret'] = '';
    if (!isset($s['dropbox_refresh_token'])) $s['dropbox_refresh_token'] = '';
    if (!isset($s['onedrive_token']))        $s['onedrive_token'] = '';
    if (!isset($s['folder_infer_cat'])) $s['folder_infer_cat'] = 1;
    if (!isset($s['show_downloads']))   $s['show_downloads'] = 0;
    if (!isset($s['theme']))            $s['theme'] = 'table';
    if (!isset($s['accent_color']))     $s['accent_color'] = '#15803d';
    if (!isset($s['card_bg']))          $s['card_bg'] = '#ffffff';
    if (!isset($s['text_color']))       $s['text_color'] = '#1e293b';
    if (!isset($s['border_radius']))    $s['border_radius'] = '10px';
    if (!isset($s['custom_css']))       $s['custom_css'] = '';
    if (!isset($s['sync_freq']))        $s['sync_freq'] = 'hourly';
    return $s;
}

function slf_get_categories() {
    $s = slf_get_settings();
    return array_values($s['categories']);
}

function slf_get_projects() {
    $s = slf_get_settings();
    return array_values($s['projects']);
}

add_filter('cron_schedules', function ($schedules) {
    if (!isset($schedules['slf_15min'])) {
        $schedules['slf_15min'] = array(
            'interval' => 15 * MINUTE_IN_SECONDS,
            'display'  => 'Every 15 Minutes (Starlight Files)',
        );
    }
    return $schedules;
});

add_action('init', function () {
    $upload = wp_upload_dir();
    $base   = trailingslashit($upload['basedir']) . 'starlight-files';
    if (!file_exists($base)) wp_mkdir_p($base);
    $manual = get_option(SLF_OPTION_KEY, array());
    if (is_array($manual) && !empty($manual)) {
        $cleaned = array_values(array_filter($manual, function ($item) {
            return ($item['file_url'] ?? '') !== '#upload-pdf';
        }));
        if (count($cleaned) !== count($manual)) update_option(SLF_OPTION_KEY, $cleaned);
    }
});

function slf_is_allowed_upload($filename) {
    $name = basename((string) $filename);
    if ($name === '' || preg_match('/\.(php[0-9]?|phtml|phar|inc|pl|py|jsp|asp|sh|cgi)(\.|$)/i', $name)) {
        return false;
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $allowed = array('pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'rtf', 'odt', 'ods', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'zip');
    if (!in_array($ext, $allowed, true)) {
        return false;
    }
    if (function_exists('wp_check_filetype')) {
        $ft = wp_check_filetype($name);
        if (empty($ft['ext'])) return false;
    }
    return true;
}

function slf_is_synced_id($id) {
    return (strpos($id, 'sync_') === 0 || strpos($id, 'gd_') === 0 || strpos($id, 'dbx_') === 0 || strpos($id, 'od_') === 0);
}

function slf_clear_feed_transients($feeds) {
    if (!is_array($feeds)) return;
    foreach ($feeds as $fd) {
        $u = $fd['url'] ?? '';
        if ($u === '') continue;
        if (preg_match('/(?:folders\/|id=)([a-zA-Z0-9_-]{10,})/', $u, $gm)) {
            delete_transient('slf_gdrive_' . md5($gm[1]));
        }
        delete_transient('slf_dbx_' . md5($u));
        delete_transient('slf_od_' . md5($u));
    }
}

function slf_resolve_feed_sync_mode($feed, $settings = null) {
    $valid = array('direct', 'incremental', 'mirror');
    if (is_array($feed) && !empty($feed['sync_mode']) && in_array($feed['sync_mode'], $valid, true)) {
        return $feed['sync_mode'];
    }
    if (!is_array($settings)) {
        $settings = slf_get_settings();
    }
    $global = $settings['sync_mode'] ?? 'direct';
    return in_array($global, $valid, true) ? $global : 'direct';
}

function slf_has_any_local_sync($settings = null) {
    if (!is_array($settings)) {
        $settings = slf_get_settings();
    }
    if (($settings['sync_mode'] ?? 'direct') !== 'direct') {
        return true;
    }
    foreach (($settings['feeds'] ?? array()) as $feed) {
        if (slf_resolve_feed_sync_mode($feed, $settings) !== 'direct') {
            return true;
        }
    }
    return false;
}

function slf_clear_mirror_meta_entry(&$entry) {
    if (!is_array($entry)) return;
    unset(
        $entry['mirror_url'],
        $entry['mirror_hash'],
        $entry['mirror_file'],
        $entry['mirror_feed'],
        $entry['mirror_snapshot']
    );
}

function slf_normalize_mirror_filename($raw_name, $mirror_file = '', $id = '') {
    $raw_name = (string) $raw_name;
    if ($raw_name !== '') {
        return strtolower(sanitize_file_name(basename($raw_name)));
    }
    $mirror_file = (string) $mirror_file;
    if ($mirror_file !== '' && (string) $id !== '') {
        $base   = basename($mirror_file);
        $prefix = sanitize_file_name((string) $id) . '_';
        if (strpos($base, $prefix) === 0) {
            $base = substr($base, strlen($prefix));
        }
        return strtolower(basename($base));
    }
    return '';
}

function slf_is_bot_request($ua = null) {
    if ($ua === null) {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    }
    $ua = (string) $ua;
    if ($ua === '') {
        return false;
    }
    return (bool) preg_match(
        '/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|preview|headless|curl|wget|python-requests|go-http-client|lighthouse|uptime|monitor|pingdom|gtmetrix|ahrefs|semrush|mj12bot|bytespider|bingpreview|yandex|baidu|duckduckbot|applebot/i',
        $ua
    );
}

function slf_get_download_count($id, $meta = null) {
    if (!is_array($meta)) {
        $meta = get_option(SLF_META_KEY, array());
    }
    if (!is_array($meta)) {
        return 0;
    }
    return max(0, intval($meta[$id]['downloads'] ?? 0));
}

function slf_increment_download_count($id) {
    $id = (string) $id;
    if ($id === '') return 0;
    $meta = get_option(SLF_META_KEY, array());
    if (!is_array($meta)) $meta = array();
    $next = max(0, intval($meta[$id]['downloads'] ?? 0)) + 1;
    $meta[$id]['downloads'] = $next;
    update_option(SLF_META_KEY, $meta);
    return $next;
}

function slf_reset_download_count($id) {
    $id = (string) $id;
    if ($id === '') return;
    $meta = get_option(SLF_META_KEY, array());
    if (!is_array($meta)) return;
    unset($meta[$id]['downloads']);
    update_option(SLF_META_KEY, $meta);
}

function slf_reset_all_download_counts() {
    $meta = get_option(SLF_META_KEY, array());
    if (!is_array($meta)) return 0;
    $reset = 0;
    foreach ($meta as &$entry) {
        if (is_array($entry) && intval($entry['downloads'] ?? 0) > 0) {
            $reset++;
        }
        if (is_array($entry)) {
            unset($entry['downloads']);
        }
    }
    unset($entry);
    update_option(SLF_META_KEY, $meta);
    return $reset;
}

function slf_get_download_url($file) {
    if (is_array($file) && !empty($file['id']) && !empty($file['file_url'])) {
        return add_query_arg(array('slf_dl' => $file['id']), home_url('/'));
    }
    return is_array($file) ? ($file['file_url'] ?? '') : '';
}

function slf_detect_cloud_provider($url) {
    $u = (string) $url;
    if ($u === '') return '';
    if (stripos($u, 'drive.google.com') !== false || stripos($u, 'docs.google.com') !== false) return 'Google Drive';
    if (stripos($u, 'dropbox.com') !== false) return 'Dropbox';
    if (stripos($u, '1drv.ms') !== false || stripos($u, 'onedrive.live.com') !== false || stripos($u, 'sharepoint.com') !== false) return 'OneDrive';
    return '';
}

function slf_record_cloud_burst_hit($file, $now = null) {
    if (!is_array($file) || empty($file['id']) || empty($file['file_url'])) return;
    $provider = slf_detect_cloud_provider($file['file_url']);
    if ($provider === '') return;

    $now    = ($now === null) ? time() : (int) $now;
    $cutoff = $now - 86400;
    $data   = get_transient('slf_cloud_burst_24h');
    if (!is_array($data)) $data = array();

    $id   = (string) $file['id'];
    $hits = array();
    if (!empty($data[$id]['hits']) && is_array($data[$id]['hits'])) {
        foreach ($data[$id]['hits'] as $ts) {
            if ((int) $ts >= $cutoff) $hits[] = (int) $ts;
        }
    }
    $hits[] = $now;
    if (count($hits) > 500) {
        $hits = array_slice($hits, -500);
    }

    $data[$id] = array(
        'title'    => (string) ($file['title'] ?? $id),
        'provider' => $provider,
        'feed'     => (string) ($file['feed'] ?? ''),
        'hits'     => $hits,
    );

    set_transient('slf_cloud_burst_24h', $data, 86400);
}

function slf_get_cloud_burst_alerts($now = null) {
    $data = get_transient('slf_cloud_burst_24h');
    if (!is_array($data) || empty($data)) return array();

    $now       = ($now === null) ? time() : (int) $now;
    $cutoff    = $now - 86400;
    $threshold = max(1, (int) apply_filters('slf_cloud_burst_threshold', 50));

    $active_cloud = array();
    foreach (slf_get_files(false) as $f) {
        if (!empty($f['id']) && slf_detect_cloud_provider($f['file_url'] ?? '') !== '') {
            $active_cloud[(string) $f['id']] = $f;
        }
    }

    $alerts  = array();
    $changed = false;
    foreach ($data as $id => $entry) {
        $hits = array();
        if (!empty($entry['hits']) && is_array($entry['hits'])) {
            foreach ($entry['hits'] as $ts) {
                if ((int) $ts >= $cutoff) $hits[] = (int) $ts;
            }
        }
        if (count($hits) !== count($entry['hits'] ?? array())) {
            $changed = true;
        }
        if (empty($hits) || !isset($active_cloud[(string) $id])) {
            unset($data[$id]);
            $changed = true;
            continue;
        }
        $data[$id]['hits'] = $hits;
        if (count($hits) >= $threshold) {
            $alerts[] = array(
                'id'       => (string) $id,
                'title'    => (string) ($active_cloud[(string) $id]['title'] ?? $entry['title'] ?? $id),
                'provider' => (string) ($entry['provider'] ?? 'Cloud'),
                'feed'     => (string) ($active_cloud[(string) $id]['feed'] ?? $entry['feed'] ?? ''),
                'count'    => count($hits),
            );
        }
    }
    if ($changed) {
        if (empty($data)) delete_transient('slf_cloud_burst_24h');
        else set_transient('slf_cloud_burst_24h', $data, 86400);
    }

    usort($alerts, function ($a, $b) { return $b['count'] <=> $a['count']; });
    return $alerts;
}

function slf_render_cloud_burst_notice() {
    if (!current_user_can('manage_options')) return;
    $alerts = slf_get_cloud_burst_alerts();
    if (empty($alerts)) return;
    $settings_url = admin_url('admin.php?page=starlight-files-settings');
    echo '<div class="notice notice-warning"><p><strong>Cloud Throttle Risk Alert (Last 24 Hours):</strong> One or more direct-link cloud files are seeing a burst of downloads and may hit provider rate limits or temporary cooldowns.</p><ul style="margin:4px 0 8px 18px;list-style:disc;">';
    foreach ($alerts as $a) {
        echo '<li><strong>' . esc_html($a['title']) . '</strong> &mdash; ' . intval($a['count']) . ' downloads via <em>' . esc_html($a['provider']) . '</em>';
        if ($a['feed'] !== '') echo ' (feed: <code>' . esc_html($a['feed']) . '</code>)';
        echo '</li>';
    }
    echo '</ul><p>Consider switching the affected feed to <strong>Incremental</strong> or <strong>True Mirror</strong> in <a href="' . esc_url($settings_url) . '">Settings &amp; Feeds</a> so your WordPress host serves cached copies directly.</p></div>';
}

function slf_resolve_download_redirect($id, $user_agent = null) {
    $id = (string) $id;
    if ($id === '') return false;
    $files = slf_get_files(false);
    foreach ($files as $f) {
        if (($f['id'] ?? '') === $id) {
            $target = $f['file_url'] ?? '';
            if ($target === '') return false;
            if (!slf_is_bot_request($user_agent)) {
                slf_increment_download_count($id);
                slf_record_cloud_burst_hit($f);
            }
            return $target;
        }
    }
    return false;
}

add_action('template_redirect', function () {
    if (!isset($_GET['slf_dl'])) return;
    $id     = sanitize_text_field(wp_unslash($_GET['slf_dl']));
    $target = slf_resolve_download_redirect($id);
    if ($target) {
        nocache_headers();
        wp_redirect($target, 302);
        exit;
    }
    status_header(404);
    nocache_headers();
    exit;
});

/**
 * Delete a single local (manual, uploaded folder, or archived mirrored) file by ID.
 *
 * @param string $tid    File ID.
 * @param array  $manual Reference to manual items option array.
 * @param array  $meta   Reference to sync metadata option array.
 * @return bool True if something was removed.
 */
function slf_delete_local_file_by_id($tid, &$manual, &$meta) {
    $tid = (string) $tid;
    if ($tid === '') return false;

    if (is_array($manual)) {
        $before = count($manual);
        $manual = array_values(array_filter($manual, function ($f) use ($tid) {
            return ($f['id'] ?? '') !== $tid;
        }));
        if (count($manual) !== $before) {
            unset($meta[$tid]);
            return true;
        }
    }

    $dir       = slf_get_sync_dir();
    $base      = $dir['path'] ?? '';
    $real_base = $base !== '' ? realpath($base) : false;

    if (strpos($tid, 'sync_') === 0) {
        if ($real_base && is_dir($real_base)) {
            $norm_base = rtrim(str_replace('\\', '/', $real_base), '/');
            $it        = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real_base, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile()) continue;
                $full = str_replace('\\', '/', $file->getPathname());
                $rel  = ltrim(str_replace($norm_base, '', $full), '/');
                if (strpos($rel, 'cloud-cache/') === 0) continue;
                if ('sync_' . md5($rel) === $tid) {
                    $rp = realpath($file->getPathname());
                    if ($rp && strpos(str_replace('\\', '/', $rp), $norm_base . '/') === 0) {
                        @unlink($rp);
                        $parent    = dirname($rp);
                        $rp_parent = realpath($parent);
                        if ($rp_parent && $rp_parent !== $real_base && strpos(str_replace('\\', '/', $rp_parent), $norm_base . '/') === 0) {
                            $entries = @scandir($rp_parent);
                            if (is_array($entries) && count(array_diff($entries, array('.', '..'))) === 0) {
                                @rmdir($rp_parent);
                            }
                        }
                    }
                    unset($meta[$tid]);
                    return true;
                }
            }
        }
        return false;
    }

    if (!empty($meta[$tid]['mirror_snapshot']) && !empty($meta[$tid]['mirror_file']) && $real_base) {
        $cache_real = realpath(trailingslashit($real_base) . 'cloud-cache');
        if ($cache_real && is_dir($cache_real)) {
            $norm_cache = rtrim(str_replace('\\', '/', $cache_real), '/');
            $target     = trailingslashit($cache_real) . basename((string) $meta[$tid]['mirror_file']);
            $rp         = realpath($target);
            if ($rp && strpos(str_replace('\\', '/', $rp), $norm_cache . '/') === 0) {
                @unlink($rp);
            }
        }
        slf_clear_mirror_meta_entry($meta[$tid]);
        unset($meta[$tid]);
        return true;
    }

    return false;
}

/**
 * Permanently clear all manual items and locally uploaded files (leaving cloud-cache untouched).
 *
 * @return int Count of removed items/files.
 */
function slf_clear_all_local_files() {
    $removed = 0;

    $manual = get_option(SLF_OPTION_KEY, array());
    if (is_array($manual)) {
        $removed += count($manual);
    }
    update_option(SLF_OPTION_KEY, array());

    $meta = get_option(SLF_META_KEY, array());
    if (!is_array($meta)) $meta = array();

    $dir       = slf_get_sync_dir();
    $base      = $dir['path'] ?? '';
    $real_base = $base !== '' ? realpath($base) : false;

    if ($real_base && is_dir($real_base)) {
        $norm_base  = rtrim(str_replace('\\', '/', $real_base), '/');
        $cache_path = $norm_base . '/cloud-cache';
        $it         = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($real_base, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $entry) {
            $ep = str_replace('\\', '/', $entry->getPathname());
            if ($ep === $cache_path || strpos($ep, $cache_path . '/') === 0) {
                continue;
            }
            if ($entry->isFile() || $entry->isLink()) {
                if (@unlink($entry->getPathname())) {
                    $removed++;
                }
            } elseif ($entry->isDir()) {
                $rp_dir = realpath($entry->getPathname());
                if ($rp_dir && $rp_dir !== $real_base && strpos(str_replace('\\', '/', $rp_dir), $norm_base . '/') === 0) {
                    @rmdir($rp_dir);
                }
            }
        }
    }

    foreach (array_keys($meta) as $mid) {
        if (strpos((string) $mid, 'sync_') === 0) {
            unset($meta[$mid]);
        }
    }
    update_option(SLF_META_KEY, $meta);

    return $removed;
}

function slf_mirror_remote_file($id, $url, $filename, $extra = array()) {
    if (empty($url) || strpos($url, '#') === 0) return false;
    $resp = null;

    if (!empty($extra['dropbox_shared_url']) && !empty($extra['dropbox_path']) && !empty($extra['dropbox_token'])) {
        $resp = wp_remote_post('https://content.dropboxapi.com/2/sharing/get_shared_link_file', array(
            'timeout' => 30,
            'headers' => array(
                'Authorization'   => 'Bearer ' . $extra['dropbox_token'],
                'Dropbox-API-Arg' => wp_json_encode(array(
                    'url'  => $extra['dropbox_shared_url'],
                    'path' => $extra['dropbox_path'],
                )),
            ),
        ));
    } else {
        $dl_url = $url;
        if (preg_match('#drive\.google\.com/file/d/([^/]+)#', $url, $gm)) {
            $dl_url = 'https://drive.google.com/uc?export=download&id=' . rawurlencode($gm[1]);
        } elseif (stripos($url, 'dropbox.com') !== false) {
            $dl_url = preg_replace('/([?&])dl=0\b/', '$1dl=1', $url);
            if (strpos($dl_url, 'dl=1') === false) {
                $dl_url .= (strpos($dl_url, '?') !== false ? '&' : '?') . 'dl=1';
            }
        } elseif (stripos($url, '1drv.ms') !== false || stripos($url, 'onedrive.live.com') !== false || stripos($url, 'sharepoint.com') !== false) {
            if (stripos($url, '1drv.ms') !== false) {
                $head = wp_remote_head($url, array('timeout' => 10, 'redirection' => 5));
                if (!is_wp_error($head) && !empty($head['http_response'])) {
                    $eff = $head['http_response']->get_response_object()->url ?? '';
                    if ($eff) $dl_url = $eff;
                }
            }
            if (stripos($dl_url, 'graph.microsoft.com') === false && stripos($dl_url, 'download.aspx') === false && stripos($dl_url, 'tempauth=') === false) {
                $dl_url = preg_replace('/([?&])download=0\b/', '$1download=1', $dl_url);
                if (strpos($dl_url, 'download=1') === false) {
                    $dl_url .= (strpos($dl_url, '?') !== false ? '&' : '?') . 'download=1';
                }
            }
        }
        $args = array('timeout' => 25, 'redirection' => 5);
        if (!empty($extra['onedrive_token']) && stripos($dl_url, 'graph.microsoft.com') !== false) {
            $args['headers'] = array('Authorization' => 'Bearer ' . $extra['onedrive_token']);
        }
        $resp = wp_remote_get($dl_url, $args);
    }

    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) return false;
    $body = wp_remote_retrieve_body($resp);
    if ($body === '' || stripos(substr($body, 0, 256), '<!DOCTYPE html') !== false) return false;

    $dir        = slf_get_sync_dir();
    $cache_dir  = trailingslashit($dir['path']) . 'cloud-cache';
    $cache_url  = trailingslashit($dir['url']) . 'cloud-cache';
    if (!file_exists($cache_dir)) wp_mkdir_p($cache_dir);

    $safe      = sanitize_file_name($filename ?: ($id . '.pdf'));
    if (!slf_is_allowed_upload($safe)) return false;
    $dest_name = sanitize_file_name($id) . '_' . $safe;
    $dest_path = trailingslashit($cache_dir) . $dest_name;
    $new_hash  = sha1($body);

    $meta = get_option(SLF_META_KEY, array());
    if (!is_array($meta)) $meta = array();
    $old_hash = $meta[$id]['mirror_hash'] ?? '';
    if ($old_hash !== $new_hash || !file_exists($dest_path)) {
        file_put_contents($dest_path, $body);
        $meta[$id]['mirror_hash'] = $new_hash;
    }
    $meta[$id]['mirror_url']  = trailingslashit($cache_url) . rawurlencode($dest_name);
    $meta[$id]['mirror_file'] = $dest_name;
    if (array_key_exists('feed_slug', $extra)) {
        $meta[$id]['mirror_feed'] = (string) $extra['feed_slug'];
    }
    if (!empty($extra['snapshot']) && is_array($extra['snapshot'])) {
        $meta[$id]['mirror_snapshot'] = $extra['snapshot'];
    }
    update_option(SLF_META_KEY, $meta);
    return $meta[$id]['mirror_url'];
}

function slf_run_mirror_sync() {
    $s         = slf_get_settings();
    $count     = 0;
    $dbx_tok   = '';
    $dir       = slf_get_sync_dir();
    $cache_dir = trailingslashit($dir['path']) . 'cloud-cache';

    foreach ($s['feeds'] as $feed) {
        $mode = slf_resolve_feed_sync_mode($feed, $s);
        if ($mode === 'direct') continue;

        $feed_slug    = (string) ($feed['slug'] ?? '');
        $items        = slf_fetch_cloud_feed($feed, $s);
        $fetch_ok     = !empty($GLOBALS['slf_last_feed_ok']);
        $live_ids     = array();
        $live_by_name = array();

        foreach ($items as $it) {
            $live_ids[ $it['id'] ] = true;
            $norm_name = slf_normalize_mirror_filename($it['raw_name'] ?? '');
            if ($norm_name !== '') {
                $live_by_name[ $norm_name ] = $it['id'];
            }
            $extra = array(
                'feed_slug' => $feed_slug,
                'snapshot'  => array(
                    'id'       => $it['id'],
                    'date'     => $it['date'] ?? '',
                    'title'    => $it['title'] ?? '',
                    'raw_name' => $it['raw_name'] ?? '',
                    'category' => $it['category'] ?? 'Uncategorized',
                    'project'  => $it['project'] ?? 'Untagged',
                    'file_ext' => $it['file_ext'] ?? 'PDF',
                    'source'   => $it['source'] ?? 'gdrive',
                    'feed'     => $it['feed'] ?? $feed_slug,
                    'badge'    => $it['badge'] ?? ($feed['badge'] ?? 'G'),
                ),
            );
            if (($it['source'] ?? '') === 'dropbox') {
                if ($dbx_tok === '') {
                    $dbx_tok = slf_get_dropbox_access_token($s);
                }
                $extra['dropbox_shared_url'] = $it['dropbox_shared_url'] ?? '';
                $extra['dropbox_path']       = $it['dropbox_path'] ?? '';
                $extra['dropbox_token']      = $dbx_tok;
            } elseif (($it['source'] ?? '') === 'onedrive') {
                $extra['onedrive_token'] = trim($s['onedrive_token'] ?? '');
            }
            if (slf_mirror_remote_file($it['id'], $it['file_url'], $it['raw_name'] ?? ($it['title'] . '.pdf'), $extra)) {
                $count++;
            }
        }

        // Supersede orphaned cached entries when a cloud file is deleted & re-uploaded with the same filename.
        if ($fetch_ok && $feed_slug !== '') {
            $meta       = get_option(SLF_META_KEY, array());
            $meta_dirty = false;
            if (is_array($meta)) {
                foreach (array_keys($meta) as $mid) {
                    if (isset($live_ids[ $mid ])) continue;
                    if (!is_array($meta[ $mid ])) continue;
                    if (($meta[ $mid ]['mirror_feed'] ?? '') !== $feed_slug) continue;
                    $old_norm = slf_normalize_mirror_filename(
                        $meta[ $mid ]['mirror_snapshot']['raw_name'] ?? '',
                        $meta[ $mid ]['mirror_file'] ?? '',
                        $mid
                    );
                    if ($old_norm === '' || !isset($live_by_name[ $old_norm ])) continue;
                    $new_id = $live_by_name[ $old_norm ];
                    if ($new_id === $mid) continue;
                    if (!isset($meta[ $new_id ]) || !is_array($meta[ $new_id ])) {
                        $meta[ $new_id ] = array();
                    }
                    foreach (array('pinned', 'hidden', 'category', 'project', 'title', 'date') as $field) {
                        if (!isset($meta[ $new_id ][ $field ]) && isset($meta[ $mid ][ $field ])) {
                            $meta[ $new_id ][ $field ] = $meta[ $mid ][ $field ];
                        }
                    }
                    $old_dl = intval($meta[ $mid ]['downloads'] ?? 0);
                    if ($old_dl > 0) {
                        $meta[ $new_id ]['downloads'] = intval($meta[ $new_id ]['downloads'] ?? 0) + $old_dl;
                    }
                    if (!empty($meta[ $mid ]['mirror_file'])) {
                        $orphan_path = trailingslashit($cache_dir) . basename($meta[ $mid ]['mirror_file']);
                        if (file_exists($orphan_path)) {
                            @unlink($orphan_path);
                        }
                    }
                    unset($meta[ $mid ]);
                    $meta_dirty = true;
                }
                if ($meta_dirty) {
                    update_option(SLF_META_KEY, $meta);
                }
            }
        }

        // True Mirror: safely prune deleted upstream files ONLY when the feed fetch genuinely succeeded.
        if ($mode === 'mirror' && $fetch_ok && $feed_slug !== '') {
            $meta       = get_option(SLF_META_KEY, array());
            $meta_dirty = false;
            if (is_array($meta)) {
                foreach ($meta as $mid => &$entry) {
                    if (($entry['mirror_feed'] ?? '') !== $feed_slug) continue;
                    if (isset($live_ids[ $mid ])) continue;
                    if (!empty($entry['mirror_file'])) {
                        $orphan_path = trailingslashit($cache_dir) . basename($entry['mirror_file']);
                        if (file_exists($orphan_path)) {
                            @unlink($orphan_path);
                        }
                    }
                    slf_clear_mirror_meta_entry($entry);
                    $meta_dirty = true;
                }
                unset($entry);
                if ($meta_dirty) {
                    update_option(SLF_META_KEY, $meta);
                }
            }
        }
    }

    if (($s['sync_mode'] ?? 'direct') !== 'direct') {
        $manual = get_option(SLF_OPTION_KEY, array());
        if (is_array($manual)) {
            foreach ($manual as $m) {
                $u = $m['file_url'] ?? '';
                if (stripos($u, 'drive.google.com') !== false || stripos($u, 'dropbox.com') !== false || stripos($u, '1drv.ms') !== false || stripos($u, 'onedrive.live.com') !== false || stripos($u, 'sharepoint.com') !== false) {
                    $ext = strtolower($m['file_ext'] ?? 'pdf');
                    if (slf_mirror_remote_file($m['id'], $u, sanitize_title($m['title'] ?? $m['id']) . '.' . $ext)) {
                        $count++;
                    }
                }
            }
        }
    }
    return $count;
}

function slf_reset_mirror_cache($resync = true) {
    $s         = slf_get_settings();
    $dir       = slf_get_sync_dir();
    $cache_dir = trailingslashit($dir['path']) . 'cloud-cache';
    $removed   = 0;

    if (is_dir($cache_dir)) {
        $items = @scandir($cache_dir);
        if (is_array($items)) {
            foreach ($items as $name) {
                if ($name === '.' || $name === '..') continue;
                $path = trailingslashit($cache_dir) . $name;
                if (is_file($path) && @unlink($path)) {
                    $removed++;
                }
            }
        }
    }

    $meta = get_option(SLF_META_KEY, array());
    if (is_array($meta)) {
        foreach ($meta as &$entry) {
            slf_clear_mirror_meta_entry($entry);
        }
        unset($entry);
        update_option(SLF_META_KEY, $meta);
    }

    slf_clear_feed_transients($s['feeds']);

    $resynced = 0;
    if ($resync && slf_has_any_local_sync($s)) {
        $resynced = slf_run_mirror_sync();
    }

    return array(
        'removed_files'  => $removed,
        'resynced_files' => $resynced,
    );
}

add_action(SLF_CRON_HOOK, function () {
    $s = slf_get_settings();
    slf_clear_feed_transients($s['feeds']);
    foreach ($s['feeds'] as $feed) {
        slf_fetch_cloud_feed($feed, $s);
    }
    if (slf_has_any_local_sync($s)) {
        slf_run_mirror_sync();
    }
    $s['last_sync'] = current_time('mysql');
    update_option(SLF_SETTINGS_KEY, $s);
});

function slf_reschedule_cron($freq) {
    $ts = wp_next_scheduled(SLF_CRON_HOOK);
    if ($ts) wp_unschedule_event($ts, SLF_CRON_HOOK);
    if ($freq && $freq !== 'manual') wp_schedule_event(time() + 60, $freq, SLF_CRON_HOOK);
}

function slf_get_sync_dir() {
    $upload = wp_upload_dir();
    return array(
        'path' => trailingslashit($upload['basedir']) . 'starlight-files',
        'url'  => trailingslashit($upload['baseurl']) . 'starlight-files',
    );
}

function slf_detect_from_filename($filename, $cats, $projs) {
    $lower = strtolower($filename);
    $cat   = 'Uncategorized';
    foreach ($cats as $c) {
        $cl = strtolower($c);
        if (strpos($lower, str_replace(' ', '-', $cl)) !== false || strpos($lower, str_replace(' ', '_', $cl)) !== false || strpos($lower, $cl) !== false) {
            $cat = $c;
            break;
        }
    }
    if ($cat === 'Uncategorized') {
        if (preg_match('/agenda|minute/', $lower))                   $cat = 'Agendas & Minutes';
        elseif (preg_match('/regulat|filing|permit|record/', $lower)) $cat = 'Regulatory Filings';
        elseif (preg_match('/map|study|watershed|report/', $lower))   $cat = 'Maps & Studies';
        elseif (preg_match('/ordinance|court|legal/', $lower))        $cat = 'Ordinances & Court';
    }
    $proj = 'Untagged';
    foreach ($projs as $p) {
        $pl = strtolower($p);
        if (strpos($lower, str_replace(' ', '-', $pl)) !== false || strpos($lower, str_replace(' ', '_', $pl)) !== false || strpos($lower, $pl) !== false) {
            $proj = $p;
            break;
        }
    }
    return array('category' => $cat, 'project' => $proj);
}

function slf_parse_filename($filename, $fallback_mtime = 0) {
    $ext  = strtoupper(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'PDF';
    $stem = pathinfo($filename, PATHINFO_FILENAME);

    $date = $fallback_mtime ? gmdate('Y-m-d', $fallback_mtime) : current_time('Y-m-d');
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[_\-\s]+(.+)$/', $stem, $m)) {
        $date = $m[1];
        $stem = $m[2];
    } elseif (preg_match('/^(\d{4})(\d{2})(\d{2})[_\-\s]+(.+)$/', $stem, $m)) {
        $date = $m[1] . '-' . $m[2] . '-' . $m[3];
        $stem = $m[4];
    }

    $project = 'Untagged';
    if (preg_match('/^(Project[_\-\s]?River|Project[_\-\s]?MidSpan)[_\-\s]+(.+)$/i', $stem, $pm)) {
        $project = ucwords(str_replace(array('_', '-'), ' ', $pm[1]));
        $stem    = $pm[2];
    }

    $title = trim(preg_replace('/[_\-]+/', ' ', $stem));
    $title = $title !== '' ? ucwords($title) : $filename;

    return array('date' => $date, 'title' => $title, 'project' => $project, 'ext' => $ext);
}

function slf_scan_local_folder() {
    $dir  = slf_get_sync_dir();
    $base = $dir['path'];
    $burl = $dir['url'];
    if (!is_dir($base)) return array();

    $s       = slf_get_settings();
    $infer   = !empty($s['folder_infer_cat']);
    $meta    = get_option(SLF_META_KEY, array());
    $found   = array();
    $allowed = array('pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'zip', 'png', 'jpg', 'jpeg');

    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile()) continue;
        $ext = strtolower($file->getExtension());
        if (!in_array($ext, $allowed, true)) continue;

        $full  = str_replace('\\', '/', $file->getPathname());
        $rel   = ltrim(str_replace(str_replace('\\', '/', $base), '', $full), '/');
        if (strpos($rel, 'cloud-cache/') === 0) continue;
        $parts = explode('/', $rel);
        $cat   = ($infer && count($parts) > 1) ? $parts[0] : 'Uncategorized';

        $parsed = slf_parse_filename($file->getFilename(), $file->getMTime());
        $id     = 'sync_' . md5($rel);
        $m      = $meta[$id] ?? array();

        $found[] = array(
            'id'       => $id,
            'source'   => 'folder',
            'feed'     => 'local',
            'date'     => $m['date'] ?? $parsed['date'],
            'title'    => $m['title'] ?? $parsed['title'],
            'category' => $m['category'] ?? $cat,
            'project'  => $m['project'] ?? $parsed['project'],
            'file_url' => trailingslashit($burl) . implode('/', array_map('rawurlencode', $parts)),
            'file_ext' => $parsed['ext'],
            'pinned'   => !empty($m['pinned']) ? 1 : 0,
            'hidden'   => !empty($m['hidden']) ? 1 : 0,
        );
    }
    return $found;
}

function slf_fetch_gdrive_public($feed) {
    $GLOBALS['slf_last_feed_ok'] = false;
    $folder_url = $feed['url'] ?? '';
    if (empty($folder_url)) return array();
    if (!preg_match('/(?:folders\/|id=)([a-zA-Z0-9_-]{10,})/', $folder_url, $m)) return array();

    $folder_id = $m[1];
    $cache_key = 'slf_gdrive_' . md5($folder_id);
    $cached    = get_transient($cache_key);
    if (is_array($cached)) {
        $GLOBALS['slf_last_feed_ok'] = true;
        return $cached;
    }

    $s           = slf_get_settings();
    $infer_cat   = !empty($s['folder_infer_cat']);
    $meta        = get_option(SLF_META_KEY, array());
    $out         = array();
    $visited     = array($folder_id => true);
    $seen_files  = array();
    $max_depth   = 3;
    $max_folders = 25;
    $queue       = array(
        array('id' => $folder_id, 'folder_name' => '', 'depth' => 0),
    );

    while (!empty($queue)) {
        $current         = array_shift($queue);
        $cur_id          = $current['id'];
        $cur_folder_name = $current['folder_name'];
        $cur_depth       = $current['depth'];

        $resp = wp_remote_get('https://drive.google.com/embeddedfolderview?id=' . rawurlencode($cur_id) . '#list', array('timeout' => 10));
        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
            if ($cur_depth === 0) {
                return array();
            }
            continue;
        }
        if ($cur_depth === 0) {
            $GLOBALS['slf_last_feed_ok'] = true;
        }

        $html = wp_remote_retrieve_body($resp);

        if (preg_match_all('/<a[^>]+href="(https:\/\/drive\.google\.com\/file\/d\/([^"\/]+)\/[^"]*)"[^>]*>.*?<div class="flip-entry-title">([^<]+)<\/div>/s', $html, $matches, PREG_SET_ORDER)) {
            $inferred_cat = ($infer_cat && $cur_folder_name !== '') ? sanitize_text_field($cur_folder_name) : '';
            $default_cat  = ($inferred_cat !== '') ? $inferred_cat : (!empty($feed['category']) ? $feed['category'] : 'Uncategorized');

            foreach ($matches as $row) {
                $gid = $row[2];
                if (isset($seen_files[$gid])) {
                    continue;
                }
                $seen_files[$gid] = true;

                $url    = html_entity_decode($row[1], ENT_QUOTES);
                $raw    = trim(html_entity_decode($row[3], ENT_QUOTES));
                $parsed = slf_parse_filename($raw);
                $id     = 'gd_' . md5($gid);
                $mm     = $meta[$id] ?? array();
                $out[]  = array(
                    'id'        => $id,
                    'gdrive_id' => $gid,
                    'raw_name'  => $raw,
                    'source'    => 'gdrive',
                    'feed'      => $feed['slug'] ?? 'google-drive',
                    'date'      => $mm['date'] ?? $parsed['date'],
                    'title'     => $mm['title'] ?? $parsed['title'],
                    'category'  => $mm['category'] ?? $default_cat,
                    'project'   => $mm['project'] ?? (!empty($feed['project']) ? $feed['project'] : $parsed['project']),
                    'file_url'  => $url,
                    'file_ext'  => $parsed['ext'],
                    'pinned'    => !empty($mm['pinned']) ? 1 : 0,
                    'hidden'    => !empty($mm['hidden']) ? 1 : 0,
                );
            }
        }

        if ($cur_depth < $max_depth && preg_match_all('/<a[^>]+href="https:\/\/drive\.google\.com\/drive\/folders\/([a-zA-Z0-9_-]{10,})[^"]*"[^>]*>.*?<div class="flip-entry-title">([^<]+)<\/div>/s', $html, $sub_matches, PREG_SET_ORDER)) {
            foreach ($sub_matches as $sub) {
                if (count($visited) >= $max_folders) {
                    break;
                }
                $sub_id = $sub[1];
                if (isset($visited[$sub_id])) {
                    continue;
                }
                $visited[$sub_id] = true;
                $sub_name         = trim(html_entity_decode($sub[2], ENT_QUOTES));
                $queue[]          = array(
                    'id'          => $sub_id,
                    'folder_name' => $sub_name,
                    'depth'       => $cur_depth + 1,
                );
            }
        }
    }

    set_transient($cache_key, $out, 15 * MINUTE_IN_SECONDS);
    return $out;
}

function slf_fetch_dropbox_public_zip($feed) {
    $GLOBALS['slf_last_feed_ok'] = false;
    $folder_url = trim($feed['url'] ?? '');
    if ($folder_url === '' || stripos($folder_url, 'dropbox.com') === false) return array();
    if (!class_exists('ZipArchive')) return array();

    $cache_key = 'slf_dbx_' . md5($folder_url);
    $cached    = get_transient($cache_key);
    if (is_array($cached)) {
        $GLOBALS['slf_last_feed_ok'] = true;
        return $cached;
    }

    $dl_url = preg_replace('/([?&])dl=0\b/', '$1dl=1', $folder_url);
    if (strpos($dl_url, 'dl=1') === false) {
        $dl_url .= (strpos($dl_url, '?') !== false ? '&' : '?') . 'dl=1';
    }

    $resp = wp_remote_get($dl_url, array('timeout' => 45, 'redirection' => 5));
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) return array();
    $body = wp_remote_retrieve_body($resp);
    if (strlen($body) < 22 || substr($body, 0, 2) !== 'PK') return array();

    $dir       = slf_get_sync_dir();
    $cache_dir = trailingslashit($dir['path']) . 'cloud-cache';
    $cache_url = trailingslashit($dir['url']) . 'cloud-cache';
    if (!file_exists($cache_dir)) wp_mkdir_p($cache_dir);

    $tmp_zip = trailingslashit($cache_dir) . 'tmp_' . md5($folder_url) . '.zip';
    if (file_put_contents($tmp_zip, $body) === false) return array();

    $zip = new ZipArchive();
    $out = array();
    if ($zip->open($tmp_zip) === true) {
        $s          = slf_get_settings();
        $infer_cat  = !empty($s['folder_infer_cat']);
        $meta       = get_option(SLF_META_KEY, array());
        if (!is_array($meta)) $meta = array();
        $meta_dirty = false;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat || empty($stat['name'])) continue;
            $entry_name = str_replace('\\', '/', $stat['name']);
            if (substr($entry_name, -1) === '/') continue;
            if (strpos($entry_name, '__MACOSX/') !== false) continue;
            $base = basename($entry_name);
            if ($base === '' || $base[0] === '.') continue;
            if (!slf_is_allowed_upload($base)) continue;

            $stream = $zip->getFromIndex($i);
            if ($stream === false) continue;

            $id        = 'dbx_' . md5($folder_url . '/' . $entry_name);
            $safe      = sanitize_file_name($base);
            $dest_name = $id . '_' . $safe;
            $dest_path = trailingslashit($cache_dir) . $dest_name;
            $new_hash  = sha1($stream);
            $old_hash  = $meta[$id]['mirror_hash'] ?? '';
            if ($old_hash !== $new_hash || !file_exists($dest_path)) {
                file_put_contents($dest_path, $stream);
                $meta[$id]['mirror_hash'] = $new_hash;
                $meta_dirty = true;
            }
            $local_url = trailingslashit($cache_url) . rawurlencode($dest_name);
            if (($meta[$id]['mirror_url'] ?? '') !== $local_url) {
                $meta[$id]['mirror_url'] = $local_url;
                $meta_dirty = true;
            }

            $mtime  = !empty($stat['mtime']) ? intval($stat['mtime']) : 0;
            $parsed = slf_parse_filename($base, $mtime);
            $sub    = trim(dirname($entry_name), './');
            $inferred_cat = ($infer_cat && $sub !== '') ? sanitize_text_field(basename($sub)) : '';
            $mm     = $meta[$id] ?? array();

            $out[] = array(
                'id'       => $id,
                'raw_name' => $base,
                'source'   => 'dropbox',
                'feed'     => $feed['slug'] ?? 'dropbox',
                'badge'    => $feed['badge'] ?? 'D',
                'date'     => $mm['date'] ?? $parsed['date'],
                'title'    => $mm['title'] ?? $parsed['title'],
                'category' => $mm['category'] ?? ($inferred_cat !== '' ? $inferred_cat : ($feed['category'] ?: 'Uncategorized')),
                'project'  => $mm['project'] ?? ($feed['project'] ?: $parsed['project']),
                'file_url' => $local_url,
                'file_ext' => $parsed['ext'],
                'pinned'   => !empty($mm['pinned']) ? 1 : 0,
                'hidden'   => !empty($mm['hidden']) ? 1 : 0,
            );
        }
        $zip->close();
        $GLOBALS['slf_last_feed_ok'] = true;
        if ($meta_dirty) {
            update_option(SLF_META_KEY, $meta);
        }
    }
    @unlink($tmp_zip);
    set_transient($cache_key, $out, 15 * MINUTE_IN_SECONDS);
    return $out;
}

function slf_get_dropbox_access_token($settings = null) {
    if (!is_array($settings)) {
        $settings = slf_get_settings();
    }
    $app_key    = trim($settings['dropbox_app_key'] ?? '');
    $app_secret = trim($settings['dropbox_app_secret'] ?? '');
    $refresh    = trim($settings['dropbox_refresh_token'] ?? '');

    if ($app_key !== '' && $app_secret !== '' && $refresh !== '') {
        $tkey   = 'slf_dbx_oauth_tok_' . md5($app_key . '|' . $refresh);
        $cached = get_transient($tkey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $resp = wp_remote_post('https://api.dropboxapi.com/oauth2/token', array(
            'timeout' => 15,
            'body'    => array(
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refresh,
                'client_id'     => $app_key,
                'client_secret' => $app_secret,
            ),
        ));
        if (!is_wp_error($resp) && wp_remote_retrieve_response_code($resp) === 200) {
            $data = json_decode(wp_remote_retrieve_body($resp), true);
            if (!empty($data['access_token']) && is_string($data['access_token'])) {
                $ttl = max(300, intval($data['expires_in'] ?? 14400) - 900);
                set_transient($tkey, $data['access_token'], $ttl);
                return $data['access_token'];
            }
        }
    }

    return trim($settings['dropbox_token'] ?? '');
}

function slf_fetch_dropbox_folder($feed, $token) {
    $GLOBALS['slf_last_feed_ok'] = false;
    $folder_url = trim($feed['url'] ?? '');
    $token      = trim($token ?? '');
    if ($folder_url === '' || stripos($folder_url, 'dropbox.com') === false) return array();
    if ($token === '') {
        return slf_fetch_dropbox_public_zip($feed);
    }

    $cache_key = 'slf_dbx_' . md5($folder_url);
    $cached    = get_transient($cache_key);
    if (is_array($cached)) {
        $GLOBALS['slf_last_feed_ok'] = true;
        return $cached;
    }

    $headers = array(
        'Authorization' => 'Bearer ' . $token,
        'Content-Type'  => 'application/json',
    );
    $entries = array();
    $resp    = wp_remote_post('https://api.dropboxapi.com/2/files/list_folder', array(
        'timeout' => 15,
        'headers' => $headers,
        'body'    => wp_json_encode(array(
            'path'            => '',
            'shared_link'     => array('url' => $folder_url),
            'recursive'       => false,
            'include_deleted' => false,
        )),
    ));
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
        return slf_fetch_dropbox_public_zip($feed);
    }

    $data = json_decode(wp_remote_retrieve_body($resp), true);
    if (!is_array($data)) {
        return array();
    }
    $GLOBALS['slf_last_feed_ok'] = true;
    if (empty($data['entries'])) {
        set_transient($cache_key, array(), 5 * MINUTE_IN_SECONDS);
        return array();
    }
    $entries = $data['entries'];
    $pages   = 0;
    while (!empty($data['has_more']) && !empty($data['cursor']) && $pages < 5) {
        $pages++;
        $next = wp_remote_post('https://api.dropboxapi.com/2/files/list_folder/continue', array(
            'timeout' => 15,
            'headers' => $headers,
            'body'    => wp_json_encode(array('cursor' => $data['cursor'])),
        ));
        if (is_wp_error($next) || wp_remote_retrieve_response_code($next) !== 200) break;
        $data = json_decode(wp_remote_retrieve_body($next), true);
        if (!is_array($data) || empty($data['entries'])) break;
        $entries = array_merge($entries, $data['entries']);
    }

    $meta = get_option(SLF_META_KEY, array());
    $out  = array();
    foreach ($entries as $e) {
        if (($e['.tag'] ?? '') !== 'file') continue;
        $raw    = $e['name'] ?? '';
        if ($raw === '') continue;
        $mtime  = !empty($e['server_modified']) ? strtotime($e['server_modified']) : 0;
        $parsed = slf_parse_filename($raw, $mtime);
        $id     = 'dbx_' . md5(($e['id'] ?? '') !== '' ? $e['id'] : ($folder_url . '/' . $raw));
        $mm     = $meta[$id] ?? array();
        $out[]  = array(
            'id'                 => $id,
            'raw_name'           => $raw,
            'source'             => 'dropbox',
            'feed'               => $feed['slug'] ?? 'dropbox',
            'badge'              => $feed['badge'] ?? 'D',
            'dropbox_shared_url' => $folder_url,
            'dropbox_path'       => '/' . ltrim($raw, '/'),
            'date'               => $mm['date'] ?? $parsed['date'],
            'title'              => $mm['title'] ?? $parsed['title'],
            'category'           => $mm['category'] ?? ($feed['category'] ?: 'Uncategorized'),
            'project'            => $mm['project'] ?? ($feed['project'] ?: $parsed['project']),
            'file_url'           => $folder_url,
            'file_ext'           => $parsed['ext'],
            'pinned'             => !empty($mm['pinned']) ? 1 : 0,
            'hidden'             => !empty($mm['hidden']) ? 1 : 0,
        );
    }
    set_transient($cache_key, $out, 15 * MINUTE_IN_SECONDS);
    return $out;
}

function slf_fetch_onedrive_folder($feed, $token) {
    $GLOBALS['slf_last_feed_ok'] = false;
    $folder_url = trim($feed['url'] ?? '');
    $token      = trim($token ?? '');
    if ($folder_url === '' || $token === '') return array();
    if (stripos($folder_url, '1drv.ms') === false && stripos($folder_url, 'onedrive.live.com') === false && stripos($folder_url, 'sharepoint.com') === false) {
        return array();
    }

    $cache_key = 'slf_od_' . md5($folder_url);
    $cached    = get_transient($cache_key);
    if (is_array($cached)) {
        $GLOBALS['slf_last_feed_ok'] = true;
        return $cached;
    }

    $share_id = 'u!' . rtrim(strtr(base64_encode($folder_url), '+/', '-_'), '=');
    $endpoint = 'https://graph.microsoft.com/v1.0/shares/' . rawurlencode($share_id) . '/driveItem/children?$top=200';
    $resp     = wp_remote_get($endpoint, array(
        'timeout' => 15,
        'headers' => array(
            'Authorization' => 'Bearer ' . $token,
            'Accept'        => 'application/json',
        ),
    ));
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) return array();

    $data = json_decode(wp_remote_retrieve_body($resp), true);
    if (!is_array($data)) {
        return array();
    }
    $GLOBALS['slf_last_feed_ok'] = true;
    if (empty($data['value'])) {
        set_transient($cache_key, array(), 5 * MINUTE_IN_SECONDS);
        return array();
    }

    $meta = get_option(SLF_META_KEY, array());
    $out  = array();
    foreach ($data['value'] as $e) {
        if (!isset($e['file'])) continue;
        $raw    = $e['name'] ?? '';
        if ($raw === '') continue;
        $mtime  = !empty($e['lastModifiedDateTime']) ? strtotime($e['lastModifiedDateTime']) : 0;
        $parsed = slf_parse_filename($raw, $mtime);
        $id     = 'od_' . md5(($e['id'] ?? '') !== '' ? $e['id'] : ($folder_url . '/' . $raw));
        $mm     = $meta[$id] ?? array();
        $dl     = $e['@microsoft.graph.downloadUrl'] ?? ($e['webUrl'] ?? $folder_url);
        $out[]  = array(
            'id'       => $id,
            'raw_name' => $raw,
            'source'   => 'onedrive',
            'feed'     => $feed['slug'] ?? 'onedrive',
            'badge'    => $feed['badge'] ?? 'O',
            'date'     => $mm['date'] ?? $parsed['date'],
            'title'    => $mm['title'] ?? $parsed['title'],
            'category' => $mm['category'] ?? ($feed['category'] ?: 'Uncategorized'),
            'project'  => $mm['project'] ?? ($feed['project'] ?: $parsed['project']),
            'file_url' => $dl,
            'file_ext' => $parsed['ext'],
            'pinned'   => !empty($mm['pinned']) ? 1 : 0,
            'hidden'   => !empty($mm['hidden']) ? 1 : 0,
        );
    }
    set_transient($cache_key, $out, 15 * MINUTE_IN_SECONDS);
    return $out;
}

function slf_fetch_cloud_feed($feed, $settings = null) {
    $GLOBALS['slf_last_feed_ok'] = false;
    if (!is_array($settings)) $settings = slf_get_settings();
    $u = $feed['url'] ?? '';
    if ($u === '') return array();
    if (stripos($u, 'dropbox.com') !== false) {
        return slf_fetch_dropbox_folder($feed, slf_get_dropbox_access_token($settings));
    }
    if (stripos($u, '1drv.ms') !== false || stripos($u, 'onedrive.live.com') !== false || stripos($u, 'sharepoint.com') !== false) {
        return slf_fetch_onedrive_folder($feed, $settings['onedrive_token'] ?? '');
    }
    return slf_fetch_gdrive_public($feed);
}

function slf_matches_exclude($title, $source_badge, $rules_str) {
    if (trim($rules_str) === '') return false;
    $rules = array_filter(array_map('trim', explode(',', $rules_str)));
    foreach ($rules as $rule) {
        if (strpos($rule, ':') !== false) {
            list($prefix, $pat) = array_map('trim', explode(':', $rule, 2));
            if (strcasecmp($prefix, $source_badge) !== 0) continue;
        } else {
            $pat = $rule;
        }
        $regex = '/^' . str_replace(array('\*', '%'), '.*', preg_quote($pat, '/')) . '$/i';
        if (preg_match($regex, $title)) return true;
    }
    return false;
}

function slf_get_files($include_hidden = false) {
    $manual = get_option(SLF_OPTION_KEY, array());
    if (!is_array($manual)) $manual = array();
    foreach ($manual as &$item) {
        $item['source'] = $item['source'] ?? 'manual';
        $item['feed']   = $item['feed'] ?? 'local';
        $u              = $item['file_url'] ?? '';
        if (stripos($u, 'drive.google.com') !== false)      $item['badge'] = 'G';
        elseif (stripos($u, 'dropbox.com') !== false)       $item['badge'] = 'D';
        elseif (stripos($u, '1drv.ms') !== false || stripos($u, 'onedrive.live.com') !== false || stripos($u, 'sharepoint.com') !== false) $item['badge'] = 'O';
        else                                                $item['badge'] = 'L';
    }
    unset($item);

    $s      = slf_get_settings();
    $synced = slf_scan_local_folder();
    foreach ($synced as &$sy) { $sy['badge'] = 'L'; }
    unset($sy);

    $cloud = array();
    foreach ($s['feeds'] as $feed) {
        $items = slf_fetch_cloud_feed($feed, $s);
        foreach ($items as &$cf) {
            if (empty($cf['badge'])) {
                $cf['badge'] = $feed['badge'] ?? 'G';
            }
        }
        unset($cf);
        $cloud = array_merge($cloud, $items);
    }

    $all        = array_merge($manual, $synced, $cloud);
    $meta       = get_option(SLF_META_KEY, array());
    if (!is_array($meta)) $meta = array();
    $feed_modes = array();
    foreach ($s['feeds'] as $fd) {
        if (!empty($fd['slug'])) {
            $feed_modes[ $fd['slug'] ] = slf_resolve_feed_sync_mode($fd, $s);
        }
    }
    $present_ids = array();
    $rules       = $s['exclude_rules'] ?? '';
    foreach ($all as &$item) {
        $iid = $item['id'];
        $present_ids[ $iid ] = true;
        $item['downloads'] = intval($meta[ $iid ]['downloads'] ?? 0);
        $src = $item['source'] ?? 'manual';
        $eff_mode = ($src === 'manual')
            ? ($s['sync_mode'] ?? 'direct')
            : ($feed_modes[ $item['feed'] ?? '' ] ?? ($s['sync_mode'] ?? 'direct'));
        if ($eff_mode !== 'direct' && !empty($meta[ $iid ]['mirror_url'])) {
            $item['file_url'] = $meta[ $iid ]['mirror_url'];
        }
        if (slf_matches_exclude($item['title'] ?? '', $item['badge'] ?? 'L', $rules)) {
            $item['hidden'] = 1;
        }
    }
    unset($item);

    // Incremental archive retention: keep previously mirrored files whose cloud feed removed them.
    foreach ($meta as $mid => $m) {
        if (isset($present_ids[ $mid ])) continue;
        if (empty($m['mirror_url']) || empty($m['mirror_snapshot']) || !is_array($m['mirror_snapshot'])) continue;
        $m_feed = (string) ($m['mirror_feed'] ?? ($m['mirror_snapshot']['feed'] ?? ''));
        $m_mode = $feed_modes[ $m_feed ] ?? ($s['sync_mode'] ?? 'direct');
        if ($m_mode !== 'incremental') continue;
        $snap = $m['mirror_snapshot'];
        $arch = array(
            'id'       => $mid,
            'source'   => $snap['source'] ?? 'gdrive',
            'feed'     => $m_feed,
            'badge'    => $snap['badge'] ?? 'G',
            'date'     => $m['date'] ?? ($snap['date'] ?? ''),
            'title'    => $m['title'] ?? ($snap['title'] ?? $mid),
            'category' => $m['category'] ?? ($snap['category'] ?? 'Uncategorized'),
            'project'  => $m['project'] ?? ($snap['project'] ?? 'Untagged'),
            'file_url' => $m['mirror_url'],
            'file_ext' => $snap['file_ext'] ?? 'PDF',
            'pinned'    => !empty($m['pinned']) ? 1 : 0,
            'hidden'    => !empty($m['hidden']) ? 1 : 0,
            'downloads' => intval($m['downloads'] ?? 0),
            'archived'  => 1,
        );
        if (slf_matches_exclude($arch['title'], $arch['badge'], $rules)) {
            $arch['hidden'] = 1;
        }
        $all[] = $arch;
    }

    if (!$include_hidden) {
        $all = array_values(array_filter($all, function ($f) { return empty($f['hidden']); }));
    }

    usort($all, function ($a, $b) {
        $pa = !empty($a['pinned']) ? 1 : 0;
        $pb = !empty($b['pinned']) ? 1 : 0;
        if ($pa !== $pb) return $pb - $pa;
        return strcmp($b['date'] ?? '', $a['date'] ?? '');
    });
    return $all;
}

function slf_output_frontend_css() {
    $s      = slf_get_settings();
    $accent = esc_attr($s['accent_color'] ?: '#15803d');
    $bg     = esc_attr($s['card_bg'] ?: '#ffffff');
    $txt    = esc_attr($s['text_color'] ?: '#1e293b');
    $rad    = esc_attr($s['border_radius'] ?: '10px');
    ?>
    <style id="starlight-files-css">
      .hf-docs-controls { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin: 14px 0 20px; }
      .hf-docs-search { flex: 1 1 260px; padding: 10px 14px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 0.98rem; background: #fff; }
      .hf-docs-filters { display: flex; flex-wrap: wrap; gap: 8px; }
      .hf-filter-btn { padding: 8px 16px; border: 1px solid #cbd5e1; background: #f8fafc; color: <?php echo $txt; ?>; border-radius: 999px; cursor: pointer; font-weight: 600; font-size: 0.9rem; }
      .hf-filter-btn.active { background: <?php echo $accent; ?>; color: #ffffff; border-color: <?php echo $accent; ?>; }
      .hf-docs-table { width: 100%; border-collapse: collapse; margin-top: 10px; background: <?php echo $bg; ?>; color: <?php echo $txt; ?>; border: 1px solid #e2e8f0; border-radius: <?php echo $rad; ?>; overflow: hidden; }
      .hf-docs-table th, .hf-docs-table td { padding: 13px 16px; text-align: left; border-bottom: 1px solid #e2e8f0; }
      .hf-docs-table th { background: #f1f5f9; color: <?php echo $txt; ?>; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.04em; }
      .hf-doc-badge { display: inline-block; padding: 0; font-size: 0.85rem; font-weight: 600; background: transparent; color: <?php echo $accent; ?>; }
      .hf-doc-dl { display: inline-block; padding: 6px 14px; background: <?php echo $accent; ?>; color: #ffffff !important; border-radius: 6px; text-decoration: none !important; font-size: 0.85rem; font-weight: 600; }
      .slf-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 18px; margin-top: 14px; }
      .slf-card { background: <?php echo $bg; ?>; color: <?php echo $txt; ?>; border: 1px solid #e2e8f0; border-top: 4px solid <?php echo $accent; ?>; border-radius: <?php echo $rad; ?>; padding: 18px; display: flex; flex-direction: column; }
      .slf-card-meta { font-size: 0.82rem; color: #64748b; margin-bottom: 6px; }
      .slf-card h4 { margin: 0 0 10px; color: #0f3d2e; font-size: 1.05rem; flex-grow: 1; }
      .slf-card-foot { display: flex; justify-content: space-between; align-items: center; margin-top: 10px; }
      .slf-minimal { list-style: none; padding: 0; margin: 14px 0 0; border-top: 1px solid #e2e8f0; }
      .slf-minimal li { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; padding: 11px 4px; border-bottom: 1px solid #e2e8f0; }
      .slf-minimal-left { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
      .slf-minimal-date { font-family: monospace; color: #475569; font-size: 0.9rem; }
      @media (max-width: 720px) {
        .hf-docs-controls { flex-direction: column; align-items: stretch; }
        .hf-docs-search { flex: 0 0 auto !important; width: 100%; height: 42px !important; box-sizing: border-box; }
        .hf-docs-table, .hf-docs-table tbody, .hf-docs-table tr, .hf-docs-table td { display: block; width: 100%; box-sizing: border-box; }
        .hf-docs-table { border: 0; background: transparent; }
        .hf-docs-table thead { display: none; }
        .hf-docs-table tr { border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; background: #ffffff; box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04); }
        .hf-docs-table td { border: 0; padding: 4px 0; }
        .hf-doc-dl { display: block; text-align: center; margin-top: 8px; padding: 9px 14px; }
      }
      <?php if (!empty($s['custom_css'])) echo wp_strip_all_tags($s['custom_css']); ?>
    </style>
    <?php
}
add_action('wp_head', 'slf_output_frontend_css');
add_action('admin_head', function () {
    if (isset($_GET['page']) && $_GET['page'] === 'starlight-files-settings') {
        slf_output_frontend_css();
    }
});

add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos($hook, 'starlight-files') !== false) {
        wp_enqueue_media();
    }
});

add_shortcode('starlight_files', function ($atts) {
    $s    = slf_get_settings();
    $atts = shortcode_atts(array(
        'tag'      => '',
        'category' => '',
        'feed'     => '',
        'theme'    => $s['theme'] ?? 'table',
        'featured' => '',
        'starred'  => '',
    ), $atts, 'starlight_files');

    $files = slf_get_files(false);
    if ($atts['featured'] === 'true' || $atts['starred'] === 'true') {
        $files = array_values(array_filter($files, function ($f) { return !empty($f['pinned']); }));
    }
    if ($atts['feed'] !== '') {
        $fd = sanitize_title($atts['feed']);
        $files = array_values(array_filter($files, function ($f) use ($fd) { return sanitize_title($f['feed'] ?? '') === $fd; }));
    }
    if ($atts['tag'] !== '') {
        $tag = strtolower(trim($atts['tag']));
        $files = array_values(array_filter($files, function ($f) use ($tag) {
            return strtolower(trim($f['project'] ?? '')) === $tag || sanitize_title($f['project'] ?? '') === sanitize_title($tag);
        }));
    }
    if ($atts['category'] !== '') {
        $cat = strtolower(trim($atts['category']));
        $files = array_values(array_filter($files, function ($f) use ($cat) { return strtolower(trim($f['category'] ?? '')) === $cat; }));
    }

    $cats = array();
    foreach ($files as $f) {
        if (!empty($f['category']) && !in_array($f['category'], $cats, true)) $cats[] = $f['category'];
    }

    $uid   = 'slf_' . wp_rand(1000, 9999);
    $theme = in_array($atts['theme'], array('table', 'cards', 'minimal'), true) ? $atts['theme'] : 'table';
    ob_start();
    ?>
    <div class="slf-wrap" id="<?php echo esc_attr($uid); ?>">
      <div class="hf-docs-controls">
        <input type="search" class="hf-docs-search slf-search" placeholder="Search documents by title, project, or keyword..." oninput="slfFilter('<?php echo esc_js($uid); ?>')">
        <?php if (count($cats) > 1) : ?>
        <div class="hf-docs-filters">
          <button type="button" class="hf-filter-btn active" onclick="slfSetCat('<?php echo esc_js($uid); ?>', 'all', this)">All</button>
          <?php foreach ($cats as $c) : ?>
            <button type="button" class="hf-filter-btn" onclick="slfSetCat('<?php echo esc_js($uid); ?>', '<?php echo esc_js(strtolower($c)); ?>', this)"><?php echo esc_html($c); ?></button>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>

      <?php if (empty($files)) : ?>
        <p>No documents published yet.</p>
      <?php elseif ($theme === 'cards') : ?>
        <div class="slf-cards">
          <?php foreach ($files as $f) : $cat_slug = strtolower($f['category'] ?? ''); $ext = strtoupper($f['file_ext'] ?: 'PDF'); $tag_label = (!empty($f['project']) && $f['project'] !== 'Untagged') ? $f['project'] : ''; ?>
          <div class="slf-card slf-item" data-cat="<?php echo esc_attr($cat_slug); ?>">
            <div class="slf-card-meta"><?php echo esc_html($f['date']); ?><?php if ($tag_label !== '') : ?> &bull; <?php echo esc_html($tag_label); ?><?php endif; ?></div>
            <h4><?php if (!empty($f['pinned'])) : ?><span style="color:#d97706;">&#9733; </span><?php endif; ?><?php echo esc_html($f['title']); ?></h4>
            <div class="slf-card-foot">
              <span class="hf-doc-badge"><?php echo esc_html($f['category']); ?></span>
              <a class="hf-doc-dl" href="<?php echo esc_url(slf_get_download_url($f)); ?>" target="_blank" rel="noopener"><?php echo esc_html($ext); ?></a><?php if (!empty($s['show_downloads'])) : ?><span class="slf-dl-count" style="font-size:0.78rem;color:#64748b;margin-left:6px;" title="Downloads">&#8595; <?php echo intval($f['downloads'] ?? 0); ?></span><?php endif; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php elseif ($theme === 'minimal') : ?>
        <ul class="slf-minimal">
          <?php foreach ($files as $f) : $cat_slug = strtolower($f['category'] ?? ''); $ext = strtoupper($f['file_ext'] ?: 'PDF'); ?>
          <li class="slf-item" data-cat="<?php echo esc_attr($cat_slug); ?>">
            <div class="slf-minimal-left">
              <span class="slf-minimal-date"><?php echo esc_html($f['date']); ?></span>
              <strong><?php if (!empty($f['pinned'])) : ?><span style="color:#d97706;">&#9733; </span><?php endif; ?><?php echo esc_html($f['title']); ?></strong>
              <span class="hf-doc-badge"><?php echo esc_html($f['category']); ?></span>
            </div>
            <span><a class="hf-doc-dl" href="<?php echo esc_url(slf_get_download_url($f)); ?>" target="_blank" rel="noopener"><?php echo esc_html($ext); ?></a><?php if (!empty($s['show_downloads'])) : ?><span class="slf-dl-count" style="font-size:0.78rem;color:#64748b;margin-left:6px;" title="Downloads">&#8595; <?php echo intval($f['downloads'] ?? 0); ?></span><?php endif; ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
      <?php else : ?>
        <table class="hf-docs-table">
          <thead><tr><th>Date</th><th>Document Title</th><th>Category</th><th>Tags</th><th>File</th></tr></thead>
          <tbody>
            <?php foreach ($files as $f) : $cat_slug = strtolower($f['category'] ?? ''); $ext = strtoupper($f['file_ext'] ?: 'PDF'); $tag_label = (!empty($f['project']) && $f['project'] !== 'Untagged') ? $f['project'] : ''; ?>
            <tr class="slf-item" data-cat="<?php echo esc_attr($cat_slug); ?>">
              <td><?php echo esc_html($f['date']); ?></td>
              <td><?php if (!empty($f['pinned'])) : ?><span title="Starred Document" style="color:#d97706;font-weight:700;">&#9733; </span><?php endif; ?><?php echo esc_html($f['title']); ?></td>
              <td><span class="hf-doc-badge"><?php echo esc_html($f['category']); ?></span></td>
              <td><?php echo esc_html($tag_label); ?></td>
              <td><a class="hf-doc-dl" href="<?php echo esc_url(slf_get_download_url($f)); ?>" target="_blank" rel="noopener"><?php echo esc_html($ext); ?></a><?php if (!empty($s['show_downloads'])) : ?><span class="slf-dl-count" style="font-size:0.78rem;color:#64748b;margin-left:6px;" title="Downloads">&#8595; <?php echo intval($f['downloads'] ?? 0); ?></span><?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
    <script>
      window.slfState = window.slfState || {};
      function slfSetCat(uid, cat, btn) {
        window.slfState[uid] = cat;
        var wrap = document.getElementById(uid);
        wrap.querySelectorAll('.hf-filter-btn').forEach(function(b){ b.classList.remove('active'); });
        btn.classList.add('active');
        slfFilter(uid);
      }
      function slfFilter(uid) {
        var wrap = document.getElementById(uid);
        var activeCat = window.slfState[uid] || 'all';
        var q = (wrap.querySelector('.slf-search').value || '').toLowerCase();
        wrap.querySelectorAll('.slf-item').forEach(function(item) {
          var rCat = item.getAttribute('data-cat') || '';
          var catMatch = (activeCat === 'all' || rCat === activeCat);
          var textMatch = item.innerText.toLowerCase().indexOf(q) !== -1;
          item.style.display = (catMatch && textMatch) ? '' : 'none';
        });
      }
    </script>
    <?php
    return ob_get_clean();
});

add_action('admin_menu', function () {
    add_menu_page('Starlight Files', 'Starlight Files', 'manage_options', 'starlight-files', 'slf_render_admin_page', 'dashicons-media-document', 27);
    add_submenu_page('starlight-files', 'File List', 'File List', 'manage_options', 'starlight-files', 'slf_render_admin_page');
    add_submenu_page('starlight-files', 'Settings & Feeds', 'Settings & Feeds', 'manage_options', 'starlight-files-settings', 'slf_render_settings_page');
});

function slf_render_chip_picker($name, $items, $selected) {
    $uid = 'slf_chip_' . sanitize_key($name) . '_' . wp_rand(100, 999);
    ?>
    <div class="slf-chip-group" id="<?php echo esc_attr($uid); ?>" style="display:flex;flex-wrap:wrap;gap:6px;">
      <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($selected); ?>">
      <?php foreach ($items as $it) : $is_sel = ($it === $selected); ?>
        <button type="button" class="slf-chip-btn" data-val="<?php echo esc_attr($it); ?>"
          onclick="slfPickChip('<?php echo esc_js($uid); ?>', this)"
          style="padding:5px 12px;border-radius:999px;cursor:pointer;font-size:12px;font-weight:600;border:1px solid <?php echo $is_sel ? '#15803d' : '#cbd5e1'; ?>;background:<?php echo $is_sel ? '#15803d' : '#f8fafc'; ?>;color:<?php echo $is_sel ? '#ffffff' : '#1e293b'; ?>;">
          <?php echo esc_html($it); ?>
        </button>
      <?php endforeach; ?>
    </div>
    <?php
}

function slf_admin_chip_script() {
    ?>
    <script>
      function slfPickChip(groupId, btn) {
        var g = document.getElementById(groupId);
        g.querySelector('input[type="hidden"]').value = btn.getAttribute('data-val');
        g.querySelectorAll('.slf-chip-btn').forEach(function(b) {
          b.style.background = '#f8fafc';
          b.style.color = '#1e293b';
          b.style.borderColor = '#cbd5e1';
        });
        btn.style.background = '#15803d';
        btn.style.color = '#ffffff';
        btn.style.borderColor = '#15803d';
      }
    </script>
    <?php
}

function slf_render_tax_page() {
    if (!current_user_can('manage_options')) return;
    $settings = slf_get_settings();

    if (isset($_POST['slf_add_term']) && check_admin_referer('slf_tax_form')) {
        $kind = sanitize_key($_POST['term_kind'] ?? 'categories');
        $val  = sanitize_text_field(trim($_POST['term_name'] ?? ''));
        if ($val !== '' && in_array($kind, array('categories', 'projects'), true) && !in_array($val, $settings[$kind], true)) {
            $settings[$kind][] = $val;
            update_option(SLF_SETTINGS_KEY, $settings);
        }
        echo '<div class="notice notice-success is-dismissible"><p>Added "' . esc_html($val) . '".</p></div>';
    }
    if (isset($_GET['slf_del_term'], $_GET['slf_kind'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_tax_del')) {
        $kind = sanitize_key($_GET['slf_kind']);
        $val  = sanitize_text_field(wp_unslash($_GET['slf_del_term']));
        if (in_array($kind, array('categories', 'projects'), true)) {
            $settings[$kind] = array_values(array_filter($settings[$kind], function ($x) use ($val) { return $x !== $val; }));
            update_option(SLF_SETTINGS_KEY, $settings);
        }
        echo '<div class="notice notice-success is-dismissible"><p>Removed "' . esc_html($val) . '".</p></div>';
    }
    $cats  = slf_get_categories();
    $projs = slf_get_projects();
    ?>
    <div class="wrap">
      <h1 class="wp-heading-inline">&#9733; Starlight &mdash; Files Categories &amp; Tags</h1>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:20px;margin-top:16px;">
        <div style="background:#fff;padding:18px;border:1px solid #ccd0d4;border-radius:6px;">
          <h2 style="margin-top:0;">Categories</h2>
          <div style="margin:10px 0;display:flex;flex-wrap:wrap;gap:6px;">
            <?php foreach ($cats as $c) : $du = wp_nonce_url(admin_url('admin.php?page=starlight-files-tax&slf_kind=categories&slf_del_term=' . urlencode($c)), 'slf_tax_del'); ?>
              <span style="background:#ecfdf5;border:1px solid #a7f3d0;padding:5px 12px;border-radius:999px;font-size:13px;font-weight:600;">
                <?php echo esc_html($c); ?> <a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;text-decoration:none;margin-left:6px;">&times;</a>
              </span>
            <?php endforeach; ?>
          </div>
          <form method="post" style="display:flex;gap:8px;margin-top:14px;">
            <?php wp_nonce_field('slf_tax_form'); ?>
            <input type="hidden" name="term_kind" value="categories">
            <input type="text" name="term_name" placeholder="New Category..." required>
            <button type="submit" name="slf_add_term" class="button button-primary">Add Category</button>
          </form>
        </div>
        <div style="background:#fff;padding:18px;border:1px solid #ccd0d4;border-radius:6px;">
          <h2 style="margin-top:0;">Project / Topic Tags</h2>
          <div style="margin:10px 0;display:flex;flex-wrap:wrap;gap:6px;">
            <?php foreach ($projs as $p) : $du = wp_nonce_url(admin_url('admin.php?page=starlight-files-tax&slf_kind=projects&slf_del_term=' . urlencode($p)), 'slf_tax_del'); ?>
              <span style="background:#f1f5f9;border:1px solid #cbd5e1;padding:5px 12px;border-radius:999px;font-size:13px;font-weight:600;">
                <?php echo esc_html($p); ?> <a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;text-decoration:none;margin-left:6px;">&times;</a>
              </span>
            <?php endforeach; ?>
          </div>
          <form method="post" style="display:flex;gap:8px;margin-top:14px;">
            <?php wp_nonce_field('slf_tax_form'); ?>
            <input type="hidden" name="term_kind" value="projects">
            <input type="text" name="term_name" placeholder="New Project / Tag..." required>
            <button type="submit" name="slf_add_term" class="button button-primary">Add Project Tag</button>
          </form>
        </div>
      </div>
    </div>
    <?php
}

function slf_render_settings_page() {
    if (!current_user_can('manage_options')) return;
    $settings         = slf_get_settings();
    $cats             = slf_get_categories();
    $projs            = slf_get_projects();
    $dir_info         = slf_get_sync_dir();
    $dbx_redirect_uri = admin_url('admin.php?page=starlight-files-settings&slf_dbx_oauth=1');

    if (isset($_GET['slf_dbx_disconnect']) && $_GET['slf_dbx_disconnect'] === '1') {
        check_admin_referer('slf_dbx_disconnect');
        $old_key = trim($settings['dropbox_app_key'] ?? '');
        $old_ref = trim($settings['dropbox_refresh_token'] ?? '');
        if ($old_key !== '' && $old_ref !== '') {
            delete_transient('slf_dbx_oauth_tok_' . md5($old_key . '|' . $old_ref));
        }
        $settings['dropbox_refresh_token'] = '';
        update_option(SLF_SETTINGS_KEY, $settings);
        slf_clear_feed_transients($settings['feeds']);
        echo '<div class="notice notice-info is-dismissible"><p>Dropbox OAuth connection removed. Permanent refresh token cleared.</p></div>';
    }

    if (isset($_GET['slf_dbx_oauth']) && $_GET['slf_dbx_oauth'] === '1') {
        $oauth_state = sanitize_text_field(wp_unslash($_GET['state'] ?? ''));
        if (!wp_verify_nonce($oauth_state, 'slf_dbx_oauth_state')) {
            echo '<div class="notice notice-error is-dismissible"><p>Dropbox OAuth state check failed. Please try connecting again.</p></div>';
        } elseif (!empty($_GET['error'])) {
            $err_msg = sanitize_text_field(wp_unslash($_GET['error_description'] ?? $_GET['error']));
            echo '<div class="notice notice-error is-dismissible"><p>Dropbox OAuth error: ' . esc_html($err_msg) . '</p></div>';
        } else {
            $code       = sanitize_text_field(wp_unslash($_GET['code'] ?? ''));
            $app_key    = trim($settings['dropbox_app_key'] ?? '');
            $app_secret = trim($settings['dropbox_app_secret'] ?? '');
            if ($code !== '' && $app_key !== '' && $app_secret !== '') {
                $resp = wp_remote_post('https://api.dropboxapi.com/oauth2/token', array(
                    'timeout' => 15,
                    'body'    => array(
                        'grant_type'    => 'authorization_code',
                        'code'          => $code,
                        'client_id'     => $app_key,
                        'client_secret' => $app_secret,
                        'redirect_uri'  => $dbx_redirect_uri,
                    ),
                ));
                if (is_wp_error($resp)) {
                    echo '<div class="notice notice-error is-dismissible"><p>Dropbox token exchange failed: ' . esc_html($resp->get_error_message()) . '</p></div>';
                } else {
                    $http_code = wp_remote_retrieve_response_code($resp);
                    $data      = json_decode(wp_remote_retrieve_body($resp), true);
                    if ($http_code === 200 && !empty($data['refresh_token'])) {
                        $settings['dropbox_refresh_token'] = sanitize_text_field($data['refresh_token']);
                        update_option(SLF_SETTINGS_KEY, $settings);
                        if (!empty($data['access_token'])) {
                            $ttl = max(300, intval($data['expires_in'] ?? 14400) - 900);
                            set_transient('slf_dbx_oauth_tok_' . md5($app_key . '|' . $settings['dropbox_refresh_token']), $data['access_token'], $ttl);
                        }
                        slf_clear_feed_transients($settings['feeds']);
                        echo '<div class="notice notice-success is-dismissible"><p><strong>Dropbox connected permanently!</strong> Auto-refreshing OAuth token saved.</p></div>';
                    } else {
                        $err_detail = is_array($data) ? ($data['error_description'] ?? ($data['error'] ?? ('HTTP ' . $http_code))) : ('HTTP ' . $http_code);
                        echo '<div class="notice notice-error is-dismissible"><p>Dropbox token exchange returned an error (' . esc_html($err_detail) . ').</p></div>';
                    }
                }
            } else {
                echo '<div class="notice notice-error is-dismissible"><p>Please save your Dropbox App Key and App Secret before clicking Connect Dropbox.</p></div>';
            }
        }
    }

    if (isset($_POST['slf_add_term']) && check_admin_referer('slf_tax_form')) {
        $kind = sanitize_key($_POST['term_kind'] ?? 'categories');
        $val  = sanitize_text_field(trim($_POST['term_name'] ?? ''));
        if ($val !== '' && in_array($kind, array('categories', 'projects'), true) && !in_array($val, $settings[$kind], true)) {
            $settings[$kind][] = $val;
            update_option(SLF_SETTINGS_KEY, $settings);
        }
        echo '<div class="notice notice-success is-dismissible"><p>Added "' . esc_html($val) . '".</p></div>';
    }
    if (isset($_GET['slf_del_term'], $_GET['slf_kind'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_tax_del')) {
        $kind = sanitize_key($_GET['slf_kind']);
        $val  = sanitize_text_field(wp_unslash($_GET['slf_del_term']));
        if (in_array($kind, array('categories', 'projects'), true)) {
            $settings[$kind] = array_values(array_filter($settings[$kind], function ($x) use ($val) { return $x !== $val; }));
            update_option(SLF_SETTINGS_KEY, $settings);
        }
        echo '<div class="notice notice-success is-dismissible"><p>Removed "' . esc_html($val) . '".</p></div>';
    }
    $cats  = slf_get_categories();
    $projs = slf_get_projects();
    if (isset($_POST['slf_reset_mirror']) && check_admin_referer('slf_reset_mirror')) {
        $reset = slf_reset_mirror_cache(true);
        echo '<div class="notice notice-success is-dismissible"><p>Mirror cache reset: cleared ' . intval($reset['removed_files']) . ' cached file(s)' . ($reset['resynced_files'] ? ' and freshly synced ' . intval($reset['resynced_files']) . ' file(s).' : '.') . '</p></div>';
    }
    if (isset($_POST['slf_save_settings']) && check_admin_referer('slf_settings_form')) {
        $raw_feeds       = wp_unslash($_POST['feeds_text'] ?? '');
        $feed_mode_posts = isset($_POST['feed_sync_mode']) && is_array($_POST['feed_sync_mode']) ? wp_unslash($_POST['feed_sync_mode']) : array();
        $parsed_feeds    = array();
        foreach (preg_split('/\r\n|\r|\n/', $raw_feeds) as $idx => $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (strpos($line, '|') !== false) {
                list($fname, $furl) = array_map('trim', explode('|', $line, 2));
            } else {
                $fname = 'Cloud Feed ' . ($idx + 1);
                $furl  = $line;
            }
            $furl = esc_url_raw($furl);
            if ($furl === '') continue;
            $auto_badge = 'G';
            if (stripos($furl, 'dropbox.com') !== false) $auto_badge = 'D';
            elseif (stripos($furl, '1drv.ms') !== false || stripos($furl, 'onedrive.live.com') !== false || stripos($furl, 'sharepoint.com') !== false) $auto_badge = 'O';
            $slug          = sanitize_title($fname) ?: ('feed-' . ($idx + 1));
            $override_mode = sanitize_key($feed_mode_posts[ $slug ] ?? '');
            if (!in_array($override_mode, array('direct', 'incremental', 'mirror'), true)) {
                $override_mode = 'direct';
            }
            $parsed_feeds[] = array(
                'slug'      => $slug,
                'name'      => sanitize_text_field($fname),
                'badge'     => (strlen($fname) <= 4) ? strtoupper($fname) : $auto_badge,
                'url'       => $furl,
                'category'  => 'Uncategorized',
                'project'   => 'Untagged',
                'sync_mode' => $override_mode,
            );
        }
        $old_key = trim($settings['dropbox_app_key'] ?? '');
        $old_ref = trim($settings['dropbox_refresh_token'] ?? '');
        if ($old_key !== '' && $old_ref !== '') {
            delete_transient('slf_dbx_oauth_tok_' . md5($old_key . '|' . $old_ref));
        }
        $settings['feeds']                 = $parsed_feeds;
        $settings['dropbox_app_key']       = sanitize_text_field(wp_unslash($_POST['dropbox_app_key'] ?? ''));
        $settings['dropbox_app_secret']    = sanitize_text_field(wp_unslash($_POST['dropbox_app_secret'] ?? ''));
        $settings['dropbox_refresh_token'] = sanitize_text_field(wp_unslash($_POST['dropbox_refresh_token'] ?? ''));
        $settings['dropbox_token']         = sanitize_text_field(wp_unslash($_POST['dropbox_token'] ?? ''));
        $settings['onedrive_token']        = sanitize_text_field(wp_unslash($_POST['onedrive_token'] ?? ''));
        $settings['sync_freq']        = sanitize_key($_POST['sync_freq'] ?? 'hourly');
        if (isset($_POST['sync_mode'])) {
            $new_sync_mode         = sanitize_key($_POST['sync_mode']);
            $settings['sync_mode'] = in_array($new_sync_mode, array('direct', 'incremental', 'mirror'), true) ? $new_sync_mode : 'direct';
        } elseif (empty($settings['sync_mode']) || !in_array($settings['sync_mode'], array('direct', 'incremental', 'mirror'), true)) {
            $settings['sync_mode'] = 'direct';
        }
        $settings['folder_infer_cat'] = !empty($_POST['folder_infer_cat']) ? 1 : 0;
        $settings['show_downloads']   = !empty($_POST['show_downloads']) ? 1 : 0;
        $settings['theme']            = sanitize_key($_POST['theme'] ?? 'table');
        $settings['accent_color']     = sanitize_hex_color($_POST['accent_color'] ?? '#15803d') ?: '#15803d';
        $settings['card_bg']          = sanitize_hex_color($_POST['card_bg'] ?? '#ffffff') ?: '#ffffff';
        $settings['text_color']       = sanitize_hex_color($_POST['text_color'] ?? '#1e293b') ?: '#1e293b';
        $settings['border_radius']    = sanitize_text_field($_POST['border_radius'] ?? '10px');
        $settings['custom_css']       = wp_strip_all_tags(wp_unslash($_POST['custom_css'] ?? ''));
        $settings['last_sync']        = current_time('mysql');
        update_option(SLF_SETTINGS_KEY, $settings);
        slf_reschedule_cron($settings['sync_freq']);
        slf_clear_feed_transients($settings['feeds']);
        if (slf_has_any_local_sync($settings)) {
            slf_run_mirror_sync();
        }
        echo '<div class="notice notice-success is-dismissible"><p>Settings &amp; feeds saved.</p></div>';
    }
    $feeds_lines = array();
    foreach ($settings['feeds'] as $fd) {
        $feeds_lines[] = (!empty($fd['name']) ? $fd['name'] . ' | ' : '') . ($fd['url'] ?? '');
    }
    $feeds_text = implode("\n", $feeds_lines);
    ?>
    <div class="wrap">
      <h1 class="wp-heading-inline">&#9733; Starlight &mdash; Settings &amp; Live Preview</h1>
      <a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files')); ?>" class="page-title-action">&larr; Back to File List</a>
      <p style="color:#64748b;margin:4px 0 16px;">Shortcodes: <code>[starlight_files]</code> (Full Library) &bull; <code>[starlight_files starred="true"]</code> (Starred Highlights)</p>
      <?php slf_render_cloud_burst_notice(); ?>

      <div style="background:#fff;padding:18px 20px;border:1px solid #ccd0d4;border-radius:6px;margin-bottom:14px;">
        <h2 style="margin-top:0;">1. Cloud &amp; Local Feeds</h2>
        <p><strong>Local Auto-Sync Folder:</strong> <code><?php echo esc_html($dir_info['path']); ?></code> &rarr; <code>[starlight_files feed="local"]</code></p>
        <p style="margin-bottom:6px;"><strong>Cloud Feed URLs (Google Drive, Dropbox, or OneDrive Shared Folders)</strong></p>
        <textarea name="feeds_text" form="slf-settings-main-form" rows="3" class="large-text code" placeholder="G | https://drive.google.com/drive/folders/...&#10;D | https://www.dropbox.com/scl/fo/...&#10;O | https://1drv.ms/f/..."><?php echo esc_textarea($feeds_text); ?></textarea>
        <p style="color:#64748b;font-size:12px;margin-top:6px;">One feed per line (<code>Feed Name | Folder URL</code>).<?php if (!empty($settings['feeds'])) : ?> Shortcodes: <?php foreach ($settings['feeds'] as $fd) : ?><code>[starlight_files feed="<?php echo esc_html($fd['slug']); ?>"]</code> <?php endforeach; endif; ?></p>
        <?php if (!empty($settings['feeds'])) : ?>
        <div style="margin-top:8px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;">
          <strong style="font-size:12px;display:block;margin-bottom:6px;">Feed Sync Mode</strong>
          <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;">
            <?php foreach ($settings['feeds'] as $fd) : $fm = slf_resolve_feed_sync_mode($fd, $settings); ?>
              <label style="font-size:12px;">
                <strong><?php echo esc_html($fd['name'] ?? $fd['slug']); ?>:</strong>
                <select name="feed_sync_mode[<?php echo esc_attr($fd['slug']); ?>]" form="slf-settings-main-form" style="font-size:12px;">
                  <option value="direct" <?php selected($fm, 'direct'); ?>>Direct Link (No Local Copy)</option>
                  <option value="incremental" <?php selected($fm, 'incremental'); ?>>Incremental (Keep Deleted)</option>
                  <option value="mirror" <?php selected($fm, 'mirror'); ?>>True Mirror (1:1 Sync)</option>
                </select>
              </label>
            <?php endforeach; ?>
          </div>
          <span style="display:block;color:#64748b;font-size:11.5px;margin-top:6px;">Updated files overwrite automatically via SHA-1 fingerprint; True Mirror only removes deleted files after a successful feed fetch.</span>
        </div>
        <?php endif; ?>
        <div style="margin-top:10px;padding:12px 14px;background:#f0fdf4;border:1px solid #bbf7d0;border-left:4px solid #15803d;border-radius:6px;font-size:12.5px;line-height:1.55;color:#14532d;">
          <strong>How Cloud Sync Works (No API Key vs. API Token):</strong>
          <ul style="margin:6px 0 0 18px;padding:0;">
            <li><strong>No API Key Needed:</strong> Individual file links (Google Drive, Dropbox, OneDrive), <strong>Google Drive public folders</strong>, and <strong>public Dropbox folders</strong> (synced automatically via Dropbox&rsquo;s <code>?dl=1</code> folder ZIP, mirrored locally with SHA-1 overwrite detection and full Category/Tag preservation &mdash; best for folders under ~100&ndash;250&nbsp;MB).</li>
            <li><strong>API Token Recommended (Dropbox):</strong> Recommended for large Dropbox folders (&gt;250&nbsp;MB) so only changed files are fetched instead of re-downloading the full folder ZIP. Use <strong>1-Click Dropbox OAuth Connect</strong> below for a <strong>never-expiring Refresh Token</strong> (Starlight auto-mints fresh 4-hour tokens silently before every sync, and falls back to public ZIP if disconnected).</li>
            <li><strong>API Token Required (OneDrive / SharePoint Folders):</strong> Microsoft does not provide an anonymous folder list/ZIP endpoint, so OneDrive <em>folders</em> require a Microsoft Graph token (individual OneDrive file links need no token).</li>
          </ul>
        </div>
        <?php
          $dbx_has_refresh = !empty($settings['dropbox_refresh_token']);
          $dbx_has_creds   = !empty($settings['dropbox_app_key']) && !empty($settings['dropbox_app_secret']);
          $dbx_auth_url    = $dbx_has_creds ? add_query_arg(array(
              'client_id'         => trim($settings['dropbox_app_key']),
              'response_type'     => 'code',
              'token_access_type' => 'offline',
              'redirect_uri'      => $dbx_redirect_uri,
              'state'             => wp_create_nonce('slf_dbx_oauth_state'),
          ), 'https://www.dropbox.com/oauth2/authorize') : '';
          $dbx_disconn_url = wp_nonce_url(admin_url('admin.php?page=starlight-files-settings&slf_dbx_disconnect=1'), 'slf_dbx_disconnect');
        ?>
        <details style="margin-top:10px;padding:10px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;" <?php if ($dbx_has_refresh || !empty($settings['dropbox_app_key']) || !empty($settings['dropbox_token']) || !empty($settings['onedrive_token'])) echo 'open'; ?>>
          <summary style="font-weight:700;cursor:pointer;font-size:13px;">Cloud Folder API Credentials (Optional &mdash; Recommended for Large Dropbox Folders; Required for OneDrive Folders)</summary>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:14px;margin-top:10px;">
            <div>
              <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;margin-bottom:8px;">
                <strong>Dropbox Permanent OAuth 2.0</strong>
                <?php if ($dbx_has_refresh) : ?>
                  <span>
                    <span style="display:inline-block;background:#dcfce7;color:#166534;border:1px solid #86efac;border-radius:999px;padding:2px 9px;font-size:11px;font-weight:700;">&#9679; Connected (Permanent Auto-Refresh)</span>
                    <a href="<?php echo esc_url($dbx_disconn_url); ?>" style="color:#b91c1c;font-size:11px;margin-left:6px;">Disconnect</a>
                  </span>
                <?php elseif ($dbx_has_creds) : ?>
                  <a href="<?php echo esc_url($dbx_auth_url); ?>" class="button button-primary button-small">Connect Dropbox (1-Click Permanent Auth)</a>
                <?php else : ?>
                  <span style="color:#64748b;font-size:11px;">Enter App Key &amp; Secret below, click Save Settings, then click Connect Dropbox.</span>
                <?php endif; ?>
              </div>
              <label style="font-size:12px;"><strong>Dropbox App Key</strong></label><br>
              <input type="text" name="dropbox_app_key" form="slf-settings-main-form" value="<?php echo esc_attr($settings['dropbox_app_key']); ?>" class="large-text code" autocomplete="off" placeholder="App Key from Dropbox App Console" style="margin-bottom:6px;">
              <label style="font-size:12px;"><strong>Dropbox App Secret</strong></label><br>
              <input type="password" name="dropbox_app_secret" form="slf-settings-main-form" value="<?php echo esc_attr($settings['dropbox_app_secret']); ?>" class="large-text code" autocomplete="new-password" placeholder="App Secret from Dropbox App Console" style="margin-bottom:6px;">
              <label style="font-size:12px;"><strong>Dropbox Refresh Token</strong> <span style="color:#64748b;font-weight:400;">(Auto-filled by 1-Click Connect)</span></label><br>
              <input type="password" name="dropbox_refresh_token" form="slf-settings-main-form" value="<?php echo esc_attr($settings['dropbox_refresh_token']); ?>" class="large-text code" autocomplete="new-password" placeholder="Never-expiring refresh token..." style="margin-bottom:6px;">
              <label style="font-size:12px;"><strong>Legacy Short-Lived Access Token</strong> <span style="color:#64748b;font-weight:400;">(Optional Fallback)</span></label><br>
              <input type="password" name="dropbox_token" form="slf-settings-main-form" value="<?php echo esc_attr($settings['dropbox_token']); ?>" class="large-text code" autocomplete="new-password" placeholder="sl.u.xxxx...">
              <span style="display:block;color:#64748b;font-size:11px;margin-top:5px;">
                Scoped App Permissions: <code>files.metadata.read</code> &amp; <code>sharing.read</code>.<br>
                Add this <strong>OAuth Redirect URI</strong> in Dropbox App Console: <code><?php echo esc_html($dbx_redirect_uri); ?></code>
              </span>
            </div>
            <div>
              <label><strong>OneDrive / Microsoft Graph Access Token</strong></label><br>
              <input type="password" name="onedrive_token" form="slf-settings-main-form" value="<?php echo esc_attr($settings['onedrive_token']); ?>" class="large-text code" autocomplete="new-password" placeholder="eyJ0eXAiOi...">
              <span style="display:block;color:#64748b;font-size:11px;margin-top:3px;">Uses Microsoft Graph <code>/v1.0/shares/{shareId}/driveItem/children</code> (Azure App with <code>Files.Read.All</code>).</span>
            </div>
          </div>
        </details>
      </div>

      <details style="background:#fff;padding:14px 20px;border:1px solid #ccd0d4;border-radius:6px;margin-bottom:14px;">
        <summary style="font-size:1.05rem;font-weight:700;cursor:pointer;">2. Categories &amp; Tags Manager (Pre-fill or Delete)</summary>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:20px;margin-top:14px;">
          <div>
            <strong>Categories</strong>
            <div style="margin:6px 0;display:flex;flex-wrap:wrap;gap:6px;">
              <?php foreach ($cats as $c) : $du = wp_nonce_url(admin_url('admin.php?page=starlight-files-settings&slf_kind=categories&slf_del_term=' . urlencode($c)), 'slf_tax_del'); ?>
                <span style="background:#ecfdf5;border:1px solid #a7f3d0;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600;"><?php echo esc_html($c); ?> <a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;text-decoration:none;margin-left:4px;">&times;</a></span>
              <?php endforeach; ?>
            </div>
            <form method="post" style="display:flex;gap:6px;margin-top:8px;">
              <?php wp_nonce_field('slf_tax_form'); ?>
              <input type="hidden" name="term_kind" value="categories">
              <input type="text" name="term_name" class="regular-text" placeholder="Add category..." required>
              <button type="submit" name="slf_add_term" class="button">Add</button>
            </form>
          </div>
          <div>
            <strong>Tags</strong>
            <div style="margin:6px 0;display:flex;flex-wrap:wrap;gap:6px;">
              <?php foreach ($projs as $p) : $du = wp_nonce_url(admin_url('admin.php?page=starlight-files-settings&slf_kind=projects&slf_del_term=' . urlencode($p)), 'slf_tax_del'); ?>
                <span style="background:#f1f5f9;border:1px solid #cbd5e1;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600;"><?php echo esc_html($p); ?> <a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;text-decoration:none;margin-left:4px;">&times;</a></span>
              <?php endforeach; ?>
            </div>
            <form method="post" style="display:flex;gap:6px;margin-top:8px;">
              <?php wp_nonce_field('slf_tax_form'); ?>
              <input type="hidden" name="term_kind" value="projects">
              <input type="text" name="term_name" class="regular-text" placeholder="Add tag..." required>
              <button type="submit" name="slf_add_term" class="button">Add</button>
            </form>
          </div>
        </div>
      </details>

      <details open style="background:#fff;padding:14px 20px;border:1px solid #ccd0d4;border-radius:6px;margin-bottom:14px;">
        <summary style="font-size:1.05rem;font-weight:700;cursor:pointer;">3. Layout, Sync Schedule &amp; Custom CSS</summary>
        <form id="slf-settings-main-form" method="post" style="margin-top:14px;">
          <?php wp_nonce_field('slf_settings_form'); ?>
          <p><label><input type="checkbox" name="folder_infer_cat" value="1" <?php checked(!empty($settings['folder_infer_cat'])); ?>> Auto-infer Category from subfolder name</label></p>
          <p><label><input type="checkbox" name="show_downloads" value="1" <?php checked(!empty($settings['show_downloads'])); ?>> Show download counts on frontend</label></p>
          <p>
            <label><strong>Layout Theme:</strong></label> &nbsp;
            <select name="theme">
              <option value="table" <?php selected($settings['theme'], 'table'); ?>>Clean Table (Default)</option>
              <option value="cards" <?php selected($settings['theme'], 'cards'); ?>>Card Grid</option>
              <option value="minimal" <?php selected($settings['theme'], 'minimal'); ?>>Minimal Hairline List</option>
            </select>
            &nbsp;&nbsp;
            <label><strong>Auto-Refresh Interval:</strong></label> &nbsp;
            <select name="sync_freq">
              <option value="slf_15min" <?php selected($settings['sync_freq'], 'slf_15min'); ?>>Every 15 Minutes</option>
              <option value="hourly" <?php selected($settings['sync_freq'], 'hourly'); ?>>Hourly</option>
              <option value="twicedaily" <?php selected($settings['sync_freq'], 'twicedaily'); ?>>Twice Daily</option>
              <option value="daily" <?php selected($settings['sync_freq'], 'daily'); ?>>Daily</option>
              <option value="manual" <?php selected($settings['sync_freq'], 'manual'); ?>>Manual Only</option>
            </select>
          </p>
          <p style="display:flex;flex-wrap:wrap;gap:14px;align-items:center;">
            <label><strong>Accent:</strong> <input type="color" name="accent_color" value="<?php echo esc_attr($settings['accent_color']); ?>"></label>
            <label><strong>Card BG:</strong> <input type="color" name="card_bg" value="<?php echo esc_attr($settings['card_bg']); ?>"></label>
            <label><strong>Text:</strong> <input type="color" name="text_color" value="<?php echo esc_attr($settings['text_color']); ?>"></label>
            <label><strong>Radius:</strong> <input type="text" name="border_radius" value="<?php echo esc_attr($settings['border_radius']); ?>" style="width:70px;"></label>
          </p>
          <p>
            <label><strong>Custom CSS:</strong></label><br>
            <textarea name="custom_css" rows="4" class="large-text code" placeholder=".hf-docs-table th { background: #ecfdf5; }"><?php echo esc_textarea($settings['custom_css']); ?></textarea>
          </p>
          <p><button type="submit" name="slf_save_settings" class="button button-primary">Save Settings</button></p>
        </form>
        <form method="post" style="margin-top:8px;" onsubmit="return confirm('Clear all locally mirrored cloud files and immediately pull a fresh sync? Your manual uploads, categories, tags, and stars will be preserved.');">
          <?php wp_nonce_field('slf_reset_mirror'); ?>
          <button type="submit" name="slf_reset_mirror" class="button">Reset Mirror Cache &amp; Re-Sync</button>
          <span style="color:#64748b;font-size:12px;margin-left:8px;">Wipes <code>cloud-cache/</code> and mirror fingerprints, then pulls a clean sync (keeps manual uploads, categories, tags &amp; &#9733; stars).</span>
        </form>
      </details>

      <div style="background:#fff;padding:18px 20px;border:1px solid #ccd0d4;border-radius:6px;margin-bottom:64px;">
        <h2 style="margin-top:0;">4. Live Preview</h2>
        <div style="border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;background:#f8fafc;margin-bottom:12px;">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
            <strong style="font-size:12px;">Click to Copy Shortcode:</strong>
            <button type="button" class="button button-small" onclick="navigator.clipboard.writeText(document.getElementById('slfCopyCode').innerText);this.innerText='Copied!';setTimeout(()=>this.innerText='Copy',1500);">Copy</button>
          </div>
          <code id="slfCopyCode" style="display:block;padding:8px 10px;background:#fff;border:1px solid #e2e8f0;border-radius:4px;cursor:pointer;" onclick="navigator.clipboard.writeText(this.innerText);">[starlight_files]</code>
        </div>
        <p style="margin:0 0 12px;">
          <a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files-settings')); ?>" class="button">&#8635; Refresh Preview</a>
        </p>
        <div style="border:1px solid #e2e8f0;border-radius:8px;padding:18px;background:#ffffff;">
          <?php echo do_shortcode('[starlight_files]'); ?>
        </div>
      </div>
      <button type="submit" form="slf-settings-main-form" name="slf_save_settings" style="position:fixed;right:28px;bottom:28px;z-index:9999;background:#2563eb;color:#fff;border:0;border-radius:999px;padding:12px 22px;font-weight:700;font-size:14px;cursor:pointer;box-shadow:0 8px 24px rgba(37,99,235,0.35);">&#10003; Save All Settings</button>
    </div>
    <?php
}

function slf_render_admin_page() {
    if (!current_user_can('manage_options')) return;

    $manual = get_option(SLF_OPTION_KEY, array());
    if (!is_array($manual)) $manual = array();
    $meta   = get_option(SLF_META_KEY, array());
    if (!is_array($meta)) $meta = array();
    $cats   = slf_get_categories();
    $projs  = slf_get_projects();

    if (isset($_GET['slf_action'], $_GET['slf_id'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_row_action')) {
        $tid = sanitize_text_field($_GET['slf_id']);
        $act = sanitize_key($_GET['slf_action']);
        if ($act === 'pin') {
            if (slf_is_synced_id($tid)) {
                $meta[$tid]['pinned'] = empty($meta[$tid]['pinned']) ? 1 : 0;
                update_option(SLF_META_KEY, $meta);
            } else {
                foreach ($manual as &$f) { if ($f['id'] === $tid) $f['pinned'] = empty($f['pinned']) ? 1 : 0; }
                unset($f);
                update_option(SLF_OPTION_KEY, $manual);
            }
        } elseif ($act === 'hide') {
            $meta[$tid]['hidden'] = empty($meta[$tid]['hidden']) ? 1 : 0;
            update_option(SLF_META_KEY, $meta);
        } elseif ($act === 'reset_dl') {
            slf_reset_download_count($tid);
            $meta = get_option(SLF_META_KEY, array());
            if (!is_array($meta)) $meta = array();
        } elseif ($act === 'delete') {
            slf_delete_local_file_by_id($tid, $manual, $meta);
            update_option(SLF_OPTION_KEY, $manual);
            update_option(SLF_META_KEY, $meta);
        }
        echo '<div class="notice notice-success is-dismissible"><p>Document list updated.</p></div>';
    }

    if (isset($_GET['slf_sync_now'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_sync_now')) {
        $s = slf_get_settings();
        slf_clear_feed_transients($s['feeds']);
        $mirrored = slf_has_any_local_sync($s) ? slf_run_mirror_sync() : 0;
        echo '<div class="notice notice-success is-dismissible"><p>Cloud feeds synced.' . ($mirrored ? ' Synced ' . intval($mirrored) . ' file(s) locally.' : '') . '</p></div>';
    }

    if (isset($_GET['slf_reset_all_dl'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_reset_all_dl')) {
        $reset_n = slf_reset_all_download_counts();
        $meta    = get_option(SLF_META_KEY, array());
        if (!is_array($meta)) $meta = array();
        echo '<div class="notice notice-success is-dismissible"><p>Reset download counts for ' . intval($reset_n) . ' file(s).</p></div>';
    }

    if (isset($_GET['slf_clear_local'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_clear_local')) {
        $cleared = slf_clear_all_local_files();
        $manual  = get_option(SLF_OPTION_KEY, array());
        $meta    = get_option(SLF_META_KEY, array());
        echo '<div class="notice notice-success is-dismissible"><p>Cleared ' . intval($cleared) . ' local file(s).</p></div>';
    }

    // Standard Bulk Actions
    if (isset($_POST['slf_apply_bulk']) && check_admin_referer('slf_list_bulk') && !empty($_POST['slf_ids']) && is_array($_POST['slf_ids'])) {
        $act = sanitize_key($_POST['slf_bulk_action'] ?? '');
        $ids = array_map('sanitize_text_field', wp_unslash($_POST['slf_ids']));
        $set_cat  = sanitize_text_field($_POST['slf_bulk_cat'] ?? '');
        $set_proj = sanitize_text_field($_POST['slf_bulk_proj'] ?? '');
        foreach ($ids as $tid) {
            $is_sync = slf_is_synced_id($tid);
            if ($act === 'star' || $act === 'unstar') {
                $val = ($act === 'star') ? 1 : 0;
                if ($is_sync) $meta[$tid]['pinned'] = $val;
                else { foreach ($manual as &$f) { if ($f['id'] === $tid) $f['pinned'] = $val; } unset($f); }
            } elseif ($act === 'hide' || $act === 'unhide') {
                if ($is_sync) $meta[$tid]['hidden'] = ($act === 'hide') ? 1 : 0;
            } elseif ($act === 'clear_cat') {
                if ($is_sync) $meta[$tid]['category'] = 'Uncategorized';
                else { foreach ($manual as &$f) { if ($f['id'] === $tid) $f['category'] = 'Uncategorized'; } unset($f); }
            } elseif ($act === 'clear_proj') {
                if ($is_sync) $meta[$tid]['project'] = 'Untagged';
                else { foreach ($manual as &$f) { if ($f['id'] === $tid) $f['project'] = 'Untagged'; } unset($f); }
            } elseif ($act === 'set_cat' && $set_cat !== '') {
                if ($is_sync) $meta[$tid]['category'] = $set_cat;
                else { foreach ($manual as &$f) { if ($f['id'] === $tid) $f['category'] = $set_cat; } unset($f); }
            } elseif ($act === 'set_proj' && $set_proj !== '') {
                if ($is_sync) $meta[$tid]['project'] = $set_proj;
                else { foreach ($manual as &$f) { if ($f['id'] === $tid) $f['project'] = $set_proj; } unset($f); }
            } elseif ($act === 'reset_dl') {
                unset($meta[$tid]['downloads']);
            } elseif ($act === 'delete') {
                slf_delete_local_file_by_id($tid, $manual, $meta);
            }
        }
        update_option(SLF_META_KEY, $meta);
        update_option(SLF_OPTION_KEY, $manual);
        echo '<div class="notice notice-success is-dismissible"><p>Bulk action applied to ' . count($ids) . ' file(s).</p></div>';
    }

    if (isset($_POST['slf_bulk_upload']) && check_admin_referer('slf_bulk_form') && !empty($_FILES['slf_bulk_files']['name'][0])) {
        $chosen_cat  = sanitize_text_field($_POST['bulk_category'] ?: 'Auto-Detect from Filename');
        $chosen_proj = sanitize_text_field($_POST['bulk_project'] ?: 'Auto-Detect from Filename');
        $dir         = slf_get_sync_dir();
        $uploaded_count = 0;
        $skipped_count  = 0;
        $names = $_FILES['slf_bulk_files']['name'];
        $tmps  = $_FILES['slf_bulk_files']['tmp_name'];
        $errs  = $_FILES['slf_bulk_files']['error'];
        for ($i = 0; $i < count($names); $i++) {
            if ($errs[$i] !== UPLOAD_ERR_OK) continue;
            $safe = sanitize_file_name($names[$i]);
            if (!slf_is_allowed_upload($safe)) {
                $skipped_count++;
                continue;
            }
            $detected = slf_detect_from_filename($safe, $cats, $projs);
            $cat      = ($chosen_cat === 'Auto-Detect from Filename') ? $detected['category'] : $chosen_cat;
            $project  = ($chosen_proj === 'Auto-Detect from Filename') ? $detected['project'] : $chosen_proj;
            $sub      = trailingslashit($dir['path']) . sanitize_file_name($cat);
            if (!file_exists($sub)) wp_mkdir_p($sub);
            $dest = trailingslashit($sub) . $safe;
            if (@move_uploaded_file($tmps[$i], $dest)) {
                $rel = sanitize_file_name($cat) . '/' . $safe;
                $id  = 'sync_' . md5($rel);
                $meta[$id]['category'] = $cat;
                $meta[$id]['project']  = $project;
                $uploaded_count++;
            }
        }
        update_option(SLF_META_KEY, $meta);
        $msg = 'Uploaded ' . intval($uploaded_count) . ' file(s).';
        if ($skipped_count > 0) {
            $msg .= ' Skipped ' . intval($skipped_count) . ' unsupported/disallowed file type(s).';
        }
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($msg) . '</p></div>';
    }

    if (isset($_POST['slf_save_file']) && check_admin_referer('slf_save_form')) {
        $edit_source = sanitize_key($_POST['edit_source'] ?? 'manual');
        $id          = sanitize_text_field($_POST['id'] ?? '');
        if ($id !== '' && ($edit_source === 'folder' || $edit_source === 'gdrive' || $edit_source === 'dropbox' || $edit_source === 'onedrive')) {
            $meta[$id]['date']     = sanitize_text_field($_POST['date']);
            $meta[$id]['title']    = sanitize_text_field($_POST['title']);
            $meta[$id]['category'] = sanitize_text_field($_POST['category']);
            $meta[$id]['project']  = sanitize_text_field($_POST['project']);
            $meta[$id]['pinned']   = !empty($_POST['pinned']) ? 1 : 0;
            update_option(SLF_META_KEY, $meta);
            echo '<div class="notice notice-success is-dismissible"><p>Synced document metadata updated.</p></div>';
        } else {
            if ($id === '') $id = sanitize_key(sanitize_title($_POST['title']) . '-' . time());
            $url  = esc_url_raw($_POST['file_url']);
            $path = parse_url($url, PHP_URL_PATH);
            $ext  = $path ? strtoupper(pathinfo($path, PATHINFO_EXTENSION)) : 'PDF';
            if (!$ext) $ext = 'PDF';

            $entry = array(
                'id'       => $id,
                'source'   => 'manual',
                'feed'     => 'manual',
                'date'     => sanitize_text_field($_POST['date']),
                'title'    => sanitize_text_field($_POST['title']),
                'category' => sanitize_text_field($_POST['category']),
                'project'  => sanitize_text_field($_POST['project']),
                'file_url' => $url,
                'file_ext' => $ext,
                'pinned'   => !empty($_POST['pinned']) ? 1 : 0,
            );
            $updated = false;
            foreach ($manual as &$f) { if ($f['id'] === $id) { $f = $entry; $updated = true; } }
            unset($f);
            if (!$updated) $manual[] = $entry;
            update_option(SLF_OPTION_KEY, $manual);
            echo '<div class="notice notice-success is-dismissible"><p>Document saved.</p></div>';
        }
    }

    if (isset($_POST['slf_save_rules']) && check_admin_referer('slf_rules_form')) {
        $s = slf_get_settings();
        $s['exclude_rules'] = sanitize_text_field(wp_unslash($_POST['exclude_rules'] ?? ''));
        update_option(SLF_SETTINGS_KEY, $s);
        echo '<div class="notice notice-success is-dismissible"><p>Exclude rules saved.</p></div>';
    }

    $all_files = slf_get_files(true);
    $s_cur     = slf_get_settings();
    $view      = sanitize_key($_GET['view'] ?? 'all');
    $edit_item = null;
    if (isset($_GET['edit'])) {
        $eid = sanitize_text_field($_GET['edit']);
        foreach ($all_files as $af) {
            if ($af['id'] === $eid) { $edit_item = $af; break; }
        }
    }
    $sync_url         = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_sync_now=1'), 'slf_sync_now');
    $reset_all_dl_url = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_reset_all_dl=1'), 'slf_reset_all_dl');
    $clear_local_url  = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_clear_local=1'), 'slf_clear_local');
    ?>
    <div class="wrap">
      <h1 class="wp-heading-inline">&#9733; Starlight &mdash; Files</h1>
      <button type="button" class="page-title-action" onclick="document.getElementById('slf-add-modal').style.display='flex';">+ Add File</button>
      <button type="button" class="page-title-action" onclick="document.getElementById('slf-bulk-modal').style.display='flex';">Bulk Upload</button>
      <a href="<?php echo esc_url($sync_url); ?>" class="page-title-action">Sync Cloud Feeds</a>
      <a href="<?php echo esc_url($reset_all_dl_url); ?>" class="page-title-action" onclick="return confirm('Reset ALL download counts back to 0? Your files, stars, and categories will not be affected.');">Reset All Counts</a>
      <a href="<?php echo esc_url($clear_local_url); ?>" class="page-title-action" style="color:#b91c1c;border-color:#fca5a5;" onclick="return confirm('Permanently delete all local uploaded and manual files? Cloud-synced feeds will not be affected.');">Clear Local Files</a>
      <a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files-settings')); ?>" class="page-title-action">Settings &amp; Feeds</a>
      <hr class="wp-header-end">
      <?php slf_render_cloud_burst_notice(); ?>

      <div id="slf-bulk-modal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.45);z-index:100000;justify-content:flex-end;">
        <div style="background:#fff;width:460px;max-width:95vw;height:100%;padding:28px 24px;box-shadow:-8px 0 30px rgba(0,0,0,0.2);overflow-y:auto;box-sizing:border-box;">
          <h2 style="margin-top:12px;">Bulk Upload to Local Folder</h2>
          <form method="post" enctype="multipart/form-data">
            <?php wp_nonce_field('slf_bulk_form'); ?>
            <p><strong>Category:</strong></p>
            <?php slf_render_chip_picker('bulk_category', array_merge(array('Auto-Detect from Filename', 'Uncategorized'), $cats), 'Auto-Detect from Filename'); ?>
            <p style="margin-top:14px;"><strong>Tags:</strong></p>
            <?php slf_render_chip_picker('bulk_project', array_merge(array('Auto-Detect from Filename', 'Untagged'), $projs), 'Auto-Detect from Filename'); ?>
            <p style="margin-top:16px;"><input type="file" name="slf_bulk_files[]" multiple required></p>
            <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
              <button type="button" class="button" onclick="document.getElementById('slf-bulk-modal').style.display='none';">Cancel</button>
              <button type="submit" name="slf_bulk_upload" class="button button-primary">Upload Files</button>
            </div>
          </form>
        </div>
      </div>

      <div id="slf-add-modal" style="display:<?php echo $edit_item ? 'flex' : 'none'; ?>;position:fixed;inset:0;background:rgba(15,23,42,0.45);z-index:100000;justify-content:flex-end;">
        <div style="background:#fff;width:480px;max-width:95vw;height:100%;padding:28px 24px;box-shadow:-8px 0 30px rgba(0,0,0,0.2);overflow-y:auto;box-sizing:border-box;">
          <h2 style="margin-top:12px;"><?php echo $edit_item ? 'Edit File (' . esc_html(ucfirst($edit_item['source'] ?? 'manual')) . ')' : 'Add File'; ?></h2>
          <form method="post">
            <?php wp_nonce_field('slf_save_form'); ?>
            <input type="hidden" name="id" value="<?php echo esc_attr($edit_item['id'] ?? ''); ?>">
            <input type="hidden" name="edit_source" value="<?php echo esc_attr($edit_item['source'] ?? 'manual'); ?>">
            <p><label><strong>Title *</strong></label><br><input type="text" name="title" class="large-text" required value="<?php echo esc_attr($edit_item['title'] ?? ''); ?>"></p>
            <p><label><strong>Document Date *</strong></label><br><input type="date" name="date" required value="<?php echo esc_attr($edit_item['date'] ?? current_time('Y-m-d')); ?>"></p>
            <p><strong>Category</strong></p>
            <?php slf_render_chip_picker('category', array_merge(array('Uncategorized'), $cats), $edit_item['category'] ?? 'Uncategorized'); ?>
            <p style="margin-top:14px;"><strong>Tags</strong></p>
            <?php slf_render_chip_picker('project', array_merge(array('Untagged'), $projs), $edit_item['project'] ?? 'Untagged'); ?>
            <?php if (!$edit_item || ($edit_item['source'] ?? 'manual') === 'manual') : ?>
            <p style="margin-top:14px;">
              <label><strong>File URL (Google Drive, Dropbox, OneDrive, or Media) *</strong></label><br>
              <input type="url" id="slf_file_url" name="file_url" class="large-text" required value="<?php echo esc_attr($edit_item['file_url'] ?? ''); ?>" placeholder="https://...">
              <button type="button" class="button" id="slf_pick_media" style="margin-top:6px;">Choose / Upload from Media Library</button>
            </p>
            <?php endif; ?>
            <p style="margin-top:14px;"><label><input type="checkbox" name="pinned" value="1" <?php checked(!empty($edit_item['pinned'])); ?>> <span style="color:#d97706;">&#9733;</span> Starred (Pin to top)</label></p>
            <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:22px;">
              <?php if ($edit_item) : ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files')); ?>" class="button">Cancel</a>
              <?php else : ?>
                <button type="button" class="button" onclick="document.getElementById('slf-add-modal').style.display='none';">Cancel</button>
              <?php endif; ?>
              <button type="submit" name="slf_save_file" class="button button-primary"><?php echo $edit_item ? 'Update File' : 'Save File'; ?></button>
            </div>
          </form>
        </div>
      </div>

      <form method="post">
        <?php wp_nonce_field('slf_list_bulk'); ?>
        <div class="tablenav top" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;margin:12px 0;">
          <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
            <span>
              <a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files&view=all')); ?>" style="text-decoration:none;<?php echo $view === 'all' ? 'font-weight:700;color:#0f172a;' : ''; ?>">All Files</a> |
              <a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files&view=starred')); ?>" style="text-decoration:none;<?php echo $view === 'starred' ? 'font-weight:700;color:#0f172a;' : ''; ?>">Starred Only (&#9733;)</a> |
              <a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files&view=hidden')); ?>" style="text-decoration:none;<?php echo $view === 'hidden' ? 'font-weight:700;color:#0f172a;' : ''; ?>">Hidden</a>
            </span>
            <select name="slf_bulk_action" id="slfBulkAct" onchange="slfToggleBulkPickers()">
              <option value="">Bulk Actions</option>
              <option value="star">&#9733; Starred</option>
              <option value="unstar">&#9734; Un-star</option>
              <option value="hide">Hide</option>
              <option value="unhide">Unhide</option>
              <option value="clear_cat">Clear Category (Uncategorized)</option>
              <option value="clear_proj">Clear Tag (Untagged)</option>
              <option value="set_cat">Set Category &rarr;</option>
              <option value="set_proj">Set Tag &rarr;</option>
              <option value="reset_dl">Reset Download Count</option>
              <option value="delete">Delete (Local)</option>
            </select>
            <select name="slf_bulk_cat" id="slfBulkCat" style="display:none;"><?php foreach ($cats as $c) : ?><option value="<?php echo esc_attr($c); ?>"><?php echo esc_html($c); ?></option><?php endforeach; ?></select>
            <select name="slf_bulk_proj" id="slfBulkProj" style="display:none;"><?php foreach ($projs as $p) : ?><option value="<?php echo esc_attr($p); ?>"><?php echo esc_html($p); ?></option><?php endforeach; ?></select>
            <button type="submit" name="slf_apply_bulk" class="button action">Apply</button>
          </div>
          <div>
            <input type="search" id="slfAdminSearch" placeholder="Search files..." oninput="slfAdminFilter()" style="min-width:210px;">
            <select id="slfAdminCatFilter" onchange="slfAdminFilter()">
              <option value="">All Categories</option>
              <option value="uncategorized">Uncategorized</option>
              <?php foreach ($cats as $c) : ?><option value="<?php echo esc_attr(strtolower($c)); ?>"><?php echo esc_html($c); ?></option><?php endforeach; ?>
            </select>
          </div>
        </div>
      </form>

      <form method="post" style="background:#fff;border:1px solid #ccd0d4;padding:8px 12px;border-radius:4px;margin-bottom:12px;display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
        <?php wp_nonce_field('slf_rules_form'); ?>
        <strong>Exclude Rules:</strong>
        <input type="text" name="exclude_rules" value="<?php echo esc_attr($s_cur['exclude_rules'] ?? ''); ?>" placeholder="*draft*, *.tmp, ~*, G:*Internal*" style="flex:1 1 280px;">
        <button type="submit" name="slf_save_rules" class="button">Save Rules</button>
        <span style="color:#64748b;font-size:12px;">Comma-separated. Supports * or % wildcards and optional source prefix (e.g. G:*Draft*).</span>
      </form>

      <form method="post" id="slfBulkTableForm" style="overflow-x:auto;">
        <?php wp_nonce_field('slf_list_bulk'); ?>
        <table class="widefat striped" id="slfAdminTable">
          <thead>
            <tr>
              <td class="manage-column column-cb check-column"><input type="checkbox" onclick="document.querySelectorAll('.slf-row-cb').forEach(c=>c.checked=this.checked);"></td>
              <th title="Starred document" style="width:28px;text-align:center;cursor:help;">&#9734;</th>
              <th title="Hide from frontend" style="width:28px;text-align:center;cursor:help;"><span class="dashicons dashicons-visibility" style="font-size:16px;width:16px;height:16px;"></span></th>
              <th style="width:60px;">Source</th>
              <th>File Title</th>
              <th>Categories / Tags</th>
              <th>Date</th>
              <th style="width:90px;text-align:right;">Downloads</th>
              <th style="width:70px;">File</th>
            </tr>
          </thead>
          <tbody>
          <?php
          $filtered_admin = array_values(array_filter($all_files, function ($f) use ($view) {
              if ($view === 'starred') return !empty($f['pinned']) && empty($f['hidden']);
              if ($view === 'hidden')  return !empty($f['hidden']);
              return empty($f['hidden']);
          }));
          if (empty($filtered_admin)) : ?>
            <tr><td colspan="9">No files found. Add a cloud feed in <strong>Settings &amp; Feeds</strong> or click <strong>+ Add File</strong>.</td></tr>
          <?php else : foreach ($filtered_admin as $f) :
              $pin_url      = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=pin&slf_id=' . urlencode($f['id'])), 'slf_row_action');
              $hide_url     = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=hide&slf_id=' . urlencode($f['id'])), 'slf_row_action');
              $reset_dl_url = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=reset_dl&slf_id=' . urlencode($f['id'])), 'slf_row_action');
              $del_url      = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=delete&slf_id=' . urlencode($f['id'])), 'slf_row_action');
              $edit_url     = admin_url('admin.php?page=starlight-files&edit=' . urlencode($f['id']));
              $pinned       = !empty($f['pinned']);
              $hidden       = !empty($f['hidden']);
              $badge        = $f['badge'] ?? 'L';
              $b_color      = ($badge === 'G') ? '#1d4ed8' : (($badge === 'D') ? '#0284c7' : (($badge === 'O') ? '#0369a1' : '#15803d'));
          ?>
            <tr class="slf-admin-row" data-cat="<?php echo esc_attr(strtolower($f['category'] ?? '')); ?>" style="<?php echo $hidden ? 'opacity:0.5;' : ''; ?>">
              <th scope="row" class="check-column"><input type="checkbox" class="slf-row-cb" name="slf_ids[]" value="<?php echo esc_attr($f['id']); ?>"></th>
              <td style="text-align:center;"><a href="<?php echo esc_url($pin_url); ?>" style="text-decoration:none;font-size:18px;color:<?php echo $pinned ? '#d97706' : '#94a3b8'; ?>;" title="Ã¢Ëœâ€¦ Starred document"><?php echo $pinned ? '&#9733;' : '&#9734;'; ?></a></td>
              <td style="text-align:center;"><a href="<?php echo esc_url($hide_url); ?>" style="text-decoration:none;color:<?php echo $hidden ? '#b91c1c' : '#64748b'; ?>;" title="<?php echo $hidden ? 'Hidden (Click to show)' : 'Visible (Click to hide)'; ?>"><span class="dashicons <?php echo $hidden ? 'dashicons-hidden' : 'dashicons-visibility'; ?>"></span></a></td>
              <td><span title="<?php echo esc_attr($f['feed'] ?: $f['source']); ?>" style="display:inline-block;padding:2px 7px;border-radius:4px;font-size:11px;font-weight:700;color:#fff;background:<?php echo esc_attr($b_color); ?>;"><?php echo esc_html($badge); ?></span></td>
              <td>
                <strong><?php echo esc_html($f['title']); ?></strong>
                <div class="row-actions">
                  <span class="edit"><a href="<?php echo esc_url($edit_url); ?>">Edit</a></span>
                  | <span class="slf-reset-dl"><a href="<?php echo esc_url($reset_dl_url); ?>" onclick="return confirm('Reset download count for this file to 0?');">Reset Count</a></span>
                  <?php if (in_array($f['source'] ?? 'manual', array('manual', 'folder'), true) || !empty($f['archived'])) : ?>
                    | <span class="delete"><a href="<?php echo esc_url($del_url); ?>" onclick="return confirm('Delete this file permanently?');">Delete</a></span>
                  <?php endif; ?>
                </div>
              </td>
              <td>
                <div><span style="font-weight:600;color:#15803d;font-size:12px;"><?php echo esc_html($f['category']); ?></span></div>
                <?php if (!empty($f['project']) && $f['project'] !== 'Untagged') : ?>
                  <div style="margin-top:4px;"><span style="display:inline-block;background:#f1f5f9;color:#334155;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600;"><?php echo esc_html($f['project']); ?></span></div>
                <?php endif; ?>
              </td>
              <td><?php echo esc_html($f['date']); ?></td>
              <td style="text-align:right;font-variant-numeric:tabular-nums;"><?php echo intval($f['downloads'] ?? 0); ?></td>
              <td><a href="<?php echo esc_url($f['file_url']); ?>" target="_blank" class="button button-small"><?php echo esc_html($f['file_ext'] ?: 'PDF'); ?></a></td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </form>
      <script>
        // Sync bulk form submit with table checkboxes
        document.querySelector('form button[name="slf_apply_bulk"]').closest('form').addEventListener('submit', function(e) {
          var form = this;
          document.querySelectorAll('#slfAdminTable .slf-row-cb:checked').forEach(function(cb) {
            var h = document.createElement('input');
            h.type = 'hidden'; h.name = 'slf_ids[]'; h.value = cb.value;
            form.appendChild(h);
          });
        });
      </script>
      <script>
        function slfToggleBulkPickers() {
          var v = document.getElementById('slfBulkAct').value;
          document.getElementById('slfBulkCat').style.display  = (v === 'set_cat')  ? 'inline-block' : 'none';
          document.getElementById('slfBulkProj').style.display = (v === 'set_proj') ? 'inline-block' : 'none';
        }
        function slfAdminFilter() {
          var q = (document.getElementById('slfAdminSearch').value || '').toLowerCase();
          var c = (document.getElementById('slfAdminCatFilter').value || '').toLowerCase();
          document.querySelectorAll('#slfAdminTable .slf-admin-row').forEach(function(r) {
            var cm = (!c || r.getAttribute('data-cat') === c);
            var tm = (!q || r.innerText.toLowerCase().indexOf(q) !== -1);
            r.style.display = (cm && tm) ? '' : 'none';
          });
        }
      </script>
      <?php slf_admin_chip_script(); ?>
      <script>
        jQuery(function($){
          $('#slf_pick_media').on('click', function(e){
            e.preventDefault();
            var frame = wp.media({ title: 'Select or Upload Document', button: { text: 'Use this file' }, multiple: false });
            frame.on('select', function(){
              var att = frame.state().get('selection').first().toJSON();
              $('#slf_file_url').val(att.url);
            });
            frame.open();
          });
        });
      </script>
    </div>
    <?php
}

// GitHub Releases Updater (remarkablepc/Starlight-Files)
require_once plugin_dir_path(__FILE__) . 'includes/class-slf-updater.php';
SLF_Updater::instance();

function slf_add_plugin_row_meta($links, $file) {
    $links    = is_array($links) ? $links : (array) $links;
    $basename = plugin_basename(SLF_PLUGIN_FILE);
    if ($basename === $file) {
        $sponsor_link = '<a href="' . esc_url('https://github.com/sponsors/remarkablepc?utm_source=starlight-files&utm_medium=plugin-row-meta&utm_campaign=sponsor') . '" target="_blank" rel="noopener noreferrer" style="color: #ea4aaa; font-weight: 600;"><span class="dashicons dashicons-heart" style="font-size: 14px; width: 14px; height: 14px; vertical-align: -2px; margin-right: 2px;"></span>' . esc_html__('Sponsor on GitHub', 'starlight-files') . '</a>';
        $paypal_link  = '<a href="' . esc_url('https://www.paypal.com/ncp/payment/EKH76RTYHH24S?utm_source=starlight-files&utm_medium=plugin-row-meta&utm_campaign=donate') . '" target="_blank" rel="noopener noreferrer" style="color: #0070ba; font-weight: 600;"><span class="dashicons dashicons-money-alt" style="font-size: 14px; width: 14px; height: 14px; vertical-align: -2px; margin-right: 2px;"></span>' . esc_html__('Donate via PayPal / Venmo', 'starlight-files') . '</a>';

        $links[] = $sponsor_link;
        $links[] = $paypal_link;
        if (class_exists('SLF_Updater') && !SLF_Updater::instance()->is_update_available()) {
            $links[] = '<a href="' . esc_url(SLF_Updater::instance()->get_check_url()) . '">' . esc_html__('Check for updates', 'starlight-files') . '</a>';
        }
    }
    return $links;
}
add_filter('plugin_row_meta', 'slf_add_plugin_row_meta', 10, 2);

/**
 * Add a Settings quick-action link on the Plugins list screen.
 *
 * @param string[] $links Existing plugin action links.
 * @return string[]
 */
function slf_add_plugin_action_links($links) {
    $links         = is_array($links) ? $links : (array) $links;
    $settings_link = '<a href="' . esc_url(admin_url('admin.php?page=starlight-files-settings')) . '">' . esc_html__('Settings', 'starlight-files') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(SLF_PLUGIN_FILE), 'slf_add_plugin_action_links');
