<?php
/**
 * Overlord Fleet > AI agent: how to point an MCP client (Claude Code, Cursor, others) at the Fleet
 * master (Ovp_Module_Site_Info::agent_connect_info, read-only, a token placeholder), and the site
 * agent keys: MCP tokens scoped to this site only, minted, listed and revoked through Ovp_Agent_Keys.
 *
 * A new key's token is shown exactly once, in the response to the create form, with the snippets
 * filled in. It is never written to an option, transient, log or cookie by this page; reloading the
 * page does not show it again. A repeated submit of the same create form (browser reload) is refused
 * by a one-time form id, so it cannot mint a second key by accident.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Admin_Agent {

	/** The keys backend. A seam for tests only; the plugin always uses Ovp_Agent_Keys. */
	public static string $keys_class = 'Ovp_Agent_Keys';

	public const DEFAULT_TTL_DAYS = 90;
	public const MAX_TTL_DAYS     = 3650;
	private const FORM_ID_PREFIX  = 'ovp_agent_form_';

	private const SNIPPET_LABELS = array(
		'claude_code' => 'Claude Code',
		'cursor'      => 'Cursor (.cursor/mcp.json)',
		'generic'     => 'Other MCP clients',
	);

	public static function keys_available(): bool {
		return class_exists( self::$keys_class );
	}

	/** User-facing text for an Ovp_Agent_Keys result code. */
	public static function code_message( string $code ): string {
		$map = array(
			'ok'              => __( 'Done.', 'overlord-wp-fleet' ),
			'not_bound'       => __( 'This site is not paired. Pair it in Settings first.', 'overlord-wp-fleet' ),
			'not_configured'  => __( 'The connection to the Fleet master is not configured.', 'overlord-wp-fleet' ),
			'forbidden'       => __( 'Not allowed. You need to be an administrator, and the master must still know this site.', 'overlord-wp-fleet' ),
			'remote_context'  => __( 'Refused: agent keys can only be managed by a person in wp-admin, not during a remote request.', 'overlord-wp-fleet' ),
			'master_rejected' => __( 'The Fleet master refused the request or could not be reached. Nothing was changed.', 'overlord-wp-fleet' ),
			'too_many'        => __( 'This site already has the maximum number of active agent keys (10). Revoke one first.', 'overlord-wp-fleet' ),
			'unsupported'     => __( 'Your Fleet master is too old for site agent keys. Update the master, or create a token in the Fleet panel instead.', 'overlord-wp-fleet' ),
			'bad_response'    => __( 'The Fleet master sent an invalid answer. Nothing was changed.', 'overlord-wp-fleet' ),
			'bad_name'        => __( 'Give the key a name of 1 to 80 characters.', 'overlord-wp-fleet' ),
			'bad_tier'        => __( 'Choose a tier from T0 to the site cap.', 'overlord-wp-fleet' ),
			'conflict'        => __( 'The key id clashed with an existing key twice in a row. Try again.', 'overlord-wp-fleet' ),
			'bad_id'          => __( 'That key id is not valid.', 'overlord-wp-fleet' ),
			'bad_request'     => __( 'The Fleet master did not accept the request. Nothing was changed.', 'overlord-wp-fleet' ),
			'blocked_url'     => __( 'The saved master URL is not allowed (https is required). Check the connection in Settings.', 'overlord-wp-fleet' ),
			'sign_failed'     => __( 'This site could not sign the request (keys missing or the sodium extension unavailable).', 'overlord-wp-fleet' ),
			'payload_invalid' => __( 'The request could not be encoded. Nothing was sent.', 'overlord-wp-fleet' ),
			'bad_ttl'         => __( 'The lifetime must be between 1 and 3650 days.', 'overlord-wp-fleet' ),
			'not_found'       => __( 'That key does not exist (it may already be gone).', 'overlord-wp-fleet' ),
			'rate_limited'    => __( 'Too many requests. Wait a minute and try again.', 'overlord-wp-fleet' ),
			'network_error'   => __( 'The Fleet master could not be reached. Nothing was changed.', 'overlord-wp-fleet' ),
		);
		return $map[ $code ] ?? __( 'The request failed. Nothing was changed. Try again, or check the connection in Settings.', 'overlord-wp-fleet' );
	}

	/**
	 * The connect snippets with the placeholder replaced by a real token (for the one create response).
	 *
	 * @param array<string,mixed> $snippets
	 * @return array<string,string>
	 */
	public static function fill_snippets( array $snippets, string $token ): array {
		$out = array();
		foreach ( array_keys( self::SNIPPET_LABELS ) as $k ) {
			$out[ $k ] = str_replace( 'YOUR_FLEET_API_TOKEN', $token, (string) ( $snippets[ $k ] ?? '' ) );
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private static function keys_call( string $method, mixed ...$args ): array {
		$r = call_user_func_array( array( self::$keys_class, $method ), $args );
		return is_array( $r ) ? $r : array( 'ok' => false, 'code' => 'bad_response' );
	}

	/**
	 * @return array{notice:string,type:string,created:?array<string,mixed>}
	 */
	private static function handle_post(): array {
		$out    = array( 'notice' => '', 'type' => 'success', 'created' => null );
		$action = Ovp_Admin::post_str( 'ovp_action' );
		$fail   = static fn( string $msg ): array => array( 'notice' => $msg, 'type' => 'error', 'created' => null );

		if ( 'agent_key_create' === $action ) {
			check_admin_referer( 'ovp_agent_key_create' );
			if ( ! Ovp_Admin::can_change() ) {
				return $fail( self::code_message( 'remote_context' ) );
			}
			if ( ! self::keys_available() || ! Ovp_Keys::is_bound() ) {
				return $fail( self::code_message( self::keys_available() ? 'not_bound' : 'unsupported' ) );
			}
			$form = Ovp_Admin::post_str( 'form_id' );
			if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $form ) ) {
				return $fail( __( 'The form expired. Reload the page and try again.', 'overlord-wp-fleet' ) );
			}
			if ( false !== get_transient( self::FORM_ID_PREFIX . $form ) ) {
				return $fail( __( 'This form was already submitted, so no second key was created. The token of that key was shown only once; if you lost it, revoke the key and create a new one.', 'overlord-wp-fleet' ) );
			}
			$cap  = (int) Ovp_Tiers::cap_state()['cap'];
			$tier = Ovp_Admin::post_str( 'max_tier' );
			$tier = '' !== $tier && ctype_digit( $tier ) ? (int) $tier : -1;
			if ( $tier < 0 || $tier > $cap ) {
				return $fail( self::code_message( 'bad_tier' ) );
			}
			$ttl = Ovp_Admin::post_str( 'ttl_days' );
			$ttl = '' !== $ttl && ctype_digit( $ttl ) && strlen( $ttl ) < 6 ? (int) $ttl : 0;
			if ( $ttl < 1 || $ttl > self::MAX_TTL_DAYS ) {
				return $fail( self::code_message( 'bad_ttl' ) );
			}
			$r = self::keys_call( 'create', Ovp_Admin::post_str( 'name' ), $tier, $ttl );
			if ( empty( $r['ok'] ) || ! is_string( $r['token'] ?? null ) || '' === $r['token'] ) {
				return $fail( self::code_message( (string) ( $r['code'] ?? '' ) ) );
			}
			set_transient( self::FORM_ID_PREFIX . $form, 1, 86400 ); // The used form id only, never the token.
			$out['notice']  = __( 'Agent key created. Copy the token now: it is shown only once.', 'overlord-wp-fleet' );
			$out['created'] = array(
				'token'      => $r['token'],
				'id'         => (string) ( $r['id'] ?? '' ),
				'max_tier'   => (int) ( $r['max_tier'] ?? $tier ),
				'expires_at' => (int) ( $r['expires_at'] ?? 0 ),
			);
			return $out;
		}

		if ( 'agent_key_revoke' === $action ) {
			check_admin_referer( 'ovp_agent_key_revoke' );
			if ( ! Ovp_Admin::can_change() ) {
				return $fail( self::code_message( 'remote_context' ) );
			}
			if ( ! self::keys_available() ) {
				return $fail( self::code_message( 'unsupported' ) );
			}
			$r = self::keys_call( 'revoke', Ovp_Admin::post_str( 'id' ) );
			if ( empty( $r['ok'] ) ) {
				return $fail( self::code_message( (string) ( $r['code'] ?? '' ) ) );
			}
			$out['notice'] = __( 'Agent key revoked. Agents using it are refused from now on.', 'overlord-wp-fleet' );
			return $out;
		}
		return $out;
	}

	public static function render(): void {
		Ovp_Admin::require_cap();
		$res = Ovp_Admin::is_post() ? self::handle_post() : array( 'notice' => '', 'type' => 'success', 'created' => null );
		Ovp_Admin::open( Ovp_Admin::AGENT, __( 'AI agent', 'overlord-wp-fleet' ) );
		Ovp_Admin::notice( $res['notice'], $res['type'] );

		$info = Ovp_Module_Site_Info::agent_connect_info();
		if ( null !== $res['created'] ) {
			self::render_created( $res['created'], (array) $info['snippets'] );
		}
		self::render_connect( $info );
		self::render_keys();
		Ovp_Admin::close();
	}

	/**
	 * The one and only display of a new token.
	 *
	 * @param array<string,mixed> $c
	 * @param array<string,mixed> $snippets
	 */
	private static function render_created( array $c, array $snippets ): void {
		$token = (string) $c['token'];
		echo '<div class="ovp-card ovp-wide ovp-token-card"><h2>' . esc_html__( 'Your new agent key', 'overlord-wp-fleet' ) . '</h2>';
		echo '<div class="ovp-god"><strong>' . esc_html__( 'Shown once, not stored.', 'overlord-wp-fleet' ) . '</strong> ' . esc_html__( 'Copy the token now. This site keeps no copy and cannot show it again; the master keeps only a hash. Treat it like a password: anyone with it can act on this site up to the key tier.', 'overlord-wp-fleet' ) . '</div>';
		echo '<p><label for="ovp-new-token"><strong>' . esc_html__( 'Token', 'overlord-wp-fleet' ) . '</strong></label><br>';
		echo '<input id="ovp-new-token" type="text" class="large-text ovp-mono" readonly value="' . esc_attr( $token ) . '" autocomplete="off" spellcheck="false"> ';
		echo '<button type="button" class="button" data-ovp-copy="ovp-new-token">' . esc_html__( 'Copy', 'overlord-wp-fleet' ) . '</button></p>';
		echo '<table class="ovp-kv">';
		Ovp_Admin::row( __( 'Key id', 'overlord-wp-fleet' ), (string) $c['id'], true );
		Ovp_Admin::row( __( 'Tier', 'overlord-wp-fleet' ), Ovp_Tiers::name( (int) $c['max_tier'] ) );
		Ovp_Admin::row( __( 'Expires', 'overlord-wp-fleet' ), Ovp_Admin::time_utc( (int) $c['expires_at'] ) );
		echo '</table>';
		// Snippets only for a token that cannot break out of a shell argument or a JSON string.
		if ( 1 === preg_match( '/^[A-Za-z0-9._~+\/=-]{8,512}$/', $token ) ) {
			$filled = self::fill_snippets( $snippets, $token );
			echo '<p>' . esc_html__( 'Ready to paste, with this token filled in (shown only in this response):', 'overlord-wp-fleet' ) . '</p>';
			foreach ( self::SNIPPET_LABELS as $k => $label ) {
				$id = 'ovp-new-snippet-' . $k;
				echo '<h3>' . esc_html( $label ) . '</h3><pre id="' . esc_attr( $id ) . '" class="ovp-snippet ovp-mono">' . esc_html( $filled[ $k ] ) . '</pre>';
				echo '<p><button type="button" class="button button-small" data-ovp-copy="' . esc_attr( $id ) . '">' . esc_html__( 'Copy', 'overlord-wp-fleet' ) . '</button></p>';
			}
		}
		echo '</div>';
	}

	/** @param array<string,mixed> $info */
	private static function render_connect( array $info ): void {
		$snip  = (array) $info['snippets'];
		$links = Ovp_Admin::fleet_links();
		echo '<div class="ovp-card ovp-wide"><h2>' . esc_html__( 'Connect an AI agent', 'overlord-wp-fleet' ) . '</h2>';
		echo '<p>' . esc_html__( 'AI agents talk to your Fleet master, not to this site. Use a site agent key from below, or create a personal API token in the Fleet panel, and put it in place of YOUR_FLEET_API_TOKEN. This section never shows or stores a token.', 'overlord-wp-fleet' ) . '</p>';
		echo '<table class="ovp-kv">';
		Ovp_Admin::row( __( 'MCP URL', 'overlord-wp-fleet' ), (string) $info['mcp_url'], true );
		if ( '' !== (string) $info['site'] ) {
			Ovp_Admin::row( __( 'Site id (the "site" argument)', 'overlord-wp-fleet' ), (string) $info['site'], true );
		}
		echo '</table>';
		foreach ( self::SNIPPET_LABELS as $k => $label ) {
			$id = 'ovp-snippet-' . $k;
			echo '<h3>' . esc_html( $label ) . '</h3><pre id="' . esc_attr( $id ) . '" class="ovp-snippet ovp-mono">' . esc_html( (string) ( $snip[ $k ] ?? '' ) ) . '</pre>';
			echo '<p><button type="button" class="button button-small" data-ovp-copy="' . esc_attr( $id ) . '">' . esc_html__( 'Copy', 'overlord-wp-fleet' ) . '</button></p>';
		}
		foreach ( (array) $info['notes'] as $n ) {
			echo '<p class="description">' . esc_html( (string) $n ) . '</p>';
		}
		if ( '' !== $links['ops'] ) {
			echo '<p>' . Ovp_Admin::ext_link( $links['ops'] . '#/tokens', __( 'API tokens in the Fleet panel', 'overlord-wp-fleet' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- ext_link() escapes.
		}
		echo '</div>';
	}

	private static function render_keys(): void {
		echo '<div class="ovp-card ovp-wide"><h2>' . esc_html__( 'Site agent keys', 'overlord-wp-fleet' ) . '</h2>';
		if ( ! self::keys_available() ) {
			echo '<p>' . esc_html__( 'Site agent keys are not available in this build. Create a personal API token in the Fleet panel instead.', 'overlord-wp-fleet' ) . '</p></div>';
			return;
		}
		if ( ! Ovp_Keys::is_bound() ) {
			echo '<p>' . esc_html__( 'Pair this site first (Settings). Site agent keys are minted by the Fleet master for a paired site.', 'overlord-wp-fleet' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( Ovp_Admin::url( Ovp_Admin::SETTINGS ) ) . '">' . esc_html__( 'Open Settings', 'overlord-wp-fleet' ) . '</a></p></div>';
			return;
		}
		echo '<p>' . esc_html__( 'An agent key is an MCP token that works for this site only, limited to the per-site tools and to the tier you choose (never above this site\'s cap). The site keeps no copy of the secret.', 'overlord-wp-fleet' ) . '</p>';

		$cap = (int) Ovp_Tiers::cap_state()['cap'];
		echo '<h3>' . esc_html__( 'Create a key', 'overlord-wp-fleet' ) . '</h3>';
		echo '<form method="post" autocomplete="off">';
		wp_nonce_field( 'ovp_agent_key_create' );
		echo '<input type="hidden" name="ovp_action" value="agent_key_create">';
		echo '<input type="hidden" name="form_id" value="' . esc_attr( bin2hex( random_bytes( 16 ) ) ) . '">';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="ovp-key-name">' . esc_html__( 'Name', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-key-name" type="text" class="regular-text" name="name" maxlength="80" required placeholder="' . esc_attr( __( 'Claude Code on my laptop', 'overlord-wp-fleet' ) ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-key-tier">' . esc_html__( 'Tier', 'overlord-wp-fleet' ) . '</label></th><td><select id="ovp-key-tier" name="max_tier">';
		for ( $i = 0; $i <= $cap; $i++ ) {
			echo '<option value="' . (int) $i . '"' . selected( min( 1, $cap ), $i, false ) . '>' . esc_html( Ovp_Settings_Page::TIER_LABELS[ $i ] ?? Ovp_Tiers::name( $i ) ) . '</option>';
		}
		/* translators: %s: tier name, e.g. T2 */
		echo '</select><p class="description">' . esc_html( sprintf( __( 'Up to the site cap (%s). The master may clamp it lower.', 'overlord-wp-fleet' ), Ovp_Tiers::name( $cap ) ) ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="ovp-key-ttl">' . esc_html__( 'Lifetime (days)', 'overlord-wp-fleet' ) . '</label></th><td><input id="ovp-key-ttl" type="number" class="small-text" name="ttl_days" min="1" max="' . (int) self::MAX_TTL_DAYS . '" value="' . (int) self::DEFAULT_TTL_DAYS . '"></td></tr>';
		echo '</table>';
		submit_button( __( 'Create agent key', 'overlord-wp-fleet' ) );
		echo '</form>';

		echo '<h3>' . esc_html__( 'Keys', 'overlord-wp-fleet' ) . '</h3>';
		$l = self::keys_call( 'list' );
		if ( empty( $l['ok'] ) ) {
			echo '<p>' . esc_html( self::code_message( (string) ( $l['code'] ?? '' ) ) ) . '</p></div>';
			return;
		}
		$rows = is_array( $l['tokens'] ?? null ) ? $l['tokens'] : array();
		if ( array() === $rows ) {
			echo '<p><em>' . esc_html__( 'No agent keys yet.', 'overlord-wp-fleet' ) . '</em></p></div>';
			return;
		}
		$now = time();
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Id', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Tier', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Created', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Expires', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Last used', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Status', 'overlord-wp-fleet' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			$id      = (string) ( $t['id'] ?? '' );
			$revoked = (int) ( $t['revoked_at'] ?? 0 );
			$expires = (int) ( $t['expires_at'] ?? 0 );
			$live    = 0 === $revoked && ( 0 === $expires || $expires > $now );
			$status  = $revoked > 0 ? Ovp_Admin::badge( 'off', __( 'revoked', 'overlord-wp-fleet' ) ) : ( $live ? Ovp_Admin::badge( 'ok', __( 'active', 'overlord-wp-fleet' ) ) : Ovp_Admin::badge( 'warn', __( 'expired', 'overlord-wp-fleet' ) ) );
			echo '<tr><td>' . esc_html( (string) ( $t['name'] ?? '' ) ) . '</td><td class="ovp-mono">' . esc_html( $id ) . '</td><td>' . esc_html( Ovp_Tiers::name( (int) ( $t['max_tier'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . esc_html( Ovp_Admin::time_utc( (int) ( $t['created_at'] ?? 0 ) ) ) . '</td><td>' . esc_html( Ovp_Admin::time_utc( $expires ) ) . '</td><td>' . esc_html( Ovp_Admin::time_utc( (int) ( $t['last_used_at'] ?? 0 ) ) ) . '</td>';
			echo '<td>' . $status . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
			if ( $live && '' !== $id ) {
				echo '<form method="post" class="ovp-inline">';
				wp_nonce_field( 'ovp_agent_key_revoke' );
				echo '<input type="hidden" name="ovp_action" value="agent_key_revoke"><input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
				/* translators: %s: key name */
				echo '<button type="submit" class="button button-small button-link-delete" data-ovp-confirm="' . esc_attr( sprintf( __( 'Revoke the agent key "%s"? Agents using it stop working immediately.', 'overlord-wp-fleet' ), (string) ( $t['name'] ?? $id ) ) ) . '">' . esc_html__( 'Revoke', 'overlord-wp-fleet' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
