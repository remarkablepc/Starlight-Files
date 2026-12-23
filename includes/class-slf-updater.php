<?php
/**
 * Starlight Files GitHub Updater
 *
 * Checks GitHub releases for updates and integrates with native WordPress plugin updates
 * and the Plugin Information modal.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'SLF_Updater', false ) ) {
class SLF_Updater {

	const GITHUB_REPO   = 'remarkablepc/Starlight-Files';
	const TRANSIENT_KEY = 'slf_github_latest_release';
	const CACHE_TTL     = 43200; // 12 hours

	/**
	 * Singleton instance.
	 *
	 * @var SLF_Updater|null
	 */
	protected static $instance = null;

	/**
	 * Get or create singleton instance.
	 *
	 * @return SLF_Updater
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'site_transient_update_plugins', array( $this, 'filter_update_plugins' ) );
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'filter_upgrader_source_selection' ), 10, 4 );
		add_filter( 'upgrader_post_install', array( $this, 'filter_upgrader_post_install' ), 10, 3 );
		add_action( 'admin_post_slf_check_updates', array( $this, 'handle_manual_check' ) );
		add_action( 'admin_notices', array( $this, 'render_check_notice' ) );
	}

	/**
	 * Plugin basename helper.
	 *
	 * @return string
	 */
	protected function get_basename() {
		return plugin_basename( SLF_PLUGIN_FILE );
	}

	/**
	 * Build nonce-protected manual update check URL.
	 *
	 * @return string
	 */
	public function get_check_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=slf_check_updates' ), 'slf_check_updates' );
	}

	/**
	 * Handle manual "Check for updates" request from Plugins screen.
	 */
	public function handle_manual_check() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to check for plugin updates.', 'starlight-files' ) );
		}

		check_admin_referer( 'slf_check_updates' );

		delete_site_transient( self::TRANSIENT_KEY );
		$release = $this->get_latest_release( true );
		delete_site_transient( 'update_plugins' );

		if ( ! $release || empty( $release['version'] ) ) {
			$status = 'error';
		} elseif ( version_compare( $release['version'], SLF_VERSION, '>' ) ) {
			$status = 'available';
		} else {
			$status = 'current';
		}

		wp_safe_redirect( add_query_arg( 'slf_update_check', $status, admin_url( 'plugins.php' ) ) );
		exit;
	}

	/**
	 * Render admin notice on Plugins screen after a manual update check.
	 */
	public function render_check_notice() {
		global $pagenow;
		if ( 'plugins.php' !== $pagenow || ! current_user_can( 'update_plugins' ) || empty( $_GET['slf_update_check'] ) ) {
			return;
		}

		$status = sanitize_key( wp_unslash( $_GET['slf_update_check'] ) );
		if ( 'available' === $status ) {
			$release = $this->is_update_available();
			$ver     = ( $release && ! empty( $release['version'] ) ) ? $release['version'] : '';
			$msg     = $ver
				? sprintf( esc_html__( 'Starlight Files update v%s is available.', 'starlight-files' ), esc_html( $ver ) )
				: esc_html__( 'A Starlight Files update is available.', 'starlight-files' );
			echo '<div class="notice notice-info is-dismissible"><p>' . $msg . '</p></div>';
		} elseif ( 'current' === $status ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Starlight Files is up to date.', 'starlight-files' ) . '</p></div>';
		} elseif ( 'error' === $status ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Could not reach GitHub to check for Starlight Files updates. Please try again in a few minutes.', 'starlight-files' ) . '</p></div>';
		}
	}

	/**
	 * Fetch latest release from GitHub API with transient caching.
	 *
	 * @param bool $force_refresh Skip cache if true.
	 * @return array|false
	 */
	public function get_latest_release( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_site_transient( self::TRANSIENT_KEY );
			if ( false !== $cached ) {
				return ( 'no_update' === $cached || ! is_array( $cached ) || empty( $cached['version'] ) ) ? false : $cached;
			}
		}

		$url      = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest';
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github.v3+json',
					'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; Starlight-Files/' . SLF_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( self::TRANSIENT_KEY, 'no_update', 900 );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['tag_name'] ) ) {
			set_site_transient( self::TRANSIENT_KEY, 'no_update', 900 );
			return false;
		}

		$download_url = '';
		if ( ! empty( $body['assets'] ) && is_array( $body['assets'] ) ) {
			foreach ( $body['assets'] as $asset ) {
				if ( isset( $asset['name'] ) && 'starlight-files.zip' === $asset['name'] && ! empty( $asset['browser_download_url'] ) ) {
					$download_url = $asset['browser_download_url'];
					break;
				}
			}
		}

		if ( empty( $download_url ) && ! empty( $body['zipball_url'] ) ) {
			$download_url = $body['zipball_url'];
		}

		$clean_version = ltrim( $body['tag_name'], 'v' );

		$release_data = array(
			'tag_name'     => $body['tag_name'],
			'version'      => $clean_version,
			'name'         => $body['name'] ?? $body['tag_name'],
			'body'         => $body['body'] ?? '',
			'download_url' => $download_url,
			'published_at' => $body['published_at'] ?? '',
			'html_url'     => $body['html_url'] ?? 'https://github.com/' . self::GITHUB_REPO . '/releases',
		);

		set_site_transient( self::TRANSIENT_KEY, $release_data, self::CACHE_TTL );
		return $release_data;
	}

	/**
	 * Check if a newer release is available.
	 *
	 * @return array|false
	 */
	public function is_update_available() {
		$release = $this->get_latest_release();
		if ( ! $release || empty( $release['version'] ) ) {
			return false;
		}

		if ( version_compare( $release['version'], SLF_VERSION, '>' ) ) {
			return $release;
		}

		return false;
	}

	/**
	 * Inject update object into WordPress's plugin update transient.
	 *
	 * @param object $transient Update transient.
	 * @return object
	 */
	public function filter_update_plugins( $transient ) {
		if ( empty( $transient ) || ! is_object( $transient ) ) {
			return $transient;
		}

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		$basename = $this->get_basename();
		$update   = $this->is_update_available();

		if ( $update && ! empty( $update['download_url'] ) ) {
			$transient->response[ $basename ] = (object) array(
				'id'            => 'starlight-files/' . $basename,
				'slug'          => 'starlight-files',
				'plugin'        => $basename,
				'new_version'   => $update['version'],
				'url'           => $update['html_url'],
				'package'       => $update['download_url'],
				'icons'         => array(
					'1x' => 'https://wp.remarkablepc.com/assets/starlight-files/icon-256x256.png',
					'2x' => 'https://wp.remarkablepc.com/assets/starlight-files/icon-256x256.png',
				),
				'banners'       => array(
					'low'  => 'https://wp.remarkablepc.com/assets/starlight-files/banner-772x250.png',
					'high' => 'https://wp.remarkablepc.com/assets/starlight-files/banner-772x250.png',
				),
				'banners_rtl'   => array(),
				'tested'        => get_bloginfo( 'version' ),
				'requires_php'  => '7.4',
				'compatibility' => new \stdClass(),
			);
			unset( $transient->no_update[ $basename ] );
		} else {
			$transient->no_update[ $basename ] = (object) array(
				'id'          => 'starlight-files/' . $basename,
				'slug'        => 'starlight-files',
				'plugin'      => $basename,
				'new_version' => SLF_VERSION,
				'url'         => 'https://github.com/' . self::GITHUB_REPO,
				'package'     => '',
			);
			unset( $transient->response[ $basename ] );
		}

		return $transient;
	}

	/**
	 * Serve changelog and plugin details for the WordPress Plugin Information modal.
	 *
	 * @param false|object|array $result Result.
	 * @param string             $action Action.
	 * @param object             $args   Args.
	 * @return false|object
	 */
	public function filter_plugins_api( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || 'starlight-files' !== $args->slug ) {
			return $result;
		}

		$release = $this->get_latest_release();
		$version = ( $release && ! empty( $release['version'] ) ) ? $release['version'] : SLF_VERSION;
		$body    = ( $release && ! empty( $release['body'] ) ) ? $release['body'] : __( 'Release notes available on GitHub.', 'starlight-files' );

		return (object) array(
			'name'              => 'Starlight Files',
			'slug'              => 'starlight-files',
			'version'           => $version,
			'author'            => '<a href="https://remarkablepc.com/" target="_blank" rel="noopener noreferrer">RemarkablePC</a>',
			'author_profile'    => 'https://github.com/remarkablepc',
			'last_updated'      => $release['published_at'] ?? gmdate( 'Y-m-d' ),
			'homepage'          => 'https://github.com/' . self::GITHUB_REPO,
			'short_description' => 'Lightweight two-mode searchable public documents & records library with multi-feed cloud sync and 1-click starred pinning.',
			'sections'          => array(
				'description' => '<p>' . esc_html__( 'Lightweight two-mode searchable public documents & records library with Google Drive, Dropbox, OneDrive, and server folder sync, scheduled mirroring, and layout themes.', 'starlight-files' ) . '</p>',
				'changelog'   => '<div style="font-family:monospace;white-space:pre-wrap;">' . esc_html( $body ) . '</div>',
			),
			'download_link'     => $release['download_url'] ?? '',
		);
	}

	/**
	 * Ensure extracted source folder inside temp dir is named `starlight-files` before installation.
	 *
	 * @param string      $source        File source location.
	 * @param string      $remote_source Remote file source location.
	 * @param WP_Upgrader $upgrader      WP_Upgrader instance.
	 * @param array       $hook_extra    Extra arguments passed to hooked filters.
	 * @return string
	 */
	public function filter_upgrader_source_selection( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;

		if ( empty( $hook_extra['plugin'] ) || $this->get_basename() !== $hook_extra['plugin'] ) {
			return $source;
		}

		$corrected_source = trailingslashit( $remote_source ) . 'starlight-files/';
		if ( untrailingslashit( $source ) === untrailingslashit( $corrected_source ) ) {
			return $source;
		}

		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		if ( $wp_filesystem && $wp_filesystem->move( $source, $corrected_source, true ) ) {
			return $corrected_source;
		}

		return $source;
	}

	/**
	 * Ensure extracted plugin folder is consistently named `starlight-files`.
	 *
	 * @param bool  $true       Install response.
	 * @param array $hook_extra Extra hook args.
	 * @param array $result     Installation result.
	 * @return array
	 */
	public function filter_upgrader_post_install( $true, $hook_extra, $result ) {
		global $wp_filesystem;

		if ( empty( $hook_extra['plugin'] ) || $this->get_basename() !== $hook_extra['plugin'] ) {
			return $true;
		}

		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$proper_destination = untrailingslashit( WP_PLUGIN_DIR . '/starlight-files' );
		$current_dest       = isset( $result['destination'] ) ? untrailingslashit( $result['destination'] ) : '';
		if ( $wp_filesystem && '' !== $current_dest && $current_dest !== $proper_destination ) {
			$wp_filesystem->move( $current_dest, $proper_destination, true );
			$result['destination'] = trailingslashit( $proper_destination );
		}

		delete_site_transient( self::TRANSIENT_KEY );

		return $result;
	}
}
}
