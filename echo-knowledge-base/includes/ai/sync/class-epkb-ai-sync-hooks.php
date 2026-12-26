<?php if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps the AI provider in step with WordPress content so AI Chat and AI Search answer from what is currently public.
 *
 * Provider calls take seconds, so the request that changes a post only updates training rows and schedules a WP-Cron event:
 * - a post that is trashed, deleted or no longer public (draft, pending, private, password-protected, restricted by Access Manager) has its
 *   synced rows marked 'removing' in every collection; the cron worker deletes the provider files and marks the rows skipped;
 *   when the post is public again its skipped rows wait for sync (Pending), sent by the user or by auto-sync
 * - auto-sync, switched on when AI Features Pro calls enable_auto_sync(), follows saved public posts in the collections that have auto-sync on:
 *   their rows are marked as waiting for sync and the auto-sync cron worker sends the waiting rows of those collections in batches
 */
class EPKB_AI_Sync_Hooks {

	const CRON_HOOK = 'epkb_do_remove_training_files_cron_event';
	const AUTO_SYNC_CRON_HOOK = 'epkb_do_auto_sync_cron_event';
	const AUTO_SYNC_LOCK = 'epkb_ai_auto_sync_lock';
	const RUN_SECONDS = 20;
	const BATCH_SIZE = 20;
	const MAX_RETRIES = 3;

	private static $is_auto_sync_available = false;

	public static function init() {
		// Check collections only when needed. Looking up a missing option here would cost sites without AI a query on every request.
		// These hooks fire after the change, including bulk restrictions that bypass WordPress status transitions.
		add_action( 'trashed_post', array( __CLASS__, 'queue_provider_file_removal' ) );
		add_action( 'deleted_post', array( __CLASS__, 'queue_provider_file_removal' ) );
		add_action( 'epkb_articles_made_private', array( __CLASS__, 'queue_provider_file_removal' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_post_status_change' ), 10, 3 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'remove_provider_files' ) );
	}

	/**
	 * Switch auto-sync on. Called by AI Features Pro, so a site without it has no auto-sync worker and its saved public posts are not followed.
	 */
	public static function enable_auto_sync() {

		// Access Manager sites sync manually: an article can stop being public there without a WordPress save for auto-sync to follow
		if ( EPKB_Utilities::is_amag_on() ) {
			return;
		}

		self::$is_auto_sync_available = true;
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
	 * Queue provider file removal for posts that are no longer public.
	 *
	 * @param int|array $post_ids Single post ID or list of post IDs
	 * @param array $collection_ids Limit to these collections; all collections when empty
	 */
	public static function queue_provider_file_removal( $post_ids, $collection_ids = array() ) {

		// without collections there is no training data at all, and on sites that never set up AI not even the table
		if ( empty( get_option( EPKB_AI_Training_Data_Config_Specs::OPTION_NAME ) ) ) {
			return;
		}

		// One UPDATE per batch. Never-synced posts match no rows and schedule nothing. The worker is scheduled after each batch
		// (WP-Cron ignores the duplicates), so rows already marked are processed even if a bulk request is cut off.
		$training_data_db = new EPKB_AI_Training_Data_DB();
		foreach ( array_chunk( array_filter( wp_parse_id_list( $post_ids ) ), 200 ) as $batch_ids ) {
			if ( $training_data_db->mark_post_as_removing( $batch_ids, $collection_ids ) ) {
				wp_schedule_single_event( time(), self::CRON_HOOK );
			}
		}
	}

	/**
	 * Cron worker: delete provider files of rows marked 'removing' and mark the rows skipped. It does not wait for a running sync:
	 * a row is cleared only while it still holds the file deleted here (see mark_file_removed()), so a file that a sync stores meanwhile stays queued.
	 */
	public static function remove_provider_files() {

		$training_data_db = new EPKB_AI_Training_Data_DB();
		$had_error = false;
		$deadline = time() + self::RUN_SECONDS;
		foreach ( $training_data_db->get_rows_pending_removal( self::MAX_RETRIES, self::BATCH_SIZE ) as $row ) {

			// provider calls take seconds each, so a run stops well before a server timeout could cut it off; the next run continues
			if ( time() > $deadline ) {
				break;
			}

			// a status changed with direct SQL (e.g. by Access Manager) can leave the earlier post in a persistent object cache
			$post_id = absint( $row->item_id );
			wp_cache_delete( $post_id, 'posts' );

			// post gone or not public: provider file deleted, row marked skipped with file_id cleared
			$result = EPKB_AI_Utilities::skip_training_row_if_source_unavailable( $row, $training_data_db );
			if ( is_wp_error( $result ) ) {
				// row stays 'removing'; after MAX_RETRIES the Training Data refresh queues it again
				$had_error = true;
				$training_data_db->update_training_data( $row->id, array( 'retry_count' => $row->retry_count + 1 ) );
				EPKB_AI_Log::add_log( $result, array( 'training_data_id' => $row->id, 'title' => $row->title, 'item_id' => $row->item_id, 'context' => 'remove_provider_files' ) );
				continue;
			}

			// post is public again before the worker ran (restored, or access removed and granted again): the provider file stays and the row waits
			// for the user or auto-sync. An earlier failed attempt may have removed part of the file, and the sync checks it, uploading only what is missing.
			if ( $result === '' ) {
				$training_data_db->update_training_data( $row->id, array( 'status' => 'outdated', 'error_code' => null, 'error_message' => null ) );
				self::schedule_auto_sync();
			}
		}

		// rows still queued: beyond this batch or the deadline, failed (tried again later), or holding a newer file that a sync stored during the removal
		if ( ! empty( $training_data_db->get_rows_pending_removal( self::MAX_RETRIES, 1 ) ) ) {
			wp_schedule_single_event( time() + ( $had_error ? 5 * MINUTE_IN_SECONDS : 5 ), self::CRON_HOOK );
		}
	}

	/**
	 * A saved post that is no longer public leaves the AI provider in every collection; a saved public post is queued for auto-sync
	 * in the collections that have auto-sync on
	 *
	 * @param string $new_status
	 * @param string $old_status
	 * @param WP_Post $post
	 */
	public static function on_post_status_change( $new_status, $old_status, $post ) {

		// WordPress always passes a WP_Post, other code can fire this hook with less; trash is handled by trashed_post; a revision never holds training data
		if ( ! $post instanceof WP_Post || empty( $post->ID ) || $new_status === 'trash' || $post->post_type === 'revision' ) {
			return;
		}

		// draft, pending, private, password-protected: the AI must stop answering from the post. Only a post that was public (an AI Note: private)
		// can have provider files. The check reads the post object alone, so a normal save of a public post runs no query here.
		if ( EPKB_AI_Utilities::get_post_training_exclusion_code( $post ) !== '' ) {
			if ( EPKB_AI_Utilities::is_post_status_eligible_for_training( $old_status, $post->post_type ) ) {
				self::queue_provider_file_removal( $post->ID );
			}
			return;
		}

		// public again (published, or restored from trash and published): the rows skipped while the post was not public wait for sync again
		// in every collection, so a collection without auto-sync shows them as Pending instead of leaving the post out of the AI unnoticed.
		// Only a status change is checked, so a normal save runs no query; a new post has no rows.
		if ( $new_status !== $old_status && ! in_array( $old_status, array( 'new', 'auto-draft' ), true ) && ! empty( get_option( EPKB_AI_Training_Data_Config_Specs::OPTION_NAME ) ) ) {
			( new EPKB_AI_Training_Data_DB() )->mark_skipped_post_as_pending( $post->ID );
		}

		// the rest is auto-sync; a site with no auto-sync collection is done
		$auto_sync_collections = EPKB_AI_Training_Data_Config_Specs::get_auto_sync_collections();
		if ( empty( $auto_sync_collections ) ) {
			return;
		}

		// the auto-sync worker sends rows that wait for sync, so the saved post's rows join them
		$training_data_db = new EPKB_AI_Training_Data_DB();
		$post_rows = $training_data_db->get_rows_by_post_id( $post->ID, array_keys( $auto_sync_collections ) );
		foreach ( $post_rows as $post_row ) {

			// a row skipped while the post was not public (or had no content) would otherwise stay out of the AI unnoticed
			if ( $post_row->status === 'skipped' ) {
				$training_data_db->update_training_data( $post_row->id, array( 'status' => 'pending', 'error_code' => null, 'error_message' => null, 'retry_count' => 0 ) );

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
		$deadline = time() + self::RUN_SECONDS;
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
				EPKB_AI_Log::add_log( $result, array( 'training_data_id' => $row->id, 'title' => $row->title, 'item_id' => $row->item_id, 'context' => 'auto_sync_pending_rows' ) );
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
