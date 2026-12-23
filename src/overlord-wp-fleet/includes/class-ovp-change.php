<?php
/**
 * Before-values of changes that are wider than one meta or option value: whole posts, single table cells, files.
 * They live in the OVP_Meta_Snapshots store and meta/rollback puts them back.
 *
 * Snapshot shape: { kind: 'change', tier, posts[], posts_hash, cells[], files[] }
 *  - posts[]  {id, post: raw row|null, meta: [[key, value]], terms: {taxonomy: [term id]}}
 *  - cells[]  {table, key: {column: value}, col, old, after: sha256 of the written value}
 *  - files[]  {path, rel, backup: OVP_Upload::backup_file id|null (the file did not exist), after: sha256|null (deleted)};
 *             with keep: true the write did not touch the file, but the old state needs it
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class Ovp_Change {

	/** Before-values held in memory for one snapshot; a snapshot file is capped at 16 MB. */
	private const BATCH_BYTES = 4194304;
	private const BATCH_CELLS = 2000;

	// -- before a write ------------------------------------------------------------------------

	/**
	 * Save the state of whole posts before a write. A WP_Error means: do not write.
	 *
	 * @param array<int, int>                  $ids
	 * @param array<int, array<string, mixed>> $files
	 */
	public static function snapshot_posts( array $ids, string $tier, array $files = array() ): string|WP_Error {
		return OVP_Meta_Snapshots::save( array( 'kind' => 'change', 'tier' => $tier, 'posts' => self::posts_state( $ids ), 'posts_hash' => '', 'cells' => array(), 'files' => $files ) );
	}

	/**
	 * Record the state after the write, so that a rollback can see a later edit.
	 *
	 * @param array<int, int>                       $created posts that the write added
	 * @param array<int, array<string, mixed>>|null $files   replaces the file list when given
	 */
	public static function seal_posts( string $snapshot_id, array $created = array(), ?array $files = null ): void {
		$s = OVP_Meta_Snapshots::load( $snapshot_id );
		if ( ! is_array( $s ) ) {
			return;
		}
		$posts = (array) $s['posts'];
		foreach ( $created as $id ) {
			$posts[] = array( 'id' => $id, 'post' => null, 'meta' => array(), 'terms' => array() );
		}
		$fields = array( 'posts' => $posts, 'posts_hash' => self::hash( self::posts_state( array_column( $posts, 'id' ) ) ) );
		if ( null !== $files ) {
			$fields['files'] = $files;
		}
		OVP_Meta_Snapshots::amend( $snapshot_id, $fields );
	}

	/**
	 * Write table cells, each batch behind its own snapshot.
	 *
	 * @param array<int, array{table:string,key:array<string,string>,col:string,old:string,new:string}> $cells
	 * @return array{changed:array<int,array<string,mixed>>,failed:array<int,array<string,mixed>>,snapshot_ids:array<int,string>}
	 */
	public static function write_cells( array $cells, string $tier ): array {
		$out   = array( 'changed' => array(), 'failed' => array(), 'snapshot_ids' => array() );
		$batch = array();
		$bytes = 0;
		foreach ( $cells as $cell ) {
			if ( array() !== $batch && ( $bytes + strlen( $cell['old'] ) > self::BATCH_BYTES || count( $batch ) >= self::BATCH_CELLS ) ) {
				self::write_batch( $batch, $tier, $out );
				$batch = array();
				$bytes = 0;
			}
			$batch[] = $cell;
			$bytes  += strlen( $cell['old'] );
		}
		if ( array() !== $batch ) {
			self::write_batch( $batch, $tier, $out );
		}
		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $batch
	 * @param array<string, mixed>             $out
	 */
	private static function write_batch( array $batch, string $tier, array &$out ): void {
		global $wpdb;
		$rows = array();
		foreach ( $batch as $c ) {
			$rows[] = array( 'table' => $c['table'], 'key' => $c['key'], 'col' => $c['col'], 'old' => $c['old'], 'after' => hash( 'sha256', $c['new'] ) );
		}
		$snap = OVP_Meta_Snapshots::save( array( 'kind' => 'change', 'tier' => $tier, 'posts' => array(), 'posts_hash' => '', 'cells' => $rows, 'files' => array() ) );
		if ( $snap instanceof WP_Error ) {
			foreach ( $batch as $c ) {
				$out['failed'][] = array( 'cell' => $c, 'error' => $snap->get_error_message() );
			}
			return;
		}
		$done = array();
		foreach ( $batch as $i => $c ) {
			$n = $wpdb->update( $c['table'], array( $c['col'] => $c['new'] ), $c['key'] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( 1 === $n ) {
				$done[]           = $rows[ $i ];
				$out['changed'][] = $c;
			} else {
				$out['failed'][] = array( 'cell' => $c, 'error' => false === $n ? 'The database refused the new value.' : 'The row did not change.' );
			}
		}
		if ( array() === $done ) {
			OVP_Meta_Snapshots::mark_rolled_back( $snap );
			return;
		}
		if ( count( $done ) < count( $rows ) ) {
			OVP_Meta_Snapshots::amend( $snap, array( 'cells' => $done ) );
		}
		$out['snapshot_ids'][] = $snap;
	}

	/** A copy that a snapshot can refer to: it outlives the snapshot, which is stored a little later. */
	public static function copy_file( string $path, string $rel ): ?string {
		return OVP_Upload::backup_file( $path, $rel, time() + OVP_Meta_Snapshots::TTL + DAY_IN_SECONDS );
	}

	/**
	 * Rewrite whole text files, each behind a copy. Same answer as write_cells().
	 *
	 * @param array<int, array{path:string,rel:string,old:string,new:string}> $files rel is relative to wp-content
	 * @return array{changed:array<int,array<string,mixed>>,failed:array<int,array<string,mixed>>,snapshot_ids:array<int,string>}
	 */
	public static function write_files( array $files, string $tier ): array {
		$out  = array( 'changed' => array(), 'failed' => array(), 'snapshot_ids' => array() );
		$rows = array();
		foreach ( $files as $i => $f ) {
			$copy = self::copy_file( $f['path'], $f['rel'] );
			if ( null === $copy ) {
				$out['failed'][] = array( 'file' => $f, 'error' => 'No copy could be kept, so the file was not changed.' );
				continue;
			}
			$rows[ $i ] = array( 'path' => $f['path'], 'rel' => $f['rel'], 'backup' => $copy, 'after' => hash( 'sha256', $f['new'] ) );
		}
		if ( array() === $rows ) {
			return $out;
		}
		$snap = OVP_Meta_Snapshots::save( array( 'kind' => 'change', 'tier' => $tier, 'posts' => array(), 'posts_hash' => '', 'cells' => array(), 'files' => array_values( $rows ) ) );
		if ( $snap instanceof WP_Error ) {
			foreach ( array_keys( $rows ) as $i ) {
				$out['failed'][] = array( 'file' => $files[ $i ], 'error' => $snap->get_error_message() );
			}
			return $out;
		}
		$done = array();
		foreach ( $rows as $i => $row ) {
			$f = $files[ $i ];
			if ( is_writable( $f['path'] ) && strlen( $f['new'] ) === @file_put_contents( $f['path'], $f['new'], LOCK_EX ) ) {
				OVP_Upload::opcache_invalidate( $f['path'] );
				$done[]           = $row;
				$out['changed'][] = $f;
				continue;
			}
			if ( hash_file( 'sha256', $f['path'] ) !== hash( 'sha256', $f['old'] ) ) {
				OVP_Upload::restore_file_backup( $row['backup'], $f['path'], $f['rel'] );
			}
			$out['failed'][] = array( 'file' => $f, 'error' => 'The file could not be written.' );
		}
		if ( array() === $done ) {
			OVP_Meta_Snapshots::mark_rolled_back( $snap );
			return $out;
		}
		if ( count( $done ) < count( $rows ) ) {
			OVP_Meta_Snapshots::amend( $snap, array( 'files' => $done ) );
		}
		$out['snapshot_ids'][] = $snap;
		return $out;
	}

	// -- state ---------------------------------------------------------------------------------

	/**
	 * @param array<int, int> $ids
	 * @return array<int, array<string, mixed>>
	 */
	private static function posts_state( array $ids ): array {
		global $wpdb;
		$out = array();
		foreach ( array_values( array_unique( array_map( 'intval', $ids ) ) ) as $id ) {
			$state = array( 'id' => $id, 'post' => null, 'meta' => array(), 'terms' => array() );
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
			if ( is_array( $row ) ) {
				$state['post'] = $row;
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id ASC", $id ), ARRAY_A ) as $m ) {
					$state['meta'][] = array( $m['meta_key'], $m['meta_value'] );
				}
				foreach ( get_object_taxonomies( (string) $row['post_type'] ) as $tax ) {
					$terms                  = wp_get_object_terms( $id, $tax, array( 'fields' => 'ids', 'orderby' => 'term_id' ) );
					$state['terms'][ $tax ] = is_array( $terms ) ? array_map( 'intval', $terms ) : array();
				}
			}
			$out[] = $state;
		}
		return $out;
	}

	/**
	 * Leaves out what changes without an edit: the edit lock, generated CSS, the comment counter.
	 *
	 * @param array<int, array<string, mixed>> $state
	 */
	private static function hash( array $state ): string {
		foreach ( $state as &$s ) {
			unset( $s['post']['comment_count'] );
			$s['meta'] = array_values( array_filter( $s['meta'], static fn( array $m ): bool => ! in_array( $m[0], Ovp_Migrate_Util::DEFAULT_META_EXCLUDE, true ) ) );
		}
		unset( $s );
		return hash( 'sha256', serialize( $state ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- hashed only.
	}

	/** @param array<string, mixed> $cell */
	private static function read_cell( array $cell ): ?string {
		global $wpdb;
		$where = array();
		$args  = array( $cell['col'], $cell['table'] );
		foreach ( (array) $cell['key'] as $col => $value ) {
			$where[] = '%i = %s';
			$args[]  = (string) $col;
			$args[]  = (string) $value;
		}
		return $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE ' . implode( ' AND ', $where ), $args ) ); // phpcs:ignore WordPress.DB
	}

	// -- rollback ------------------------------------------------------------------------------

	/**
	 * What changed after the snapshotted write.
	 *
	 * @param array<string, mixed> $s
	 * @return array<int, string>
	 */
	private static function conflicts( array $s ): array {
		$out = array();
		if ( array() !== $s['posts'] && ! hash_equals( (string) $s['posts_hash'], self::hash( self::posts_state( array_column( $s['posts'], 'id' ) ) ) ) ) {
			$out[] = 'post ' . implode( ', ', array_column( $s['posts'], 'id' ) );
		}
		foreach ( $s['cells'] as $c ) {
			$now = self::read_cell( $c );
			if ( null === $now || ! hash_equals( (string) $c['after'], hash( 'sha256', $now ) ) ) {
				$out[] = $c['table'] . '.' . $c['col'] . ' ' . implode( '/', (array) $c['key'] );
			}
		}
		foreach ( $s['files'] as $f ) {
			$now = is_file( $f['path'] ) ? hash_file( 'sha256', $f['path'] ) : null;
			if ( $f['after'] !== $now ) {
				$out[] = 'file ' . $f['rel'];
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $s    loaded snapshot
	 * @param array<string, mixed> $opts tier, force
	 * @return array<string, mixed>|WP_Error
	 */
	public static function rollback( string $snapshot_id, array $s, array $opts ): array|WP_Error {
		$tier = (string) ( $opts['tier'] ?? 'T0' );
		if ( OVP_Upload::tier_rank( $tier ) < OVP_Upload::tier_rank( (string) $s['tier'] ) ) {
			return new WP_Error( 'ovp_tier_denied', 'Tier ' . $s['tier'] . ' required to restore this snapshot.', array( 'status' => 403 ) );
		}
		$conflicts = self::conflicts( $s );
		if ( array() !== $conflicts && ( empty( $opts['force'] ) || OVP_Upload::tier_rank( $tier ) < 3 ) ) {
			return new WP_Error( 'ovp_state_changed', 'Changed after the snapshotted write: ' . implode( '; ', array_slice( $conflicts, 0, 10 ) ) . '. Nothing was restored. force=true needs T3.', array( 'status' => 409, 'conflicts' => array_slice( $conflicts, 0, 100 ) ) );
		}
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		$ok = true;
		foreach ( $s['posts'] as $p ) {
			$ok = $ok && self::restore_post( $p );
		}
		foreach ( $s['cells'] as $c ) {
			$ok = $ok && false !== $wpdb->update( $c['table'], array( $c['col'] => $c['old'] ), (array) $c['key'] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' );
			wp_cache_flush();
			return new WP_Error( 'ovp_rollback_failed', 'The database refused an old value; nothing was restored.', array( 'status' => 500 ) );
		}
		$wpdb->query( 'COMMIT' );
		wp_cache_flush();
		$failed = array();
		foreach ( $s['files'] as $f ) {
			if ( ! empty( $f['keep'] ) ) {
				continue;
			}
			if ( null === $f['backup'] ) {
				$good = ! is_file( $f['path'] ) || @unlink( $f['path'] );
			} else {
				$good = is_array( OVP_Upload::restore_file_backup( (string) $f['backup'], (string) $f['path'], (string) $f['rel'] ) );
			}
			if ( ! $good ) {
				$failed[] = $f['rel'];
			}
		}
		if ( array() !== $failed ) {
			return new WP_Error( 'ovp_rollback_incomplete', 'Database restored, but not these files: ' . implode( ', ', array_slice( $failed, 0, 20 ) ), array( 'status' => 500, 'failed_files' => $failed ) );
		}
		OVP_Meta_Snapshots::mark_rolled_back( $snapshot_id );
		return array( 'rolled_back' => true, 'posts' => array_column( $s['posts'], 'id' ), 'cells' => count( $s['cells'] ), 'files' => array_column( $s['files'], 'rel' ) );
	}

	/** @param array<string, mixed> $p */
	private static function restore_post( array $p ): bool {
		global $wpdb;
		$id = (int) $p['id'];
		if ( ! is_array( $p['post'] ) ) {
			// Added by the write. Only menu imports record added posts; never delete anything else.
			return 'nav_menu_item' !== get_post_type( $id ) || (bool) wp_delete_post( $id, true );
		}
		$exists = null !== $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $id ) );
		$ok     = false !== ( $exists ? $wpdb->update( $wpdb->posts, $p['post'], array( 'ID' => $id ) ) : $wpdb->insert( $wpdb->posts, $p['post'] ) );
		$ok     = $ok && false !== $wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id ) );
		foreach ( $p['meta'] as $m ) {
			$ok = $ok && false !== $wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => $m[0], 'meta_value' => $m[1] ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		clean_post_cache( $id );
		foreach ( $p['terms'] as $tax => $terms ) {
			$ok = $ok && ! is_wp_error( wp_set_object_terms( $id, $terms, (string) $tax ) );
		}
		return $ok;
	}
}
