<?php
/**
 * Overlord Fleet > Dashboard: connection status, version and updates, a live security summary (the
 * audit checks, no network), SMTP status, links to every page and to this site in the Fleet panel.
 * Read-only: nothing here changes state and nothing contacts the network on page load.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Admin_Dashboard {

	public static function render(): void {
		Ovp_Admin::require_cap();
		Ovp_Admin::open( Ovp_Admin::DASHBOARD, __( 'Overlord Fleet', 'overlord-wp-fleet' ) );
		if ( ! Ovp_Proto::sodium_available() ) {
			Ovp_Admin::notice( __( 'The PHP sodium extension is missing. Signed connections cannot work until it is enabled.', 'overlord-wp-fleet' ), 'error' );
		}
		echo '<div class="ovp-grid">';
		self::card_status();
		self::card_version();
		self::card_security();
		self::card_smtp();
		self::card_links();
		echo '</div>';
		Ovp_Admin::close();
	}

	private static function card_status(): void {
		$bound = Ovp_Keys::is_bound();
		$links = Ovp_Admin::fleet_links();
		echo '<div class="ovp-card"><h2>' . esc_html__( 'Connection', 'overlord-wp-fleet' ) . '</h2>';
		echo '<p>' . ( $bound ? Ovp_Admin::badge( 'ok', __( 'Paired', 'overlord-wp-fleet' ) ) : Ovp_Admin::badge( 'off', __( 'Not paired', 'overlord-wp-fleet' ) ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
		echo '<table class="ovp-kv">';
		if ( $bound ) {
			$cap   = Ovp_Tiers::cap_state();
			$state = Ovp_Fleet::state();
			$at    = (int) ( $state['at'] ?? 0 );
			Ovp_Admin::row( __( 'Site ID', 'overlord-wp-fleet' ), Ovp_Keys::site_id(), true );
			Ovp_Admin::row( __( 'Mode', 'overlord-wp-fleet' ), Ovp_Keys::mode() );
			Ovp_Admin::row( __( 'Tier cap', 'overlord-wp-fleet' ), Ovp_Tiers::name( (int) $cap['cap'] ) . ( Ovp_Tiers::cap_unset() ? ' ' . __( '(not stored, falls back to T1)', 'overlord-wp-fleet' ) : '' ) );
			Ovp_Admin::row( __( 'Effective cap now', 'overlord-wp-fleet' ), Ovp_Tiers::name( Ovp_Tiers::cap_now() ) );
			Ovp_Admin::row(
				__( 'Last heartbeat', 'overlord-wp-fleet' ),
				0 === $at ? __( 'never', 'overlord-wp-fleet' ) : Ovp_Admin::time_utc( $at ) . ', ' . ( ! empty( $state['ok'] ) ? __( 'ok', 'overlord-wp-fleet' ) : sprintf( /* translators: %s: reason code */ __( 'failed (%s)', 'overlord-wp-fleet' ), (string) ( $state['code'] ?? '?' ) ) )
			);
		} else {
			Ovp_Admin::row( __( 'State', 'overlord-wp-fleet' ), __( 'Inert: no signed request is accepted and nothing is sent.', 'overlord-wp-fleet' ) );
		}
		echo '</table>';
		if ( Ovp_Tiers::cap_now() >= 3 ) {
			echo '<div class="ovp-god"><strong>' . esc_html__( 'GOD MODE IS ACTIVE.', 'overlord-wp-fleet' ) . '</strong> ' . esc_html__( 'The master has full control of this site. Lower the cap or close the god window in Settings.', 'overlord-wp-fleet' ) . '</div>';
		}
		echo '<p class="ovp-actions">';
		echo '<a class="button' . ( $bound ? '' : ' button-primary' ) . '" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::SETTINGS ) ) . '">' . ( $bound ? esc_html__( 'Tier cap and connection', 'overlord-wp-fleet' ) : esc_html__( 'Pair this site', 'overlord-wp-fleet' ) ) . '</a> ';
		if ( '' !== $links['site'] ) {
			echo Ovp_Admin::ext_link( $links['site'], __( 'Open this site in the Fleet panel', 'overlord-wp-fleet' ), 'button' ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput -- ext_link() escapes.
		}
		if ( '' !== $links['ops'] ) {
			echo Ovp_Admin::ext_link( $links['ops'], __( 'Fleet panel', 'overlord-wp-fleet' ), 'button' ); // phpcs:ignore WordPress.Security.EscapeOutput -- ext_link() escapes.
		}
		echo '</p></div>';
	}

	private static function card_version(): void {
		echo '<div class="ovp-card"><h2>' . esc_html__( 'Plugin', 'overlord-wp-fleet' ) . '</h2><table class="ovp-kv">';
		Ovp_Admin::row( __( 'Installed version', 'overlord-wp-fleet' ), OVP_FLEET_VERSION );
		if ( class_exists( 'Ovp_Release' ) ) {
			$r   = Ovp_Release::cached(); // No network on page load.
			$idx = is_array( $r['index'] ) ? $r['index'] : null;
			$v   = null !== $idx ? (string) ( $idx['version'] ?? '' ) : '';
			Ovp_Admin::row( __( 'Latest signed release', 'overlord-wp-fleet' ), '' !== $v ? $v . ( $r['verified'] ? '' : ' ' . __( '(not verified)', 'overlord-wp-fleet' ) ) : __( 'unknown', 'overlord-wp-fleet' ) );
			Ovp_Admin::row( __( 'Last checked', 'overlord-wp-fleet' ), Ovp_Admin::time_utc( (int) $r['checked_at'] ) );
			if ( '' !== $v && $r['verified'] && version_compare( $v, OVP_FLEET_VERSION, '>' ) ) {
				echo '</table><p>' . Ovp_Admin::badge( 'warn', __( 'Update available', 'overlord-wp-fleet' ) ) . '</p><table class="ovp-kv">'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
			}
		}
		if ( class_exists( 'Ovp_Updater' ) ) {
			$st = Ovp_Updater::auto_status();
			Ovp_Admin::row( __( 'Automatic updates', 'overlord-wp-fleet' ), 'off' === $st ? __( 'off (turned off by an admin)', 'overlord-wp-fleet' ) : ( 'on' === $st ? __( 'on (turned on by an admin)', 'overlord-wp-fleet' ) : __( 'on (default)', 'overlord-wp-fleet' ) ) );
		}
		echo '</table><p class="ovp-actions"><a class="button" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::SETTINGS ) . '#ovp-updates' ) . '">' . esc_html__( 'Updates', 'overlord-wp-fleet' ) . '</a></p></div>';
	}

	private static function card_security(): void {
		echo '<div class="ovp-card"><h2>' . esc_html__( 'Security', 'overlord-wp-fleet' ) . '</h2>';
		$a = Ovp_Module_Security::audit_report(); // Local checks only, no network.
		$s = $a['summary'];
		echo '<p>' . Ovp_Admin::badge( 'ok', sprintf( /* translators: %d: count */ __( '%d ok', 'overlord-wp-fleet' ), $s['ok'] ) ) . ' ' // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
			. Ovp_Admin::badge( 'warn', sprintf( /* translators: %d: count */ __( '%d warnings', 'overlord-wp-fleet' ), $s['warn'] ) ) . ' '
			. Ovp_Admin::badge( 'fail', sprintf( /* translators: %d: count */ __( '%d failed', 'overlord-wp-fleet' ), $s['fail'] ) ) . '</p>';
		$bad = array_values( array_filter( $a['checks'], static fn( array $c ): bool => 'ok' !== $c['status'] ) );
		if ( array() !== $bad ) {
			echo '<ul class="ovp-list">';
			foreach ( array_slice( $bad, 0, 5 ) as $c ) {
				echo '<li>' . Ovp_Admin::badge( $c['status'], $c['status'] ) . ' ' . esc_html( $c['message'] ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
			}
			echo '</ul>';
		}
		$h  = $a['hardening'];
		$on = count( array_filter( $h ) );
		echo '<table class="ovp-kv">';
		/* translators: 1: protections on, 2: total protections */
		Ovp_Admin::row( __( 'Hardening', 'overlord-wp-fleet' ), sprintf( __( '%1$d of %2$d protections on', 'overlord-wp-fleet' ), $on, count( $h ) ) );
		Ovp_Admin::row( __( 'Login lockout', 'overlord-wp-fleet' ), $a['login_limit']['enabled'] ? __( 'on', 'overlord-wp-fleet' ) : __( 'off', 'overlord-wp-fleet' ) );
		echo '</table><p class="ovp-actions"><a class="button button-primary" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::SECURITY ) ) . '">' . esc_html__( 'Run audit', 'overlord-wp-fleet' ) . '</a></p></div>';
	}

	private static function card_smtp(): void {
		$c    = Ovp_Module_Mail::smtp_config();
		$last = Ovp_Admin_Mail::last_test();
		echo '<div class="ovp-card"><h2>' . esc_html__( 'Email', 'overlord-wp-fleet' ) . '</h2>';
		$configured = $c['enabled'] && '' !== $c['host'];
		echo '<p>' . ( $configured ? Ovp_Admin::badge( 'ok', __( 'SMTP on', 'overlord-wp-fleet' ) ) : Ovp_Admin::badge( 'off', __( 'SMTP off (WordPress default mail)', 'overlord-wp-fleet' ) ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
		echo '<table class="ovp-kv">';
		if ( $configured ) {
			Ovp_Admin::row( __( 'Server', 'overlord-wp-fleet' ), $c['host'] . ':' . $c['port'] . ' (' . $c['encryption'] . ')' );
		}
		Ovp_Admin::row(
			__( 'Last test', 'overlord-wp-fleet' ),
			null === $last ? __( 'never (from this page)', 'overlord-wp-fleet' ) : Ovp_Admin::time_utc( $last['at'] ) . ', ' . ( $last['sent'] ? __( 'sent', 'overlord-wp-fleet' ) : __( 'failed', 'overlord-wp-fleet' ) )
		);
		Ovp_Admin::row( __( 'Email templates', 'overlord-wp-fleet' ), (string) count( Ovp_Module_Mail::templates() ) );
		echo '</table><p class="ovp-actions"><a class="button" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::SMTP ) ) . '">' . esc_html__( 'SMTP settings', 'overlord-wp-fleet' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::TEMPLATES ) ) . '">' . esc_html__( 'Email templates', 'overlord-wp-fleet' ) . '</a></p></div>';
	}

	private static function card_links(): void {
		$desc = array(
			Ovp_Admin::SMTP      => __( 'Send mail through your SMTP server and test it.', 'overlord-wp-fleet' ),
			Ovp_Admin::TEMPLATES => __( 'Create, preview and test email templates.', 'overlord-wp-fleet' ),
			Ovp_Admin::SECURITY  => __( 'Audit, core file check, hardening and login lockout.', 'overlord-wp-fleet' ),
			Ovp_Admin::BLOCKS    => __( 'Registered block patterns and a block markup validator.', 'overlord-wp-fleet' ),
			Ovp_Admin::AGENT     => __( 'Connect Claude Code, Cursor or another MCP client; site agent keys.', 'overlord-wp-fleet' ),
			Ovp_Admin::SETTINGS  => __( 'Connection, pairing, tier cap, unpair, updates and the request log.', 'overlord-wp-fleet' ),
		);
		$pages = Ovp_Admin::pages();
		echo '<div class="ovp-card"><h2>' . esc_html__( 'Tools', 'overlord-wp-fleet' ) . '</h2><ul class="ovp-list">';
		foreach ( $desc as $slug => $text ) {
			echo '<li><a href="' . esc_url( Ovp_Admin::url( $slug ) ) . '"><strong>' . esc_html( $pages[ $slug ] ) . '</strong></a> ' . esc_html( $text ) . '</li>';
		}
		echo '</ul></div>';
	}
}
