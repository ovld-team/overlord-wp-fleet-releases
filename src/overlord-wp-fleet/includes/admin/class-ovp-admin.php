<?php
/**
 * wp-admin menu "Overlord Fleet": a top-level menu with Dashboard, SMTP, Email templates, Security,
 * Gutenberg, AI agent and Settings, plus the shared helpers every page uses (header with page tabs,
 * notices, key/value rows, the state-change guard).
 *
 * Registered from Ovp_Settings_Page::register_menu() (hooked to admin_menu by Ovp_Bridge). The old
 * Settings > Overlord WP Fleet URL (options-general.php?page=overlord-wp-fleet) stays registered as a
 * hidden page so WordPress lets the request through; a GET is redirected to the new Settings page and
 * a POST (a stale form) is still handled and rendered there.
 *
 * Every page needs manage_options; every form has its own nonce; state changes are refused once a
 * signed remote request has been seen in this process (Ovp_Proto::remote_seen()).
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Admin {

	public const CAP = 'manage_options';

	/** Page slugs (admin.php?page=<slug>). The dashboard slug is also the top-level menu slug. */
	public const DASHBOARD = 'ovp-fleet';
	public const SMTP      = 'ovp-fleet-smtp';
	public const TEMPLATES = 'ovp-fleet-templates';
	public const SECURITY  = 'ovp-fleet-security';
	public const BLOCKS    = 'ovp-fleet-gutenberg';
	public const AGENT     = 'ovp-fleet-agent';
	public const SETTINGS  = 'ovp-fleet-settings';

	/** The 2.1.0 and older settings page slug under Settings (options-general.php). */
	public const LEGACY_SLUG   = 'overlord-wp-fleet';
	public const LEGACY_PARENT = 'options-general.php';

	public const ASSET_HANDLE = 'ovp-fleet-admin';

	/**
	 * Hook suffixes returned by add_menu_page / add_submenu_page: the only screens that load the assets.
	 *
	 * @var list<string>
	 */
	public static array $hooks = array();

	/** @return array<string,string> slug => menu title (translated) */
	public static function pages(): array {
		return array(
			self::DASHBOARD => __( 'Dashboard', 'overlord-wp-fleet' ),
			self::SMTP      => __( 'SMTP', 'overlord-wp-fleet' ),
			self::TEMPLATES => __( 'Email templates', 'overlord-wp-fleet' ),
			self::SECURITY  => __( 'Security', 'overlord-wp-fleet' ),
			self::BLOCKS    => __( 'Gutenberg', 'overlord-wp-fleet' ),
			self::AGENT     => __( 'AI agent', 'overlord-wp-fleet' ),
			self::SETTINGS  => __( 'Settings', 'overlord-wp-fleet' ),
		);
	}

	/** @return array<string,callable> slug => render callback */
	private static function callbacks(): array {
		return array(
			self::DASHBOARD => array( 'Ovp_Admin_Dashboard', 'render' ),
			self::SMTP      => array( 'Ovp_Admin_Mail', 'render_smtp' ),
			self::TEMPLATES => array( 'Ovp_Admin_Mail', 'render_templates' ),
			self::SECURITY  => array( 'Ovp_Admin_Security', 'render' ),
			self::BLOCKS    => array( 'Ovp_Admin_Blocks', 'render' ),
			self::AGENT     => array( 'Ovp_Admin_Agent', 'render' ),
			self::SETTINGS  => array( 'Ovp_Settings_Page', 'render' ),
		);
	}

	/** admin_menu: the top-level menu, its subpages, the hidden legacy page and the page-only hooks. */
	public static function register_menu(): void {
		self::$hooks = array();
		$cbs         = self::callbacks();
		$top         = add_menu_page(
			__( 'Overlord Fleet', 'overlord-wp-fleet' ),
			__( 'Overlord Fleet', 'overlord-wp-fleet' ),
			self::CAP,
			self::DASHBOARD,
			$cbs[ self::DASHBOARD ],
			'dashicons-networking',
			81
		);
		self::remember( $top );
		foreach ( self::pages() as $slug => $title ) {
			/* translators: %s: page name, e.g. SMTP */
			$page_title = sprintf( __( 'Overlord Fleet: %s', 'overlord-wp-fleet' ), $title );
			self::remember( add_submenu_page( self::DASHBOARD, $page_title, $title, self::CAP, $slug, $cbs[ $slug ] ) );
		}

		// Old URL: keep it registered (so the access check passes) but out of the Settings menu.
		self::remember(
			add_options_page(
				__( 'Overlord WP Fleet', 'overlord-wp-fleet' ),
				__( 'Overlord WP Fleet', 'overlord-wp-fleet' ),
				self::CAP,
				self::LEGACY_SLUG,
				array( 'Ovp_Settings_Page', 'render' )
			)
		);
		if ( function_exists( 'remove_submenu_page' ) ) {
			remove_submenu_page( self::LEGACY_PARENT, self::LEGACY_SLUG );
		}

		// admin_menu runs before admin_init, admin_enqueue_scripts and the Plugins list table.
		add_action( 'admin_init', array( __CLASS__, 'redirect_legacy' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'plugin_action_links', array( __CLASS__, 'action_links' ), 10, 2 );
	}

	private static function remember( mixed $hook ): void {
		if ( is_string( $hook ) && '' !== $hook ) {
			self::$hooks[] = $hook;
		}
	}

	public static function url( string $slug, array $args = array() ): string {
		$q = 'admin.php?page=' . rawurlencode( $slug );
		foreach ( $args as $k => $v ) {
			$q .= '&' . rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		return admin_url( $q );
	}

	/**
	 * admin_init: a GET of options-general.php?page=overlord-wp-fleet goes to the new Settings page.
	 * A POST is left alone so a form submitted from an old tab is still handled there.
	 */
	public static function redirect_legacy(): void {
		global $pagenow;
		if ( self::LEGACY_PARENT !== ( $pagenow ?? '' ) || self::LEGACY_SLUG !== ( $_GET['page'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- read-only routing.
			return;
		}
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) || ! current_user_can( self::CAP ) ) {
			return;
		}
		wp_safe_redirect( self::url( self::SETTINGS ) );
		exit;
	}

	/** admin_enqueue_scripts: the stylesheet and the copy-button script, on this plugin's screens only. */
	public static function enqueue( mixed $hook_suffix = '' ): void {
		if ( ! is_string( $hook_suffix ) || ! in_array( $hook_suffix, self::$hooks, true ) ) {
			return;
		}
		wp_enqueue_style( self::ASSET_HANDLE, OVP_FLEET_URL . 'assets/admin.css', array(), OVP_FLEET_VERSION );
		wp_enqueue_script( self::ASSET_HANDLE, OVP_FLEET_URL . 'assets/admin.js', array(), OVP_FLEET_VERSION, true );
	}

	/**
	 * plugin_action_links: "Dashboard" and "Settings" on this plugin's row of the Plugins screen.
	 *
	 * @param mixed $links
	 * @param mixed $file
	 * @return mixed
	 */
	public static function action_links( $links, $file = '' ) {
		if ( ! is_array( $links ) || ! is_string( $file ) || ! function_exists( 'plugin_basename' ) || plugin_basename( OVP_FLEET_FILE ) !== $file || ! current_user_can( self::CAP ) ) {
			return $links;
		}
		array_unshift(
			$links,
			'<a href="' . esc_url( self::url( self::DASHBOARD ) ) . '">' . esc_html__( 'Dashboard', 'overlord-wp-fleet' ) . '</a>',
			'<a href="' . esc_url( self::url( self::SETTINGS ) ) . '">' . esc_html__( 'Settings', 'overlord-wp-fleet' ) . '</a>'
		);
		return $links;
	}

	/* ---------- helpers shared by the pages ---------- */

	/** wp_die unless the current user may manage options. */
	public static function require_cap(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'overlord-wp-fleet' ) );
		}
	}

	/** True when this request may change state: an administrator, and no signed remote request seen in this process. */
	public static function can_change(): bool {
		return current_user_can( self::CAP ) && ! Ovp_Proto::remote_seen();
	}

	public static function is_post(): bool {
		return 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
	}

	/** Trimmed, unslashed scalar from $_POST; '' when missing or not a string. Callers verify the nonce first. */
	public static function post_str( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( (string) wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- callers verify.
	}

	/** Raw (untrimmed) $_POST string, for bodies and passwords. Callers verify the nonce first. */
	public static function post_raw( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- callers verify.
	}

	public static function post_bool( string $key ): bool {
		return '' !== self::post_str( $key ) && '0' !== self::post_str( $key );
	}

	/** Opening markup of a page: wrap, title and the page tabs that link every Overlord Fleet page. */
	public static function open( string $current, string $title ): void {
		// Copy-button labels for assets/admin.js (kept here so they are translatable).
		echo '<div class="wrap ovp-admin" data-ovp-copied="' . esc_attr( __( 'Copied', 'overlord-wp-fleet' ) ) . '" data-ovp-copy-failed="' . esc_attr( __( 'Select and copy manually', 'overlord-wp-fleet' ) ) . '"><h1>' . esc_html( $title ) . '</h1>';
		echo '<nav class="nav-tab-wrapper ovp-tabs" aria-label="' . esc_attr( __( 'Overlord Fleet pages', 'overlord-wp-fleet' ) ) . '">';
		foreach ( self::pages() as $slug => $label ) {
			$on = $slug === $current;
			echo '<a class="nav-tab' . ( $on ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $slug ) ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	public static function close(): void {
		echo '</div>';
	}

	/** One admin notice. $type: success|error|warning|info. */
	public static function notice( string $text, string $type = 'success' ): void {
		if ( '' === $text ) {
			return;
		}
		$cls = 'error' === $type ? 'notice-error' : ( 'warning' === $type ? 'notice-warning' : ( 'info' === $type ? 'notice-info' : 'notice-success' ) );
		echo '<div class="notice ' . esc_attr( $cls ) . '"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** One key/value row of a .ovp-kv table. */
	public static function row( string $k, string $v, bool $mono = false ): void {
		echo '<tr><th scope="row">' . esc_html( $k ) . '</th><td' . ( $mono ? ' class="ovp-mono"' : '' ) . '>' . esc_html( $v ) . '</td></tr>';
	}

	/** A status pill: ok|warn|fail|off. */
	public static function badge( string $status, string $label ): string {
		$s = in_array( $status, array( 'ok', 'warn', 'fail', 'off' ), true ) ? $status : 'off';
		return '<span class="ovp-badge ovp-badge-' . esc_attr( $s ) . '">' . esc_html( $label ) . '</span>';
	}

	public static function time_utc( int $ts ): string {
		return $ts > 0 ? gmdate( 'Y-m-d H:i:s', $ts ) . ' UTC' : __( 'never', 'overlord-wp-fleet' );
	}

	/** A message from a shared module method's WP_Error (its text is already free of secrets). */
	public static function error_text( WP_Error $e ): string {
		$m = $e->get_error_message();
		return '' !== $m ? $m : __( 'The request failed.', 'overlord-wp-fleet' );
	}

	/**
	 * The Fleet panel links, from the saved master URL: the Ops app and this site's page in it
	 * (hash route #/sites/<id>, ui/src/lib/router.ts). Empty strings when not known.
	 *
	 * @return array{ops:string,site:string}
	 */
	public static function fleet_links(): array {
		$base = rtrim( Ovp_Enroll::config()['master_url'], '/' );
		if ( '' === $base || 1 !== preg_match( '#^https?://#i', $base ) ) {
			return array( 'ops' => '', 'site' => '' );
		}
		$ops  = $base . '/ops/';
		$site = Ovp_Keys::is_bound() && '' !== Ovp_Keys::site_id() ? $ops . '#/sites/' . rawurlencode( Ovp_Keys::site_id() ) : '';
		return array( 'ops' => $ops, 'site' => $site );
	}

	/** An external link that opens in a new tab. */
	public static function ext_link( string $url, string $label, string $class = '' ): string {
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer"' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>' . esc_html( $label ) . ' <span class="screen-reader-text">' . esc_html__( '(opens in a new tab)', 'overlord-wp-fleet' ) . '</span><span aria-hidden="true" class="dashicons dashicons-external"></span></a>';
	}
}
