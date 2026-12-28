<?php
/**
 * Core Cache Manager functionality.
 *
 * @package ZuidWestCacheMan
 */

namespace ZW_CACHEMAN_Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the core cache purging functionality.
 */
readonly class CachemanManager {

	/**
	 * Maximum tries to store a queue change. 40 requests at once needed about 35.
	 */
	private const int QUEUE_WRITE_ATTEMPTS = 50;

	/**
	 * Term taxonomy IDs removed from each post during this request.
	 *
	 * @var \ArrayObject<int, array<int>>
	 */
	private \ArrayObject $removed_tt_ids;

	/**
	 * Constructor
	 *
	 * @param CachemanAPI       $api        The API handler instance.
	 * @param CachemanUrlDelver $url_delver The URL delver instance.
	 * @param CachemanLogger    $logger     The logger instance.
	 * @param CachemanWarmer    $warmer     The cache warmer instance.
	 */
	public function __construct(
		private CachemanAPI $api,
		private CachemanUrlDelver $url_delver,
		private CachemanLogger $logger,
		private CachemanWarmer $warmer
	) {
		/**
		 * Typed for static analysis; a bare new \ArrayObject() has no key or value type.
		 *
		 * @var \ArrayObject<int, array<int>> $removed_tt_ids
		 */
		$removed_tt_ids       = new \ArrayObject();
		$this->removed_tt_ids = $removed_tt_ids;

		// Runs after terms and meta are stored, also in REST (block editor) saves.
		add_action( 'wp_after_insert_post', $this->handle_post_saved( ... ), 10, 4 );
		add_action( 'deleted_term_relationships', $this->remember_removed_terms( ... ), 10, 2 );

		// Lets other code purge a published post whose page changed without a save.
		add_action( 'zw_cacheman_purge_post', $this->handle_purge_request( ... ) );

		// Hook into post deletion. A draft or a post in the trash has nothing left to purge.
		add_action( 'before_delete_post', $this->handle_purge_request( ... ) );

		// The slug of a page is in the URL of every page below it. These hooks run before the page changes,
		// so the old URLs can still be read. The trash stores its "__trashed" slug before pre_post_update.
		add_action( 'before_delete_post', $this->handle_ancestor_change( ... ) );
		add_action( 'wp_trash_post', $this->handle_ancestor_change( ... ) );
		add_action( 'pre_post_update', $this->handle_ancestor_change( ... ), 10, 2 );

		// Hook into taxonomy term changes.
		add_action( 'created_term', $this->handle_term_change( ... ), 10, 3 );
		add_action( 'edited_term', $this->handle_term_change( ... ), 10, 3 );
		add_action( 'delete_term', $this->handle_term_deletion( ... ), 10, 3 );

		// Set up cron handler.
		add_action( ZW_CACHEMAN_CRON_HOOK, $this->process_queue( ... ) );

		// Check if cron is scheduled.
		if ( ! wp_next_scheduled( ZW_CACHEMAN_CRON_HOOK ) ) {
			wp_schedule_event( time(), 'every_minute', ZW_CACHEMAN_CRON_HOOK );
			$this->logger->debug( 'Manager', 'Scheduled missing cron job' );
		}

		// Add debug logging for cron scheduling checks.
		add_filter( 'wp_next_scheduled', $this->log_cron_check( ... ), 10, 3 );
	}

	/**
	 * Log cron scheduling checks for debugging.
	 *
	 * @param int|false   $timestamp  Unix timestamp of next scheduled event, or false.
	 * @param object|null $next_event The next scheduled event object.
	 * @param string      $hook       The hook name being checked.
	 * @return int|false The unmodified timestamp.
	 */
	public function log_cron_check( int|false $timestamp, ?object $next_event, string $hook ): int|false {
		// Only log checks for our own cron hook, and only once per request.
		static $logged = false;

		if ( ZW_CACHEMAN_CRON_HOOK === $hook && ! $logged ) {
			$logged = true;

			if ( $timestamp ) {
				$this->logger->debug(
					'Cron',
					'Next scheduled run: ' . gmdate( 'Y-m-d H:i:s', $timestamp ) . ' UTC (in ' . ( $timestamp - time() ) . ' seconds)'
				);
			} else {
				$this->logger->debug( 'Cron', 'Hook not scheduled' );
			}
		}

		return $timestamp;
	}

	/**
	 * Handle a saved post
	 *
	 * @param int           $post_id     Post ID.
	 * @param \WP_Post      $post        Post object.
	 * @param bool          $update      Whether this is an existing post being updated.
	 * @param \WP_Post|null $post_before Post object before the update, null for new posts.
	 */
	public function handle_post_saved( int $post_id, \WP_Post $post, bool $update, ?\WP_Post $post_before ): void {
		$new_status = $post->post_status;
		$old_status = $post_before ? $post_before->post_status : 'new';

		// Skip if autosave or revision.
		if ( wp_is_post_autosave( $post ) || wp_is_post_revision( $post ) ) {
			return;
		}

		$this->logger->debug( 'Manager', 'Post ' . $post->ID . ' (' . $post->post_title . ') status changed from ' . $old_status . ' to ' . $new_status );

		// The old version has the URL visitors know. An editor still gets that URL for a private post, so also compare the status.
		if ( 'publish' === $old_status && ( 'publish' !== $new_status || get_permalink( $post_before ) !== get_permalink( $post ) ) ) {
			$this->purge_post( $post_before );
		}

		if ( 'publish' === $new_status ) {
			$this->purge_post( $post );
		}
	}

	/**
	 * Handle the zw_cacheman_purge_post action and a permanent delete
	 *
	 * @param int $post_id Post ID.
	 */
	public function handle_purge_request( int $post_id ): void {
		// get_post( 0 ) would return the global post.
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( $post && 'publish' === $post->post_status ) {
			$this->purge_post( $post );
		}
	}

	/**
	 * Queue a purge for the published pages below a page when their URLs change
	 *
	 * Runs before a page is deleted for good, moved to the trash or updated. Such a change
	 * can give the pages below it another URL without a save of those pages. Their purge
	 * items are built here, with the old URLs, and queued with the new ones after the change.
	 *
	 * @param int                  $post_id ID of the page that is about to change.
	 * @param array<string, mixed> $data    New post data on an update, empty on a delete or a move to the trash.
	 */
	public function handle_ancestor_change( int $post_id, array $data = [] ): void {
		$post = get_post( $post_id );
		if ( ! $post || ! is_post_type_hierarchical( $post->post_type ) ) {
			return;
		}

		// An update changes the URLs below the page only when it changes the slug or the parent.
		if ( $data && $data['post_name'] === $post->post_name && (int) $data['post_parent'] === $post->post_parent ) {
			return;
		}

		// One query for each level. A page of any status passes its slug on, and post__not_in stops a parent loop.
		$ids   = [];
		$level = [ $post_id ];
		while ( $level ) {
			$level = get_posts(
				[
					'post_parent__in' => $level,
					'post__not_in'    => $ids,
					'post_type'       => $post->post_type,
					'post_status'     => get_post_stati(),
					'numberposts'     => -1,
					'fields'          => 'ids',
					'lang'            => '', // Polylang would leave out the pages in another language.
				]
			);
			$ids   = array_merge( $ids, $level );
		}

		$old_items = $this->get_post_purge_items( $ids );
		if ( $old_items ) {
			// The new URLs exist on the hook that follows the change, and post_updated also runs when a REST save
			// fails after the post is stored. The hook runs for every post: wait for this page, once.
			$after      = 'before_delete_post' === current_action() ? 'after_delete_post' : 'post_updated';
			$queue_once = function ( int $changed_id ) use ( &$queue_once, $after, $post_id, $ids, $old_items ): void {
				if ( $changed_id === $post_id && remove_action( $after, $queue_once ) ) {
					$this->logger->debug( 'Manager', 'Queueing the pages below post ID ' . $post_id . ': their URLs changed' );
					$this->queue_purge_items( array_merge( $old_items, $this->get_post_purge_items( $ids ) ) );
				}
			};
			add_action( $after, $queue_once );
		}
	}

	/**
	 * Get the purge items for the published posts in a list
	 *
	 * @param array<int> $post_ids Post IDs.
	 * @return array<array{type: PurgeType, url: string}> List of purge items.
	 */
	private function get_post_purge_items( array $post_ids ): array {
		_prime_post_caches( $post_ids, true, false ); // All posts and their terms in two queries.

		$items = [];
		foreach ( array_map( 'get_post', $post_ids ) as $post ) {
			if ( $post && 'publish' === $post->post_status ) {
				// The low priority items are there for the sitemaps, which are the same for every post of a type.
				$items[] = $items ? [] : $this->url_delver->get_low_priority_purge_items( $post, [] );
				$items[] = $this->url_delver->get_high_priority_purge_items( $post );
			}
		}
		return array_merge( ...$items );
	}

	/**
	 * Purge high-priority items for a post now and queue low-priority items
	 *
	 * @param \WP_Post $post Post object.
	 */
	private function purge_post( \WP_Post $post ): void {
		// High priority purge items to process immediately.
		$this->purge_now_or_queue(
			$this->url_delver->get_high_priority_purge_items( $post ),
			'high priority purge items for post ID ' . $post->ID
		);

		// Queue low priority items for later processing.
		$low_priority_items = $this->url_delver->get_low_priority_purge_items( $post, $this->take_removed_terms( $post->ID ) );

		if ( ! empty( $low_priority_items ) ) {
			$this->logger->debug( 'Manager', 'Queueing ' . count( $low_priority_items ) . ' low priority purge items for post ID ' . $post->ID );
			$this->queue_purge_items( $low_priority_items );
		} else {
			$this->logger->debug( 'Manager', 'No low priority purge items found for post ID ' . $post->ID );
		}
	}

	/**
	 * Remember terms removed from a post, so their archives are purged when the post is saved.
	 *
	 * Only IDs are kept: deleting a term fires this for every post that had it.
	 *
	 * @param int               $object_id Object ID.
	 * @param array<int|string> $tt_ids    Removed term taxonomy IDs.
	 */
	public function remember_removed_terms( int $object_id, array $tt_ids ): void {
		$this->removed_tt_ids[ $object_id ] = array_merge( $this->removed_tt_ids[ $object_id ] ?? [], array_map( 'intval', $tt_ids ) );
	}

	/**
	 * Return the terms removed from a post and forget them.
	 *
	 * @param int $post_id Post ID.
	 * @return array<\WP_Term> Removed terms.
	 */
	private function take_removed_terms( int $post_id ): array {
		$terms = [];
		foreach ( array_unique( $this->removed_tt_ids[ $post_id ] ?? [] ) as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id );
			if ( $term instanceof \WP_Term ) {
				$terms[] = $term;
			}
		}
		unset( $this->removed_tt_ids[ $post_id ] );
		return $terms;
	}

	/**
	 * Handle taxonomy term changes (create/edit)
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function handle_term_change( int $term_id, int $tt_id, string $taxonomy ): void {
		$this->logger->debug( 'Manager', 'Term ' . $term_id . ' in taxonomy ' . $taxonomy . ' was created or updated' );

		// Get the term.
		$term = get_term( $term_id, $taxonomy );
		if ( is_wp_error( $term ) ) {
			$this->logger->error( 'Manager', 'Failed to get term: ' . $term->get_error_message() );
			return;
		}

		// High priority purge items to process immediately.
		$this->purge_now_or_queue(
			$this->url_delver->get_high_priority_term_purge_items( $term, $taxonomy ),
			'high priority purge items for term ID ' . $term_id
		);

		// Queue low priority items for later processing.
		$low_priority_items = $this->url_delver->get_low_priority_term_purge_items( $term, $taxonomy );

		if ( ! empty( $low_priority_items ) ) {
			$this->logger->debug( 'Manager', 'Queueing ' . count( $low_priority_items ) . ' low priority purge items for term ID ' . $term_id );
			$this->queue_purge_items( $low_priority_items );
		} else {
			$this->logger->debug( 'Manager', 'No low priority purge items found for term ID ' . $term_id );
		}
	}

	/**
	 * Handle taxonomy term deletion
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function handle_term_deletion( int $term_id, int $tt_id, string $taxonomy ): void {
		$this->logger->debug( 'Manager', 'Term ' . $term_id . ' in taxonomy ' . $taxonomy . ' was deleted' );

		// Get purge items for a deleted term.
		$this->purge_now_or_queue(
			$this->url_delver->get_deleted_term_purge_items( $term_id, $taxonomy ),
			'purge items for deleted term ID ' . $term_id
		);
	}

	/**
	 * Purge items immediately, re-queueing them when the purge fails.
	 *
	 * @param array<array{type: PurgeType, url: string}> $items       Items to purge.
	 * @param string                                     $description Item description for logs.
	 */
	private function purge_now_or_queue( array $items, string $description ): void {
		if ( empty( $items ) ) {
			$this->logger->debug( 'Manager', 'No ' . $description . ' found' );
			return;
		}

		$this->logger->debug( 'Manager', 'Processing ' . count( $items ) . ' ' . $description );

		$failed_items = $this->purge_items( $items );
		if ( ! empty( $failed_items ) ) {
			$this->logger->error( 'Manager', 'Failed to process ' . count( $failed_items ) . ' ' . $description );
			$this->queue_purge_items( $failed_items );
		}
	}

	/**
	 * Purge items via the API, queueing them for cache warming on success.
	 *
	 * @param array<array{type: PurgeType, url: string}> $items Items to purge.
	 * @return array<array{type: PurgeType, url: string}> Items whose purge failed.
	 */
	private function purge_items( array $items ): array {
		$results = $this->api->process_purge_items_by_type( $items );

		$this->warmer->enqueue(
			array_values(
				array_filter(
					$items,
					static fn ( array $item ): bool => PurgeType::File === $item['type'] && $results[ PurgeType::File->value ]
				)
			)
		);

		return array_values(
			array_filter(
				$items,
				static fn ( array $item ): bool => ! $results[ $item['type']->value ]
			)
		);
	}

	/**
	 * Read the purge queue from the database.
	 *
	 * Not with get_option(), because a persistent object cache can hold an older queue.
	 *
	 * @return array<array{type: PurgeType, url: string, id?: string}> The queued items.
	 */
	public function get_purge_queue(): array {
		global $wpdb;

		$queue = maybe_unserialize(
			$wpdb->get_var(
				$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, ZW_CACHEMAN_QUEUE )
			)
		);

		return is_array( $queue ) ? $queue : [];
	}

	/**
	 * Change the purge queue without losing changes made by other requests.
	 *
	 * The new queue is only stored if the old one is still in the database.
	 * If not, another request was first and the change is made to its queue.
	 *
	 * @param \Closure $change Gets the current queue and returns the new one. Can run more than once.
	 */
	private function change_purge_queue( \Closure $change ): void {
		global $wpdb;

		for ( $attempt = 0; $attempt < self::QUEUE_WRITE_ATTEMPTS; $attempt++ ) {
			$old_value = $wpdb->get_var(
				$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, ZW_CACHEMAN_QUEUE )
			);

			if ( null === $old_value ) {
				$old_value = maybe_serialize( [] );
				$wpdb->query(
					$wpdb->prepare(
						'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
						$wpdb->options,
						ZW_CACHEMAN_QUEUE,
						$old_value,
						'off'
					)
				);
			}

			$old_queue = maybe_unserialize( $old_value );
			$new_queue = $change( is_array( $old_queue ) ? $old_queue : [] );
			$new_value = maybe_serialize( $new_queue );

			$is_stored = $new_value === $old_value || $wpdb->update(
				$wpdb->options,
				[ 'option_value' => $new_value ],
				[
					'option_name'  => ZW_CACHEMAN_QUEUE,
					'option_value' => $old_value,
				]
			);
			if ( $is_stored ) {
				wp_cache_delete_multiple( [ ZW_CACHEMAN_QUEUE, 'notoptions' ], 'options' );
				$this->logger->debug( 'Manager', 'Total in purge queue: ' . count( $new_queue ) );
				return;
			}
		}

		$this->logger->error( 'Manager', 'Could not store the purge queue.' );
	}

	/**
	 * Queue purge items for later processing.
	 *
	 * @param array<array{type: PurgeType, url: string}> $purge_items Items to add to the queue.
	 */
	public function queue_purge_items( array $purge_items ): void {
		if ( empty( $purge_items ) ) {
			return;
		}

		// Keep one item per URL and type. The new ID stops a worker that is
		// purging the old item from removing the new one.
		$id        = wp_generate_uuid4();
		$new_items = array_map( static fn ( array $item ): array => array_merge( $item, [ 'id' => $id ] ), $purge_items );
		$this->change_purge_queue(
			static function ( array $queue ) use ( $new_items ): array {
				$items_by_key = [];
				foreach ( array_merge( $queue, $new_items ) as $item ) {
					$items_by_key[ $item['type']->value . '|' . $item['url'] ] = $item;
				}
				return array_values( $items_by_key );
			}
		);
	}

	/**
	 * Process the queue - called by WP-Cron.
	 *
	 * Network timeouts can make a pass outlive WordPress's cron lock, so
	 * overlapping runs may purge the same batch. That does no harm, and
	 * warming is best-effort.
	 */
	public function process_queue(): void {
		$this->process_purge_queue();

		// Purge first, then drain the warm queue so pages are re-fetched
		// after their cache entries are gone.
		$this->warmer->process_queue();
	}

	/**
	 * Purge a batch of queued items.
	 */
	private function process_purge_queue(): void {
		$queue = $this->get_purge_queue();
		if ( empty( $queue ) ) {
			$this->logger->debug( 'Manager', 'Queue is empty. Nothing to process.' );
			return;
		}

		$settings   = get_option( ZW_CACHEMAN_SETTINGS, [] );
		$batch_size = ! empty( $settings['batch_size'] )
			? (int) $settings['batch_size']
			: CachemanAdmin::DEFAULT_SETTINGS['batch_size'];

		// Clamp values stored before sanitize_settings() enforced the cap.
		$batch_size = max( 1, min( $batch_size, CachemanAPI::PREFIX_BATCH_SIZE ) );

		// Take a batch of items from the head of the queue.
		$items_to_process = array_slice( $queue, 0, $batch_size );

		$this->logger->debug( 'Manager', 'Processing ' . count( $items_to_process ) . ' queued items' );

		$failed_items = $this->purge_items( $items_to_process );

		// Drop what was purged and move what failed to the tail, so it cannot
		// block the items behind it. An admin may have cleared the queue during
		// the purge, so only keep failed items that are still queued.
		$this->change_purge_queue(
			static fn ( array $queue ): array => array_merge(
				array_filter( $queue, static fn ( array $item ): bool => ! in_array( $item, $items_to_process, true ) ),
				array_filter( $queue, static fn ( array $item ): bool => in_array( $item, $failed_items, true ) )
			)
		);

		if ( ! empty( $failed_items ) ) {
			$this->logger->error(
				'Manager',
				'Failed to process ' . count( $failed_items ) . ' of ' . count( $items_to_process ) . ' items.'
			);
		}
	}
}
