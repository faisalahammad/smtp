<?php
/**
 * Class WordPress\SMTP\Log_Repository
 *
 * @package smtp
 */

namespace WordPress\SMTP;

// The email log lives in its own table, so direct queries are expected here. The table name is
// built from the trusted `$wpdb->prefix` and every dynamic value goes through `$wpdb->prepare()`.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Stores and queries the email log.
 *
 * @since 1.2.0
 */
class Log_Repository {

	/**
	 * Number of sites with a log the network log reads.
	 *
	 * @since 1.4.0
	 */
	const NETWORK_SITE_LIMIT = 100;

	/**
	 * Current version of the log table schema.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Version 3 adds the email details columns, version 4 the message content columns.
	 */
	const DB_VERSION = '4';

	/**
	 * Name of the option that stores the installed schema version.
	 *
	 * @since 1.2.0
	 */
	const DB_VERSION_OPTION = 'smtp_db_version';

	/**
	 * Name of the transient that stops several requests from creating the table at once, and
	 * delays the next attempt after a failure.
	 *
	 * @since 1.3.0
	 */
	const UPGRADE_LOCK = 'smtp_db_upgrade_lock';

	/**
	 * Number of entries deleted per query by the purge.
	 *
	 * @since 1.3.0
	 */
	const PURGE_BATCH_SIZE = 1000;

	/**
	 * Columns of schema version 3 that the logger fills in.
	 *
	 * The table also has `headers` and `initiator`, which stay empty until the features that use them are
	 * added.
	 *
	 * @since 1.4.0
	 */
	const DETAIL_COLUMNS = array( 'cc', 'bcc', 'reply_to', 'from_address', 'content_type', 'message_id', 'duration_ms', 'message', 'content_status' );

	/**
	 * Columns that schema versions 3 and 4 add. `headers` and `initiator` are not filled yet.
	 *
	 * @since 1.4.0
	 */
	const NEW_COLUMNS = array(
		'cc'             => 'text',
		'bcc'            => 'text',
		'reply_to'       => 'text',
		'from_address'   => 'text',
		'content_type'   => 'varchar(100)',
		'message_id'     => 'varchar(255)',
		'duration_ms'    => 'int(10) unsigned',
		'headers'        => 'longtext',
		'initiator'      => 'varchar(191)',
		'message'        => 'longtext',
		'content_status' => 'varchar(20)',
	);

	/**
	 * Value of `content_status` for an entry whose message body is stored.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_STORED = 'stored';

	/**
	 * Value of `content_status` for an email that must never have its body stored, such as a
	 * password reset. The column stays NULL when the setting was off.
	 *
	 * @since 1.4.0
	 */
	const CONTENT_PROTECTED = 'protected';

	/**
	 * Columns that hold email addresses, which a privacy request can match.
	 *
	 * @since 1.4.0
	 */
	const ADDRESS_COLUMNS = array( 'recipient', 'cc', 'bcc', 'reply_to', 'from_address' );

	/**
	 * Returns the full table name.
	 *
	 * @since 1.2.0
	 *
	 * @return string Table name.
	 */
	public function get_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'smtp_logs';
	}

	/**
	 * Creates or updates the table when the stored schema version is outdated.
	 *
	 * @since 1.2.0
	 */
	public function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}

		// Right after an update many requests arrive at once, and only one of them needs to run dbDelta.
		if ( get_transient( self::UPGRADE_LOCK ) ) {
			return;
		}
		set_transient( self::UPGRADE_LOCK, '1', MINUTE_IN_SECONDS );

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $this->get_table_name();
		$charset = $wpdb->get_charset_collate();

		$this->add_new_columns();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				recipient text NOT NULL,
				subject text NOT NULL,
				status varchar(10) NOT NULL,
				error text NOT NULL,
				provider varchar(50) NOT NULL,
				connection_id varchar(50) NOT NULL DEFAULT '',
				cc text,
				bcc text,
				reply_to text,
				from_address text,
				content_type varchar(100),
				message_id varchar(255),
				duration_ms int(10) unsigned,
				headers longtext,
				initiator varchar(191),
				message longtext,
				content_status varchar(20),
				PRIMARY KEY  (id),
				KEY status (status),
				KEY created_at (created_at)
			) {$charset};"
		);

		// Without the table (for example when the database user cannot create tables), the version is
		// not saved, so the table is created later. The lock keeps that to one attempt an hour instead
		// of one per request.
		// dbDelta() adds each new column with its own query and does not say when one failed, so check
		// the columns too. An old table keeps working: insert() and the privacy lookup use what it has.
		$columns = $this->get_column_names();
		if ( array() === $columns || array() !== array_diff( array_keys( self::NEW_COLUMNS ), $columns ) ) {
			set_transient( self::UPGRADE_LOCK, '1', HOUR_IN_SECONDS );

			return;
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		delete_transient( self::UPGRADE_LOCK );
	}

	/**
	 * Adds the missing new columns to an existing table in one query.
	 *
	 * Without this, dbDelta() adds them one at a time, and on MySQL 5.7 each query can rebuild the table. When
	 * this query fails, dbDelta() still adds them.
	 *
	 * @since 1.4.0
	 */
	private function add_new_columns() {
		global $wpdb;

		$columns = $this->get_column_names();
		$missing = array_diff_key( self::NEW_COLUMNS, array_flip( $columns ) );

		// No columns means no table yet, which dbDelta() creates.
		if ( array() === $columns || array() === $missing ) {
			return;
		}

		$clauses = array();
		foreach ( $missing as $column => $type ) {
			$clauses[] = "ADD COLUMN {$column} {$type}";
		}

		$table    = $this->get_table_name();
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- The names and types are constants.
		$wpdb->query( "ALTER TABLE {$table} " . implode( ', ', $clauses ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Inserts a log entry.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Accepts the columns of DETAIL_COLUMNS.
	 *
	 * @param array $entry Entry with `recipient`, `subject`, `status`, `error`, `provider` and, optionally,
	 *                     `connection_id` and the columns of DETAIL_COLUMNS. Empty details are not stored.
	 */
	public function insert( array $entry ) {
		// Email sent before init, for example on plugins_loaded, arrives before the table is created.
		// Once the table exists this only reads an autoloaded option.
		$this->maybe_upgrade();

		$row = array(
			'created_at'    => current_time( 'mysql', true ),
			'recipient'     => $entry['recipient'],
			'subject'       => $entry['subject'],
			'status'        => $entry['status'],
			'error'         => $entry['error'],
			'provider'      => $entry['provider'],
			'connection_id' => $entry['connection_id'] ?? '',
		);

		// A detail the email does not have stays NULL, like in the entries logged before version 3.
		foreach ( self::DETAIL_COLUMNS as $column ) {
			if ( isset( $entry[ $column ] ) && '' !== $entry[ $column ] ) {
				$row[ $column ] = $entry[ $column ];
			}
		}

		if ( false !== $this->insert_row( $row ) ) {
			return;
		}

		if ( $this->table_exists() ) {
			// The table can still have an older schema while another request upgrades it (version 2 has no
			// detail columns, version 1 has no `connection_id` either), or an upgrade that failed can have
			// added only some columns. The entry is kept with the columns the table has instead of lost,
			// and when that fails too (a detail too long for its column) with the basic columns only.
			$columns = $this->get_column_names();
			$known   = array_intersect_key( $row, array_flip( $columns ) );

			// The message is only kept with its status, which the export needs to show it.
			if ( ! in_array( 'message', $columns, true ) || ! in_array( 'content_status', $columns, true ) ) {
				unset( $known['message'], $known['content_status'] );
			}

			foreach ( array( $known, array_diff_key( $known, array_flip( self::DETAIL_COLUMNS ) ) ) as $attempt ) {
				if ( false !== $this->insert_row( $attempt ) ) {
					return;
				}
			}

			return;
		}

		// The table was removed after it was created, so it is created again, once.
		delete_option( self::DB_VERSION_OPTION );
		$this->maybe_upgrade();

		if ( $this->table_exists() ) {
			$this->insert_row( $row );
		}
	}

	/**
	 * Inserts a row of the log table.
	 *
	 * @since 1.3.0
	 * @since 1.4.0 Fits the values to their columns when wpdb refuses them.
	 *
	 * @param array $row Column values, all strings.
	 * @return int|false Number of rows inserted, or false on error.
	 */
	private function insert_row( array $row ) {
		global $wpdb;

		$result = $wpdb->insert( $this->get_table_name(), $row, array_fill( 0, count( $row ), '%s' ) );
		if ( false !== $result ) {
			return $result;
		}

		// wpdb refuses the whole row when a value does not fit its column, for example an emoji in a
		// table that is not utf8mb4, or recipients longer than the column. Fitted, the entry is kept.
		$fitted = $this->fit_row( $row );

		return $fitted === $row ? false : $wpdb->insert( $this->get_table_name(), $fitted, array_fill( 0, count( $fitted ), '%s' ) );
	}

	/**
	 * Removes the characters a column can not store and shortens values that are too long for it.
	 *
	 * @since 1.4.0
	 *
	 * @param array $row Column values, all strings.
	 * @return array Values that fit their columns. A value wpdb can not check is kept as it is.
	 */
	private function fit_row( array $row ): array {
		global $wpdb;

		foreach ( $row as $column => $value ) {
			$fitted = $wpdb->strip_invalid_text_for_column( $this->get_table_name(), $column, $value );
			if ( is_string( $fitted ) ) {
				$row[ $column ] = $fitted;
			}
		}

		return $row;
	}

	/**
	 * Returns whether the log table exists.
	 *
	 * Uses SHOW COLUMNS instead of SHOW TABLES, which does not list temporary tables.
	 *
	 * @since 1.3.0
	 *
	 * @return bool Whether the table exists.
	 */
	private function table_exists(): bool {
		return array() !== $this->get_column_names();
	}

	/**
	 * Returns the names of the columns of the log table.
	 *
	 * Uses SHOW COLUMNS instead of SHOW TABLES, which does not list temporary tables.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Column names. Empty when the table does not exist.
	 */
	private function get_column_names(): array {
		global $wpdb;

		$table    = $this->get_table_name();
		$suppress = $wpdb->suppress_errors( true );
		$columns  = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		$wpdb->suppress_errors( $suppress );

		return is_array( $columns ) ? $columns : array();
	}

	/**
	 * Returns a page of log entries, sorted by date or status.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Takes a single array of query arguments.
	 *
	 * @param array $args {
	 *     Query arguments.
	 *
	 *     @type string $status   Optional. Status to filter by, or an empty string for all.
	 *     @type string $search   Optional. Text to look for in the recipient, subject and error columns.
	 *     @type string $orderby  Optional. Column to sort by: `created_at` or `status`. Default `created_at`.
	 *     @type string $order    Optional. Sort direction: `asc` or `desc`. Default `desc`.
	 *     @type int    $per_page Optional. Entries per page. Default 20.
	 *     @type int    $offset   Optional. Offset. Default 0.
	 * }
	 * @return array[] Entries.
	 */
	public function get_items( array $args = array() ): array {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'orderby'  => 'created_at',
				'order'    => 'desc',
				'per_page' => 20,
				'offset'   => 0,
			)
		);

		// An unknown column means newest first, whatever the direction says.
		if ( ! in_array( $args['orderby'], array( 'created_at', 'status' ), true ) ) {
			$args['orderby'] = 'created_at';
			$args['order']   = 'desc';
		}

		$direction = 'asc' === strtolower( (string) $args['order'] ) ? 'ASC' : 'DESC';

		// The ID keeps pages deterministic when two entries share a timestamp or status.
		$order_by = 'status' === $args['orderby']
			? "status {$direction}, created_at DESC, id DESC"
			: "created_at {$direction}, id {$direction}";

		$table                  = $this->get_table_name();
		list( $where, $values ) = $this->get_where( $args );

		// A list never shows the long columns, and a page of message bodies can use a lot of memory.
		$columns = array_diff( $this->get_column_names(), array( 'headers', 'message', 'attachments' ) );
		// No columns means no table. Never fall back to `*`, which includes the message.
		if ( array() === $columns ) {
			return array();
		}

		$select = implode( ', ', $columns );

		$values[] = (int) $args['per_page'];
		$values[] = (int) $args['offset'];

		$items = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One placeholder per filter value, plus limit and offset.
			$wpdb->prepare(
				"SELECT {$select} FROM {$table}{$where} ORDER BY {$order_by} LIMIT %d OFFSET %d",
				$values
			),
			ARRAY_A
		);

		return is_array( $items ) ? $items : array();
	}

	/**
	 * Counts log entries.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Takes a single array of query arguments.
	 *
	 * @param array $args Optional. `status` and `search`, see get_items().
	 * @return int Number of entries.
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$table                  = $this->get_table_name();
		list( $where, $values ) = $this->get_where( $args );

		$query = "SELECT COUNT(*) FROM {$table}{$where}";

		if ( array() !== $values ) {
			$query = $wpdb->prepare( $query, $values );
		}

		return (int) $wpdb->get_var( $query );
	}

	/**
	 * Counts the entries per status, ignoring the status filter of the query.
	 *
	 * The status tabs of the log still show how many entries the other filters match once a
	 * status is selected, so the status itself is not part of the query.
	 *
	 * @since 1.4.0
	 *
	 * @param array $args Query arguments, see get_items(). `status` is ignored.
	 * @return array{all: int, sent: int, failed: int} Number of entries per status.
	 */
	public function get_status_counts( array $args = array() ): array {
		global $wpdb;

		unset( $args['status'] );

		list( $where, $values ) = $this->get_where( $args );
		$table                  = $this->get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per filter.
		$query = $values ? $wpdb->prepare( "SELECT status, COUNT(*) AS total FROM {$table}{$where} GROUP BY status", $values ) : "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status";

		$rows   = $wpdb->get_results( $query, ARRAY_A );
		$counts = array(
			'all'    => 0,
			'sent'   => 0,
			'failed' => 0,
		);

		if ( ! is_array( $rows ) ) {
			return $counts;
		}

		foreach ( $rows as $row ) {
			$total          = (int) $row['total'];
			$counts['all'] += $total;

			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = $total;
			}
		}

		return $counts;
	}

	/**
	 * Returns the WHERE clause of a query, with the values for its placeholders.
	 *
	 * The search matches the text anywhere in the recipient, the subject and the error, so a
	 * partial address or subject is enough. `esc_like()` keeps `%` and `_` typed by the user
	 * literal instead of turning them into wildcards.
	 *
	 * @since 1.4.0
	 *
	 * @param array $args Query arguments, see get_items().
	 * @return array{0: string, 1: string[]} Clause with its leading `WHERE` (empty when nothing is filtered), and the values.
	 */
	private function get_where( array $args ): array {
		global $wpdb;

		$status = (string) ( $args['status'] ?? '' );
		$search = (string) ( $args['search'] ?? '' );

		$conditions = array();
		$values     = array();

		if ( '' !== $status ) {
			$conditions[] = 'status = %s';
			$values[]     = $status;
		}

		if ( '' !== $search ) {
			$like         = '%' . $wpdb->esc_like( $search ) . '%';
			$conditions[] = '(recipient LIKE %s OR subject LIKE %s OR error LIKE %s)';
			$values[]     = $like;
			$values[]     = $like;
			$values[]     = $like;
		}

		if ( array() === $conditions ) {
			return array( '', array() );
		}

		return array( ' WHERE ' . implode( ' AND ', $conditions ), $values );
	}

	/**
	 * Returns the log tables of the sites of the network that have one.
	 *
	 * Only active sites of the current network are read. The list is not limited to
	 * NETWORK_SITE_LIMIT, so sites without a log do not use up the limit of the caller.
	 *
	 * @since 1.4.0
	 *
	 * @return string[] Table names keyed by site ID, in site ID order.
	 */
	public function get_network_tables(): array {
		global $wpdb;

		// One query for every site. The names are compared in lower case, as some servers store them that way.
		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( 'smtp_logs' ) ) );
		$found = array_flip( array_map( 'strtolower', $found ) );

		// The table of site 1 has no number in its name.
		$pattern  = '/^' . preg_quote( strtolower( $wpdb->base_prefix ), '/' ) . '(?:(\d+)_)?smtp_logs$/';
		$site_ids = array();
		foreach ( array_keys( $found ) as $name ) {
			if ( preg_match( $pattern, (string) $name, $matches ) ) {
				$site_ids[] = isset( $matches[1] ) ? (int) $matches[1] : 1;
			}
		}

		// get_sites() reads an empty `site__in` as every site.
		if ( array() === $site_ids ) {
			return array();
		}

		/**
		 * Site IDs, because of the `ids` fields argument.
		 *
		 * @var int[] $ids
		 */
		$ids = get_sites(
			array(
				'fields'     => 'ids',
				'site__in'   => $site_ids,
				'number'     => 0,
				'orderby'    => 'id',
				'network_id' => get_current_network_id(),
				'archived'   => 0,
				'deleted'    => 0,
				'spam'       => 0,
			)
		);

		$tables = array();
		foreach ( $ids as $id ) {
			$table = $wpdb->get_blog_prefix( $id ) . 'smtp_logs';

			if ( isset( $found[ strtolower( $table ) ] ) ) {
				$tables[ (int) $id ] = $table;
			}
		}

		return $tables;
	}

	/**
	 * Returns a page of log entries of several sites, newest first.
	 *
	 * Each site returns only its newest `$offset + $per_page` entries, so its `created_at` index
	 * is used and the result that is sorted again stays small. It grows with the page number: page 50
	 * of 100 sites sorts 100,000 rows.
	 *
	 * @since 1.4.0
	 *
	 * @param string[] $tables   Table names keyed by site ID, from get_network_tables().
	 * @param string   $status   Status to filter by, or an empty string for all.
	 * @param int      $per_page Entries per page.
	 * @param int      $offset   Offset.
	 * @return array[] Entries, each with a `blog_id`.
	 */
	public function get_network_items( array $tables, string $status, int $per_page, int $offset ): array {
		global $wpdb;

		if ( array() === $tables ) {
			return array();
		}

		$limit   = absint( $per_page ) + absint( $offset );
		$selects = array();
		foreach ( $tables as $site_id => $table ) {
			// The text columns are converted, because tables of different sites can use different
			// collations and MySQL refuses to combine those in one result.
			$select = $wpdb->prepare( "SELECT %d AS blog_id, id, created_at, CONVERT( recipient USING utf8mb4 ) AS recipient, CONVERT( subject USING utf8mb4 ) AS subject, CONVERT( status USING utf8mb4 ) AS status, CONVERT( error USING utf8mb4 ) AS error, CONVERT( provider USING utf8mb4 ) AS provider FROM {$table}", $site_id );

			if ( '' !== $status ) {
				$select .= $wpdb->prepare( ' WHERE status = %s', $status );
			}

			// The version 1 table has no `connection_id` column, so it is not selected.
			$selects[] = '(' . $select . ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ')';
		}

		$query = 'SELECT * FROM (' . implode( ' UNION ALL ', $selects ) . ') AS network_logs ORDER BY created_at DESC, blog_id DESC, id DESC LIMIT ' . absint( $per_page ) . ' OFFSET ' . absint( $offset );
		$items = $wpdb->get_results( $query, ARRAY_A );

		return is_array( $items ) ? $items : array();
	}

	/**
	 * Counts the log entries of several sites.
	 *
	 * Each site returns one row with its own count, and those are added.
	 *
	 * @since 1.4.0
	 *
	 * @param string[] $tables Table names keyed by site ID, from get_network_tables().
	 * @param string   $status Status to filter by, or an empty string for all.
	 * @return int Number of entries.
	 */
	public function count_network( array $tables, string $status = '' ): int {
		global $wpdb;

		if ( array() === $tables ) {
			return 0;
		}

		$selects = array();
		foreach ( $tables as $table ) {
			$select = "SELECT COUNT(*) AS total FROM {$table}";

			if ( '' !== $status ) {
				$select .= $wpdb->prepare( ' WHERE status = %s', $status );
			}

			$selects[] = $select;
		}

		return (int) $wpdb->get_var( 'SELECT SUM(total) FROM (' . implode( ' UNION ALL ', $selects ) . ') AS network_counts' );
	}

	/**
	 * Counts the failed emails logged after a date.
	 *
	 * @since 1.2.0
	 *
	 * @param string $since GMT date in MySQL format.
	 * @return int Number of failed emails.
	 */
	public function count_failed_since( string $since ): int {
		global $wpdb;

		$table = $this->get_table_name();

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed' AND created_at > %s", $since ) );
	}

	/**
	 * Returns the entries that name an email address, oldest first.
	 *
	 * An entry names the address when it is in the recipients, Cc, Bcc, Reply-To or From of the email.
	 * It reads the address columns the table has: before schema version 3 is complete only the recipients exist.
	 *
	 * @since 1.2.0
	 * @since 1.4.0 Also matches the Cc, Bcc, Reply-To and From addresses.
	 *
	 * @param string   $email  Email address.
	 * @param int      $limit  Maximum number of entries.
	 * @param int      $offset          Offset.
	 * @param string[] $address_columns Optional. Address columns to search. Default all of them.
	 * @return array[] Entries.
	 */
	public function get_items_by_recipient( string $email, int $limit, int $offset = 0, array $address_columns = self::ADDRESS_COLUMNS ): array {
		global $wpdb;

		$table    = $this->get_table_name();
		$patterns = $this->get_recipient_patterns( $email );
		// The columns the table has, not the saved version: the version is saved late, or never when an
		// upgrade fails, and a request must not skip an address column that exists.
		$columns = array_values( array_intersect( self::ADDRESS_COLUMNS, $address_columns, $this->get_column_names() ) );
		if ( array() === $columns ) {
			return array();
		}

		$clauses = array();
		$args    = array();

		// The column names are constants, so they are safe to put in the query.
		foreach ( $columns as $column ) {
			$clauses[] = "({$column} = %s OR {$column} LIKE %s OR {$column} LIKE %s OR {$column} LIKE %s OR {$column} LIKE %s OR {$column} LIKE %s OR {$column} LIKE %s)";
			$args      = array_merge( $args, $patterns );
		}

		$args[] = $limit;
		$args[] = $offset;
		$where  = implode( ' OR ', $clauses );

		$items = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per value of get_recipient_patterns() for each column, plus limit and offset.
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id ASC LIMIT %d OFFSET %d", $args ),
			ARRAY_A
		);

		return is_array( $items ) ? $items : array();
	}

	/**
	 * Deletes entries by ID.
	 *
	 * @since 1.2.0
	 *
	 * @param int[] $ids Entry IDs.
	 * @return int Number of deleted entries.
	 */
	public function delete( array $ids ): int {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( array() === $ids ) {
			return 0;
		}

		$table        = $this->get_table_name();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d placeholder per ID.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) );
	}

	/**
	 * Returns the provider of the newest entry.
	 *
	 * @since 1.2.0
	 *
	 * @return string Provider, or an empty string when the log is empty.
	 */
	public function get_latest_provider(): string {
		global $wpdb;

		$table = $this->get_table_name();

		return (string) $wpdb->get_var( "SELECT provider FROM {$table} ORDER BY id DESC LIMIT 1" );
	}

	/**
	 * Deletes entries older than the given number of days.
	 *
	 * Entries are deleted in batches: on a large log one query could lock the table for a long time,
	 * or time out and delete nothing. Each batch is kept even if a later one fails.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Deletes in batches and returns the number of deleted entries.
	 *
	 * @param int $days Number of days to keep.
	 * @return int|false Number of deleted entries, or false when a query failed.
	 */
	public function purge( int $days ) {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		return $this->delete_in_batches( $wpdb->prepare( 'created_at < %s', $cutoff ), 'created_at, id' );
	}

	/**
	 * Removes stored message bodies older than a number of days. The entries stay.
	 *
	 * @since 1.4.0
	 *
	 * @param int $days Number of days to keep.
	 * @return int|false Number of changed entries, or false when a query failed.
	 */
	public function purge_content( int $days ) {
		global $wpdb;

		$columns = $this->get_column_names();
		if ( ! in_array( 'message', $columns, true ) || ! in_array( 'content_status', $columns, true ) ) {
			return 0;
		}

		$table   = $this->get_table_name();
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$changed = 0;

		do {
			// The table name comes from get_table_name().
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET message = NULL, content_status = NULL WHERE created_at < %s AND content_status = %s ORDER BY created_at, id LIMIT %d", $cutoff, self::CONTENT_STORED, self::PURGE_BATCH_SIZE ) );

			if ( false === $count ) {
				return false;
			}

			$changed += $count;
		} while ( self::PURGE_BATCH_SIZE === $count );

		return $changed;
	}

	/**
	 * Deletes every entry.
	 *
	 * Uses the same batches as the purge, instead of a `TRUNCATE` or one unbounded `DELETE`.
	 *
	 * @since 1.3.0
	 *
	 * @return int|false Number of deleted entries, or false when a query failed.
	 */
	public function clear() {
		return $this->delete_in_batches( '1=1', 'id' );
	}

	/**
	 * Deletes the entries that match a condition, one batch at a time.
	 *
	 * @since 1.3.0
	 *
	 * @param string $where Prepared SQL condition.
	 * @param string $order Columns to order by. A fixed order keeps the batches safe under statement based replication.
	 * @return int|false Number of deleted entries, or false when a query failed.
	 */
	private function delete_in_batches( string $where, string $order ) {
		global $wpdb;

		$table   = $this->get_table_name();
		$deleted = 0;

		do {
			// The condition is prepared by the caller and the order is a fixed string.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$where} ORDER BY {$order} LIMIT %d", self::PURGE_BATCH_SIZE ) );

			if ( false === $count ) {
				return false;
			}

			$deleted += $count;
		} while ( self::PURGE_BATCH_SIZE === $count );

		return $deleted;
	}

	/**
	 * Returns the values that match an address in a column that holds addresses.
	 *
	 * The columns hold a comma separated list where each address is either `email` or
	 * `Name <email>`. The address must match a whole entry, so `bob@example.com` does not
	 * match `jbob@example.com`.
	 *
	 * @since 1.2.0
	 *
	 * @param string $email Email address.
	 * @return string[] The exact address, followed by six `LIKE` patterns.
	 */
	private function get_recipient_patterns( string $email ): array {
		global $wpdb;

		$like = $wpdb->esc_like( $email );

		return array(
			$email,
			'%<' . $like . '>%',
			$like . ',%',
			'%,' . $like,
			'%, ' . $like,
			'%,' . $like . ',%',
			'%, ' . $like . ',%',
		);
	}
}
