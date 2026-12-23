<?php
/**
 * Overlord MCP fatal probe: records the last fatal also where the fatal-error-handler drop-in does not run (another
 * plugin owns that file, or WP_DISABLE_FATAL_ERROR_HANDLER is set).
 * Marker: MCP_BRIDGE_FATAL_DROPIN
 *
 * Deliberately NO "Plugin Name:" header. This file ships inside the plugin folder (dropins/), and WordPress'
 * get_plugins() scans one folder level deep: a header here makes it a second "plugin" of the package, and
 * Plugin_Upgrader::plugin_info() (what the legacy bridge's plugins/install reports as plugin_file) takes the
 * first of get_plugins() sorted by Name, so this file would be reported (and activated) instead of the main file.
 *
 * @package WP_MCP_Bridge
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

register_shutdown_function( 'mcp_bridge_fatal_shutdown_backup' );

function mcp_bridge_fatal_shutdown_backup(): void {
	$dir = '@@OVP_STORE@@'; // Written by Ovp_Fatal::install().
	$err = error_get_last();
	if ( ! is_array( $err ) || ! in_array( (int) $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) || ! is_dir( $dir ) ) {
		return;
	}
	$row = array(
		'time'    => gmdate( 'c' ),
		'type'    => (int) $err['type'],
		'message' => (string) $err['message'],
		'file'    => (string) $err['file'],
		'line'    => (int) $err['line'],
	);
	@file_put_contents( $dir . '/fatal-latest.json', (string) json_encode( $row, JSON_INVALID_UTF8_SUBSTITUTE ), LOCK_EX );
}
