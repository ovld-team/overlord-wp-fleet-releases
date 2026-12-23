<?php
/**
 * Uninstall: remove only what this plugin itself created. Nothing is sent anywhere (the master is
 * told by revoking the site in its panel). Deactivation does not run this.
 *
 * HARD RULE: uninstall never deletes, trashes or reassigns a post, page, attachment, menu, user,
 * user meta, post meta or term. It never calls wp_delete_user(), wp_delete_post() or
 * wp_delete_attachment(), and it never runs SQL against a table other than wp_options and this
 * plugin's own replay table.
 *
 * Why: up to 2.0.5 this file ended with wp_delete_user( mcp_bridge_service ) with no reassign.
 * WordPress then deletes (pages: trashes, attachments: removes with their files) every post the
 * service account authored, which is all content and media created through the bridge. On
 * 2026-11-10 a migration deleted an older copy of this plugin on a production site and 13 pages
 * plus about 135 attachments were lost. The service account and everything it authored now stay.
 * The account has a random 64-character password that was never shown to anyone, and it only acted
 * while a verified signed request ran, which needs this plugin. After uninstall it is visible in
 * Users, as before; an administrator can remove it there by hand, and
 * WordPress then asks where to attribute its content.
 *
 * What is removed, and why each item is safe. On a multisite the first three are done for every site:
 *  - wp_options rows named ovp_*, _ovp_* and the transients ovp_* (this plugin: keys, tier cap, schema, autopair state).
 *  - The replay table {prefix}ovp_nonces (this plugin's own; only nonce hashes and expiry times).
 *  - The cron events ovp_heartbeat, ovp_heartbeat_retry, ovp_heartbeat_post_update, ovp_self_update_tick, ovp_gc (this plugin's own hooks).
 *  - The staging folder (.ovp-data beside the WordPress folder, uploads/ovp-stage, or OVP_STAGE_DIR): snapshots,
 *    backups and staged uploads of this plugin, by name. The folder itself goes only if it is then empty. When
 *    another WordPress folder lies beside this one, .ovp-data stays, because both sites may use it.
 *  - Only while the legacy 1.x plugin (wp-mcp-bridge) is NOT active: wp_options rows named
 *    mcp_bridge_* (credentials and settings of the 1.x scheme this plugin replaced), the fatal-error
 *    drop-ins that carry the marker MCP_BRIDGE_FATAL_DROPIN (files only this plugin family writes;
 *    any other file at those paths is left alone), and in uploads/mcp-bridge the named state files
 *    (hash and flag files), the snapshots in backups/ and the unfinished uploads in push/; the
 *    directory is removed only if it is then empty. While the legacy plugin is active it
 *    still needs all of these, and removing them would cut its live connection.
 *  - Regardless of the legacy plugin: the mu-plugin 000-ovp-update-guard.php, only when its first
 *    800 bytes carry the marker OVP_UPDATE_GUARD. It is a temporary load guard that only this plugin
 *    writes during its own update; any other file at that path is left alone.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Is the legacy 1.x plugin active in one of these lists of plugin files?
$ovp_has_legacy = static function ( array $files ): bool {
	foreach ( $files as $file ) {
		$file = is_string( $file ) ? strtolower( str_replace( '\\', '/', $file ) ) : '';
		if ( str_starts_with( $file, 'wp-mcp-bridge/' ) || 'wp-mcp-bridge.php' === $file ) {
			return true;
		}
	}
	return false;
};
// Delete a folder of this plugin. Never follows a symlink.
$ovp_remove_tree = static function ( string $path ) use ( &$ovp_remove_tree ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( (array) scandir( $path ) as $leaf ) {
		if ( is_string( $leaf ) && '.' !== $leaf && '..' !== $leaf ) {
			$ovp_remove_tree( $path . '/' . $leaf );
		}
	}
	@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
};

$ovp_multisite  = function_exists( 'is_multisite' ) && is_multisite();
$ovp_net_legacy = $ovp_multisite && $ovp_has_legacy( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
$ovp_blogs      = $ovp_multisite ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );

$ovp_legacy_active = $ovp_net_legacy; // On any site: the drop-ins and uploads/mcp-bridge are shared by all of them.
$ovp_stage_roots   = array( WP_CONTENT_DIR . '/uploads/ovp-stage' );
if ( defined( 'OVP_STAGE_DIR' ) && is_string( OVP_STAGE_DIR ) && '' !== OVP_STAGE_DIR ) {
	$ovp_stage_roots[] = OVP_STAGE_DIR;
}
$ovp_parent = dirname( rtrim( (string) ABSPATH, '/\\' ) );
if ( count( (array) glob( $ovp_parent . '/*/wp-includes/version.php' ) ) < 2 ) {
	$ovp_stage_roots[] = $ovp_parent . '/.ovp-data';
}

foreach ( $ovp_blogs as $ovp_blog ) {
	if ( $ovp_multisite ) {
		switch_to_blog( (int) $ovp_blog );
	}
	$ovp_site_legacy   = $ovp_net_legacy || $ovp_has_legacy( (array) get_option( 'active_plugins', array() ) );
	$ovp_legacy_active = $ovp_legacy_active || $ovp_site_legacy;

	// Options of this plugin (and, when the legacy plugin is gone, of its 1.x predecessor). wp_options only.
	$ovp_prefixes = array( 'ovp_', '_ovp_', '_transient_ovp_', '_transient_timeout_ovp_' );
	if ( ! $ovp_site_legacy ) {
		$ovp_prefixes[] = 'mcp_bridge_';
	}
	foreach ( $ovp_prefixes as $ovp_prefix ) {
		$ovp_like = $wpdb->esc_like( $ovp_prefix ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $ovp_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ovp_nonces" ); // phpcs:ignore WordPress.DB

	wp_clear_scheduled_hook( 'ovp_heartbeat' );
	wp_clear_scheduled_hook( 'ovp_heartbeat_retry' );
	wp_clear_scheduled_hook( 'ovp_gc' );
	wp_clear_scheduled_hook( 'ovp_heartbeat_post_update' );
	wp_clear_scheduled_hook( 'ovp_self_update_tick' );
	if ( $ovp_multisite ) {
		restore_current_blog();
	}
}

// By name: OVP_STAGE_DIR may point to a folder that holds other files too.
foreach ( $ovp_stage_roots as $ovp_root ) {
	if ( ! is_dir( $ovp_root ) || is_link( $ovp_root ) ) {
		continue;
	}
	foreach ( array( 'stage', 'tmp', 'backups', 'pending', 'self-update', 'meta-snapshots', 'fatal-latest.json', 'show-fatals.flag' ) as $ovp_leaf ) {
		$ovp_remove_tree( $ovp_root . '/' . $ovp_leaf );
	}
	// The deny rules go last, and only from a folder that holds nothing else.
	if ( array() === array_diff( (array) scandir( $ovp_root ), array( '.', '..', '.htaccess', 'index.php' ) ) ) {
		$ovp_remove_tree( $ovp_root );
	}
}

if ( ! $ovp_legacy_active ) {
	$ovp_unlink_ours = static function ( string $path ): void {
		if ( ! is_file( $path ) || is_link( $path ) ) {
			return;
		}
		$head = (string) file_get_contents( $path, false, null, 0, 800 );
		if ( str_contains( $head, 'MCP_BRIDGE_FATAL_DROPIN' ) ) {
			unlink( $path );
		}
	};
	$ovp_unlink_ours( trailingslashit( WP_CONTENT_DIR ) . 'fatal-error-handler.php' );
	$ovp_unlink_ours( trailingslashit( WP_CONTENT_DIR ) . 'mcp-bridge-oob.php' );
	$ovp_unlink_ours( trailingslashit( WP_CONTENT_DIR ) . 'mcp-bridge-oob-lib.php' );
	$ovp_mu = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
	$ovp_unlink_ours( trailingslashit( $ovp_mu ) . '000-mcp-bridge-fatal.php' );
	$ovp_store = trailingslashit( WP_CONTENT_DIR ) . 'uploads/mcp-bridge';
	foreach ( array( 'oob.sha256', 'oob-hop.sha256', 'show-fatals.flag', 'fatal-latest.json', 'index.html', 'index.php', '.htaccess' ) as $ovp_leaf ) {
		$ovp_p = $ovp_store . '/' . $ovp_leaf;
		if ( is_file( $ovp_p ) && ! is_link( $ovp_p ) ) {
			unlink( $ovp_p );
		}
	}
	if ( is_dir( $ovp_store ) && ! is_link( $ovp_store ) ) {
		$ovp_remove_tree( $ovp_store . '/backups' );
		$ovp_remove_tree( $ovp_store . '/push' );
		@rmdir( $ovp_store ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- only succeeds when empty: files of others keep it.
	}
}

// The update guard is ours alone (written only during a self-update), so it goes whether or not the
// legacy plugin is active. Same rule as above: only a file that carries the marker.
$ovp_unlink_guard = static function ( string $path ): void {
	if ( ! is_file( $path ) || is_link( $path ) ) {
		return;
	}
	$head = (string) file_get_contents( $path, false, null, 0, 800 );
	if ( str_contains( $head, 'OVP_UPDATE_GUARD' ) ) {
		unlink( $path );
	}
};
$ovp_mu_dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
$ovp_unlink_guard( trailingslashit( $ovp_mu_dir ) . '000-ovp-update-guard.php' );

// The service account (login mcp_bridge_service) and every post, page, attachment and menu it
// authored are deliberately left untouched. See the header of this file.
