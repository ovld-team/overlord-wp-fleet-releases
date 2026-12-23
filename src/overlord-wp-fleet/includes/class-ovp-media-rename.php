<?php
/**
 * Rename media files in place. Keeps the attachment ID, copies every size,
 * rewrites its path below the uploads folder (serialized-aware), then 301s the old paths.
 * A bare file name is never replaced: another month can hold a file with the same name.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Media_Rename {

	/** Old path => new path, relative to the uploads folder. Up to 2.2.0: bare file names. */
	public const MAP_OPTION = 'mcp_bridge_media_rename_map';

	private const MAX_ITEMS = 30;

	private const SKIP_OPTIONS = array( 'wcn_backup_status' );

	public static function maybe_redirect(): void {
		if ( is_admin() ) {
			return;
		}
		$uri  = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		if ( ! str_contains( $uri, '/uploads/' ) ) {
			return;
		}
		$to = self::redirect_target( $uri );
		if ( null === $to ) {
			return;
		}
		wp_redirect( $to, 301 ); // phpcs:ignore WordPress.Security.SafeRedirect -- own uploads URL, path from the own map.
		exit;
	}

	/** New URL of a renamed file, null when the path was not renamed or the new file is not on disk. */
	public static function redirect_target( string $path ): ?string {
		$up   = wp_get_upload_dir();
		$root = rtrim( (string) wp_parse_url( (string) $up['baseurl'], PHP_URL_PATH ), '/' ) . '/';
		$map  = get_option( self::MAP_OPTION, array() );
		if ( ! str_starts_with( $path, $root ) || ! is_array( $map ) ) {
			return null;
		}
		$rel = rawurldecode( substr( $path, strlen( $root ) ) );
		$to  = $map[ $rel ] ?? null;
		if ( null === $to && isset( $map[ wp_basename( $rel ) ] ) && ! str_contains( (string) $map[ wp_basename( $rel ) ], '/' ) ) {
			$to = self::in_dir( dirname( $rel ), (string) $map[ wp_basename( $rel ) ] );
		}
		if ( ! is_string( $to ) || str_contains( $to, '..' ) || ! is_file( $up['basedir'] . '/' . $to ) ) {
			return null;
		}
		return $up['baseurl'] . '/' . $to;
	}

	private static function in_dir( string $dir, string $name ): string {
		return '.' === $dir || '' === $dir ? $name : $dir . '/' . $name;
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	public static function run( WP_REST_Request $request ): array|WP_Error {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 );
		}

		$body     = (array) $request->get_json_params();
		$dry_run  = ! array_key_exists( 'dry_run', $body ) || (bool) $body['dry_run'];
		$confirm  = ! empty( $body['confirm'] );
		$cleanup      = ! empty( $body['cleanup'] );
		$rewrite_only = ! empty( $body['rewrite_only'] );
		$items        = $body['items'] ?? array();
		$extra_pairs  = $body['extra_pairs'] ?? array();

		if ( ! $dry_run && ! $confirm ) {
			return new WP_Error( 'mcp_bridge_confirm_required', 'media rename apply needs confirm=true (dry_run defaults true).', array( 'status' => 403 ) );
		}
		if ( $rewrite_only ) {
			if ( ! is_array( $extra_pairs ) || array() === $extra_pairs ) {
				return new WP_Error( 'mcp_bridge_invalid_payload', 'rewrite_only needs extra_pairs.', array( 'status' => 400 ) );
			}
			$pairs = array();
			foreach ( $extra_pairs as $from => $to ) {
				$from = (string) $from;
				$to   = (string) $to;
				if ( ! self::pair_path_ok( $from ) || ! self::pair_path_ok( $to ) ) {
					return new WP_Error( 'mcp_bridge_invalid_media', 'Bad rewrite pair: give paths below the uploads folder, for example 2026/02/hero.jpg. A bare file name would also hit other images.', array( 'status' => 400 ) );
				}
				$pairs[ $from ] = $to;
			}
			$rewriter = new Ovp_Module_Search_Replace();
			$db       = $rewriter->rewrite_filename_pairs( $pairs, $dry_run, self::SKIP_OPTIONS, ! $dry_run );
			if ( ! $dry_run ) {
				self::remember_map( $pairs );
				do_action( 'litespeed_purge_all' );
				if ( function_exists( 'wp_cache_flush' ) ) {
					wp_cache_flush();
				}
			}
			return array(
				'dry_run'           => $dry_run,
				'rewrite_only'      => true,
				'replacements'      => $db['replacements'],
				'rows'              => $db['rows'],
				'skipped'           => $db['skipped'],
				'tables'            => $db['tables'],
				'elementor_cleared' => $db['elementor_cleared'],
				'failed'            => $db['failed_list'],
				'snapshot_ids'      => array_reverse( $db['snapshot_ids'] ),
			);
		}
		if ( ! is_array( $items ) || array() === $items ) {
			return new WP_Error( 'mcp_bridge_invalid_payload', 'Provide items.', array( 'status' => 400 ) );
		}
		if ( count( $items ) > self::MAX_ITEMS ) {
			return new WP_Error( 'mcp_bridge_invalid_payload', 'Max ' . self::MAX_ITEMS . ' items per call.', array( 'status' => 400 ) );
		}

		if ( $cleanup && ! $dry_run ) {
			$ids = array();
			foreach ( $items as $raw ) {
				$row   = (array) $raw;
				$ids[] = (int) ( $row['id'] ?? 0 );
			}
			return array(
				'dry_run' => false,
				'cleanup' => true,
				'removed' => self::cleanup_ids( $ids ),
			);
		}

		$plans = array();
		$pairs = array();
		foreach ( $items as $raw ) {
			$plan = self::plan_item( (array) $raw );
			if ( $plan instanceof WP_Error ) {
				return $plan;
			}
			$plans[] = $plan;
			foreach ( $plan['pairs'] as $from => $to ) {
				if ( isset( $pairs[ $from ] ) && $pairs[ $from ] !== $to ) {
					return new WP_Error( 'mcp_bridge_media_collision', 'Two items map ' . $from . ' differently.', array( 'status' => 400 ) );
				}
				$pairs[ $from ] = $to;
			}
		}

		$rewriter = new Ovp_Module_Search_Replace();
		$db       = $rewriter->rewrite_filename_pairs( $pairs, true, self::SKIP_OPTIONS, false );
		if ( $dry_run ) {
			return array(
				'dry_run'       => true,
				'items'         => self::public_plans( $plans ),
				'replacements'  => $db['replacements'],
				'rows'          => $db['rows'],
				'skipped'       => $db['skipped'],
				'tables'        => $db['tables'],
				'files'         => $db['files'],
			);
		}
		if ( in_array( 'serialized_object_or_damaged', array_column( $db['skipped_list'], 'reason' ), true ) ) {
			return new WP_Error(
				'mcp_bridge_serialized_skipped',
				'Dry-run skipped serialized rows. Nothing was written.',
				array( 'status' => 409, 'skipped' => $db['skipped'] )
			);
		}

		$files = array();
		$snap  = null;
		foreach ( $plans as $plan ) {
			$err = self::copy_plan( $plan, $files );
			if ( $err instanceof WP_Error ) {
				break;
			}
		}
		if ( ! $err instanceof WP_Error ) {
			$snap = Ovp_Change::snapshot_posts( array_column( $plans, 'id' ), 'T1', $files );
			$err  = $snap;
		}
		if ( $err instanceof WP_Error ) {
			foreach ( $files as $file ) {
				if ( empty( $file['keep'] ) ) {
					@unlink( $file['path'] );
				}
			}
			return $err;
		}
		foreach ( $plans as $plan ) {
			self::update_attachment( $plan );
		}
		Ovp_Change::seal_posts( (string) $snap ); // Before the rewrite, which has its own snapshots.

		$applied = array() === $pairs ? array( 'elementor_cleared' => false ) + $db : $rewriter->rewrite_filename_pairs( $pairs, false, self::SKIP_OPTIONS, true );
		self::remember_map( array_merge( array(), ...array_column( $plans, 'renames' ) ) );
		if ( function_exists( 'do_action' ) ) {
			do_action( 'litespeed_purge_all' );
		}
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		return array(
			'dry_run'           => false,
			'items'             => self::public_plans( $plans ),
			'replacements'      => $applied['replacements'],
			'rows'              => $applied['rows'],
			'skipped'           => $applied['skipped'],
			'tables'            => $applied['tables'],
			'files'             => $applied['files'],
			'elementor_cleared' => $applied['elementor_cleared'],
			'failed'            => $applied['failed_list'],
			'snapshot_ids'      => array_merge( array_reverse( $applied['snapshot_ids'] ), array( $snap ) ), // Newest first: the order for a rollback.
			'old_files_kept'    => true,
		);
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>|WP_Error
	 */
	private static function plan_item( array $raw ): array|WP_Error {
		$id = (int) ( $raw['id'] ?? 0 );
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'mcp_bridge_not_found', 'Attachment ' . $id . ' not found.', array( 'status' => 404 ) );
		}

		$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
		$old_base = wp_basename( $rel );
		if ( '' === $old_base ) {
			return new WP_Error( 'mcp_bridge_invalid_media', 'Attachment ' . $id . ' has no file.', array( 'status' => 400 ) );
		}
		$ext = strtolower( (string) pathinfo( $old_base, PATHINFO_EXTENSION ) );
		// D23: filename and title are optional per item. A missing filename keeps the current file name,
		// a missing title keeps the current title (title-only / alt-only edits).
		$has_filename = isset( $raw['filename'] ) && '' !== trim( (string) $raw['filename'] );
		$has_title    = isset( $raw['title'] ) && '' !== trim( (string) $raw['title'] );
		if ( $has_filename && trim( (string) $raw['filename'] ) !== $old_base ) {
			$filename = strtolower( sanitize_file_name( (string) $raw['filename'] ) );
			if ( ! self::valid_filename( $filename, $ext ) ) {
				return new WP_Error( 'mcp_bridge_invalid_media', 'Bad filename for attachment ' . $id . '.', array( 'status' => 400 ) );
			}
			if ( self::has_vendor( $filename ) ) {
				return new WP_Error( 'mcp_bridge_invalid_media', 'New filename still has a vendor token: ' . $filename, array( 'status' => 400 ) );
			}
		} else {
			$filename = $old_base;
		}

		$title = null;
		if ( $has_title ) {
			$title = sanitize_text_field( (string) $raw['title'] );
			if ( '' === $title || self::has_vendor( $title ) ) {
				return new WP_Error( 'mcp_bridge_invalid_media', 'Title for attachment ' . $id . ' is empty or still names a vendor.', array( 'status' => 400 ) );
			}
		}

		$keep_alt = ! empty( $raw['keep_alt'] ) || ! array_key_exists( 'alt', $raw ); // No alt sent: keep the current one.
		$alt      = sanitize_text_field( (string) ( $raw['alt'] ?? '' ) );
		if ( ! $keep_alt && self::has_vendor( $alt ) ) {
			return new WP_Error( 'mcp_bridge_invalid_media', 'Alt for attachment ' . $id . ' still names a vendor.', array( 'status' => 400 ) );
		}

		$plan = array(
			'id'       => $id,
			'dir'      => '',
			'rel'      => $rel,
			'old_base' => $old_base,
			'filename' => $old_base,
			'title'    => $title,
			'alt'      => $alt,
			'keep_alt' => $keep_alt,
			'meta'     => array(),
			'names'    => array(), // Old file name => new file name, all in the same folder.
			'renames'  => array(), // The same as paths below the uploads folder.
			'pairs'    => array(), // The same as text to look for in the database.
		);
		if ( $filename === $old_base ) {
			return $plan; // Title or alt only: no file work.
		}

		$abs = (string) get_attached_file( $id );
		$dir = '' !== $abs ? dirname( $abs ) : '';
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return new WP_Error( 'mcp_bridge_invalid_media', 'Upload directory missing for attachment ' . $id . '.', array( 'status' => 400 ) );
		}
		if ( ! is_file( $dir . '/' . $old_base ) ) {
			return new WP_Error( 'mcp_bridge_invalid_media', 'Missing original file ' . $old_base, array( 'status' => 400 ) );
		}

		// Core stores a large upload as name-scaled.jpg (or name-rotated.jpg) beside the original name.jpg, and names the
		// size files after the original.
		$meta     = wp_get_attachment_metadata( $id );
		$meta     = is_array( $meta ) ? $meta : array();
		$old_stem = (string) pathinfo( $old_base, PATHINFO_FILENAME );
		$suffix   = 1 === preg_match( '/-(?:scaled|rotated)$/', $old_stem, $m ) ? $m[0] : '';
		$old_stem = substr( $old_stem, 0, strlen( $old_stem ) - strlen( $suffix ) );
		$new_stem = (string) preg_replace( '/-(?:scaled|rotated)$/', '', (string) pathinfo( $filename, PATHINFO_FILENAME ) );
		$original = wp_basename( (string) ( $meta['original_image'] ?? '' ) );
		if ( '' !== $original ) {
			$filename = $new_stem . $suffix . '.' . pathinfo( $filename, PATHINFO_EXTENSION ); // $new_stem alone is the original.
		}

		$names = array( $old_base => $filename );
		if ( is_file( $dir . '/' . $old_base . '.webp' ) ) {
			$names[ $old_base . '.webp' ] = $filename . '.webp';
		}
		if ( str_starts_with( $original, $old_stem ) ) {
			$names[ $original ] = $new_stem . substr( $original, strlen( $old_stem ) );
		}
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			$name = is_array( $size ) ? wp_basename( (string) ( $size['file'] ?? '' ) ) : '';
			if ( '' === $name || isset( $names[ $name ] ) ) {
				continue;
			}
			if ( ! str_starts_with( $name, $old_stem ) ) {
				return new WP_Error( 'mcp_bridge_invalid_media', 'Size file ' . $name . ' does not belong to attachment ' . $id . '.', array( 'status' => 400 ) );
			}
			$names[ $name ] = $new_stem . substr( $name, strlen( $old_stem ) );
		}

		$rel_dir = dirname( $rel );
		// A file directly in the uploads folder has no month to tell it apart, so its folder name goes into the pair.
		$pair_dir = '.' === $rel_dir ? wp_basename( (string) wp_parse_url( (string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) ) : $rel_dir;
		foreach ( $names as $from => $to ) {
			if ( $from === $to ) {
				unset( $names[ $from ] );
				continue;
			}
			if ( self::attachment_for_rel( self::in_dir( $rel_dir, $to ), $id ) || ( is_file( $dir . '/' . $to ) && ! self::same_file( $dir . '/' . $from, $dir . '/' . $to ) ) ) {
				return new WP_Error( 'mcp_bridge_media_collision', 'Target already exists: ' . $to, array( 'status' => 409 ) );
			}
			$plan['renames'][ self::in_dir( $rel_dir, $from ) ] = self::in_dir( $rel_dir, $to );
			$plan['pairs'][ $pair_dir . '/' . $from ] = $pair_dir . '/' . $to;
		}
		$plan['dir']      = $dir;
		$plan['rel']      = self::in_dir( $rel_dir, $filename );
		$plan['filename'] = $filename;
		$plan['meta']     = $meta;
		$plan['names']    = $names;
		return $plan;
	}

	private static function same_file( string $a, string $b ): bool {
		return is_file( $a ) && is_file( $b ) && filesize( $a ) === filesize( $b ) && hash_file( 'sha256', $a ) === hash_file( 'sha256', $b );
	}

	/**
	 * @param array<string, mixed>             $plan
	 * @param array<int, array<string, mixed>> $files gets the new files, and the old ones that a rollback needs
	 */
	private static function copy_plan( array $plan, array &$files ): true|WP_Error {
		$dir     = (string) $plan['dir'];
		$rel_dir = 'uploads/' . dirname( (string) $plan['rel'] );
		foreach ( (array) $plan['names'] as $from => $to ) {
			$src = $dir . '/' . $from;
			$dst = $dir . '/' . $to;
			if ( ! is_file( $src ) ) {
				continue; // plan_item() has checked the main file; a missing size file is not new.
			}
			$sha     = (string) hash_file( 'sha256', $src );
			$files[] = array( 'path' => $src, 'rel' => $rel_dir . '/' . $from, 'backup' => null, 'after' => $sha, 'keep' => true );
			if ( is_file( $dst ) ) {
				continue; // The same bytes, see plan_item().
			}
			$files[] = array( 'path' => $dst, 'rel' => $rel_dir . '/' . $to, 'backup' => null, 'after' => $sha );
			if ( ! copy( $src, $dst ) || hash_file( 'sha256', $dst ) !== $sha ) {
				return new WP_Error( 'mcp_bridge_write_failed', 'Could not copy ' . $from, array( 'status' => 500 ) );
			}
		}
		return true;
	}

	/**
	 * @param array<string, mixed> $plan
	 */
	private static function update_attachment( array $plan ): void {
		$id    = (int) $plan['id'];
		$meta  = (array) $plan['meta'];
		$names = (array) $plan['names'];
		if ( isset( $meta['file'] ) ) {
			$meta['file'] = self::swap_base( (string) $meta['file'], $names );
		}
		if ( isset( $meta['original_image'] ) ) {
			$meta['original_image'] = self::swap_base( (string) $meta['original_image'], $names );
		}
		if ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $key => $size ) {
				if ( is_array( $size ) && isset( $size['file'] ) ) {
					$meta['sizes'][ $key ]['file'] = self::swap_base( (string) $size['file'], $names );
				}
			}
		}
		if ( array() !== $names ) {
			update_attached_file( $id, (string) $plan['rel'] );
		}
		if ( array() !== $names && array() !== $meta ) {
			wp_update_attachment_metadata( $id, $meta );
		}
		if ( null !== $plan['title'] ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => wp_slash( (string) $plan['title'] ),
					'post_name'  => sanitize_title( (string) $plan['title'] ),
				)
			);
		}
		if ( empty( $plan['keep_alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', (string) $plan['alt'] );
		}
	}

	/**
	 * @param array<string, string> $names
	 */
	private static function swap_base( string $path, array $names ): string {
		$base = wp_basename( $path );
		return isset( $names[ $base ] ) ? self::in_dir( dirname( $path ), $names[ $base ] ) : $path;
	}

	/**
	 * Drop old files once the attachment already points at the new file. A file that another attachment still
	 * uses stays.
	 *
	 * @param array<int, int> $ids
	 * @return array<int, string>
	 */
	private static function cleanup_ids( array $ids ): array {
		$map = get_option( self::MAP_OPTION, array() );
		if ( ! is_array( $map ) ) {
			return array();
		}
		$removed = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id < 1 ) {
				continue;
			}
			$rel = (string) get_post_meta( $id, '_wp_attached_file', true );
			$abs = (string) get_attached_file( $id );
			if ( '' === $abs || ! is_file( $abs ) ) {
				continue;
			}
			$meta    = wp_get_attachment_metadata( $id );
			$meta    = is_array( $meta ) ? $meta : array();
			$current = array( wp_basename( $rel ), wp_basename( $rel ) . '.webp', wp_basename( (string) ( $meta['original_image'] ?? '' ) ) );
			foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
				$current[] = is_array( $size ) ? wp_basename( (string) ( $size['file'] ?? '' ) ) : '';
			}
			$base = (string) wp_get_upload_dir()['basedir'];
			$old  = array();
			foreach ( $map as $from => $to ) {
				// Entries of 2.2.0 and older are bare names; they belong to the folder of this attachment.
				$from = self::map_path( (string) $from, dirname( $rel ) );
				$to   = self::map_path( (string) $to, dirname( $rel ) );
				if ( dirname( $to ) === dirname( $rel ) && in_array( wp_basename( $to ), $current, true ) && is_file( $base . '/' . $from ) && is_file( $base . '/' . $to ) ) {
					$old[] = $from;
				}
			}
			foreach ( $old as $from ) {
				if ( self::attachment_for_rel( $from, $id ) ) {
					continue 2;
				}
			}
			foreach ( $old as $from ) {
				if ( unlink( $base . '/' . $from ) ) {
					$removed[] = $from;
				}
			}
		}
		return $removed;
	}

	/** A map entry as a path below the uploads folder. */
	private static function map_path( string $entry, string $dir ): string {
		return str_contains( $entry, '/' ) ? $entry : self::in_dir( $dir, $entry );
	}

	/**
	 * @param array<string, string> $pairs
	 */
	private static function remember_map( array $pairs ): void {
		$map = get_option( self::MAP_OPTION, array() );
		if ( ! is_array( $map ) ) {
			$map = array();
		}
		foreach ( $pairs as $from => $to ) {
			if ( $from === $to ) {
				continue;
			}
			// Renamed twice: the first address leads to the last file. Renamed back: no redirect away from it.
			foreach ( array_keys( $map, $from, true ) as $older ) {
				$map[ $older ] = $to;
			}
			$map[ $from ] = $to;
			unset( $map[ $to ] );
		}
		update_option( self::MAP_OPTION, $map, false );
	}

	/**
	 * @param array<int, array<string, mixed>> $plans
	 * @return array<int, array<string, mixed>>
	 */
	private static function public_plans( array $plans ): array {
		$out = array();
		foreach ( $plans as $plan ) {
			$out[] = array(
				'id'       => $plan['id'],
				'from'     => $plan['old_base'],
				'to'       => $plan['filename'],
				'title'    => $plan['title'],
				'alt'      => $plan['keep_alt'] ? null : $plan['alt'],
				'keep_alt' => (bool) $plan['keep_alt'],
				'files'    => $plan['names'],
			);
		}
		return $out;
	}

	private static function pair_path_ok( string $path ): bool {
		return 1 === preg_match( '#^(?:[A-Za-z0-9_-]+/){1,8}[A-Za-z0-9][A-Za-z0-9_.-]{2,180}$#', $path ) && ! str_contains( $path, '..' );
	}

	private static function valid_filename( string $filename, string $ext ): bool {
		if ( '' === $ext || strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) ) !== $ext ) {
			return false;
		}
		$ok = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' );
		if ( ! in_array( $ext, $ok, true ) ) {
			return false;
		}
		$stem = (string) pathinfo( $filename, PATHINFO_FILENAME );
		if ( strlen( $stem ) < 3 || strlen( $stem ) > 80 ) {
			return false;
		}
		return 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $stem );
	}

	private static function has_vendor( string $value ): bool {
		return 1 === preg_match( '/magnific|chatgpt|openai|dall-?e/i', $value );
	}

	/** Does another attachment use this file? */
	private static function attachment_for_rel( string $rel, int $except ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1", $rel, $except ) );
	}
}
