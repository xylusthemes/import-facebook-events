<?php
/**
 * Import Facebook Events Live Feed API Handler.
 *
 * @package Import_Facebook_Events\Feed
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class IFEPRO_Feed_API {

	/** @var IFEPRO_Feed_API */
	private static $instance = null;

	/** Cache key prefix for paginated pages */
	const PAGE_CACHE_PREFIX = 'ifeprofeed_p_';

	/** Lock prefix to prevent duplicate background fetches */
	const LOCK_PREFIX = 'ifeprofeed_lock_';

	/** Legacy single-blob cache key prefix (for backward compat clear) */
	const LEGACY_CACHE_PREFIX = 'ifeprofeed_';

	private array $baseHeaders = [
		'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
		'Accept-Language: en-GB,en-US;q=0.9,en;q=0.8',
		'Accept-Encoding: gzip, deflate, br',
		'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36',
		'Sec-Fetch-Dest: document',
		'Sec-Fetch-Mode: navigate',
		'Sec-Fetch-Site: none',
		'Upgrade-Insecure-Requests: 1',
	];

	public string $last_preview_warning = '';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_ifeprofeed_bg_fetch_page',        array( $this, 'ajax_bg_fetch_page' ) );
		add_action( 'wp_ajax_nopriv_ifeprofeed_bg_fetch_page', array( $this, 'ajax_bg_fetch_page' ) );

		add_action( 'wp_ajax_ifeprofeed_bg_fetch_images',        array( $this, 'ajax_bg_fetch_images' ) );
		add_action( 'wp_ajax_nopriv_ifeprofeed_bg_fetch_images', array( $this, 'ajax_bg_fetch_images' ) );

		add_action( 'ifeprofeed_background_sync',   array( $this, 'background_sync_page' ), 10, 2 );
		add_action( 'ifeprofeed_fetch_hq_image',    array( $this, 'background_fetch_hq_image' ), 10, 2 );
	}

	/**
	 * Main entry point. Returns events for the requested feed page.
	 *
	 * @param int  $feed_id        Feed post ID.
	 * @param bool $force          Force refresh cache.
	 * @param int  $page_requested Page number requested.
	 * @return array|WP_Error Array of events or WP_Error.
	 */
	public function get_events( $feed_id, $force = false, $page_requested = 1 ) {
		$meta     = $this->get_feed_meta( $feed_id );
		$per_page = max( 1, min( 100, absint( $meta['per_page'] ?: 12 ) ) );
		$duration = absint( $meta['cache_duration'] ) * MINUTE_IN_SECONDS;

		if ( ! $force ) {
			$all_cached = $this->get_all_cached_events( $feed_id );
			if ( ! empty( $all_cached ) ) {
				$required = $page_requested * $per_page;
				if ( count( $all_cached ) >= $required || ! $this->is_background_running( $feed_id ) ) {
					return $this->sort_events( $all_cached );
				}
			}
		}

		$response = $this->fetch_page( $meta, '' );

		if ( is_wp_error( $response ) ) {
			$stale = $this->get_all_cached_events( $feed_id );
			return ! empty( $stale ) ? $this->sort_events( $stale ) : $response;
		}

		$events = $response['events'] ?? array();

		// Fetch ALL remaining pages synchronously so the front-end
		// always gets the complete set of events on the very first load.
		$max_pages  = max( 1, absint( apply_filters( 'ife_max_import_pages', 50 ) ) );
		$page_count = 1;
		while ( ! empty( $response['has_more'] ) && ! empty( $response['cursor'] ) && $page_count < $max_pages ) {
			$prev_cursor = $response['cursor'];
			$r2          = $this->fetch_page( $meta, $prev_cursor );
			if ( is_wp_error( $r2 ) || ! is_array( $r2 ) || empty( $r2['events'] ) ) {
				break;
			}
			$events               = array_merge( $events, $r2['events'] );
			$response['cursor']   = $r2['cursor'] ?? '';
			$response['has_more'] = ! empty( $r2['has_more'] ) && ! empty( $response['cursor'] ) && $response['cursor'] !== $prev_cursor;
			$page_count++;
		}

		$events = $this->dedup( $events );
		$events = $this->sort_events( $events );

		$this->save_page_cache( $feed_id, 1, $events, $duration );
		update_post_meta( $feed_id, '_ifeprofeed_last_fetched', time() );

		// Trigger HQ image batch fetch (non-blocking) for all events
		if ( ! empty( $events ) ) {
			$this->trigger_bg_image_batch( $feed_id, $events );
		}

		return $events;
	}

	// -------------------------------------------------------
	// Paginated transient cache helpers
	// -------------------------------------------------------

	/**
	 * Get cache key for a specific feed.
	 * We store all FB scrape pages in a single transient.
	 */
	private function page_cache_key( $feed_id ) {
		return self::PAGE_CACHE_PREFIX . absint( $feed_id ) . '_all';
	}

	/**
	 * Save events by appending them to the single transient.
	 */
	public function save_page_cache( $feed_id, $scrape_page, $events, $duration ) {
		$existing = get_transient( $this->page_cache_key( $feed_id ) );
		if ( ! is_array( $existing ) || 1 === $scrape_page ) {
			$existing = array();
		}
		
		$merged = array_merge( $existing, $events );
		$merged = $this->dedup( $merged );
		$merged = $this->sort_events( $merged );
		
		set_transient( $this->page_cache_key( $feed_id ), $merged, $duration );
	}

	/**
	 * Get all cached events from the single transient.
	 */
	public function get_all_cached_events( $feed_id ) {
		$cached = get_transient( $this->page_cache_key( $feed_id ) );
		return is_array( $cached ) ? $cached : array();
	}

	/**
	 * Check if a background fetch is currently running for this feed.
	 */
	private function is_background_running( $feed_id ) {
		return (bool) get_transient( self::LOCK_PREFIX . 'running_' . absint( $feed_id ) );
	}

	// -------------------------------------------------------
	// Non-blocking background page fetch
	// -------------------------------------------------------

	/**
	 * Trigger a non-blocking background fetch for the next scrape page.
	 * Uses wp_remote_post with blocking=false — fires & forgets.
	 */
	private function trigger_bg_page_fetch( $feed_id, $scrape_page, $cursor, $duration ) {
		$lock_key = self::LOCK_PREFIX . 'running_' . absint( $feed_id );

		// Already running?
		if ( get_transient( $lock_key ) ) {
			return;
		}

		// Set a running lock (15 min max per feed)
		set_transient( $lock_key, $scrape_page, 15 * MINUTE_IN_SECONDS );
		update_post_meta( $feed_id, '_ifeprofeed_next_cursor', $cursor );
		update_post_meta( $feed_id, '_ifeprofeed_next_page', $scrape_page );

		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,   // Fire & forget
				'blocking'  => false,
				'sslverify' => apply_filters( 'ifeprofeed_https_local_ssl_verify', false ),
				'body'      => array(
					'action'       => 'ifeprofeed_bg_fetch_page',
					'feed_id'      => $feed_id,
					'scrape_page'  => $scrape_page,
					'cursor'       => $cursor,
					'duration'     => $duration,
					'nonce'        => md5( 'ifeprofeed_bg_' . $feed_id . wp_salt() ),
				),
			)
		);
	}

	/**
	 * AJAX handler: background page fetch (runs after user response sent).
	 * Loops through all remaining FB pages until done, saves each as its own transient.
	 */
	public function ajax_bg_fetch_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$feed_id     = isset( $_POST['feed_id'] ) ? absint( wp_unslash( $_POST['feed_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$scrape_page = isset( $_POST['scrape_page'] ) ? absint( wp_unslash( $_POST['scrape_page'] ) ) : 2;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$cursor      = isset( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$duration    = isset( $_POST['duration'] ) ? absint( wp_unslash( $_POST['duration'] ) ) : HOUR_IN_SECONDS;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$nonce       = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		$expected   = md5( 'ifeprofeed_bg_' . $feed_id . wp_salt() );

		if ( ! $feed_id || IFEPRO_FEED_CPT !== get_post_type( $feed_id ) || ! hash_equals( $expected, $nonce ) ) {
			wp_die();
		}

		ignore_user_abort( true );
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		set_time_limit( 300 );

		$meta      = $this->get_feed_meta( $feed_id );
		$lock_key  = self::LOCK_PREFIX . 'running_' . $feed_id;
		$max_pages = max( 1, absint( apply_filters( 'ife_max_import_pages', 50 ) ) );

		while ( $cursor && $scrape_page <= $max_pages ) {
			$prev_cursor = $cursor;
			// Check if we already fetched this page by checking postmeta cursor
			$saved_next_cursor = get_post_meta( $feed_id, '_ifeprofeed_next_cursor', true );
			$saved_next_page   = get_post_meta( $feed_id, '_ifeprofeed_next_page', true );
			
			if ( $saved_next_page > $scrape_page ) {
				// We already processed this page
				$cursor = $saved_next_cursor;
				if ( ! $cursor || $cursor === $prev_cursor ) {
					break;
				}
				$scrape_page++;
				continue;
			}

			$response = $this->fetch_page( $meta, $cursor );

			if ( is_wp_error( $response ) || ! is_array( $response ) || empty( $response['events'] ) ) {
				break;
			}

			$events = $this->dedup( $response['events'] ?? array() );
			$events = $this->sort_events( $events );

			$this->save_page_cache( $feed_id, $scrape_page, $events, $duration );

			// Trigger HQ image batch fetch for this page's events (non-blocking)
			if ( ! empty( $events ) ) {
				$this->trigger_bg_image_batch( $feed_id, $events );
			}

			$next_cursor = $response['cursor'] ?? '';
			$has_more    = ! empty( $response['has_more'] ) && ! empty( $next_cursor ) && $next_cursor !== $prev_cursor;
			$cursor      = $has_more ? $next_cursor : '';

			if ( $has_more ) {
				update_post_meta( $feed_id, '_ifeprofeed_next_cursor', $cursor );
				update_post_meta( $feed_id, '_ifeprofeed_next_page', $scrape_page + 1 );
			} else {
				delete_post_meta( $feed_id, '_ifeprofeed_next_cursor' );
				delete_post_meta( $feed_id, '_ifeprofeed_next_page' );
				break;
			}

			$scrape_page++;
		}

		// Release the running lock
		delete_transient( $lock_key );

		wp_die();
	}

	// -------------------------------------------------------
	// Background sync (Action Scheduler — backward compat)
	// -------------------------------------------------------

	/**
	 * Kept for backward compat with any existing AS jobs.
	 * New installs use ajax_bg_fetch_page() instead.
	 */
	public function background_sync_page( $feed_id, $cursor ) {
		$saved_cursor = get_post_meta( $feed_id, '_ifeprofeed_next_cursor', true );
		if ( $cursor !== $saved_cursor ) {
			return;
		}

		$meta        = $this->get_feed_meta( $feed_id );
		$scrape_page = absint( get_post_meta( $feed_id, '_ifeprofeed_next_page', true ) ?: 2 );
		$duration    = absint( $meta['cache_duration'] ) * MINUTE_IN_SECONDS;
		$response    = $this->fetch_page( $meta, $cursor );

		if ( is_wp_error( $response ) ) {
			delete_post_meta( $feed_id, '_ifeprofeed_sync_status' );
			return;
		}

		$events = $this->dedup( array_merge(
			$this->get_all_cached_events( $feed_id ),
			$response['events'] ?? array()
		) );
		$events = $this->sort_events( $events );
		$this->save_page_cache( $feed_id, $scrape_page, $response['events'] ?? array(), $duration );

		if ( $response['has_more'] && $response['cursor'] ) {
			update_post_meta( $feed_id, '_ifeprofeed_next_cursor', $response['cursor'] );
			update_post_meta( $feed_id, '_ifeprofeed_next_page', $scrape_page + 1 );
			$this->schedule_background_sync( $feed_id, $response['cursor'], 5 );
		} else {
			delete_post_meta( $feed_id, '_ifeprofeed_sync_status' );
			delete_post_meta( $feed_id, '_ifeprofeed_next_cursor' );
			delete_post_meta( $feed_id, '_ifeprofeed_next_page' );
		}
	}

	// -------------------------------------------------------
	// HQ Image: non-blocking batch fetch
	// -------------------------------------------------------

	/**
	 * Trigger a non-blocking background HQ image fetch for a batch of events.
	 * Groups events in batches of 5 and fires separate async requests.
	 *
	 * @param int   $feed_id
	 * @param array $events  Normalized events
	 */
	public function trigger_bg_image_batch( $feed_id, $events ) {
		$db          = IFEPRO_Feed_DB::instance();
		$pending_ids = array();

		foreach ( $events as $event ) {
			$event_id = $this->extract_base_event_id( $event );
			if ( empty( $event_id ) ) continue;

			// Only trigger background HQ image scraping for Facebook events
			$is_fb = ! empty( $event['is_fb_event'] ) || ctype_digit( $event_id ) || ( strpos( $event['url'] ?? '', 'facebook.com' ) !== false );
			if ( ! $is_fb ) continue;

			$cache_key   = 'ifepro_event_details_' . $event_id;
			$has_details = ( false !== get_transient( $cache_key ) );
			$has_image   = $db->get_image( $event_id );

			if ( $has_details && $has_image ) continue;

			$pending_ids[] = $event_id;
		}

		if ( empty( $pending_ids ) ) return;

		// Remove duplicates
		$pending_ids = array_unique( $pending_ids );

		// Fire in batches of 5
		$batches = array_chunk( $pending_ids, 5 );

		foreach ( $batches as $batch ) {
			wp_remote_post(
				admin_url( 'admin-ajax.php' ),
				array(
					'timeout'   => 0.01,
					'blocking'  => false,
					'sslverify' => apply_filters( 'ifeprofeed_https_local_ssl_verify', false ),
					'body'      => array(
						'action'    => 'ifeprofeed_bg_fetch_images',
						'feed_id'   => $feed_id,
						'event_ids' => implode( ',', $batch ),
						'nonce'     => md5( 'ifeprofeed_img_' . $feed_id . wp_salt() ),
					),
				)
			);
		}
	}

	/**
	 * AJAX: Background HQ image batch fetch.
	 * Fetches up to 5 event images, saves to DB, updates transient caches.
	 */
	public function ajax_bg_fetch_images() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$feed_id   = isset( $_POST['feed_id'] ) ? absint( wp_unslash( $_POST['feed_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ids_raw   = isset( $_POST['event_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['event_ids'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$nonce     = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		$expected  = md5( 'ifeprofeed_img_' . $feed_id . wp_salt() );

		if ( ! hash_equals( $expected, $nonce ) ) {
			wp_die();
		}
		if ( $feed_id > 0 && IFEPRO_FEED_CPT !== get_post_type( $feed_id ) ) {
			wp_die();
		}

		ignore_user_abort( true );
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		set_time_limit( 120 );

		$event_ids = array_filter(
			array_map( 'trim', explode( ',', $ids_raw ) ),
			static function ( $id ) {
				return (bool) preg_match( '/^[a-zA-Z0-9_-]+$/', $id );
			}
		);
		$db        = IFEPRO_Feed_DB::instance();

		foreach ( $event_ids as $event_id ) {
			$cache_key   = 'ifepro_event_details_' . $event_id;
			$has_details = ( false !== get_transient( $cache_key ) );
			$has_image   = $db->get_image( $event_id );

			// Skip if already have both
			if ( $has_details && $has_image ) continue;

			try {
				$data = $this->getEventById( $event_id );
				if ( ! empty( $data['name'] ) ) {
					set_transient( $cache_key, $data, DAY_IN_SECONDS );
				}

				if ( ! empty( $data['cover_image'] ) ) {
					$db->save_image( $event_id, $data['cover_image'] );
					$db->log_action( $feed_id, 'hq_image_fetch', 'Event: ' . $event_id, '', 1, 'success' );
					// Update all transients (including live and preview feed transients)
					$this->update_all_feeds_image( $event_id, $data['cover_image'] );
				} else {
					$db->log_action( $feed_id, 'hq_image_fetch', 'Event: ' . $event_id, '', 0, 'error', 'No cover image found' );
				}

				// Update all paginated transient caches for this specific feed
				if ( $feed_id ) {
					$this->update_paginated_cache_event_data( $feed_id, $event_id, $data );
				}
			} catch ( \Exception $e ) {
				$db->log_action( $feed_id, 'hq_image_fetch', 'Event: ' . $event_id, '', 0, 'error', $e->getMessage() );
				// Silently skip — will retry on next cache clear
			}
		}

		wp_die();
	}

	/**
	 * Legacy Action Scheduler HQ image job (backward compat).
	 */
	public function background_fetch_hq_image( $event_id, $event_url = '' ) {
		$event_id = sanitize_text_field( $event_id );
		$db       = IFEPRO_Feed_DB::instance();

		if ( $db->get_image( $event_id ) ) return;

		try {
			$data = $this->getEventById( $event_id );
			if ( ! empty( $data['cover_image'] ) ) {
				$db->save_image( $event_id, $data['cover_image'] );
				// Update all feed caches that contain this event
				$this->update_all_feeds_image( $event_id, $data['cover_image'] );
			}
		} catch ( \Exception $e ) {
			// Silently fail
		}
	}

	/**
	 * Update image in all paginated transients for ONE specific feed.
	 * Much faster than the old approach that scanned ALL transients.
	 */
	private function update_paginated_cache_event_data( $feed_id, $event_id, $data ) {
		$key    = $this->page_cache_key( $feed_id );
		$events = get_transient( $key );
		if ( ! is_array( $events ) ) return;

		$updated = false;
		foreach ( $events as &$ev ) {
			$ev_id = $this->extract_base_event_id( $ev );
			if ( (string) $ev_id === (string) $event_id ) {
				if ( ! empty( $data['cover_image'] ) ) {
					$ev['image_url'] = $data['cover_image'];
				}
				if ( ! empty( $data['place']['lat'] ) ) {
					$ev['venue_lat'] = $data['place']['lat'];
				}
				if ( ! empty( $data['place']['lng'] ) ) {
					$ev['venue_lng'] = $data['place']['lng'];
				}
				if ( ! empty( $data['place']['address'] ) ) {
					$ev['venue_address'] = $data['place']['address'];
				}
				if ( isset( $data['is_online'] ) ) {
					$ev['is_online'] = $data['is_online'];
				}
				if ( ! empty( $data['place']['name'] ) ) {
					$ev['venue_name'] = $data['place']['name'];
				}
				$updated = true;
			}
		}
		unset( $ev );

		if ( $updated ) {
			$timeout   = get_option( '_transient_timeout_' . $key );
			$remaining = $timeout ? max( 60, $timeout - time() ) : HOUR_IN_SECONDS;
			set_transient( $key, $events, $remaining );
		}
	}

	/**
	 * Old method: scan ALL transients (used only by legacy AS jobs).
	 */
	private function update_all_feeds_image( $event_id, $image_url ) {
		global $wpdb;

		$like_prefix  = $wpdb->esc_like( '_transient_ifeprofeed_' ) . '%';
		$like_timeout = $wpdb->esc_like( '_transient_timeout_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$transient_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options}
				 WHERE option_name LIKE %s
				 AND option_name NOT LIKE %s",
				$like_prefix,
				$like_timeout
			)
		);

		foreach ( $transient_keys as $option_name ) {
			$cache_key = str_replace( '_transient_', '', $option_name );
			$events    = get_transient( $cache_key );
			if ( ! is_array( $events ) ) continue;

			$updated = false;
			foreach ( $events as &$ev ) {
				$ev_id = $this->extract_base_event_id( $ev );
				if ( (string) $ev_id === (string) $event_id ) {
					$ev['image_url'] = $image_url;
					$updated = true;
				}
			}
			unset( $ev );

			if ( $updated ) {
				$timeout   = get_option( '_transient_timeout_' . $cache_key );
				$remaining = $timeout ? max( 60, $timeout - time() ) : HOUR_IN_SECONDS;
				set_transient( $cache_key, $events, $remaining );
			}
		}
	}

	// -------------------------------------------------------
	// HQ image schedule (legacy — still used for event_ids source)
	// -------------------------------------------------------

	/**
	 * Schedule HQ image fetches — now uses non-blocking batch instead of AS delay loop.
	 *
	 * @param array $events Normalized events.
	 */
	public function schedule_hq_image_fetches( $events ) {
		// Use non-blocking batch fetch (no feed_id available here, use per-event transient)
		$db          = IFEPRO_Feed_DB::instance();
		$pending_ids = array();

		foreach ( $events as $event ) {
			$event_id = $this->extract_base_event_id( $event );
			if ( empty( $event_id ) ) continue;
			if ( $db->get_image( $event_id ) ) continue;
			$cache_key = 'ifepro_event_details_' . $event_id;
			if ( false !== get_transient( $cache_key ) ) {
				// Already have details, just save to DB
				$details = get_transient( $cache_key );
				if ( ! empty( $details['cover_image'] ) ) {
					$db->save_image( $event_id, $details['cover_image'] );
					continue;
				}
			}
			$pending_ids[] = $event_id;
		}

		if ( empty( $pending_ids ) ) return;

		$pending_ids = array_unique( $pending_ids );
		$batches     = array_chunk( $pending_ids, 5 );

		foreach ( $batches as $batch ) {
			// Use a dummy feed_id 0 for non-feed-specific image fetches
			wp_remote_post(
				admin_url( 'admin-ajax.php' ),
				array(
					'timeout'   => 0.01,
					'blocking'  => false,
					'sslverify' => apply_filters( 'ifeprofeed_https_local_ssl_verify', false ),
					'body'      => array(
						'action'    => 'ifeprofeed_bg_fetch_images',
						'feed_id'   => 0,
						'event_ids' => implode( ',', $batch ),
						'nonce'     => md5( 'ifeprofeed_img_0' . wp_salt() ),
					),
				)
			);
		}
	}

	// -------------------------------------------------------
	// Preview (admin builder)
	// -------------------------------------------------------

	/**
	 * For admin preview: fetch events using posted meta (bypasses cache).
	 */
	public function fetch_preview_events( $meta ) {
		$meta['is_preview'] = true;
		$feed_id = absint( $meta['feed_id'] ?? 0 );

		$preview_hash = md5( wp_json_encode( array(
			$meta['source_type'] ?? '',
			$meta['page_id'] ?? '',
			$meta['group_id'] ?? '',
			$meta['event_ids'] ?? '',
			$meta['ical_url'] ?? '',
			$meta['time_filter'] ?? '',
			$meta['start_date'] ?? '',
			$meta['end_date'] ?? '',
			! empty( $meta['hide_online'] )
		) ) );
		$preview_cache_key = 'ifeprofeed_prev_' . $preview_hash;

		if ( $feed_id ) {
			$saved = $this->get_feed_meta( $feed_id );
			$is_same_source = (
				( $meta['source_type'] ?? '' ) === ( $saved['source_type'] ?? '' ) &&
				( $meta['page_id']     ?? '' ) === ( $saved['page_id']     ?? '' ) &&
				( $meta['group_id']    ?? '' ) === ( $saved['group_id']    ?? '' ) &&
				( $meta['event_ids']   ?? '' ) === ( $saved['event_ids']   ?? '' ) &&
				( $meta['ical_url']    ?? '' ) === ( $saved['ical_url']    ?? '' ) &&
				( $meta['time_filter'] ?? '' ) === ( $saved['time_filter'] ?? '' ) &&
				( $meta['start_date']  ?? '' ) === ( $saved['start_date']  ?? '' ) &&
				( $meta['end_date']    ?? '' ) === ( $saved['end_date']    ?? '' ) &&
				( ! empty( $meta['hide_online'] ) ) === ( ! empty( $saved['hide_online'] ) )
			);

			if ( $is_same_source ) {
				$cached = $this->get_all_cached_events( $feed_id );
				if ( ! empty( $cached ) ) {
					return $this->sort_events( $cached );
				}
			}
		}

		// Check if we already fetched this exact source configuration for preview recently
		$preview_cached = get_transient( $preview_cache_key );
		if ( ! empty( $preview_cached ) && is_array( $preview_cached ) ) {
			return $this->sort_events( $preview_cached );
		}

		$response = $this->fetch_page( $meta, '' );
		if ( is_wp_error( $response ) ) return $response;

		if ( ! empty( $response['warning'] ) ) {
			$this->last_preview_warning = $response['warning'];
		}

		$events = $response['events'];
		// Fetch one more page for preview to give a better sample
		if ( $response['has_more'] && $response['cursor'] ) {
			$r2 = $this->fetch_page( $meta, $response['cursor'] );
			if ( ! is_wp_error( $r2 ) ) {
				$events = $this->dedup( array_merge( $events, $r2['events'] ) );
			}
		}

		$events = $this->sort_events( $this->dedup( $events ) );
		
		// Cache this specific preview configuration for 5 minutes
		set_transient( $preview_cache_key, $events, 5 * MINUTE_IN_SECONDS );

		return $events;
	}

	// -------------------------------------------------------
	// Cache management
	// -------------------------------------------------------

	/**
	 * Clear all cache for a feed (paginated pages + legacy + postmeta).
	 */
	public function clear_cache( $feed_id ) {
		global $wpdb;

		// Get cached events for this feed first so we can clear only its event details
		$cached = get_transient( $this->page_cache_key( $feed_id ) );
		if ( empty( $cached ) ) {
			$cached = get_transient( $this->cache_key( $feed_id ) );
		}

		// Delete feed-level transients
		delete_transient( $this->page_cache_key( $feed_id ) );
		delete_transient( $this->cache_key( $feed_id ) );

		// Clear per-event details transients ONLY for events belonging to this feed
		if ( ! empty( $cached['events'] ) && is_array( $cached['events'] ) ) {
			foreach ( $cached['events'] as $ev ) {
				if ( ! empty( $ev['id'] ) ) {
					delete_transient( 'ifepro_event_details_' . $ev['id'] );
				}
			}
		} elseif ( empty( $feed_id ) ) {
			// If feed_id is 0 / empty, clear all event details transients
			$like_trans   = $wpdb->esc_like( '_transient_ifepro_event_details_' ) . '%';
			$like_timeout = $wpdb->esc_like( '_transient_timeout_ifepro_event_details_' ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
					$like_trans,
					$like_timeout
				)
			);
		}

		// Clear locks and cursors
		delete_transient( self::LOCK_PREFIX . 'running_' . absint( $feed_id ) );
		delete_post_meta( $feed_id, '_ifeprofeed_sync_status' );
		delete_post_meta( $feed_id, '_ifeprofeed_next_cursor' );
		delete_post_meta( $feed_id, '_ifeprofeed_next_page' );
	}

	/**
	 * Legacy single-blob cache key (kept for backward compat).
	 */
	public function cache_key( $feed_id ) {
		return self::LEGACY_CACHE_PREFIX . absint( $feed_id );
	}

	// -------------------------------------------------------
	// Core fetch dispatcher
	// -------------------------------------------------------

	private function fetch_page( $meta, $cursor = '' ) {
		$source_type = $meta['source_type'] ?? 'page_id';

		switch ( $source_type ) {
			case 'page_id':
				return apply_filters( 'ifeprofeed_fetch_page_events', new WP_Error( 'ifeprofeed_pro_only', __( 'Facebook Page ID source is only available in the Pro version.', 'import-facebook-events' ) ), $meta, $cursor, $this );

			case 'group_id':
				return apply_filters( 'ifeprofeed_fetch_group_events', new WP_Error( 'ifeprofeed_pro_only', __( 'Facebook Group source is only available in the Pro version.', 'import-facebook-events' ) ), $meta, $cursor, $this );

			case 'event_ids':
				return $this->fetch_by_ids( $meta );

			case 'ical_url':
				return $this->fetch_by_ical( $meta );

			default:
				return new WP_Error( 'ifeprofeed_invalid_source', __( 'Invalid feed source type.', 'import-facebook-events' ) );
		}
	}

	/**
	 * Parse multi-value input (comma or newline separated).
	 */
	public function parse_multi_input( string $input ): array {
		if ( empty( trim( $input ) ) ) {
			return array();
		}
		$items = preg_split( '/[\s,\n]+/', trim( $input ) );
		return array_values( array_unique( array_filter( array_map( 'trim', $items ) ) ) );
	}

	// -------------------------------------------------------
	// Source: Specific Event IDs
	// -------------------------------------------------------

	private function fetch_by_ids( $meta ) {
		$ids_raw = sanitize_text_field( $meta['event_ids'] ?? '' );
		$ids     = $this->parse_multi_input( $ids_raw );

		if ( empty( $ids ) ) {
			return new WP_Error( 'ifeprofeed_no_ids', __( 'At least one Event ID is required.', 'import-facebook-events' ) );
		}

		$events = array();
		$errors = array();

		foreach ( $ids as $event_id ) {
			$cache_key  = 'ifepro_event_details_' . $event_id;
			$event_data = get_transient( $cache_key );

			if ( false === $event_data ) {
				try {
					$event_data = $this->getEventById( $event_id );
					if ( ! empty( $event_data['name'] ) ) {
						set_transient( $cache_key, $event_data, DAY_IN_SECONDS );
					}
				} catch ( \Exception $e ) {
					$errors[] = $e->getMessage();
					continue;
				}
			}

			if ( ! empty( $event_data['name'] ) ) {
				$events[] = $this->normalize_event_details( $event_data );
			} else {
				/* translators: %s: event ID */
				$errors[] = sprintf( __( 'Event ID %s did not return any data.', 'import-facebook-events' ), $event_id );
			}
		}

		if ( empty( $events ) && ! empty( $errors ) ) {
			if ( ! empty( $meta['feed_id'] ) ) {
				IFEPRO_Feed_DB::instance()->log_action( $meta['feed_id'], 'fetch_event_ids', 'Event IDs: ' . $ids_raw, '', 0, 'error', implode( ' | ', array_unique( $errors ) ) );
			}
			return new WP_Error( 'ifeprofeed_event_error', implode( ' | ', array_unique( $errors ) ) );
		}

		$events = $this->apply_local_filters( $events, $meta );
		$events = $this->dedup( $events );
		$events = $this->sort_events( $events );

		if ( ! empty( $meta['feed_id'] ) ) {
			IFEPRO_Feed_DB::instance()->log_action( $meta['feed_id'], 'fetch_event_ids', 'Event IDs: ' . $ids_raw, '', count( $events ), 'success' );
		}

		return array(
			'events'   => $events,
			'has_more' => false,
			'cursor'   => '',
		);
	}

	// -------------------------------------------------------
	// Source: iCal URL
	// -------------------------------------------------------

	private function fetch_by_ical( $meta ) {
		$raw_ical = trim( $meta['ical_url'] ?? '' );
		$urls     = $this->parse_multi_input( $raw_ical );
		if ( empty( $urls ) ) {
			return new WP_Error( 'ifeprofeed_no_ical', __( 'iCal URL is required.', 'import-facebook-events' ) );
		}

		if ( ! ife_is_pro() && count( $urls ) > 1 ) {
			$urls = array_slice( $urls, 0, 1 );
		}

		$all_events = array();
		$errors     = array();

		foreach ( $urls as $ical_url ) {
			$parsed_events = $this->parse_ical_feed( $ical_url );
			if ( is_wp_error( $parsed_events ) ) {
				$errors[] = $parsed_events->get_error_message();
				continue;
			}

			foreach ( $parsed_events as $parsed ) {
				$event_id    = $parsed['id'];
				$is_fb_event = ! empty( $parsed['is_fb_event'] );

				$event_data = false;
				if ( $is_fb_event && $event_id ) {
					$cache_key  = 'ifepro_event_details_' . $event_id;
					$event_data = get_transient( $cache_key );
				}

				$event_image = ! empty( $parsed['image_url'] ) ? $parsed['image_url'] : ( ! empty( $event_data['cover_image'] ) ? $event_data['cover_image'] : '' );

				if ( $event_data ) {
					// Fallback to iCal organizer if Facebook scrape didn't provide one
					if ( empty( $event_data['creator']['name'] ) && ! empty( $parsed['organizer_name'] ) ) {
						$event_data['creator']['name'] = $parsed['organizer_name'];
					}
					if ( empty( $event_data['creator']['id'] ) && ! empty( $parsed['organizer_url'] ) ) {
						$event_data['creator']['id'] = $parsed['organizer_url'];
					}
					$norm_item = $this->normalize_event_details( $event_data );
					if ( empty( $norm_item['image_url'] ) ) {
						$norm_item['image_url']   = $event_image;
						$norm_item['placeholder'] = empty( $event_image );
					}
					$norm_item['is_fb_event'] = $is_fb_event;
					$all_events[]             = $norm_item;
				} else {
					$all_events[] = array(
						'id'             => sanitize_text_field( $event_id ?: md5( $parsed['url'] ) ),
						'is_fb_event'    => $is_fb_event,
						'name'           => sanitize_text_field( $parsed['name'] ?? '' ),
						'url'            => esc_url_raw( $parsed['url'] ?? '' ),
						'status'         => 'CONFIRMED',
						'start_local'    => sanitize_text_field( $parsed['start_local'] ?? '' ),
						'start_utc'      => sanitize_text_field( $parsed['start_local'] ?? '' ),
						'end_local'      => sanitize_text_field( $parsed['end_local'] ?? '' ),
						'end_utc'        => sanitize_text_field( $parsed['end_local'] ?? '' ),
						'timezone'       => '',
						'image_url'      => esc_url_raw( $event_image ),
						'is_online'      => false,
						'placeholder'    => empty( $event_image ),
						'venue_name'     => sanitize_text_field( $parsed['location'] ?? '' ),
						'venue_address'  => '',
						'venue_city'     => '',
						'organizer_name' => sanitize_text_field( $parsed['organizer_name'] ?? '' ),
						'organizer_url'  => esc_url_raw( $parsed['organizer_url'] ?? '' ),
						'category'       => '',
						'category_id'    => '',
						'tags'           => array(),
						'is_free'        => true,
						'is_sold_out'    => false,
						'min_price'      => 0,
						'currency'       => '',
						'currency_symbol'=> '',
					);
				}
			}
		}

		if ( empty( $all_events ) && ! empty( $errors ) ) {
			if ( ! empty( $meta['feed_id'] ) ) {
				IFEPRO_Feed_DB::instance()->log_action( $meta['feed_id'], 'fetch_ical', $raw_ical, '', 0, 'error', implode( ' | ', array_unique( $errors ) ) );
			}
			return new WP_Error( 'ifeprofeed_ical_error', implode( ' | ', array_unique( $errors ) ) );
		}

		$all_events = $this->apply_local_filters( $all_events, $meta );
		$all_events = $this->dedup( $all_events );
		$all_events = $this->sort_events( $all_events );

		$is_preview = ! empty( $meta['is_preview'] );
		// Enrich with already cached DB images without blocking synchronously for missing ones
		$all_events = $this->enrich_events_with_hq_images( $all_events, true );

		// Non-blocking: trigger background image batch fetch for FB events
		$feed_id = absint( $meta['feed_id'] ?? 0 );
		$this->trigger_bg_image_batch( $feed_id, $all_events );

		if ( ! empty( $meta['feed_id'] ) ) {
			IFEPRO_Feed_DB::instance()->log_action( $meta['feed_id'], 'fetch_ical', $raw_ical, '', count( $all_events ), 'success' );
		}

		return array(
			'events'   => $all_events,
			'has_more' => false,
			'cursor'   => '',
		);
	}

	// -------------------------------------------------------
	// iCal parser
	// -------------------------------------------------------

	private function parse_ical_feed( $ical_url ) {
		$ical_url = html_entity_decode( str_replace( array( 'webcal://', 'webcals://' ), array( 'http://', 'https://' ), trim( $ical_url ) ) );

		if ( ! wp_http_validate_url( $ical_url ) ) {
			return new WP_Error( 'ifeprofeed_ical_invalid_url', __( 'Invalid or unsafe iCal URL.', 'import-facebook-events' ) );
		}

		$response = wp_safe_remote_get(
			$ical_url,
			array(
				'timeout'     => 20,
				'redirection' => 5,
			)
		);

		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message */
			return new WP_Error( 'ifeprofeed_ical_http_error', sprintf( __( 'HTTP request error: %s', 'import-facebook-events' ), $response->get_error_message() ) );
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code */
			return new WP_Error( 'ifeprofeed_ical_http_error', sprintf( __( 'HTTP error code: %d', 'import-facebook-events' ), $code ) );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( empty( $body ) ) {
			return array();
		}

		$body = str_replace( array( "\r\n", "\r" ), "\n", $body );
		$body = preg_replace( "/\n[ \t]/", "", $body );

		$lines         = explode( "\n", $body );
		$events        = array();
		$current_event = null;
		$in_event      = false;

		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( empty( $line ) ) continue;

			if ( 'BEGIN:VEVENT' === $line ) {
				$current_event = array();
				$in_event      = true;
				continue;
			}

			if ( 'END:VEVENT' === $line ) {
				if ( $current_event ) {
					$events[] = $current_event;
				}
				$in_event      = false;
				$current_event = null;
				continue;
			}

			if ( $in_event ) {
				$parts = explode( ':', $line, 2 );
				if ( count( $parts ) < 2 ) {
					$parts = explode( ';', $line, 2 );
					if ( count( $parts ) >= 2 ) {
						$prop_parts = explode( ':', $parts[1], 2 );
						if ( count( $prop_parts ) >= 2 ) {
							$current_event[ $parts[0] ] = $prop_parts[1];
						}
					}
					continue;
				}
				$key_parts = explode( ';', $parts[0], 2 );
				$key       = trim( $key_parts[0] );
				$val       = trim( $parts[1] );
				
				if ( $key === 'ORGANIZER' && isset( $key_parts[1] ) ) {
					if ( preg_match( '/CN=([^;:]+)/', $key_parts[1], $m ) ) {
						$current_event['ORGANIZER_NAME'] = trim( $m[1] );
					}
				}

				if ( in_array( $key, array( 'ATTACH', 'IMAGE', 'X-WP-IMAGES-URL', 'X-IMAGE' ), true ) ) {
					if ( preg_match( '/https?:\/\/[^\s;\"]+\.(?:png|jpg|jpeg|gif|webp|svg)/i', $val, $img_m ) ) {
						$current_event['IMAGE_URL'] = $img_m[0];
					} elseif ( strpos( $line, 'FMTTYPE=image/' ) !== false || strpos( $line, 'image/' ) !== false ) {
						if ( preg_match( '/https?:\/\/[^\s;\"]+/i', $val, $img_m ) ) {
							$current_event['IMAGE_URL'] = $img_m[0];
						}
					} elseif ( preg_match( '/https?:\/\/[^\s;\"]+/i', $val, $img_m ) ) {
						$current_event['IMAGE_URL'] = $img_m[0];
					}
				}

				$current_event[ $key ] = $val;
			}
		}

		$normalized = array();
		foreach ( $events as $raw ) {
			$uid = $raw['UID'] ?? '';
			$url = $raw['URL'] ?? '';
			$id  = '';

			$is_fb_event = false;
			if ( ( ! empty( $url ) && strpos( $url, 'facebook.com/events/' ) !== false ) || ( ! empty( $uid ) && strpos( $uid, '@facebook' ) !== false ) ) {
				$is_fb_event = true;
				if ( preg_match( '/(\d+)/', $url, $matches ) ) {
					$id = $matches[1];
				} elseif ( preg_match( '/(\d+)/', $uid, $matches ) ) {
					$id = $matches[1];
				}
				if ( ! $url && $id ) {
					$url = 'https://www.facebook.com/events/' . $id . '/';
				}
			} else {
				$id = $uid ? md5( $uid ) : ( $url ? md5( $url ) : md5( ( $raw['SUMMARY'] ?? '' ) . ( $raw['DTSTART'] ?? '' ) ) );
			}

			$name        = $raw['SUMMARY'] ?? '';
			$name        = str_replace( array( '\\,', '\\;', '\\\\', '\\N', '\\n' ), array( ',', ';', '\\', "\n", "\n" ), $name );
			$description = $raw['DESCRIPTION'] ?? '';
			$description = str_replace( array( '\\,', '\\;', '\\\\', '\\N', '\\n' ), array( ',', ';', '\\', "\n", "\n" ), $description );
			$start_raw   = $raw['DTSTART'] ?? '';
			$end_raw     = $raw['DTEND']   ?? '';
			$location    = $raw['LOCATION'] ?? '';
			$location    = str_replace( array( '\\,', '\\;', '\\\\', '\\N', '\\n' ), array( ',', ';', '\\', "\n", "\n" ), $location );

			$organizer_name = $raw['ORGANIZER_NAME'] ?? '';
			$organizer_url  = '';
			if ( ! empty( $raw['ORGANIZER'] ) ) {
				$organizer_url = str_replace( 'MAILTO:', 'mailto:', $raw['ORGANIZER'] );
			}

			$image_url = $raw['IMAGE_URL'] ?? $raw['ATTACH'] ?? $raw['IMAGE'] ?? $raw['X-WP-IMAGES-URL'] ?? '';
			if ( $image_url && ! preg_match( '/^https?:\/\//i', $image_url ) ) {
				if ( preg_match( '/(https?:\/\/[^\s;"]+)/i', $image_url, $m_img ) ) {
					$image_url = $m_img[1];
				} else {
					$image_url = '';
				}
			}

			$normalized[] = array(
				'id'             => sanitize_text_field( (string) $id ),
				'is_fb_event'    => $is_fb_event,
				'name'           => sanitize_text_field( $name ),
				'url'            => esc_url_raw( $url ),
				'start_local'    => sanitize_text_field( $this->parse_ical_date( $start_raw ) ),
				'end_local'      => sanitize_text_field( $this->parse_ical_date( $end_raw ) ),
				'location'       => sanitize_text_field( $location ),
				'description'    => wp_kses_post( $description ),
				'organizer_name' => sanitize_text_field( $organizer_name ),
				'organizer_url'  => esc_url_raw( $organizer_url ),
				'image_url'      => esc_url_raw( $image_url ),
			);
		}

		return $normalized;
	}

	private function parse_ical_date( $date_str ) {
		$date_str = trim( $date_str );
		if ( ! $date_str ) return '';
		$date_str = str_replace( 'Z', '', $date_str );

		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})$/', $date_str, $m ) ) {
			return "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}";
		}
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $date_str, $m ) ) {
			return "{$m[1]}-{$m[2]}-{$m[3]} 00:00:00";
		}
		return $date_str;
	}

	// -------------------------------------------------------
	// Normalization helpers
	// -------------------------------------------------------

	public function normalize_raw_fb_event( $raw ) {
		$is_online = ! empty( $raw['is_online'] );
		return array(
			'id'              => sanitize_text_field( $raw['id']   ?? '' ),
			'name'            => sanitize_text_field( $raw['name'] ?? '' ),
			'url'             => esc_url_raw( $raw['url'] ?? ( $raw['id'] ? 'https://www.facebook.com/events/' . $raw['id'] . '/' : '' ) ),
			'status'          => 'CONFIRMED',
			'start_local'     => sanitize_text_field( $raw['start_time'] ?? '' ),
			'start_utc'       => sanitize_text_field( $raw['start_time'] ?? '' ),
			'end_local'       => sanitize_text_field( $raw['end_time'] ?? $raw['start_time'] ?? '' ),
			'end_utc'         => sanitize_text_field( $raw['end_time'] ?? $raw['start_time'] ?? '' ),
			'timezone'        => '',
			'image_url'       => esc_url_raw( $raw['cover'] ?? '' ),
			'is_online'       => $is_online,
			'venue_name'      => sanitize_text_field( $raw['place']['name'] ?? ( $is_online ? 'Online Event' : '' ) ),
			'venue_address'   => '',
			'venue_city'      => sanitize_text_field( $raw['place']['city'] ?? '' ),
			'venue_lat'       => sanitize_text_field( $raw['place']['latitude'] ?? '' ),
			'venue_lng'       => sanitize_text_field( $raw['place']['longitude'] ?? '' ),
			'organizer_name'  => sanitize_text_field( $raw['organizer']     ?? '' ),
			'organizer_url'   => esc_url_raw( $raw['organizer_url'] ?? '' ),
			'category'        => '',
			'category_id'     => '',
			'tags'            => array(),
			'is_free'         => true,
			'is_sold_out'     => false,
			'min_price'       => 0,
			'currency'        => '',
			'currency_symbol' => '',
		);
	}

	public function normalize_event_details( $raw ) {
		return array(
			'id'              => sanitize_text_field( $raw['id']   ?? '' ),
			'name'            => sanitize_text_field( $raw['name'] ?? '' ),
			'url'             => esc_url_raw( $raw['id'] ? 'https://www.facebook.com/events/' . $raw['id'] . '/' : '' ),
			'status'          => 'CONFIRMED',
			'start_local'     => sanitize_text_field( $raw['start_date'] ?? '' ),
			'start_utc'       => sanitize_text_field( $raw['start_date'] ?? '' ),
			'end_local'       => sanitize_text_field( $raw['end_date'] ?? $raw['start_date'] ?? '' ),
			'end_utc'         => sanitize_text_field( $raw['end_date'] ?? $raw['start_date'] ?? '' ),
			'timezone'        => '',
			'image_url'       => esc_url_raw( $raw['cover_image'] ?? '' ),
			'is_online'       => ! empty( $raw['is_online'] ) || ( empty( $raw['place']['name'] ) && empty( $raw['place']['address'] ) ) || ( stripos( $raw['place']['name'] ?? '', 'online' ) !== false ) || ( mb_strpos( mb_strtolower( $raw['place']['name'] ?? '', 'UTF-8' ), 'ઓનલાઇન' ) !== false ),
			'venue_name'      => sanitize_text_field( $raw['place']['name']    ?? '' ),
			'venue_address'   => sanitize_text_field( $raw['place']['address'] ?? '' ),
			'venue_city'      => '',
			'venue_lat'       => sanitize_text_field( $raw['place']['lat']     ?? '' ),
			'venue_lng'       => sanitize_text_field( $raw['place']['lng']     ?? '' ),
			'organizer_name'  => sanitize_text_field( $raw['creator']['name'] ?? '' ),
			'organizer_url'   => ( ! empty( $raw['creator']['id'] ) ) ? esc_url_raw( preg_match( '/^(http|mailto)/i', $raw['creator']['id'] ) ? $raw['creator']['id'] : 'https://www.facebook.com/' . $raw['creator']['id'] ) : '',
			'category'        => '',
			'category_id'     => '',
			'tags'            => array(),
			'is_free'         => true,
			'is_sold_out'     => false,
			'min_price'       => 0,
			'currency'        => '',
			'currency_symbol' => '',
		);
	}

	// -------------------------------------------------------
	// HQ image enrichment (used in preview + on-demand)
	// -------------------------------------------------------

	public function enrich_events_with_hq_images( $events, $is_preview = false ) {
		$db = IFEPRO_Feed_DB::instance();

		foreach ( $events as &$event ) {
			$event_id = $this->extract_base_event_id( $event );
			if ( empty( $event_id ) ) continue;

			// 1. DB cache (persists across transient clears)
			$hq = $db->get_image( $event_id );
			if ( $hq ) {
				$event['image_url'] = $hq;
			}

			// 2. Per-event transient cache
			$cache_key     = 'ifepro_event_details_' . $event_id;
			$event_details = get_transient( $cache_key );

			if ( $event_details ) {
				if ( ! empty( $event_details['cover_image'] ) ) {
					$db->save_image( $event_id, $event_details['cover_image'] );
					$event['image_url'] = $event_details['cover_image'];
				}
				if ( ! empty( $event_details['place']['lat'] ) ) {
					$event['venue_lat'] = $event_details['place']['lat'];
				}
				if ( ! empty( $event_details['place']['lng'] ) ) {
					$event['venue_lng'] = $event_details['place']['lng'];
				}
				if ( ! empty( $event_details['place']['address'] ) ) {
					$event['venue_address'] = $event_details['place']['address'];
				}
				if ( isset( $event_details['is_online'] ) ) {
					$event['is_online'] = $event_details['is_online'];
				}
				if ( ! empty( $event_details['place']['name'] ) ) {
					$event['venue_name'] = $event_details['place']['name'];
				}
				continue;
			}

			// Preview: skip live fetch, use blur placeholder
			if ( $is_preview ) continue;

			// Live: fetch now (only hits if DB + transient both miss)
			if ( false === $event_details ) {
				try {
					$event_details = $this->getEventById( $event_id );
					if ( ! empty( $event_details['name'] ) ) {
						set_transient( $cache_key, $event_details, DAY_IN_SECONDS );
					}
				} catch ( \Exception $e ) {
					$event_details = false;
				}
			}

			if ( $event_details ) {
				if ( ! empty( $event_details['cover_image'] ) ) {
					$db->save_image( $event_id, $event_details['cover_image'] );
					$event['image_url'] = $event_details['cover_image'];
				}
				if ( ! empty( $event_details['place']['lat'] ) ) {
					$event['venue_lat'] = $event_details['place']['lat'];
				}
				if ( ! empty( $event_details['place']['lng'] ) ) {
					$event['venue_lng'] = $event_details['place']['lng'];
				}
				if ( ! empty( $event_details['place']['address'] ) ) {
					$event['venue_address'] = $event_details['place']['address'];
				}
				if ( isset( $event_details['is_online'] ) ) {
					$event['is_online'] = $event_details['is_online'];
				}
				if ( ! empty( $event_details['place']['name'] ) ) {
					$event['venue_name'] = $event_details['place']['name'];
				}
			}
		}
		unset( $event );

		return $events;
	}

	// -------------------------------------------------------
	// Facebook scraping / GraphQL
	// -------------------------------------------------------

	public function getEventById( string $eventId ): array {
		$eventId = sanitize_text_field( $eventId );
		if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $eventId ) ) {
			throw new \RuntimeException( 'Invalid Facebook event ID' );
		}

		// Try GraphQL first (faster, less IP-ban risk).
		$graphql_url = 'https://www.facebook.com/api/graphql/';
		$payload     = array(
			'variables' => wp_json_encode( array( 'eventID' => $eventId, 'isCrawler' => false, 'scale' => 1 ) ),
			'doc_id'    => '33843234555263685',
		);

		$gql_response = wp_safe_remote_post(
			$graphql_url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'User-Agent'   => 'Mozilla/5.0',
				),
				'body'    => $payload,
			)
		);
		$httpCode = ! is_wp_error( $gql_response ) ? wp_remote_retrieve_response_code( $gql_response ) : 0;
		$response = ! is_wp_error( $gql_response ) ? wp_remote_retrieve_body( $gql_response ) : '';

		if ( 200 === $httpCode && $response ) {
			$lines = explode( "\n", trim( $response ) );
			$data  = json_decode( $lines[0], true );
			$event = $data['data']['event'] ?? null;

			if ( $event && ! empty( $event['name'] ) ) {
				$start_ts        = $event['current_start_timestamp'] ?? $event['start_timestamp'] ?? null;
				$end_ts          = $event['end_timestamp']           ?? $event['current_end_timestamp'] ?? null;
				$event_place     = $event['event_place']             ?? null;
				$cover_media     = $event['cover_media_renderer']    ?? array();
				$cover_image_url = $this->extract_cover_image( $cover_media );

				$is_online = ! empty( $event['is_online'] ) || ! empty( $event['is_online_or_detected_online'] );
				if ( ! $is_online && ! empty( $event_place['name'] ) ) {
					$lower_name = mb_strtolower( $event_place['name'], 'UTF-8' );
					if ( false !== strpos( $lower_name, 'online' ) || false !== strpos( $lower_name, 'ઓનલાઇન' ) ) {
						$is_online = true;
					}
				}

				return array(
					'id'          => $eventId,
					'name'        => sanitize_text_field( (string) $event['name'] ),
					'start_date'  => $start_ts ? gmdate( 'Y-m-d H:i:s', (int) $start_ts ) : null,
					'end_date'    => $end_ts ? gmdate( 'Y-m-d H:i:s', (int) $end_ts ) : null,
					'description' => null,
					'cover_image' => $cover_image_url ? esc_url_raw( $cover_image_url ) : null,
					'is_online'   => $is_online,
					'place'       => array(
						'name'    => isset( $event_place['name'] ) ? sanitize_text_field( (string) $event_place['name'] ) : ( isset( $event_place['contextual_name'] ) ? sanitize_text_field( (string) $event_place['contextual_name'] ) : null ),
						'address' => isset( $event_place['contextual_name'] ) ? sanitize_text_field( (string) $event_place['contextual_name'] ) : null,
						'lat'     => $event_place['location']['latitude'] ?? null,
						'lng'     => $event_place['location']['longitude'] ?? null,
					),
					'creator'     => array( 'id' => null, 'name' => null ),
				);
			}
		}

		// Fallback: HTML scraping via WordPress HTTP API with browser headers.
		$url          = 'https://www.facebook.com/events/' . rawurlencode( $eventId ) . '/?locale=en_US';
		$html_res     = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 5,
				'headers'     => array(
					'Accept'                    => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
					'Accept-Language'           => 'en-US,en;q=0.9',
					'Sec-Fetch-Dest'            => 'document',
					'Sec-Fetch-Mode'            => 'navigate',
					'Sec-Fetch-Site'            => 'none',
					'Sec-Fetch-User'            => '?1',
					'Upgrade-Insecure-Requests' => '1',
					'User-Agent'                => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
				),
			)
		);
		$code = ! is_wp_error( $html_res ) ? wp_remote_retrieve_response_code( $html_res ) : 0;
		$html = ! is_wp_error( $html_res ) ? wp_remote_retrieve_body( $html_res ) : '';

		if ( ! $html || 200 !== $code ) {
			throw new \RuntimeException( esc_html( "HTTP Error {$code} when fetching Facebook event {$eventId}" ) );
		}

		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( $html );
		libxml_clear_errors();

		$scripts    = ( new \DOMXPath( $dom ) )->query( '//script[@type="application/json"]' );
		$cover_data = null;
		$hosts_data = null;

		foreach ( $scripts as $script ) {
			$text = $script->textContent;
			if ( $cover_data === null && strpos( $text, 'cover_media_renderer' ) !== false ) {
				$decoded = json_decode( $text, true );
				if ( json_last_error() === JSON_ERROR_NONE ) $cover_data = $decoded;
			}
			if ( $hosts_data === null && strpos( $text, 'event_creator' ) !== false ) {
				$decoded = json_decode( $text, true );
				if ( json_last_error() === JSON_ERROR_NONE ) $hosts_data = $decoded;
			}
			if ( $cover_data !== null && $hosts_data !== null ) break;
		}

		$creator       = $this->findKey( $hosts_data ?? [], 'event_creator' );
		$event_place   = $this->findKey( $hosts_data ?? [], 'event_place' );
		$one_line_addr = $this->findKey( $hosts_data ?? [], 'one_line_address' );
		$description   = $this->findKey( $hosts_data ?? [], 'event_description' );
		$cover_media   = $this->findKey( $cover_data ?? [], 'cover_media_renderer' );
		$start_ts      = $this->findKey( $cover_data ?? [], 'current_start_timestamp' ) ?? $this->findKey( $cover_data ?? [], 'start_timestamp' );
		$end_ts        = $this->findKey( $cover_data ?? [], 'end_timestamp' )           ?? $this->findKey( $cover_data ?? [], 'current_end_timestamp' );

		$cover_image_url = $this->extract_cover_image( $cover_media ?? [] );
		if ( empty( $cover_image_url ) ) {
			if ( preg_match( '/<meta property="og:image" content="([^"]+)"/i', $html, $m_og ) ) {
				$cover_image_url = html_entity_decode( $m_og[1] );
			}
		}

		$is_online = false;
		if ( ! empty( $event_place['name'] ) ) {
			$lower_name = mb_strtolower( $event_place['name'], 'UTF-8' );
			if ( strpos( $lower_name, 'online' ) !== false || strpos( $lower_name, 'ઓનલાઇન' ) !== false ) {
				$is_online = true;
			}
		}

		return array(
			'id'          => $eventId,
			'name'        => sanitize_text_field( (string) ( $this->findKey( $cover_data ?? array(), 'name' ) ?? '' ) ),
			'start_date'  => $start_ts ? gmdate( 'Y-m-d H:i:s', (int) $start_ts ) : null,
			'end_date'    => $end_ts ? gmdate( 'Y-m-d H:i:s', (int) $end_ts ) : null,
			'description' => isset( $description['text'] ) ? wp_kses_post( (string) $description['text'] ) : null,
			'cover_image' => $cover_image_url ? esc_url_raw( $cover_image_url ) : null,
			'is_online'   => $is_online,
			'place'       => array(
				'name'    => sanitize_text_field( (string) ( $event_place['name'] ?? $event_place['contextual_name'] ?? '' ) ) ?: null,
				'address' => isset( $one_line_addr ) ? sanitize_text_field( (string) $one_line_addr ) : null,
				'lat'     => $event_place['location']['latitude'] ?? null,
				'lng'     => $event_place['location']['longitude'] ?? null,
			),
			'creator'     => array(
				'id'   => isset( $creator['id'] ) ? sanitize_text_field( (string) $creator['id'] ) : null,
				'name' => isset( $creator['name'] ) ? sanitize_text_field( (string) $creator['name'] ) : null,
			),
		);
	}

	/**
	 * Extract cover image URL from cover_media_renderer — tries photo, video thumbnail.
	 */
	private function extract_cover_image( array $cover_media ): ?string {
		$event_iurl = '';

		// 1. Check for standard image cover
		$cover_photo = $this->findKey( $cover_media, 'full_image' );
		if ( ! empty( $cover_photo['uri'] ) ) {
			$event_iurl = $cover_photo['uri'];
		}

		// 2. Check for video cover (preferred_thumbnail)
		if ( empty( $event_iurl ) ) {
			$preferred_thumbnail = $this->findKey( $cover_media, 'preferred_thumbnail' );
			$thumbnail_image     = $this->findKey( $preferred_thumbnail ?? array(), 'image' );
			if ( ! empty( $thumbnail_image['uri'] ) ) {
				$event_iurl = $thumbnail_image['uri'];
			}
		}

		// 3. Fallback: check for cover_video -> image
		if ( empty( $event_iurl ) ) {
			$cover_video     = $this->findKey( $cover_media, 'cover_video' );
			$thumbnail_image = $this->findKey( $cover_video ?? array(), 'image' );
			if ( ! empty( $thumbnail_image['uri'] ) ) {
				$event_iurl = $thumbnail_image['uri'];
			}
		}

		// 4. Fallback: check photo node
		if ( empty( $event_iurl ) ) {
			$photo = $this->findKey( $cover_media, 'photo' );
			if ( ! empty( $photo['image']['uri'] ) ) {
				$event_iurl = $photo['image']['uri'];
			}
		}

		return ! empty( $event_iurl ) ? $event_iurl : null;
	}

	// -------------------------------------------------------
	// Filters, sorting, dedup
	// -------------------------------------------------------

	public function apply_local_filters( $events, $meta ) {
		// Remove events that have no title (usually private or restricted events)
		$events = array_filter( $events, fn( $e ) => ! empty( $e['name'] ) );

		if ( ! empty( $meta['hide_online'] ) ) {
			$events = array_filter( $events, fn( $e ) => ! $e['is_online'] );
		}

		if ( ! empty( $meta['time_filter'] ) && 'all' !== $meta['time_filter'] ) {
			$filter       = $meta['time_filter'];
			$now          = time();
			$today_end    = strtotime( 'tomorrow' ) - 1;
			$custom_start = ! empty( $meta['start_date'] ) ? strtotime( $meta['start_date'] ) : 0;
			$custom_end   = ! empty( $meta['end_date'] )   ? strtotime( $meta['end_date'] . ' 23:59:59' ) : 2147483647;
			if ( false === $custom_start ) $custom_start = 0;
			if ( false === $custom_end )   $custom_end   = 2147483647;

			$events = array_filter( $events, function( $e ) use ( $filter, $now, $today_end, $custom_start, $custom_end ) {
				$start_ts = strtotime( $e['start_local'] );
				$end_ts   = ! empty( $e['end_local'] ) ? strtotime( $e['end_local'] ) : $start_ts;
				if ( ! $end_ts ) return true;

				switch ( $filter ) {
					case 'today':           return ( $end_ts >= $now && $start_ts <= $today_end );
					case 'upcoming_week':   return ( $end_ts >= $now && $start_ts <= $now + 7  * DAY_IN_SECONDS );
					case 'upcoming_15_days':return ( $end_ts >= $now && $start_ts <= $now + 15 * DAY_IN_SECONDS );
					case 'upcoming_month':  return ( $end_ts >= $now && $start_ts <= $now + 30 * DAY_IN_SECONDS );
					case 'current_future':  return $end_ts >= $now;
					case 'custom':          return ( $end_ts >= $now && $start_ts <= $custom_end );
					default:                return $end_ts >= $now;
				}
			} );
		}

		return array_values( $events );
	}

	public function dedup( $events ) {
		$unique = array();
		$seen   = array();

		foreach ( $events as $event ) {
			$id = (string) ( $event['id'] ?? '' );

			if ( $id !== '' ) {
				if ( isset( $seen[ 'id:' . $id ] ) ) continue;
				$seen[ 'id:' . $id ] = true;
			}

			$name  = $event['name']        ?? '';
			$start = $event['start_local'] ?? '';
			// We no longer dedup by name + time, so that parent and child events (which have unique IDs but same name/time) are all imported.
			/*
			if ( $name !== '' && $start !== '' ) {
				$time      = substr( $start, 0, 16 );
				$norm_name = preg_replace( '/[^\p{L}\p{N}]/u', '', mb_strtolower( $name, 'UTF-8' ) );
				$key       = 'name_time:' . $norm_name . '_' . $time;
				if ( isset( $seen[ $key ] ) ) continue;
				$seen[ $key ] = true;
			}
			*/

			if ( $id === '' && ( $name === '' || $start === '' ) ) {
				// phpcs:disable
				$raw_key = 'raw:' . md5( wp_json_encode( $event ) );
				// phpcs:enable
				if ( isset( $seen[ $raw_key ] ) ) continue;
				$seen[ $raw_key ] = true;
			}

			$unique[] = $event;
		}

		return $unique;
	}

	public function sort_events( $events ) {
		usort( $events, function( $a, $b ) {
			$at = $a['start_local'] ? strtotime( $a['start_local'] ) : 0;
			$bt = $b['start_local'] ? strtotime( $b['start_local'] ) : 0;
			if ( $at === $bt ) return strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) );
			if ( 0 === $at ) return 1;
			if ( 0 === $bt ) return -1;
			return $at <=> $bt;
		} );
		return array_values( $events );
	}

	private function findKey( array $arr, string $key ) {
		if ( array_key_exists( $key, $arr ) ) return $arr[ $key ];
		foreach ( $arr as $v ) {
			if ( is_array( $v ) ) {
				$result = $this->findKey( $v, $key );
				if ( $result !== null ) return $result;
			}
		}
		return null;
	}

	private function schedule_background_sync( $feed_id, $cursor, $delay = 5 ) {
		$args = array( (int) $feed_id, (string) $cursor );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'ifeprofeed_background_sync', $args, 'ifeprofeed', false, time() + $delay );
		} else {
			wp_schedule_single_event( time() + $delay, 'ifeprofeed_background_sync', $args );
		}
	}

	public function extract_page_id( $page_url ) {
		$page_url = trim( $page_url );
		if ( ! $page_url ) return '';
		if ( strpos( $page_url, 'facebook.com' ) !== false ) {
			// phpcs:disable
			$parsed = wp_parse_url( $page_url );
			// phpcs:enable
			$path   = trim( $parsed['path'] ?? '', '/' );

			// Handle profile.php?id=XXXX (new Facebook page URL format).
			if ( 'profile.php' === $path && ! empty( $parsed['query'] ) ) {
				parse_str( $parsed['query'], $query_params );
				if ( ! empty( $query_params['id'] ) ) {
					return sanitize_text_field( $query_params['id'] );
				}
			}

			$parts  = explode( '/', $path );
			if ( 'pages' === $parts[0] && isset( $parts[2] ) ) {
				return sanitize_text_field( $parts[2] );
			}
			
			// Handle /people/Name/ID, /people/ID, /profile/ID, /groups/ID, /events/ID
			if ( in_array( $parts[0], array( 'people', 'profile', 'groups', 'events' ), true ) ) {
				if ( isset( $parts[2] ) && ctype_digit( $parts[2] ) ) {
					return sanitize_text_field( $parts[2] );
				}
				if ( isset( $parts[1] ) && ctype_digit( $parts[1] ) ) {
					return sanitize_text_field( $parts[1] );
				}
				if ( isset( $parts[2] ) && ! empty( $parts[2] ) ) {
					return sanitize_text_field( $parts[2] );
				}
				if ( isset( $parts[1] ) && ! empty( $parts[1] ) ) {
					return sanitize_text_field( $parts[1] );
				}
			}
			
			return sanitize_text_field( $parts[0] );
		}
		return sanitize_text_field( $page_url );
	}

	private function extract_base_event_id( $event ) {
		$event_id = (string) ( $event['id']  ?? '' );
		$url      = (string) ( $event['url'] ?? '' );
		if ( preg_match( '/events\/(\d+)/', $url, $matches ) ) {
			return $matches[1];
		}
		return $event_id;
	}

	// -------------------------------------------------------
	// Feed meta
	// -------------------------------------------------------
	public function get_feed_meta( $feed_id ) {
		$time_filter     = get_post_meta( $feed_id, '_ifeprofeed_time_filter',    true ) ?: 'current_future';
		$register_label  = get_post_meta( $feed_id, '_ifeprofeed_register_label', true ) ?: __( 'View Event', 'import-facebook-events' );

		$allowed_sources = apply_filters( 'ifeprofeed_allowed_sources', array( 'event_ids', 'ical_url' ) );
		$source_type     = get_post_meta( $feed_id, '_ifeprofeed_source_type', true );
		if ( empty( $source_type ) ) {
			$source_type = in_array( 'page_id', $allowed_sources, true ) ? 'page_id' : 'event_ids';
		}
		if ( ! in_array( $source_type, $allowed_sources, true ) ) {
			$source_type = 'event_ids';
		}

		$allowed_layouts = apply_filters( 'ifeprofeed_allowed_layouts', array( 'card-grid', 'list' ) );
		$layout          = get_post_meta( $feed_id, '_ifeprofeed_layout', true ) ?: 'card-grid';
		if ( ! in_array( $layout, $allowed_layouts, true ) ) {
			$layout = 'card-grid';
		}

		return array(
			'source_type'     => $source_type,
			'page_id'         => get_post_meta( $feed_id, '_ifeprofeed_page_id',        true ),
			'group_id'        => get_post_meta( $feed_id, '_ifeprofeed_group_id',       true ),
			'event_ids'       => get_post_meta( $feed_id, '_ifeprofeed_event_ids',       true ),
			'ical_url'        => get_post_meta( $feed_id, '_ifeprofeed_ical_url',        true ),
			'time_filter'     => $time_filter,
			'start_date'      => get_post_meta( $feed_id, '_ifeprofeed_start_date',      true ),
			'end_date'        => get_post_meta( $feed_id, '_ifeprofeed_end_date',        true ),
			'category_id'     => '',
			'tag_query'       => '',
			'tags_filter'     => '',
			'hide_online'     => get_post_meta( $feed_id, '_ifeprofeed_hide_online',     true ),
			'layout'          => $layout,
			'columns'         => absint( get_post_meta( $feed_id, '_ifeprofeed_columns', true ) ?: 3 ),
			'show_image'      => get_post_meta( $feed_id, '_ifeprofeed_show_image',      true ) !== '0',
			'show_date'       => get_post_meta( $feed_id, '_ifeprofeed_show_date',       true ) !== '0',
			'show_venue'      => get_post_meta( $feed_id, '_ifeprofeed_show_venue',      true ) !== '0',
			'show_organizer'  => get_post_meta( $feed_id, '_ifeprofeed_show_organizer',  true ),
			'show_price'      => get_post_meta( $feed_id, '_ifeprofeed_show_price',      true ) !== '0',
			'show_category'   => false,
			'show_tags'       => false,
			'show_ticket_btn' => get_post_meta( $feed_id, '_ifeprofeed_show_ticket_btn', true ) !== '0',
			'ticket_style'    => 'link',
			'free_label'      => __( 'Free', 'import-facebook-events' ),
			'paid_label'      => __( 'Paid', 'import-facebook-events' ),
			'register_label'  => $register_label,
			'pagination_type' => get_post_meta( $feed_id, '_ifeprofeed_pagination_type', true ) ?: 'ajax',
			'per_page'        => absint( get_post_meta( $feed_id, '_ifeprofeed_per_page', true ) ?: 12 ),
			'cache_duration'  => absint( get_post_meta( $feed_id, '_ifeprofeed_cache_duration', true ) ?: 1440 ),
			'auto_refresh'    => get_post_meta( $feed_id, '_ifeprofeed_auto_refresh',    true ),
			'custom_css'      => get_post_meta( $feed_id, '_ifeprofeed_custom_css',      true ),
		);
	}
}
