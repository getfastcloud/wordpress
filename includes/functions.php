<?php
/**
 * Global functions helpers.
 *
 * @package FastCloudWP
 */

declare( strict_types=1 );

// phpcs:ignore Universal.Namespaces
namespace {

	if ( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	use FastCloud\WordPress\Attachment_State_Repository;
	use FastCloud\WordPress\Client;
	use FastCloud\WordPress\Logger;
	use FastCloud\WordPress\Offloader;
	use FastCloud\WordPress\Settings;
	use FastCloud\WordPress\Storage;

	/**
	 * Determines whether a new attachment is currently being uploaded.
	 */
	function fastcloudwp_is_uploading_new_attachment(): bool {
		global $pagenow, $wp;

		if ( 'async-upload.php' === $pagenow || 'media-new.php' === $pagenow ) {
			return true;
		}
		if ( 'index.php' === $pagenow && isset( $wp->query_vars['rest_route'] ) && '/wp/v2/media' === $wp->query_vars['rest_route'] ) {
			return true;
		}

		return false;
	}

	/**
	 * Deletes all local files associated with a given attachment.
	 *
	 * Removes the full-size image, all registered image size variants, the original
	 * unscaled image, and any editor backup sizes from disk. Records a timestamp in
	 * post meta once deletion is complete.
	 *
	 * @param int $attachment_id The ID of the attachment whose files should be deleted.
	 */
	function fastcloudwp_delete_files_for_attachment( int $attachment_id ): bool {
		$uploads     = wp_get_upload_dir();
		$base        = trailingslashit( $uploads['basedir'] );
		$remove_orig = fastcloudwp_settings()->remove_original();

		$meta   = wp_get_attachment_metadata( $attachment_id );
		$backup = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );

		$attached_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$current_dir   = $attached_file ? dirname( $attached_file ) : null;

		$files = array();

		$main_file = get_attached_file( $attachment_id );
		if ( $main_file ) {
			$files[] = $main_file;
		}

		if ( $current_dir && ! empty( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[] = $base . $current_dir . '/' . $size['file'];
				}
			}
		}

		if ( $remove_orig && $current_dir && ! empty( $meta['original_image'] ) ) {
			$files[] = $base . $current_dir . '/' . $meta['original_image'];
		}

		if ( $remove_orig && $current_dir && is_array( $backup ) ) {
			foreach ( $backup as $entry ) {
				if ( ! empty( $entry['file'] ) ) {
					$files[] = $base . $current_dir . '/' . $entry['file'];
				}
			}
		}

		$files = array_map( 'fastcloudwp_resolve_path', $files );
		$files = array_unique( array_filter( $files, 'file_exists' ) );

		$success = true;

		foreach ( $files as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! @unlink( $path ) ) {
				$success = false;
			}
		}

		if ( $success ) {
			if ( $remove_orig && is_array( $backup ) ) {
				delete_post_meta( $attachment_id, '_wp_attachment_backup_sizes' );
			}

			update_post_meta( $attachment_id, '_fastcloudwp_deleted', time() );

			if ( $remove_orig ) {
				update_post_meta( $attachment_id, '_fastcloudwp_original_deleted', time() );
			}

			/**
			 * Fires after local files for an offloaded attachment have been deleted.
			 *
			 * @param int      $attachment_id The attachment post ID.
			 * @param string[] $files         Absolute paths of the files that were deleted.
			 */
			do_action( 'fastcloudwp_after_delete_attachment_files', $attachment_id, $files );
		}

		return $success;
	}

	/**
	 * Copies the offload state of one attachment onto a duplicate sharing its file.
	 *
	 * Never fires fastcloudwp_attachment_offloaded and never touches the disk: one
	 * physical file is deleted once, by the attachment the API reported back.
	 *
	 * @param int $source The attachment post ID holding the authoritative state.
	 * @param int $target The duplicate attachment post ID to update.
	 */
	function fastcloudwp_copy_offload_state( int $source, int $target ): void {
		$timestamp = (int) get_post_meta( $source, '_fastcloudwp_timestamp', true );
		$deleted   = get_post_meta( $source, '_fastcloudwp_deleted', true );
		$original  = get_post_meta( $source, '_fastcloudwp_original_deleted', true );

		update_post_meta( $target, '_fastcloudwp_status', 'offloaded' );
		update_post_meta( $target, '_fastcloudwp_timestamp', $timestamp ? $timestamp : time() );
		delete_post_meta( $target, '_fastcloudwp_dirty' );

		if ( $deleted ) {
			update_post_meta( $target, '_fastcloudwp_deleted', $deleted );
		}

		if ( $original ) {
			update_post_meta( $target, '_fastcloudwp_original_deleted', $original );
		}
	}

	/**
	 * Pushes an offloaded attachment's state onto every duplicate sharing its file.
	 *
	 * @param int $attachment_id The attachment post ID that was just offloaded.
	 */
	function fastcloudwp_sync_offloaded_twins( int $attachment_id ): int {
		$twins = fastcloudwp_attachment_states()->twin_ids( $attachment_id );

		foreach ( $twins as $twin ) {
			fastcloudwp_copy_offload_state( $attachment_id, $twin );
		}

		return count( $twins );
	}

	/**
	 * Returns the singleton instance of Fastcloudwp_Settings.
	 *
	 * Lazy-loads settings from the WordPress options table on first call.
	 */
	function fastcloudwp_settings(): Settings {
		static $settings;

		if ( ! isset( $settings ) ) {
			$settings = new Settings( get_option( 'fastcloudwp_settings', array() ) );
		}

		return $settings;
	}

	/**
	 * Global state of the plugin used by the frontend to show real time information.
	 */
	function fastcloudwp_javascript_state(): array {
		$offloaded_count = fastcloudwp_attachment_states()->offloaded();
		$deleted_count   = fastcloudwp_attachment_states()->deleted();
		$total           = fastcloudwp_attachment_states()->attachments_count();

		return array(
			'adminEmail' => get_bloginfo( 'admin_email' ),
			'state'      => array(
				'connected'      => (bool) get_option( 'fastcloudwp_website_uuid' ),
				'account_status' => get_option( 'fastcloudwp_account_status', 'active' ),
				'account_email'  => (string) get_option( 'fastcloudwp_account_email', '' ),
				'uuid'           => get_option( 'fastcloudwp_website_uuid' ),
				'name'           => get_option( 'fastcloudwp_website_name' ),
				'short_id'       => get_option( 'fastcloudwp_short_id' ),
				'sitekey'        => get_option( 'fastcloudwp_sitekey', '' ),
				'settings'       => fastcloudwp_settings()->to_array(),
				'domain'         => wp_parse_url( home_url(), PHP_URL_HOST ),
				'cdn'            => fastcloudwp()->cdn_origin(),
				'cdn_ready'      => fastcloudwp_settings()->cdn_ready(),
				'custom_domain'  => (string) get_option( 'fastcloudwp_custom_domain', '' ),
				'storage'        => fastcloudwp_storage()->to_array(),
			),
			'statistics' => array(
				'total'              => $total,
				'queued'             => fastcloudwp_attachment_states()->queued(),
				'offloaded'          => $offloaded_count,
				'deleted'            => $deleted_count,
				'pending_delete'     => fastcloudwp_attachment_states()->pending_delete(),
				'quota_exceeded'     => fastcloudwp_attachment_states()->quota_exceeded(),
				'missing_file'       => fastcloudwp_attachment_states()->missing_file(),
				'missing'            => fastcloudwp_attachment_states()->not_offloaded(),
				'dirty'              => fastcloudwp_attachment_states()->dirty(),
				'offloaded_progress' => $total > 0 ? round( ( $offloaded_count / $total ) * 100 * 2 ) / 2 : 0,
				'deleted_progress'   => $offloaded_count > 0 ? round( ( $deleted_count / $offloaded_count ) * 100 * 2 ) / 2 : 0,
			),
			'logs'       => fastcloudwp_logger()->get_logs(
				array(
					'limit' => 10,
				)
			),
		);
	}

	/**
	 * Describes the My Website is Online recommendation, shown while that plugin is not active.
	 *
	 * @return array{wanted: bool, action: string, url: string}
	 */
	function fastcloudwp_mwio_promo(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$slug = 'my-website-is-online-uptime-monitoring';

		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( dirname( $file ) !== $slug ) {
				continue;
			}

			if ( is_plugin_active( $file ) ) {
				return array(
					'wanted' => false,
					'action' => '',
					'url'    => '',
				);
			}

			return array(
				'wanted' => true,
				'action' => current_user_can( 'activate_plugins' ) ? 'activate' : '',
				'url'    => current_user_can( 'activate_plugins' )
					? add_query_arg(
						array(
							'action'   => 'activate',
							'plugin'   => rawurlencode( $file ),
							'_wpnonce' => wp_create_nonce( 'activate-plugin_' . $file ),
						),
						self_admin_url( 'plugins.php' )
					)
					: '',
			);
		}

		return array(
			'wanted' => true,
			'action' => current_user_can( 'install_plugins' ) ? 'install' : '',
			'url'    => current_user_can( 'install_plugins' )
				? self_admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . $slug . '&TB_iframe=true&width=772&height=550' )
				: '',
		);
	}

	/**
	 * Statistics singleton to get stats about the media state.
	 */
	function fastcloudwp_attachment_states(): Attachment_State_Repository {
		static $attachment_states;

		if ( ! isset( $attachment_states ) ) {
			$attachment_states = new Attachment_State_Repository();
		}

		return $attachment_states;
	}

	/**
	 * Returns the singleton instance of Fastcloudwp_Offloader.
	 *
	 * Lazy-loads the offloader with the stored site UUID and token on first call.
	 */
	function fastcloudwp_offloader(): Offloader {
		static $offloader;

		if ( ! isset( $offloader ) ) {
			$offloader = new Offloader(
				(string) get_option( 'fastcloudwp_website_uuid', '' )
			);
		}

		return $offloader;
	}

	/**
	 * Logger singleton to write logs into the database.
	 */
	function fastcloudwp_logger(): Logger {
		static $logger;

		if ( ! isset( $logger ) ) {
			$logger = new Logger();
		}

		return $logger;
	}

	/**
	 * Singleton for the API client to talk with FastCloud.
	 */
	function fastcloudwp_api_client(): Client {
		static $client;

		if ( ! isset( $client ) ) {
			$client = new Client(
				get_option( 'fastcloudwp_website_uuid', null ),
				get_option( 'fastcloudwp_token', null ),
			);
		}

		return $client;
	}

	/**
	 * Singleton for Storage helper to sync usage.
	 */
	function fastcloudwp_storage(): Storage {
		static $storage;

		if ( ! isset( $storage ) ) {
			$storage = new Storage();
		}

		return $storage;
	}

	/**
	 * Wipes all FastCloud-managed attachment meta.
	 *
	 * Called when the connected website UUID changes, so statistics and
	 * offload state reflect only the currently-connected bucket.
	 */
	function fastcloudwp_reset_attachment_states(): void {
		delete_post_meta_by_key( '_fastcloudwp_status' );
		delete_post_meta_by_key( '_fastcloudwp_timestamp' );
		delete_post_meta_by_key( '_fastcloudwp_deleted' );
		delete_post_meta_by_key( '_fastcloudwp_original_deleted' );
		delete_post_meta_by_key( '_fastcloudwp_dirty' );
		delete_post_meta_by_key( '_fastcloudwp_awaiting_finalize' );
	}

	/**
	 * Returns the real path to a file, trying Unicode normalization variants when the original path is not found.
	 *
	 * Linux stores filenames as raw bytes; a path from WordPress (NFC) may not match a filename
	 * written in NFD form (common after macOS migrations). Tries NFC then NFD before giving up.
	 *
	 * @param string $path The path to resolve.
	 */
	function fastcloudwp_resolve_path( string $path ): string {
		if ( file_exists( $path ) || ! function_exists( 'normalizer_normalize' ) ) {
			return $path;
		}
		foreach ( array( \Normalizer::NFC, \Normalizer::NFD ) as $form ) {
			$normalized = normalizer_normalize( $path, $form );
			if ( $normalized && $normalized !== $path && file_exists( $normalized ) ) {
				return $normalized;
			}
		}

		return $path;
	}

	/**
	 * Wipes all FastCloud site options.
	 */
	function fastcloudwp_remove_site_options(): void {
		$current = get_option( 'fastcloudwp_website_uuid' );
		if ( $current ) {
			update_option( 'fastcloudwp_previous_website_uuid', $current, false );
		}

		wp_clear_scheduled_hook( 'fastcloudwp_health_check' );

		delete_option( 'fastcloudwp_website_name' );
		delete_option( 'fastcloudwp_bucket_name' );
		delete_option( 'fastcloudwp_website_uuid' );
		delete_option( 'fastcloudwp_token' );
		delete_option( 'fastcloudwp_callback_secret' );
		delete_option( 'fastcloudwp_sitekey' );
		delete_option( 'fastcloudwp_settings' );
		delete_option( 'fastcloudwp_short_id' );
		delete_option( 'fastcloudwp_storage' );
		delete_option( 'fastcloudwp_custom_domain' );
		delete_option( 'fastcloudwp_cdn_ready' );
		delete_option( 'fastcloudwp_account_status' );
		delete_option( 'fastcloudwp_account_email' );
	}

}
