<?php
/**
 * Import book activity from a BookHive RSS feed.
 *
 * The option keys and cron hook keep their historical `goodreads_` prefix so
 * existing settings survive the move from Goodreads (whose RSS feeds were
 * discontinued) to BookHive.
 */

namespace DaveKellam\Core\GoodreadsImport;

use DateTime;
use WP_Error;

// Initialize settings and admin page
add_action( 'admin_menu', __NAMESPACE__ . '\\register_admin_page' );
add_action( 'admin_init', __NAMESPACE__ . '\\register_settings' );
add_action( 'goodreads_sync_event', __NAMESPACE__ . '\\run_scheduled_sync' );
add_action( 'admin_post_bookhive_sync_now', __NAMESPACE__ . '\\handle_manual_sync' );
add_filter( 'cron_schedules', __NAMESPACE__ . '\\add_cron_schedules' );

// Schedule cron on plugin load (mu-plugin always active)
schedule_cron();

/**
 * BookHive RSS importer class.
 */
class BookHive_Importer {
	/**
	 * Cache of existing books keyed by normalized title.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $title_index = null;

	/**
	 * Import books from a BookHive RSS feed URL.
	 *
	 * @param string $url The BookHive RSS feed URL.
	 * @param int    $author_id The WordPress user ID to assign posts to.
	 * @param bool   $skip_covers Whether to skip downloading cover images.
	 *
	 * @return array|WP_Error Array with 'created', 'updated', 'skipped', 'total' counts, or error.
	 */
	public function import_from_url( string $url, int $author_id, bool $skip_covers ) {
		if ( ! post_type_exists( 'book' ) ) {
			return new WP_Error( 'goodreads_import_missing_post_type', 'Post type "book" is not registered.' );
		}

		if ( $author_id <= 0 ) {
			return new WP_Error( 'goodreads_import_invalid_author', 'Invalid author ID.' );
		}

		// Fetch the RSS feed
		$response = wp_remote_get(
			$url,
			[
				'timeout' => 20,
				'headers' => [
					'Accept' => 'application/rss+xml, application/xml;q=0.9, */*;q=0.8',
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'bookhive_import_fetch_error', 'Failed to fetch RSS feed: ' . $response->get_error_message() );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( $status_code < 200 || $status_code >= 300 ) {
			return new WP_Error(
				'bookhive_import_http_error',
				sprintf( 'RSS feed returned HTTP %d.', $status_code )
			);
		}

		$body = wp_remote_retrieve_body( $response );
		if ( empty( $body ) ) {
			return new WP_Error( 'bookhive_import_empty_response', 'RSS feed returned empty response.' );
		}

		libxml_use_internal_errors( true );
		$xml = simplexml_load_string( $body );
		libxml_clear_errors();

		if ( ! $xml || ! isset( $xml->channel->item ) ) {
			return new WP_Error( 'bookhive_import_parse_error', 'Failed to parse RSS feed or no items found.' );
		}

		$created = 0;
		$updated = 0;
		$total   = 0;
		$skipped = 0;
		$books   = [];

		// The feed contains one item per activity, so keep only the newest item per book.
		foreach ( $xml->channel->item as $item ) {
			$book = $this->parse_item( $item );

			if ( null === $book ) {
				++$skipped;
				continue;
			}

			if ( ! isset( $books[ $book['book_id'] ] ) ) {
				$books[ $book['book_id'] ] = $book;
			}
		}

		// Process only the 10 most recent books.
		$books = array_slice( array_values( $books ), 0, 10 );

		foreach ( $books as $book ) {
			++$total;
			$post_data = $this->build_post_data( $book, $author_id );

			if ( empty( $post_data['post_title'] ) ) {
				++$skipped;
				continue;
			}

			$existing_id = $this->get_existing_book_id( $book['book_url'], $book['title'] );
			$is_new      = ! $existing_id;

			if ( $existing_id ) {
				// Don't unpublish or re-date a finished book just because it is being re-read.
				if ( 'read' !== $book['status'] ) {
					unset( $post_data['post_status'], $post_data['post_date'], $post_data['post_date_gmt'] );
				}

				// Update existing post
				$post_data['ID'] = $existing_id;
				$result          = wp_update_post( $post_data, true );

				if ( is_wp_error( $result ) ) {
					++$skipped;
					continue;
				}

				$post_id = $existing_id;
				++$updated;
			} else {
				// Create new post
				$post_id = wp_insert_post( $post_data, true );

				if ( is_wp_error( $post_id ) ) {
					++$skipped;
					continue;
				}

				++$created;
			}

			$this->update_meta( $post_id, $book, $is_new );

			if ( ! $skip_covers ) {
				$this->maybe_set_cover( $post_id, $book['cover_url'] );
			}
		}

		return [
			'created' => $created,
			'updated' => $updated,
			'skipped' => $skipped,
			'total'   => $total,
		];
	}

	/**
	 * Find an existing book by BookHive URL, falling back to a normalized title match.
	 *
	 * Books imported from Goodreads have a Goodreads review URL, so the title
	 * fallback is what links the existing library to its BookHive entries.
	 *
	 * @param string $book_url The BookHive book URL.
	 * @param string $title The book title.
	 *
	 * @return int|null The post ID if found, null otherwise.
	 */
	private function get_existing_book_id( string $book_url, string $title ): ?int {
		global $wpdb;

		$post_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				'book_review_url',
				$book_url
			)
		);

		if ( $post_id ) {
			return (int) $post_id;
		}

		return $this->get_title_index()[ sanitize_title( $title ) ] ?? null;
	}

	/**
	 * Build (once per import) a map of normalized titles to book post IDs.
	 *
	 * @return array<string, int>
	 */
	private function get_title_index(): array {
		if ( null !== $this->title_index ) {
			return $this->title_index;
		}

		$this->title_index = [];

		$post_ids = get_posts(
			[
				'post_type'      => 'book',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			]
		);

		foreach ( $post_ids as $post_id ) {
			$key = sanitize_title( get_the_title( $post_id ) );

			if ( '' !== $key && ! isset( $this->title_index[ $key ] ) ) {
				$this->title_index[ $key ] = (int) $post_id;
			}
		}

		return $this->title_index;
	}

	/**
	 * Parse a BookHive activity item into book data.
	 *
	 * Example item:
	 * <title>finished reading "Black Sun"</title>
	 * <link>https://bookhive.buzz/books/bk_XzzcIHGphh6MDIOGyK64</link>
	 * <description><![CDATA[<p><strong>Rebecca Roanhorse</strong></p><p>Rating: 4.5 / 5</p>]]></description>
	 *
	 * @param \SimpleXMLElement $item The RSS item element.
	 *
	 * @return array|null Parsed book data, or null when the item is not a book activity.
	 */
	private function parse_item( \SimpleXMLElement $item ): ?array {
		$activity = $this->clean_text( (string) $item->title );

		if ( ! preg_match( '/^(?<status>finished|started|want to read)\s+reading\s+["“](?<title>.+?)["”]$/u', $activity, $matches ) ) {
			return null;
		}

		$book_url = trim( (string) $item->link );
		if ( ! preg_match( '#/books/(?<book_id>bk_[A-Za-z0-9]+)#', $book_url, $url_matches ) ) {
			return null;
		}

		$description = html_entity_decode( (string) $item->description, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$author      = '';
		$rating      = '';

		if ( preg_match( '/<strong>(?<author>.*?)<\/strong>/s', $description, $author_matches ) ) {
			$author = $this->clean_text( $author_matches['author'] );
		}

		if ( preg_match( '/Rating:\s*(?<rating>[0-9.]+)\s*\/\s*5/i', $description, $rating_matches ) ) {
			$rating = $this->parse_rating( $rating_matches['rating'] );
		}

		if ( 'started' === $matches['status'] ) {
			$status = 'reading';
		} elseif ( 'want to read' === $matches['status'] ) {
			$status = 'to-read';
		} else {
			$status = 'read';
		}

		$date = $this->parse_date( (string) $item->pubDate );

		return [
			'book_id'   => $url_matches['book_id'],
			'book_url'  => $book_url,
			'cover_url' => 'https://bookhive.buzz/images/books/' . $url_matches['book_id'],
			'title'     => $this->clean_text( $matches['title'] ),
			'author'    => $author,
			'rating'    => $rating,
			'status'    => $status,
			'read_date' => 'read' === $status && $date ? $date->format( 'Y-m-d' ) : '',
			'date'      => $date,
		];
	}

	/**
	 * Normalize text from the feed: decode entities, strip tags, collapse whitespace.
	 *
	 * @param string $text Raw text.
	 *
	 * @return string Cleaned text.
	 */
	private function clean_text( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = wp_strip_all_tags( $text );
		$text = preg_replace( '/\s+/u', ' ', $text );

		return trim( (string) $text );
	}

	/**
	 * Build post data array from parsed book data.
	 *
	 * @param array $book Parsed book data.
	 * @param int   $author_id The WordPress user ID.
	 *
	 * @return array Post data for insertion or update.
	 */
	private function build_post_data( array $book, int $author_id ): array {
		$date      = $book['date'] ?? null;
		$post_date = $date ? $date->format( 'Y-m-d H:i:s' ) : current_time( 'mysql' );

		return [
			'post_type'         => 'book',
			'post_status'       => 'read' === $book['status'] ? 'publish' : 'draft',
			'post_title'        => $book['title'],
			'post_name'         => sanitize_title( $book['title'] ),
			'post_author'       => $author_id,
			'post_date'         => $post_date,
			'post_date_gmt'     => get_gmt_from_date( $post_date ),
			'post_modified'     => current_time( 'mysql' ),
			'post_modified_gmt' => current_time( 'mysql', 1 ),
		];
	}

	/**
	 * Update post meta from parsed book data.
	 *
	 * Only fields present in the feed are written. Fields BookHive does not
	 * provide (ISBN, page count, published year) are left untouched.
	 *
	 * @param int   $post_id The post ID.
	 * @param array $book Parsed book data.
	 * @param bool  $is_new Whether the post was just created.
	 */
	private function update_meta( int $post_id, array $book, bool $is_new ): void {
		$this->update_meta_value( $post_id, 'book_review_url', $book['book_url'] );
		$this->update_meta_value( $post_id, 'book_cover_url', $book['cover_url'] );

		// Only finished books have a read date; leave any existing value alone for re-reads.
		if ( 'read' === $book['status'] ) {
			$this->update_meta_value( $post_id, 'book_read_date', $book['read_date'] );
		}

		if ( '' !== $book['author'] ) {
			$this->update_meta_value( $post_id, 'book_author', $book['author'] );
		}

		if ( '' !== $book['rating'] ) {
			$this->update_meta_value( $post_id, 'book_user_rating', $book['rating'] );
		}

		// The feed only exposes activity dates, so don't overwrite an existing date added.
		if ( $book['date'] && ( $is_new || '' === (string) get_post_meta( $post_id, 'book_date_added', true ) ) ) {
			$this->update_meta_value( $post_id, 'book_date_added', $book['date']->format( 'Y-m-d' ) );
		}
	}

	/**
	 * Parse a BookHive rating into the nearest 0.25 within the 0-5 range.
	 *
	 * @param string $raw Raw rating value from the RSS item.
	 * @return string Sanitized rating ('' when unrated).
	 */
	private function parse_rating( string $raw ): string {
		if ( '' === trim( $raw ) || ! is_numeric( $raw ) ) {
			return '';
		}

		$rating = round( (float) $raw * 4 ) / 4;
		$rating = max( 0, min( 5, $rating ) );

		return $rating > 0 ? (string) $rating : '';
	}

	/**
	 * Update or delete post meta value.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $meta_key The meta key.
	 * @param mixed  $value The meta value (deleted if empty).
	 */
	private function update_meta_value( int $post_id, string $meta_key, $value ): void {
		if ( $value === '' || $value === null ) {
			delete_post_meta( $post_id, $meta_key );
			return;
		}

		update_post_meta( $post_id, $meta_key, $value );
	}

	/**
	 * Download and set cover image as featured image if not already set.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $cover_url The cover image URL.
	 */
	private function maybe_set_cover( int $post_id, string $cover_url ): void {
		if ( '' === $cover_url || has_post_thumbnail( $post_id ) ) {
			return;
		}

		$attachment_id = $this->sideload_image( $cover_url, $post_id );
		if ( $attachment_id ) {
			set_post_thumbnail( $post_id, $attachment_id );
		}
	}

	/**
	 * Download and sideload an image from URL to media library.
	 *
	 * @param string $url The image URL.
	 * @param int    $post_id The post ID.
	 *
	 * @return int The attachment ID or 0 on failure.
	 */
	private function sideload_image( string $url, int $post_id ): int {
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$tmp = download_url( $url );
		if ( is_wp_error( $tmp ) ) {
			return 0;
		}

		$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
		$filename = $path ? basename( $path ) : 'bookhive-cover';

		// The BookHive cover endpoint has no file extension, so add one.
		if ( '' === pathinfo( $filename, PATHINFO_EXTENSION ) ) {
			$filename .= '.webp';
		}

		$file_array = [
			'name'     => $filename,
			'tmp_name' => $tmp,
		];

		$attachment_id = media_handle_sideload( $file_array, $post_id );
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $tmp );
			return 0;
		}

		return (int) $attachment_id;
	}

	/**
	 * Parse date string to DateTime object.
	 *
	 * @param string $value The date string to parse.
	 *
	 * @return DateTime|null DateTime object or null if parsing fails.
	 */
	private function parse_date( string $value ): ?DateTime {
		$value = trim( $value );
		if ( $value === '' ) {
			return null;
		}

		$timestamp = strtotime( $value );
		if ( ! $timestamp ) {
			return null;
		}

		$date = new DateTime();
		$date->setTimestamp( $timestamp );
		return $date;
	}
}

/**
 * Register the admin menu page for BookHive settings.
 */
function register_admin_page(): void {
	add_management_page(
		'BookHive Importer',
		'BookHive',
		'manage_options',
		'bookhive-importer',
		__NAMESPACE__ . '\\render_admin_page'
	);
}

/**
 * Register settings fields and sections for the BookHive importer.
 */
function register_settings(): void {
	register_setting(
		'goodreads_importer',
		'goodreads_feed_url',
		[
			'type'              => 'string',
			'sanitize_callback' => 'esc_url_raw',
			'show_in_rest'      => false,
		]
	);

	register_setting(
		'goodreads_importer',
		'goodreads_sync_interval',
		[
			'type'              => 'string',
			'default'           => 'daily',
			'sanitize_callback' => [ __NAMESPACE__ . '\\BookHive_Settings', 'sanitize_interval' ],
			'show_in_rest'      => false,
		]
	);

	register_setting(
		'goodreads_importer',
		'goodreads_author_id',
		[
			'type'              => 'integer',
			'default'           => 1,
			'sanitize_callback' => 'absint',
			'show_in_rest'      => false,
		]
	);

	register_setting(
		'goodreads_importer',
		'goodreads_skip_covers',
		[
			'type'              => 'boolean',
			'default'           => false,
			'sanitize_callback' => fn( $value ) => (bool) $value,
			'show_in_rest'      => false,
		]
	);

	add_settings_section(
		'goodreads_importer_section',
		'BookHive Importer Settings',
		__NAMESPACE__ . '\\render_settings_section',
		'goodreads_importer'
	);

	add_settings_field(
		'goodreads_feed_url_field',
		'Feed URL',
		__NAMESPACE__ . '\\render_feed_url_field',
		'goodreads_importer',
		'goodreads_importer_section'
	);

	add_settings_field(
		'goodreads_sync_interval_field',
		'Sync Interval',
		__NAMESPACE__ . '\\render_sync_interval_field',
		'goodreads_importer',
		'goodreads_importer_section'
	);

	add_settings_field(
		'goodreads_author_id_field',
		'Author ID',
		__NAMESPACE__ . '\\render_author_id_field',
		'goodreads_importer',
		'goodreads_importer_section'
	);

	add_settings_field(
		'goodreads_skip_covers_field',
		'Skip Covers',
		__NAMESPACE__ . '\\render_skip_covers_field',
		'goodreads_importer',
		'goodreads_importer_section'
	);

	// Reschedule cron when sync interval setting is updated
	add_action( 'update_option_goodreads_sync_interval', __NAMESPACE__ . '\\reschedule_cron' );
}

/**
 * Resolve the feed URL, migrating a dead Goodreads URL to the BookHive feed.
 *
 * Goodreads discontinued its RSS feeds, so an existing `goodreads.com` value
 * would keep the cron silently failing. The BookHive handle usually matches
 * the site domain, so migrate to https://bookhive.buzz/rss/user/{host}.
 * Define BOOKHIVE_FEED_URL to override, or edit the setting in wp-admin.
 *
 * @return string The feed URL to use.
 */
function get_feed_url(): string {
	if ( defined( 'BOOKHIVE_FEED_URL' ) && BOOKHIVE_FEED_URL ) {
		return (string) BOOKHIVE_FEED_URL;
	}

	$url = (string) get_option( 'goodreads_feed_url' );

	if ( '' !== $url && false === strpos( $url, 'goodreads.com' ) ) {
		return $url;
	}

	// Only rewrite the stored option in production so local/staging keep their value.
	if ( 'production' !== wp_get_environment_type() ) {
		return $url;
	}

	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	$host = preg_replace( '/^www\./i', '', $host );

	if ( '' === $host ) {
		return $url;
	}

	$migrated = 'https://bookhive.buzz/rss/user/' . $host;
	update_option( 'goodreads_feed_url', $migrated );

	return $migrated;
}

/**
 * Render the BookHive importer admin page.
 */
function render_admin_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized' );
	}

	$last_sync  = get_option( 'goodreads_last_sync', 0 );
	$last_count = get_option( 'goodreads_last_sync_count', [] );
	$sync_error = get_option( 'goodreads_sync_error', '' );
	$feed_url   = get_feed_url();

	$last_sync_text = $last_sync ? wp_date( 'Y-m-d H:i:s', $last_sync ) : 'Never';
	?>
	<div class="wrap">
		<h1>BookHive Importer</h1>

		<?php if ( isset( $_GET['synced'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<div class="notice notice-success is-dismissible">
				<p><?php esc_html_e( 'Sync finished. See the status below for results.', 'quarter' ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( $feed_url && false !== strpos( $feed_url, 'goodreads.com' ) ) : ?>
			<div class="notice notice-warning">
				<p>
					<?php esc_html_e( 'Goodreads has discontinued its RSS feeds. Replace the Feed URL with your BookHive feed, e.g. https://bookhive.buzz/rss/user/your-handle.', 'quarter' ); ?>
				</p>
			</div>
		<?php endif; ?>

		<div style="max-width: 800px;">
			<!-- Status Section -->
			<div style="background: #f1f1f1; padding: 20px; margin-bottom: 30px; border-radius: 5px;">
				<h2 style="margin-top: 0;">Status</h2>
				<table class="form-table">
					<tr>
						<th scope="row">Last Sync</th>
						<td><?php echo esc_html( $last_sync_text ); ?></td>
					</tr>
				<?php if ( ! empty( $last_count ) ) : ?>
					<tr>
						<th scope="row">Last Import Stats</th>
						<td>
							Created: <strong><?php echo absint( $last_count['created'] ?? 0 ); ?></strong>,
							Updated: <strong><?php echo absint( $last_count['updated'] ?? 0 ); ?></strong>,
							Skipped: <strong><?php echo absint( $last_count['skipped'] ?? 0 ); ?></strong>,
							Total: <strong><?php echo absint( $last_count['total'] ?? 0 ); ?></strong>
						</td>
					</tr>
				<?php endif; ?>
				<?php if ( $sync_error ) : ?>
					<tr>
						<th scope="row">Last Error</th>
						<td style="color: #dc3545;">
							<code><?php echo esc_html( $sync_error ); ?></code>
						</td>
					</tr>
				<?php endif; ?>
				</table>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bookhive_sync_now">
					<?php wp_nonce_field( 'bookhive_sync_now' ); ?>
					<?php submit_button( 'Sync Now', 'secondary', 'submit', false ); ?>
				</form>
			</div>

			<!-- Settings Section -->
			<form method="post" action="options.php" style="background: white; padding: 20px; border: 1px solid #ccc; border-radius: 5px;">
				<?php settings_fields( 'goodreads_importer' ); ?>
				<?php do_settings_sections( 'goodreads_importer' ); ?>
				<?php submit_button(); ?>
			</form>
		</div>
	</div>

<style>
	.goodreads-input {
		width: 100%;
		max-width: 500px;
		padding: 8px;
		border: 1px solid #ddd;
		border-radius: 3px;
	}
</style>
	<?php
}

/**
 * Render settings section description.
 */
function render_settings_section(): void {
	echo '<p>Configure your BookHive RSS feed and sync settings.</p>';
}

/**
 * Render feed URL input field.
 */
function render_feed_url_field(): void {
	$url = get_feed_url();
	echo '<input type="url" name="goodreads_feed_url" value="' . esc_attr( $url ) . '" class="goodreads-input" placeholder="https://bookhive.buzz/rss/user/your-handle" />';
	echo '<p class="description">Your BookHive activity feed URL, e.g. https://bookhive.buzz/rss/user/your-handle</p>';
}

/**
 * Render sync interval select field.
 */
function render_sync_interval_field(): void {
	$interval = get_option( 'goodreads_sync_interval', 'daily' );
	?>
	<select name="goodreads_sync_interval" id="goodreads_sync_interval">
		<option value="daily" <?php selected( $interval, 'daily' ); ?>>Daily</option>
		<option value="weekly" <?php selected( $interval, 'weekly' ); ?>>Weekly</option>
		<option value="monthly" <?php selected( $interval, 'monthly' ); ?>>Monthly</option>
	</select>
	<p class="description">How often to automatically sync your BookHive library</p>
	<?php
}

/**
 * Render author ID input field.
 */
function render_author_id_field(): void {
	$author_id = get_option( 'goodreads_author_id', 1 );
	echo '<input type="number" name="goodreads_author_id" value="' . absint( $author_id ) . '" min="1" style="width: 100px;" />';
	echo '<p class="description">WordPress user ID to assign imported books to</p>';
}

/**
 * Render skip covers checkbox field.
 */
function render_skip_covers_field(): void {
	$skip = get_option( 'goodreads_skip_covers', false );
	echo '<input type="checkbox" name="goodreads_skip_covers" value="1" ' . checked( $skip, true, false ) . ' />';
	echo '<span>Skip downloading cover images</span>';
}

/**
 * Run the scheduled sync from configured RSS feed.
 */
function run_scheduled_sync(): void {
	$url         = get_feed_url();
	$author_id   = get_option( 'goodreads_author_id', 1 );
	$skip_covers = get_option( 'goodreads_skip_covers', false );

	if ( empty( $url ) ) {
		update_option( 'goodreads_sync_error', 'Feed URL not configured' );
		return;
	}

	$importer = new BookHive_Importer();
	$result   = $importer->import_from_url( $url, $author_id, $skip_covers );

	if ( is_wp_error( $result ) ) {
		update_option( 'goodreads_sync_error', $result->get_error_message() );
		return;
	}

	// Update last sync time
	update_option( 'goodreads_last_sync', time() );
	update_option( 'goodreads_last_sync_count', $result );
	delete_option( 'goodreads_sync_error' );
}

/**
 * Add the monthly recurrence used by the sync interval setting.
 *
 * WordPress core does not register a "monthly" schedule, so without this
 * wp_schedule_event() silently fails when "Monthly" is selected.
 *
 * @param array $schedules Registered cron schedules.
 * @return array
 */
function add_cron_schedules( array $schedules ): array {
	if ( ! isset( $schedules['monthly'] ) ) {
		$schedules['monthly'] = [
			'interval' => MONTH_IN_SECONDS,
			'display'  => __( 'Once Monthly', 'quarter' ),
		];
	}

	return $schedules;
}

/**
 * Handle the "Sync Now" button on the settings page.
 */
function handle_manual_sync(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized' );
	}

	check_admin_referer( 'bookhive_sync_now' );

	run_scheduled_sync();

	wp_safe_redirect(
		add_query_arg(
			[
				'page'   => 'bookhive-importer',
				'synced' => '1',
			],
			admin_url( 'tools.php' )
		)
	);
	exit;
}

/**
 * Schedule the cron event if not already scheduled.
 */
function schedule_cron(): void {
	if ( ! wp_next_scheduled( 'goodreads_sync_event' ) ) {
		$interval   = get_option( 'goodreads_sync_interval', 'daily' );
		$recurrence = in_array( $interval, [ 'daily', 'weekly', 'monthly' ], true ) ? $interval : 'daily';
		$scheduled  = wp_schedule_event( time(), $recurrence, 'goodreads_sync_event' );

		if ( is_wp_error( $scheduled ) || false === $scheduled ) {
			update_option( 'goodreads_sync_error', 'Could not schedule the sync event.' );
		}
	}
}

/**
 * Reschedule cron event based on current interval setting.
 */
function reschedule_cron(): void {
	$interval = get_option( 'goodreads_sync_interval', 'daily' );

	// Remove existing schedule
	$timestamp = wp_next_scheduled( 'goodreads_sync_event' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'goodreads_sync_event' );
	}

	// Schedule new one
	$recurrence = in_array( $interval, [ 'daily', 'weekly', 'monthly' ], true ) ? $interval : 'daily';
	$scheduled  = wp_schedule_event( time(), $recurrence, 'goodreads_sync_event' );

	if ( is_wp_error( $scheduled ) || false === $scheduled ) {
		update_option( 'goodreads_sync_error', 'Could not schedule the sync event.' );
	}
}

/**
 * Settings helper class for the BookHive importer.
 */
class BookHive_Settings {
	/**
	 * Sanitize sync interval value.
	 *
	 * @param mixed $value The interval value to sanitize.
	 *
	 * @return string Sanitized interval value.
	 */
	public static function sanitize_interval( $value ): string {
		$allowed = [ 'daily', 'weekly', 'monthly' ];
		return in_array( $value, $allowed, true ) ? $value : 'daily';
	}
}
