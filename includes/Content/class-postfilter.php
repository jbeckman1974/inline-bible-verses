<?php
/**
 * Two checks bracket the core block renderer and automatic paragraphs.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Content;

use InlineBibleVerses\Settings;
use InlineBibleVerses\References\Parser;

/** The same content hook also runs for excerpts, widgets and secondary queries. */
final class PostFilter {
	/**
	 * ID of the body awaiting the second pass.
	 *
	 * @var int
	 */
	private static int $post_id = 0;

	/**
	 * Recognize the actual main body before blocks, shortcodes or typography run.
	 *
	 * @param string $body Unformatted post body.
	 */
	public static function begin( string $body ): string {
		if ( ! self::outermost() ) {
			return $body;
		}
		self::$post_id = 0;
		try {
			if ( '' === $body || strlen( $body ) > 524288 || ! Parser::possible( $body, true ) ) {
				return $body;
			}
			$id = self::eligible();
			if ( $id ) {
				$original = get_the_content();
				if ( $body === $original || str_replace( ']]>', ']]&gt;', $original ) === $body ) {
					self::$post_id = $id;
				}
			}
		} catch ( \Throwable $failure ) {
			self::$post_id = 0;
		}
		return $body;
	}

	/**
	 * Run after wpautop but before do_shortcode. Never update the saved post.
	 *
	 * @param string $html Formatted post body.
	 */
	public static function apply( string $html ): string {
		if ( ! self::$post_id || ! self::outermost() ) {
			return $html;
		}
		$id            = self::$post_id;
		self::$post_id = 0;
		try {
			if ( self::eligible() === $id && true === apply_filters( 'ibverses_enable_post', true, $id ) ) {
				return Article::render( $html );
			}
		} catch ( \Throwable $failure ) {
			// A failed lookup must not break the article or disclose diagnostic details.
			return $html;
		}
		return $html;
	}

	/** Ignore nested invocations without resetting the outer post. */
	private static function outermost(): bool {
		global $wp_current_filter;
		return 1 === count( array_keys( $wp_current_filter, 'the_content', true ) );
	}

	/** Return the public post ID or zero for a non-reader context. */
	private static function eligible(): int {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || wp_is_json_request()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( function_exists( 'wp_is_rest_endpoint' ) && wp_is_rest_endpoint() )
			|| is_feed() || is_embed() || is_preview() || ! is_main_query() || ! in_the_loop()
			|| doing_filter( 'get_the_excerpt' ) || doing_filter( 'the_excerpt' ) || doing_filter( 'comment_text' )
			|| doing_filter( 'widget_text_content' ) || doing_filter( 'widget_block_content' ) ) {
			return 0;
		}
		$post = get_post();
		if ( ! $post || ! Settings::supports_type( $post->post_type ) || ! is_singular( $post->post_type )
			|| 'publish' !== $post->post_status || '' !== $post->post_password
			|| get_queried_object_id() !== $post->ID || ! is_post_publicly_viewable( $post ) ) {
			return 0;
		}
		return $post->ID;
	}
}
