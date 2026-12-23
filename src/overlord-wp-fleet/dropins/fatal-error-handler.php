<?php
/**
 * WordPress fatal-error-handler drop-in: records the last fatal, then WordPress handles it as always (recovery
 * mail to the owner, pause of the broken extension in recovery mode, error page).
 * Marker: MCP_BRIDGE_FATAL_DROPIN
 *
 * Loaded from wp-settings.php before plugins, so it uses no plugin class. Ovp_Fatal::install() writes the private
 * data folder into STORE. If show-fatals.flag exists there, the page shows the PHP error.
 *
 * @package WP_MCP_Bridge
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) || ! class_exists( 'WP_Fatal_Error_Handler' ) ) {
	return null; // WordPress then uses its own handler.
}

if ( ! defined( 'MCP_BRIDGE_FATAL_DROPIN' ) ) {
	define( 'MCP_BRIDGE_FATAL_DROPIN', '2.0.0' );
}

final class MCP_Bridge_Fatal_Error_Handler extends WP_Fatal_Error_Handler {

	private const STORE = '@@OVP_STORE@@';

	public function handle() {
		$error = error_get_last();
		if ( is_array( $error ) && in_array( (int) $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) && is_dir( self::STORE ) ) {
			$row = array(
				'time'    => gmdate( 'c' ),
				'type'    => (int) $error['type'],
				'message' => (string) $error['message'],
				'file'    => (string) $error['file'],
				'line'    => (int) $error['line'],
			);
			@file_put_contents( self::STORE . '/fatal-latest.json', (string) json_encode( $row, JSON_INVALID_UTF8_SUBSTITUTE ), LOCK_EX );
		}
		parent::handle();
	}

	/**
	 * @param array         $error   As from error_get_last().
	 * @param true|WP_Error $handled Whether recovery mode handled the error.
	 */
	protected function display_error_template( $error, $handled ) {
		if ( ! is_file( self::STORE . '/show-fatals.flag' ) ) {
			parent::display_error_template( $error, $handled );
			return;
		}
		if ( ! headers_sent() ) {
			http_response_code( 500 );
			header( 'Content-Type: text/html; charset=utf-8' );
		}
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>PHP fatal</title></head><body><h1>PHP fatal</h1><pre>';
		echo htmlspecialchars( $error['message'] . "\n" . $error['file'] . ':' . $error['line'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		echo '</pre></body></html>';
	}
}

return new MCP_Bridge_Fatal_Error_Handler();
