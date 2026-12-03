<?php
/**
 * Overlord Fleet > Gutenberg: the registered block patterns (read-only) and a block markup validator
 * that runs the blocks module's own validate handler (Ovp_Module_Blocks::validate: structure check plus
 * every block name and attribute against the registered block types). Nothing is saved.
 *
 * @package Overlord_WP_Fleet
 * @license GPL-2.0-or-later
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ovp_Admin_Blocks {

	private const MAX_PATTERNS = 200;

	/**
	 * Run the module's validator on $markup. The handler reads a JSON body, so it gets a real (in-process)
	 * WP_REST_Request carrying {"content": ...}; no route, no signature and no network are involved.
	 *
	 * @return array{valid:bool,errors:list<string>,warnings:list<string>,blocks_checked:int}|WP_Error
	 */
	public static function validate( string $markup ): array|WP_Error {
		// Same precondition the handler checks first; without a block parser there is nothing to run.
		if ( ! function_exists( 'parse_blocks' ) || ! class_exists( 'WP_REST_Request' ) || ! class_exists( 'Ovp_Module_Blocks' ) ) {
			return new WP_Error( 'ovp_blocks_unavailable', __( 'The block validator is not available on this site.', 'overlord-wp-fleet' ) );
		}
		$req = new WP_REST_Request( 'POST', '/' . OVP_FLEET_REST_NAMESPACE . '/blocks/validate' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( (string) wp_json_encode( array( 'content' => $markup ) ) );
		$r = ( new Ovp_Module_Blocks() )->validate( $req );
		if ( $r instanceof WP_Error ) {
			return $r;
		}
		$d = $r->get_data();
		$d = is_array( $d ) && is_array( $d['data'] ?? null ) ? $d['data'] : array();
		return array(
			'valid'          => ! empty( $d['valid'] ),
			'errors'         => array_values( array_map( 'strval', (array) ( $d['errors'] ?? array() ) ) ),
			'warnings'       => array_values( array_map( 'strval', (array) ( $d['warnings'] ?? array() ) ) ),
			'blocks_checked' => (int) ( $d['blocks_checked'] ?? 0 ),
		);
	}

	/** @return list<array{name:string,title:string,categories:list<string>}>|null null when the registry is missing */
	public static function patterns(): ?array {
		if ( ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
			return null;
		}
		$out = array();
		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $p ) {
			$out[] = array(
				'name'       => (string) ( $p['name'] ?? '' ),
				'title'      => (string) ( $p['title'] ?? '' ),
				'categories' => is_array( $p['categories'] ?? null ) ? array_values( array_map( 'strval', $p['categories'] ) ) : array(),
			);
		}
		return $out;
	}

	public static function render(): void {
		Ovp_Admin::require_cap();
		$result = null;
		$markup = '';
		if ( Ovp_Admin::is_post() && 'blocks_validate' === Ovp_Admin::post_str( 'ovp_action' ) ) {
			check_admin_referer( 'ovp_blocks_validate' );
			$markup = Ovp_Admin::post_raw( 'content' );
			$result = self::validate( $markup );
		}
		Ovp_Admin::open( Ovp_Admin::BLOCKS, __( 'Gutenberg', 'overlord-wp-fleet' ) );
		if ( $result instanceof WP_Error ) {
			Ovp_Admin::notice( Ovp_Admin::error_text( $result ), 'error' );
		}

		echo '<div class="ovp-card ovp-wide"><h2>' . esc_html__( 'Validate block markup', 'overlord-wp-fleet' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste block markup (the HTML with <!-- wp:... --> comments from the code editor). It is checked for structure and against the block types registered on this site. Nothing is saved.', 'overlord-wp-fleet' ) . '</p>';
		echo '<form method="post">';
		wp_nonce_field( 'ovp_blocks_validate' );
		echo '<input type="hidden" name="ovp_action" value="blocks_validate">';
		echo '<textarea class="large-text code" name="content" rows="10" spellcheck="false" placeholder="' . esc_attr( '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->' ) . '">' . esc_textarea( $markup ) . '</textarea>';
		submit_button( __( 'Validate', 'overlord-wp-fleet' ), 'secondary' );
		echo '</form>';
		if ( is_array( $result ) ) {
			echo '<p>' . ( $result['valid'] ? Ovp_Admin::badge( 'ok', __( 'Valid', 'overlord-wp-fleet' ) ) : Ovp_Admin::badge( 'fail', __( 'Not valid', 'overlord-wp-fleet' ) ) ) . ' ' // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
				. esc_html( sprintf( /* translators: %d: number of blocks */ __( '%d blocks checked.', 'overlord-wp-fleet' ), $result['blocks_checked'] ) ) . '</p>';
			foreach ( array( 'errors' => __( 'Errors', 'overlord-wp-fleet' ), 'warnings' => __( 'Warnings', 'overlord-wp-fleet' ) ) as $k => $label ) {
				if ( array() !== $result[ $k ] ) {
					echo '<h3>' . esc_html( $label ) . '</h3><ul class="ovp-list">';
					foreach ( $result[ $k ] as $m ) {
						echo '<li>' . esc_html( $m ) . '</li>';
					}
					echo '</ul>';
				}
			}
		}
		echo '</div>';

		$patterns = self::patterns();
		echo '<div class="ovp-card ovp-wide"><h2>' . esc_html__( 'Registered block patterns', 'overlord-wp-fleet' ) . '</h2>';
		if ( null === $patterns ) {
			echo '<p>' . esc_html__( 'This WordPress has no block pattern registry.', 'overlord-wp-fleet' ) . '</p></div>';
			Ovp_Admin::close();
			return;
		}
		/* translators: %d: number of patterns */
		echo '<p>' . esc_html( sprintf( __( '%d patterns are registered by WordPress, the theme and plugins.', 'overlord-wp-fleet' ), count( $patterns ) ) ) . '</p>';
		if ( array() !== $patterns ) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Title', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Name', 'overlord-wp-fleet' ) . '</th><th>' . esc_html__( 'Categories', 'overlord-wp-fleet' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $patterns, 0, self::MAX_PATTERNS ) as $p ) {
				echo '<tr><td>' . esc_html( $p['title'] ) . '</td><td class="ovp-mono">' . esc_html( $p['name'] ) . '</td><td>' . esc_html( implode( ', ', $p['categories'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
			if ( count( $patterns ) > self::MAX_PATTERNS ) {
				/* translators: %d: number shown */
				echo '<p class="description">' . esc_html( sprintf( __( 'Showing the first %d.', 'overlord-wp-fleet' ), self::MAX_PATTERNS ) ) . '</p>';
			}
		}
		echo '</div>';
		Ovp_Admin::close();
	}
}
