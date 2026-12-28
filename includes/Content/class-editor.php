<?php
/**
 * Provide strictly local writing assistance to authorized post authors.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Content;

use InlineBibleVerses\References\BookNames;
use InlineBibleVerses\References\Resolver;
use InlineBibleVerses\Settings;
use InlineBibleVerses\Vocabulary;

/** Local controls shared by block and Classic post screens. */
final class Editor {
	/**
	 * Load only in a specific post editor. No draft is submitted for checking.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function enqueue( string $hook ): void {
		global $post, $wpdb, $shortcode_tags;
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! TextNodes::supported()
			|| ! $post instanceof \WP_Post || ! Settings::supports_type( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}
		$previous = $wpdb->suppress_errors();
		try {
			if ( true !== apply_filters( 'ibverses_enable_post', true, $post->ID ) || true !== apply_filters( 'ibverses_editor_guidance', true ) ) {
				return;
			}
			$options = apply_filters( 'ibverses_reference_settings', array() );
			$info    = ( new Resolver( $options, true ) )->advice();
			$labels  = BookNames::labels( $options['language'] ?? 'en' );
			$blocked = Vocabulary::blocked( $options['language'] ?? 'en' );
			if ( ! $info || ( ! $labels && ! $blocked ) ) {
				return;
			}
			$info['labels']      = $labels;
			$info['blocked']     = $blocked;
			$info['shortcodes']  = array_keys( (array) $shortcode_tags );
			$info['comma']       = Vocabulary::options()['comma'];
			$info['unicodeCase'] = function_exists( 'mb_strtolower' );
			$info['block']       = $screen->is_block_editor();
			$json                = wp_json_encode( $info, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
			if ( false === $json || strlen( $json ) > 524288 ) {
				return;
			}
		} catch ( \Throwable $failure ) {
			return;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		$base = plugins_url( 'assets/', dirname( __DIR__, 2 ) . '/inline-bible-verses.php' );
		$deps = array( 'ibverses-scan', 'wp-dom-ready', 'wp-i18n' );
		if ( $info['block'] ) {
			$deps = array_merge( $deps, array( 'wp-data', 'wp-rich-text', 'wp-editor', 'wp-element', 'wp-plugins', 'wp-block-editor' ) );
		}
		wp_enqueue_style( 'ibverses-editor', $base . 'editor.css', array(), \InlineBibleVerses\VERSION );
		wp_enqueue_script( 'ibverses-scan', $base . 'scan.js', array(), \InlineBibleVerses\VERSION, true );
		wp_add_inline_script( 'ibverses-scan', 'window.ibVersesEditor = ' . $json . ';', 'before' );
		wp_enqueue_script( 'ibverses-editor', $base . 'editor.js', $deps, \InlineBibleVerses\VERSION, true );
		wp_set_script_translations( 'ibverses-editor', 'inline-bible-verses', dirname( __DIR__, 2 ) . '/languages' );
		$screen->add_help_tab(
			array(
				'id'      => 'ibverses-writing',
				'title'   => __( 'Scripture check', 'inline-bible-verses' ),
				'content' => '<p>' . esc_html__( 'Use an enabled book name in a paragraph or list. Examples include John 4:30, Luke 3:16 (KJV) and, when enabled, Johannes 3,16. With a comma between chapter and verse, repeat the book and chapter for each separate verse. Open the dotted underline or use Scripture check. Keep as plain text affects only one occurrence. Select it again to restore the preview. Only Use site default removes a translation suffix. Unavailable translations and invalid references stay readable and never prevent publishing.', 'inline-bible-verses' ) . '</p>',
			)
		);
	}
}
