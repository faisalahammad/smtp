<?php
/**
 * Tests for the Log_Repository class.
 *
 * @package smtp
 */

use WordPress\SMTP\Log_Repository;
use WordPress\SMTP\Test_Utils\Traits\With_Log_Table;

class Log_Repository_Tests extends WP_UnitTestCase {
	use With_Log_Table;

	/**
	 * @var Log_Repository
	 */
	private $repository;

	public static function set_up_before_class() {
		global $wpdb;

		parent::set_up_before_class();

		// The plugin creates the real table on init while the test suite boots. Without it, these tests
		// only see the temporary table they create, so dropping that one really leaves no table.
		$table = ( new Log_Repository() )->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	public static function tear_down_after_class() {
		global $wpdb;

		// ALTER TABLE commits, so the columns a test dropped stay dropped. The next test class gets a new table.
		$table = ( new Log_Repository() )->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

		parent::tear_down_after_class();
	}

	public function set_up() {
		parent::set_up();

		$this->repository = new Log_Repository();

		// Tests drop columns of the table, which is not rolled back, so every test starts from a new one.
		$this->drop_table();
		$this->create_log_table();
	}

	private function entry( string $status = 'sent', string $subject = 'Subject', string $recipient = 'to@example.org', string $error = '' ): array {
		return array(
			'recipient' => $recipient,
			'subject'   => $subject,
			'status'    => $status,
			'error'     => '' !== $error ? $error : ( 'failed' === $status ? 'Boom' : '' ),
			'provider'  => 'smtp',
		);
	}

	private function add_entry_at( string $status, string $subject, string $created_at ) {
		global $wpdb;

		$this->repository->insert( $this->entry( $status, $subject ) );
		$wpdb->update(
			$this->repository->get_table_name(),
			array( 'created_at' => $created_at ),
			array( 'subject' => $subject )
		);
	}

	public function test_table_name_uses_the_site_prefix() {
		global $wpdb;

		$this->assertSame( $wpdb->prefix . 'smtp_logs', $this->repository->get_table_name() );
	}

	public function test_maybe_upgrade_stores_the_schema_version() {
		delete_option( Log_Repository::DB_VERSION_OPTION );

		$this->repository->maybe_upgrade();

		$this->assertSame( Log_Repository::DB_VERSION, get_option( Log_Repository::DB_VERSION_OPTION ) );
	}

	public function test_maybe_upgrade_is_skipped_when_the_version_matches() {
		update_option( Log_Repository::DB_VERSION_OPTION, Log_Repository::DB_VERSION );

		$this->repository->maybe_upgrade();

		$this->assertSame( Log_Repository::DB_VERSION, get_option( Log_Repository::DB_VERSION_OPTION ) );
	}

	public function test_insert_stores_the_entry() {
		$this->repository->insert( $this->entry( 'failed', 'Hello' ) );

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'to@example.org', $entries[0]['recipient'] );
		$this->assertSame( 'Hello', $entries[0]['subject'] );
		$this->assertSame( 'failed', $entries[0]['status'] );
		$this->assertSame( 'Boom', $entries[0]['error'] );
		$this->assertSame( 'smtp', $entries[0]['provider'] );
	}

	public function test_insert_stores_the_date_in_gmt() {
		$this->repository->insert( $this->entry() );

		$created = strtotime( $this->get_logged_entries()[0]['created_at'] . ' UTC' );

		$this->assertEqualsWithDelta( time(), $created, 5 );
	}

	public function test_count_filters_by_status() {
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'failed' ) );

		$this->assertSame( 3, $this->repository->count() );
		$this->assertSame( 2, $this->repository->count( array( 'status' => 'sent' ) ) );
		$this->assertSame( 1, $this->repository->count( array( 'status' => 'failed' ) ) );
	}

	public function test_count_is_zero_for_an_empty_log() {
		$this->assertSame( 0, $this->repository->count() );
	}

	public function test_get_status_counts_counts_every_status() {
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'failed' ) );

		$this->assertSame(
			array(
				'all'    => 3,
				'sent'   => 2,
				'failed' => 1,
			),
			$this->repository->get_status_counts()
		);
	}

	public function test_get_status_counts_ignores_the_status_filter() {
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'failed' ) );

		$this->assertSame(
			array(
				'all'    => 2,
				'sent'   => 1,
				'failed' => 1,
			),
			$this->repository->get_status_counts( array( 'status' => 'failed' ) )
		);
	}

	public function test_get_status_counts_is_zero_for_an_empty_log() {
		$this->assertSame(
			array(
				'all'    => 0,
				'sent'   => 0,
				'failed' => 0,
			),
			$this->repository->get_status_counts()
		);
	}

	public function test_get_items_returns_the_newest_first() {
		$this->repository->insert( $this->entry( 'sent', 'First' ) );
		$this->repository->insert( $this->entry( 'sent', 'Second' ) );

		$items = $this->repository->get_items();

		$this->assertSame( array( 'Second', 'First' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_filters_by_status() {
		$this->repository->insert( $this->entry( 'sent', 'Ok' ) );
		$this->repository->insert( $this->entry( 'failed', 'Bad' ) );

		$items = $this->repository->get_items( array( 'status' => 'failed' ) );

		$this->assertSame( array( 'Bad' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_search_matches_the_recipient_the_subject_and_the_error() {
		$this->repository->insert( $this->entry( 'sent', 'Account details', 'bob@example.net' ) );
		$this->repository->insert( $this->entry( 'sent', 'Weekly summary', 'carol@example.org' ) );
		$this->repository->insert( $this->entry( 'failed', 'Order 42', 'dave@example.org', 'Mailbox is full' ) );

		$this->assertSame(
			array( 'Account details' ),
			wp_list_pluck(
				$this->repository->get_items(
					array(
						'per_page' => 10,
						'offset'   => 0,
						'search'   => 'bob@example.net',
					)
				),
				'subject'
			)
		);
		$this->assertSame(
			array( 'Weekly summary' ),
			wp_list_pluck(
				$this->repository->get_items(
					array(
						'per_page' => 10,
						'offset'   => 0,
						'search'   => 'summary',
					)
				),
				'subject'
			)
		);
		$this->assertSame(
			array( 'Order 42' ),
			wp_list_pluck(
				$this->repository->get_items(
					array(
						'per_page' => 10,
						'offset'   => 0,
						'search'   => 'Mailbox is full',
					)
				),
				'subject'
			)
		);
	}

	public function test_search_returns_no_entry_when_nothing_matches() {
		$this->repository->insert( $this->entry( 'sent', 'Weekly summary' ) );

		$this->assertSame(
			array(),
			$this->repository->get_items(
				array(
					'per_page' => 10,
					'offset'   => 0,
					'search'   => 'invoice',
				)
			)
		);
	}

	public function test_search_ignores_the_other_columns() {
		$this->repository->insert( $this->entry( 'sent', 'Hello' ) );

		$this->assertSame( 0, $this->repository->count( array( 'search' => 'smtp' ) ) );
		$this->assertSame( 0, $this->repository->count( array( 'search' => 'sent' ) ) );
	}

	public function test_count_matches_the_search() {
		$this->repository->insert( $this->entry( 'sent', 'Weekly summary' ) );
		$this->repository->insert( $this->entry( 'sent', 'Monthly summary' ) );
		$this->repository->insert( $this->entry( 'failed', 'Invoice', 'to@example.org', 'Mailbox is full' ) );

		$this->assertSame( 2, $this->repository->count( array( 'search' => 'summary' ) ) );
		$this->assertSame(
			1,
			$this->repository->count(
				array(
					'status' => 'failed',
					'search' => 'mailbox',
				)
			)
		);
		$this->assertSame( 0, $this->repository->count( array( 'search' => 'nothing like this' ) ) );
	}

	public function test_search_combines_with_the_status_filter() {
		$this->repository->insert( $this->entry( 'sent', 'Summary' ) );
		$this->repository->insert( $this->entry( 'failed', 'Summary' ) );

		$this->assertSame( 2, $this->repository->count( array( 'search' => 'Summary' ) ) );
		$this->assertSame(
			1,
			$this->repository->count(
				array(
					'status' => 'failed',
					'search' => 'Summary',
				)
			)
		);
		$this->assertSame(
			array( 'failed' ),
			wp_list_pluck(
				$this->repository->get_items(
					array(
						'status'   => 'failed',
						'per_page' => 10,
						'offset'   => 0,
						'search'   => 'Summary',
					)
				),
				'status'
			)
		);
	}

	public function test_search_treats_percent_and_underscore_as_text() {
		$this->repository->insert( $this->entry( 'sent', 'Save 100% today' ) );
		$this->repository->insert( $this->entry( 'sent', 'Save 100x today' ) );
		$this->repository->insert( $this->entry( 'sent', 'first_name' ) );
		$this->repository->insert( $this->entry( 'sent', 'firstXname' ) );

		$this->assertSame(
			array( 'Save 100% today' ),
			wp_list_pluck(
				$this->repository->get_items(
					array(
						'per_page' => 10,
						'offset'   => 0,
						'search'   => '100%',
					)
				),
				'subject'
			)
		);
		$this->assertSame(
			array( 'first_name' ),
			wp_list_pluck(
				$this->repository->get_items(
					array(
						'per_page' => 10,
						'offset'   => 0,
						'search'   => 'first_name',
					)
				),
				'subject'
			)
		);
	}

	public function test_search_handles_quotes_and_backslashes() {
		$this->repository->insert( $this->entry( 'sent', 'Re: "Quarterly" report' ) );
		$this->repository->insert( $this->entry( 'sent', 'Backup at C:\Temp' ) );

		$this->assertSame(
			array( 'Re: "Quarterly" report' ),
			wp_list_pluck(
				$this->repository->get_items(
					array(
						'per_page' => 10,
						'offset'   => 0,
						'search'   => '"Quarterly"',
					)
				),
				'subject'
			)
		);
		$this->assertSame(
			array( 'Backup at C:\Temp' ),
			wp_list_pluck(
				$this->repository->get_items(
					array(
						'per_page' => 10,
						'offset'   => 0,
						'search'   => 'C:\Temp',
					)
				),
				'subject'
			)
		);
	}

	public function test_search_paginates_the_matches() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->repository->insert( $this->entry( 'sent', "Summary {$i}" ) );
			$this->repository->insert( $this->entry( 'sent', "Invoice {$i}" ) );
		}

		$first_page  = $this->repository->get_items(
			array(
				'per_page' => 2,
				'offset'   => 0,
				'search'   => 'Summary',
			)
		);
		$second_page = $this->repository->get_items(
			array(
				'per_page' => 2,
				'offset'   => 2,
				'search'   => 'Summary',
			)
		);

		$this->assertSame( 5, $this->repository->count( array( 'search' => 'Summary' ) ) );
		$this->assertSame( array( 'Summary 5', 'Summary 4' ), wp_list_pluck( $first_page, 'subject' ) );
		$this->assertSame( array( 'Summary 3', 'Summary 2' ), wp_list_pluck( $second_page, 'subject' ) );
	}

	public function test_an_empty_search_keeps_the_whole_log() {
		$this->repository->insert( $this->entry( 'sent', 'One' ) );
		$this->repository->insert( $this->entry( 'failed', 'Two' ) );

		$this->assertSame( 2, $this->repository->count() );
		$this->assertCount(
			2,
			$this->repository->get_items(
				array(
					'per_page' => 10,
					'offset'   => 0,
				)
			)
		);
	}

	public function test_get_items_paginates() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->repository->insert( $this->entry( 'sent', "Mail {$i}" ) );
		}

		$first_page  = $this->repository->get_items( array( 'per_page' => 2 ) );
		$second_page = $this->repository->get_items(
			array(
				'per_page' => 2,
				'offset'   => 2,
			)
		);
		$last_page   = $this->repository->get_items(
			array(
				'per_page' => 2,
				'offset'   => 4,
			)
		);

		$this->assertSame( array( 'Mail 5', 'Mail 4' ), wp_list_pluck( $first_page, 'subject' ) );
		$this->assertSame( array( 'Mail 3', 'Mail 2' ), wp_list_pluck( $second_page, 'subject' ) );
		$this->assertSame( array( 'Mail 1' ), wp_list_pluck( $last_page, 'subject' ) );
	}

	public function test_get_items_sorts_by_date_in_both_directions() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'sent', 'Second', '2026-01-02 10:00:00' );
		$this->add_entry_at( 'sent', 'Third', '2026-01-03 10:00:00' );

		$ascending  = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'created_at',
				'order'    => 'asc',
			)
		);
		$descending = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'created_at',
				'order'    => 'desc',
			)
		);

		$this->assertSame( array( 'First', 'Second', 'Third' ), wp_list_pluck( $ascending, 'subject' ) );
		$this->assertSame( array( 'Third', 'Second', 'First' ), wp_list_pluck( $descending, 'subject' ) );
	}

	public function test_get_items_sorts_by_status_in_both_directions() {
		$this->add_entry_at( 'sent', 'Sent first', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'failed', 'Failed first', '2026-01-02 10:00:00' );
		$this->add_entry_at( 'sent', 'Sent second', '2026-01-03 10:00:00' );
		$this->add_entry_at( 'failed', 'Failed second', '2026-01-04 10:00:00' );

		$ascending  = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'status',
				'order'    => 'asc',
			)
		);
		$descending = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'status',
				'order'    => 'desc',
			)
		);

		$this->assertSame( array( 'Failed second', 'Failed first', 'Sent second', 'Sent first' ), wp_list_pluck( $ascending, 'subject' ) );
		$this->assertSame( array( 'Sent second', 'Sent first', 'Failed second', 'Failed first' ), wp_list_pluck( $descending, 'subject' ) );
	}

	public function test_get_items_sorts_the_status_filtered_entries() {
		$this->add_entry_at( 'sent', 'Sent first', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'failed', 'Failed', '2026-01-02 10:00:00' );
		$this->add_entry_at( 'sent', 'Sent second', '2026-01-03 10:00:00' );

		$items = $this->repository->get_items(
			array(
				'status'   => 'sent',
				'per_page' => 10,
				'orderby'  => 'created_at',
				'order'    => 'asc',
			)
		);

		$this->assertSame( array( 'Sent first', 'Sent second' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_paginates_the_sorted_entries() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->add_entry_at( 'sent', "Mail {$i}", sprintf( '2026-01-%02d 10:00:00', $i ) );
		}

		$first_page  = $this->repository->get_items(
			array(
				'per_page' => 2,
				'orderby'  => 'created_at',
				'order'    => 'asc',
			)
		);
		$second_page = $this->repository->get_items(
			array(
				'per_page' => 2,
				'offset'   => 2,
				'orderby'  => 'created_at',
				'order'    => 'asc',
			)
		);
		$last_page   = $this->repository->get_items(
			array(
				'per_page' => 2,
				'offset'   => 4,
				'orderby'  => 'created_at',
				'order'    => 'asc',
			)
		);

		$this->assertSame( array( 'Mail 1', 'Mail 2' ), wp_list_pluck( $first_page, 'subject' ) );
		$this->assertSame( array( 'Mail 3', 'Mail 4' ), wp_list_pluck( $second_page, 'subject' ) );
		$this->assertSame( array( 'Mail 5' ), wp_list_pluck( $last_page, 'subject' ) );
	}

	public function test_get_items_sorts_same_date_entries_by_id_in_the_same_direction() {
		$this->repository->insert( $this->entry( 'sent', 'First' ) );
		$this->repository->insert( $this->entry( 'sent', 'Second' ) );

		$ascending  = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'created_at',
				'order'    => 'asc',
			)
		);
		$descending = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'created_at',
				'order'    => 'desc',
			)
		);

		$this->assertSame( array( 'First', 'Second' ), wp_list_pluck( $ascending, 'subject' ) );
		$this->assertSame( array( 'Second', 'First' ), wp_list_pluck( $descending, 'subject' ) );
	}

	public function test_get_items_ignores_unknown_sort_values() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'failed', 'Second', '2026-01-02 10:00:00' );

		$items = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'created_at DESC; DROP TABLE smtp_logs',
				'order'    => 'sideways',
			)
		);

		$this->assertSame( array( 'Second', 'First' ), wp_list_pluck( $items, 'subject' ) );
		$this->assertSame( 2, $this->repository->count() );
	}

	public function test_get_items_forces_newest_first_for_an_unknown_column() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'sent', 'Second', '2026-01-02 10:00:00' );

		$items = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'unknown',
				'order'    => 'asc',
			)
		);

		$this->assertSame( array( 'Second', 'First' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_ignores_an_unknown_sort_direction() {
		$this->add_entry_at( 'sent', 'Sent', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'failed', 'Failed', '2026-01-02 10:00:00' );

		$items = $this->repository->get_items(
			array(
				'per_page' => 10,
				'orderby'  => 'status',
				'order'    => 'sideways',
			)
		);

		$this->assertSame( array( 'sent', 'failed' ), wp_list_pluck( $items, 'status' ) );
	}

	public function test_get_items_defaults_to_newest_first_when_sort_values_are_missing() {
		$this->add_entry_at( 'sent', 'First', '2026-01-01 10:00:00' );
		$this->add_entry_at( 'sent', 'Second', '2026-01-02 10:00:00' );

		$items = $this->repository->get_items( array( 'per_page' => 10 ) );

		$this->assertSame( array( 'Second', 'First' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_purge_deletes_only_old_entries() {
		global $wpdb;

		$this->repository->insert( $this->entry( 'sent', 'Old' ) );
		$this->repository->insert( $this->entry( 'sent', 'Recent' ) );

		$wpdb->update(
			$this->repository->get_table_name(),
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( 40 * DAY_IN_SECONDS ) ) ),
			array( 'subject' => 'Old' )
		);

		$this->repository->purge( 30 );

		$this->assertSame( array( 'Recent' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	public function test_purge_deletes_in_batches() {
		global $wpdb;

		$table  = $this->repository->get_table_name();
		$old    = gmdate( 'Y-m-d H:i:s', time() - ( 40 * DAY_IN_SECONDS ) );
		$values = implode( ',', array_fill( 0, Log_Repository::PURGE_BATCH_SIZE + 1, $wpdb->prepare( "(%s, 'to@example.org', 'Old', 'sent', '', 'smtp')", $old ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "INSERT INTO {$table} (created_at, recipient, subject, status, error, provider) VALUES {$values}" );
		$this->repository->insert( $this->entry( 'sent', 'Recent' ) );

		$deletes = array();
		$record  = static function ( $query ) use ( &$deletes ) {
			if ( 0 === stripos( $query, 'DELETE' ) ) {
				$deletes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $record );
		$deleted = $this->repository->purge( 30 );
		remove_filter( 'query', $record );

		$this->assertSame( Log_Repository::PURGE_BATCH_SIZE + 1, $deleted );
		$this->assertCount( 2, $deletes );
		$this->assertStringContainsString( 'ORDER BY created_at, id', $deletes[0] );
		$this->assertSame( array( 'Recent' ), wp_list_pluck( $this->get_logged_entries(), 'subject' ) );
	}

	public function test_purge_returns_false_when_a_query_fails() {
		global $wpdb;

		$this->repository->insert( $this->entry( 'sent', 'Old' ) );

		$break = static function ( $query ) {
			return 0 === stripos( $query, 'DELETE' ) ? 'DELETE FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = $this->repository->purge( -1 );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertFalse( $result );
	}

	public function test_clear_deletes_every_entry_in_batches() {
		global $wpdb;

		$table  = $this->repository->get_table_name();
		$values = implode( ',', array_fill( 0, Log_Repository::PURGE_BATCH_SIZE + 1, "(NOW(), 'to@example.org', 'Mail', 'sent', '', 'smtp')" ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "INSERT INTO {$table} (created_at, recipient, subject, status, error, provider) VALUES {$values}" );

		$deletes = array();
		$record  = static function ( $query ) use ( &$deletes ) {
			if ( 0 === stripos( $query, 'DELETE' ) ) {
				$deletes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $record );
		$deleted = $this->repository->clear();
		remove_filter( 'query', $record );

		$this->assertSame( Log_Repository::PURGE_BATCH_SIZE + 1, $deleted );
		$this->assertCount( 2, $deletes );
		$this->assertStringContainsString( 'LIMIT', $deletes[0] );
		$this->assertStringNotContainsString( 'TRUNCATE', implode( ' ', $deletes ) );
		$this->assertSame( 0, $this->repository->count() );
	}

	public function test_clear_returns_zero_for_an_empty_log() {
		$this->assertSame( 0, $this->repository->clear() );
	}

	public function test_clear_returns_false_when_a_query_fails() {
		global $wpdb;

		$this->repository->insert( $this->entry() );

		$break = static function ( $query ) {
			return 0 === stripos( $query, 'DELETE' ) ? 'DELETE FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors();
		$result   = $this->repository->clear();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertFalse( $result );
	}

	public function test_count_failed_since_counts_only_newer_failures() {
		global $wpdb;

		$this->repository->insert( $this->entry( 'failed' ) );
		$this->repository->insert( $this->entry( 'sent' ) );
		$this->repository->insert( $this->entry( 'failed', 'Old' ) );
		$wpdb->update(
			$this->repository->get_table_name(),
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - ( 2 * DAY_IN_SECONDS ) ) ),
			array( 'subject' => 'Old' )
		);

		$this->assertSame( 1, $this->repository->count_failed_since( gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		$this->assertSame( 2, $this->repository->count_failed_since( gmdate( 'Y-m-d H:i:s', time() - ( 3 * DAY_IN_SECONDS ) ) ) );
	}

	public function test_insert_stores_the_connection() {
		$entry                  = $this->entry();
		$entry['connection_id'] = 'sponsors';

		$this->repository->insert( $entry );

		$this->assertSame( 'sponsors', $this->get_logged_entries()[0]['connection_id'] );
	}

	public function test_insert_leaves_the_connection_empty_by_default() {
		$this->repository->insert( $this->entry() );

		$this->assertSame( '', $this->get_logged_entries()[0]['connection_id'] );
	}

	public function test_insert_keeps_an_entry_that_is_too_long_for_its_column() {
		global $wpdb;

		$entry              = $this->entry( 'sent', 'Newsletter' );
		$entry['recipient'] = str_repeat( 'reader@example.com, ', 3500 );
		$suppress           = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$logged = $this->get_logged_entries();
		$this->assertCount( 1, $logged );
		$this->assertSame( 'Newsletter', $logged[0]['subject'] );
		$this->assertSame( 65535, strlen( $logged[0]['recipient'] ) );
	}

	public function test_insert_keeps_an_entry_with_characters_the_table_can_not_store() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// Like a log table created on a site whose database has no utf8mb4.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} CONVERT TO CHARACTER SET utf8mb3" );
		$this->forget_table_charsets();

		$suppress = $wpdb->suppress_errors();
		$this->repository->insert( $this->entry( 'sent', "Your order \u{1F389} is ready" ) );
		$wpdb->suppress_errors( $suppress );

		$logged = $this->get_logged_entries();
		$this->assertCount( 1, $logged );
		$this->assertSame( 'Your order  is ready', $logged[0]['subject'] );
	}

	private function forget_table_charsets() {
		global $wpdb;

		// wpdb keeps the charset of each column for the whole request.

		foreach ( array( 'col_meta', 'table_charset' ) as $name ) {
			$property = new ReflectionProperty( $wpdb, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $wpdb, array() );
		}
	}

	public function test_insert_keeps_the_entry_when_the_table_has_no_connection_column_yet() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// Like a request that runs while another one still upgrades the table to the current schema.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN connection_id" );

		$entry                  = $this->entry( 'sent', 'Early email' );
		$entry['connection_id'] = 'sponsors';
		$suppress               = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 'Early email', $this->get_logged_entries()[0]['subject'] );
	}

	private const NEW_COLUMNS = array( 'cc', 'bcc', 'reply_to', 'from_address', 'content_type', 'message_id', 'duration_ms', 'headers', 'initiator', 'message', 'content_status' );

	private const ADDRESS_COLUMNS = array( 'recipient', 'cc', 'bcc', 'reply_to', 'from_address' );

	private function get_column_names(): array {
		global $wpdb;

		$table = $this->repository->get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return wp_list_pluck( $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A ), 'Field' );
	}

	private function drop_version_3_columns() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		$drops = implode(
			', ',
			array_map(
				static function ( $column ) {
					return "DROP COLUMN {$column}";
				},
				self::NEW_COLUMNS
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} {$drops}" );
	}

	public function test_get_items_does_not_load_the_message() {
		$this->repository->insert(
			$this->entry() + array(
				'message'        => 'Body',
				'content_status' => 'stored',
			)
		);

		$item = $this->repository->get_items()[0];

		$this->assertArrayNotHasKey( 'message', $item );
		$this->assertSame( 'stored', $item['content_status'] );
	}

	public function test_insert_keeps_the_message_out_when_the_table_has_no_content_status_column() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN content_status" );
		update_option( Log_Repository::DB_VERSION_OPTION, Log_Repository::DB_VERSION );

		$this->repository->insert(
			$this->entry( 'sent', 'Hello' ) + array(
				'message'        => 'Body',
				'content_status' => 'stored',
			)
		);

		$entries = $this->get_logged_entries();

		$this->assertCount( 1, $entries );
		$this->assertSame( 'Hello', $entries[0]['subject'] );
		$this->assertNull( $entries[0]['message'] );
	}

	public function test_maybe_upgrade_creates_the_version_3_columns() {
		foreach ( self::NEW_COLUMNS as $column ) {
			$this->assertContains( $column, $this->get_column_names(), $column );
		}
	}

	public function test_the_table_has_no_column_for_email_content() {
		$this->assertNotContains( 'message', $this->get_column_names() );
		$this->assertNotContains( 'attachments', $this->get_column_names() );
	}

	public function test_maybe_upgrade_from_version_2_keeps_the_entries_and_leaves_the_new_fields_empty() {
		$this->repository->insert( $this->entry( 'failed', 'Old email' ) );
		$this->drop_version_3_columns();
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		$this->repository->maybe_upgrade();

		$this->assertSame( '4', get_option( Log_Repository::DB_VERSION_OPTION ) );
		foreach ( self::NEW_COLUMNS as $column ) {
			$this->assertContains( $column, $this->get_column_names(), $column );
		}

		$entries = $this->get_logged_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'Old email', $entries[0]['subject'] );
		foreach ( self::NEW_COLUMNS as $column ) {
			$this->assertNull( $entries[0][ $column ], $column );
		}
	}

	public function test_maybe_upgrade_adds_the_new_columns_in_one_query() {
		$this->drop_version_3_columns();
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		$alters  = array();
		$collect = static function ( $query ) use ( &$alters ) {
			if ( 0 === stripos( ltrim( $query ), 'ALTER TABLE' ) ) {
				$alters[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $collect );
		$this->repository->maybe_upgrade();
		remove_filter( 'query', $collect );

		$this->assertCount( 1, $alters );
		$this->assertSame( count( self::NEW_COLUMNS ), substr_count( $alters[0], 'ADD COLUMN' ) );
		$this->assertSame( '4', get_option( Log_Repository::DB_VERSION_OPTION ) );
	}

	public function test_maybe_upgrade_does_not_alter_a_table_that_is_up_to_date() {
		$queries = array();
		$collect = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;

			return $query;
		};
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		add_filter( 'query', $collect );
		$this->repository->maybe_upgrade();
		remove_filter( 'query', $collect );

		$alters = array_filter(
			$queries,
			static function ( $query ) {
				return 0 === stripos( ltrim( $query ), 'ALTER TABLE' );
			}
		);
		$this->assertSame( array(), array_values( $alters ) );
	}

	public function test_maybe_upgrade_keeps_the_version_unsaved_when_the_columns_cannot_be_added() {
		$this->drop_version_3_columns();
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		// Like a database user that can not alter tables, or an ALTER that times out.
		$block = static function ( $query ) {
			return 0 === stripos( ltrim( $query ), 'ALTER TABLE' ) ? 'SELECT 1' : $query;
		};
		add_filter( 'query', $block, PHP_INT_MAX );
		$this->repository->maybe_upgrade();
		remove_filter( 'query', $block, PHP_INT_MAX );

		$this->assertSame( '2', get_option( Log_Repository::DB_VERSION_OPTION ) );
		$this->assertNotFalse( get_transient( Log_Repository::UPGRADE_LOCK ) );

		// The privacy lookup keeps working with the columns the table has.
		$entry              = $this->entry( 'sent', 'Still found' );
		$entry['recipient'] = 'jane@example.com';
		$this->repository->insert( $entry );
		$this->assertCount( 1, $this->repository->get_items_by_recipient( 'jane@example.com', 100 ) );
	}

	public function test_insert_stores_the_version_3_details() {
		$entry = $this->entry() + array(
			'cc'           => 'Cc Person <cc@example.org>',
			'bcc'          => 'bcc@example.org',
			'reply_to'     => 'Reply Person <reply@example.org>',
			'from_address' => 'WordPress <wordpress@example.org>',
			'content_type' => 'text/html',
			'message_id'   => '<abc123@example.org>',
			'duration_ms'  => 245,
		);

		$this->repository->insert( $entry );

		$row = $this->get_logged_entries()[0];
		$this->assertSame( 'Cc Person <cc@example.org>', $row['cc'] );
		$this->assertSame( 'bcc@example.org', $row['bcc'] );
		$this->assertSame( 'Reply Person <reply@example.org>', $row['reply_to'] );
		$this->assertSame( 'WordPress <wordpress@example.org>', $row['from_address'] );
		$this->assertSame( 'text/html', $row['content_type'] );
		$this->assertSame( '<abc123@example.org>', $row['message_id'] );
		$this->assertSame( '245', $row['duration_ms'] );
	}

	public function test_insert_leaves_missing_and_blank_details_empty() {
		$this->repository->insert(
			$this->entry() + array(
				'cc'          => '',
				'duration_ms' => null,
			)
		);

		$row = $this->get_logged_entries()[0];
		foreach ( self::NEW_COLUMNS as $column ) {
			$this->assertNull( $row[ $column ], $column );
		}
	}

	public function test_insert_keeps_the_entry_when_the_table_has_no_version_3_columns_yet() {
		global $wpdb;

		$this->drop_version_3_columns();

		$entry                  = $this->entry( 'sent', 'Early email' );
		$entry['connection_id'] = 'sponsors';
		$entry['cc']            = 'cc@example.org';
		$entry['duration_ms']   = 12;
		$suppress               = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$row = $this->get_logged_entries()[0];
		$this->assertSame( 'Early email', $row['subject'] );
		$this->assertSame( 'sponsors', $row['connection_id'] );
	}

	public function test_insert_keeps_the_entry_when_the_table_still_has_the_version_1_schema() {
		global $wpdb;

		$this->drop_version_3_columns();
		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN connection_id" );

		$entry                  = $this->entry( 'sent', 'Very early email' );
		$entry['connection_id'] = 'sponsors';
		$entry['cc']            = 'cc@example.org';
		$suppress               = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 'Very early email', $this->get_logged_entries()[0]['subject'] );
	}

	public function test_insert_keeps_the_details_of_the_columns_a_half_upgraded_table_has() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN message_id" );

		$entry               = $this->entry( 'sent', 'Half upgraded' );
		$entry['cc']         = 'Cc Person <cc@example.org>';
		$entry['message_id'] = '<id@example.org>';
		$suppress            = $wpdb->suppress_errors();
		$this->repository->insert( $entry );
		$wpdb->suppress_errors( $suppress );

		$logged = $this->get_logged_entries()[0];
		$this->assertSame( 'Half upgraded', $logged['subject'] );
		$this->assertSame( 'Cc Person <cc@example.org>', $logged['cc'] );
	}

	public function test_get_items_by_recipient_matches_the_address_in_every_address_column() {
		foreach ( self::ADDRESS_COLUMNS as $column ) {
			$entry              = $this->entry( 'sent', $column );
			$entry['recipient'] = 'other@example.org';
			$entry[ $column ]   = 'Jane <jane@example.com>';
			$this->repository->insert( $entry );
		}

		$entry       = $this->entry( 'sent', 'Not hers' );
		$entry['cc'] = 'ajane@example.com, j_ne@example.com';
		$this->repository->insert( $entry );

		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );

		$this->assertSame( self::ADDRESS_COLUMNS, wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_by_recipient_matches_an_address_inside_a_list_of_a_new_column() {
		$entry        = $this->entry( 'sent', 'In a list' );
		$entry['bcc'] = 'a@example.org, jane@example.com, b@example.org';
		$this->repository->insert( $entry );

		$this->assertCount( 1, $this->repository->get_items_by_recipient( 'jane@example.com', 100 ) );
	}

	public function test_get_items_by_recipient_reads_every_address_column_while_the_version_is_not_saved() {
		$entry              = $this->entry( 'sent', 'In the Bcc' );
		$entry['recipient'] = 'other@example.org';
		$entry['bcc']       = 'Jane <jane@example.com>';
		$this->repository->insert( $entry );

		// Like the minute after dbDelta() added the columns, or when it could not add all of them.
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );

		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );

		$this->assertSame( array( 'In the Bcc' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_by_recipient_reads_the_address_columns_that_exist() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN from_address" );

		$entry        = $this->entry( 'sent', 'In the Cc' );
		$entry['cc']  = 'jane@example.com';
		$entry['bcc'] = 'jane@example.com';
		$this->repository->insert( $entry );

		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );

		$this->assertSame( array( 'In the Cc' ), wp_list_pluck( $items, 'subject' ) );
	}

	public function test_get_items_by_recipient_sends_no_query_when_the_table_is_missing() {
		$this->drop_table();

		$selects = array();
		$collect = static function ( $query ) use ( &$selects ) {
			if ( 0 === stripos( ltrim( $query ), 'SELECT' ) ) {
				$selects[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $collect );
		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );
		remove_filter( 'query', $collect );

		$this->assertSame( array(), $items );
		$this->assertSame( array(), $selects );
	}

	public function test_get_items_by_recipient_only_reads_the_recipient_when_the_version_3_columns_are_missing() {
		$entry              = $this->entry( 'sent', 'Before version 3' );
		$entry['recipient'] = 'jane@example.com';
		$this->repository->insert( $entry );
		$this->drop_version_3_columns();
		update_option( Log_Repository::DB_VERSION_OPTION, '2' );

		$items = $this->repository->get_items_by_recipient( 'jane@example.com', 100 );

		$this->assertSame( array( 'Before version 3' ), wp_list_pluck( $items, 'subject' ) );
	}

	private function drop_table() {
		global $wpdb;

		$table = $this->repository->get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	public function test_maybe_upgrade_keeps_the_version_unsaved_when_the_table_cannot_be_created() {
		global $wpdb;

		$this->drop_table();
		delete_option( Log_Repository::DB_VERSION_OPTION );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		// Like a database user without the CREATE privilege.
		$block = static function ( $query ) {
			return false !== stripos( $query, 'CREATE' ) && false !== strpos( $query, 'smtp_logs' ) ? 'SELECT * FROM smtp_no_such_table' : $query;
		};
		add_filter( 'query', $block );
		$suppress = $wpdb->suppress_errors();
		$this->repository->maybe_upgrade();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $block );

		$this->assertFalse( get_option( Log_Repository::DB_VERSION_OPTION ) );

		// The next attempt waits instead of running on every request.
		$this->repository->maybe_upgrade();
		$this->assertFalse( get_option( Log_Repository::DB_VERSION_OPTION ) );

		delete_transient( Log_Repository::UPGRADE_LOCK );
		$this->repository->maybe_upgrade();
		$this->assertSame( Log_Repository::DB_VERSION, get_option( Log_Repository::DB_VERSION_OPTION ) );
		$this->assertFalse( get_transient( Log_Repository::UPGRADE_LOCK ) );
	}

	public function test_maybe_upgrade_waits_while_another_request_creates_the_table() {
		delete_option( Log_Repository::DB_VERSION_OPTION );
		set_transient( Log_Repository::UPGRADE_LOCK, '1', MINUTE_IN_SECONDS );

		$this->repository->maybe_upgrade();

		$this->assertFalse( get_option( Log_Repository::DB_VERSION_OPTION ) );
	}

	public function test_insert_creates_the_table_for_email_sent_before_init() {
		$this->drop_table();
		delete_option( Log_Repository::DB_VERSION_OPTION );
		delete_transient( Log_Repository::UPGRADE_LOCK );

		$this->repository->insert( $this->entry( 'sent', 'Early email' ) );

		$this->assertSame( 'Early email', $this->get_logged_entries()[0]['subject'] );
	}

	public function test_insert_recreates_a_table_dropped_after_the_upgrade() {
		global $wpdb;

		$this->drop_table();
		$this->assertSame( Log_Repository::DB_VERSION, get_option( Log_Repository::DB_VERSION_OPTION ) );

		$suppress = $wpdb->suppress_errors( true );
		$this->repository->insert( $this->entry( 'failed', 'After the drop' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 'After the drop', $this->get_logged_entries()[0]['subject'] );
	}

	private function add_site_entry( int $site_id, string $status, string $subject ) {
		switch_to_blog( $site_id );
		$this->create_log_table();
		$this->repository->insert(
			array(
				'recipient' => 'to@example.org',
				'subject'   => $subject,
				'status'    => $status,
				'error'     => '',
				'provider'  => 'smtp',
			)
		);
		restore_current_blog();
	}

	public function test_network_items_join_the_log_of_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$site = self::factory()->blog->create();
		$this->add_site_entry( get_current_blog_id(), 'sent', 'Main site' );
		$this->add_site_entry( $site, 'failed', 'Other site' );

		$tables = $this->repository->get_network_tables();
		$items  = $this->repository->get_network_items( $tables, '', 20, 0 );

		$this->assertArrayHasKey( $site, $tables );
		$this->assertSame( 2, $this->repository->count_network( $tables ) );
		$this->assertEqualSets( array( 'Main site', 'Other site' ), wp_list_pluck( $items, 'subject' ) );
		$this->assertEqualSets( array( get_current_blog_id(), $site ), array_map( 'intval', wp_list_pluck( $items, 'blog_id' ) ) );
	}

	public function test_network_items_filter_by_status_and_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$site = self::factory()->blog->create();
		$this->add_site_entry( get_current_blog_id(), 'sent', 'Main site' );
		$this->add_site_entry( $site, 'failed', 'Other site' );

		$tables = $this->repository->get_network_tables();

		$this->assertSame( 1, $this->repository->count_network( $tables, 'failed' ) );
		$this->assertSame( 'Other site', $this->repository->get_network_items( $tables, 'failed', 20, 0 )[0]['subject'] );
	}

	public function test_network_items_paginate() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$site = self::factory()->blog->create();
		$this->add_site_entry( get_current_blog_id(), 'sent', 'One' );
		$this->add_site_entry( $site, 'sent', 'Two' );
		$this->add_site_entry( $site, 'sent', 'Three' );

		$tables = $this->repository->get_network_tables();

		$this->assertCount( 2, $this->repository->get_network_items( $tables, '', 2, 0 ) );
		$this->assertCount( 1, $this->repository->get_network_items( $tables, '', 2, 2 ) );
	}

	public function test_network_tables_skip_sites_without_a_log_table() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$site = self::factory()->blog->create();

		$this->assertArrayNotHasKey( $site, $this->repository->get_network_tables() );
		$this->assertSame( array(), $this->repository->get_network_items( array(), '', 20, 0 ) );
		$this->assertSame( 0, $this->repository->count_network( array() ) );
	}

	public function test_network_items_page_across_sites_in_order() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$site = self::factory()->blog->create();
		$this->add_site_entry( get_current_blog_id(), 'sent', 'A1' );
		$this->add_site_entry( $site, 'sent', 'B1' );
		$this->add_site_entry( get_current_blog_id(), 'sent', 'A2' );
		$this->add_site_entry( $site, 'sent', 'B2' );
		$this->add_site_entry( get_current_blog_id(), 'sent', 'A3' );

		global $wpdb;
		foreach ( $this->repository->get_network_tables() as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s", '2026-01-01 00:00:00' ) );
		}

		$tables = $this->repository->get_network_tables();
		$all    = wp_list_pluck( $this->repository->get_network_items( $tables, '', 5, 0 ), 'subject' );

		$this->assertCount( 5, $all );
		$this->assertSame( array_slice( $all, 2, 2 ), wp_list_pluck( $this->repository->get_network_items( $tables, '', 2, 2 ), 'subject' ) );
		$this->assertSame( array_slice( $all, 4 ), wp_list_pluck( $this->repository->get_network_items( $tables, '', 2, 4 ), 'subject' ) );
	}

	public function test_network_count_adds_the_count_of_each_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$site = self::factory()->blog->create();
		$this->add_site_entry( get_current_blog_id(), 'sent', 'One' );
		$this->add_site_entry( $site, 'sent', 'Two' );
		$this->add_site_entry( $site, 'failed', 'Three' );

		$tables = $this->repository->get_network_tables();

		$this->assertSame( 3, $this->repository->count_network( $tables ) );
		$this->assertSame( 2, $this->repository->count_network( $tables, 'sent' ) );
		$this->assertSame( 1, $this->repository->count_network( $tables, 'failed' ) );
	}

	public function test_network_tables_leave_out_other_networks_and_inactive_sites() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$other_network = self::factory()->network->create();
		$other_site    = self::factory()->blog->create( array( 'network_id' => $other_network ) );
		$archived      = self::factory()->blog->create();
		$spam          = self::factory()->blog->create();
		$active        = self::factory()->blog->create();

		foreach ( array( $other_site, $archived, $spam, $active ) as $id ) {
			$this->add_site_entry( $id, 'sent', 'Site ' . $id );
		}
		update_blog_status( $archived, 'archived', 1 );
		update_blog_status( $spam, 'spam', 1 );

		$tables = $this->repository->get_network_tables();

		$this->assertArrayHasKey( $active, $tables );
		$this->assertArrayNotHasKey( $other_site, $tables );
		$this->assertArrayNotHasKey( $archived, $tables );
		$this->assertArrayNotHasKey( $spam, $tables );
	}

	public function test_network_items_join_sites_whose_tables_use_different_collations() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		global $wpdb;

		$site = self::factory()->blog->create();
		$this->add_site_entry( get_current_blog_id(), 'sent', 'Main site' );
		$this->add_site_entry( $site, 'sent', 'Other site' );

		$tables   = $this->repository->get_network_tables();
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$tables[ $site ]} CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$tables[ get_current_blog_id() ]} CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
		$wpdb->suppress_errors( $suppress );

		$items = $this->repository->get_network_items( $tables, '', 20, 0 );

		$this->assertEqualSets( array( 'Main site', 'Other site' ), wp_list_pluck( $items, 'subject' ) );

		// ALTER TABLE commits the transaction, also on a temporary table, so the site would stay for later tests.
		wp_delete_site( $site );
		self::commit_transaction();
	}
}
