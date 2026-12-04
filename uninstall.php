<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @link       http://xylusthemes.com
 * @since      1.0.0
 *
 * @package    Import_Facebook_Events
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

function ife_uninstall_plugin() {
	global $wpdb;

	$ife_options     = (array) get_option( 'ife_facebook_options', array() );
	$delete_settings = ( isset( $ife_options['delete_settings_on_uninstall'] ) && 'yes' === $ife_options['delete_settings_on_uninstall'] )
		|| ( isset( $ife_options['delete_ifedata'] ) && 'yes' === $ife_options['delete_ifedata'] );
	$delete_events   = isset( $ife_options['delete_events_on_uninstall'] ) && 'yes' === $ife_options['delete_events_on_uninstall'];

	if ( $delete_events ) {
		// Delete only this plugin's own event post type (never third-party calendar CPTs).
		$fb_event_ids = get_posts(
			array(
				'post_type'   => 'facebook_events',
				'post_status' => 'any',
				'fields'      => 'ids',
				'numberposts' => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts
			)
		);
		if ( ! empty( $fb_event_ids ) ) {
			foreach ( $fb_event_ids as $event_id ) {
				if ( ! empty( $event_id ) ) {
					wp_delete_post( $event_id, true );
				}
			}
		}
	}

	if ( $delete_settings ) {
		// Remove options and OAuth tokens / API keys.
		delete_option( 'ife_facebook_options' );
		delete_option( 'ife_user_token_options' );
		delete_option( 'ife_fb_authorize_user' );
		delete_option( 'ife_fb_user_pages' );
		delete_option( 'ife_google_maps_api_key' );
		delete_option( 'ife_google_geolocation_api_key' );
		delete_option( 'ife_plugin_activated' );
		delete_option( 'ifeprofeed_db_version' );
		delete_option( 'ifeprofeed_has_visited_list' );
		delete_transient( 'ife_facebook_access_token' );

		// Remove plugin transients.
		$transient_prefixes = array( 'ife_%', 'ifepro_%', 'ifeprofeed_%' );
		foreach ( $transient_prefixes as $prefix ) {
			$like_transient = $wpdb->esc_like( '_transient_' . str_replace( '%', '', $prefix ) ) . '%';
			$like_timeout   = $wpdb->esc_like( '_transient_timeout_' . str_replace( '%', '', $prefix ) ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
					$like_transient,
					$like_timeout
				)
			);
		}

		// Unschedule Action Scheduler jobs and WP Cron hooks.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'ife-import' );
			as_unschedule_all_actions( '', array(), 'ifeprofeed' );
		}
		wp_clear_scheduled_hook( 'ife_delete_past_events_cron' );
		wp_clear_scheduled_hook( 'ifeprofeed_weekly_image_cleanup' );

		// Remove scheduled imports.
		$scheduled_import_args = array(
			'post_type'   => 'fb_scheduled_imports',
			'post_status' => 'any',
			'fields'      => 'ids',
			'numberposts' => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts
		);
		$scheduled_imports     = get_posts( $scheduled_import_args );
		if ( ! empty( $scheduled_imports ) ) {
			foreach ( $scheduled_imports as $import_id ) {
				if ( ! empty( $import_id ) ) {
					wp_delete_post( $import_id, true );
				}
			}
		}

		// Remove import history.
		$ife_import_history_args = array(
			'post_type'   => 'ife_import_history',
			'post_status' => 'any',
			'fields'      => 'ids',
			'numberposts' => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts
		);
		$ife_import_history      = get_posts( $ife_import_history_args );
		if ( ! empty( $ife_import_history ) ) {
			foreach ( $ife_import_history as $history_id ) {
				if ( ! empty( $history_id ) ) {
					wp_delete_post( $history_id, true );
				}
			}
		}
	}
}
ife_uninstall_plugin();
