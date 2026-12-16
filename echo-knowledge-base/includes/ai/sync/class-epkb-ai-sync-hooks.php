<?php if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps the AI provider in step with WordPress content so AI Chat and AI Search answer from what is currently public.
 *
 * Provider calls take seconds, so the request that changes a post only updates training rows and schedules a WP-Cron event:
 * - a trashed or deleted post has its synced rows marked 'removing'; the cron worker deletes the provider files and marks the rows skipped
 * - auto-sync, registered only when AI Features Pro calls enable_auto_sync(), follows saved posts in the collections that have auto-sync on:
 *   a post that is no longer public leaves the provider the same way, and a public post has its rows marked as waiting for sync;
 *   the auto-sync cron worker sends the waiting rows of those collections in batches
 */
class EPKB_AI_Sync_Hooks {

	const CRON_HOOK = 'epkb_do_remove_training_files_cron_event';
	const AUTO_SYNC_CRON_HOOK = 'epkb_do_auto_sync_cron_event';
	const AUTO_SYNC_LOCK = 'epkb_ai_auto_sync_lock';
	const AUTO_SYNC_RUN_SECONDS = 20;
	const BATCH_SIZE = 20;
	const MAX_RETRIES = 3;

	private static $is_auto_sync_available = false;

	public static function init() {
		// both hooks fire after the change, so the cron worker never sees the post as still published
		add_action( 'trashed_post', array( __CLASS__, 'queue_provider_file_removal' ) );
		add_action( 'deleted_post', array( __CLASS__, 'queue_provider_file_removal' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'remove_provider_files' ) );
	}

	/**
	 * Register the auto-sync hooks. Called by AI Features Pro, so a site without it has no hook on post save and no auto-sync worker.
	 */
	public static function enable_auto_sync() {
		self::$is_auto_sync_available = true;
		add_action( 'transition_post_status', array( __CLASS__, 'on_post_status_change' ), 10, 3 );
		add_action( self::AUTO_SYNC_CRON_HOOK, array( __CLASS__, 'auto_sync_pending_rows' ) );
		// rows keep waiting after a bad API key or exceeded quota; saving the AI settings is the moment to try again right away
		add_action( 'eckb_ai_config_updated', array( __CLASS__, 'schedule_auto_sync' ), 10, 0 );
	}

	/**
	 * Whether auto-sync can run on this site
	 *
	 * @return bool
	 */
	public static function is_auto_sync_available() {
		return self::$is_auto_sync_available;
	}

	/**
	 * Mark the synced training rows of a trashed, deleted or no longer public post for provider file removal and schedule the cron worker
	 *
	 * @param int $post_id
	 * @param array $collection_ids Limit to these collections; all collections when empty (trashed and deleted posts)
	 */
	public static function queue_provider_file_removal( $post_id, $collection_ids = array() ) {

		// without collections there is no training data at all, and on sites that never set up AI not even the table
		if ( empty( get_option( EPKB_AI_Training_Data_Config_Specs::OPTION_NAME ) ) ) {
			return;
		}

		// one UPDATE; revisions, menu items and never-synced posts match no rows and schedule nothing
		$marked_rows = ( new EPKB_AI_Training_Data_DB() )->mark_post_as_removing( $post_id, $collection_ids );
		if ( $marked_rows > 0 ) {
			wp_schedule_single_event( time(), self::CRON_HOOK );
		}
	}

	/**
	 * Cron worker: delete provider files of rows marked 'removing' and mark the rows skipped
	 */
	public static function remove_provider_files() {

		$training_data_db = new EPKB_AI_Training_Data_DB();
		$rows = $training_data_db->get_rows_pending_removal( self::MAX_RETRIES, self::BATCH_SIZE + 1 );
		if ( empty( $rows ) ) {
			return;
		}

		$had_error = false;
		foreach ( array_slice( $rows, 0, self::BATCH_SIZE ) as $row ) {

			// post gone or trashed: provider file deleted, row marked skipped with file_id cleared
			$result = EPKB_AI_Utilities::skip_training_row_if_source_unavailable( $row, $training_data_db );
			if ( is_wp_error( $result ) ) {
				// row stays 'removing'; after MAX_RETRIES the Training Data reconcile or Sync removes the file
				$had_error = true;
				$training_data_db->update_training_data( $row->id, array( 'retry_count' => $row->retry_count + 1 ) );
				EPKB_AI_Log::add_log( $result, array( 'training_data_id' => $row->id, 'item_id' => $row->item_id, 'context' => 'remove_provider_files' ) );
				continue;
			}

			// post was restored before the worker ran: keep the provider file and let the user or auto-sync re-sync
			if ( $result === '' ) {
				$training_data_db->update_training_data( $row->id, array( 'status' => 'outdated', 'error_code' => null, 'error_message' => null ) );
				self::schedule_auto_sync();
			}
		}

		if ( $had_error || count( $rows ) > self::BATCH_SIZE ) {
			wp_schedule_single_event( time() + ( $had_error ? 5 * MINUTE_IN_SECONDS : 5 ), self::CRON_HOOK );
		}
	}

	/**
	 * A saved post either leaves the AI provider (no longer public) or is queued for auto-sync, in the collections that have auto-sync on
	 *
	 * @param string $new_status
	 * @param string $old_status
	 * @param WP_Post $post
	 */
	public static function on_post_status_change( $new_status, $old_status, $post ) {

		// trash is handled by trashed_post; a revision never holds training data; a site with no auto-sync collection behaves as it did before auto-sync
		$auto_sync_collections = EPKB_AI_Training_Data_Config_Specs::get_auto_sync_collections();
		if ( $new_status === 'trash' || $post->post_type === 'revision' || empty( $auto_sync_collections ) ) {
			return;
		}

		// draft, private, password-protected: the AI must stop answering from the post. Only a post that was public can have provider files.
		if ( is_wp_error( EPKB_AI_Utilities::is_post_eligible_for_ai_training( $post ) ) ) {
			if ( in_array( $old_status, array( 'publish', 'private' ), true ) ) {
				self::queue_provider_file_removal( $post->ID, array_keys( $auto_sync_collections ) );
			}
			return;
		}

		// the auto-sync worker sends rows that wait for sync, so the saved post's rows join them
		$training_data_db = new EPKB_AI_Training_Data_DB();
		$post_rows = $training_data_db->get_rows_by_post_id( $post->ID, array_keys( $auto_sync_collections ) );
		foreach ( $post_rows as $post_row ) {

			// a row skipped while the post was not public (or had no content) would otherwise stay out of the AI unnoticed
			if ( $post_row->status === 'skipped' ) {
				$training_data_db->update_training_data( $post_row->id, array( 'status' => 'pending', 'error_code' => null, 'error_message' => null ) );

			// synced or failed rows, a row that is uploading right now, and a row whose provider file was about to be removed while the post was not public
			} else if ( in_array( $post_row->status, array( 'added', 'updated', 'error', 'adding', 'removing' ), true ) ) {
				$training_data_db->update_training_data( $post_row->id, array( 'status' => 'outdated', 'retry_count' => 0 ) );
			}
		}

		// a post that just became public joins the auto-add collections that already hold its post type; editing a public post never adds it,
		// so a post the admin removed from a collection stays out. Notes are created inside one collection by their own controller.
		if ( $new_status !== $old_status && $post->post_type !== EPKB_AI_Utilities::AI_PRO_NOTES_POST_TYPE ) {
			foreach ( array_diff( $training_data_db->get_collection_ids_by_type( $post->post_type ), wp_list_pluck( $post_rows, 'collection_id' ) ) as $collection_id ) {
				if ( isset( $auto_sync_collections[ $collection_id ] ) && $auto_sync_collections[ $collection_id ]['ai_training_data_auto_add'] === 'on' ) {
					$training_data_db->insert_pending_post( $collection_id, $post );
				}
			}
		}

		if ( ! empty( $post_rows ) ) {
			self::schedule_auto_sync();
		}
	}

	/**
	 * Schedule the auto-sync cron worker. WP-Cron ignores an identical event that is already queued, so any number of saves end up as one run.
	 *
	 * @param int $delay Seconds; the default lets page builders finish saving the post
	 */
	public static function schedule_auto_sync( $delay = 10 ) {
		if ( ! empty( EPKB_AI_Training_Data_Config_Specs::get_auto_sync_collections() ) ) {
			wp_schedule_single_event( time() + $delay, self::AUTO_SYNC_CRON_HOOK );
		}
	}

	/**
	 * Cron worker: send the rows waiting for sync (the Pending tab) in collections that have auto-sync on, a batch per run
	 */
	public static function auto_sync_pending_rows() {

		$collection_ids = array_keys( EPKB_AI_Training_Data_Config_Specs::get_auto_sync_collections() );
		if ( empty( $collection_ids ) ) {
			return;
		}

		// a manual sync, a Validate & Fix or a slow earlier run of this worker may be working on the same rows and provider files
		if ( EPKB_AI_Sync_Job_Manager::is_job_in_progress() || get_transient( self::AUTO_SYNC_LOCK ) ) {
			self::schedule_auto_sync( MINUTE_IN_SECONDS );
			return;
		}
		set_transient( self::AUTO_SYNC_LOCK, 1, 5 * MINUTE_IN_SECONDS );

		// safety net: if this run is cut off (timeout, memory limit), the lock is released and a later run continues
		register_shutdown_function( 'delete_transient', self::AUTO_SYNC_LOCK );
		self::schedule_auto_sync( 5 * MINUTE_IN_SECONDS );

		// rows a cut-off run of this worker left as 'adding' wait again, a limited number of times
		$training_data_db = new EPKB_AI_Training_Data_DB();
		$training_data_db->requeue_interrupted_rows( $collection_ids, self::MAX_RETRIES );

		$sync_manager = new EPKB_AI_Sync_Manager();
		$next_run_delay = 5;
		$deadline = time() + self::AUTO_SYNC_RUN_SECONDS;
		foreach ( $training_data_db->get_rows_pending_sync( $collection_ids, self::BATCH_SIZE ) as $row ) {

			// uploads take seconds each, so a run stops well before a server timeout could cut it off; the next run continues
			if ( time() > $deadline ) {
				break;
			}

			// the batch was read before the earlier uploads: a row the admin removed since is gone,
			// and a row its post's hook queued for removal is left to the removal worker
			$row = $training_data_db->get_training_data_row_by_id( $row->id );
			if ( empty( $row->status ) || ! in_array( $row->status, array( 'pending', 'outdated' ), true ) ) {
				continue;
			}

			// the row leaves the waiting rows before the upload: a row that cuts the run off is then not first in line again,
			// and a post saved, unpublished or trashed during the upload shows as a changed status afterwards
			$training_data_db->update_training_data( $row->id, array( 'status' => 'adding' ) );
			$post_id = absint( $row->item_id );

			try {
				$result = $sync_manager->sync_post( $post_id, $row->type, $row->collection_id );
			} catch ( Exception $e ) {
				$result = new WP_Error( 'sync_exception', $e->getMessage() );
			} catch ( Throwable $e ) {	// PHP 7+ errors, e.g. a TypeError in a content filter
				$result = new WP_Error( 'sync_exception', $e->getMessage() );
			}

			// the post was saved, unpublished, trashed or deleted during the upload: its hook already set the row's next status, which must survive
			$current_row = $training_data_db->get_training_data_row_by_id( $row->id );
			$is_changed = ! isset( $current_row->status ) || $current_row->status !== 'adding';

			// sync_post leaves the final row status to its caller
			if ( ! is_wp_error( $result ) ) {
				$new_status = $training_data_db->mark_as_synced( $result['training_data_id'], $result['sync_data'] );
				$result = is_wp_error( $new_status ) ? $new_status : $result;
			}
			if ( ! is_wp_error( $result ) ) {

				// no longer public: the file just uploaded has to leave the provider (a first upload had no file to mark when the post changed);
				// this request still holds the post as it was before the upload
				wp_cache_delete( $post_id, 'posts' );
				if ( is_wp_error( EPKB_AI_Utilities::is_post_eligible_for_ai_training( $post_id ) ) ) {
					self::queue_provider_file_removal( $post_id, array( $row->collection_id ) );

				// saved again: the newer content is sent next
				} else if ( $is_changed ) {
					$training_data_db->update_training_data( $row->id, array( 'status' => $current_row->status ) );
				}
				continue;
			}

			// a bad API key or exceeded quota is not the row's fault: it and the rest keep waiting, and the next try is an hour away
			// (a quota error can also be a short rate limit) unless the AI settings or a post are saved sooner
			$error_code = $result->get_error_code();
			if ( in_array( $error_code, EPKB_AI_Sync_Job_Manager::FATAL_ERROR_CODES, true ) ) {
				if ( ! $is_changed ) {
					$training_data_db->update_training_data( $row->id, array( 'status' => $row->status ) );
				}
				EPKB_AI_Log::add_log( $result, array( 'training_data_id' => $row->id, 'item_id' => $row->item_id, 'context' => 'auto_sync_pending_rows' ) );
				$next_run_delay = HOUR_IN_SECONDS;
				break;
			}

			// row is marked error (retry_count incremented) or skipped; nobody watches a background sync, so a failed row gets a limited number of further attempts
			if ( ! $is_changed && EPKB_AI_Sync_Job_Manager::handle_sync_error( $training_data_db, $row->id, $result ) === 'error' && $row->retry_count + 1 < self::MAX_RETRIES ) {
				$training_data_db->update_training_data( $row->id, array( 'status' => 'outdated' ) );
			}

			// provider outage or rate limit, either one that outlasted the client's own retries or one that hit an upload, which the client does not retry: pause
			if ( EPKB_AI_Utilities::is_retryable_error( $result ) ) {
				$next_run_delay = 5 * MINUTE_IN_SECONDS;
				break;
			}
		}

		delete_transient( self::AUTO_SYNC_LOCK );

		// replace the safety-net run: continue shortly while rows wait (a save during this run could not queue its own run), later after an outage
		wp_clear_scheduled_hook( self::AUTO_SYNC_CRON_HOOK );
		if ( $next_run_delay > 5 || ! empty( $training_data_db->get_rows_pending_sync( $collection_ids, 1 ) ) ) {
			self::schedule_auto_sync( $next_run_delay );
		}
	}
}
