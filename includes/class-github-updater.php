<?php
/**
 * Updates from GitHub releases, for installs outside WordPress.org.
 *
 * This file is left out of the WordPress.org build (see .distignore and the
 * plugin-zip:wporg script): a plugin hosted there must update from the
 * directory only.
 *
 * @package CarmoWooFees
 */

declare(strict_types=1);

namespace CarmoWooFees;

defined( 'ABSPATH' ) || exit;

/**
 * Offers the latest GitHub release as a normal plugin update.
 *
 * Each release must have the plugin zip attached as an asset named
 * "<slug>.zip" (the release workflow does this). For a private repository,
 * define CARMO_WOO_FEES_GITHUB_TOKEN in wp-config.php with a fine-grained
 * token that can read the repository's contents.
 */
final class GitHub_Updater {

	private const CACHE_KEY   = 'carmo_woo_fees_github_release';
	private const CACHE_TTL   = 6 * HOUR_IN_SECONDS;
	private const ERROR_TTL   = HOUR_IN_SECONDS;
	private const API_BASE    = 'https://api.github.com/repos/';
	private const TOKEN_CONST = 'CARMO_WOO_FEES_GITHUB_TOKEN';

	private string $basename;
	private string $slug;

	/**
	 * Sets up the updater.
	 *
	 * @param string $plugin_file Absolute path to the main plugin file.
	 * @param string $repository  GitHub repository as "owner/name".
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $repository
	) {
		$this->basename = plugin_basename( $plugin_file );
		$this->slug     = dirname( $this->basename );
	}

	/**
	 * Hooks the updater into WordPress.
	 */
	public function register(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'download_package' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache' ), 10, 0 );
	}

	/**
	 * Adds the GitHub release to the plugin update data.
	 *
	 * @param mixed $transient Value of the update_plugins site transient.
	 * @return mixed
	 */
	public function inject_update( mixed $transient ): mixed {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		// Never let a WordPress.org plugin with the same slug replace this one.
		unset( $transient->response[ $this->basename ], $transient->no_update[ $this->basename ] );

		// A symlinked or git checkout is a development copy: updating it would
		// delete the working folder, so updates are never offered there.
		if ( $this->is_development_copy() ) {
			return $transient;
		}

		$release = $this->get_release();

		if ( null === $release ) {
			return $transient;
		}

		$item = (object) array(
			'id'          => 'github.com/' . $this->repository,
			'slug'        => $this->slug,
			'plugin'      => $this->basename,
			'new_version' => $release['version'],
			'url'         => $release['html_url'],
			'package'     => $release['package'],
			'icons'       => array(),
			'banners'     => array(),
		);

		if ( version_compare( $release['version'], $this->current_version(), '>' ) ) {
			$transient->response[ $this->basename ] = $item;
		} else {
			$transient->no_update[ $this->basename ] = $item;
		}

		return $transient;
	}

	/**
	 * Fills the "View details" modal on the Plugins screen.
	 *
	 * @param mixed  $result Default result.
	 * @param string $action plugins_api action.
	 * @param object $args   Request arguments.
	 * @return mixed
	 */
	public function plugin_info( mixed $result, string $action, object $args ): mixed {
		if ( 'plugin_information' !== $action || ( $args->slug ?? '' ) !== $this->slug ) {
			return $result;
		}

		$release = $this->get_release();

		if ( null === $release ) {
			return $result;
		}

		$headers = get_file_data(
			$this->plugin_file,
			array(
				'Name'        => 'Plugin Name',
				'Description' => 'Description',
				'Author'      => 'Author',
				'RequiresWP'  => 'Requires at least',
				'RequiresPHP' => 'Requires PHP',
			)
		);

		return (object) array(
			'name'          => $headers['Name'],
			'slug'          => $this->slug,
			'version'       => $release['version'],
			'author'        => esc_html( $headers['Author'] ),
			'homepage'      => $release['html_url'],
			'requires'      => $headers['RequiresWP'],
			'requires_php'  => $headers['RequiresPHP'],
			'last_updated'  => $release['published_at'],
			'download_link' => $release['package'],
			'sections'      => array(
				'description' => esc_html( $headers['Description'] ),
				'changelog'   => nl2br( esc_html( $release['notes'] ) ),
			),
		);
	}

	/**
	 * Downloads a release asset.
	 *
	 * GitHub's asset API answers with a redirect to a signed URL. The token
	 * must go to GitHub only, so the redirect is followed here without it.
	 *
	 * @param mixed  $reply   Short-circuit value; false to let WordPress download.
	 * @param string $package Package URL.
	 * @return mixed Path to the downloaded file, WP_Error, or $reply untouched.
	 */
	public function download_package( mixed $reply, string $package ): mixed {
		$prefix = self::API_BASE . $this->repository . '/releases/assets/';

		if ( false !== $reply || ! str_starts_with( $package, $prefix ) ) {
			return $reply;
		}

		$response = wp_remote_get(
			$package,
			array(
				'headers'     => $this->request_headers( 'application/octet-stream' ),
				'redirection' => 0,
				'timeout'     => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = (string) wp_remote_retrieve_header( $response, 'location' );

		if ( in_array( $code, array( 301, 302, 307 ), true ) && '' !== $location ) {
			return download_url( $location );
		}

		if ( 200 === $code ) {
			$file = wp_tempnam( $this->slug . '.zip' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file for the upgrader.
			file_put_contents( $file, wp_remote_retrieve_body( $response ) );
			return $file;
		}

		return new \WP_Error(
			'carmo_woo_fees_download_failed',
			/* translators: %d: HTTP status code. */
			sprintf( __( 'Could not download the update from GitHub (HTTP %d).', 'carmo-woo-fees' ), $code )
		);
	}

	/**
	 * Forgets the cached release, so the next check asks GitHub again.
	 */
	public function clear_cache(): void {
		delete_site_transient( self::CACHE_KEY );
	}

	/**
	 * Returns the latest release, cached.
	 *
	 * @return array{version: string, package: string, html_url: string, notes: string, published_at: string}|null
	 */
	private function get_release(): ?array {
		// "Check again" on Dashboard > Updates skips the cache.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag, same as core.
		if ( isset( $_GET['force-check'] ) ) {
			$this->clear_cache();
		}

		$cached = get_site_transient( self::CACHE_KEY );

		if ( is_array( $cached ) ) {
			return empty( $cached['error'] ) ? $cached : null;
		}

		$release = $this->fetch_release();

		set_site_transient(
			self::CACHE_KEY,
			$release ?? array( 'error' => true ),
			null === $release ? self::ERROR_TTL : self::CACHE_TTL
		);

		return $release;
	}

	/**
	 * Asks the GitHub API for the latest release.
	 *
	 * @return array{version: string, package: string, html_url: string, notes: string, published_at: string}|null
	 */
	private function fetch_release(): ?array {
		$response = wp_remote_get(
			self::API_BASE . $this->repository . '/releases/latest',
			array(
				'headers' => $this->request_headers( 'application/vnd.github+json' ),
				'timeout' => 10,
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) || empty( $data['tag_name'] ) || ! empty( $data['draft'] ) ) {
			return null;
		}

		$asset_name = $this->slug . '.zip';
		$package    = '';

		foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
			if ( ( $asset['name'] ?? '' ) === $asset_name ) {
				$package = (string) $asset['url'];
				break;
			}
		}

		if ( '' === $package ) {
			return null;
		}

		return array(
			'version'      => ltrim( (string) $data['tag_name'], 'vV' ),
			'package'      => $package,
			'html_url'     => (string) ( $data['html_url'] ?? '' ),
			'notes'        => (string) ( $data['body'] ?? '' ),
			'published_at' => (string) ( $data['published_at'] ?? '' ),
		);
	}

	/**
	 * Headers for GitHub API requests.
	 *
	 * @param string $accept Accept header value.
	 * @return array<string, string>
	 */
	private function request_headers( string $accept ): array {
		$headers = array(
			'Accept'               => $accept,
			'User-Agent'           => $this->slug,
			'X-GitHub-Api-Version' => '2022-11-28',
		);

		$token = defined( self::TOKEN_CONST ) ? (string) constant( self::TOKEN_CONST ) : '';

		/**
		 * Filters the GitHub token used to read releases of a private repository.
		 *
		 * @param string $token Token, or an empty string for a public repository.
		 */
		$token = (string) apply_filters( 'carmo_woo_fees_github_token', $token );

		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		return $headers;
	}

	/**
	 * Returns the installed version from the plugin header.
	 */
	private function current_version(): string {
		return (string) get_file_data( $this->plugin_file, array( 'Version' => 'Version' ) )['Version'];
	}

	/**
	 * Whether this install is a development copy (symlink or git checkout).
	 */
	private function is_development_copy(): bool {
		$dir = WP_PLUGIN_DIR . '/' . $this->slug;

		return is_link( $dir ) || is_dir( $dir . '/.git' );
	}
}
