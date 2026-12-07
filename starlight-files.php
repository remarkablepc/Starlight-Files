<?php
/**
 * Plugin Name: Starlight Files
 * Description: Two-mode searchable public documents & records library ([starlight_files]): Auto-Sync Folder + Scheduled Public Google Drive Sync + Optional Pull-to-Server + Bulk Dropzone + Manual Entries + Lightweight Category & Project/Tag Manager, smart filename parsing, 1-click ★, and Edit Any Row.
 * Version: 1.4.0
 * Author: RemarkablePC
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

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

function slf_get_categories() {
    $s = get_option(SLF_SETTINGS_KEY, array());
    $cats = $s['categories'] ?? slf_default_categories();
    return is_array($cats) && !empty($cats) ? array_values($cats) : slf_default_categories();
}

function slf_get_projects() {
    $s = get_option(SLF_SETTINGS_KEY, array());
    $projs = $s['projects'] ?? slf_default_projects();
    return is_array($projs) && !empty($projs) ? array_values($projs) : slf_default_projects();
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
    if (!file_exists($base)) {
        wp_mkdir_p($base);
    }
    $manual = get_option(SLF_OPTION_KEY, array());
    if (is_array($manual) && !empty($manual)) {
        $cleaned = array_values(array_filter($manual, function ($item) {
            return ($item['file_url'] ?? '') !== '#upload-pdf';
        }));
        if (count($cleaned) !== count($manual)) {
            update_option(SLF_OPTION_KEY, $cleaned);
        }
    }
});

add_action(SLF_CRON_HOOK, function () {
    $settings = get_option(SLF_SETTINGS_KEY, array());
    $url      = $settings['gdrive_url'] ?? '';
    if (!empty($url) && preg_match('/(?:folders\/|id=)([a-zA-Z0-9_-]{10,})/', $url, $gm)) {
        delete_transient('slf_gdrive_' . md5($gm[1]));
        slf_fetch_gdrive_public($url);
        $settings['last_sync'] = current_time('mysql');
        update_option(SLF_SETTINGS_KEY, $settings);
    }
});

function slf_reschedule_cron($freq) {
    $ts = wp_next_scheduled(SLF_CRON_HOOK);
    if ($ts) {
        wp_unschedule_event($ts, SLF_CRON_HOOK);
    }
    if ($freq && $freq !== 'manual') {
        wp_schedule_event(time() + 60, $freq, SLF_CRON_HOOK);
    }
}

function slf_get_sync_dir() {
    $upload = wp_upload_dir();
    return array(
        'path' => trailingslashit($upload['basedir']) . 'starlight-files',
        'url'  => trailingslashit($upload['baseurl']) . 'starlight-files',
    );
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

    $project = 'General Stewardship';
    if (preg_match('/^(Project[_\-\s]?River|Project[_\-\s]?MidSpan)[_\-\s]+(.+)$/i', $stem, $pm)) {
        $project = ucwords(str_replace(array('_', '-'), ' ', $pm[1]));
        $stem    = $pm[2];
    }

    $title = trim(preg_replace('/[_\-]+/', ' ', $stem));
    $title = $title !== '' ? ucwords($title) : $filename;

    return array(
        'date'    => $date,
        'title'   => $title,
        'project' => $project,
        'ext'     => $ext,
    );
}

function slf_scan_local_folder() {
    $dir  = slf_get_sync_dir();
    $base = $dir['path'];
    $burl = $dir['url'];
    if (!is_dir($base)) {
        return array();
    }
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
        $parts = explode('/', $rel);
        $cat   = (count($parts) > 1) ? $parts[0] : 'Public Records';

        $parsed = slf_parse_filename($file->getFilename(), $file->getMTime());
        $id     = 'sync_' . md5($rel);
        $m      = $meta[$id] ?? array();

        $found[] = array(
            'id'       => $id,
            'source'   => 'folder',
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

function slf_fetch_gdrive_public($folder_url) {
    if (empty($folder_url)) return array();
    if (!preg_match('/(?:folders\/|id=)([a-zA-Z0-9_-]{10,})/', $folder_url, $m)) {
        return array();
    }
    $folder_id = $m[1];
    $cache_key = 'slf_gdrive_' . md5($folder_id);
    $cached    = get_transient($cache_key);
    if (is_array($cached)) {
        return $cached;
    }

    $resp = wp_remote_get('https://drive.google.com/embeddedfolderview?id=' . rawurlencode($folder_id) . '#list', array('timeout' => 10));
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
        return array();
    }
    $html = wp_remote_retrieve_body($resp);
    $meta = get_option(SLF_META_KEY, array());
    $out  = array();

    if (preg_match_all('/<a[^>]+href="(https:\/\/drive\.google\.com\/file\/d\/([^"\/]+)\/[^"]*)"[^>]*>.*?<div class="flip-entry-title">([^<]+)<\/div>/s', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $row) {
            $url    = html_entity_decode($row[1], ENT_QUOTES);
            $gid    = $row[2];
            $raw    = trim(html_entity_decode($row[3], ENT_QUOTES));
            $parsed = slf_parse_filename($raw);
            $id     = 'gd_' . md5($gid);
            $mm     = $meta[$id] ?? array();
            $out[]  = array(
                'id'        => $id,
                'gdrive_id' => $gid,
                'raw_name'  => $raw,
                'source'    => 'gdrive',
                'date'      => $mm['date'] ?? $parsed['date'],
                'title'     => $mm['title'] ?? $parsed['title'],
                'category'  => $mm['category'] ?? 'Google Drive',
                'project'   => $mm['project'] ?? $parsed['project'],
                'file_url'  => $url,
                'file_ext'  => $parsed['ext'],
                'pinned'    => !empty($mm['pinned']) ? 1 : 0,
                'hidden'    => !empty($mm['hidden']) ? 1 : 0,
            );
        }
    }
    set_transient($cache_key, $out, 15 * MINUTE_IN_SECONDS);
    return $out;
}

function slf_get_files($include_hidden = false) {
    $manual = get_option(SLF_OPTION_KEY, array());
    if (!is_array($manual)) $manual = array();
    foreach ($manual as &$item) {
        $item['source'] = $item['source'] ?? 'manual';
    }
    unset($item);

    $settings = get_option(SLF_SETTINGS_KEY, array());
    $synced   = slf_scan_local_folder();
    $gdrive   = slf_fetch_gdrive_public($settings['gdrive_url'] ?? '');

    $all = array_merge($manual, $synced, $gdrive);
    if (!$include_hidden) {
        $all = array_values(array_filter($all, function ($f) {
            return empty($f['hidden']);
        }));
    }

    usort($all, function ($a, $b) {
        $pa = !empty($a['pinned']) ? 1 : 0;
        $pb = !empty($b['pinned']) ? 1 : 0;
        if ($pa !== $pb) {
            return $pb - $pa;
        }
        return strcmp($b['date'] ?? '', $a['date'] ?? '');
    });
    return $all;
}

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook === 'toplevel_page_starlight-files') {
        wp_enqueue_media();
    }
});

add_shortcode('starlight_files', function ($atts) {
    $atts = shortcode_atts(array(
        'project'  => '',
        'category' => '',
        'featured' => '',
        'starred'  => '',
    ), $atts, 'starlight_files');

    $files = slf_get_files(false);
    if ($atts['featured'] === 'true' || $atts['starred'] === 'true') {
        $files = array_values(array_filter($files, function ($f) {
            return !empty($f['pinned']);
        }));
    }
    if ($atts['project'] !== '') {
        $proj = strtolower(trim($atts['project']));
        $files = array_values(array_filter($files, function ($f) use ($proj) {
            return strtolower(trim($f['project'] ?? '')) === $proj
                || sanitize_title($f['project'] ?? '') === sanitize_title($proj);
        }));
    }
    if ($atts['category'] !== '') {
        $cat = strtolower(trim($atts['category']));
        $files = array_values(array_filter($files, function ($f) use ($cat) {
            return strtolower(trim($f['category'] ?? '')) === $cat;
        }));
    }

    $cats = array();
    foreach ($files as $f) {
        if (!empty($f['category']) && !in_array($f['category'], $cats, true)) {
            $cats[] = $f['category'];
        }
    }

    $uid = 'slf_' . wp_rand(1000, 9999);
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

      <table class="hf-docs-table">
        <thead>
          <tr>
            <th>Date</th>
            <th>Document Title</th>
            <th>Category</th>
            <th>Project / Topic</th>
            <th>File</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($files)) : ?>
            <tr><td colspan="5">No documents published yet.</td></tr>
          <?php else : foreach ($files as $f) :
              $cat_slug = strtolower($f['category'] ?? '');
              $ext = strtoupper($f['file_ext'] ?: 'PDF');
          ?>
            <tr data-cat="<?php echo esc_attr($cat_slug); ?>">
              <td><?php echo esc_html($f['date']); ?></td>
              <td>
                <?php if (!empty($f['pinned'])) : ?><span title="Highlighted Document" style="color:#d97706;font-weight:700;">&#9733; </span><?php endif; ?>
                <?php echo esc_html($f['title']); ?>
              </td>
              <td><span class="hf-doc-badge"><?php echo esc_html($f['category']); ?></span></td>
              <td><?php echo esc_html($f['project']); ?></td>
              <td><a class="hf-doc-dl" href="<?php echo esc_url($f['file_url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($ext); ?></a></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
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
        wrap.querySelectorAll('tbody tr').forEach(function(row) {
          var rCat = row.getAttribute('data-cat') || '';
          var catMatch = (activeCat === 'all' || rCat === activeCat);
          var textMatch = row.innerText.toLowerCase().indexOf(q) !== -1;
          row.style.display = (catMatch && textMatch) ? '' : 'none';
        });
      }
    </script>
    <?php
    return ob_get_clean();
});

add_action('admin_menu', function () {
    add_menu_page(
        'Starlight Files',
        'Starlight Files',
        'manage_options',
        'starlight-files',
        'slf_render_admin_page',
        'dashicons-media-document',
        27
    );
});

function slf_render_admin_page() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $manual   = get_option(SLF_OPTION_KEY, array());
    if (!is_array($manual)) $manual = array();
    $meta     = get_option(SLF_META_KEY, array());
    if (!is_array($meta)) $meta = array();
    $settings = get_option(SLF_SETTINGS_KEY, array());
    if (!is_array($settings)) $settings = array();

    if (!isset($settings['categories'])) $settings['categories'] = slf_default_categories();
    if (!isset($settings['projects']))   $settings['projects']   = slf_default_projects();

    // Row actions
    if (isset($_GET['slf_action'], $_GET['slf_id'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_row_action')) {
        $tid = sanitize_text_field($_GET['slf_id']);
        $act = sanitize_key($_GET['slf_action']);
        if ($act === 'pin') {
            if (strpos($tid, 'sync_') === 0 || strpos($tid, 'gd_') === 0) {
                $meta[$tid]['pinned'] = empty($meta[$tid]['pinned']) ? 1 : 0;
                update_option(SLF_META_KEY, $meta);
            } else {
                foreach ($manual as &$f) {
                    if ($f['id'] === $tid) $f['pinned'] = empty($f['pinned']) ? 1 : 0;
                }
                unset($f);
                update_option(SLF_OPTION_KEY, $manual);
            }
        } elseif ($act === 'hide') {
            $meta[$tid]['hidden'] = empty($meta[$tid]['hidden']) ? 1 : 0;
            update_option(SLF_META_KEY, $meta);
        } elseif ($act === 'delete') {
            $manual = array_values(array_filter($manual, function ($f) use ($tid) {
                return $f['id'] !== $tid;
            }));
            update_option(SLF_OPTION_KEY, $manual);
        }
        echo '<div class="notice notice-success is-dismissible"><p>Document list updated.</p></div>';
    }

    // Category & Project/Tag Manager Actions
    if (isset($_POST['slf_add_term']) && check_admin_referer('slf_tax_form')) {
        $kind = sanitize_key($_POST['term_kind'] ?? 'categories');
        $val  = sanitize_text_field(trim($_POST['term_name'] ?? ''));
        if ($val !== '' && in_array($kind, array('categories', 'projects'), true)) {
            if (!in_array($val, $settings[$kind], true)) {
                $settings[$kind][] = $val;
                update_option(SLF_SETTINGS_KEY, $settings);
            }
        }
        echo '<div class="notice notice-success is-dismissible"><p>Added "' . esc_html($val) . '".</p></div>';
    }
    if (isset($_GET['slf_del_term'], $_GET['slf_kind'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_tax_del')) {
        $kind = sanitize_key($_GET['slf_kind']);
        $val  = sanitize_text_field(wp_unslash($_GET['slf_del_term']));
        if (in_array($kind, array('categories', 'projects'), true)) {
            $settings[$kind] = array_values(array_filter($settings[$kind], function ($x) use ($val) {
                return $x !== $val;
            }));
            update_option(SLF_SETTINGS_KEY, $settings);
        }
        echo '<div class="notice notice-success is-dismissible"><p>Removed "' . esc_html($val) . '".</p></div>';
    }

    // Save Auto-Sync & Schedule Settings
    if (isset($_POST['slf_save_sync']) && check_admin_referer('slf_sync_form')) {
        $settings['gdrive_url'] = esc_url_raw($_POST['gdrive_url'] ?? '');
        $settings['sync_freq']  = sanitize_key($_POST['sync_freq'] ?? 'hourly');
        $settings['last_sync']  = current_time('mysql');
        update_option(SLF_SETTINGS_KEY, $settings);
        slf_reschedule_cron($settings['sync_freq']);
        if (!empty($settings['gdrive_url']) && preg_match('/(?:folders\/|id=)([a-zA-Z0-9_-]{10,})/', $settings['gdrive_url'], $gm)) {
            delete_transient('slf_gdrive_' . md5($gm[1]));
        }
        echo '<div class="notice notice-success is-dismissible"><p>Auto-sync schedule saved and refreshed.</p></div>';
    }

    // Optional Pull / Mirror Drive Files to Server
    if (isset($_POST['slf_pull_drive']) && check_admin_referer('slf_sync_form')) {
        $drive_items = slf_fetch_gdrive_public($settings['gdrive_url'] ?? '');
        $dir         = slf_get_sync_dir();
        $dest_dir    = trailingslashit($dir['path']) . 'Google Drive';
        if (!file_exists($dest_dir)) wp_mkdir_p($dest_dir);

        $pulled = 0;
        foreach ($drive_items as $di) {
            if (empty($di['gdrive_id']) || empty($di['raw_name'])) continue;
            $dl_url = 'https://drive.google.com/uc?export=download&id=' . rawurlencode($di['gdrive_id']);
            $resp   = wp_remote_get($dl_url, array('timeout' => 20));
            if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) continue;
            $body = wp_remote_retrieve_body($resp);
            if (strlen($body) > 0 && stripos($body, '<!DOCTYPE html') === false) {
                $safe = sanitize_file_name($di['raw_name']);
                file_put_contents(trailingslashit($dest_dir) . $safe, $body);
                $pulled++;
            }
        }
        echo '<div class="notice notice-success is-dismissible"><p>Pulled ' . intval($pulled) . ' file(s) from Google Drive into <code>Google Drive/</code> on your server.</p></div>';
    }

    // Bulk Dropzone Upload
    if (isset($_POST['slf_bulk_upload']) && check_admin_referer('slf_bulk_form') && !empty($_FILES['slf_bulk_files']['name'][0])) {
        $cat     = sanitize_text_field($_POST['bulk_category'] ?: 'Agendas & Minutes');
        $project = sanitize_text_field($_POST['bulk_project'] ?: 'General Stewardship');
        $dir     = slf_get_sync_dir();
        $sub     = trailingslashit($dir['path']) . sanitize_file_name($cat);
        if (!file_exists($sub)) wp_mkdir_p($sub);

        $uploaded_count = 0;
        $names = $_FILES['slf_bulk_files']['name'];
        $tmps  = $_FILES['slf_bulk_files']['tmp_name'];
        $errs  = $_FILES['slf_bulk_files']['error'];
        for ($i = 0; $i < count($names); $i++) {
            if ($errs[$i] !== UPLOAD_ERR_OK) continue;
            $safe = sanitize_file_name($names[$i]);
            $dest = trailingslashit($sub) . $safe;
            if (@move_uploaded_file($tmps[$i], $dest)) {
                $rel = sanitize_file_name($cat) . '/' . $safe;
                $id  = 'sync_' . md5($rel);
                $meta[$id]['category'] = $cat;
                if ($project !== '') $meta[$id]['project'] = $project;
                $uploaded_count++;
            }
        }
        update_option(SLF_META_KEY, $meta);
        echo '<div class="notice notice-success is-dismissible"><p>Uploaded ' . intval($uploaded_count) . ' file(s) into auto-sync folder.</p></div>';
    }

    // Save Manual OR Edit Any Row (Folder / Drive / Manual)
    if (isset($_POST['slf_save_file']) && check_admin_referer('slf_save_form')) {
        $edit_source = sanitize_key($_POST['edit_source'] ?? 'manual');
        $id          = sanitize_text_field($_POST['id'] ?? '');
        if ($id !== '' && ($edit_source === 'folder' || $edit_source === 'gdrive')) {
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
                'date'     => sanitize_text_field($_POST['date']),
                'title'    => sanitize_text_field($_POST['title']),
                'category' => sanitize_text_field($_POST['category']),
                'project'  => sanitize_text_field($_POST['project']),
                'file_url' => $url,
                'file_ext' => $ext,
                'pinned'   => !empty($_POST['pinned']) ? 1 : 0,
            );
            $updated = false;
            foreach ($manual as &$f) {
                if ($f['id'] === $id) {
                    $f = $entry;
                    $updated = true;
                }
            }
            unset($f);
            if (!$updated) $manual[] = $entry;
            update_option(SLF_OPTION_KEY, $manual);
            echo '<div class="notice notice-success is-dismissible"><p>Document saved.</p></div>';
        }
    }

    $all_files  = slf_get_files(true);
    $dir_info   = slf_get_sync_dir();
    $cats       = slf_get_categories();
    $projs      = slf_get_projects();
    $edit_item  = null;
    if (isset($_GET['edit'])) {
        $eid = sanitize_text_field($_GET['edit']);
        foreach ($all_files as $af) {
            if ($af['id'] === $eid) {
                $edit_item = $af;
                break;
            }
        }
    }
    ?>
    <div class="wrap">
      <h1>&#128196; Starlight Files (Two-Mode Library)</h1>
      <p>Embed with <code>[starlight_files]</code>, filter by project with <code>[starlight_files project="Project River"]</code>, or show &#9733; highlighted filings with <code>[starlight_files featured="true"]</code>.</p>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin:18px 0;">
        <form method="post" enctype="multipart/form-data" style="background:#fff;padding:18px;border:1px solid #ccd0d4;border-radius:6px;">
          <?php wp_nonce_field('slf_bulk_form'); ?>
          <h2 style="margin-top:0;">Mode 1A: Bulk Upload Dropzone</h2>
          <p>Drop multiple PDFs/files at once into a Category &amp; Project. Dates &amp; titles are auto-parsed from filenames.</p>
          <p>
            <label>Category: </label>
            <select name="bulk_category">
              <?php foreach ($cats as $c) : ?>
                <option value="<?php echo esc_attr($c); ?>"><?php echo esc_html($c); ?></option>
              <?php endforeach; ?>
            </select>
            &nbsp; <label>Project: </label>
            <select name="bulk_project">
              <?php foreach ($projs as $p) : ?>
                <option value="<?php echo esc_attr($p); ?>"><?php echo esc_html($p); ?></option>
              <?php endforeach; ?>
            </select>
          </p>
          <p><input type="file" name="slf_bulk_files[]" multiple required></p>
          <p><button type="submit" name="slf_bulk_upload" class="button button-primary">Upload Files</button></p>
        </form>

        <form method="post" style="background:#fff;padding:18px;border:1px solid #ccd0d4;border-radius:6px;">
          <?php wp_nonce_field('slf_sync_form'); ?>
          <h2 style="margin-top:0;">Mode 1B: Scheduled Google Drive Sync &amp; Folder</h2>
          <p><strong>Server Auto-Sync Folder:</strong><br><code><?php echo esc_html($dir_info['path']); ?></code></p>
          <p><label><strong>Public Google Drive Folder URL</strong> (Direct Links, Zero API Keys):</label><br>
          <input type="url" name="gdrive_url" class="large-text" value="<?php echo esc_attr($settings['gdrive_url'] ?? ''); ?>" placeholder="https://drive.google.com/drive/folders/..."></p>
          <p>
            <label><strong>Schedule:</strong> </label>
            <select name="sync_freq">
              <option value="slf_15min" <?php selected($settings['sync_freq'] ?? 'hourly', 'slf_15min'); ?>>Every 15 Minutes</option>
              <option value="hourly" <?php selected($settings['sync_freq'] ?? 'hourly', 'hourly'); ?>>Hourly</option>
              <option value="twicedaily" <?php selected($settings['sync_freq'] ?? '', 'twicedaily'); ?>>Twice Daily</option>
              <option value="daily" <?php selected($settings['sync_freq'] ?? '', 'daily'); ?>>Daily</option>
              <option value="manual" <?php selected($settings['sync_freq'] ?? '', 'manual'); ?>>Manual Only</option>
            </select>
            <?php if (!empty($settings['last_sync'])) : ?>
              <span style="color:#64748b;margin-left:8px;">Last sync: <?php echo esc_html($settings['last_sync']); ?></span>
            <?php endif; ?>
          </p>
          <p>
            <button type="submit" name="slf_save_sync" class="button button-primary">Save &amp; Sync Now</button>
            <button type="submit" name="slf_pull_drive" class="button" style="margin-left:8px;">Pull / Mirror Drive Files to Server</button>
          </p>
        </form>
      </div>

      <div style="background:#fff;padding:16px 18px;border:1px solid #ccd0d4;border-radius:6px;margin-bottom:18px;">
        <h2 style="margin-top:0;">Categories &amp; Project Tags Manager</h2>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;">
          <div>
            <strong>Categories:</strong>
            <div style="margin:8px 0;display:flex;flex-wrap:wrap;gap:6px;">
              <?php foreach ($cats as $c) :
                  $du = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_kind=categories&slf_del_term=' . urlencode($c)), 'slf_tax_del');
              ?>
                <span style="background:#ecfdf5;border:1px solid #a7f3d0;padding:3px 10px;border-radius:999px;font-size:12px;">
                  <?php echo esc_html($c); ?> <a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;text-decoration:none;margin-left:4px;" title="Remove">&times;</a>
                </span>
              <?php endforeach; ?>
            </div>
            <form method="post" style="display:flex;gap:6px;">
              <?php wp_nonce_field('slf_tax_form'); ?>
              <input type="hidden" name="term_kind" value="categories">
              <input type="text" name="term_name" placeholder="New Category..." required>
              <button type="submit" name="slf_add_term" class="button">Add Category</button>
            </form>
          </div>
          <div>
            <strong>Project / Topic Tags:</strong>
            <div style="margin:8px 0;display:flex;flex-wrap:wrap;gap:6px;">
              <?php foreach ($projs as $p) :
                  $du = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_kind=projects&slf_del_term=' . urlencode($p)), 'slf_tax_del');
              ?>
                <span style="background:#f1f5f9;border:1px solid #cbd5e1;padding:3px 10px;border-radius:999px;font-size:12px;">
                  <?php echo esc_html($p); ?> <a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;text-decoration:none;margin-left:4px;" title="Remove">&times;</a>
                </span>
              <?php endforeach; ?>
            </div>
            <form method="post" style="display:flex;gap:6px;">
              <?php wp_nonce_field('slf_tax_form'); ?>
              <input type="hidden" name="term_kind" value="projects">
              <input type="text" name="term_name" placeholder="New Project / Tag..." required>
              <button type="submit" name="slf_add_term" class="button">Add Project Tag</button>
            </form>
          </div>
        </div>
      </div>

      <table class="widefat striped" style="margin-top:16px;">
        <thead>
          <tr>
            <th title="Highlight & pin document to top" style="cursor:help;">&#9733;</th>
            <th>Source</th>
            <th>Date</th>
            <th>Title</th>
            <th>Category</th>
            <th>Project / Topic</th>
            <th>File</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($all_files)) : ?>
          <tr><td colspan="8">No documents yet.</td></tr>
        <?php else : foreach ($all_files as $f) :
            $pin_url  = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=pin&slf_id=' . urlencode($f['id'])), 'slf_row_action');
            $hide_url = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=hide&slf_id=' . urlencode($f['id'])), 'slf_row_action');
            $del_url  = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=delete&slf_id=' . urlencode($f['id'])), 'slf_row_action');
            $edit_url = admin_url('admin.php?page=starlight-files&edit=' . urlencode($f['id']));
            $pinned   = !empty($f['pinned']);
            $hidden   = !empty($f['hidden']);
        ?>
          <tr style="<?php echo $hidden ? 'opacity:0.45;' : ''; ?>">
            <td>
              <a href="<?php echo esc_url($pin_url); ?>" style="text-decoration:none;font-size:18px;color:<?php echo $pinned ? '#d97706' : '#94a3b8'; ?>;" title="★ Highlight & pin document to top">
                <?php echo $pinned ? '&#9733;' : '&#9734;'; ?>
              </a>
            </td>
            <td><?php echo esc_html(ucfirst($f['source'] ?? 'manual')); ?></td>
            <td><?php echo esc_html($f['date']); ?></td>
            <td><strong><?php echo esc_html($f['title']); ?></strong></td>
            <td><?php echo esc_html($f['category']); ?></td>
            <td><?php echo esc_html($f['project']); ?></td>
            <td><a href="<?php echo esc_url($f['file_url']); ?>" target="_blank"><?php echo esc_html($f['file_ext'] ?: 'PDF'); ?></a></td>
            <td>
              <a href="<?php echo esc_url($edit_url); ?>">Edit</a> |
              <?php if (($f['source'] ?? 'manual') === 'manual') : ?>
                <a href="<?php echo esc_url($del_url); ?>" onclick="return confirm('Delete this document?');" style="color:#b91c1c;">Delete</a>
              <?php else : ?>
                <a href="<?php echo esc_url($hide_url); ?>"><?php echo $hidden ? 'Unhide' : 'Hide'; ?></a>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>

      <h2 style="margin-top:28px;"><?php echo $edit_item ? 'Edit Document (' . esc_html(ucfirst($edit_item['source'] ?? 'manual')) . ')' : 'Mode 2: Add Individual Document (Media Library or External URL)'; ?></h2>
      <form method="post" style="max-width:740px;background:#fff;padding:20px;border:1px solid #ccd0d4;border-radius:6px;">
        <?php wp_nonce_field('slf_save_form'); ?>
        <input type="hidden" name="id" value="<?php echo esc_attr($edit_item['id'] ?? ''); ?>">
        <input type="hidden" name="edit_source" value="<?php echo esc_attr($edit_item['source'] ?? 'manual'); ?>">
        <table class="form-table">
          <tr><th><label>Document Date</label></th><td><input type="date" name="date" required value="<?php echo esc_attr($edit_item['date'] ?? current_time('Y-m-d')); ?>"></td></tr>
          <tr><th><label>Document Title</label></th><td><input type="text" name="title" class="large-text" required value="<?php echo esc_attr($edit_item['title'] ?? ''); ?>"></td></tr>
          <tr>
            <th><label>Category</label></th>
            <td>
              <select name="category">
                <?php foreach ($cats as $c) : ?>
                  <option value="<?php echo esc_attr($c); ?>" <?php selected($edit_item['category'] ?? '', $c); ?>><?php echo esc_html($c); ?></option>
                <?php endforeach; ?>
              </select>
            </td>
          </tr>
          <tr>
            <th><label>Project / Topic</label></th>
            <td>
              <select name="project">
                <?php foreach ($projs as $p) : ?>
                  <option value="<?php echo esc_attr($p); ?>" <?php selected($edit_item['project'] ?? 'General Stewardship', $p); ?>><?php echo esc_html($p); ?></option>
                <?php endforeach; ?>
              </select>
            </td>
          </tr>
          <?php if (!$edit_item || ($edit_item['source'] ?? 'manual') === 'manual') : ?>
          <tr>
            <th><label>File URL (Drive, Dropbox, or Media)</label></th>
            <td>
              <input type="url" id="slf_file_url" name="file_url" class="large-text" required value="<?php echo esc_attr($edit_item['file_url'] ?? ''); ?>" placeholder="https://...">
              <p><button type="button" class="button" id="slf_pick_media">Choose / Upload from Media Library</button></p>
            </td>
          </tr>
          <?php endif; ?>
          <tr><th title="Highlight & pin document to top" style="cursor:help;"><label>&#9733;</label></th><td><label title="Highlight & pin document to top"><input type="checkbox" name="pinned" value="1" <?php checked(!empty($edit_item['pinned'])); ?>> <span style="color:#d97706;font-size:16px;">&#9733;</span> <span style="color:#64748b;font-size:12px;">(Pin to top — hover for info)</span></label></td></tr>
        </table>
        <p>
          <button type="submit" name="slf_save_file" class="button button-primary"><?php echo $edit_item ? 'Update Document' : 'Save Document'; ?></button>
          <?php if ($edit_item) : ?><a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files')); ?>" class="button" style="margin-left:8px;">Cancel</a><?php endif; ?>
        </p>
      </form>
    </div>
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
    <?php
}
