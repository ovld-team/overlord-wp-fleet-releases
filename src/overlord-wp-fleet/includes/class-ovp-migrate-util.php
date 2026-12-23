<?php
/**
 * Shared helpers for the 1.7.0 migration modules (export/import, menus, media push,
 * options sync): exact-bytes meta transport, attachment-reference discovery, id remap
 * inside Elementor JSON, host rewrite, server-side snapshot files.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Migrate_Util {

	/**
	 * State of this plugin that never leaves the site in a backup or clone: keys, connection, tier cap, mail settings.
	 * Prefixes, so an option added later is covered. For a WHERE clause on the options table.
	 */
	public const PRIVATE_OPTIONS_SQL = "option_name NOT LIKE 'ovp\\_%' AND option_name NOT LIKE '\\_ovp\\_%' AND option_name NOT LIKE 'mcp\\_bridge\\_%'";

	/** The same for files, relative to wp-content: the staging area and the store for snapshots, exports and fatals. */
	public const PRIVATE_DIRS = array( 'uploads/ovp-stage', 'uploads/mcp-bridge' );

	/** Meta keys never exported/imported by default (regenerated or per-site state). */
	public const DEFAULT_META_EXCLUDE = array(
		'_edit_lock',
		'_edit_last',
		'_wp_old_slug',
		'_elementor_css',
		'_elementor_element_cache',
		'_elementor_page_assets',
	);

	/** Keys holding one attachment id as a plain number string. */
	public const IMAGE_ID_KEYS = array(
		'_thumbnail_id',
		'_yoast_wpseo_opengraph-image-id',
		'_yoast_wpseo_twitter-image-id',
	);

	// -- transport -----------------------------------------------------------

	/**
	 * @return array<string, mixed> {raw} or {b64} when not valid UTF-8, {null:true} for SQL NULL.
	 */
	public static function pack( ?string $value ): array {
		if ( null === $value ) {
			return array( 'null' => true );
		}
		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return array( 'b64' => base64_encode( $value ) );
		}
		return array( 'raw' => $value );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	public static function unpack( array $item ): ?string {
		if ( ! empty( $item['null'] ) ) {
			return null;
		}
		if ( isset( $item['b64'] ) && is_string( $item['b64'] ) ) {
			$dec = base64_decode( $item['b64'], true );
			return false === $dec ? '' : $dec;
		}
		return isset( $item['raw'] ) ? (string) $item['raw'] : '';
	}

	// -- attachment references ------------------------------------------------

	/**
	 * Decode Elementor JSON (objects stay stdClass so {} vs [] survives) and prove the
	 * round-trip is byte-exact for some flag set. Returns null when it is not.
	 *
	 * @return array{0: mixed, 1: int}|null decoded tree + json_encode flags
	 */
	public static function decode_exact( string $raw ): ?array {
		$tree = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() || ! ( is_array( $tree ) || is_object( $tree ) ) ) {
			return null;
		}
		foreach ( array( 0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) as $base ) {
			foreach ( array( 0, JSON_PRESERVE_ZERO_FRACTION ) as $extra ) {
				$flags = $base | $extra;
				if ( json_encode( $tree, $flags ) === $raw ) {
					return array( $tree, $flags );
				}
			}
		}
		return null;
	}

	/**
	 * Visit every {id, url} media object in a decoded Elementor tree. The callback may
	 * change $node->id.
	 *
	 * @param callable(object): void $fn
	 */
	public static function walk_media( mixed $node, callable $fn ): void {
		if ( is_array( $node ) ) {
			foreach ( $node as $child ) {
				self::walk_media( $child, $fn );
			}
			return;
		}
		if ( ! is_object( $node ) ) {
			return;
		}
		if ( property_exists( $node, 'id' ) && property_exists( $node, 'url' ) && is_string( $node->url ) ) {
			$fn( $node );
		}
		foreach ( get_object_vars( $node ) as $child ) {
			self::walk_media( $child, $fn );
		}
	}

	/**
	 * @return array<int, int> attachment ids referenced by {id,url} objects.
	 */
	public static function elementor_ids( string $raw ): array {
		$tree = json_decode( $raw );
		if ( ! ( is_array( $tree ) || is_object( $tree ) ) ) {
			return array();
		}
		$ids = array();
		self::walk_media(
			$tree,
			static function ( object $node ) use ( &$ids ): void {
				$id = $node->id;
				if ( ( is_int( $id ) && $id > 0 ) || ( is_string( $id ) && ctype_digit( $id ) && (int) $id > 0 ) ) {
					$ids[] = (int) $id;
				}
			}
		);
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Remap {id,url} ids inside Elementor JSON. Keeps int vs string typing.
	 *
	 * @param array<int, int> $id_map
	 * @param array<int, int> $unmapped collected ids with no mapping
	 * @return string|WP_Error new JSON string
	 */
	public static function remap_elementor( string $raw, array $id_map, array &$unmapped ): string|WP_Error {
		$exact = self::decode_exact( $raw );
		if ( null === $exact ) {
			return new WP_Error( 'mcp_bridge_elementor_inexact', '_elementor_data does not round-trip byte-exact through PHP JSON; refusing to rewrite ids.' );
		}
		list( $tree, $flags ) = $exact;
		$changed              = false;
		self::walk_media(
			$tree,
			static function ( object $node ) use ( $id_map, &$unmapped, &$changed ): void {
				$id = $node->id;
				if ( is_int( $id ) && $id > 0 ) {
					$old = $id;
				} elseif ( is_string( $id ) && ctype_digit( $id ) && (int) $id > 0 ) {
					$old = (int) $id;
				} else {
					return;
				}
				if ( ! isset( $id_map[ $old ] ) ) {
					$unmapped[] = $old;
					return;
				}
				if ( $id_map[ $old ] !== $old ) {
					$node->id = is_int( $id ) ? $id_map[ $old ] : (string) $id_map[ $old ];
					$changed  = true;
				}
			}
		);
		if ( ! $changed ) {
			return $raw;
		}
		$out = json_encode( $tree, $flags );
		return false === $out ? new WP_Error( 'mcp_bridge_elementor_inexact', 'Could not re-encode _elementor_data.' ) : $out;
	}

	/** Attributes of core blocks that hold an attachment id, or a list of them. Ids of other blocks point to posts, terms or menus. */
	private const BLOCK_ID_ATTRS = array(
		'image'      => 'id',
		'cover'      => 'id',
		'file'       => 'id',
		'audio'      => 'id',
		'video'      => 'id',
		'media-text' => 'mediaId',
		'gallery'    => 'ids',
	);

	/** An opening or self-closing block comment with attributes: the token pattern of WP_Block_Parser. */
	private const BLOCK_PATTERN = '/(<!--\s+wp:)([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)(\s+)({(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?})(\s+\/?-->)/s';

	/**
	 * Attachment ids found in post_content (blocks, classic images, gallery shortcode).
	 *
	 * @return array<int, int>
	 */
	public static function content_ids( string $content ): array {
		$ids = array();
		self::map_content(
			$content,
			static function ( int $id ) use ( &$ids ): int {
				$ids[] = $id;
				return $id;
			}
		);
		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param array<int, int> $id_map
	 * @param array<int, int> $unmapped collected ids with no mapping; they stay as they are
	 */
	public static function remap_content( string $content, array $id_map, array &$unmapped ): string {
		return self::map_content(
			$content,
			static function ( int $old ) use ( $id_map, &$unmapped ): int {
				if ( ! isset( $id_map[ $old ] ) ) {
					$unmapped[] = $old;
					return $old;
				}
				return $id_map[ $old ];
			}
		);
	}

	/**
	 * Give every attachment id in post_content to $fn and write back what it returns. A block comment is
	 * encoded again only when one of its ids changed, so all other bytes stay.
	 *
	 * @param callable(int): int $fn
	 */
	private static function map_content( string $content, callable $fn ): string {
		$list    = static fn( string $ids ): string => implode( ',', array_map( $fn, array_filter( array_map( 'intval', explode( ',', $ids ) ), static fn( int $id ): bool => $id > 0 ) ) );
		$content = self::replace(
			self::BLOCK_PATTERN,
			static function ( array $m ) use ( $fn ): string {
				$attrs = json_decode( $m[5] );
				if ( ! is_object( $attrs ) ) {
					return $m[0];
				}
				$before = json_encode( $attrs );
				if ( in_array( $m[2], array( '', 'core/' ), true ) && isset( self::BLOCK_ID_ATTRS[ $m[3] ] ) ) {
					self::map_property( $attrs, self::BLOCK_ID_ATTRS[ $m[3] ], $fn );
				}
				$background = $attrs->style->background->backgroundImage ?? null; // Block support, any block.
				if ( is_object( $background ) ) {
					self::map_property( $background, 'id', $fn );
				}
				return json_encode( $attrs ) === $before ? $m[0] : $m[1] . $m[2] . $m[3] . $m[4] . serialize_block_attributes( (array) $attrs ) . $m[6];
			},
			$content
		);
		// The gallery repeats the id in data-id; elsewhere data-id can be anything.
		$content = self::replace(
			'/<img\b[^>]*\bwp-image-\d[^>]*>/i',
			static fn( array $m ): string => self::replace( '/(\sdata-id=["\']?)([1-9]\d*)/', static fn( array $d ): string => $d[1] . $fn( (int) $d[2] ), $m[0] ),
			$content
		);
		$content = self::replace( '/\bwp-image-([1-9]\d*)/', static fn( array $m ): string => 'wp-image-' . $fn( (int) $m[1] ), $content );
		return self::replace( '/(\[gallery[^\]]*\bids=["\'])([\d,\s]+)(["\'])/', static fn( array $m ): string => $m[1] . $list( $m[2] ) . $m[3], $content );
	}

	/** @param callable(int): int $fn */
	private static function map_property( object $node, string $key, callable $fn ): void {
		$one = static function ( mixed $id ) use ( $fn ): mixed {
			if ( is_int( $id ) && $id > 0 ) {
				return $fn( $id );
			}
			return is_string( $id ) && ctype_digit( $id ) && (int) $id > 0 ? (string) $fn( (int) $id ) : $id;
		};
		if ( isset( $node->$key ) ) {
			$node->$key = is_array( $node->$key ) ? array_map( $one, $node->$key ) : $one( $node->$key );
		}
	}

	/** preg_replace_callback() that never turns content into an empty string when PCRE gives up. */
	private static function replace( string $pattern, callable $fn, string $subject ): string {
		$out = preg_replace_callback( $pattern, $fn, $subject );
		if ( null === $out ) {
			throw new RuntimeException( 'The content could not be searched for attachment ids: ' . preg_last_error_msg() );
		}
		return $out;
	}

	/**
	 * Replace the host in URLs (https/http/protocol-relative, JSON-escaped too). A longer host stays:
	 * example.com does not match example.com.au (the rule of the host search-replace).
	 * Serialized values are not touched by callers (length prefixes).
	 *
	 * @param array<string, string> $hosts from host => to host
	 */
	public static function rewrite_hosts( string $value, array $hosts ): string {
		$map = array();
		foreach ( $hosts as $from => $to ) {
			if ( '' !== trim( $from ) && '' !== trim( $to ) ) {
				$map[ strtolower( trim( $from ) ) ] = trim( $to );
			}
		}
		if ( array() === $map ) {
			return $value;
		}
		$names = implode( '|', array_map( static fn( string $h ): string => preg_quote( $h, '~' ), array_map( 'strval', array_keys( $map ) ) ) );
		return self::replace(
			'~(//|\\\\/\\\\/)(' . $names . ')(?![a-z0-9-]|\.[a-z0-9])~i',
			static fn( array $m ): string => $m[1] . $map[ strtolower( $m[2] ) ],
			$value
		);
	}

	/**
	 * @param mixed $raw
	 * @return array<string, string>
	 */
	public static function host_map( mixed $raw ): array {
		$out = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $from => $to ) {
				if ( is_string( $from ) && is_string( $to ) && '' !== $from && '' !== $to ) {
					$out[ strtolower( $from ) ] = strtolower( $to );
				}
			}
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array<int, int> old => new (positive ints only)
	 */
	public static function id_map( mixed $raw ): array {
		$out = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $old => $new ) {
				if ( is_numeric( $old ) && is_numeric( $new ) && (int) $old > 0 && (int) $new > 0 ) {
					$out[ (int) $old ] = (int) $new;
				}
			}
		}
		return $out;
	}

	// -- export ----------------------------------------------------------------

	/**
	 * Lossless export of one post: row, ALL postmeta raw (meta_id order, duplicates kept),
	 * every taxonomy term, referenced attachment ids, parent.
	 *
	 * @param array<int, string> $meta_exclude
	 * @param array<int, string> $include meta|terms|attachments
	 * @return array<string, mixed>|null
	 */
	public static function export_post( int $post_id, array $meta_exclude, array $include ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $post_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$post = array();
		$b64  = array();
		foreach ( $row as $col => $val ) {
			$val = null === $val ? '' : (string) $val;
			if ( mb_check_encoding( $val, 'UTF-8' ) ) {
				$post[ (string) $col ] = $val;
			} else {
				$b64[ (string) $col ] = base64_encode( $val );
			}
		}
		$out = array(
			'id'   => $post_id,
			'post' => $post,
		);
		if ( array() !== $b64 ) {
			$out['post_b64'] = $b64;
		}

		$refs = array();
		$meta = array();
		if ( in_array( 'meta', $include, true ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id ASC", $post_id ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $m ) {
				$key = (string) $m['meta_key'];
				if ( in_array( $key, $meta_exclude, true ) ) {
					continue;
				}
				$val  = null === $m['meta_value'] ? null : (string) $m['meta_value'];
				$item = array( 'key' => $key ) + self::pack( $val );
				if ( null !== $val ) {
					$item['serialized']  = is_serialized( $val );
					$item['has_dynamic'] = str_contains( $val, '__dynamic__' );
				}
				$meta[] = $item;
				if ( null === $val ) {
					continue;
				}
				if ( in_array( $key, self::IMAGE_ID_KEYS, true ) && ctype_digit( $val ) ) {
					$refs[ (int) $val ][] = $key;
				} elseif ( '_product_image_gallery' === $key ) {
					foreach ( explode( ',', $val ) as $v ) {
						if ( (int) $v > 0 ) {
							$refs[ (int) $v ][] = $key;
						}
					}
				} elseif ( '_elementor_data' === $key ) {
					foreach ( self::elementor_ids( $val ) as $v ) {
						$refs[ $v ][] = '_elementor_data';
					}
				}
			}
			$out['meta'] = $meta;
		}
		foreach ( self::content_ids( (string) ( $row['post_content'] ?? '' ) ) as $v ) {
			$refs[ $v ][] = 'post_content';
		}
		unset( $refs[ $post_id ] );
		$out['refs'] = array();
		foreach ( $refs as $aid => $where ) {
			$out['refs'][] = array( 'id' => (int) $aid, 'where' => array_values( array_unique( $where ) ) );
		}

		if ( in_array( 'terms', $include, true ) ) {
			$terms = array();
			$taxes = get_object_taxonomies( (string) $row['post_type'] );
			foreach ( $taxes as $tax ) {
				$list = wp_get_object_terms( $post_id, $tax );
				if ( is_wp_error( $list ) ) {
					continue;
				}
				foreach ( $list as $t ) {
					$parent_slug = '';
					if ( $t->parent > 0 ) {
						$p = get_term( $t->parent, $tax );
						if ( $p instanceof WP_Term ) {
							$parent_slug = $p->slug;
						}
					}
					$terms[] = array(
						'taxonomy'    => $t->taxonomy,
						'slug'        => $t->slug,
						'name'        => $t->name,
						'description' => $t->description,
						'parent'      => $parent_slug,
						'term_id'     => (int) $t->term_id,
					);
				}
			}
			$out['terms'] = $terms;
		}

		$parent_id = (int) ( $row['post_parent'] ?? 0 );
		if ( $parent_id > 0 ) {
			$p = get_post( $parent_id );
			if ( $p instanceof WP_Post ) {
				$out['parent'] = array(
					'id'        => $parent_id,
					'post_name' => $p->post_name,
					'post_type' => $p->post_type,
				);
			}
		}

		if ( in_array( 'attachments', $include, true ) ) {
			$att = array();
			foreach ( $out['refs'] as $ref ) {
				$aid = (int) $ref['id'];
				$ap  = get_post( $aid );
				if ( ! $ap instanceof WP_Post || 'attachment' !== $ap->post_type ) {
					continue;
				}
				$ameta = array();
				$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id ASC", $aid ), ARRAY_A );
				foreach ( is_array( $rows ) ? $rows : array() as $m ) {
					$ameta[] = array( 'key' => (string) $m['meta_key'] ) + self::pack( null === $m['meta_value'] ? null : (string) $m['meta_value'] );
				}
				$att[ (string) $aid ] = array(
					'post_title'     => $ap->post_title,
					'post_name'      => $ap->post_name,
					'post_excerpt'   => $ap->post_excerpt,
					'post_content'   => $ap->post_content,
					'post_mime_type' => $ap->post_mime_type,
					'post_parent'    => (int) $ap->post_parent,
					'guid'           => $ap->guid,
					'attached_file'  => (string) get_post_meta( $aid, '_wp_attached_file', true ),
					'meta'           => $ameta,
				);
			}
			$out['attachments'] = $att;
		}
		return $out;
	}
}
