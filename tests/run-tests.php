<?php
/**
 * Lightweight CLI unit tests for Starlight Files.
 * Run with: php tests/run-tests.php
 */

require_once __DIR__ . '/wp-stubs.php';
require_once __DIR__ . '/../starlight-files.php';

$passed = 0;
$failed = 0;

function slf_assert( $condition, $label ) {
	global $passed, $failed;
	if ( $condition ) {
		$passed++;
	} else {
		$failed++;
		fwrite( STDERR, "[FAIL] {$label}\n" );
	}
}

// 1. Upload allowlist security checks.
slf_assert( slf_is_allowed_upload( 'board-agenda.pdf' ) === true, 'Allows .pdf uploads' );
slf_assert( slf_is_allowed_upload( 'summary.docx' ) === true, 'Allows .docx uploads' );
slf_assert( slf_is_allowed_upload( 'budget.xlsx' ) === true, 'Allows .xlsx uploads' );
slf_assert( slf_is_allowed_upload( 'shell.php' ) === false, 'Blocks .php uploads' );
slf_assert( slf_is_allowed_upload( 'evil.php.pdf' ) === false, 'Blocks double-extension .php.pdf uploads' );
slf_assert( slf_is_allowed_upload( 'installer.exe' ) === false, 'Blocks .exe uploads' );
slf_assert( slf_is_allowed_upload( 'script.sh' ) === false, 'Blocks .sh uploads' );

// 2. Synced ID detection.
slf_assert( slf_is_synced_id( 'gd_abc123' ) === true, 'Detects Google Drive synced ID' );
slf_assert( slf_is_synced_id( 'dbx_xyz789' ) === true, 'Detects Dropbox synced ID' );
slf_assert( slf_is_synced_id( 'od_123456' ) === true, 'Detects OneDrive synced ID' );
slf_assert( slf_is_synced_id( 'sync_local' ) === true, 'Detects local sync ID' );
slf_assert( slf_is_synced_id( 'manual_42' ) === false, 'Does not misclassify manual ID as synced' );

// 3. Filename parsing.
$parsed1 = slf_parse_filename( '2026-04-15_board-meeting-minutes.pdf' );
slf_assert( '2026-04-15' === $parsed1['date'] && 'Board Meeting Minutes' === $parsed1['title'] && 'PDF' === $parsed1['ext'], 'Parses ISO-dated filename cleanly' );
$parsed2 = slf_parse_filename( '20260501_annual_report.docx' );
slf_assert( '2026-05-01' === $parsed2['date'] && 'Annual Report' === $parsed2['title'] && 'DOCX' === $parsed2['ext'], 'Parses compact YYYYMMDD filename cleanly' );

// 4. Exclusion rules matching.
slf_assert( slf_matches_exclude( 'Draft Minutes 2026', 'G', 'Draft*' ) === true, 'Matches wildcard exclude rule' );
slf_assert( slf_matches_exclude( 'Final Minutes 2026', 'G', 'Draft*' ) === false, 'Does not exclude non-matching title' );
slf_assert( slf_matches_exclude( 'Internal Notes', 'G', 'G:Internal*' ) === true, 'Matches source-prefixed exclude rule' );
slf_assert( slf_matches_exclude( 'Internal Notes', 'D', 'G:Internal*' ) === false, 'Respects source prefix on exclude rule' );

// 5. GitHub updater & standardized plugin row meta.
set_site_transient(
	SLF_Updater::TRANSIENT_KEY,
	array(
		'tag_name'     => 'v9.9.9',
		'version'      => '9.9.9',
		'name'         => 'v9.9.9',
		'body'         => 'Test release notes',
		'download_url' => 'https://github.com/remarkablepc/Starlight-Files/releases/download/v9.9.9/starlight-files.zip',
		'published_at' => '2026-12-20',
		'html_url'     => 'https://github.com/remarkablepc/Starlight-Files/releases/tag/v9.9.9',
	)
);
$updater = SLF_Updater::instance();
$avail   = $updater->is_update_available();
slf_assert( is_array( $avail ) && '9.9.9' === $avail['version'], 'SLF_Updater detects newer GitHub release' );
$tr = $updater->filter_update_plugins( new stdClass() );
slf_assert( isset( $tr->response[ plugin_basename( SLF_PLUGIN_FILE ) ] ), 'SLF_Updater injects update transient response' );
$api = $updater->filter_plugins_api( false, 'plugin_information', (object) array( 'slug' => 'starlight-files' ) );
slf_assert( is_object( $api ) && '9.9.9' === $api->version, 'SLF_Updater serves plugins_api details' );

$row_meta = slf_add_plugin_row_meta( array(), plugin_basename( SLF_PLUGIN_FILE ) );
$joined   = implode( ' ', $row_meta );
slf_assert( false !== strpos( $joined, 'Sponsor on GitHub' ) && false !== strpos( $joined, 'utm_source=starlight-files' ), 'Row meta includes Sponsor on GitHub link' );
slf_assert( false !== strpos( $joined, 'Donate via PayPal / Venmo' ), 'Row meta includes PayPal/Venmo donate link' );
slf_assert( false === strpos( $joined, 'v9.9.9 Available' ) && false === strpos( $joined, 'View Notes' ), 'Row meta omits redundant inline update pill' );
slf_assert( false === strpos( $joined, 'Check for updates' ), 'Row meta hides Check for updates when an update is available' );

set_site_transient( SLF_Updater::TRANSIENT_KEY, 'no_update' );
$row_meta_current = slf_add_plugin_row_meta( array(), plugin_basename( SLF_PLUGIN_FILE ) );
slf_assert( false !== strpos( implode( ' ', $row_meta_current ), 'Check for updates' ), 'Row meta shows Check for updates when up to date' );
delete_site_transient( SLF_Updater::TRANSIENT_KEY );

// 6. Settings quick-action link.
$action_links = slf_add_plugin_action_links( array( '<a href="#">Deactivate</a>' ) );
slf_assert( false !== strpos( $action_links[0] ?? '', 'admin.php?page=starlight-files-settings' ) && false !== strpos( $action_links[0] ?? '', 'Settings' ), 'Action links prepend Settings link' );

// 7. Category & project detection from filename.
$cats  = array( 'Agendas & Minutes', 'Regulatory Filings', 'Maps & Studies', 'Ordinances & Court' );
$projs = array( 'Project River', 'Project MidSpan' );
$det1  = slf_detect_from_filename( '2026-06-01_project-river_board-minutes.pdf', $cats, $projs );
slf_assert( 'Agendas & Minutes' === $det1['category'] && 'Project River' === $det1['project'], 'Detects category & project from hyphenated filename' );
$det2 = slf_detect_from_filename( '2026-06-02_permit_filing.pdf', $cats, $projs );
slf_assert( 'Regulatory Filings' === $det2['category'] && 'Untagged' === $det2['project'], 'Detects regulatory fallback category and Untagged project' );
$det3 = slf_detect_from_filename( '2026-06-03_misc_notes.pdf', $cats, $projs );
slf_assert( 'Uncategorized' === $det3['category'] && 'Untagged' === $det3['project'], 'Defaults unmatched filename to Uncategorized/Untagged' );

// 8. Google Drive public folder HTML parser & error fallback.
$GLOBALS['slf_test_transients'] = array();
$GLOBALS['slf_test_http_get']   = function ( $url ) {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => '<div class="flip-entry"><a href="https://drive.google.com/file/d/abc123XYZ789/view?usp=sharing"><div class="flip-entry-title">2026-04-01_council-agenda.pdf</div></a></div>'
			. '<div class="flip-entry"><a href="https://drive.google.com/file/d/def456UVW012/view?usp=sharing"><div class="flip-entry-title">20260402_budget_report.xlsx</div></a></div>',
	);
};
$gd_items = slf_fetch_gdrive_public( array( 'url' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOpQrSt', 'slug' => 'public-docs', 'category' => 'Minutes', 'project' => '' ) );
slf_assert( count( $gd_items ) === 2, 'Google Drive parser extracts 2 entries' );
slf_assert( 'gdrive' === $gd_items[0]['source'] && '2026-04-01' === $gd_items[0]['date'] && 'Council Agenda' === $gd_items[0]['title'] && 'PDF' === $gd_items[0]['file_ext'], 'Google Drive parser maps date, title, and extension' );
slf_assert( 'XLSX' === $gd_items[1]['file_ext'] && '2026-04-02' === $gd_items[1]['date'], 'Google Drive parser handles compact YYYYMMDD filename' );

$GLOBALS['slf_test_transients'] = array();
$GLOBALS['slf_test_http_get']   = function () {
	return new WP_Error( 'http_failed', 'Timeout' );
};
slf_assert( slf_fetch_gdrive_public( array( 'url' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOpQrSt' ) ) === array(), 'Google Drive parser returns empty array on WP_Error' );
slf_assert( slf_fetch_gdrive_public( array( 'url' => 'https://example.com/not-a-drive-link' ) ) === array(), 'Google Drive parser rejects non-folder URL' );

// 8b. Google Drive recursive subfolder crawling, category inference & cycle guard.
$GLOBALS['slf_test_transients'] = array();
$GLOBALS['slf_test_options'][ SLF_SETTINGS_KEY ] = array( 'folder_infer_cat' => 1 );
$gd_sub_calls = array();
$GLOBALS['slf_test_http_get'] = function ( $url ) use ( &$gd_sub_calls ) {
	$gd_sub_calls[] = $url;
	if ( false !== strpos( $url, 'rootFolder12345' ) ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '<div class="flip-entry"><a href="https://drive.google.com/drive/folders/subBradley12345?usp=sharing"><div class="flip-entry-title">Bradley County</div></a></div>'
				. '<div class="flip-entry"><a href="https://drive.google.com/drive/folders/subRiver1234567?usp=sharing"><div class="flip-entry-title">Project River</div></a></div>',
		);
	}
	if ( false !== strpos( $url, 'subBradley12345' ) ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '<div class="flip-entry"><a href="https://drive.google.com/file/d/bradFile111/view?usp=drive_web"><div class="flip-entry-title">County Directory.pdf</div></a></div>'
				. '<div class="flip-entry"><a href="https://drive.google.com/drive/folders/rootFolder12345?usp=sharing"><div class="flip-entry-title">Back To Root</div></a></div>',
		);
	}
	if ( false !== strpos( $url, 'subRiver1234567' ) ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '<div class="flip-entry"><a href="https://drive.google.com/file/d/riverFile222/view?usp=drive_web"><div class="flip-entry-title">Project River Timeline.pdf</div></a></div>'
				. '<div class="flip-entry"><a href="https://drive.google.com/file/d/bradFile111/view?usp=drive_web"><div class="flip-entry-title">County Directory.pdf</div></a></div>',
		);
	}
	return array( 'response' => array( 'code' => 404 ), 'body' => '' );
};
$gd_rec_items = slf_fetch_gdrive_public( array( 'url' => 'https://drive.google.com/drive/folders/rootFolder12345', 'slug' => 'hiwassee', 'category' => 'Default Cat', 'project' => '' ) );
slf_assert( count( $gd_rec_items ) === 2 && count( $gd_sub_calls ) === 3, 'Google Drive recurses into subfolders, dedupes files, and guards against cycles' );
slf_assert( 'Bradley County' === ( $gd_rec_items[0]['category'] ?? '' ) && 'Project River' === ( $gd_rec_items[1]['category'] ?? '' ), 'Google Drive infers category from subfolder name when folder_infer_cat is enabled' );

$GLOBALS['slf_test_transients'] = array();
$GLOBALS['slf_test_options'][ SLF_SETTINGS_KEY ] = array( 'folder_infer_cat' => 0 );
$gd_flat_items = slf_fetch_gdrive_public( array( 'url' => 'https://drive.google.com/drive/folders/rootFolder12345', 'slug' => 'hiwassee', 'category' => 'Default Cat', 'project' => '' ) );
slf_assert( count( $gd_flat_items ) === 2 && 'Default Cat' === ( $gd_flat_items[0]['category'] ?? '' ) && 'Default Cat' === ( $gd_flat_items[1]['category'] ?? '' ), 'Google Drive falls back to feed default category when folder_infer_cat is disabled' );
$GLOBALS['slf_test_options'][ SLF_SETTINGS_KEY ] = array();
$GLOBALS['slf_test_transients'] = array();

// 9. Dropbox API listing parser, folder filtering, pagination & error fallback.
$GLOBALS['slf_test_transients'] = array();
$dbx_calls = 0;
$GLOBALS['slf_test_http_post']  = function ( $url ) use ( &$dbx_calls ) {
	$dbx_calls++;
	if ( false !== strpos( $url, 'list_folder/continue' ) ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode(
				array(
					'entries'  => array(
						array( '.tag' => 'file', 'id' => 'id:2', 'name' => '2026-05-10_annual-audit.pdf', 'server_modified' => '2026-05-10T10:00:00Z' ),
					),
					'has_more' => false,
				)
			),
		);
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode(
			array(
				'entries'  => array(
					array( '.tag' => 'folder', 'id' => 'id:dir', 'name' => 'Subfolder' ),
					array( '.tag' => 'file', 'id' => 'id:1', 'name' => '2026-05-01_q1-summary.docx', 'server_modified' => '2026-05-01T12:00:00Z' ),
				),
				'has_more' => true,
				'cursor'   => 'cursor_page_2',
			)
		),
	);
};
$dbx_items = slf_fetch_dropbox_folder( array( 'url' => 'https://www.dropbox.com/sh/abcdef12345/xyz?dl=0', 'slug' => 'dbx-docs', 'category' => 'Reports', 'project' => '' ), 'fake_token' );
slf_assert( count( $dbx_items ) === 2 && $dbx_calls === 2, 'Dropbox parser skips folders and follows pagination cursor' );
slf_assert( 'dropbox' === $dbx_items[0]['source'] && 'DOCX' === $dbx_items[0]['file_ext'] && 'Annual Audit' === $dbx_items[1]['title'], 'Dropbox parser maps paginated entries accurately' );

$GLOBALS['slf_test_transients'] = array();
$GLOBALS['slf_test_http_post']  = function () {
	return array( 'response' => array( 'code' => 401 ), 'body' => '{"error":"expired"}' );
};
$GLOBALS['slf_test_http_get']   = function () {
	return array( 'response' => array( 'code' => 404 ), 'body' => '' );
};
slf_assert( slf_fetch_dropbox_folder( array( 'url' => 'https://www.dropbox.com/sh/abcdef12345/xyz?dl=0' ), 'bad_token' ) === array(), 'Dropbox parser falls back cleanly on API error' );
slf_assert( slf_fetch_dropbox_folder( array( 'url' => 'https://example.com/not-dropbox' ), 'tok' ) === array(), 'Dropbox parser ignores non-Dropbox URLs' );

// 10. OneDrive Graph JSON parser & error fallback.
$GLOBALS['slf_test_transients'] = array();
$GLOBALS['slf_test_http_get']   = function () {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode(
			array(
				'value' => array(
					array( 'id' => 'folder1', 'name' => 'Archive', 'folder' => array() ),
					array(
						'id'                           => 'oditem1',
						'name'                         => '2026-07-15_water-study.pdf',
						'file'                         => array( 'mimeType' => 'application/pdf' ),
						'lastModifiedDateTime'         => '2026-07-15T09:00:00Z',
						'@microsoft.graph.downloadUrl' => 'https://onedrive.example/dl/water-study.pdf',
					),
				),
			)
		),
	);
};
$od_items = slf_fetch_onedrive_folder( array( 'url' => 'https://1drv.ms/f/s!AbCdEfGhIj', 'slug' => 'od-docs', 'category' => 'Studies', 'project' => '' ), 'od_token' );
slf_assert( count( $od_items ) === 1 && 'onedrive' === $od_items[0]['source'] && 'Water Study' === $od_items[0]['title'], 'OneDrive parser extracts file items and skips folders' );
slf_assert( 'https://onedrive.example/dl/water-study.pdf' === $od_items[0]['file_url'], 'OneDrive parser prefers Graph downloadUrl' );
slf_assert( slf_fetch_onedrive_folder( array( 'url' => 'https://1drv.ms/f/s!AbCdEfGhIj' ), '' ) === array(), 'OneDrive parser returns empty array without token' );

$GLOBALS['slf_test_transients'] = array();
$GLOBALS['slf_test_http_get']   = function () {
	return array( 'response' => array( 'code' => 500 ), 'body' => 'err' );
};
slf_assert( slf_fetch_onedrive_folder( array( 'url' => 'https://1drv.ms/f/s!AbCdEfGhIj' ), 'od_token' ) === array(), 'OneDrive parser returns empty array on HTTP 500' );

// 11. Cloud feed dispatcher & empty URL guard.
slf_assert( slf_fetch_cloud_feed( array( 'url' => '' ) ) === array(), 'slf_fetch_cloud_feed returns empty array on blank URL' );

// 12. Shortcode rendering & HTML escaping.
$sc_cb = $GLOBALS['slf_test_shortcodes']['starlight_files'] ?? null;
slf_assert( is_callable( $sc_cb ), 'starlight_files shortcode is registered' );
$GLOBALS['slf_test_options'][ SLF_OPTION_KEY ] = array();
$GLOBALS['slf_test_options'][ SLF_SETTINGS_KEY ] = array( 'feeds' => array(), 'theme' => 'table' );
$empty_html = $sc_cb( array() );
slf_assert( false !== strpos( $empty_html, 'No documents published yet.' ), 'Shortcode renders empty state message cleanly' );

$GLOBALS['slf_test_options'][ SLF_OPTION_KEY ] = array(
	array(
		'id'       => 'manual_1',
		'date'     => '2026-08-01',
		'title'    => 'Board <script>alert(1)</script> Notes',
		'category' => 'Agendas & Minutes',
		'project'  => 'Project River',
		'file_url' => 'https://example.com/notes.pdf',
		'file_ext' => 'PDF',
		'pinned'   => 1,
		'hidden'   => 0,
	),
	array(
		'id'       => 'manual_2',
		'date'     => '2026-08-02',
		'title'    => 'Unstarred Memo',
		'category' => 'Reports',
		'project'  => 'Untagged',
		'file_url' => 'https://example.com/memo.pdf',
		'file_ext' => 'PDF',
		'pinned'   => 0,
		'hidden'   => 0,
	),
);
$table_html = $sc_cb( array( 'theme' => 'table' ) );
slf_assert( false === strpos( $table_html, '<script>alert(1)</script>' ) && false !== strpos( $table_html, '&lt;script&gt;alert(1)&lt;/script&gt;' ), 'Shortcode escapes HTML/script tags in document titles' );
slf_assert( false !== strpos( $table_html, '&#9733;' ), 'Shortcode displays star indicator for pinned documents' );
$starred_html = $sc_cb( array( 'theme' => 'cards', 'starred' => 'true' ) );
slf_assert( false !== strpos( $starred_html, 'slf-cards' ) && false === strpos( $starred_html, 'Unstarred Memo' ), 'Shortcode cards theme honors starred=true filter' );

// 13. slf_scan_local_folder() & slf_get_files() merge, exclude rules, and pinned-first sorting.
$tmp_uploads = sys_get_temp_dir() . '/slf-local-scan-' . getmypid();
$sync_dir    = $tmp_uploads . '/starlight-files';
$rm_tree     = function ( $dir ) use ( &$rm_tree ) {
	if ( ! is_dir( $dir ) ) { return; }
	foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $item ) {
		$p = $dir . '/' . $item;
		is_dir( $p ) ? $rm_tree( $p ) : @unlink( $p );
	}
	@rmdir( $dir );
};
try {
	@mkdir( $sync_dir . '/Minutes', 0777, true );
	@mkdir( $sync_dir . '/cloud-cache', 0777, true );
	file_put_contents( $sync_dir . '/Minutes/2026-09-10_council-minutes.pdf', 'pdf' );
	file_put_contents( $sync_dir . '/2026-09-05_draft-budget.docx', 'docx' );
	file_put_contents( $sync_dir . '/evil.php', '<?php' );
	file_put_contents( $sync_dir . '/.htaccess', 'deny' );
	file_put_contents( $sync_dir . '/cloud-cache/cached.pdf', 'skip' );

	$GLOBALS['slf_test_upload_basedir']              = $tmp_uploads;
	$GLOBALS['slf_test_options'][ SLF_SETTINGS_KEY ] = array( 'feeds' => array(), 'folder_infer_cat' => 1, 'exclude_rules' => 'Draft*' );
	$GLOBALS['slf_test_options'][ SLF_OPTION_KEY ]   = array(
		array( 'id' => 'manual_old', 'date' => '2026-01-01', 'title' => 'Pinned Old Notice', 'category' => 'General', 'project' => 'Untagged', 'file_url' => 'https://example.com/old.pdf', 'file_ext' => 'PDF', 'pinned' => 1, 'hidden' => 0 ),
	);

	$scanned = slf_scan_local_folder();
	slf_assert( count( $scanned ) === 2, 'slf_scan_local_folder indexes only allowed non-hidden files outside cloud-cache' );
	$titles = array_column( $scanned, 'title' );
	slf_assert( in_array( 'Council Minutes', $titles, true ) && in_array( 'Draft Budget', $titles, true ), 'slf_scan_local_folder parses local filenames cleanly' );

	$visible_merged = slf_get_files( false );
	slf_assert( count( $visible_merged ) === 2, 'slf_get_files applies exclude_rules to hide Draft* by default' );
	slf_assert( 'manual_old' === $visible_merged[0]['id'], 'slf_get_files sorts pinned items ahead of newer unpinned items' );

	$all_merged = slf_get_files( true );
	slf_assert( count( $all_merged ) === 3, 'slf_get_files(true) includes excluded/hidden entries' );
} finally {
	$rm_tree( $tmp_uploads );
	$GLOBALS['slf_test_upload_basedir'] = sys_get_temp_dir() . '/slf-test-uploads-nonexistent';
}

// 14. 3-Mode Cloud Sync (direct / incremental / mirror), per-feed override, overwrite, safe pruning & reset cache.
$tmp_mirror = sys_get_temp_dir() . '/slf-mirror-test-' . getmypid();
$cache_dir  = $tmp_mirror . '/starlight-files/cloud-cache';
try {
	$GLOBALS['slf_test_upload_basedir'] = $tmp_mirror;
	$GLOBALS['slf_test_options']        = array();
	$GLOBALS['slf_test_transients']     = array();

	// 14a. Mode resolution (global default + per-feed override).
	$cfg = array( 'sync_mode' => 'incremental', 'feeds' => array() );
	slf_assert( 'incremental' === slf_resolve_feed_sync_mode( array( 'slug' => 'a' ), $cfg ), 'slf_resolve_feed_sync_mode inherits global default' );
	slf_assert( 'mirror' === slf_resolve_feed_sync_mode( array( 'slug' => 'a', 'sync_mode' => 'mirror' ), $cfg ), 'slf_resolve_feed_sync_mode honors per-feed override' );
	slf_assert( 'direct' === slf_resolve_feed_sync_mode( array( 'slug' => 'a', 'sync_mode' => 'direct' ), $cfg ), 'slf_resolve_feed_sync_mode honors direct override' );
	slf_assert( 'incremental' === slf_resolve_feed_sync_mode( array( 'slug' => 'a', 'sync_mode' => 'bogus' ), $cfg ), 'slf_resolve_feed_sync_mode rejects invalid override value' );

	// 14b. Overwrite on file update via SHA-1 fingerprint.
	$GLOBALS['slf_test_http_get'] = function () {
		return array( 'response' => array( 'code' => 200 ), 'body' => 'PDF-VERSION-1' );
	};
	$url_v1 = slf_mirror_remote_file( 'gd_upd', 'https://drive.google.com/file/d/upd123/view', 'agenda.pdf', array( 'feed_slug' => 'client-gd' ) );
	$meta1  = get_option( SLF_META_KEY, array() );
	$path1  = $cache_dir . '/' . $meta1['gd_upd']['mirror_file'];
	slf_assert( is_string( $url_v1 ) && 'PDF-VERSION-1' === file_get_contents( $path1 ), 'slf_mirror_remote_file writes initial v1 copy' );

	$GLOBALS['slf_test_http_get'] = function () {
		return array( 'response' => array( 'code' => 200 ), 'body' => 'PDF-VERSION-2-UPDATED' );
	};
	slf_mirror_remote_file( 'gd_upd', 'https://drive.google.com/file/d/upd123/view', 'agenda.pdf', array( 'feed_slug' => 'client-gd' ) );
	$meta2 = get_option( SLF_META_KEY, array() );
	slf_assert( 'PDF-VERSION-2-UPDATED' === file_get_contents( $path1 ) && $meta2['gd_upd']['mirror_hash'] !== $meta1['gd_upd']['mirror_hash'], 'slf_mirror_remote_file overwrites local file when SHA-1 changes' );

	// 14c. Incremental mode keeps deleted upstream files locally & in slf_get_files().
	$GLOBALS['slf_test_options'] = array(
		SLF_SETTINGS_KEY => array(
			'sync_mode' => 'incremental',
			'feeds'     => array(
				array( 'slug' => 'client-gd', 'name' => 'GD', 'badge' => 'G', 'url' => 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOpQrSt', 'category' => 'Docs', 'project' => '', 'sync_mode' => 'incremental' ),
			),
		),
		SLF_OPTION_KEY   => array(),
		SLF_META_KEY     => array(),
	);
	$GLOBALS['slf_test_transients'] = array();
	$GLOBALS['slf_test_http_get']   = function ( $url ) {
		if ( false !== strpos( $url, 'embeddedfolderview' ) ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '<a href="https://drive.google.com/file/d/keepFile111/view"><div class="flip-entry-title">2026-10-01_keep-me.pdf</div></a>',
			);
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => 'KEEP-BYTES' );
	};
	$synced_inc = slf_run_mirror_sync();
	slf_assert( 1 === $synced_inc, 'Incremental sync mirrors upstream file' );
	$inc_id   = 'gd_' . md5( 'keepFile111' );
	$inc_meta = get_option( SLF_META_KEY, array() );
	$inc_path = $cache_dir . '/' . $inc_meta[ $inc_id ]['mirror_file'];
	slf_assert( file_exists( $inc_path ), 'Incremental sync creates local cached file' );

	// Mark item starred to verify reset preserves user metadata later.
	$inc_meta[ $inc_id ]['pinned']   = 1;
	$inc_meta[ $inc_id ]['category'] = 'Board Picks';
	update_option( SLF_META_KEY, $inc_meta );

	// Next fetch returns empty list -> Incremental keeps local file AND keeps it in slf_get_files().
	$GLOBALS['slf_test_transients'] = array();
	$GLOBALS['slf_test_http_get']   = function () {
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html><body>empty</body></html>' );
	};
	slf_run_mirror_sync();
	$inc_files = slf_get_files( false );
	slf_assert( file_exists( $inc_path ) && count( $inc_files ) === 1 && $inc_id === $inc_files[0]['id'], 'Incremental mode keeps deleted cloud files locally and in full library' );

	// 14d. True Mirror mode: outage guard prevents pruning; healthy empty fetch prunes orphan.
	$s_mir = get_option( SLF_SETTINGS_KEY, array() );
	$s_mir['feeds'][0]['sync_mode'] = 'mirror';
	update_option( SLF_SETTINGS_KEY, $s_mir );

	// Outage (WP_Error) -> MUST NOT prune.
	$GLOBALS['slf_test_transients'] = array();
	$GLOBALS['slf_test_http_get']   = function () {
		return new WP_Error( 'http_500', 'Google Drive unavailable' );
	};
	slf_run_mirror_sync();
	slf_assert( file_exists( $inc_path ), 'True Mirror refuses to prune local cache during feed outage' );

	// Healthy empty response -> prunes orphan file & mirror metadata.
	$GLOBALS['slf_test_transients'] = array();
	$GLOBALS['slf_test_http_get']   = function () {
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html><body>empty</body></html>' );
	};
	slf_run_mirror_sync();
	$after_prune = get_option( SLF_META_KEY, array() );
	slf_assert( ! file_exists( $inc_path ) && empty( $after_prune[ $inc_id ]['mirror_url'] ), 'True Mirror prunes deleted cloud file after healthy fetch' );
	slf_assert( 1 === ( $after_prune[ $inc_id ]['pinned'] ?? 0 ) && 'Board Picks' === ( $after_prune[ $inc_id ]['category'] ?? '' ), 'True Mirror prune preserves pinned & category metadata' );

	// 14e. Reset Mirror Cache & Re-Sync wipes cache, preserves user metadata, and pulls fresh sync.
	$GLOBALS['slf_test_transients'] = array();
	$GLOBALS['slf_test_http_get']   = function ( $url ) {
		if ( false !== strpos( $url, 'embeddedfolderview' ) ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '<a href="https://drive.google.com/file/d/keepFile111/view"><div class="flip-entry-title">2026-10-01_keep-me.pdf</div></a>',
			);
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => 'FRESH-BYTES' );
	};
	slf_run_mirror_sync();
	file_put_contents( $cache_dir . '/stale-orphan.pdf', 'stale' );
	$reset_res = slf_reset_mirror_cache( true );
	$post_rst  = get_option( SLF_META_KEY, array() );
	slf_assert( $reset_res['removed_files'] >= 2 && 1 === $reset_res['resynced_files'], 'slf_reset_mirror_cache wipes stale cache and immediately re-syncs' );
	slf_assert( ! file_exists( $cache_dir . '/stale-orphan.pdf' ), 'slf_reset_mirror_cache removes orphaned files' );
	slf_assert( 1 === ( $post_rst[ $inc_id ]['pinned'] ?? 0 ) && 'Board Picks' === ( $post_rst[ $inc_id ]['category'] ?? '' ), 'slf_reset_mirror_cache preserves user stars and categories' );
} finally {
	$rm_tree( $tmp_mirror );
	$GLOBALS['slf_test_upload_basedir'] = sys_get_temp_dir() . '/slf-test-uploads-nonexistent';
}

// 15. Per-file local delete & Clear All Local Files (preserves cloud-cache).
$tmp_local = sys_get_temp_dir() . '/slf-test-local-' . uniqid();
$GLOBALS['slf_test_upload_basedir'] = $tmp_local;
try {
	$agendas_dir = $tmp_local . '/starlight-files/Agendas';
	$cc_dir      = $tmp_local . '/starlight-files/cloud-cache';
	mkdir( $agendas_dir, 0777, true );
	mkdir( $cc_dir, 0777, true );

	$f1 = $agendas_dir . '/test1.pdf';
	$f2 = $agendas_dir . '/test2.pdf';
	$ck = $cc_dir . '/keep.pdf';
	file_put_contents( $f1, 'PDF1' );
	file_put_contents( $f2, 'PDF2' );
	file_put_contents( $ck, 'CACHE-KEEP' );

	$id1 = 'sync_' . md5( 'Agendas/test1.pdf' );
	$id2 = 'sync_' . md5( 'Agendas/test2.pdf' );
	$manual_arr = array(
		array( 'id' => 'manual_1', 'source' => 'manual', 'title' => 'Manual One', 'file_url' => 'https://example.com/1.pdf' ),
		array( 'id' => 'manual_2', 'source' => 'manual', 'title' => 'Manual Two', 'file_url' => 'https://example.com/2.pdf' ),
	);
	$meta_arr = array(
		$id1 => array( 'category' => 'Agendas', 'pinned' => 1 ),
		$id2 => array( 'category' => 'Agendas' ),
	);
	update_option( SLF_OPTION_KEY, $manual_arr );
	update_option( SLF_META_KEY, $meta_arr );

	$del_manual = slf_delete_local_file_by_id( 'manual_1', $manual_arr, $meta_arr );
	slf_assert( true === $del_manual && 1 === count( $manual_arr ) && 'manual_2' === $manual_arr[0]['id'], 'slf_delete_local_file_by_id deletes manual entry' );

	$del_f1 = slf_delete_local_file_by_id( $id1, $manual_arr, $meta_arr );
	slf_assert( true === $del_f1 && ! file_exists( $f1 ) && ! isset( $meta_arr[ $id1 ] ), 'slf_delete_local_file_by_id deletes uploaded local file and its meta' );
	slf_assert( file_exists( $f2 ), 'slf_delete_local_file_by_id leaves other local files untouched' );

	$del_cloud = slf_delete_local_file_by_id( 'gd_xyz', $manual_arr, $meta_arr );
	slf_assert( false === $del_cloud, 'slf_delete_local_file_by_id returns false for non-archived cloud ID' );

	update_option( SLF_OPTION_KEY, $manual_arr );
	update_option( SLF_META_KEY, $meta_arr );
	$cleared = slf_clear_all_local_files();
	$post_manual = get_option( SLF_OPTION_KEY, array() );
	$post_meta   = get_option( SLF_META_KEY, array() );
	slf_assert( 2 === $cleared && empty( $post_manual ) && ! file_exists( $f2 ) && ! isset( $post_meta[ $id2 ] ), 'slf_clear_all_local_files removes all manual and local uploaded files and sync_ meta' );
	slf_assert( file_exists( $ck ), 'slf_clear_all_local_files preserves cloud-cache files' );
} finally {
	$rm_tree( $tmp_local );
	$GLOBALS['slf_test_upload_basedir'] = sys_get_temp_dir() . '/slf-test-uploads-nonexistent';
}

// 16. Incremental same-filename re-upload supersedes orphan and migrates metadata + download count.
$tmp_sup   = sys_get_temp_dir() . '/slf-supersede-test-' . getmypid();
$sup_cache = $tmp_sup . '/starlight-files/cloud-cache';
try {
	$GLOBALS['slf_test_upload_basedir'] = $tmp_sup;
	$GLOBALS['slf_test_options']        = array(
		SLF_SETTINGS_KEY => array(
			'sync_mode' => 'incremental',
			'feeds'     => array(
				array( 'slug' => 'hiwassee', 'name' => 'G', 'badge' => 'G', 'url' => 'https://drive.google.com/drive/folders/1SupFolder123456', 'category' => 'Docs', 'project' => '', 'sync_mode' => 'incremental' ),
			),
		),
		SLF_OPTION_KEY   => array(),
		SLF_META_KEY     => array(),
	);
	$GLOBALS['slf_test_transients'] = array();
	$GLOBALS['slf_test_http_get']   = function ( $url ) {
		if ( false !== strpos( $url, 'embeddedfolderview' ) ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '<a href="https://drive.google.com/file/d/oldDriveId111/view"><div class="flip-entry-title">County Directory.pdf</div></a>',
			);
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => 'OLD-PDF-BYTES' );
	};
	slf_run_mirror_sync();
	$old_id   = 'gd_' . md5( 'oldDriveId111' );
	$sup_meta = get_option( SLF_META_KEY, array() );
	$old_path = $sup_cache . '/' . $sup_meta[ $old_id ]['mirror_file'];
	$sup_meta[ $old_id ]['pinned']    = 1;
	$sup_meta[ $old_id ]['category']  = 'Directories';
	$sup_meta[ $old_id ]['downloads'] = 7;
	update_option( SLF_META_KEY, $sup_meta );

	// Delete old Drive ID and re-upload same filename with a new Drive ID.
	$GLOBALS['slf_test_transients'] = array();
	$GLOBALS['slf_test_http_get']   = function ( $url ) {
		if ( false !== strpos( $url, 'embeddedfolderview' ) ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '<a href="https://drive.google.com/file/d/newDriveId222/view"><div class="flip-entry-title">County Directory.pdf</div></a>',
			);
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => 'NEW-PDF-BYTES' );
	};
	slf_run_mirror_sync();
	$new_id     = 'gd_' . md5( 'newDriveId222' );
	$post_sup   = get_option( SLF_META_KEY, array() );
	$sup_files  = slf_get_files( false );
	$new_path   = $sup_cache . '/' . ( $post_sup[ $new_id ]['mirror_file'] ?? '' );
	slf_assert( count( $sup_files ) === 1 && $new_id === $sup_files[0]['id'], 'Incremental re-upload supersedes duplicate row with same filename' );
	slf_assert( ! file_exists( $old_path ) && file_exists( $new_path ) && 'NEW-PDF-BYTES' === file_get_contents( $new_path ), 'Incremental re-upload deletes stale cached file and serves new bytes' );
	slf_assert( 1 === ( $post_sup[ $new_id ]['pinned'] ?? 0 ) && 'Directories' === ( $post_sup[ $new_id ]['category'] ?? '' ) && 7 === ( $post_sup[ $new_id ]['downloads'] ?? 0 ), 'Incremental re-upload migrates star, category, and download count' );
} finally {
	$rm_tree( $tmp_sup );
	$GLOBALS['slf_test_upload_basedir'] = sys_get_temp_dir() . '/slf-test-uploads-nonexistent';
}

// 17. Download counter (?slf_dl=ID), bot filtering, per-file/global reset & frontend toggle.
$GLOBALS['slf_test_options'] = array(
	SLF_SETTINGS_KEY => array( 'feeds' => array(), 'theme' => 'table', 'show_downloads' => 0 ),
	SLF_OPTION_KEY   => array(
		array( 'id' => 'dl_doc_1', 'date' => '2026-12-01', 'title' => 'Water Report', 'category' => 'Reports', 'project' => 'Project River', 'file_url' => 'https://example.com/water.pdf', 'file_ext' => 'PDF', 'pinned' => 0, 'hidden' => 0 ),
		array( 'id' => 'dl_doc_2', 'date' => '2026-12-02', 'title' => 'City Map', 'category' => 'Maps', 'project' => 'Untagged', 'file_url' => 'https://example.com/map.pdf', 'file_ext' => 'PDF', 'pinned' => 0, 'hidden' => 0 ),
	),
	SLF_META_KEY     => array(
		'dl_doc_1' => array( 'pinned' => 1, 'category' => 'Featured Reports' ),
	),
);
$GLOBALS['slf_test_transients'] = array();
$dl_url = slf_get_download_url( array( 'id' => 'dl_doc_1', 'file_url' => 'https://example.com/water.pdf' ) );
slf_assert( false !== strpos( $dl_url, 'slf_dl=dl_doc_1' ), 'slf_get_download_url builds ?slf_dl= tracking URL' );

$t1 = slf_resolve_download_redirect( 'dl_doc_1', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0' );
$t2 = slf_resolve_download_redirect( 'dl_doc_1', 'Mozilla/5.0 (Macintosh; Intel Mac OS X) Safari/605.1' );
$tb = slf_resolve_download_redirect( 'dl_doc_1', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' );
$tu = slf_resolve_download_redirect( 'does_not_exist', 'Mozilla/5.0' );
slf_assert( 'https://example.com/water.pdf' === $t1 && 'https://example.com/water.pdf' === $t2 && 'https://example.com/water.pdf' === $tb, 'slf_resolve_download_redirect returns target URL for browser and bot UAs' );
slf_assert( 2 === slf_get_download_count( 'dl_doc_1' ), 'slf_resolve_download_redirect increments browser hits and skips bots' );
slf_assert( false === $tu, 'slf_resolve_download_redirect returns false for unknown file ID' );

$sc_off = $sc_cb( array( 'theme' => 'table' ) );
slf_assert( false !== strpos( $sc_off, 'slf_dl=dl_doc_1' ) && false === strpos( $sc_off, 'slf-dl-count' ), 'Shortcode uses ?slf_dl= href and hides counts when show_downloads is off' );

$GLOBALS['slf_test_options'][ SLF_SETTINGS_KEY ]['show_downloads'] = 1;
$sc_on = $sc_cb( array( 'theme' => 'table' ) );
slf_assert( false !== strpos( $sc_on, 'slf-dl-count' ) && false !== strpos( $sc_on, '&#8595; 2' ), 'Shortcode displays download count when show_downloads is enabled' );

slf_resolve_download_redirect( 'dl_doc_2', 'Mozilla/5.0' );
slf_reset_download_count( 'dl_doc_1' );
slf_assert( 0 === slf_get_download_count( 'dl_doc_1' ) && 1 === slf_get_download_count( 'dl_doc_2' ), 'slf_reset_download_count resets only the target file' );

slf_increment_download_count( 'dl_doc_1' );
$reset_count = slf_reset_all_download_counts();
$after_reset = get_option( SLF_META_KEY, array() );
slf_assert( 2 === $reset_count && 0 === slf_get_download_count( 'dl_doc_1' ) && 0 === slf_get_download_count( 'dl_doc_2' ), 'slf_reset_all_download_counts zeroes all file counters' );
slf_assert( 1 === ( $after_reset['dl_doc_1']['pinned'] ?? 0 ) && 'Featured Reports' === ( $after_reset['dl_doc_1']['category'] ?? '' ), 'slf_reset_all_download_counts preserves star and category metadata' );

if ( $failed > 0 ) {
	fwrite( STDERR, "Tests failed: {$failed} failed, {$passed} passed.\n" );
	exit( 1 );
}

echo "[PASS] Starlight Files unit tests passed ({$passed} assertions)\n";
exit( 0 );
