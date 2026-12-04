<?php
/**
 * Class for Facebook User Authorization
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
 * Class for Facebook Account Authorize.
 *
 * @package     Import_Facebook_Events
 * @subpackage  Import_Facebook_Events/includes
 * @author     Dharmesh Patel <dspatel44@gmail.com>
 */
class Import_Facebook_Events_FB_Authorize {

	/**
	 * Facebook API version
	 *
	 * @var string
	 */
	private $api_version;

	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 */
	public function __construct() {
		$this->api_version = 'v24.0';
		add_action( 'admin_post_ife_facebook_authorize_action', array( $this, 'ife_facebook_authorize_user' ) );
		add_action( 'admin_post_ife_facebook_authorize_callback', array( $this, 'ife_facebook_authorize_user_callback' ) );
	}

	/**
	 * Authorize facebook user to get access token.
	 *
	 * @return void
	 */
	public function ife_facebook_authorize_user() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
		}

		if ( ! empty( $_POST ) && isset( $_POST['ife_facebook_authorize_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ife_facebook_authorize_nonce'] ) ), 'ife_facebook_authorize_action' ) ) { // input var okay.

			$ife_options       = get_option( IFE_OPTIONS, array() );
			$app_id            = isset( $ife_options['facebook_app_id'] ) ? $ife_options['facebook_app_id'] : '';
			$app_secret        = isset( $ife_options['facebook_app_secret'] ) ? $ife_options['facebook_app_secret'] : '';
			$redirect_url      = admin_url( 'admin-post.php?action=ife_facebook_authorize_callback' );
			$param_url         = rawurlencode( $redirect_url );
			$ife_session_state = wp_generate_password( 32, false );
			set_transient( 'ife_oauth_state_' . get_current_user_id(), $ife_session_state, 15 * MINUTE_IN_SECONDS );

			if ( ! empty( $app_id ) && ! empty( $app_secret ) ) {

				$dialog_url = 'https://www.facebook.com/' . $this->api_version . '/dialog/oauth?client_id='
						. rawurlencode( $app_id ) . '&redirect_uri=' . $param_url . '&state='
						. rawurlencode( $ife_session_state ) . '&scope=pages_show_list,pages_manage_metadata,pages_read_engagement,pages_read_user_content,page_events';
				wp_redirect( $dialog_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- External Facebook OAuth endpoint.
				exit();

			} else {
				wp_die( esc_html__( 'Please insert Facebook App ID and Secret.', 'import-facebook-events' ) );
			}
		} else {
			wp_die( esc_html__( 'You do not have access to doing this operation.', 'import-facebook-events' ) );
		}
	}

	/**
	 * Authorize facebook user on callback to get access token.
	 *
	 * @return void
	 */
	public function ife_facebook_authorize_user_callback() {
		global $ife_success_msg;

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ) );
		}

		$user_id        = get_current_user_id();
		$stored_state   = get_transient( 'ife_oauth_state_' . $user_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified via OAuth state transient below.
		$returned_state = isset( $_REQUEST['state'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['state'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification
		if ( ! empty( $stored_state ) && ! empty( $returned_state ) && hash_equals( $stored_state, $returned_state ) ) {
			delete_transient( 'ife_oauth_state_' . $user_id );

			// phpcs:ignore WordPress.Security.NonceVerification
			$code         = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // input var okay.
			$ife_options  = get_option( IFE_OPTIONS, array() );
			$app_id       = isset( $ife_options['facebook_app_id'] ) ? $ife_options['facebook_app_id'] : '';
			$app_secret   = isset( $ife_options['facebook_app_secret'] ) ? $ife_options['facebook_app_secret'] : '';
			$redirect_url = admin_url( 'admin-post.php?action=ife_facebook_authorize_callback' );
			$param_url    = rawurlencode( $redirect_url );

			if ( ! empty( $app_id ) && ! empty( $app_secret ) && ! empty( $code ) ) {

				$token_url = 'https://graph.facebook.com/' . $this->api_version . '/oauth/access_token?'
				. 'client_id=' . rawurlencode( $app_id ) . '&redirect_uri=' . $param_url
				. '&client_secret=' . rawurlencode( $app_secret ) . '&code=' . rawurlencode( $code );

				$access_token           = '';
				$ife_user_token_options = array();
				$ife_fb_authorize_user  = array();
				$response               = wp_remote_get( $token_url, array( 'timeout' => 15 ) );
				if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
					$redirect_url = admin_url( 'admin.php?page=facebook_import&tab=settings&authorize=0' );
					wp_safe_redirect( $redirect_url );
					exit();
				}
				$body          = wp_remote_retrieve_body( $response );
				$body_response = json_decode( $body );
				if ( ! empty( $body ) && is_object( $body_response ) && ! empty( $body_response->access_token ) ) {

					$access_token                               = sanitize_text_field( $body_response->access_token );
					$ife_user_token_options['authorize_status'] = 1;
					$ife_user_token_options['access_token']     = $access_token;
					$token_transient_key                        = 'ife_facebook_access_token';
					delete_transient( $token_transient_key );
					update_option( 'ife_user_token_options', $ife_user_token_options, false );

					$profile_call = wp_remote_get( 'https://graph.facebook.com/' . $this->api_version . '/me?fields=id,name,picture&access_token=' . rawurlencode( $access_token ), array( 'timeout' => 15 ) );
					if ( ! is_wp_error( $profile_call ) && 200 === wp_remote_retrieve_response_code( $profile_call ) ) {
						$profile = json_decode( wp_remote_retrieve_body( $profile_call ) );
						if ( is_object( $profile ) && isset( $profile->id ) && isset( $profile->name ) ) {
							$ife_fb_authorize_user['ID']   = sanitize_text_field( $profile->id );
							$ife_fb_authorize_user['name'] = sanitize_text_field( $profile->name );
							if ( isset( $profile->picture->data->url ) ) {
								$ife_fb_authorize_user['avtar'] = esc_url_raw( $profile->picture->data->url );
							}
						}
					}
					update_option( 'ife_fb_authorize_user', $ife_fb_authorize_user, false );

					$args          = array( 'timeout' => 15 );
					$accounts_call = wp_remote_get( 'https://graph.facebook.com/' . $this->api_version . '/me/accounts?access_token=' . rawurlencode( $access_token ) . '&limit=100&offset=0', $args );
					$accounts      = array();
					if ( ! is_wp_error( $accounts_call ) && 200 === wp_remote_retrieve_response_code( $accounts_call ) ) {
						$accounts_decoded = json_decode( wp_remote_retrieve_body( $accounts_call ) );
						if ( is_object( $accounts_decoded ) && isset( $accounts_decoded->data ) && is_array( $accounts_decoded->data ) ) {
							$accounts = $accounts_decoded->data;
						}
					}
					if ( ! empty( $accounts ) ) {
						$pages = array();
						foreach ( $accounts as $account ) {
							if ( is_object( $account ) && ! empty( $account->id ) ) {
								$page_id           = sanitize_text_field( (string) $account->id );
								$pages[ $page_id ] = array(
									'id'           => $page_id,
									'name'         => isset( $account->name ) ? sanitize_text_field( (string) $account->name ) : '',
									'access_token' => isset( $account->access_token ) ? sanitize_text_field( (string) $account->access_token ) : '',
								);
							}
						}
						update_option( 'ife_fb_user_pages', $pages, false );
					}

					$redirect_url = admin_url( 'admin.php?page=facebook_import&tab=settings&authorize=1' );
					wp_safe_redirect( $redirect_url );
					exit();
				} else {
					$redirect_url = admin_url( 'admin.php?page=facebook_import&tab=settings&authorize=0' );
					wp_safe_redirect( $redirect_url );
					exit();
				}
			} else {
				$redirect_url = admin_url( 'admin.php?page=facebook_import&tab=settings&authorize=2' );
				wp_safe_redirect( $redirect_url );
				exit();
			}
		} else {
			wp_die( esc_html__( 'Invalid or expired state parameter. Please try authorizing again.', 'import-facebook-events' ) );
		}
	}
}
