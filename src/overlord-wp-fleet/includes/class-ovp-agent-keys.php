<?php
/**
 * Site-scoped agent keys: MCP API tokens a site admin mints in wp-admin for THIS site only.
 *
 * The plugin generates the secret here and sends only sha256(secret) to the master over the
 * plugin-signed route POST /agent/v1/agent-token (docs/PROTOCOL.md, "Agent keys"). The secret never
 * crosses the wire (a relay in proxy mode is untrusted) and is never stored: not in an option, a
 * transient, a log or the response cache. create() returns the full token exactly once; the caller
 * shows it to the admin and forgets it. The master stores the hash, scopes the token to this site,
 * clamps its tier to the site policy cap and limits it to an allowlist of per-site tools.
 *
 * Callers: the wp-admin UI only. There is NO REST route and NO MCP tool for minting. Every method
 * refuses unless the current user has manage_options and no signed remote request is being
 * processed (Ovp_Proto::remote_seen()). Nonce checking (CSRF) is the UI's job: verify the nonce
 * before calling any method here.
 *
 * Result codes (`code`): ok, not_bound, not_configured, forbidden (no manage_options, or the master
 * refused this site: unknown, unpaired or revoked), remote_context (called while a signed remote
 * request runs), bad_name, bad_tier, bad_ttl, bad_id, bad_request, too_many (10 live keys per site),
 * conflict (id collision, retried once), not_found (revoke of an unknown id or another site's key),
 * rate_limited, unsupported (the master answered 404: older master without the route),
 * master_rejected (any other refusal), bad_response (unsigned, unverifiable or malformed reply),
 * network_error, blocked_url, sign_failed, payload_invalid.
 *
 * Times (`expires_at`, `created_at`, `revoked_at`, `last_used_at`) are Unix epoch SECONDS.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Ovp_Agent_Keys {

	public const AGENT_TOKEN_PATH = '/agent/v1/agent-token';
	public const TOKEN_PREFIX     = 'ovpt_';
	public const MAX_TTL_DAYS     = 3650;

	/**
	 * Mint a key for this site. On success `token` is the full secret, returned once and never kept.
	 *
	 * @return array{ok:bool,code:string,token?:string,id?:string,max_tier?:int,expires_at?:int}
	 */
	public static function create( string $name, int $max_tier, int $ttl_days ): array {
		$deny = self::gate();
		if ( null !== $deny ) {
			return $deny;
		}
		$name = trim( $name );
		if ( '' === $name || strlen( $name ) > 80 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $name ) ) {
			return array( 'ok' => false, 'code' => 'bad_name' );
		}
		if ( $max_tier < 0 || $max_tier > 3 ) {
			return array( 'ok' => false, 'code' => 'bad_tier' );
		}
		if ( $ttl_days < 1 || $ttl_days > self::MAX_TTL_DAYS ) {
			return array( 'ok' => false, 'code' => 'bad_ttl' );
		}
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$id     = bin2hex( random_bytes( 6 ) );
			$secret = self::b64url( random_bytes( 32 ) );
			$r      = Ovp_Fleet::call_master(
				self::AGENT_TOKEN_PATH,
				array(
					'v'             => 1,
					'op'            => 'create',
					'name'          => $name,
					'max_tier'      => $max_tier,
					'ttl_days'      => $ttl_days,
					'id'            => $id,
					'secret_sha256' => hash( 'sha256', $secret ),
				)
			);
			if ( ! $r['ok'] ) {
				$code = self::failure_code( $r );
				if ( 'conflict' === $code && 0 === $attempt ) {
					continue; // A fresh random id; the old secret is simply dropped.
				}
				return array( 'ok' => false, 'code' => $code );
			}
			$d = $r['data'] ?? array();
			if ( true !== ( $d['ok'] ?? null ) || $id !== ( $d['id'] ?? null ) || ! is_int( $d['max_tier'] ?? null ) || $d['max_tier'] < 0 || $d['max_tier'] > 3 || ! is_int( $d['expires_at'] ?? null ) || $d['expires_at'] <= 0 ) {
				return array( 'ok' => false, 'code' => 'bad_response' );
			}
			return array(
				'ok'         => true,
				'code'       => 'ok',
				'token'      => self::TOKEN_PREFIX . $id . '_' . $secret,
				'id'         => $id,
				'max_tier'   => $d['max_tier'],
				'expires_at' => $d['expires_at'],
			);
		}
		return array( 'ok' => false, 'code' => 'conflict' );
	}

	/**
	 * This site's keys as the master knows them (live first, then revoked or expired). Never a secret or hash.
	 *
	 * @return array{ok:bool,code:string,tokens?:list<array{id:string,name:string,max_tier:int,created_at:int,expires_at:int,revoked_at:?int,last_used_at:?int}>}
	 */
	public static function list(): array {
		$deny = self::gate();
		if ( null !== $deny ) {
			return $deny;
		}
		$r = Ovp_Fleet::call_master( self::AGENT_TOKEN_PATH, array( 'v' => 1, 'op' => 'list' ) );
		if ( ! $r['ok'] ) {
			return array( 'ok' => false, 'code' => self::failure_code( $r ) );
		}
		$d = $r['data'] ?? array();
		if ( true !== ( $d['ok'] ?? null ) || ! is_array( $d['tokens'] ?? null ) ) {
			return array( 'ok' => false, 'code' => 'bad_response' );
		}
		$out = array();
		foreach ( $d['tokens'] as $t ) {
			if ( ! is_array( $t ) || ! is_string( $t['id'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{12}$/D', $t['id'] ) || ! is_string( $t['name'] ?? null ) ) {
				continue;
			}
			$out[] = array(
				'id'           => $t['id'],
				'name'         => substr( $t['name'], 0, 80 ),
				'max_tier'     => is_int( $t['max_tier'] ?? null ) ? max( 0, min( 3, $t['max_tier'] ) ) : 0,
				'created_at'   => is_int( $t['created_at'] ?? null ) ? $t['created_at'] : 0,
				'expires_at'   => is_int( $t['expires_at'] ?? null ) ? $t['expires_at'] : 0,
				'revoked_at'   => is_int( $t['revoked_at'] ?? null ) ? $t['revoked_at'] : null,
				'last_used_at' => is_int( $t['last_used_at'] ?? null ) ? $t['last_used_at'] : null,
			);
		}
		return array( 'ok' => true, 'code' => 'ok', 'tokens' => $out );
	}

	/**
	 * Revoke one of this site's keys. Another site's key, or a Fleet token, answers not_found.
	 *
	 * @return array{ok:bool,code:string}
	 */
	public static function revoke( string $id ): array {
		$deny = self::gate();
		if ( null !== $deny ) {
			return $deny;
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{12}$/D', $id ) ) {
			return array( 'ok' => false, 'code' => 'bad_id' );
		}
		$r = Ovp_Fleet::call_master( self::AGENT_TOKEN_PATH, array( 'v' => 1, 'op' => 'revoke', 'id' => $id ) );
		if ( ! $r['ok'] ) {
			return array( 'ok' => false, 'code' => self::failure_code( $r ) );
		}
		$d = $r['data'] ?? array();
		if ( true !== ( $d['ok'] ?? null ) || $id !== ( $d['id'] ?? null ) ) {
			return array( 'ok' => false, 'code' => 'bad_response' );
		}
		return array( 'ok' => true, 'code' => 'ok' );
	}

	/* ---------- internals ---------- */

	/**
	 * Same rule as the other wp-admin-only setters (Ovp_Updater::admin_set_auto, Ovp_Self_Update::admin_restore):
	 * a human with manage_options, never while a signed remote request is being handled.
	 *
	 * @return array{ok:bool,code:string}|null
	 */
	private static function gate(): ?array {
		if ( Ovp_Proto::remote_seen() ) {
			return array( 'ok' => false, 'code' => 'remote_context' );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return array( 'ok' => false, 'code' => 'forbidden' );
		}
		if ( ! Ovp_Keys::is_bound() ) {
			return array( 'ok' => false, 'code' => 'not_bound' );
		}
		return null;
	}

	/**
	 * Map a failed Ovp_Fleet::call_master() result to a result code. Only a signature-verified error body is
	 * trusted for its error string; an unsigned reply is judged by its HTTP status alone.
	 *
	 * @param array<string,mixed> $r
	 */
	private static function failure_code( array $r ): string {
		$code = (string) ( $r['code'] ?? '' );
		if ( in_array( $code, array( 'not_bound', 'not_configured', 'network_error', 'blocked_url', 'sign_failed', 'payload_invalid' ), true ) ) {
			return $code;
		}
		if ( 'bad_response' === $code || str_starts_with( $code, 'unverified_' ) ) {
			return 'bad_response';
		}
		$http = (int) ( $r['http'] ?? 0 );
		if ( ! empty( $r['verified'] ) ) {
			$err = is_array( $r['data'] ?? null ) && is_string( $r['data']['error'] ?? null ) ? $r['data']['error'] : '';
			$map = array(
				'too_many'        => 'too_many',
				'id_conflict'     => 'conflict',
				'not_found'       => 'not_found',
				'revoked'         => 'forbidden',
				'unauthorized'    => 'forbidden',
				'rate_limited'    => 'rate_limited',
				'bad_name'        => 'bad_name',
				'bad_max_tier'    => 'bad_tier',
				'bad_ttl'         => 'bad_ttl',
				'bad_id'          => 'bad_id',
				'bad_secret_hash' => 'bad_request',
				'bad_request'     => 'bad_request',
				'bad_version'     => 'bad_request',
				'bad_op'          => 'bad_request',
				'unknown_field'   => 'bad_request',
			);
			return $map[ $err ] ?? 'master_rejected';
		}
		if ( 404 === $http ) {
			return 'unsupported'; // An older master has no such route (its 404 is not signed).
		}
		if ( 401 === $http || 403 === $http ) {
			return 'forbidden';
		}
		if ( 429 === $http ) {
			return 'rate_limited';
		}
		return 'master_rejected';
	}

	/** Unpadded base64url (RFC 4648 section 5): 32 bytes give the 43 characters the master's token format expects. */
	private static function b64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}
}
