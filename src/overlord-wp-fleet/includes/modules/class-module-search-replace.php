<?php
/**
 * /ovp/v1/search-replace — serialized-aware host rewrite (Better Search Replace
 * style) plus a bounded wp-content file pass. JSON blobs are str_replaced only —
 * never json_decode/re-encode (that kills Elementor `__dynamic__`).
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Module_Search_Replace extends Ovp_Module_Base {

	private const SKIP_OPTION_PREFIXES = array( 'mcp_bridge_', 'ovp_', '_ovp_' );

	/** Post meta that belongs to one image: a rename of another image must not touch it. */
	private const ATTACHMENT_META = array( '_wp_attached_file', '_wp_attachment_metadata' );

	/** Entries of the skipped and failed lists in one answer; the counts are always complete. */
	private const LIST_MAX = 100;

	private const BATCH_BYTES = 4194304;

	/** What Elementor generates again after its cache is cleared. */
	private const ELEMENTOR_CACHE = array( '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_elementor_global_css', '_elementor_assets_data' );

	private const TEXT_TYPES = array(
		'char',
		'varchar',
		'tinytext',
		'text',
		'mediumtext',
		'longtext',
		'tinyblob',
		'blob',
		'mediumblob',
		'longblob',
	);

	private const FILE_EXTS = array( 'php', 'css', 'js', 'json', 'html', 'htm', 'svg', 'txt', 'xml' );

	private const FILE_CAP = 2097152;

	private bool $filename_tokens = false;

	/**
	 * Optional walk restriction (1.7.0): only these post ids / tables / option names.
	 *
	 * @var array{post_ids: array<int, int>, tables: array<int, string>, option_names: array<int, string>}|null
	 */
	private ?array $scope = null;

	/** @var array<int, string> */
	private array $extra_skip_options = array();

	/** Set while one value is searched: the host was found, but only as the start of a longer host name. */
	private bool $longer_host = false;

	private bool $dry_run = true;

	/** The Elementor cache is cleared in this run: its rows are not rewritten, a rollback could not find them again. */
	private bool $clears_elementor = false;

	/** Tier a rollback of this run needs. */
	private string $tier = 'T2';

	/** @var array<int, array<string, mixed>> cells and files found but not written yet */
	private array $cells = array();
	/** @var array<int, array<string, mixed>> */
	private array $texts = array();
	private int $pending = 0;

	/** @var array<string, mixed> */
	private array $report = array();

	private function start( bool $dry_run, string $tier, bool $clear_elementor ): void {
		$this->clears_elementor = $clear_elementor && class_exists( '\Elementor\Plugin' );
		$this->dry_run = $dry_run;
		$this->tier    = $tier;
		$this->cells   = array();
		$this->texts   = array();
		$this->pending = 0;
		$this->report  = array( 'tables' => array(), 'rows' => 0, 'replacements' => 0, 'files' => array(), 'skipped' => 0, 'skipped_list' => array(), 'failed' => 0, 'failed_list' => array(), 'snapshot_ids' => array() );
	}

	private function note( string $list, array $entry ): void {
		++$this->report[ $list ];
		if ( count( $this->report[ $list . '_list' ] ) < self::LIST_MAX ) {
			$this->report[ $list . '_list' ][] = $entry;
		}
	}

	/** Write what is pending; count only what was written. */
	private function flush(): void {
		$cells = array( 'changed' => $this->cells, 'failed' => array(), 'snapshot_ids' => array() );
		$texts = array( 'changed' => $this->texts, 'failed' => array(), 'snapshot_ids' => array() );
		if ( ! $this->dry_run ) {
			$cells = Ovp_Change::write_cells( $this->cells, $this->tier );
			$texts = Ovp_Change::write_files( $this->texts, $this->tier );
		}
		foreach ( $cells['changed'] as $c ) {
			$this->report['tables'][ $c['table'] ] = ( $this->report['tables'][ $c['table'] ] ?? 0 ) + $c['count'];
			$this->report['replacements']         += $c['count'];
			++$this->report['rows'];
		}
		foreach ( $texts['changed'] as $f ) {
			$this->report['files'][ $f['rel'] ] = $f['count'];
		}
		foreach ( $cells['failed'] as $f ) {
			$this->note( 'failed', array( 'table' => $f['cell']['table'], 'column' => $f['cell']['col'], 'key' => $f['cell']['key'], 'reason' => $f['error'] ) );
		}
		foreach ( $texts['failed'] as $f ) {
			$this->note( 'failed', array( 'file' => $f['file']['rel'], 'reason' => $f['error'] ) );
		}
		$this->report['snapshot_ids'] = array_merge( $this->report['snapshot_ids'], $cells['snapshot_ids'], $texts['snapshot_ids'] );
		$this->cells                  = array();
		$this->texts                  = array();
		$this->pending                = 0;
	}

	private function hold( string $old, string $new ): void {
		$this->pending += strlen( $old ) + strlen( $new );
		if ( $this->pending > self::BATCH_BYTES ) {
			$this->flush();
		}
	}

	/**
	 * Replace file paths (not host prefixes). A path must be bounded so that `2026/02/file.png` does not
	 * hit `2026/02/file.png.webp`, `2026/02/file-1.png` or the same path below another site of a multisite.
	 *
	 * @param array<string, string> $pairs old path => new path, relative to the uploads folder
	 * @param array<int, string>    $extra_skip_options option_name values to leave untouched
	 * @return array<string, mixed> tables, rows, replacements, skipped, files, failed, failed_list, snapshot_ids, elementor_cleared
	 */
	public function rewrite_filename_pairs( array $pairs, bool $dry_run, array $extra_skip_options = array(), bool $clear_elementor = false ): array {
		$all = array();
		foreach ( $pairs as $from => $to ) {
			foreach ( array( '/', '\\/', '%2F', '%2f' ) as $slash ) {
				$all[ str_replace( '/', $slash, (string) $from ) ] = str_replace( '/', $slash, $to );
			}
		}
		uksort( $all, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$this->start( $dry_run, 'T1', $clear_elementor );
		$cleared = false;
		if ( array() === $all ) {
			return $this->report + array( 'elementor_cleared' => $cleared );
		}
		$this->filename_tokens    = true;
		$this->extra_skip_options = array_values( $extra_skip_options );
		try {
			$this->walk_database( $all );
			$this->flush();
			$cleared = ! $dry_run && $clear_elementor && $this->clear_elementor_cache();
			$this->walk_files( $all, array( WP_CONTENT_DIR . '/uploads/elementor/css' ) );
			$this->flush();
		} finally {
			$this->filename_tokens    = false;
			$this->extra_skip_options = array();
		}
		if ( ! $dry_run ) {
			wp_cache_flush();
		}
		return $this->report + array( 'elementor_cleared' => $cleared );
	}

	public function register_routes(): void {
		$this->route( 'POST', 'search-replace', array( $this, 'run' ) );
	}

	public function run( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 );
		}

		$body          = (array) $request->get_json_params();
		$searches      = $this->normalize_searches( $body['searches'] ?? null );
		$replace_host  = strtolower( trim( (string) ( $body['replace_host'] ?? '' ) ) );
		$dry_run       = ! array_key_exists( 'dry_run', $body ) || (bool) $body['dry_run'];
		$include_files = (bool) ( $body['include_files'] ?? false );
		$clear_el      = (bool) ( $body['clear_elementor'] ?? false );
		$confirm       = ! empty( $body['confirm'] );

		$scope = $this->parse_scope( $body['scope'] ?? null );
		if ( $scope instanceof WP_Error ) {
			return $scope;
		}
		if ( null !== $scope && $include_files ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'scope cannot be combined with include_files.', 400 );
		}

		if ( ! $dry_run && ! $confirm ) {
			return $this->error( 'mcp_bridge_confirm_required', 'search_replace apply needs confirm=true (dry_run defaults true).', 403 );
		}

		if ( array() === $searches ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'Provide non-empty "searches" hostnames.', 400 );
		}
		if ( '' === $replace_host || ! $this->is_hostname( $replace_host ) ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'Provide a valid "replace_host" hostname.', 400 );
		}

		$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( str_contains( $replace_host, '.dev' ) && $home_host !== $replace_host ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'replace_host .dev only when it already is the site home host (clone dest).', 400 );
		}
		if ( $home_host !== $replace_host ) {
			return $this->error(
				'mcp_bridge_host_mismatch',
				'replace_host must match the site home host (' . $home_host . ').',
				400
			);
		}

		usort(
			$searches,
			static function ( string $a, string $b ): int {
				return strlen( $b ) <=> strlen( $a );
			}
		);

		$pairs = $this->build_pairs( $searches, $replace_host );
		if ( array() === $pairs ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'No URL variants to replace.', 400 );
		}

		$this->scope = $scope;
		$this->start( $dry_run, 'T2', $clear_el );
		$elementor_cleared = false;
		try {
			$this->walk_database( $pairs );
			$this->flush();
			$elementor_cleared = ! $dry_run && $clear_el && $this->clear_elementor_cache();
			if ( $include_files ) {
				$this->walk_files( $pairs );
			}
			$this->flush();
		} finally {
			$this->scope = null;
		}
		$r = $this->report;

		if ( ! $dry_run ) {
			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}
		}

		return $this->success(
			array(
				'dry_run'            => $dry_run,
				'replace_host'       => $replace_host,
				'searches'           => $searches,
				'variants'           => array_keys( $pairs ),
				'tables'             => $r['tables'],
				'rows_changed'       => $r['rows'],
				'replacements'       => $r['replacements'],
				'skipped'            => $r['skipped'],
				'skipped_list'       => $r['skipped_list'],
				'failed'             => $r['failed'],
				'failed_list'        => $r['failed_list'],
				'files'              => $r['files'],
				'snapshot_ids'       => $r['snapshot_ids'],
				'elementor_cleared'  => $elementor_cleared,
				'scope'              => $scope,
			)
		);
	}

	/**
	 * @return array{post_ids: array<int, int>, tables: array<int, string>, option_names: array<int, string>}|WP_Error|null
	 */
	private function parse_scope( mixed $raw ): array|WP_Error|null {
		global $wpdb;
		if ( null === $raw ) {
			return null;
		}
		if ( ! is_array( $raw ) ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'scope must be an object.', 400 );
		}
		$ids = array();
		foreach ( is_array( $raw['post_ids'] ?? null ) ? $raw['post_ids'] : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$ids[] = (int) $id;
			}
		}
		$tables = array();
		foreach ( is_array( $raw['tables'] ?? null ) ? $raw['tables'] : array() as $t ) {
			$t = (string) $t;
			if ( ! $this->safe_ident( $t ) || ! str_starts_with( $t, (string) $wpdb->prefix ) ) {
				return $this->error( 'mcp_bridge_invalid_payload', 'scope.tables must be prefixed table names: ' . $t, 400 );
			}
			$tables[] = $t;
		}
		$names = array();
		foreach ( is_array( $raw['option_names'] ?? null ) ? $raw['option_names'] : array() as $n ) {
			if ( is_string( $n ) && '' !== $n ) {
				$names[] = $n;
			}
		}
		if ( array() === $ids && array() === $tables && array() === $names ) {
			return $this->error( 'mcp_bridge_invalid_payload', 'scope is present but empty; give post_ids, tables or option_names.', 400 );
		}
		return array(
			'post_ids'     => array_values( array_unique( $ids ) ),
			'tables'       => array_values( array_unique( $tables ) ),
			'option_names' => array_values( array_unique( $names ) ),
		);
	}

	/**
	 * Row filter for the current scope. null = table not walked, '' = whole table.
	 *
	 * @param array<int, string> $args appended prepare() args
	 */
	private function scope_clause( string $table, array &$args ): ?string {
		global $wpdb;
		if ( null === $this->scope ) {
			return '';
		}
		if ( in_array( $table, $this->scope['tables'], true ) ) {
			return '';
		}
		$ids = $this->scope['post_ids'];
		if ( array() !== $ids && $table === $wpdb->posts ) {
			return '`ID` IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
		}
		if ( array() !== $ids && $table === $wpdb->postmeta ) {
			return '`post_id` IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
		}
		$names = $this->scope['option_names'];
		if ( array() !== $names && $table === $wpdb->options ) {
			foreach ( $names as $n ) {
				$args[] = $n;
			}
			return '`option_name` IN (' . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')';
		}
		return null;
	}

	/**
	 * @param mixed $raw
	 * @return array<int, string>
	 */
	private function normalize_searches( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			$host = strtolower( trim( (string) $item ) );
			$host = preg_replace( '#^https?://#', '', $host ) ?? $host;
			$host = rtrim( $host, '/' );
			if ( '' === $host || ! $this->is_hostname( $host ) ) {
				continue;
			}
			if ( $host === strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) {
				continue;
			}
			$out[] = $host;
		}
		return array_values( array_unique( $out ) );
	}

	private function is_hostname( string $host ): bool {
		return (bool) preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/i', $host );
	}

	/**
	 * URL-prefix variants only — never bare host (keeps emails like info@example.com).
	 *
	 * @param array<int, string> $hosts
	 * @return array<string, string>
	 */
	private function build_pairs( array $hosts, string $replace_host ): array {
		$pairs = array();
		foreach ( $hosts as $host ) {
			$plain = array(
				'https://' . $host => 'https://' . $replace_host,
				'http://' . $host  => 'http://' . $replace_host,
				'//' . $host       => '//' . $replace_host,
			);
			foreach ( $plain as $from => $to ) {
				$pairs[ $from ] = $to;
				$pairs[ str_replace( '/', '\\/', $from ) ] = str_replace( '/', '\\/', $to );
			}
		}
		return $pairs;
	}

	/** @param array<string, string> $pairs */
	private function walk_database( array $pairs ): void {
		$pks = $this->primary_keys();
		foreach ( $this->text_columns() as $table => $columns ) {
			$probe = array();
			if ( null === $this->scope_clause( $table, $probe ) ) {
				continue;
			}
			$keys = $pks[ $table ] ?? array();
			foreach ( $columns as $column ) {
				$this->rewrite_column( $table, $column, $keys, $pairs );
			}
		}
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	private function text_columns(): array {
		global $wpdb;
		$db  = $wpdb->dbname;
		$sql = $wpdb->prepare(
			'SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
			WHERE TABLE_SCHEMA = %s AND DATA_TYPE IN (' . implode( ',', array_fill( 0, count( self::TEXT_TYPES ), '%s' ) ) . ')',
			$db,
			...self::TEXT_TYPES
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- identifiers from INFORMATION_SCHEMA, values prepared.
		$out  = array();
		$prefix = (string) $wpdb->prefix;
		$others = OVP_Db::foreign_prefixes();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$table = (string) ( $row['TABLE_NAME'] ?? '' );
			$col   = (string) ( $row['COLUMN_NAME'] ?? '' );
			if ( ! $this->safe_ident( $table ) || ! $this->safe_ident( $col ) ) {
				continue;
			}
			if ( '' === $prefix || ! str_starts_with( $table, $prefix ) ) {
				continue;
			}
			foreach ( $others as $other ) {
				if ( str_starts_with( strtolower( $table ), $other ) ) {
					continue 2;
				}
			}
			$out[ $table ][] = $col;
		}
		return $out;
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	private function primary_keys(): array {
		global $wpdb;
		$sql  = $wpdb->prepare(
			'SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
			WHERE TABLE_SCHEMA = %s AND CONSTRAINT_NAME = %s ORDER BY TABLE_NAME, ORDINAL_POSITION',
			$wpdb->dbname,
			'PRIMARY'
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- prepared schema lookup.
		$out  = array();
		$prefix = (string) $wpdb->prefix;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$table = (string) ( $row['TABLE_NAME'] ?? '' );
			$col   = (string) ( $row['COLUMN_NAME'] ?? '' );
			if ( ! $this->safe_ident( $table ) || ! $this->safe_ident( $col ) ) {
				continue;
			}
			if ( '' === $prefix || ! str_starts_with( $table, $prefix ) ) {
				continue;
			}
			$out[ $table ][] = $col;
		}
		return $out;
	}

	/**
	 * @param array<int, string>    $pk_cols
	 * @param array<string, string> $pairs
	 */
	private function rewrite_column( string $table, string $column, array $pk_cols, array $pairs ): void {
		global $wpdb;

		$likes = array();
		$args  = array();
		foreach ( array_keys( $pairs ) as $from ) {
			$likes[] = '`' . $column . '` LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $from ) . '%';
		}
		$select_cols = array_unique( array_merge( $pk_cols, array( $column ) ) );
		$is_postmeta = 1 === preg_match( '/^(?:\d+_)?postmeta$/', substr( $table, strlen( (string) $wpdb->prefix ) ) );
		if ( $wpdb->options === $table ) {
			$select_cols[] = 'option_name';
		} elseif ( $is_postmeta ) {
			$select_cols[] = 'meta_key';
		}
		$quoted = array();
		foreach ( $select_cols as $c ) {
			$quoted[] = '`' . $c . '`';
		}

		$scope_args   = array();
		$scope_clause = $this->scope_clause( $table, $scope_args );
		$where_sql    = '(' . implode( ' OR ', $likes ) . ')';
		if ( null !== $scope_clause && '' !== $scope_clause ) {
			$where_sql .= ' AND ' . $scope_clause;
			$args       = array_merge( $args, $scope_args );
		}
		$sql  = 'SELECT ' . implode( ',', $quoted ) . ' FROM `' . $table . '` WHERE ' . $where_sql;
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- table/column ident-checked; LIKE values prepared.

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( $wpdb->options === $table ) {
				$name = (string) ( $row['option_name'] ?? '' );
				foreach ( self::SKIP_OPTION_PREFIXES as $own ) {
					if ( str_starts_with( $name, $own ) ) {
						continue 2;
					}
				}
				if ( in_array( $name, $this->extra_skip_options, true ) ) {
					continue;
				}
			}
			if ( $this->filename_tokens && $is_postmeta && in_array( $row['meta_key'] ?? '', self::ATTACHMENT_META, true ) ) {
				continue;
			}
			if ( $this->clears_elementor && in_array( $row['meta_key'] ?? $row['option_name'] ?? '', self::ELEMENTOR_CACHE, true ) ) {
				continue;
			}
			$original          = (string) ( $row[ $column ] ?? '' );
			$count             = 0;
			$skipped           = false;
			$this->longer_host = false;
			$updated           = $this->replace_in_value( $original, $pairs, $count, $skipped );
			$key               = array();
			foreach ( $pk_cols as $pk ) {
				$key[ $pk ] = (string) $row[ $pk ];
			}
			$place = array( 'table' => $table, 'column' => $column, 'key' => $key );
			if ( $skipped ) {
				$this->note( 'skipped', $place + array( 'reason' => 'serialized_object_or_damaged' ) );
			} elseif ( $this->longer_host ) {
				$this->note( 'skipped', $place + array( 'reason' => 'part_of_a_longer_host' ) );
			}
			if ( $skipped || $count < 1 || $updated === $original ) {
				continue;
			}
			// Without a key the row cannot be addressed, and a changed key could not be rolled back.
			if ( array() === $key || isset( $key[ $column ] ) ) {
				$this->note( 'skipped', $place + array( 'reason' => array() === $key ? 'table_without_primary_key' : 'primary_key_column' ) );
				continue;
			}
			$this->cells[] = array( 'table' => $table, 'key' => $key, 'col' => $column, 'old' => $original, 'new' => (string) $updated, 'count' => $count );
			$this->hold( $original, (string) $updated );
		}
	}

	/**
	 * @param array<string, string> $pairs
	 */
	private function replace_in_value( mixed $value, array $pairs, int &$count, bool &$skipped ): mixed {
		if ( is_string( $value ) ) {
			if ( is_serialized( $value ) ) {
				if ( preg_match( '/(?:^|;|{)[OC]:/', $value ) ) {
					$skipped = true;
					return $value;
				}
				$un = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- intentional probe.
				if ( $un instanceof \__PHP_Incomplete_Class ) {
					$skipped = true;
					return $value;
				}
				if ( false !== $un || 'b:0;' === $value ) {
					$child_skip = false;
					$un         = $this->replace_in_value( $un, $pairs, $count, $child_skip );
					if ( $child_skip ) {
						$skipped = true;
						return $value;
					}
					return serialize( $un );
				}
				$skipped = true;
				return $value;
			}
			if ( $this->filename_tokens ) {
				return $this->replace_filename_token( $value, $pairs, $count );
			}
			return $this->replace_delimited( $value, $pairs, $count );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->replace_in_value( $item, $pairs, $count, $skipped );
				if ( $skipped ) {
					return $value;
				}
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			if ( $value instanceof \__PHP_Incomplete_Class ) {
				$skipped = true;
				return $value;
			}
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$value->{$key} = $this->replace_in_value( $item, $pairs, $count, $skipped );
				if ( $skipped ) {
					return $value;
				}
			}
			return $value;
		}
		return $value;
	}

	/**
	 * Replace URL prefixes only when the host ends there, so `https://example` cannot smash
	 * `https://example.com`. Every character that cannot be part of a host name ends it, and so does the
	 * full stop at the end of a sentence.
	 *
	 * @param array<string, string> $pairs
	 */
	private function replace_delimited( string $value, array $pairs, int &$count ): string {
		foreach ( $pairs as $from => $to ) {
			$offset = 0;
			while ( false !== ( $pos = stripos( $value, $from, $offset ) ) ) {
				$end = $pos + strlen( $from );
				if ( 1 === preg_match( '/\G(?:[A-Za-z0-9-]|\.[A-Za-z0-9])/', $value, $m, 0, $end ) ) {
					$this->longer_host = true;
					$offset            = $end;
					continue;
				}
				$value = substr_replace( $value, $to, $pos, strlen( $from ) );
				++$count;
				$offset = $pos + strlen( $to );
			}
		}
		return $value;
	}

	/**
	 * Whole-path swap. A following `.` / `-` / `_` keeps `2026/02/file.png.webp` and
	 * `2026/02/file-1.png` intact when the pair is only `2026/02/file.png`.
	 *
	 * @param array<string, string> $pairs
	 */
	private function replace_filename_token( string $value, array $pairs, int &$count ): string {
		foreach ( $pairs as $from => $to ) {
			if ( '' === $from || $from === $to ) {
				continue;
			}
			$offset = 0;
			$length = strlen( $from );
			while ( false !== ( $pos = strpos( $value, $from, $offset ) ) ) {
				$end  = $pos + $length;
				$next = $end < strlen( $value ) ? $value[ $end ] : '';
				if ( $this->is_filename_char( $next ) || ! $this->filename_boundary_before( $value, $pos ) ) {
					$offset = $end;
					continue;
				}
				$value = substr_replace( $value, $to, $pos, $length );
				++$count;
				$offset = $pos + strlen( $to );
			}
		}
		return $value;
	}

	private function is_filename_char( string $ch ): bool {
		if ( '' === $ch ) {
			return false;
		}
		return 1 === preg_match( '/[A-Za-z0-9_.-]/', $ch );
	}

	/**
	 * True when the path starts here: not glued to a longer name, and not below the uploads folder
	 * of another site (`uploads/sites/3/2026/02/name.png`).
	 * `%2F2026%2F02%2Fname.png` counts as a boundary even though the previous char is `F`.
	 */
	private function filename_boundary_before( string $value, int $pos ): bool {
		if ( $pos <= 0 ) {
			return true;
		}
		$before = substr( $value, max( 0, $pos - 40 ), min( 40, $pos ) );
		if ( 1 === preg_match( '#(?:/|%2F)sites(?:\\\\?/|%2F)(\d+)(?:\\\\?/|%2F)$#i', $before, $m ) ) {
			return is_multisite() && ! is_main_site() && get_current_blog_id() === (int) $m[1];
		}
		return ! $this->is_filename_char( $value[ $pos - 1 ] ) || 0 === strcasecmp( '%2F', substr( $before, -3 ) );
	}

	/**
	 * @param array<string, string>   $pairs
	 * @param array<int, string>|null $roots
	 */
	private function walk_files( array $pairs, ?array $roots = null ): void {
		$roots = $roots ?? array(
			WP_CONTENT_DIR . '/uploads',
			WP_CONTENT_DIR . '/themes',
			WP_CONTENT_DIR . '/plugins',
		);
		// Backups and staged files of this plugin, and the plugin itself.
		$private = array( (string) realpath( OVP_FLEET_DIR ) );
		foreach ( Ovp_Migrate_Util::PRIVATE_DIRS as $dir ) {
			$private[] = (string) realpath( WP_CONTENT_DIR . '/' . $dir );
		}
		$store     = OVP_Upload::base_dir();
		$private[] = is_string( $store ) ? $store : '';
		$private   = array_filter( $private );
		foreach ( $roots as $root ) {
			if ( ! is_dir( $root ) ) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( ! $file instanceof \SplFileInfo || ! $file->isFile() || $file->isLink() ) {
					continue;
				}
				$path         = $file->getPathname();
				$real         = realpath( $path );
				$content_root = realpath( WP_CONTENT_DIR );
				if ( ! is_string( $real ) || ! is_string( $content_root ) || ! Ovp_Net::path_inside( $real, $content_root ) ) {
					continue;
				}
				$path = $real;
				if ( str_contains( str_replace( '\\', '/', $path ), '/wp-mcp-bridge/' ) ) {
					continue;
				}
				foreach ( $private as $dir ) {
					if ( Ovp_Net::path_inside( $path, $dir ) ) {
						continue 2;
					}
				}
				$ext = strtolower( (string) $file->getExtension() );
				if ( ! in_array( $ext, self::FILE_EXTS, true ) ) {
					continue;
				}
				$size = (int) $file->getSize();
				if ( $size < 1 ) {
					continue;
				}
				$rel    = ltrim( str_replace( $content_root, '', $path ), '/\\' );
				$bytes  = '';
				$reason = null;
				if ( str_contains( $path, '/vendor/' ) || str_contains( $path, '/node_modules/' ) ) {
					$reason = 'vendor_folder';
				} elseif ( $size > self::FILE_CAP ) {
					$reason = 'file_over_2_mb';
				} else {
					$bytes = @file_get_contents( $path );
					if ( ! is_string( $bytes ) ) {
						$reason = 'unreadable';
					} elseif ( str_contains( $bytes, "\0" ) ) {
						$reason = 'binary_content';
					}
				}
				if ( null !== $reason ) {
					if ( $this->file_has_match( $path, $pairs ) ) {
						$this->note( 'skipped', array( 'file' => $rel, 'reason' => $reason ) );
					}
					continue;
				}
				$count             = 0;
				$skipped           = false;
				$this->longer_host = false;
				$updated           = $this->replace_in_value( $bytes, $pairs, $count, $skipped );
				if ( $skipped || $this->longer_host ) {
					$this->note( 'skipped', array( 'file' => $rel, 'reason' => $skipped ? 'serialized_object_or_damaged' : 'part_of_a_longer_host' ) );
				}
				if ( $skipped || $count < 1 || ! is_string( $updated ) || $updated === $bytes ) {
					continue;
				}
				$this->texts[] = array( 'path' => $path, 'rel' => $rel, 'old' => $bytes, 'new' => $updated, 'count' => $count );
				$this->hold( $bytes, $updated );
			}
		}
	}

	/**
	 * Whether a file that is not rewritten holds something to replace. Read in parts, because it can be large.
	 * A file that cannot be read counts as a match: nobody knows what it holds.
	 *
	 * @param array<string, string> $pairs
	 */
	private function file_has_match( string $path, array $pairs ): bool {
		$fh = @fopen( $path, 'rb' );
		if ( false === $fh ) {
			return true;
		}
		$count = 0;
		$part  = '';
		while ( 0 === $count && ! feof( $fh ) ) {
			$more = fread( $fh, 1048576 );
			if ( false === $more ) {
				$count = 1;
				break;
			}
			$part = substr( $part, -1024 ) . $more; // A match can lie across two parts.
			if ( $this->filename_tokens ) {
				$this->replace_filename_token( $part, $pairs, $count );
			} else {
				$this->replace_delimited( $part, $pairs, $count );
			}
		}
		fclose( $fh );
		return $count > 0;
	}

	private function clear_elementor_cache(): bool {
		if ( ! class_exists( '\Elementor\Plugin' ) ) {
			return false;
		}
		$plugin = \Elementor\Plugin::$instance;
		if ( ! isset( $plugin->files_manager ) || ! is_object( $plugin->files_manager ) ) {
			return false;
		}
		if ( ! method_exists( $plugin->files_manager, 'clear_cache' ) ) {
			return false;
		}
		$plugin->files_manager->clear_cache();
		return true;
	}

	private function safe_ident( string $name ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9_]+$/', $name );
	}
}
