<?php
/**
 * Class for manane Imports submissions.
 *
 * @link       http://xylusthemes.com/
 * @since      1.0.0
 *
 * @package    Import_Facebook_Events
 * @subpackage Import_Facebook_Events/includes
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class for import related functionality of the plugin.
 *
 * @package     Import_Facebook_Events
 * @subpackage  Import_Facebook_Events/admin
 * @author     Dharmesh Patel <dspatel44@gmail.com>
 */
class Import_Facebook_Events_Manage_Import {

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'setup_success_messages' ) );
		add_action( 'admin_init', array( $this, 'handle_import_form_submit' ), 99 );
		add_action( 'admin_init', array( $this, 'handle_import_settings_submit' ), 99 );
		add_action( 'admin_init', array( $this, 'handle_gma_settings_submit' ), 99 );
		add_action( 'admin_init', array( $this, 'handle_listtable_oprations' ), 99 );
	}

	/**
	 * Process insert group form for TEC.
	 *
	 * @since    1.0.0
	 */
	public function handle_import_form_submit() {
		global $ife_errors;
		$event_data = array();

		if ( isset( $_POST['ife_action'] ) && 'ife_import_submit' === sanitize_text_field( wp_unslash( $_POST['ife_action'] ) ) && check_admin_referer( 'ife_import_form_nonce_action', 'ife_import_form_nonce' ) ) { // input var okay.
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
			}

			$event_origin = isset( $_POST['import_origin'] ) ? sanitize_text_field( wp_unslash( $_POST['import_origin'] ) ) : ''; // input var okay.
			if ( empty( $event_origin ) ) {
				$event_origin = 'facebook';
			}

			$event_data['import_into'] = isset( $_POST['event_plugin'] ) ? sanitize_key( wp_unslash( $_POST['event_plugin'] ) ) : ''; // input var okay.
			if ( empty( $event_data['import_into'] ) ) {
				$ife_errors[] = esc_html__( 'Please provide Import into plugin for Event import.', 'import-facebook-events' );
				return;
			}
			$allowed_statuses               = array( 'publish', 'pending', 'draft' );
			$raw_status                     = isset( $_POST['event_status'] ) ? sanitize_key( wp_unslash( $_POST['event_status'] ) ) : 'pending';
			$event_data['import_type']      = 'onetime';
			$event_data['import_frequency'] = '';
			$event_data['event_status']     = in_array( $raw_status, $allowed_statuses, true ) ? $raw_status : 'pending';
			$event_data['event_cats']       = ( isset( $_POST['event_cats'] ) && is_array( $_POST['event_cats'] ) ) ? array_map( 'absint', wp_unslash( $_POST['event_cats'] ) ) : array();
			$event_data['event_tags']       = ( isset( $_POST['event_tags'] ) && is_array( $_POST['event_tags'] ) ) ? array_map( 'absint', wp_unslash( $_POST['event_tags'] ) ) : array();

			$event_data['import_origin'] = 'facebook';
			$event_data['import_by']     = 'facebook_event_id';
			$event_data['page_username'] = '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw_event_ids           = isset( $_POST['facebook_event_ids'] ) ? wp_unslash( $_POST['facebook_event_ids'] ) : '';
			$event_data['event_ids'] = is_string( $raw_event_ids ) ? array_filter( array_map( 'trim', array_map( 'sanitize_text_field', explode( "\n", preg_replace( "/^\n+|^[\t\s]*\n+/m", '', $raw_event_ids ) ) ) ) ) : array();
			$raw_author              = ! empty( $_POST['event_author'] ) ? absint( wp_unslash( $_POST['event_author'] ) ) : 0;
			$event_data['event_author'] = ( $raw_author > 0 && get_userdata( $raw_author ) ) ? $raw_author : get_current_user_id();

			if ( 'ical' === $event_origin ) {
				$this->handle_ical_import_form_submit( $event_data );
			} else {
				$this->handle_facebook_import_form_submit( $event_data );
			}
		}
	}

	/**
	 * Process insert group form for TEC.
	 *
	 * @since    1.0.0
	 */
	public function handle_import_settings_submit() {
		global $ife_errors, $ife_success_msg;
		if ( isset( $_POST['ife_action'] ) && 'ife_save_settings' === sanitize_text_field( wp_unslash( $_POST['ife_action'] ) ) && check_admin_referer( 'ife_setting_form_nonce_action', 'ife_setting_form_nonce' ) ) { // input var okay.
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
			}

			$allowed_keys = apply_filters(
				'ife_allowed_setting_keys',
				array(
					'facebook_app_id',
					'facebook_app_secret',
					'skip_trash',
					'update_events',
					'advanced_sync',
					'import_past_events',
					'import_fb_event_cats',
					'move_peit',
					'direct_link',
					'dont_update',
					'accent_color',
					'event_slug',
					'ife_event_default_thumbnail',
					'time_format',
					'deactive_fbevents',
					'delete_ifedata',
					'delete_settings_on_uninstall',
					'delete_events_on_uninstall',
				)
			);

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw_options = ( isset( $_POST['facebook'] ) && is_array( $_POST['facebook'] ) ) ? wp_unslash( $_POST['facebook'] ) : array();
			$ife_options = array();

			foreach ( $raw_options as $key => $value ) {
				if ( ! is_string( $key ) || ! in_array( $key, $allowed_keys, true ) ) {
					continue;
				}
				if ( 'dont_update' === $key && is_array( $value ) ) {
					$ife_options['dont_update'] = array();
					foreach ( array( 'status', 'category' ) as $sub_key ) {
						if ( isset( $value[ $sub_key ] ) && is_scalar( $value[ $sub_key ] ) ) {
							$ife_options['dont_update'][ $sub_key ] = sanitize_text_field( (string) $value[ $sub_key ] );
						}
					}
				} elseif ( 'accent_color' === $key && is_scalar( $value ) ) {
					$hex                         = sanitize_hex_color( (string) $value );
					$ife_options['accent_color'] = $hex ? $hex : '#039ED7';
				} elseif ( 'event_slug' === $key && is_scalar( $value ) ) {
					$slug                      = sanitize_title( (string) $value );
					$ife_options['event_slug'] = $slug ? $slug : 'facebook-event';
				} elseif ( 'ife_event_default_thumbnail' === $key && is_scalar( $value ) ) {
					$thumb_id                                   = absint( $value );
					$ife_options['ife_event_default_thumbnail'] = $thumb_id ? (string) $thumb_id : '';
				} elseif ( is_scalar( $value ) ) {
					$ife_options[ $key ] = sanitize_text_field( (string) $value );
				}
			}

			$is_update = update_option( IFE_OPTIONS, $ife_options );
			if ( $is_update ) {
				$ife_success_msg[] = __( 'Import settings has been saved successfully.', 'import-facebook-events' );
			} else {
				$ife_errors[] = __( 'Something went wrong! please try again.', 'import-facebook-events' );
			}
		}
	}

	/**
	 * Process insert google maps api key for embed maps
	 *
	 * @since    1.0.0
	 */
	public function handle_gma_settings_submit() {
		global $ife_errors, $ife_success_msg;
		if ( isset( $_POST['ife_gma_action'] ) && 'ife_save_gma_settings' === sanitize_text_field( wp_unslash( $_POST['ife_gma_action'] ) ) && check_admin_referer( 'ife_gma_setting_form_nonce_action', 'ife_gma_setting_form_nonce' ) ) { // input var okay.
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
			}
			$gma_option                                   = array();
			$gma_option['ife_google_maps_api_key']        = isset( $_POST['ife_google_maps_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['ife_google_maps_api_key'] ) ) : '';
			$gma_option['ife_google_geolocation_api_key'] = isset( $_POST['ife_google_geolocation_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['ife_google_geolocation_api_key'] ) ) : '';
			$is_gm_update                                 = update_option( 'ife_google_maps_api_key', $gma_option['ife_google_maps_api_key'] );
			$is_ggl_update                                = update_option( 'ife_google_geolocation_api_key', $gma_option['ife_google_geolocation_api_key'] );
			if ( $is_gm_update || $is_ggl_update ) {
				$ife_success_msg[] = __( 'Google Maps API Key has been saved successfully.', 'import-facebook-events' );
			} else {
				$ife_errors[] = __( 'Something went wrong! please try again.', 'import-facebook-events' );
			}
		}
	}

	/**
	 * Delete scheduled import from list table.
	 *
	 * @since    1.0.0
	 */
	public function handle_listtable_oprations() {
		global $ife_success_msg;

		if ( isset( $_GET['ife_action'] ) && 'ife_history_delete' === sanitize_text_field( wp_unslash( $_GET['ife_action'] ) ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'ife_delete_history_nonce' ) ) { // input var okay.
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
			}
			$history_id  = isset( $_GET['history_id'] ) ? absint( wp_unslash( $_GET['history_id'] ) ) : 0; // input var okay.
			$page        = 'facebook_import';
			$wp_redirect = admin_url( 'admin.php?page=' . $page );
			if ( $history_id > 0 && 'ife_import_history' === get_post_type( $history_id ) ) {
				wp_delete_post( $history_id, true );
				$query_args = array(
					'imp_fb_msg' => 'history_del',
					'tab'        => 'history',
				);
				wp_safe_redirect( add_query_arg( $query_args, $wp_redirect ) );
				exit;
			}
		}

		if ( isset( $_GET['ife_action'] ) && 'ife_run_import' === sanitize_text_field( wp_unslash( $_GET['ife_action'] ) ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'ife_run_import_nonce' ) ) { // input var okay.
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
			}
			$import_id   = isset( $_GET['import_id'] ) ? absint( wp_unslash( $_GET['import_id'] ) ) : 0; // input var okay.
			$page        = 'facebook_import';
			$wp_redirect = admin_url( 'admin.php?page=' . $page );
			if ( $import_id > 0 && 'fb_scheduled_imports' === get_post_type( $import_id ) ) {
				do_action( 'xt_run_fb_scheduled_import', $import_id );
				$query_args = array(
					'imp_fb_msg' => 'import_success',
					'tab'        => 'scheduled',
				);
				wp_safe_redirect( add_query_arg( $query_args, $wp_redirect ) );
				exit;
			}
		}

		$is_bulk_delete = ( ( isset( $_GET['action'] ) && 'delete' === sanitize_text_field( wp_unslash( $_GET['action'] ) ) ) || ( isset( $_GET['action2'] ) && 'delete' === sanitize_text_field( wp_unslash( $_GET['action2'] ) ) ) ); // input var okay.

		$bulk_nonce_raw = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( $is_bulk_delete && '' !== $bulk_nonce_raw && ( wp_verify_nonce( $bulk_nonce_raw, 'bulk-fb_import_histories' ) || wp_verify_nonce( $bulk_nonce_raw, 'bulk-ife_import_histories' ) ) ) { // input var okay.
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
			}
			$fallback_url = admin_url( 'admin.php?page=facebook_import&tab=history' );
			$wp_redirect  = $fallback_url;
			if ( ! empty( $_GET['_wp_http_referer'] ) && is_string( $_GET['_wp_http_referer'] ) ) {
				$raw_referer = esc_url_raw( wp_unslash( $_GET['_wp_http_referer'] ) );
				if ( 0 === strpos( $raw_referer, '/' ) ) {
					$raw_referer = home_url( $raw_referer );
				}
				$wp_redirect = wp_validate_redirect( $raw_referer, $fallback_url );
			}
			$delete_ids = ( isset( $_GET['import_history'] ) && is_array( $_GET['import_history'] ) ) ? array_map( 'absint', wp_unslash( $_GET['import_history'] ) ) : array(); // input var okay.
			if ( ! empty( $delete_ids ) ) {
				foreach ( $delete_ids as $delete_id ) {
					if ( $delete_id > 0 && 'ife_import_history' === get_post_type( $delete_id ) ) {
						wp_delete_post( $delete_id, true );
					}
				}
			}
			$query_args = array(
				'imp_fb_msg' => 'history_dels',
				'tab'        => 'history',
			);
			wp_safe_redirect( add_query_arg( $query_args, $wp_redirect ) );
			exit;
		}

		// Delete All History Data.
		if ( isset( $_GET['ife_action'] ) && 'ife_all_history_delete' === sanitize_text_field( wp_unslash( $_GET['ife_action'] ) ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'ife_delete_all_history_nonce' ) ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
			}
			$page        = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'facebook_import';
			$tab         = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'history';
			$wp_redirect = admin_url( 'admin.php?page=' . $page );

			$delete_ids = get_posts(
				array(
					'numberposts' => -1,
					'fields'      => 'ids',
					'post_type'   => 'ife_import_history',
					'post_status' => 'any',
				)
			);
			if ( ! empty( $delete_ids ) ) {
				foreach ( $delete_ids as $delete_id ) {
					if ( 'ife_import_history' === get_post_type( $delete_id ) ) {
						wp_delete_post( $delete_id, true );
					}
				}
			}
			$query_args = array(
				'imp_fb_msg' => 'history_dels',
				'tab'        => $tab,
			);
			wp_safe_redirect( add_query_arg( $query_args, $wp_redirect ) );
			exit;
		}

	}

	/**
	 * Handle Facebook import form submit.
	 *
	 * @since    1.0.0
	 * @param array $event_data Event Data.
	 */
	public function handle_facebook_import_form_submit( $event_data ) {
		global $ife_errors, $ife_success_msg, $ife_events;

		$fboptions           = ife_get_import_options( 'facebook' );
		$facebook_app_id     = isset( $fboptions['facebook_app_id'] ) ? $fboptions['facebook_app_id'] : '';
		$facebook_app_secret = isset( $fboptions['facebook_app_secret'] ) ? $fboptions['facebook_app_secret'] : '';
		if ( empty( $facebook_app_id ) || empty( $facebook_app_secret ) ) {
			$ife_errors[] = __( 'Please insert Facebook app ID and app Secret.', 'import-facebook-events' );
			return;
		}

		$import_events = $ife_events->facebook->import_events( $event_data );
		if ( $import_events && ! empty( $import_events ) ) {
			$ife_events->common->display_import_success_message( $import_events, $event_data );
		} else {
			if ( empty( $ife_errors ) ) {
				$ife_success_msg[] = esc_html__( 'Nothing to Import', 'import-facebook-events' ) . '<br>';
			}
			return false;
		}
	}

	/**
	 * Handle iCal import form submit.
	 *
	 * @since    1.0.0
	 */
	public function handle_ical_import_form_submit( $event_data ) {
		global $ife_errors, $ife_success_msg, $ife_events;

		$event_data['import_origin'] = 'ical';
		$event_data['import_by']     = 'ics_file';
		$event_data['ical_url']      = isset( $_POST['ical_url'] ) ? esc_url_raw( wp_unslash( $_POST['ical_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$event_data['start_date']    = isset( $_POST['start_date'] ) ? sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$event_data['end_date']      = isset( $_POST['end_date'] ) ? sanitize_text_field( wp_unslash( $_POST['end_date'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( 'ics_file' === $event_data['import_by'] ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( empty( $_FILES['ics_file']['name'] ) || empty( $_FILES['ics_file']['tmp_name'] ) || ! isset( $_FILES['ics_file']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['ics_file']['error'] ) {
				$ife_errors[] = esc_html__( 'Please upload .ics file', 'import-facebook-events' );
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$file_name = sanitize_file_name( wp_unslash( $_FILES['ics_file']['name'] ) );
			$file_ext  = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$file_type     = isset( $_FILES['ics_file']['type'] ) ? sanitize_mime_type( wp_unslash( $_FILES['ics_file']['type'] ) ) : '';
			$allowed_mimes = array( 'text/calendar', 'application/ics', 'application/octet-stream', 'text/plain', '' );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$file_size = isset( $_FILES['ics_file']['size'] ) ? absint( $_FILES['ics_file']['size'] ) : 0;
			$max_size  = absint( apply_filters( 'ife_max_ics_file_size', 10 * 1024 * 1024 ) );

			if ( 'ics' !== $file_ext || ! in_array( $file_type, $allowed_mimes, true ) || ( $max_size > 0 && $file_size > $max_size ) ) {
				$ife_errors[] = esc_html__( 'Please upload .ics file', 'import-facebook-events' );
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$tmp_name = $_FILES['ics_file']['tmp_name'];
			if ( ! is_uploaded_file( $tmp_name ) ) {
				$ife_errors[] = esc_html__( 'Please upload .ics file', 'import-facebook-events' );
				return;
			}

			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			global $wp_filesystem;
			if ( ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
				$wp_filesystem = new WP_Filesystem_Direct( null );
			}
			$ics_content = $wp_filesystem->get_contents( $tmp_name );
			if ( false === $ics_content ) {
				$ife_errors[] = esc_html__( 'Please upload .ics file', 'import-facebook-events' );
				return;
			}
			$import_events = $ife_events->ical->import_events_from_ics_content( $event_data, $ics_content );

			if ( $import_events && ! empty( $import_events ) ) {
				$ife_events->common->display_import_success_message( $import_events, $event_data );
			} else {
				if ( empty( $ife_errors ) ) {
					$ife_success_msg[] = esc_html__( 'Nothing to import.', 'import-facebook-events' );
				}
			}
		}
	}

	/**
	 * Setup Success Messages.
	 *
	 * @since    1.0.0
	 */
	public function setup_success_messages() {
		global $ife_success_msg;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['imp_fb_msg'] ) && ! empty( $_GET['imp_fb_msg'] ) ) { // input var okay.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			switch ( sanitize_text_field( wp_unslash( $_GET['imp_fb_msg'] ) ) ) { // input var okay.
				case 'import_del':
					$ife_success_msg[] = esc_html__( 'Scheduled import deleted successfully.', 'import-facebook-events' );
					break;

				case 'import_dels':
					$ife_success_msg[] = esc_html__( 'Scheduled imports are deleted successfully.', 'import-facebook-events' );
					break;

				case 'import_success':
					$ife_success_msg[] = esc_html__( 'Scheduled import has been run successfully.', 'import-facebook-events' );
					break;

				case 'history_del':
					$ife_success_msg[] = esc_html__( 'Import history deleted successfully.', 'import-facebook-events' );
					break;

				case 'history_dels':
					$ife_success_msg[] = esc_html__( 'Import histories are deleted successfully.', 'import-facebook-events' );
					break;

				default:
					$ife_success_msg[] = esc_html__( 'Scheduled imports are deleted successfully.', 'import-facebook-events' );
					break;
			}
		}
	}
}
