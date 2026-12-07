<?php
/**
 * Plugin Name: Starlight Files
 * Description: Lightweight two-mode searchable public documents & records library ([starlight_files]): File List + Settings + Categories & Tags submenu, Multi-Feed Google Drive / Server Folder sync, Folder-Category toggle, Chip Picker, Layout Themes, Custom CSS, and 1-click ★.
 * Version: 1.8.0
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
    if (!isset($s['folder_infer_cat'])) $s['folder_infer_cat'] = 1;
    if (!isset($s['theme']))            $s['theme'] = 'table';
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

add_action(SLF_CRON_HOOK, function () {
    $s = slf_get_settings();
    foreach ($s['feeds'] as $feed) {
        if (!empty($feed['url']) && preg_match('/(?:folders\/|id=)([a-zA-Z0-9_-]{10,})/', $feed['url'], $gm)) {
            delete_transient('slf_gdrive_' . md5($gm[1]));
            slf_fetch_gdrive_public($feed);
        }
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
        $parts = explode('/', $rel);
        $cat   = ($infer && count($parts) > 1) ? $parts[0] : 'Uncategorized';

        $parsed = slf_parse_filename($file->getFilename(), $file->getMTime());
        $id     = 'sync_' . md5($rel);
        $m      = $meta[$id] ?? array();

        $found[] = array(
            'id'       => $id,
            'source'   => 'folder',
            'feed'     => 'server-folder',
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
    $folder_url = $feed['url'] ?? '';
    if (empty($folder_url)) return array();
    if (!preg_match('/(?:folders\/|id=)([a-zA-Z0-9_-]{10,})/', $folder_url, $m)) return array();

    $folder_id = $m[1];
    $cache_key = 'slf_gdrive_' . md5($folder_id);
    $cached    = get_transient($cache_key);
    if (is_array($cached)) return $cached;

    $resp = wp_remote_get('https://drive.google.com/embeddedfolderview?id=' . rawurlencode($folder_id) . '#list', array('timeout' => 10));
    if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) return array();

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
                'feed'      => $feed['slug'] ?? 'google-drive',
                'date'      => $mm['date'] ?? $parsed['date'],
                'title'     => $mm['title'] ?? $parsed['title'],
                'category'  => $mm['category'] ?? ($feed['category'] ?: 'Uncategorized'),
                'project'   => $mm['project'] ?? ($feed['project'] ?: $parsed['project']),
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
        $item['feed']   = $item['feed'] ?? 'manual';
    }
    unset($item);

    $s      = slf_get_settings();
    $synced = slf_scan_local_folder();
    $gdrive = array();
    foreach ($s['feeds'] as $feed) {
        $gdrive = array_merge($gdrive, slf_fetch_gdrive_public($feed));
    }

    $all = array_merge($manual, $synced, $gdrive);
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

add_action('wp_head', function () {
    $s = slf_get_settings();
    ?>
    <style id="starlight-files-css">
      .slf-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 18px; margin-top: 14px; }
      .slf-card { background: #ffffff; border: 1px solid #e2e8f0; border-top: 4px solid #15803d; border-radius: 10px; padding: 18px; display: flex; flex-direction: column; }
      .slf-card-meta { font-size: 0.82rem; color: #64748b; margin-bottom: 6px; }
      .slf-card h4 { margin: 0 0 10px; color: #0f3d2e; font-size: 1.05rem; flex-grow: 1; }
      .slf-card-foot { display: flex; justify-content: space-between; align-items: center; margin-top: 10px; }
      .slf-minimal { list-style: none; padding: 0; margin: 14px 0 0; border-top: 1px solid #e2e8f0; }
      .slf-minimal li { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; padding: 11px 4px; border-bottom: 1px solid #e2e8f0; }
      .slf-minimal-left { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
      .slf-minimal-date { font-family: monospace; color: #475569; font-size: 0.9rem; }
      <?php if (!empty($s['custom_css'])) echo wp_strip_all_tags($s['custom_css']); ?>
    </style>
    <?php
});

add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos($hook, 'starlight-files') !== false) {
        wp_enqueue_media();
    }
});

add_shortcode('starlight_files', function ($atts) {
    $s    = slf_get_settings();
    $atts = shortcode_atts(array(
        'project'  => '',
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
    if ($atts['project'] !== '') {
        $proj = strtolower(trim($atts['project']));
        $files = array_values(array_filter($files, function ($f) use ($proj) {
            return strtolower(trim($f['project'] ?? '')) === $proj || sanitize_title($f['project'] ?? '') === sanitize_title($proj);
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
          <?php foreach ($files as $f) : $cat_slug = strtolower($f['category'] ?? ''); $ext = strtoupper($f['file_ext'] ?: 'PDF'); ?>
          <div class="slf-card slf-item" data-cat="<?php echo esc_attr($cat_slug); ?>">
            <div class="slf-card-meta"><?php echo esc_html($f['date']); ?> &bull; <?php echo esc_html($f['project']); ?></div>
            <h4><?php if (!empty($f['pinned'])) : ?><span style="color:#d97706;">&#9733; </span><?php endif; ?><?php echo esc_html($f['title']); ?></h4>
            <div class="slf-card-foot">
              <span class="hf-doc-badge"><?php echo esc_html($f['category']); ?></span>
              <a class="hf-doc-dl" href="<?php echo esc_url($f['file_url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($ext); ?></a>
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
            <a class="hf-doc-dl" href="<?php echo esc_url($f['file_url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($ext); ?></a>
          </li>
          <?php endforeach; ?>
        </ul>
      <?php else : ?>
        <table class="hf-docs-table">
          <thead><tr><th>Date</th><th>Document Title</th><th>Category</th><th>Project / Topic</th><th>File</th></tr></thead>
          <tbody>
            <?php foreach ($files as $f) : $cat_slug = strtolower($f['category'] ?? ''); $ext = strtoupper($f['file_ext'] ?: 'PDF'); ?>
            <tr class="slf-item" data-cat="<?php echo esc_attr($cat_slug); ?>">
              <td><?php echo esc_html($f['date']); ?></td>
              <td><?php if (!empty($f['pinned'])) : ?><span title="Starred Document" style="color:#d97706;font-weight:700;">&#9733; </span><?php endif; ?><?php echo esc_html($f['title']); ?></td>
              <td><span class="hf-doc-badge"><?php echo esc_html($f['category']); ?></span></td>
              <td><?php echo esc_html($f['project']); ?></td>
              <td><a class="hf-doc-dl" href="<?php echo esc_url($f['file_url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($ext); ?></a></td>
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
      <h1>&#127991; Starlight Files &mdash; Categories &amp; Project Tags</h1>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:16px;">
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
    $settings = slf_get_settings();
    $cats     = slf_get_categories();
    $projs    = slf_get_projects();
    $dir_info = slf_get_sync_dir();

    if (isset($_POST['slf_add_feed']) && check_admin_referer('slf_feed_form')) {
        $name = sanitize_text_field($_POST['feed_name'] ?? 'Google Drive');
        $slug = sanitize_title($name) ?: ('feed-' . time());
        $settings['feeds'][] = array(
            'slug'     => $slug,
            'name'     => $name,
            'url'      => esc_url_raw($_POST['feed_url'] ?? ''),
            'category' => sanitize_text_field($_POST['feed_category'] ?? 'Uncategorized'),
            'project'  => sanitize_text_field($_POST['feed_project'] ?? 'Untagged'),
        );
        update_option(SLF_SETTINGS_KEY, $settings);
        echo '<div class="notice notice-success is-dismissible"><p>Cloud feed added.</p></div>';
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
    if (isset($_GET['slf_del_feed'], $_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'slf_feed_del')) {
        $slug = sanitize_text_field($_GET['slf_del_feed']);
        $settings['feeds'] = array_values(array_filter($settings['feeds'], function ($fd) use ($slug) { return ($fd['slug'] ?? '') !== $slug; }));
        update_option(SLF_SETTINGS_KEY, $settings);
        echo '<div class="notice notice-success is-dismissible"><p>Cloud feed removed.</p></div>';
    }
    if (isset($_POST['slf_save_settings']) && check_admin_referer('slf_settings_form')) {
        $settings['sync_freq']        = sanitize_key($_POST['sync_freq'] ?? 'hourly');
        $settings['folder_infer_cat'] = !empty($_POST['folder_infer_cat']) ? 1 : 0;
        $settings['theme']            = sanitize_key($_POST['theme'] ?? 'table');
        $settings['custom_css']       = wp_strip_all_tags(wp_unslash($_POST['custom_css'] ?? ''));
        $settings['last_sync']        = current_time('mysql');
        update_option(SLF_SETTINGS_KEY, $settings);
        slf_reschedule_cron($settings['sync_freq']);
        foreach ($settings['feeds'] as $fd) {
            if (!empty($fd['url']) && preg_match('/(?:folders\/|id=)([a-zA-Z0-9_-]{10,})/', $fd['url'], $gm)) {
                delete_transient('slf_gdrive_' . md5($gm[1]));
            }
        }
        echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
    }
    ?>
    <div class="wrap">
      <h1>&#9881; Starlight Files &mdash; Settings &amp; Feeds</h1>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:16px;">
        <div style="background:#fff;padding:18px;border:1px solid #ccd0d4;border-radius:6px;">
          <h2 style="margin-top:0;">Cloud &amp; Folder Feeds</h2>
          <p><strong>Server Auto-Sync Folder:</strong><br><code><?php echo esc_html($dir_info['path']); ?></code> &rarr; <code>[starlight_files feed="server-folder"]</code></p>
          <?php if (!empty($settings['feeds'])) : ?>
            <table class="widefat striped" style="margin:12px 0;">
              <thead><tr><th>Feed</th><th>Shortcode</th><th>Action</th></tr></thead>
              <tbody>
                <?php foreach ($settings['feeds'] as $fd) : $du = wp_nonce_url(admin_url('admin.php?page=starlight-files-settings&slf_del_feed=' . urlencode($fd['slug'])), 'slf_feed_del'); ?>
                  <tr>
                    <td><strong><?php echo esc_html($fd['name']); ?></strong><br><small><?php echo esc_html($fd['category']); ?> / <?php echo esc_html($fd['project']); ?></small></td>
                    <td><code>[starlight_files feed="<?php echo esc_html($fd['slug']); ?>"]</code></td>
                    <td><a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;">Remove</a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
          <form method="post" style="margin-top:12px;">
            <?php wp_nonce_field('slf_feed_form'); ?>
            <p><input type="text" name="feed_name" placeholder="Feed Name (e.g. Project River Drive)" class="regular-text" required></p>
            <p><input type="url" name="feed_url" placeholder="https://drive.google.com/drive/folders/..." class="large-text" required></p>
            <p>
              <select name="feed_category">
                <option value="Uncategorized">Uncategorized (Default)</option>
                <?php foreach ($cats as $c) : ?><option value="<?php echo esc_attr($c); ?>"><?php echo esc_html($c); ?></option><?php endforeach; ?>
              </select>
              <select name="feed_project">
                <option value="Untagged">Untagged (Default)</option>
                <?php foreach ($projs as $p) : ?><option value="<?php echo esc_attr($p); ?>"><?php echo esc_html($p); ?></option><?php endforeach; ?>
              </select>
              <button type="submit" name="slf_add_feed" class="button button-primary">Add Cloud Feed</button>
            </p>
          </form>

          <hr style="margin:20px 0;">
          <h2 style="margin-top:0;">Categories &amp; Project Tags</h2>
          <div style="margin:8px 0 12px;">
            <strong>Categories:</strong>
            <div style="margin:6px 0;display:flex;flex-wrap:wrap;gap:6px;">
              <?php foreach ($cats as $c) : $du = wp_nonce_url(admin_url('admin.php?page=starlight-files-settings&slf_kind=categories&slf_del_term=' . urlencode($c)), 'slf_tax_del'); ?>
                <span style="background:#ecfdf5;border:1px solid #a7f3d0;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600;">
                  <?php echo esc_html($c); ?> <a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;text-decoration:none;margin-left:5px;">&times;</a>
                </span>
              <?php endforeach; ?>
            </div>
            <form method="post" style="display:flex;gap:6px;margin-top:6px;">
              <?php wp_nonce_field('slf_tax_form'); ?>
              <input type="hidden" name="term_kind" value="categories">
              <input type="text" name="term_name" placeholder="New Category..." required>
              <button type="submit" name="slf_add_term" class="button">Add Category</button>
            </form>
          </div>
          <div style="margin:14px 0 0;">
            <strong>Project / Topic Tags:</strong>
            <div style="margin:6px 0;display:flex;flex-wrap:wrap;gap:6px;">
              <?php foreach ($projs as $p) : $du = wp_nonce_url(admin_url('admin.php?page=starlight-files-settings&slf_kind=projects&slf_del_term=' . urlencode($p)), 'slf_tax_del'); ?>
                <span style="background:#f1f5f9;border:1px solid #cbd5e1;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600;">
                  <?php echo esc_html($p); ?> <a href="<?php echo esc_url($du); ?>" style="color:#b91c1c;text-decoration:none;margin-left:5px;">&times;</a>
                </span>
              <?php endforeach; ?>
            </div>
            <form method="post" style="display:flex;gap:6px;margin-top:6px;">
              <?php wp_nonce_field('slf_tax_form'); ?>
              <input type="hidden" name="term_kind" value="projects">
              <input type="text" name="term_name" placeholder="New Project / Tag..." required>
              <button type="submit" name="slf_add_term" class="button">Add Project Tag</button>
            </form>
          </div>
        </div>

        <form method="post" style="background:#fff;padding:18px;border:1px solid #ccd0d4;border-radius:6px;">
          <?php wp_nonce_field('slf_settings_form'); ?>
          <h2 style="margin-top:0;">Appearance, Folder Options &amp; Custom CSS</h2>
          <p><strong>Universal Shortcode:</strong> <code>[starlight_files]</code></p>
          <p><label><input type="checkbox" name="folder_infer_cat" value="1" <?php checked(!empty($settings['folder_infer_cat'])); ?>> Auto-infer Category from Server Subfolder Name</label></p>
          <p>
            <label><strong>Layout Theme:</strong></label><br>
            <select name="theme">
              <option value="table" <?php selected($settings['theme'], 'table'); ?>>Clean Table (Default)</option>
              <option value="cards" <?php selected($settings['theme'], 'cards'); ?>>Card Grid</option>
              <option value="minimal" <?php selected($settings['theme'], 'minimal'); ?>>Minimal Hairline List</option>
            </select>
          </p>
          <p>
            <label><strong>Auto-Sync Schedule:</strong></label><br>
            <select name="sync_freq">
              <option value="slf_15min" <?php selected($settings['sync_freq'], 'slf_15min'); ?>>Every 15 Minutes</option>
              <option value="hourly" <?php selected($settings['sync_freq'], 'hourly'); ?>>Hourly</option>
              <option value="twicedaily" <?php selected($settings['sync_freq'], 'twicedaily'); ?>>Twice Daily</option>
              <option value="daily" <?php selected($settings['sync_freq'], 'daily'); ?>>Daily</option>
              <option value="manual" <?php selected($settings['sync_freq'], 'manual'); ?>>Manual Only</option>
            </select>
          </p>
          <p>
            <label><strong>Custom CSS:</strong></label><br>
            <textarea name="custom_css" rows="5" class="large-text code" placeholder=".hf-docs-table th { background: #ecfdf5; }"><?php echo esc_textarea($settings['custom_css']); ?></textarea>
          </p>
          <p><button type="submit" name="slf_save_settings" class="button button-primary">Save Settings</button></p>
        </form>
      </div>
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
            if (strpos($tid, 'sync_') === 0 || strpos($tid, 'gd_') === 0) {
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
        } elseif ($act === 'delete') {
            $manual = array_values(array_filter($manual, function ($f) use ($tid) { return $f['id'] !== $tid; }));
            update_option(SLF_OPTION_KEY, $manual);
        }
        echo '<div class="notice notice-success is-dismissible"><p>Document list updated.</p></div>';
    }

    // Standard Bulk Actions
    if (isset($_POST['slf_apply_bulk']) && check_admin_referer('slf_list_bulk') && !empty($_POST['slf_ids']) && is_array($_POST['slf_ids'])) {
        $act = sanitize_key($_POST['slf_bulk_action'] ?? '');
        $ids = array_map('sanitize_text_field', wp_unslash($_POST['slf_ids']));
        $set_cat  = sanitize_text_field($_POST['slf_bulk_cat'] ?? '');
        $set_proj = sanitize_text_field($_POST['slf_bulk_proj'] ?? '');
        foreach ($ids as $tid) {
            $is_sync = (strpos($tid, 'sync_') === 0 || strpos($tid, 'gd_') === 0);
            if ($act === 'star' || $act === 'unstar') {
                $val = ($act === 'star') ? 1 : 0;
                if ($is_sync) $meta[$tid]['pinned'] = $val;
                else { foreach ($manual as &$f) { if ($f['id'] === $tid) $f['pinned'] = $val; } unset($f); }
            } elseif ($act === 'hide' || $act === 'unhide') {
                if ($is_sync) $meta[$tid]['hidden'] = ($act === 'hide') ? 1 : 0;
            } elseif ($act === 'set_cat' && $set_cat !== '') {
                if ($is_sync) $meta[$tid]['category'] = $set_cat;
                else { foreach ($manual as &$f) { if ($f['id'] === $tid) $f['category'] = $set_cat; } unset($f); }
            } elseif ($act === 'set_proj' && $set_proj !== '') {
                if ($is_sync) $meta[$tid]['project'] = $set_proj;
                else { foreach ($manual as &$f) { if ($f['id'] === $tid) $f['project'] = $set_proj; } unset($f); }
            } elseif ($act === 'delete' && !$is_sync) {
                $manual = array_values(array_filter($manual, function ($f) use ($tid) { return $f['id'] !== $tid; }));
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
        $names = $_FILES['slf_bulk_files']['name'];
        $tmps  = $_FILES['slf_bulk_files']['tmp_name'];
        $errs  = $_FILES['slf_bulk_files']['error'];
        for ($i = 0; $i < count($names); $i++) {
            if ($errs[$i] !== UPLOAD_ERR_OK) continue;
            $detected = slf_detect_from_filename($names[$i], $cats, $projs);
            $cat      = ($chosen_cat === 'Auto-Detect from Filename') ? $detected['category'] : $chosen_cat;
            $project  = ($chosen_proj === 'Auto-Detect from Filename') ? $detected['project'] : $chosen_proj;
            $sub      = trailingslashit($dir['path']) . sanitize_file_name($cat);
            if (!file_exists($sub)) wp_mkdir_p($sub);
            $safe = sanitize_file_name($names[$i]);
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
        echo '<div class="notice notice-success is-dismissible"><p>Uploaded ' . intval($uploaded_count) . ' file(s).</p></div>';
    }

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

    $all_files = slf_get_files(true);
    $edit_item = null;
    if (isset($_GET['edit'])) {
        $eid = sanitize_text_field($_GET['edit']);
        foreach ($all_files as $af) {
            if ($af['id'] === $eid) { $edit_item = $af; break; }
        }
    }
    ?>
    <div class="wrap">
      <h1 class="wp-heading-inline">&#128196; Starlight Files</h1>
      <button type="button" class="page-title-action" onclick="document.getElementById('slf-add-drawer').style.display=(document.getElementById('slf-add-drawer').style.display==='none'?'block':'none');">+ Add File</button>
      <button type="button" class="page-title-action" onclick="document.getElementById('slf-bulk-drawer').style.display=(document.getElementById('slf-bulk-drawer').style.display==='none'?'block':'none');">Bulk Upload</button>
      <hr class="wp-header-end">

      <div id="slf-bulk-drawer" style="display:none;background:#fff;padding:18px;border:1px solid #ccd0d4;border-radius:6px;margin:14px 0;">
        <form method="post" enctype="multipart/form-data">
          <?php wp_nonce_field('slf_bulk_form'); ?>
          <h2 style="margin-top:0;">Bulk Upload to Server Folder</h2>
          <p><strong>Category:</strong></p>
          <?php slf_render_chip_picker('bulk_category', array_merge(array('Auto-Detect from Filename', 'Uncategorized'), $cats), 'Auto-Detect from Filename'); ?>
          <p style="margin-top:12px;"><strong>Project / Topic:</strong></p>
          <?php slf_render_chip_picker('bulk_project', array_merge(array('Auto-Detect from Filename', 'Untagged'), $projs), 'Auto-Detect from Filename'); ?>
          <p style="margin-top:14px;"><input type="file" name="slf_bulk_files[]" multiple required></p>
          <p><button type="submit" name="slf_bulk_upload" class="button button-primary">Upload Files</button></p>
        </form>
      </div>

      <div id="slf-add-drawer" style="display:<?php echo $edit_item ? 'block' : 'none'; ?>;background:#fff;padding:20px;border:1px solid #ccd0d4;border-radius:6px;margin:14px 0;max-width:780px;">
        <h2 style="margin-top:0;"><?php echo $edit_item ? 'Edit Document (' . esc_html(ucfirst($edit_item['source'] ?? 'manual')) . ')' : 'Add Individual File (External Link or Media Library)'; ?></h2>
        <form method="post">
          <?php wp_nonce_field('slf_save_form'); ?>
          <input type="hidden" name="id" value="<?php echo esc_attr($edit_item['id'] ?? ''); ?>">
          <input type="hidden" name="edit_source" value="<?php echo esc_attr($edit_item['source'] ?? 'manual'); ?>">
          <table class="form-table">
            <tr><th><label>Document Date</label></th><td><input type="date" name="date" required value="<?php echo esc_attr($edit_item['date'] ?? current_time('Y-m-d')); ?>"></td></tr>
            <tr><th><label>Document Title</label></th><td><input type="text" name="title" class="large-text" required value="<?php echo esc_attr($edit_item['title'] ?? ''); ?>"></td></tr>
            <tr><th><label>Category</label></th><td><?php slf_render_chip_picker('category', array_merge(array('Uncategorized'), $cats), $edit_item['category'] ?? 'Uncategorized'); ?></td></tr>
            <tr><th><label>Project / Topic</label></th><td><?php slf_render_chip_picker('project', array_merge(array('Untagged'), $projs), $edit_item['project'] ?? 'Untagged'); ?></td></tr>
            <?php if (!$edit_item || ($edit_item['source'] ?? 'manual') === 'manual') : ?>
            <tr>
              <th><label>File URL (Google Drive, Dropbox, or Media)</label></th>
              <td>
                <input type="url" id="slf_file_url" name="file_url" class="large-text" required value="<?php echo esc_attr($edit_item['file_url'] ?? ''); ?>" placeholder="https://...">
                <p><button type="button" class="button" id="slf_pick_media">Choose / Upload from Media Library</button></p>
              </td>
            </tr>
            <?php endif; ?>
            <tr><th title="Starred / Highlighted document" style="cursor:help;"><label>&#9733;</label></th><td><label title="Starred / Highlighted document"><input type="checkbox" name="pinned" value="1" <?php checked(!empty($edit_item['pinned'])); ?>> <span style="color:#d97706;font-size:16px;">&#9733;</span> <span style="color:#64748b;font-size:12px;">(Starred — pins to top)</span></label></td></tr>
          </table>
          <p>
            <button type="submit" name="slf_save_file" class="button button-primary"><?php echo $edit_item ? 'Update Document' : 'Save Document'; ?></button>
            <?php if ($edit_item) : ?><a href="<?php echo esc_url(admin_url('admin.php?page=starlight-files')); ?>" class="button" style="margin-left:8px;">Cancel</a><?php endif; ?>
          </p>
        </form>
      </div>

      <form method="post">
        <?php wp_nonce_field('slf_list_bulk'); ?>
        <div class="tablenav top" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;margin:10px 0;">
          <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">
            <select name="slf_bulk_action">
              <option value="">Bulk actions</option>
              <option value="star">&#9733; Starred</option>
              <option value="unstar">&#9734; Un-star</option>
              <option value="set_cat">Set Category &rarr;</option>
              <option value="set_proj">Set Project Tag &rarr;</option>
              <option value="hide">Hide Selected</option>
              <option value="unhide">Unhide Selected</option>
              <option value="delete">Delete Selected (Manual)</option>
            </select>
            <select name="slf_bulk_cat"><?php foreach ($cats as $c) : ?><option value="<?php echo esc_attr($c); ?>"><?php echo esc_html($c); ?></option><?php endforeach; ?></select>
            <select name="slf_bulk_proj"><?php foreach ($projs as $p) : ?><option value="<?php echo esc_attr($p); ?>"><?php echo esc_html($p); ?></option><?php endforeach; ?></select>
            <button type="submit" name="slf_apply_bulk" class="button action">Apply</button>
          </div>
          <div>
            <input type="search" id="slfAdminSearch" placeholder="Search files..." oninput="slfAdminFilter()" style="min-width:220px;">
            <select id="slfAdminCatFilter" onchange="slfAdminFilter()">
              <option value="">All Categories</option>
              <?php foreach ($cats as $c) : ?><option value="<?php echo esc_attr(strtolower($c)); ?>"><?php echo esc_html($c); ?></option><?php endforeach; ?>
            </select>
          </div>
        </div>

        <table class="widefat striped" id="slfAdminTable">
          <thead>
            <tr>
              <td class="manage-column column-cb check-column"><input type="checkbox" onclick="document.querySelectorAll('.slf-row-cb').forEach(c=>c.checked=this.checked);"></td>
              <th title="Starred / Highlighted document" style="cursor:help;">&#9733;</th>
              <th>Source / Feed</th>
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
            <tr><td colspan="9">No documents yet. Click <strong>+ Add File</strong> or configure a feed in <strong>Settings &amp; Feeds</strong>.</td></tr>
          <?php else : foreach ($all_files as $f) :
              $pin_url  = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=pin&slf_id=' . urlencode($f['id'])), 'slf_row_action');
              $hide_url = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=hide&slf_id=' . urlencode($f['id'])), 'slf_row_action');
              $del_url  = wp_nonce_url(admin_url('admin.php?page=starlight-files&slf_action=delete&slf_id=' . urlencode($f['id'])), 'slf_row_action');
              $edit_url = admin_url('admin.php?page=starlight-files&edit=' . urlencode($f['id']));
              $pinned   = !empty($f['pinned']);
              $hidden   = !empty($f['hidden']);
          ?>
            <tr class="slf-admin-row" data-cat="<?php echo esc_attr(strtolower($f['category'] ?? '')); ?>" style="<?php echo $hidden ? 'opacity:0.45;' : ''; ?>">
              <th scope="row" class="check-column"><input type="checkbox" class="slf-row-cb" name="slf_ids[]" value="<?php echo esc_attr($f['id']); ?>"></th>
              <td><a href="<?php echo esc_url($pin_url); ?>" style="text-decoration:none;font-size:18px;color:<?php echo $pinned ? '#d97706' : '#94a3b8'; ?>;" title="★ Starred document"><?php echo $pinned ? '&#9733;' : '&#9734;'; ?></a></td>
              <td><?php echo esc_html($f['feed'] ?: ucfirst($f['source'] ?? 'manual')); ?></td>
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
      </form>
      <script>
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
