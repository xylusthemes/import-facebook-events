<?php
/**
 * Plugin Deactivation Class
 * Collects Feedback from user about deactivation
 *
 * @package     Xylus_Plugin_Deactivation
 * @copyright   Copyright (c) 2021, Xylus Themes
 * @since       1.0.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The admin-specific functionality of the plugin.
 *
 * @package     Import_Eventbrite_Events
 * @subpackage  Import_Eventbrite_Events/admin
 * @author     Dharmesh Patel <dspatel44@gmail.com>
 */
if ( ! class_exists( 'IFE_Plugin_Deactivation' ) ) {
    class IFE_Plugin_Deactivation {

        private $prefix = 'ife_';
        private $slug = 'import-facebook-events';
        private $plugin_version = '1.0.0';
        private $api_url = 'https://api.xylusthemes.com/api/v1/';

        /**
         * Initialize the class and set its properties.
         *
         * @since    1.0.0
         */
        public function __construct() {
			if ( defined( 'IFE_VERSION' ) ) {
				$this->plugin_version = IFE_VERSION;
			}

            add_action( 'admin_footer', array( $this, 'deactivation_feedback_form') );
            add_action( 'wp_ajax_'.$this->prefix.'plugin_deactivation_feedback', array( $this, 'submit_plugin_deactivation_feedback') );
		}

		public function get_deactivation_reasons() {
            return array(
				'confusing' => esc_attr__('I couldn\'t understand how to make it work', 'import-facebook-events' ),
				'better_plugin' => esc_attr__('I found a better plugin', 'import-facebook-events' ),
				'feature_request' => esc_attr__('The plugin is great, but I need a specific feature that you don\'t support', 'import-facebook-events' ),
				'buggy' => esc_attr__('Plugin has bugs and it\'s not working', 'import-facebook-events' ),
				'wrong_plugin' => esc_attr__('It\'s not what I was looking for', 'import-facebook-events' ),
				'not_working' => esc_attr__('Plugin didn\'t work as expected', 'import-facebook-events' ),
				'temporary' => esc_attr__('It\'s temporary deactivation, for debugging an issue', 'import-facebook-events' ),
				'other' => esc_attr__('Other reasons', 'import-facebook-events' ),
			);
        }

        function generate_ticket(){
            $url = $this->api_url.'generateTicket';
            $user = wp_get_current_user();
            $headers = array( 'Content-Type' => 'application/json' );
            $args = array(
                'method'   => 'POST',
                'body'     => wp_json_encode( array( 'customer_email' => $user->user_email ) ),
                'blocking' => true,
                'headers'  => $headers,
                'timeout'  => 15,
            );

		    $response = wp_remote_post( $url, $args );
            if ( is_wp_error( $response ) ) {
                return false;
            }

		    return wp_remote_retrieve_body($response);
        }

        function submit_plugin_deactivation_feedback(){
            check_ajax_referer( $this->prefix . 'plugin_deactivation_feedback', 'nonce' );

            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( esc_html__( 'You do not have sufficient permissions to perform this action.', 'import-facebook-events' ), 403 );
            }

            $url         = $this->api_url . 'feedback';
            $credentials = $this->generate_ticket();
            if ( ! $credentials ) {
                wp_send_json_error( esc_html__( 'Unable to submit feedback right now.', 'import-facebook-events' ) );
            }

            $credentials = json_decode( $credentials );
            if ( ! is_object( $credentials ) || empty( $credentials->timestamp ) || empty( $credentials->client_id ) || empty( $credentials->client_secret ) ) {
                wp_send_json_error( esc_html__( 'Unable to submit feedback right now.', 'import-facebook-events' ) );
            }

            $user                        = wp_get_current_user();
            $timestamp                   = (string) $credentials->timestamp;
            $client_id                   = (string) $credentials->client_id;
            $client_secret               = (string) $credentials->client_secret;
            $customer_email              = $user->user_email;
            $customer_name               = trim( $user->user_firstname . ' ' . $user->user_lastname );
            $deactivation_reason         = isset( $_REQUEST['reason'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['reason'] ) ) : '';
            $reasons                     = $this->get_deactivation_reasons();
            $deactivation_reason_message = isset( $reasons[ $deactivation_reason ] ) ? $reasons[ $deactivation_reason ] : '';
            $customer_query              = isset( $_REQUEST['customerQuery'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['customerQuery'] ) ) : '';
            $customer_query              = function_exists( 'mb_substr' ) ? mb_substr( $customer_query, 0, 1000 ) : substr( $customer_query, 0, 1000 );

            $data = array(
                'type'                        => 'plugin_deactivation',
                'site_url'                    => get_site_url(),
                'customer_name'               => $customer_name,
                'customer_email'              => $customer_email,
                'plugin'                      => $this->slug,
                'plugin_name'                 => 'Import Social Events',
                'plugin_version'              => $this->plugin_version,
                'deactivation_reason'         => $deactivation_reason,
                'deactivation_reason_message' => $deactivation_reason_message,
                'query'                       => $customer_query,
            );

            $plain_string = $customer_email . $timestamp . $client_secret;
            $sha512_hash  = hash( 'sha512', $plain_string );

            $body                     = wp_json_encode( $data );
            $headers                  = array( 'Content-Type' => 'application/json' );
            $headers['Client-Id']     = $client_id;
            $headers['Timestamp']     = $timestamp;
            $headers['Authorization'] = $sha512_hash;
            $args                     = array(
                'method'   => 'POST',
                'body'     => $body,
                'blocking' => true,
                'headers'  => $headers,
                'timeout'  => 15,
            );
            $response                 = wp_remote_post( $url, $args );
            if ( is_wp_error( $response ) ) {
                wp_send_json_error( esc_html__( 'Something went wrong. Please try again.', 'import-facebook-events' ) );
            }

            wp_send_json_success();
        }

        public function deactivation_feedback_form() {
            $wp_screen = get_current_screen();
            $page_id = $wp_screen->id;

            // Load only for WP admin plugins page
            if($page_id !== 'plugins'){
                return;
            }
            wp_enqueue_style( 'wp-jquery-ui-dialog');
            wp_enqueue_script( 'jquery-ui-dialog');

            $deactivate_reasons = $this->get_deactivation_reasons();
        	?>

            <script>
                jQuery(document).ready(function() {
					var dataReason = jQuery('input:radio[name="<?php echo esc_attr( $this->prefix ); ?>deactivatation_reason_radio"]').val();
                    jQuery('a#deactivate-<?php echo esc_attr( $this->slug ); ?>').click(function (e) {
                        e.preventDefault();
                        var pluginDeactivateURL = jQuery(this).attr('href');
                        jQuery('#<?php echo esc_attr( $this->slug ); ?>-deactivate-dialog' ).dialog({
                            'dialogClass'   : '<?php echo esc_attr( $this->slug ) . "-deactivate-dialog"; ?>',
                            'modal'         : true,
                            'closeOnEscape' : true,
                            width: 600,
                            'buttons'       : [
                                {
                                    text: "Submit & Deactivate",
                                    class: 'button button-primary',
                                    click: function() {
										var that = this;
										var dataQuery = jQuery('#<?php echo esc_attr( $this->prefix ); ?>customer_query').val();
										if(dataReason == 'other' && !dataQuery){
											jQuery('#<?php echo esc_attr( $this->prefix ); ?>customer_query').focus();
											return false;
										}
										jQuery('#<?php echo esc_attr( $this->prefix ); ?>deactivatation_form').hide();
										jQuery('.<?php echo esc_attr( $this->prefix ); ?>deactivatation_loading').show();
                                        jQuery.ajax({
                                            type : "post",
                                            dataType : "json",
                                            url : "<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>",
                                            data : {
                                                action: "<?php echo esc_js( $this->prefix ); ?>plugin_deactivation_feedback",
                                                nonce: "<?php echo esc_js( wp_create_nonce( $this->prefix . 'plugin_deactivation_feedback' ) ); ?>",
                                                reason: dataReason,
                                                customerQuery: dataQuery
                                            },
                                        }).always( function(){
											jQuery( that ).dialog( "close" );
											window.location.href=pluginDeactivateURL;
										});
                                    }
                                },
                                {
                                    text: "Skip & Deactivate",
                                    class: 'button',
                                    click: function() {
                                        jQuery( this ).dialog( "close" );
                                        window.location.href=pluginDeactivateURL;
                                    }
                                }
                            ]
                        });
                    });

                    jQuery('input:radio[name="<?php echo esc_attr( $this->prefix ); ?>deactivatation_reason_radio"]').click(function () {
                        var reason = jQuery(this).val();
						dataReason = jQuery(this).val();
                        var customerQuery = jQuery('#<?php echo esc_attr( $this->prefix ); ?>customer_query');
                        customerQuery.removeAttr('required');
                        if (reason === "confusing") {
                            customerQuery.attr("placeholder", "<?php esc_attr_e('Finding it confusing? let us know so that we can improve the interface', 'import-facebook-events' ); ?>");

                        } else if (reason === "other") {
                            customerQuery.attr("placeholder", "<?php esc_attr_e('Can you let us know the reason for deactivation (Required)', 'import-facebook-events' ); ?>");
                            customerQuery.prop('required', true);

                        } else if (reason === "buggy" || reason === 'not_working') {
                            customerQuery.attr("placeholder", "<?php esc_attr_e('Can you please let us know about the bug/issue in detail?', 'import-facebook-events' ); ?>");

                        } else if (reason === "better_plugin") {
                            customerQuery.attr("placeholder", "<?php esc_attr_e('Can you please let us know which plugin you found helpful', 'import-facebook-events' ); ?>");

                        } else if (reason === "feature_request") {
                            customerQuery.attr("placeholder", "<?php esc_attr_e('Can you please let us know more about the feature you want', 'import-facebook-events' ); ?>");

                        }  else if (reason === "wrong_plugins") {
                            customerQuery.attr("placeholder", "<?php esc_attr_e('Can you please let us know more about your requirement', 'import-facebook-events' ); ?>");

                        } else if (reason === "temporary") {
                            customerQuery.attr("placeholder", "<?php esc_attr_e('Write your query here', 'import-facebook-events'); ?>");
                        }
                    });
                });
            </script>
			<style>
			<?php echo '.'.esc_attr( $this->slug ); ?>-deactivate-dialog .ui-dialog-titlebar{
				display: none;
			}
            .ui-widget.<?php echo esc_attr( $this->slug ); ?>-deactivate-dialog{
                font-family: inherit;
                font-size: 14px;
                font-weight: inherit;
                line-height: inherit;
            }
            .ui-widget.<?php echo esc_attr( $this->slug ); ?>-deactivate-dialog textarea{
                font-family: inherit;
                font-size: 14px;
                width: 100%;
            }
            <?php echo '#'.esc_attr( $this->slug ); ?>-deactivate-dialog {
                display : none;
            }
			</style>
            <div id="<?php echo esc_attr( $this->slug ); ?>-deactivate-dialog">
                <div class="ui-dialog-headerbar" >
                    <div>
                        <h2 style="margin: 0 0 15px 0;"><?php esc_html_e('Quick Feedback', 'import-facebook-events'); ?></h2>
                    </div>
                </div>               
                <div style="border-top: 1px solid #dcdcde;"></div>
                <h3 style="font-size: 14px;" ><?php esc_html_e('Could you please share why you are deactivating Import Facebook Events plugin ?', 'import-facebook-events'); ?></h3>
                <form method="post" action="" id="<?php echo esc_attr( $this->prefix ); ?>deactivatation_form">
                    <div>
                    <?php
                        foreach ( $deactivate_reasons as $key => $deactivate_reason ) {
                            ?>
                            <div class="radio" style="padding:1px;margin-left:2%">
                                <label for="<?php echo esc_attr( $key ); ?>">
                                    <input type="radio" name="<?php echo esc_attr( $this->prefix ); ?>deactivatation_reason_radio" id="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $key ); ?>" required <?php if($key === 'confusing') { echo "checked"; } ?>> <?php echo esc_attr( $deactivate_reason ); ?>
                                </label>
                            </div>
                        <?php } ?>
                        <br>
                        <textarea id="<?php echo esc_attr( $this->prefix ); ?>customer_query" name="<?php echo esc_attr( $this->prefix ); ?>customer_query" rows="4" placeholder="<?php esc_attr_e('Write your query here', 'import-facebook-events'); ?>"></textarea>
                    </div>
                    <div style="text-align: center;">
                        <p style="font-size: 12px;margin: 2px 0 -10px 0;">
                            <?php echo esc_attr__( '* By submitting this form, you will also be sending us your email address &amp; website URL.', 'import-facebook-events' ); ?>
                        </p>
                    </div>
                </form>
				<div class="<?php echo esc_attr( $this->prefix ); ?>deactivatation_loading" style="width: 100%;text-align: center; display:none;">
                    <?php // phpcs:disable PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage  ?>
					<img src="<?php echo esc_url( admin_url('images/spinner.gif') ); ?>" />
				</div>
            </div>
            <?php
        }
    }
}

new IFE_Plugin_Deactivation();
