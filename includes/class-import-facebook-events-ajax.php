<?php
/**
 * Ajax functions class for WP Event aggregator.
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

class Import_Facebook_Events_Ajax {

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {
		add_action( 'wp_ajax_ife_load_paged_events',  array( $this, 'ife_load_paged_events_callback' ) );
        add_action( 'wp_ajax_nopriv_ife_load_paged_events',  array( $this, 'ife_load_paged_events_callback' ) );
	}

	public function ife_load_paged_events_callback() {
		$remote_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( '' !== $remote_ip ) {
			$rate_key   = 'ife_ajax_rl_' . md5( $remote_ip );
			$rate_count = absint( get_transient( $rate_key ) );
			if ( $rate_count >= 30 ) {
				wp_send_json_error( 'Rate limit exceeded', 429 );
			}
			set_transient( $rate_key, $rate_count + 1, MINUTE_IN_SECONDS );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public read-only pagination endpoint; protected by attribute allowlist, caps, and IP rate limit.
		if ( empty( $_POST['atts'] ) || ! is_string( $_POST['atts'] ) || empty( $_POST['page'] ) || ! is_scalar( $_POST['page'] ) ) {
			wp_send_json_error( 'Missing params' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded and validated field-by-field below.
		$atts = json_decode( wp_unslash( $_POST['atts'] ), true );
		if ( ! is_array( $atts ) ) {
			wp_send_json_error( 'Invalid params' );
		}

		$allowed_atts = array(
			'col',
			'posts_per_page',
			'category',
			'past_events',
			'order',
			'orderby',
			'start_date',
			'end_date',
			'layout',
			'ajaxpagi',
			'paged',
		);

		$sanitized_atts = array();
		foreach ( $atts as $key => $val ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed_atts, true ) || ! is_scalar( $val ) ) {
				continue;
			}

			if ( 'past_events' === $key && is_bool( $val ) ) {
				$sanitized_atts['past_events'] = $val ? 'yes' : '';
			} else {
				$sanitized_atts[ $key ] = sanitize_text_field( (string) $val );
			}
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public read-only pagination endpoint; protected by attribute allowlist, caps, and IP rate limit.
		$sanitized_atts['paged'] = min( 1000, max( 1, absint( wp_unslash( $_POST['page'] ) ) ) );

		$ife = function_exists( 'run_import_facebook_events' ) ? run_import_facebook_events() : null;
		if ( ! $ife || empty( $ife->cpt ) || ! method_exists( $ife->cpt, 'facebook_events_archive' ) ) {
			wp_send_json_error( 'Events handler unavailable' );
		}

		$html = $ife->cpt->facebook_events_archive( $sanitized_atts );

		wp_send_json_success( $html );
	}
}