<?php
/**
 * /ovp/v1/security/* (2.1.0): the free security tools.
 *
 *   security/audit       T0  read-only checks; booleans and counts, never salt values or user lists
 *   security/integrity   T0  WordPress core files against api.wordpress.org checksums
 *   security/harden      T2  switch protections on or off (needs confirm=true)
 *   security/login-limit T2  failed-login lockout per client address and user name
 *
 * Protections are stored in two options (ovp_security_hardening, ovp_login_limit) and applied by
 * hooks registered at plugin load (Ovp_Module_Security::hooks). Everything is reversible by
 * calling the same route again; deleting the plugin removes the options (uninstall.php, ovp_*).
 * The client address is REMOTE_ADDR only; X-Forwarded-For is never trusted. Behind a proxy that address is the
 * proxy's, so the lockout cannot be turned on there.
 *
 * The checks and setters are public static methods (audit_report, integrity_report, apply_hardening,
 * apply_login_limit) shared by the signed REST routes and the wp-admin security page
 * (includes/admin/class-ovp-admin-security.php). The REST handlers only add confirm=true and the wrapping.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Module_Security extends Ovp_Module_Base {

	/** Cloudflare, https://www.cloudflare.com/ips/ */
	private const PROXY_RANGES = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
		'197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	/** Tier per tool, consumed by the route-table test. */
	public const OVP_TIER = array(
		'security_audit'  => 'T0',
		'file_integrity'  => 'T0',
		'security_harden' => 'T2',
		'login_limit_set' => 'T2',
	);

	public const HARDEN_OPTION = 'ovp_security_hardening';
	public const LIMIT_OPTION  = 'ovp_login_limit';
	public const HARDEN_KEYS   = array( 'xmlrpc', 'file_editor', 'author_enum', 'headers' );

	private const CHECKSUM_URL  = 'https://api.wordpress.org/core/checksums/1.0/';
	private const LIST_CAP      = 100;
	private const SCAN_CAP      = 30000;
	private const SALT_CONSTANTS = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' );

	/* ---------- hooks (plugin load) ---------- */

	/** @return array<string,bool> */
	public static function hardening(): array {
		$v   = get_option( self::HARDEN_OPTION, array() );
		$v   = is_array( $v ) ? $v : array();
		$out = array();
		foreach ( self::HARDEN_KEYS as $k ) {
			$out[ $k ] = ! empty( $v[ $k ] );
		}
		return $out;
	}

	/** @return array{enabled:bool,max_attempts:int,lockout_minutes:int} */
	public static function login_limit(): array {
		$v = get_option( self::LIMIT_OPTION, array() );
		$v = is_array( $v ) ? $v : array();
		return array(
			'enabled'         => ! empty( $v['enabled'] ),
			'max_attempts'    => max( 3, min( 20, (int) ( $v['max_attempts'] ?? 5 ) ) ),
			'lockout_minutes' => max( 1, min( 1440, (int) ( $v['lockout_minutes'] ?? 15 ) ) ),
		);
	}

	public static function hooks(): void {
		$h = self::hardening();
		if ( $h['xmlrpc'] ) {
			add_filter( 'xmlrpc_enabled', static fn(): bool => false );
			// xmlrpc_enabled only refuses methods that need a login; pingback.ping and system.multicall stay open unless the method list is emptied too.
			add_filter( 'xmlrpc_methods', static fn(): array => array() );
		}
		if ( $h['file_editor'] ) {
			add_filter( 'map_meta_cap', array( __CLASS__, 'deny_file_editor' ), 10, 2 );
		}
		if ( $h['author_enum'] ) {
			add_action( 'template_redirect', array( __CLASS__, 'block_author_query' ), 0 );
			add_filter( 'rest_endpoints', array( __CLASS__, 'hide_user_endpoints' ) );
			add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'drop_users_sitemap' ), 10, 2 );
		}
		if ( $h['headers'] ) {
			add_action( 'send_headers', array( __CLASS__, 'send_security_headers' ) );
		}
		if ( self::login_limit()['enabled'] ) {
			add_filter( 'authenticate', array( __CLASS__, 'login_gate' ), 100, 2 );
			add_action( 'wp_login_failed', array( __CLASS__, 'login_failed' ) );
			add_action( 'wp_login', array( __CLASS__, 'login_ok' ), 10, 2 );
		}
	}

	/** @param array<int,string> $caps */
	public static function deny_file_editor( $caps, $cap = '' ) {
		return in_array( $cap, array( 'edit_files', 'edit_plugins', 'edit_themes' ), true ) ? array( 'do_not_allow' ) : $caps;
	}

	/** ?author=N is the classic user-name probe: send anonymous visitors home. */
	public static function block_author_query(): void {
		if ( isset( $_GET['author'] ) && ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only presence is tested.
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	}

	/** @param mixed $endpoints */
	public static function hide_user_endpoints( $endpoints ) {
		if ( is_array( $endpoints ) && ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) ) {
			foreach ( array_keys( $endpoints ) as $route ) {
				if ( is_string( $route ) && 1 === preg_match( '#^/wp/v2/users(/|$)#', $route ) ) {
					unset( $endpoints[ $route ] );
				}
			}
		}
		return $endpoints;
	}

	/** @param mixed $provider */
	public static function drop_users_sitemap( $provider, $name = '' ) {
		return 'users' === $name ? false : $provider;
	}

	public static function send_security_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
		header( 'Permissions-Policy: camera=(), microphone=(), geolocation=()' );
	}

	/* ---------- login limiter ---------- */

	/** One counter per address and user name: somebody else at the same address cannot lock you out. */
	private static function limit_key( mixed $username ): string {
		$ip = Ovp_Net::remote_addr();
		return '' === $ip ? '' : substr( hash( 'sha256', $ip . '|' . strtolower( trim( is_string( $username ) ? $username : '' ) ) ), 0, 32 );
	}

	/** Does REMOTE_ADDR belong to a proxy, so that all visitors share it? */
	public static function behind_proxy(): bool {
		foreach ( array( 'HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP' ) as $h ) {
			if ( ! empty( $_SERVER[ $h ] ) ) {
				$ip = Ovp_Net::remote_addr();
				return Ovp_Net::is_blocked_ip( $ip ) || Ovp_Net::in_ranges( $ip, self::PROXY_RANGES );
			}
		}
		return false;
	}

	public static function is_locked( string $key ): bool {
		return '' !== $key && ! empty( get_transient( 'ovp_ll_lock_' . $key ) );
	}

	/**
	 * Runs after every other authenticate filter: a locked address and user name fail even with the right password.
	 *
	 * @param mixed $user
	 * @return mixed
	 */
	public static function login_gate( $user, $username = '' ) {
		$lim = self::login_limit();
		if ( $lim['enabled'] && self::is_locked( self::limit_key( $username ) ) ) {
			return new WP_Error( 'ovp_login_locked', 'Too many failed login attempts. Try again later.' );
		}
		return $user;
	}

	public static function login_failed( $username = '' ): void {
		$lim = self::login_limit();
		$key = self::limit_key( $username );
		if ( ! $lim['enabled'] || '' === $key || self::is_locked( $key ) ) {
			return;
		}
		$ttl = $lim['lockout_minutes'] * 60;
		$n   = (int) get_transient( 'ovp_ll_cnt_' . $key ) + 1;
		if ( $n >= $lim['max_attempts'] ) {
			set_transient( 'ovp_ll_lock_' . $key, 1, $ttl );
			delete_transient( 'ovp_ll_cnt_' . $key );
			return;
		}
		set_transient( 'ovp_ll_cnt_' . $key, $n, $ttl );
	}

	/** Clears the counters of both names a user can log in with. */
	public static function login_ok( $login = '', $user = null ): void {
		foreach ( array( $login, $user instanceof WP_User ? $user->user_email : $login ) as $name ) {
			$key = self::limit_key( $name );
			if ( '' !== $key ) {
				delete_transient( 'ovp_ll_cnt_' . $key );
			}
		}
	}

	/* ---------- routes ---------- */

	public function register_routes(): void {
		$this->route( 'GET', 'security/audit', array( $this, 'audit' ) );
		$this->route( 'GET', 'security/integrity', array( $this, 'integrity' ) );
		$this->route( 'POST', 'security/harden', array( $this, 'harden' ) );
		$this->route( 'POST', 'security/login-limit', array( $this, 'login_limit_set' ) );
	}

	/**
	 * @param list<array<string,string>> $checks
	 */
	private static function add( array &$checks, string $id, string $status, string $message ): void {
		$checks[] = array( 'id' => $id, 'status' => $status, 'message' => $message );
	}

	private static function perm( string $path ): ?int {
		if ( ! file_exists( $path ) ) {
			return null;
		}
		$p = @fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false === $p ? null : $p & 0777;
	}

	/** Static twin of Ovp_Module_Base::error(): the same WP_Error shape the REST handlers return. */
	private static function fail( string $code, string $message, int $status = 400 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** Read-only. Every finding is a boolean, a count or a version; no salt value, user name or path outside ABSPATH is returned. */
	public function audit(): WP_REST_Response {
		return $this->success( self::audit_report() );
	}

	/**
	 * The audit itself (shared by the audit route and the wp-admin dashboard and security page). No network.
	 *
	 * @return array{summary:array{ok:int,warn:int,fail:int},checks:list<array{id:string,status:string,message:string}>,outdated_plugins:list<array{plugin:string,new_version:string}>,hardening:array<string,bool>,login_limit:array{enabled:bool,max_attempts:int,lockout_minutes:int}}
	 */
	public static function audit_report(): array {
		global $wp_version;
		$c = array();

		$core = get_site_transient( 'update_core' );
		$upd  = is_object( $core ) && is_array( $core->updates ?? null ) ? $core->updates : array();
		$new  = '';
		foreach ( $upd as $u ) {
			if ( is_object( $u ) && 'upgrade' === ( $u->response ?? '' ) ) {
				$new = (string) ( $u->current ?? '' );
				break;
			}
		}
		'' === $new
			? self::add( $c, 'wp_version', 'ok', 'WordPress ' . $wp_version . ' has no pending core update.' )
			: self::add( $c, 'wp_version', 'warn', 'WordPress ' . $wp_version . ' is installed; ' . $new . ' is available.' );

		version_compare( PHP_VERSION, '8.3', '>=' )
			? self::add( $c, 'php_version', 'ok', 'PHP ' . PHP_VERSION . ' is still supported.' )
			: self::add( $c, 'php_version', 'fail', 'PHP ' . PHP_VERSION . ' no longer receives security fixes.' );

		$dbg  = defined( 'WP_DEBUG' ) && constant( 'WP_DEBUG' );
		$disp = $dbg && ( ! defined( 'WP_DEBUG_DISPLAY' ) || constant( 'WP_DEBUG_DISPLAY' ) );
		$dlog = $dbg && defined( 'WP_DEBUG_LOG' ) && true === constant( 'WP_DEBUG_LOG' );
		! $dbg
			? self::add( $c, 'debug', 'ok', 'WP_DEBUG is off.' )
			: self::add( $c, 'debug', $disp ? 'fail' : 'warn', 'WP_DEBUG is on' . ( $disp ? ' and errors are shown to visitors' : '' ) . ( $dlog ? '; wp-content/debug.log is written and may be publicly readable' : '' ) . '.' );
		defined( 'SCRIPT_DEBUG' ) && constant( 'SCRIPT_DEBUG' )
			? self::add( $c, 'script_debug', 'warn', 'SCRIPT_DEBUG is on.' )
			: self::add( $c, 'script_debug', 'ok', 'SCRIPT_DEBUG is off.' );

		$h        = self::hardening();
		$edit_off = ( defined( 'DISALLOW_FILE_EDIT' ) && constant( 'DISALLOW_FILE_EDIT' ) ) || $h['file_editor'];
		$edit_off
			? self::add( $c, 'file_editor', 'ok', 'The theme and plugin file editor is disabled.' )
			: self::add( $c, 'file_editor', 'warn', 'The theme and plugin file editor is enabled (security_harden can disable it).' );

		$xml = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'xmlrpc_enabled', true ) : true;
		$xml
			? self::add( $c, 'xmlrpc', 'warn', 'XML-RPC is enabled (security_harden can disable it).' )
			: self::add( $c, 'xmlrpc', 'ok', 'XML-RPC is disabled.' );

		false !== get_user_by( 'login', 'admin' )
			? self::add( $c, 'admin_user', 'warn', 'A user named "admin" exists; it is the first name attackers try.' )
			: self::add( $c, 'admin_user', 'ok', 'No user is named "admin".' );

		$weak = 0;
		foreach ( self::SALT_CONSTANTS as $s ) {
			$v = defined( $s ) ? (string) constant( $s ) : '';
			if ( strlen( $v ) < 32 || str_contains( $v, 'put your unique phrase here' ) ) {
				++$weak;
			}
		}
		0 === $weak
			? self::add( $c, 'salts', 'ok', 'All 8 authentication keys and salts are set and not the default.' )
			: self::add( $c, 'salts', 'fail', $weak . ' of 8 authentication keys or salts are missing, short or the default text.' );

		$perm_bad  = array(); // World-writable: fail.
		$perm_warn = array(); // Group-writable or world-readable (0644 is the WordPress default): advice only.
		$cfg       = is_file( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
		$pc        = self::perm( $cfg );
		if ( null !== $pc && ( $pc & 0002 ) ) {
			$perm_bad[] = 'wp-config.php is ' . decoct( $pc ) . ' (world writable)';
		} elseif ( null !== $pc && ( $pc & 0020 ) ) {
			$perm_warn[] = 'wp-config.php is ' . decoct( $pc ) . ' (group writable)';
		}
		if ( null !== $pc && ( $pc & 0004 ) ) {
			$perm_warn[] = 'wp-config.php is ' . decoct( $pc ) . ' (world readable; 640 or 600 is safer where the host allows it)';
		}
		$pw = self::perm( WP_CONTENT_DIR );
		if ( null !== $pw && ( $pw & 0002 ) ) {
			$perm_bad[] = 'wp-content is ' . decoct( $pw ) . ' (world writable)';
		}
		$ph = self::perm( ABSPATH . '.htaccess' );
		if ( null !== $ph && ( $ph & 0002 ) ) {
			$perm_bad[] = '.htaccess is ' . decoct( $ph ) . ' (world writable)';
		}
		if ( array() !== $perm_bad ) {
			self::add( $c, 'file_permissions', 'fail', implode( '; ', array_slice( array_merge( $perm_bad, $perm_warn ), 0, 4 ) ) . '.' );
		} elseif ( array() !== $perm_warn ) {
			self::add( $c, 'file_permissions', 'warn', implode( '; ', array_slice( $perm_warn, 0, 4 ) ) . '.' );
		} else {
			self::add( $c, 'file_permissions', 'ok', 'wp-config.php, wp-content and .htaccess have sane permissions.' );
		}

		str_starts_with( home_url(), 'https://' )
			? self::add( $c, 'https', 'ok', 'The site address uses https.' )
			: self::add( $c, 'https', 'warn', 'The site address does not use https.' );

		$out_pl = array();
		$ut     = get_site_transient( 'update_plugins' );
		if ( is_object( $ut ) && is_array( $ut->response ?? null ) ) {
			foreach ( $ut->response as $file => $info ) {
				$out_pl[] = array( 'plugin' => (string) $file, 'new_version' => is_object( $info ) ? (string) ( $info->new_version ?? '' ) : '' );
			}
		}
		array() === $out_pl
			? self::add( $c, 'plugins', 'ok', 'No plugin update is pending.' )
			: self::add( $c, 'plugins', 'warn', count( $out_pl ) . ' plugin(s) have an update available.' );

		$ll = self::login_limit();
		if ( ! $ll['enabled'] ) {
			self::add( $c, 'login_limit', 'warn', 'Failed-login lockout is off (login_limit_set can turn it on).' );
		} elseif ( self::behind_proxy() ) {
			self::add( $c, 'login_limit', 'warn', 'Failed-login lockout is on, but this site is behind a proxy: all visitors share one address, so a bot can lock a user name for everyone. Turn it off and limit logins at the proxy.' );
		} else {
			self::add( $c, 'login_limit', 'ok', 'Failed logins lock an address out of a user name after ' . $ll['max_attempts'] . ' attempts for ' . $ll['lockout_minutes'] . ' minutes.' );
		}

		$n = array( 'ok' => 0, 'warn' => 0, 'fail' => 0 );
		foreach ( $c as $row ) {
			++$n[ $row['status'] ];
		}
		return array(
			'summary'          => $n,
			'checks'           => $c,
			'outdated_plugins' => array_slice( $out_pl, 0, 50 ),
			'hardening'        => $h,
			'login_limit'      => $ll,
		);
	}

	/**
	 * Core files against the official checksums. Reports modified, missing and unexpected files
	 * (lists cut at 100). wp-content is skipped on purpose. Needs outbound HTTPS to api.wordpress.org.
	 */
	public function integrity(): WP_REST_Response|WP_Error {
		$r = self::integrity_report();
		return $r instanceof WP_Error ? $r : $this->success( $r );
	}

	/**
	 * The integrity check itself (shared by the integrity route and the wp-admin security page, where it
	 * only runs from a button). Calls api.wordpress.org.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function integrity_report(): array|WP_Error {
		global $wp_version;
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
		$locale = 1 === preg_match( '/^[A-Za-z_]{2,12}$/', $locale ) ? $locale : 'en_US';
		$url    = self::CHECKSUM_URL . '?version=' . rawurlencode( (string) $wp_version ) . '&locale=' . rawurlencode( $locale );
		$res    = wp_remote_get( $url, array( 'timeout' => 20, 'redirection' => 0 ) );
		if ( is_wp_error( $res ) ) {
			return self::fail( 'ovp_integrity_unavailable', Ovp_Errors::scrub( $res->get_error_message() ), 502 );
		}
		if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return self::fail( 'ovp_integrity_unavailable', 'api.wordpress.org answered HTTP ' . wp_remote_retrieve_response_code( $res ) . ' (an unreleased or custom WordPress version has no checksums).', 502 );
		}
		$json = json_decode( wp_remote_retrieve_body( $res ), true, 8 );
		$sums = is_array( $json ) && is_array( $json['checksums'] ?? null ) ? $json['checksums'] : null;
		if ( is_array( $sums ) && isset( $sums[ $wp_version ] ) && is_array( $sums[ $wp_version ] ) ) {
			$sums = $sums[ $wp_version ];
		}
		if ( ! is_array( $sums ) || array() === $sums ) {
			return self::fail( 'ovp_integrity_unavailable', 'No checksums for WordPress ' . $wp_version . '.', 502 );
		}

		$base     = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
		$modified = array();
		$missing  = array();
		$known    = array();
		$checked  = 0;
		foreach ( $sums as $rel => $md5 ) {
			if ( ! is_string( $rel ) || ! is_string( $md5 ) || '' === $rel || str_contains( $rel, '..' ) || str_starts_with( $rel, '/' ) || str_starts_with( $rel, 'wp-content/' ) ) {
				continue;
			}
			$known[ $rel ] = true;
			$file          = $base . $rel;
			++$checked;
			if ( ! is_file( $file ) ) {
				$missing[] = $rel;
			} elseif ( ! hash_equals( strtolower( $md5 ), (string) md5_file( $file ) ) ) {
				$modified[] = $rel;
			}
		}

		$unexpected = array();
		$scanned    = 0;
		foreach ( array( 'wp-admin', 'wp-includes' ) as $dir ) {
			if ( ! is_dir( $base . $dir ) ) {
				continue;
			}
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base . $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( ++$scanned > self::SCAN_CAP ) {
					break 2;
				}
				if ( ! $f->isFile() || $f->isLink() ) {
					continue;
				}
				$rel = ltrim( substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $base ) ), '/' );
				if ( ! isset( $known[ $rel ] ) ) {
					$unexpected[] = $rel;
				}
			}
		}
		$root = @scandir( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		foreach ( is_array( $root ) ? $root : array() as $name ) {
			if ( str_ends_with( $name, '.php' ) && ! isset( $known[ $name ] ) && 'wp-config.php' !== $name && is_file( $base . $name ) ) {
				$unexpected[] = $name;
			}
		}

		return array(
			'wp_version'       => (string) $wp_version,
			'locale'           => $locale,
			'checked'          => $checked,
			'clean'            => array() === $modified && array() === $missing && array() === $unexpected,
			'modified'         => array_slice( $modified, 0, self::LIST_CAP ),
			'missing'          => array_slice( $missing, 0, self::LIST_CAP ),
			'unexpected'       => array_slice( $unexpected, 0, self::LIST_CAP ),
			'modified_count'   => count( $modified ),
			'missing_count'    => count( $missing ),
			'unexpected_count' => count( $unexpected ),
			'scan_truncated'   => $scanned > self::SCAN_CAP,
		);
	}

	/**
	 * Switch protections on or off (shared by the harden route and the wp-admin security page). Keys:
	 * xmlrpc, file_editor, author_enum, headers; each a real bool (true = protect, false = back to
	 * default; omitted = unchanged). At least one key is required. Nothing is stored on an error.
	 *
	 * @param array<string,mixed> $body
	 * @return array{hardening:array<string,bool>,changed:list<string>,applies_from:string,file_edit_constant:bool}|WP_Error
	 */
	public static function apply_hardening( array $body ): array|WP_Error {
		$cur     = self::hardening();
		$changed = array();
		foreach ( self::HARDEN_KEYS as $k ) {
			if ( array_key_exists( $k, $body ) ) {
				if ( ! is_bool( $body[ $k ] ) ) {
					return self::fail( 'mcp_bridge_invalid_payload', $k . ' must be true or false.', 400 );
				}
				if ( $cur[ $k ] !== $body[ $k ] ) {
					$changed[]  = $k;
					$cur[ $k ] = $body[ $k ];
				}
			}
		}
		if ( array() === array_intersect( self::HARDEN_KEYS, array_keys( $body ) ) ) {
			return self::fail( 'mcp_bridge_invalid_payload', 'Provide at least one of: ' . implode( ', ', self::HARDEN_KEYS ) . '.', 400 );
		}
		update_option( self::HARDEN_OPTION, $cur, false );
		return array(
			'hardening'          => $cur,
			'changed'            => $changed,
			'applies_from'       => 'the next request',
			'file_edit_constant' => defined( 'DISALLOW_FILE_EDIT' ) && constant( 'DISALLOW_FILE_EDIT' ),
		);
	}

	/** Body: xmlrpc, file_editor, author_enum, headers (bool each; true = protect, false = back to default; omitted = unchanged), confirm (required). */
	public function harden( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();
		if ( empty( $body['confirm'] ) ) {
			return $this->error( 'mcp_bridge_confirm_required', 'security_harden needs confirm=true.', 403 );
		}
		$r = self::apply_hardening( $body );
		return $r instanceof WP_Error ? $r : $this->success( $r );
	}

	/**
	 * Failed-login lockout settings (shared by the login-limit route and the wp-admin security page).
	 * Keys: enabled (bool), max_attempts (int 3-20), lockout_minutes (int 1-1440); omitted keys keep
	 * their value, at least one is required. Nothing is stored on an error.
	 *
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>|WP_Error
	 */
	public static function apply_login_limit( array $body ): array|WP_Error {
		$cur = self::login_limit();
		if ( array_key_exists( 'enabled', $body ) ) {
			if ( ! is_bool( $body['enabled'] ) ) {
				return self::fail( 'mcp_bridge_invalid_payload', 'enabled must be true or false.', 400 );
			}
			$cur['enabled'] = $body['enabled'];
		}
		foreach ( array( 'max_attempts' => array( 3, 20 ), 'lockout_minutes' => array( 1, 1440 ) ) as $k => $range ) {
			if ( array_key_exists( $k, $body ) ) {
				if ( ! is_int( $body[ $k ] ) || $body[ $k ] < $range[0] || $body[ $k ] > $range[1] ) {
					return self::fail( 'mcp_bridge_invalid_payload', $k . ' must be an integer ' . $range[0] . '-' . $range[1] . '.', 400 );
				}
				$cur[ $k ] = $body[ $k ];
			}
		}
		if ( ! array_key_exists( 'enabled', $body ) && ! array_key_exists( 'max_attempts', $body ) && ! array_key_exists( 'lockout_minutes', $body ) ) {
			return self::fail( 'mcp_bridge_invalid_payload', 'Provide enabled, max_attempts or lockout_minutes.', 400 );
		}
		if ( true === ( $body['enabled'] ?? null ) && self::behind_proxy() ) {
			return self::fail( 'ovp_login_limit_proxy', 'This site is behind a proxy: all visitors arrive with its address, so the lockout would let a bot lock out everyone. Limit logins at the proxy.', 409 );
		}
		update_option( self::LIMIT_OPTION, $cur, false );
		return $cur + array( 'applies_from' => 'the next request' );
	}

	/** Body: enabled (bool), max_attempts (3-20), lockout_minutes (1-1440). Omitted keys keep their value. */
	public function login_limit_set( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$r = self::apply_login_limit( (array) $request->get_json_params() );
		return $r instanceof WP_Error ? $r : $this->success( $r );
	}
}
