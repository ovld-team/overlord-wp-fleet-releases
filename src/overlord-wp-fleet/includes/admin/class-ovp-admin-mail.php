<?php
/**
 * Overlord Fleet > SMTP and Overlord Fleet > Email templates.
 *
 * Both pages call the same static methods the signed REST routes use (Ovp_Module_Mail::apply_smtp_config,
 * send_test, save_template, delete_template, preview_template, send_template_test), so validation,
 * encryption of the SMTP password (libsodium, wp-config salts) and the test-mail throttle are identical.
 *
 * The SMTP password is write-only here: the field is always empty, an empty field keeps the stored
 * password, and only "has a password" is ever shown. Template previews are rendered in a sandboxed
 * iframe (no scripts, no same-origin) from markup already filtered by wp_kses_post.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Admin_Mail {

	/** Last test mail sent from wp-admin: {at, sent, error}. Never the recipient. Removed on uninstall (ovp_*). */
	public const LAST_TEST_OPTION = 'ovp_mail_last_test';

	/** @return array{at:int,sent:bool,error:string}|null */
	public static function last_test(): ?array {
		$v = get_option( self::LAST_TEST_OPTION, null );
		if ( ! is_array( $v ) || ! isset( $v['at'] ) ) {
			return null;
		}
		return array( 'at' => (int) $v['at'], 'sent' => ! empty( $v['sent'] ), 'error' => (string) ( $v['error'] ?? '' ) );
	}

	private static function current_email(): string {
		$u = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		return $u instanceof WP_User ? (string) $u->user_email : '';
	}

	/* ---------- SMTP ---------- */

	/**
	 * @return array{notice:string,type:string,form:?array<string,mixed>}
	 */
	private static function handle_smtp(): array {
		$out    = array( 'notice' => '', 'type' => 'success', 'form' => null );
		$action = Ovp_Admin::post_str( 'ovp_action' );
		if ( 'smtp_save' === $action ) {
			check_admin_referer( 'ovp_smtp_save' );
			if ( ! Ovp_Admin::can_change() ) {
				return array( 'notice' => __( 'Not allowed.', 'overlord-wp-fleet' ), 'type' => 'error', 'form' => null );
			}
			$input = array(
				'enabled'        => Ovp_Admin::post_bool( 'enabled' ),
				'host'           => Ovp_Admin::post_str( 'host' ),
				'port'           => Ovp_Admin::post_str( 'port' ),
				'encryption'     => Ovp_Admin::post_str( 'encryption' ),
				'auth'           => Ovp_Admin::post_bool( 'auth' ),
				'username'       => Ovp_Admin::post_str( 'username' ),
				'password'       => Ovp_Admin::post_raw( 'password' ),
				'clear_password' => Ovp_Admin::post_bool( 'clear_password' ),
				'from_email'     => Ovp_Admin::post_str( 'from_email' ),
				'from_name'      => Ovp_Admin::post_str( 'from_name' ),
			);
			$r = Ovp_Module_Mail::apply_smtp_config( $input );
			if ( $r instanceof WP_Error ) {
				unset( $input['password'] ); // Never echoed back, not even after an error.
				return array( 'notice' => Ovp_Admin::error_text( $r ), 'type' => 'error', 'form' => $input );
			}
			$out['notice'] = __( 'SMTP settings saved.', 'overlord-wp-fleet' );
			return $out;
		}
		if ( 'smtp_test' === $action ) {
			check_admin_referer( 'ovp_smtp_test' );
			if ( ! Ovp_Admin::can_change() ) {
				return array( 'notice' => __( 'Not allowed.', 'overlord-wp-fleet' ), 'type' => 'error', 'form' => null );
			}
			$r = Ovp_Module_Mail::send_test( Ovp_Admin::post_str( 'to' ) );
			if ( $r instanceof WP_Error ) {
				return array( 'notice' => Ovp_Admin::error_text( $r ), 'type' => 'error', 'form' => null );
			}
			update_option( self::LAST_TEST_OPTION, array( 'at' => time(), 'sent' => $r['sent'], 'error' => $r['error'] ), false );
			if ( $r['sent'] ) {
				$out['notice'] = $r['smtp_enabled'] ? __( 'Test email sent through your SMTP server. Check the inbox.', 'overlord-wp-fleet' ) : __( 'Test email sent with the WordPress default mailer (SMTP is off). Check the inbox.', 'overlord-wp-fleet' );
				return $out;
			}
			/* translators: %s: error text (password and addresses removed) */
			return array( 'notice' => sprintf( __( 'The test email failed: %s', 'overlord-wp-fleet' ), $r['error'] ), 'type' => 'error', 'form' => null );
		}
		return $out;
	}

	public static function render_smtp(): void {
		Ovp_Admin::require_cap();
		$res = Ovp_Admin::is_post() ? self::handle_smtp() : array( 'notice' => '', 'type' => 'success', 'form' => null );
		Ovp_Admin::open( Ovp_Admin::SMTP, __( 'SMTP', 'overlord-wp-fleet' ) );
		Ovp_Admin::notice( $res['notice'], $res['type'] );

		$c    = Ovp_Module_Mail::smtp_config();
		$f    = null !== $res['form'] ? array_merge( $c, $res['form'] ) : $c;
		$hasp = Ovp_Module_Mail::has_password();

		echo '<div class="ovp-card"><h2>' . esc_html__( 'SMTP server', 'overlord-wp-fleet' ) . '</h2>';
		echo '<p>' . esc_html__( 'When enabled, every email this site sends goes through this server. The password is encrypted with your wp-config.php salts and is never shown again.', 'overlord-wp-fleet' ) . '</p>';
		echo '<form method="post" autocomplete="off">';
		wp_nonce_field( 'ovp_smtp_save' );
		echo '<input type="hidden" name="ovp_action" value="smtp_save">';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Enable', 'overlord-wp-fleet' ) . '</th><td><label><input type="checkbox" name="enabled" value="1"' . checked( (bool) $f['enabled'], true, false ) . '> ' . esc_html__( 'Send mail through this SMTP server', 'overlord-wp-fleet' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-smtp-host">' . esc_html__( 'Host', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-smtp-host" type="text" class="regular-text" name="host" value="' . esc_attr( (string) $f['host'] ) . '" placeholder="smtp.example.com" spellcheck="false"></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-smtp-port">' . esc_html__( 'Port', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-smtp-port" type="number" class="small-text" name="port" min="1" max="65535" value="' . esc_attr( (string) $f['port'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-smtp-enc">' . esc_html__( 'Encryption', 'overlord-wp-fleet' ) . '</label></th><td><select id="ovp-smtp-enc" name="encryption">';
		foreach ( array( 'tls' => __( 'TLS (STARTTLS, usually port 587)', 'overlord-wp-fleet' ), 'ssl' => __( 'SSL (usually port 465)', 'overlord-wp-fleet' ), 'none' => __( 'None', 'overlord-wp-fleet' ) ) as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( (string) $f['encryption'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Authentication', 'overlord-wp-fleet' ) . '</th><td><label><input type="checkbox" name="auth" value="1"' . checked( (bool) $f['auth'], true, false ) . '> ' . esc_html__( 'The server needs a user name and password', 'overlord-wp-fleet' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-smtp-user">' . esc_html__( 'Username', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-smtp-user" type="text" class="regular-text" name="username" value="' . esc_attr( (string) $f['username'] ) . '" autocomplete="off" spellcheck="false"></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-smtp-pass">' . esc_html__( 'Password', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-smtp-pass" type="password" class="regular-text" name="password" value="" autocomplete="new-password" placeholder="' . esc_attr( $hasp ? __( '(stored, leave empty to keep)', 'overlord-wp-fleet' ) : '' ) . '">';
		if ( $hasp ) {
			echo '<br><label><input type="checkbox" name="clear_password" value="1"> ' . esc_html__( 'Remove the stored password', 'overlord-wp-fleet' ) . '</label>';
		}
		echo '<p class="description">' . esc_html__( 'Write-only: the stored password is never sent back to this page.', 'overlord-wp-fleet' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-smtp-from">' . esc_html__( 'From email', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-smtp-from" type="email" class="regular-text" name="from_email" value="' . esc_attr( (string) $f['from_email'] ) . '" placeholder="noreply@example.com"><p class="description">' . esc_html__( 'Empty keeps the sender WordPress or the sending plugin chooses.', 'overlord-wp-fleet' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-smtp-fromname">' . esc_html__( 'From name', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-smtp-fromname" type="text" class="regular-text" name="from_name" maxlength="100" value="' . esc_attr( (string) $f['from_name'] ) . '"></td></tr>';
		echo '</table>';
		submit_button( __( 'Save SMTP settings', 'overlord-wp-fleet' ) );
		echo '</form></div>';

		$last = self::last_test();
		echo '<div class="ovp-card"><h2>' . esc_html__( 'Send a test email', 'overlord-wp-fleet' ) . '</h2>';
		if ( null !== $last ) {
			echo '<table class="ovp-kv">';
			Ovp_Admin::row( __( 'Last test', 'overlord-wp-fleet' ), Ovp_Admin::time_utc( $last['at'] ) . ', ' . ( $last['sent'] ? __( 'sent', 'overlord-wp-fleet' ) : __( 'failed', 'overlord-wp-fleet' ) ) );
			if ( ! $last['sent'] && '' !== $last['error'] ) {
				Ovp_Admin::row( __( 'Error', 'overlord-wp-fleet' ), $last['error'] );
			}
			echo '</table>';
		}
		echo '<form method="post">';
		wp_nonce_field( 'ovp_smtp_test' );
		echo '<input type="hidden" name="ovp_action" value="smtp_test">';
		echo '<p><label for="ovp-smtp-to">' . esc_html__( 'Send to', 'overlord-wp-fleet' ) . '</label> <input id="ovp-smtp-to" type="email" class="regular-text" name="to" value="' . esc_attr( self::current_email() ) . '" required></p>';
		submit_button( __( 'Send test email', 'overlord-wp-fleet' ), 'secondary' );
		echo '<p class="description">' . esc_html__( 'Uses the saved settings. At most one test email every 10 seconds.', 'overlord-wp-fleet' ) . '</p>';
		echo '</form></div>';
		Ovp_Admin::close();
	}

	/* ---------- templates ---------- */

	/**
	 * Placeholder values from "name=value" lines.
	 *
	 * @return array<string,string>
	 */
	public static function parse_vars( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) ?: array() as $line ) {
			$p = strpos( $line, '=' );
			if ( false === $p ) {
				continue;
			}
			$k = strtolower( trim( substr( $line, 0, $p ) ) );
			if ( 1 === preg_match( '/^[a-z0-9_]{1,40}$/', $k ) ) {
				$out[ $k ] = trim( substr( $line, $p + 1 ) );
			}
		}
		return $out;
	}

	/** @return list<string> the {{placeholders}} used in a subject and body */
	public static function placeholders( string $subject, string $body ): array {
		preg_match_all( '/\{\{\s*([a-z0-9_]{1,40})\s*\}\}/', $subject . "\n" . $body, $m );
		return array_values( array_unique( $m[1] ) );
	}

	/**
	 * @return array{notice:string,type:string,edit:?array<string,string>,preview:?array<string,mixed>,select:string}
	 */
	private static function handle_templates(): array {
		$out    = array( 'notice' => '', 'type' => 'success', 'edit' => null, 'preview' => null, 'select' => '' );
		$action = Ovp_Admin::post_str( 'ovp_action' );
		$fail   = static function ( string $msg ) use ( $out ): array {
			$out['notice'] = $msg;
			$out['type']   = 'error';
			return $out;
		};
		switch ( $action ) {
			case 'tpl_save':
				check_admin_referer( 'ovp_tpl_save' );
				if ( ! Ovp_Admin::can_change() ) {
					return $fail( __( 'Not allowed.', 'overlord-wp-fleet' ) );
				}
				$id   = strtolower( Ovp_Admin::post_str( 'id' ) );
				$data = array( 'subject' => Ovp_Admin::post_str( 'subject' ), 'body' => Ovp_Admin::post_raw( 'body' ) );
				$r    = Ovp_Module_Mail::valid_template_id( $id )
					? Ovp_Module_Mail::save_template( $id, $data )
					: new WP_Error( 'mcp_bridge_invalid_payload', __( 'The ID must be 1 to 64 lower-case letters, digits, _ or -, starting with a letter or digit.', 'overlord-wp-fleet' ) );
				if ( $r instanceof WP_Error ) {
					$out           = $fail( Ovp_Admin::error_text( $r ) );
					$out['edit']   = array( 'id' => $id, 'subject' => $data['subject'], 'body' => $data['body'], 'new' => '' === Ovp_Admin::post_str( 'existing' ) ? '1' : '' );
					return $out;
				}
				/* translators: %s: template id */
				$out['notice'] = sprintf( __( 'Template "%s" saved.', 'overlord-wp-fleet' ), $r['id'] );
				$out['select'] = $r['id'];
				return $out;

			case 'tpl_delete':
				check_admin_referer( 'ovp_tpl_delete' );
				if ( ! Ovp_Admin::can_change() ) {
					return $fail( __( 'Not allowed.', 'overlord-wp-fleet' ) );
				}
				$r = Ovp_Module_Mail::delete_template( Ovp_Admin::post_str( 'id' ) );
				if ( $r instanceof WP_Error ) {
					return $fail( Ovp_Admin::error_text( $r ) );
				}
				/* translators: %s: template id */
				$out['notice'] = sprintf( __( 'Template "%s" deleted.', 'overlord-wp-fleet' ), $r['id'] );
				return $out;

			case 'tpl_preview':
				check_admin_referer( 'ovp_tpl_preview', 'ovp_preview_nonce' );
				$id = Ovp_Admin::post_str( 'id' );
				$r  = Ovp_Module_Mail::preview_template( $id, self::parse_vars( Ovp_Admin::post_raw( 'vars' ) ) );
				if ( $r instanceof WP_Error ) {
					return $fail( Ovp_Admin::error_text( $r ) );
				}
				$out['preview'] = $r;
				$out['select']  = $id;
				return $out;

			case 'tpl_send_test':
				check_admin_referer( 'ovp_tpl_send_test', 'ovp_send_nonce' );
				if ( ! Ovp_Admin::can_change() ) {
					return $fail( __( 'Not allowed.', 'overlord-wp-fleet' ) );
				}
				$id = Ovp_Admin::post_str( 'id' );
				$r  = Ovp_Module_Mail::send_template_test( $id, Ovp_Admin::post_str( 'to' ), self::parse_vars( Ovp_Admin::post_raw( 'vars' ) ) );
				$out['select'] = $id;
				if ( $r instanceof WP_Error ) {
					$out['notice'] = Ovp_Admin::error_text( $r );
					$out['type']   = 'error';
					return $out;
				}
				update_option( self::LAST_TEST_OPTION, array( 'at' => time(), 'sent' => $r['sent'], 'error' => $r['error'] ), false );
				if ( ! $r['sent'] ) {
					/* translators: %s: error text (password and addresses removed) */
					$out['notice'] = sprintf( __( 'The test email failed: %s', 'overlord-wp-fleet' ), $r['error'] );
					$out['type']   = 'error';
					return $out;
				}
				$out['notice'] = array() === $r['unresolved']
					? __( 'Test email sent.', 'overlord-wp-fleet' )
					/* translators: %s: comma-separated placeholder names */
					: sprintf( __( 'Test email sent. These placeholders had no value and were left as they are: %s', 'overlord-wp-fleet' ), implode( ', ', $r['unresolved'] ) );
				$out['type']   = array() === $r['unresolved'] ? 'success' : 'warning';
				return $out;
		}
		return $out;
	}

	public static function render_templates(): void {
		Ovp_Admin::require_cap();
		$res = Ovp_Admin::is_post() ? self::handle_templates() : array( 'notice' => '', 'type' => 'success', 'edit' => null, 'preview' => null, 'select' => '' );
		Ovp_Admin::open( Ovp_Admin::TEMPLATES, __( 'Email templates', 'overlord-wp-fleet' ) );
		Ovp_Admin::notice( $res['notice'], $res['type'] );

		$get_edit = isset( $_GET['edit'] ) && is_string( $_GET['edit'] ) ? (string) wp_unslash( $_GET['edit'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- read-only view selector.
		$is_new   = isset( $_GET['new'] ); // phpcs:ignore WordPress.Security.NonceVerification -- read-only view selector.
		$select   = '' !== $res['select'] ? $res['select'] : ( Ovp_Module_Mail::valid_template_id( $get_edit ) ? $get_edit : '' );

		self::render_template_list( $select );

		$edit = $res['edit'];
		if ( null === $edit && '' !== $select ) {
			$t = Ovp_Module_Mail::get_template( $select );
			if ( null !== $t ) {
				$edit = array( 'id' => $t['id'], 'subject' => $t['subject'], 'body' => $t['body'], 'new' => '' );
			}
		}
		if ( null === $edit && ( $is_new || array() === Ovp_Module_Mail::templates() ) ) {
			$edit = array( 'id' => '', 'subject' => '', 'body' => '', 'new' => '1' );
		}
		if ( null !== $edit ) {
			self::render_template_editor( $edit );
			if ( '' === $edit['new'] && null !== Ovp_Module_Mail::get_template( $edit['id'] ) ) {
				self::render_template_tools( $edit['id'], $res['preview'] );
			}
		}
		Ovp_Admin::close();
	}

	private static function render_template_list( string $select ): void {
		$all = Ovp_Module_Mail::templates();
		echo '<div class="ovp-card ovp-wide"><h2>' . esc_html__( 'Templates', 'overlord-wp-fleet' ) . '</h2>';
		echo '<p>' . esc_html__( 'Templates are stored on this site and used for previews and test mails (here or by the Fleet master). Placeholders look like {{name}}; {{site_name}} and {{site_url}} are always filled in. Values are HTML-escaped.', 'overlord-wp-fleet' ) . '</p>';
		if ( array() === $all ) {
			echo '<p><em>' . esc_html__( 'No templates yet.', 'overlord-wp-fleet' ) . '</em></p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'ID', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Subject', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Size', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Updated', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Actions', 'overlord-wp-fleet' ) . '</th></tr></thead><tbody>';
			foreach ( $all as $id => $t ) {
				$id = (string) $id;
				echo '<tr' . ( $id === $select ? ' class="ovp-selected"' : '' ) . '><td class="ovp-mono">' . esc_html( $id ) . '</td><td>' . esc_html( (string) ( $t['subject'] ?? '' ) ) . '</td><td>' . esc_html( (string) strlen( (string) ( $t['body'] ?? '' ) ) ) . ' B</td><td>' . esc_html( Ovp_Admin::time_utc( (int) ( $t['updated'] ?? 0 ) ) ) . '</td><td>'; // Tolerates a malformed stored row, like the module's template_list.
				echo '<a class="button button-small" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::TEMPLATES, array( 'edit' => $id ) ) ) . '">' . esc_html__( 'Edit, preview, test', 'overlord-wp-fleet' ) . '</a> ';
				echo '<form method="post" class="ovp-inline">';
				wp_nonce_field( 'ovp_tpl_delete' );
				echo '<input type="hidden" name="ovp_action" value="tpl_delete"><input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
				/* translators: %s: template id */
				echo '<button type="submit" class="button button-small button-link-delete" data-ovp-confirm="' . esc_attr( sprintf( __( 'Delete the template "%s"?', 'overlord-wp-fleet' ), $id ) ) . '">' . esc_html__( 'Delete', 'overlord-wp-fleet' ) . '</button></form>';
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p class="ovp-actions"><a class="button" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::TEMPLATES, array( 'new' => '1' ) ) ) . '">' . esc_html__( 'Add a template', 'overlord-wp-fleet' ) . '</a></p></div>';
	}

	/** @param array<string,string> $e id, subject, body, new ('1' for a new template) */
	private static function render_template_editor( array $e ): void {
		$new = '1' === $e['new'];
		echo '<div class="ovp-card ovp-wide"><h2>' . ( $new ? esc_html__( 'New template', 'overlord-wp-fleet' ) : esc_html( sprintf( /* translators: %s: template id */ __( 'Edit template "%s"', 'overlord-wp-fleet' ), $e['id'] ) ) ) . '</h2>';
		echo '<form method="post">';
		wp_nonce_field( 'ovp_tpl_save' );
		echo '<input type="hidden" name="ovp_action" value="tpl_save">';
		if ( ! $new ) {
			echo '<input type="hidden" name="existing" value="1">';
		}
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="ovp-tpl-id">' . esc_html__( 'ID', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-tpl-id" type="text" class="regular-text ovp-mono" name="id" value="' . esc_attr( $e['id'] ) . '" maxlength="64" pattern="[a-z0-9][a-z0-9_\-]{0,63}" spellcheck="false" required' . ( $new ? '' : ' readonly' ) . '><p class="description">' . esc_html__( 'Lower-case letters, digits, _ and -, for example welcome or order-shipped. Saving an existing ID replaces that template.', 'overlord-wp-fleet' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-tpl-subject">' . esc_html__( 'Subject', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-tpl-subject" type="text" class="large-text" name="subject" maxlength="200" value="' . esc_attr( $e['subject'] ) . '" required></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-tpl-body">' . esc_html__( 'Body (HTML)', 'overlord-wp-fleet' ) . '</label></th><td><textarea id="ovp-tpl-body" class="large-text code" name="body" rows="14" spellcheck="false">' . esc_textarea( $e['body'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'HTML allowed in posts is kept (wp_kses_post); scripts and event handlers are removed. Plain text works too. At most 100 KB.', 'overlord-wp-fleet' ) . '</p>';
		$ph = self::placeholders( $e['subject'], $e['body'] );
		if ( array() !== $ph ) {
			echo '<p class="description">' . esc_html__( 'Variables used:', 'overlord-wp-fleet' ) . ' <span class="ovp-mono">' . esc_html( implode( ', ', $ph ) ) . '</span></p>';
		}
		echo '</td></tr></table>';
		submit_button( $new ? __( 'Create template', 'overlord-wp-fleet' ) : __( 'Save template', 'overlord-wp-fleet' ) );
		echo '</form></div>';
	}

	/** @param array<string,mixed>|null $preview */
	private static function render_template_tools( string $id, ?array $preview ): void {
		$t     = Ovp_Module_Mail::get_template( $id );
		$ph    = null !== $t ? array_values( array_diff( self::placeholders( $t['subject'], $t['body'] ), array( 'site_name', 'site_url' ) ) ) : array();
		$posted = Ovp_Admin::is_post() ? Ovp_Admin::post_raw( 'vars' ) : '';
		$vars  = '' !== $posted ? $posted : implode( "\n", array_map( static fn( string $p ): string => $p . '=', $ph ) );

		echo '<div class="ovp-card ovp-wide"><h2>' . esc_html__( 'Preview and send a test', 'overlord-wp-fleet' ) . '</h2>';
		echo '<form method="post">';
		echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
		echo '<p><label for="ovp-tpl-vars">' . esc_html__( 'Variables (one name=value per line)', 'overlord-wp-fleet' ) . '</label><br><textarea id="ovp-tpl-vars" class="large-text code" name="vars" rows="4" spellcheck="false">' . esc_textarea( $vars ) . '</textarea></p>';
		echo '<p class="ovp-actions">';
		wp_nonce_field( 'ovp_tpl_preview', 'ovp_preview_nonce' );
		echo '<button type="submit" class="button" name="ovp_action" value="tpl_preview">' . esc_html__( 'Preview', 'overlord-wp-fleet' ) . '</button></p>';
		echo '<p><label for="ovp-tpl-to">' . esc_html__( 'Send to', 'overlord-wp-fleet' ) . '</label> <input id="ovp-tpl-to" type="email" class="regular-text" name="to" value="' . esc_attr( self::current_email() ) . '"> ';
		wp_nonce_field( 'ovp_tpl_send_test', 'ovp_send_nonce' );
		echo '<button type="submit" class="button" name="ovp_action" value="tpl_send_test">' . esc_html__( 'Send test email', 'overlord-wp-fleet' ) . '</button></p>';
		echo '</form>';
		if ( null !== $preview ) {
			echo '<h3>' . esc_html__( 'Preview', 'overlord-wp-fleet' ) . '</h3><table class="ovp-kv">';
			Ovp_Admin::row( __( 'Subject', 'overlord-wp-fleet' ), (string) ( $preview['subject'] ?? '' ) );
			$un = (array) ( $preview['unresolved'] ?? array() );
			if ( array() !== $un ) {
				Ovp_Admin::row( __( 'Placeholders without a value', 'overlord-wp-fleet' ), implode( ', ', array_map( 'strval', $un ) ), true );
			}
			echo '</table>';
			// Sandboxed: no scripts, no same-origin access, no forms; the markup was already filtered by wp_kses_post.
			echo '<iframe class="ovp-preview" sandbox="" referrerpolicy="no-referrer" title="' . esc_attr( __( 'Email preview', 'overlord-wp-fleet' ) ) . '" srcdoc="' . esc_attr( (string) ( $preview['html'] ?? '' ) ) . '"></iframe>';
		}
		echo '</div>';
	}
}
