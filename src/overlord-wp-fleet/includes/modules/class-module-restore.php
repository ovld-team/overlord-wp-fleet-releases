<?php
/**
 * /ovp/v1/restore/* - put chosen tables of a restore-grade backup (backup/sql) back on the same site.
 *
 * - restore/check   whether each table can be restored, and why not. Reads only.
 * - restore/load    fills a staged table beside the live one: the CREATE statement, then the INSERT lines of the dump.
 * - restore/verify  row count and CHECKSUM TABLE of a staged table.
 * - restore/commit  swaps all staged tables in with one RENAME TABLE. When the front page answered before and fails
 *                   after, the old tables are renamed back.
 * - restore/abort   drops every staged and old table that a restore of this site left.
 *
 * Until the commit the site never sees the staged tables. The master drives the steps (server/src/restore.ts) and
 * takes a fresh dump of the live tables just before the commit.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Module_Restore extends Ovp_Module_Backup {

	private const MAX_TABLES = 200;

	public function register_routes(): void {
		$this->route( 'POST', 'restore/check', array( $this, 'check' ) );
		$this->route( 'POST', 'restore/load', array( $this, 'load' ) );
		$this->route( 'POST', 'restore/verify', array( $this, 'verify' ) );
		$this->route( 'POST', 'restore/commit', array( $this, 'commit' ) );
		$this->route( 'POST', 'restore/abort', array( $this, 'abort' ) );
	}

	/**
	 * Body: tables[].
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request
	 */
	public function check( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$tables = $this->string_list( $request->get_json_params()['tables'] ?? null );
		if ( array() === $tables || count( $tables ) > self::MAX_TABLES ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'Send 1 to ' . self::MAX_TABLES . ' table names.', 400 );
		}
		$db = $this->connect();
		if ( $db instanceof WP_Error ) {
			return $db;
		}
		$out = array();
		foreach ( $tables as $table ) {
			$exists = $this->table_exists( $db, $table );
			$reason = $this->blocked( $db, $table );
			$out[]  = array(
				'table'   => $table,
				'exists'  => $exists,
				'rows'    => $exists && null === $reason ? (int) $this->value( $db, 'SELECT COUNT(*) FROM ' . $this->quote_ident( $table ) ) : null,
				'blocked' => $reason,
			);
		}
		$db->close();
		return $this->success( array( 'tables' => $out ) );
	}

	/**
	 * Body: run, table and one of
	 *   create   base64 of the CREATE TABLE statement of the dump: starts the staged table
	 *   content  base64 of INSERT lines of the dump; more=true when the last line continues in the next call
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request
	 */
	public function load( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 );
		}
		$body  = (array) $request->get_json_params();
		$run   = $this->run_id( $body );
		$table = $this->str( $body['table'] ?? '' );
		$db    = $this->connect();
		if ( $db instanceof WP_Error ) {
			return $db;
		}
		$reason = null === $run ? 'bad run id' : $this->blocked( $db, $table );
		if ( null === $run || null !== $reason ) {
			return $this->error( 'ovp_restore_blocked', "$table: $reason", 409 );
		}
		$stage = $this->quote_ident( self::staged_name( $run, 'n', $table ) );
		$part  = $this->part_file( $run );
		if ( $part instanceof WP_Error ) {
			return $part;
		}

		if ( isset( $body['create'] ) ) {
			$sql  = (string) base64_decode( $this->str( $body['create'] ), true );
			$head = 'CREATE TABLE ' . $this->quote_ident( $table ) . ' (';
			if ( ! str_starts_with( $sql, $head ) ) {
				return $this->error( 'ovp_restore_bad_dump', "The dump has no CREATE TABLE statement for $table.", 400 );
			}
			if ( 1 === preg_match( '/^\s*CONSTRAINT .* FOREIGN KEY /m', $sql ) ) {
				return $this->error( 'ovp_restore_blocked', "$table: it has a foreign key in the backup", 409 );
			}
			@unlink( $part );
			$this->run_sql( $db, "DROP TABLE IF EXISTS $stage" );
			$this->run_sql( $db, "CREATE TABLE $stage (" . substr( $sql, strlen( $head ) ) );
			return $this->success( array( 'created' => true ) );
		}

		$raw = base64_decode( $this->str( $body['content'] ?? '' ), true );
		if ( false === $raw || '' === $raw ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'content must be base64 of INSERT lines.', 400 );
		}
		if ( ! empty( $body['more'] ) ) {
			if ( strlen( $raw ) !== file_put_contents( $part, $raw, FILE_APPEND | LOCK_EX ) ) {
				return $this->error( 'ovp_restore_failed', 'The private folder of the plugin is not writable or full.', 500 );
			}
			return $this->success( array( 'rows' => 0 ) );
		}
		if ( is_file( $part ) ) {
			$raw = file_get_contents( $part ) . $raw;
			@unlink( $part );
		}
		$head = 'INSERT INTO ' . $this->quote_ident( $table ) . ' (';
		$rows = 0;
		$db->begin_transaction();
		foreach ( explode( "\n", $raw ) as $line ) { // The dump escapes line breaks inside values: one line is one row.
			if ( '' === $line ) {
				continue;
			}
			if ( ! str_starts_with( $line, $head ) ) {
				return $this->error( 'ovp_restore_bad_dump', "A line of the dump is not an INSERT into $table.", 400 ); // Closes the connection: nothing of this call is kept.
			}
			$this->run_sql( $db, "INSERT INTO $stage (" . substr( $line, strlen( $head ) ) );
			++$rows;
		}
		if ( ! $db->commit() ) {
			throw new \RuntimeException( "Commit failed for $table: " . $db->error );
		}
		return $this->success( array( 'rows' => $rows ) );
	}

	/**
	 * Body: run, table. checksum_table is null for the options table: the dump leaves the private options of this
	 * plugin out, so its checksum never equals the one of the live table.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request
	 */
	public function verify( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 );
		}
		$body  = (array) $request->get_json_params();
		$run   = $this->run_id( $body );
		$table = $this->str( $body['table'] ?? '' );
		$db    = $this->connect();
		if ( $db instanceof WP_Error ) {
			return $db;
		}
		$stage = self::staged_name( (string) $run, 'n', $table );
		if ( null === $run || ! $this->table_exists( $db, $stage ) ) {
			return $this->error( 'ovp_restore_not_staged', "$table is not staged.", 409 );
		}
		return $this->success(
			array(
				'rows'           => (int) $this->value( $db, 'SELECT COUNT(*) FROM ' . $this->quote_ident( $stage ) ),
				'checksum_table' => $table === $wpdb->options ? null : $this->checksum_table( $db, $stage ),
			)
		);
	}

	/**
	 * Body: run, tables[].
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request
	 */
	public function commit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		global $wpdb;
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 );
		}
		$body   = (array) $request->get_json_params();
		$run    = $this->run_id( $body );
		$tables = array_values( array_unique( $this->string_list( $body['tables'] ?? null ) ) );
		if ( null === $run || array() === $tables || count( $tables ) > self::MAX_TABLES ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'Send run and tables.', 400 );
		}
		$db = $this->connect();
		if ( $db instanceof WP_Error ) {
			return $db;
		}
		$swap = array();
		$back = array();
		$old  = array();
		foreach ( $tables as $table ) {
			$reason = $this->blocked( $db, $table );
			if ( null !== $reason ) {
				return $this->error( 'ovp_restore_blocked', "$table: $reason. Nothing was changed.", 409 );
			}
			$stage = self::staged_name( $run, 'n', $table );
			if ( ! $this->table_exists( $db, $stage ) ) {
				return $this->error( 'ovp_restore_not_staged', "$table is not staged. Nothing was changed.", 409 );
			}
			$live   = $this->quote_ident( $table );
			$stage  = $this->quote_ident( $stage );
			$back[] = "$live TO $stage"; // In this order: the live name is free before the old table takes it again.
			if ( $this->table_exists( $db, $table ) ) {
				$aside  = $this->quote_ident( self::staged_name( $run, 'o', $table ) );
				$swap[] = "$live TO $aside";
				$back[] = "$aside TO $live";
				$old[]  = $aside;
			}
			$swap[] = "$stage TO $live";
		}

		$before = 'skipped';
		$worked = null === $this->health_probe( $before ) && 'ok' === $before;
		if ( in_array( $wpdb->options, $tables, true ) && $this->table_exists( $db, $wpdb->options ) ) {
			$this->keep_private_options( $db, $this->quote_ident( self::staged_name( $run, 'n', $wpdb->options ) ) );
		}
		$this->run_sql( $db, 'RENAME TABLE ' . implode( ', ', $swap ) ); // All or nothing.
		wp_cache_flush();

		$after = 'skipped';
		$bad   = $this->health_probe( $after );
		if ( $worked && null !== $bad ) {
			$this->run_sql( $db, 'RENAME TABLE ' . implode( ', ', $back ) );
			wp_cache_flush();
			return $this->error( 'ovp_restore_reverted', 'The site failed with the restored tables, so the previous tables are back: ' . $this->str( $bad['error_msg'] ?? '' ), 409 );
		}
		foreach ( $old as $name ) {
			$db->query( "DROP TABLE IF EXISTS $name" ); // What fails here goes with the next restore/abort.
		}
		return $this->success( array( 'restored' => $tables, 'probe_before' => $before, 'probe' => $after ) );
	}

	/** @param WP_REST_Request<array<string, mixed>> $request */
	public function abort( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		unset( $request );
		$db = $this->connect();
		if ( $db instanceof WP_Error ) {
			return $db;
		}
		$n = 0;
		foreach ( $this->table_names( $db, array(), array() ) as $name ) {
			if ( str_starts_with( $name, self::staged_prefix() ) ) {
				$this->run_sql( $db, 'DROP TABLE IF EXISTS ' . $this->quote_ident( $name ) );
				++$n;
			}
		}
		$dir = OVP_Upload::sub_dir( 'tmp' );
		foreach ( is_string( $dir ) ? (array) glob( $dir . '/restore-*.part' ) : array() as $file ) {
			@unlink( (string) $file );
		}
		return $this->success( array( 'dropped' => $n ) );
	}

	/** Why this table cannot be swapped, or null. */
	private function blocked( mysqli $db, string $table ): ?string {
		global $wpdb;
		$base = (string) $wpdb->base_prefix;
		if ( ! str_starts_with( $table, $base ) || strlen( $table ) > 64 || $table === $base ) {
			return 'it is not a table of this WordPress (prefix ' . $base . ')';
		}
		if ( str_ends_with( $table, 'ovp_nonces' ) ) {
			return 'it holds the replay protection of the Overlord plugin';
		}
		foreach ( OVP_Db::foreign_prefixes() as $other ) {
			if ( str_starts_with( strtolower( $table ), $other ) ) {
				return 'it belongs to another WordPress in this database';
			}
		}
		if ( is_multisite() ) {
			if ( $table === $wpdb->sitemeta ) {
				return 'it holds the settings of the whole network';
			}
			if ( $table !== $wpdb->options && 1 === preg_match( '/^' . preg_quote( $base, '/' ) . '(\d+_)?options$/D', $table ) ) {
				return 'it holds the options of another site of the network';
			}
		}
		$name = "'" . $db->real_escape_string( $table ) . "'";
		if ( null !== $this->value( $db, "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = $name AND TABLE_TYPE <> 'BASE TABLE'" ) ) {
			return 'it is a view';
		}
		if ( null !== $this->value( $db, "SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL AND (TABLE_NAME = $name OR REFERENCED_TABLE_NAME = $name) LIMIT 1" ) ) {
			return 'it has a foreign key, or a foreign key points to it';
		}
		if ( null !== $this->value( $db, "SELECT 1 FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = $name LIMIT 1" ) ) {
			return 'it has a trigger, which the backup does not hold';
		}
		return null;
	}

	/**
	 * The dump leaves out the options of this plugin (keys, connection, tier cap). They stay as they are on the site,
	 * and the plugin stays active, so the master can still reach it.
	 */
	private function keep_private_options( mysqli $db, string $stage ): void {
		global $wpdb;
		$live    = $this->quote_ident( $wpdb->options );
		$private = 'NOT (' . Ovp_Migrate_Util::PRIVATE_OPTIONS_SQL . ')';
		$this->run_sql( $db, "DELETE FROM $stage WHERE $private" );
		$this->run_sql( $db, "INSERT INTO $stage (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM $live WHERE $private" );

		$self   = plugin_basename( OVP_FLEET_DIR . 'overlord-wp-fleet.php' );
		$active = "SELECT option_value FROM %s WHERE option_name = 'active_plugins'";
		$now    = maybe_unserialize( (string) $this->value( $db, sprintf( $active, $live ) ) );
		$then   = maybe_unserialize( (string) $this->value( $db, sprintf( $active, $stage ) ) );
		if ( is_array( $now ) && in_array( $self, $now, true ) && ( ! is_array( $then ) || ! in_array( $self, $then, true ) ) ) {
			$then = array_merge( is_array( $then ) ? array_values( $then ) : array(), array( $self ) );
			sort( $then );
			$value = "'" . $db->real_escape_string( serialize( $then ) ) . "'";
			$this->run_sql( $db, "DELETE FROM $stage WHERE option_name = 'active_plugins'" );
			$this->run_sql( $db, "INSERT INTO $stage (option_name, option_value, autoload) VALUES ('active_plugins', $value, 'yes')" );
		}
	}

	/** @param array<string, mixed> $body */
	private function run_id( array $body ): ?string {
		$run = $this->str( $body['run'] ?? '' );
		return 1 === preg_match( '/^[0-9a-f]{8}$/D', $run ) ? $run : null;
	}

	/** Another WordPress in the same database has another prefix, so its staged tables are never touched. */
	private static function staged_prefix(): string {
		global $wpdb;
		return 'ovpr_' . substr( md5( (string) $wpdb->base_prefix ), 0, 8 ) . '_';
	}

	/** $kind: n = staged new table, o = old table after the swap. 41 characters, whatever the length of the name. */
	private static function staged_name( string $run, string $kind, string $table ): string {
		return self::staged_prefix() . $run . '_' . $kind . '_' . substr( md5( $table ), 0, 16 );
	}

	private function part_file( string $run ): string|WP_Error {
		$dir = OVP_Upload::sub_dir( 'tmp' );
		return $dir instanceof WP_Error ? $dir : $dir . '/restore-' . $run . '.part';
	}

	private function table_exists( mysqli $db, string $table ): bool {
		$name = "'" . $db->real_escape_string( $table ) . "'";
		return null !== $this->value( $db, "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = $name AND TABLE_TYPE = 'BASE TABLE'" );
	}

	/** First column of the first row, null when there is none. */
	private function value( mysqli $db, string $sql ): ?string {
		$res = $this->run_sql( $db, $sql );
		$row = $res instanceof mysqli_result ? $res->fetch_row() : null;
		if ( $res instanceof mysqli_result ) {
			$res->free();
		}
		return is_array( $row ) && isset( $row[0] ) ? (string) $row[0] : null;
	}

	private function run_sql( mysqli $db, string $sql ): mysqli_result|bool {
		$res = $db->query( $sql );
		if ( false === $res ) {
			throw new \RuntimeException( 'Restore: ' . $db->error );
		}
		return $res;
	}
}
