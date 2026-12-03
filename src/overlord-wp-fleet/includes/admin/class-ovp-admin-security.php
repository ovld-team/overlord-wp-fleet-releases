<?php
/**
 * Overlord Fleet > Security: the audit (local checks, run on every page load, no network), the core
 * file integrity check (contacts api.wordpress.org, so only from its button), the hardening toggles and
 * the failed-login lockout. Uses the same static methods as the signed REST routes
 * (Ovp_Module_Security::audit_report, integrity_report, apply_hardening, apply_login_limit).
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Admin_Security {

	/** @return array<string,array{0:string,1:string}> hardening key => [label, description] */
	public static function harden_labels(): array {
		return array(
			'xmlrpc'      => array( __( 'Turn off XML-RPC', 'overlord-wp-fleet' ), __( 'xmlrpc.php refuses logins, pingbacks and multicalls. Turn it back on only if an app or service needs XML-RPC.', 'overlord-wp-fleet' ) ),
			'file_editor' => array( __( 'Turn off the file editor', 'overlord-wp-fleet' ), __( 'Removes the theme and plugin code editor from wp-admin for every user.', 'overlord-wp-fleet' ) ),
			'author_enum' => array( __( 'Hide user names', 'overlord-wp-fleet' ), __( 'For visitors who are not logged in: ?author=N redirects home, the REST user endpoints (/wp/v2/users) and the users sitemap are hidden.', 'overlord-wp-fleet' ) ),
			'headers'     => array( __( 'Send security headers', 'overlord-wp-fleet' ), __( 'X-Content-Type-Options nosniff, X-Frame-Options SAMEORIGIN, Referrer-Policy strict-origin-when-cross-origin, Permissions-Policy without camera, microphone and location.', 'overlord-wp-fleet' ) ),
		);
	}

	/** A form number: the integer when the field is all digits, otherwise -1 (the shared validator refuses it). */
	private static function post_int( string $key ): int {
		$v = Ovp_Admin::post_str( $key );
		return '' !== $v && ctype_digit( $v ) && strlen( $v ) < 10 ? (int) $v : -1;
	}

	/**
	 * @return array{notice:string,type:string,integrity:?array<string,mixed>}
	 */
	private static function handle_post(): array {
		$out    = array( 'notice' => '', 'type' => 'success', 'integrity' => null );
		$action = Ovp_Admin::post_str( 'ovp_action' );
		switch ( $action ) {
			case 'sec_integrity':
				check_admin_referer( 'ovp_sec_integrity' );
				$r = Ovp_Module_Security::integrity_report();
				if ( $r instanceof WP_Error ) {
					return array( 'notice' => Ovp_Admin::error_text( $r ), 'type' => 'error', 'integrity' => null );
				}
				$out['integrity'] = $r;
				$out['notice']    = ! empty( $r['clean'] ) ? __( 'Core files match the official checksums.', 'overlord-wp-fleet' ) : __( 'Some core files differ from the official checksums. See the list below.', 'overlord-wp-fleet' );
				$out['type']      = ! empty( $r['clean'] ) ? 'success' : 'warning';
				return $out;

			case 'sec_harden':
				check_admin_referer( 'ovp_sec_harden' );
				if ( ! Ovp_Admin::can_change() ) {
					return array( 'notice' => __( 'Not allowed.', 'overlord-wp-fleet' ), 'type' => 'error', 'integrity' => null );
				}
				$input = array();
				foreach ( Ovp_Module_Security::HARDEN_KEYS as $k ) {
					$input[ $k ] = Ovp_Admin::post_bool( $k ); // Unticked = explicit false (back to the WordPress default).
				}
				$r = Ovp_Module_Security::apply_hardening( $input );
				if ( $r instanceof WP_Error ) {
					return array( 'notice' => Ovp_Admin::error_text( $r ), 'type' => 'error', 'integrity' => null );
				}
				$out['notice'] = array() === $r['changed'] ? __( 'Nothing changed.', 'overlord-wp-fleet' ) : __( 'Hardening saved. It applies from the next page load.', 'overlord-wp-fleet' );
				return $out;

			case 'sec_login_limit':
				check_admin_referer( 'ovp_sec_login_limit' );
				if ( ! Ovp_Admin::can_change() ) {
					return array( 'notice' => __( 'Not allowed.', 'overlord-wp-fleet' ), 'type' => 'error', 'integrity' => null );
				}
				$r = Ovp_Module_Security::apply_login_limit(
					array(
						'enabled'         => Ovp_Admin::post_bool( 'enabled' ),
						'max_attempts'    => self::post_int( 'max_attempts' ),
						'lockout_minutes' => self::post_int( 'lockout_minutes' ),
					)
				);
				if ( $r instanceof WP_Error ) {
					return array( 'notice' => Ovp_Admin::error_text( $r ), 'type' => 'error', 'integrity' => null );
				}
				$out['notice'] = ! empty( $r['enabled'] ) ? __( 'Login lockout is on.', 'overlord-wp-fleet' ) : __( 'Login lockout is off.', 'overlord-wp-fleet' );
				return $out;
		}
		return $out;
	}

	public static function render(): void {
		Ovp_Admin::require_cap();
		$res = Ovp_Admin::is_post() ? self::handle_post() : array( 'notice' => '', 'type' => 'success', 'integrity' => null );
		Ovp_Admin::open( Ovp_Admin::SECURITY, __( 'Security', 'overlord-wp-fleet' ) );
		Ovp_Admin::notice( $res['notice'], $res['type'] );
		$a = Ovp_Module_Security::audit_report();
		self::render_audit( $a );
		self::render_integrity( $res['integrity'] );
		self::render_hardening( $a['hardening'] );
		self::render_login_limit( $a['login_limit'] );
		Ovp_Admin::close();
	}

	/** @param array<string,mixed> $a */
	private static function render_audit( array $a ): void {
		$s = $a['summary'];
		echo '<div class="ovp-card ovp-wide"><h2>' . esc_html__( 'Security audit', 'overlord-wp-fleet' ) . '</h2>';
		echo '<p>' . Ovp_Admin::badge( 'ok', sprintf( /* translators: %d: count */ __( '%d ok', 'overlord-wp-fleet' ), (int) $s['ok'] ) ) . ' ' // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
			. Ovp_Admin::badge( 'warn', sprintf( /* translators: %d: count */ __( '%d warnings', 'overlord-wp-fleet' ), (int) $s['warn'] ) ) . ' '
			. Ovp_Admin::badge( 'fail', sprintf( /* translators: %d: count */ __( '%d failed', 'overlord-wp-fleet' ), (int) $s['fail'] ) ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Status', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Check', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Finding', 'overlord-wp-fleet' ) . '</th></tr></thead><tbody>';
		foreach ( (array) $a['checks'] as $c ) {
			echo '<tr><td>' . Ovp_Admin::badge( (string) $c['status'], (string) $c['status'] ) . '</td><td class="ovp-mono">' . esc_html( (string) $c['id'] ) . '</td><td>' . esc_html( (string) $c['message'] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
		}
		echo '</tbody></table>';
		$pl = (array) $a['outdated_plugins'];
		if ( array() !== $pl ) {
			echo '<h3>' . esc_html__( 'Plugins with an update', 'overlord-wp-fleet' ) . '</h3><ul class="ovp-list">';
			foreach ( $pl as $p ) {
				echo '<li><span class="ovp-mono">' . esc_html( (string) $p['plugin'] ) . '</span> ' . esc_html( '' !== (string) $p['new_version'] ? sprintf( /* translators: %s: version */ __( '(new version %s)', 'overlord-wp-fleet' ), (string) $p['new_version'] ) : '' ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<p class="ovp-actions"><a class="button" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::SECURITY ) ) . '">' . esc_html__( 'Run the audit again', 'overlord-wp-fleet' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'The audit only reads this site; it reports yes/no answers, counts and versions, never salts or user names.', 'overlord-wp-fleet' ) . '</p></div>';
	}

	/** @param array<string,mixed>|null $r */
	private static function render_integrity( ?array $r ): void {
		echo '<div class="ovp-card ovp-wide"><h2>' . esc_html__( 'Core file integrity', 'overlord-wp-fleet' ) . '</h2>';
		echo '<p>' . esc_html__( 'Compares the WordPress core files (wp-admin, wp-includes and the root .php files) with the official checksums. This sends your WordPress version and locale to api.wordpress.org, only when you press the button.', 'overlord-wp-fleet' ) . '</p>';
		if ( null !== $r ) {
			echo '<table class="ovp-kv">';
			Ovp_Admin::row( __( 'WordPress', 'overlord-wp-fleet' ), (string) $r['wp_version'] . ' (' . (string) $r['locale'] . ')' );
			Ovp_Admin::row( __( 'Files checked', 'overlord-wp-fleet' ), (string) (int) $r['checked'] );
			Ovp_Admin::row( __( 'Modified', 'overlord-wp-fleet' ), (string) (int) $r['modified_count'] );
			Ovp_Admin::row( __( 'Missing', 'overlord-wp-fleet' ), (string) (int) $r['missing_count'] );
			Ovp_Admin::row( __( 'Unexpected', 'overlord-wp-fleet' ), (string) (int) $r['unexpected_count'] . ( ! empty( $r['scan_truncated'] ) ? ' ' . __( '(scan stopped early)', 'overlord-wp-fleet' ) : '' ) );
			echo '</table>';
			foreach ( array( 'modified' => __( 'Modified files', 'overlord-wp-fleet' ), 'missing' => __( 'Missing files', 'overlord-wp-fleet' ), 'unexpected' => __( 'Unexpected files', 'overlord-wp-fleet' ) ) as $k => $label ) {
				$list = (array) ( $r[ $k ] ?? array() );
				if ( array() !== $list ) {
					echo '<h3>' . esc_html( $label ) . '</h3><ul class="ovp-list ovp-mono">';
					foreach ( $list as $f ) {
						echo '<li>' . esc_html( (string) $f ) . '</li>';
					}
					echo '</ul>';
				}
			}
		}
		echo '<form method="post">';
		wp_nonce_field( 'ovp_sec_integrity' );
		echo '<input type="hidden" name="ovp_action" value="sec_integrity">';
		submit_button( __( 'Check core files now', 'overlord-wp-fleet' ), 'secondary' );
		echo '</form></div>';
	}

	/** @param array<string,bool> $h */
	private static function render_hardening( array $h ): void {
		echo '<div class="ovp-card"><h2>' . esc_html__( 'Hardening', 'overlord-wp-fleet' ) . '</h2>';
		echo '<form method="post">';
		wp_nonce_field( 'ovp_sec_harden' );
		echo '<input type="hidden" name="ovp_action" value="sec_harden">';
		echo '<fieldset>';
		foreach ( self::harden_labels() as $k => $l ) {
			echo '<p><label><input type="checkbox" name="' . esc_attr( $k ) . '" value="1"' . checked( ! empty( $h[ $k ] ), true, false ) . '> <strong>' . esc_html( $l[0] ) . '</strong></label><br><span class="description">' . esc_html( $l[1] ) . '</span></p>';
		}
		echo '</fieldset>';
		if ( defined( 'DISALLOW_FILE_EDIT' ) && constant( 'DISALLOW_FILE_EDIT' ) ) {
			echo '<p class="description">' . esc_html__( 'wp-config.php already sets DISALLOW_FILE_EDIT, so the file editor stays off whatever you choose here.', 'overlord-wp-fleet' ) . '</p>';
		}
		submit_button( __( 'Save hardening', 'overlord-wp-fleet' ), 'secondary' );
		echo '</form></div>';
	}

	/** @param array{enabled:bool,max_attempts:int,lockout_minutes:int} $ll */
	private static function render_login_limit( array $ll ): void {
		echo '<div class="ovp-card"><h2>' . esc_html__( 'Failed-login lockout', 'overlord-wp-fleet' ) . '</h2>';
		echo '<p>' . esc_html__( 'After too many failed logins from one IP address, that address cannot log in for a while, even with the right password. The address is the connecting IP (REMOTE_ADDR); forwarded headers are not trusted.', 'overlord-wp-fleet' ) . '</p>';
		echo '<form method="post">';
		wp_nonce_field( 'ovp_sec_login_limit' );
		echo '<input type="hidden" name="ovp_action" value="sec_login_limit">';
		echo '<p><label><input type="checkbox" name="enabled" value="1"' . checked( $ll['enabled'], true, false ) . '> ' . esc_html__( 'Lock out repeated failed logins', 'overlord-wp-fleet' ) . '</label></p>';
		echo '<p><label>' . esc_html__( 'Failed attempts before the lockout', 'overlord-wp-fleet' ) . ' <input type="number" class="small-text" name="max_attempts" min="3" max="20" value="' . esc_attr( (string) $ll['max_attempts'] ) . '"></label> <span class="description">3-20</span></p>';
		echo '<p><label>' . esc_html__( 'Lockout length in minutes', 'overlord-wp-fleet' ) . ' <input type="number" class="small-text" name="lockout_minutes" min="1" max="1440" value="' . esc_attr( (string) $ll['lockout_minutes'] ) . '"></label> <span class="description">1-1440</span></p>';
		submit_button( __( 'Save lockout settings', 'overlord-wp-fleet' ), 'secondary' );
		echo '</form></div>';
	}
}
