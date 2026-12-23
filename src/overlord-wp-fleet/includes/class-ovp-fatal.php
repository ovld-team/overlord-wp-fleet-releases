<?php
/**
 * Installs the fatal drop-ins and reads what they record. Hostinger has no cPanel
 * error_log; these files are the probe that still works when REST is 500.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Fatal {

	public const MARKER     = 'MCP_BRIDGE_FATAL_DROPIN';
	public const SHOW_OPT   = 'mcp_bridge_show_fatals';
	/** Where versions up to 2.2.0 and the legacy 1.x plugin keep their state. A web server may hand this folder out. */
	private const OLD_STORE = 'uploads/mcp-bridge';

	/** Folder of the record and the show flag: the private data folder, or the one of the legacy plugin while it runs. */
	private static function store_dir(): ?string {
		if ( Ovp_Migration::legacy_active() ) {
			return trailingslashit( WP_CONTENT_DIR ) . self::OLD_STORE;
		}
		$dir = OVP_Upload::base_dir();
		return is_string( $dir ) ? $dir : null;
	}

	/** The wporg build ships no drop-ins and never writes into wp-content or mu-plugins. */
	public static function dropins_supported(): bool {
		return 'wporg' !== Ovp_Tiers::flavor();
	}

	public static function ensure_installed(): void {
		if ( ! self::dropins_supported() ) {
			return;
		}
		// OVP_Upload::remember_root() deletes the option when the data folder moves: its path is part of the drop-ins.
		if ( OVP_FLEET_VERSION !== (string) get_option( 'mcp_bridge_fatal_dropin', '' ) ) {
			self::install();
		}
	}

	public static function install(): array {
		if ( ! self::dropins_supported() ) {
			return array( 'installed' => array( 'skipped' => 'not-in-build' ), 'store' => '', 'showing' => false );
		}
		// The legacy 1.x plugin owns the same drop-in files (same names, same marker). Overwriting them
		// while it runs would flip-flop with its own installer; Ovp_Migration::retire installs ours.
		if ( Ovp_Migration::legacy_active() ) {
			return array( 'installed' => array( 'skipped' => 'legacy-active' ), 'store' => '', 'showing' => false );
		}
		$store = self::store_dir();
		self::remove_old_files( $store );

		$copied = array();
		$root   = trailingslashit( dirname( __DIR__ ) );
		$copied['fatal-error-handler'] = self::write_dropin(
			$root . 'dropins/fatal-error-handler.php',
			trailingslashit( WP_CONTENT_DIR ) . 'fatal-error-handler.php',
			(string) $store
		);

		$mu = self::mu_dir();
		if ( ! is_dir( $mu ) ) {
			wp_mkdir_p( $mu );
		}
		$copied['mu'] = self::write_dropin(
			$root . 'dropins/000-mcp-bridge-fatal.php',
			$mu . '000-mcp-bridge-fatal.php',
			(string) $store
		);

		$failed = array_filter(
			$copied,
			static fn( string $state ): bool => in_array( $state, array( 'copy-failed', 'missing-src' ), true )
		);
		if ( array() === $failed ) {
			update_option( 'mcp_bridge_fatal_dropin', OVP_FLEET_VERSION, false );
		}

		return array(
			'installed' => $copied,
			'store'     => null === $store ? '' : basename( $store ),
			'showing'   => self::is_showing(),
		);
	}

	private static function mu_dir(): string {
		return trailingslashit( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' );
	}

	/** Up to 2.2.0: the disabled out-of-band files in wp-content, and the record, the flag and old token hashes below uploads/. */
	private static function remove_old_files( ?string $store ): void {
		foreach ( array( 'mcp-bridge-oob.php', 'mcp-bridge-oob-lib.php' ) as $leaf ) {
			$path = trailingslashit( WP_CONTENT_DIR ) . $leaf;
			if ( is_file( $path ) && self::is_ours( $path ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		$old = trailingslashit( WP_CONTENT_DIR ) . self::OLD_STORE;
		if ( null !== $store && is_file( $old . '/show-fatals.flag' ) ) {
			file_put_contents( $store . '/show-fatals.flag', '1' );
		}
		foreach ( array( 'show-fatals.flag', 'fatal-latest.json', 'oob.sha256', 'oob-hop.sha256' ) as $leaf ) {
			if ( is_file( $old . '/' . $leaf ) ) {
				@unlink( $old . '/' . $leaf ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
	}

	public static function set_showing( bool $on ): void {
		$dir = self::store_dir();
		if ( null === $dir ) {
			return;
		}
		$flag = $dir . '/show-fatals.flag';
		if ( $on ) {
			file_put_contents( $flag, '1' );
			update_option( self::SHOW_OPT, '1', false );
		} else {
			if ( is_file( $flag ) ) {
				unlink( $flag );
			}
			delete_option( self::SHOW_OPT );
		}
	}

	public static function is_showing(): bool {
		$dir = self::store_dir();
		return null !== $dir && is_file( $dir . '/show-fatals.flag' );
	}

	public static function last_fatal(): ?array {
		$path = self::store_dir() . '/fatal-latest.json';
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$decoded = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}
		// The message can quote a password or an e-mail address, and site-info serves this record at T0.
		$decoded['message'] = Ovp_Errors::scrub( (string) ( $decoded['message'] ?? '' ) );
		return $decoded;
	}

	/**
	 * Last fatal record if it was written at or after $ts (unix seconds). Used by the
	 * guarded plugin/theme activation to detect a fatal that happened in a request the
	 * guard itself could not observe (loopback probe, shutdown after output).
	 *
	 * @return array{time:string,type:int,message:string,file:string,line:int}|null
	 */
	public static function fatal_since( float $ts ): ?array {
		$row = self::last_fatal();
		if ( null === $row || ! isset( $row['time'] ) ) {
			return null;
		}
		$at = strtotime( (string) $row['time'] );
		if ( false === $at || (float) $at < floor( $ts ) ) {
			return null;
		}
		return array(
			'time'    => (string) $row['time'],
			'type'    => (int) ( $row['type'] ?? 0 ),
			'message' => (string) ( $row['message'] ?? '' ),
			'file'    => (string) ( $row['file'] ?? '' ),
			'line'    => (int) ( $row['line'] ?? 0 ),
		);
	}

	/**
	 * Candidate PHP log paths Hostinger / generic shared hosting actually use.
	 *
	 * @return array<int, array{path: string, exists: bool, bytes: int}>
	 */
	public static function candidate_logs(): array {
		$ini = (string) ini_get( 'error_log' );
		$paths = array(
			trailingslashit( WP_CONTENT_DIR ) . 'debug.log',
			self::store_dir() . '/fatal-latest.json',
			trailingslashit( ABSPATH ) . 'error_log',
			trailingslashit( dirname( ABSPATH ) ) . 'logs/error.log',
			trailingslashit( dirname( ABSPATH ) ) . 'logs/error_log',
		);
		if ( '' !== $ini && 'syslog' !== $ini ) {
			array_unshift( $paths, $ini );
		}

		$out = array();
		$seen = array();
		foreach ( $paths as $path ) {
			$real = $path;
			if ( isset( $seen[ $real ] ) ) {
				continue;
			}
			$seen[ $real ] = true;
			$exists        = is_readable( $path );
			$out[]         = array(
				'path'   => $path,
				'exists' => $exists,
				'bytes'  => $exists ? (int) filesize( $path ) : 0,
			);
		}
		return $out;
	}

	public static function tail_file( string $path, int $bytes ): array|WP_Error {
		$allowed = array();
		foreach ( self::candidate_logs() as $row ) {
			$allowed[ $row['path'] ] = true;
		}
		if ( ! isset( $allowed[ $path ] ) ) {
			return new WP_Error( 'mcp_bridge_log_denied', 'Path is not a known PHP log.', array( 'status' => 403 ) );
		}
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'mcp_bridge_not_found', 'Log file not readable.', array( 'status' => 404 ) );
		}
		$size   = (int) filesize( $path );
		$bytes  = max( 256, min( 256000, $bytes ) );
		$offset = max( 0, $size - $bytes );
		$fh     = fopen( $path, 'rb' );
		if ( false === $fh ) {
			return new WP_Error( 'mcp_bridge_read_failed', 'Could not read log.', array( 'status' => 502 ) );
		}
		if ( $offset > 0 ) {
			fseek( $fh, $offset );
		}
		$raw = (string) stream_get_contents( $fh );
		fclose( $fh );
		return array(
			'path'    => $path,
			'size'    => $size,
			'offset'  => $offset,
			'bytes'   => strlen( $raw ),
			'content' => $raw,
		);
	}

	/** The drop-in with the data folder written into it. Renamed into place: a half-written one would stop every request. */
	private static function write_dropin( string $src, string $dest, string $store ): string {
		if ( ! is_readable( $src ) ) {
			return 'missing-src';
		}
		if ( is_file( $dest ) && ! self::is_ours( $dest ) ) {
			return 'skipped-foreign';
		}
		$code = str_replace( "'@@OVP_STORE@@'", var_export( $store, true ), (string) file_get_contents( $src ) );
		$tmp  = $dest . '.ovp-tmp';
		if ( strlen( $code ) !== @file_put_contents( $tmp, $code ) || ! @rename( $tmp, $dest ) ) {
			@unlink( $tmp );
			return 'copy-failed';
		}
		OVP_Upload::opcache_invalidate( $dest );
		return 'copied';
	}

	private static function is_ours( string $path ): bool {
		if ( ! is_readable( $path ) ) {
			return false;
		}
		$head = (string) file_get_contents( $path, false, null, 0, 800 );
		return str_contains( $head, self::MARKER );
	}
}
