<?php
/**
 * Select complete citations in ordinary WordPress prose without serializing the DOM.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Content;

use InlineBibleVerses\References\Parser;

/** Keep inline neighbors as context, but never edit a match that straddles markup. */
final class TextNodes {
	private const CONTAINERS = array( 'DIV', 'ARTICLE', 'SECTION', 'BLOCKQUOTE', 'P', 'OL', 'UL', 'LI', 'FIGURE', 'FIGCAPTION' );
	private const ALLOWED    = array( 'HTML', 'BODY', 'SPAN', 'EM', 'STRONG', 'I', 'B', 'U', 'SMALL', 'MARK', 'Q', 'CITE', 'S', 'SUB', 'SUP', 'ABBR', 'BDI', 'BDO', '#text' );

	/** Older WordPress releases keep the library without modifying HTML. */
	public static function supported(): bool {
		global $wp_version;
		return version_compare( $wp_version, '6.7', '>=' ) && class_exists( \WP_HTML_Processor::class );
	}

	/**
	 * The callback returns safe inline markup for one complete candidate or an empty string.
	 * Collect first so an incomplete document never triggers a passage lookup.
	 *
	 * @param string        $html Rendered article.
	 * @param string        $language Input vocabulary.
	 * @param callable      $render Trusted renderer.
	 * @param callable|null $plan Optional planner for eligible citations only.
	 */
	public static function rewrite( string $html, string $language, callable $render, ?callable $plan = null ): string {
		if ( ! self::supported() || strlen( $html ) > 524288 || str_contains( $html, "\0" )
			|| ! Parser::possible( $html, true ) || 1 !== preg_match( '//u', $html ) ) {
			return $html;
		}
		$nodes = self::candidates( $html, $language );
		if ( ! $nodes ) {
			return $html;
		}

		$processor = \WP_HTML_Processor::create_fragment( $html );
		if ( ! $processor ) {
			return $html;
		}
		if ( $plan ) {
			$plan( array_merge( ...array_column( $nodes, 'hits' ) ) );
		}
		// The HTML API accepts only text. Insert unpredictable single-use tokens,
		// then exchange them for our escaped markup after the HTML pass is complete.
		$prefix = 'ibverses' . bin2hex( random_bytes( 16 ) ) . '_';
		$tokens = array();
		$index  = 0;
		$extra  = 0;
		while ( $processor->next_token() ) {
			++$index;
			if ( ! isset( $nodes[ $index ] ) ) {
				continue;
			}
			$text = $processor->get_modifiable_text();
			if ( '#text' !== $processor->get_token_type() || $text !== $nodes[ $index ]['text'] ) {
				return $html;
			}
			$offset = 0;
			$output = '';
			foreach ( $nodes[ $index ]['hits'] as $hit ) {
				$markup = $render( $hit );
				if ( '' === $markup ) {
					continue;
				}
				$extra += strlen( $markup );
				if ( $extra > 524288 ) {
					return $html;
				}
				$output .= self::text( substr( $text, $offset, $hit['offset'] - $offset ) ) . $markup;
				$offset  = $hit['offset'] + $hit['length'];
			}
			if ( 0 === $offset ) {
				continue;
			}
			$token            = $prefix . $index . '_';
			$tokens[ $token ] = $output . self::text( substr( $text, $offset ) );
			if ( ! $processor->set_modifiable_text( $token ) ) {
				return $html;
			}
		}
		if ( ! $tokens || $processor->get_last_error() || $processor->paused_at_incomplete_token() ) {
			return $html;
		}
		$result = $processor->get_updated_html();
		if ( substr_count( $result, $prefix ) !== count( $tokens ) ) {
			return $html;
		}
		return strtr( $result, $tokens );
	}

	/**
	 * Re-encode decoded text exactly once, including literal entities and shortcode brackets.
	 *
	 * @param string $text Plain text.
	 */
	public static function text( string $text ): string {
		return strtr(
			htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' ),
			array(
				'[' => '&#91;',
				']' => '&#93;',
			)
		);
	}

	/**
	 * Find complete matches in eligible text nodes before looking up any passage.
	 *
	 * @param string $html Rendered main post body.
	 * @param string $language Book vocabulary.
	 * @return array<int,array{text:string,hits:list<array<string,mixed>>}>
	 */
	private static function candidates( string $html, string $language ): array {
		$p = \WP_HTML_Processor::create_fragment( $html );
		if ( ! $p ) {
			return array();
		}
		$index   = 0;
		$blocked = 0;
		$line    = '';
		$spans   = array();
		$nodes   = array();
		$total   = 0;
		$open    = array();
		$skip    = array();
		$figures = array();
		while ( $p->next_token() ) {
			$depth = $p->get_current_depth();
			if ( ++$index > 12000 || $depth > 64 ) {
				return array();
			}
			if ( $blocked && ( $depth < $blocked || ( $depth === $blocked && ! $p->is_tag_closer() ) ) ) {
				$blocked = 0;
			}
			if ( '#tag' === $p->get_token_type() ) {
				$tag = $p->get_tag();
				if ( in_array( $tag, self::CONTAINERS, true ) || 'BR' === $tag ) {
					$total += self::collect( $nodes, $spans, $line, $language );
					$spans  = array();
					$line   = '';
					if ( $total > 64 ) {
						return array();
					}
				}
				// Quote credits can precede or follow the quoted block in a figure.
				if ( 'FIGURE' === $tag ) {
					if ( ! $p->is_tag_closer() ) {
						$figures[] = array( 'start' => $index );
					} else {
						$figure = array_pop( $figures );
						if ( ! empty( $figure['quote'] ) && isset( $figure['start'] ) ) {
							$skip[ $figure['start'] ] = $index;
						}
					}
				} elseif ( $figures && 'BLOCKQUOTE' === $tag ) {
					$figures[ array_key_last( $figures ) ]['quote'] = true;
				}
				if ( ! $blocked && ! $p->is_tag_closer() && ( $p->has_class( 'ibverses-no-preview' ) || $p->has_class( 'ibverses-ref' )
					|| ( 'FIGURE' === $tag && ( $p->has_class( 'wp-block-pullquote' ) || $p->has_class( 'wp-block-quote' ) ) )
					|| null !== $p->get_attribute( 'onclick' ) || ( $figures && ( null !== $p->get_attribute( 'tabindex' )
						|| $p->get_attribute_names_with_prefix( 'on' ) || $p->get_attribute_names_with_prefix( 'data-wp-on--' ) ) )
					|| null !== $p->get_attribute( 'inert' ) || null !== $p->get_attribute( 'hidden' ) || null !== $p->get_attribute( 'contenteditable' )
					|| 'true' === $p->get_attribute( 'aria-hidden' ) || null !== $p->get_attribute( 'role' ) ) ) {
					$blocked = $depth;
				}
				continue;
			}
			if ( '#text' !== $p->get_token_type() ) {
				continue;
			}
			$text = $p->get_modifiable_text();
			// Shortcodes can enclose multiple paragraphs. Track delimiters only in
			// decoded text, including standalone delimiters outside a paragraph.
			if ( str_contains( $text, '[' ) ) {
				if ( false === preg_match_all( '~\[(\/?)([^\s<>&/\[\]=]++)(?=[\s/\]])~u', $text, $markers, PREG_SET_ORDER )
					|| count( $markers ) > 512 ) {
					return array();
				}
				foreach ( $markers as $marker ) {
					$name = $marker[2];
					if ( '' === $marker[1] ) {
						$open[ $name ] ??= $index;
					} elseif ( isset( $open[ $name ] ) ) {
						$skip[ $open[ $name ] ] = $index;
						unset( $open[ $name ] );
					}
				}
				if ( count( $open ) + count( $skip ) > 512 ) {
					return array();
				}
			}
			$path = $p->get_breadcrumbs();
			// Only the caption of a static figure is prose. Exclude quote credits.
			$caption = array_search( 'FIGCAPTION', $path, true );
			if ( $figures || false !== $caption ) {
				if ( false === $caption || 'FIGURE' !== ( $path[ $caption - 1 ] ?? '' ) || in_array( 'BLOCKQUOTE', $path, true ) || in_array( 'CITE', $path, true ) ) {
					continue;
				}
			} elseif ( ! in_array( 'P', $path, true ) && ! in_array( 'LI', $path, true ) ) {
				continue;
			}
			if ( ! $blocked && ! array_diff( $path, self::CONTAINERS, self::ALLOWED ) ) {
				$spans[] = array( $index, strlen( $line ), $text );
			}
			$line .= $text;
		}
		if ( $p->get_last_error() || $p->paused_at_incomplete_token() ) {
			return array();
		}
		$total += self::collect( $nodes, $spans, $line, $language );
		if ( $total > 64 ) {
			return array();
		}
		foreach ( $skip as $start => $end ) {
			foreach ( array_keys( $nodes ) as $node ) {
				if ( $node >= $start && $node <= $end ) {
					unset( $nodes[ $node ] );
				}
			}
		}
		return $nodes;
	}

	/**
	 * Allow simple editorial notes and footnote numbers alongside references.
	 * Rewriting encodes square brackets, so leave possible shortcodes untouched.
	 * Validate a copy only. The parser needs the original byte offsets.
	 *
	 * @param string $line Decoded text, including inline context.
	 */
	private static function safe_brackets( string $line ): bool {
		if ( false === strpbrk( $line, '[]' ) ) {
			return true;
		}
		$rest = preg_replace_callback(
			'~\[([0-9]{1,6}|[\p{L}\p{M}]{1,48}(?= ))(?: [\p{L}\p{M}]{1,48}){0,15}\]~u',
			static function ( $note ) {
				return shortcode_exists( $note[1] ) ? $note[0] : '';
			},
			$line,
			64
		);
		return null !== $rest && false === strpbrk( $rest, '[]' );
	}

	/**
	 * Associate only single-node citations with the original HTML tokens.
	 *
	 * @param array<int,array{text:string,hits:list<array<string,mixed>>}> $nodes Node edits indexed by token.
	 * @param list<array{int,int,string}>                                  $spans Eligible text nodes within a paragraph.
	 * @param string                                                       $line Decoded text, including inline context.
	 * @param string                                                       $language Input vocabulary.
	 */
	private static function collect( array &$nodes, array $spans, string $line, string $language ): int {
		if ( ! $spans || ! Parser::possible( $line ) || ! self::safe_brackets( $line ) ) {
			return 0;
		}
		$cursor = 0;
		$hits   = Parser::scan( $line, $language );
		foreach ( $hits as $hit ) {
			while ( isset( $spans[ $cursor ] ) ) {
				list( $id, $start, $text ) = $spans[ $cursor ];
				$end                       = $start + strlen( $text );
				if ( $hit['offset'] >= $end ) {
					++$cursor;
					continue;
				}
				if ( $hit['offset'] >= $start && $hit['offset'] + $hit['length'] <= $end ) {
					$hit['offset']         -= $start;
					$nodes[ $id ]         ??= array(
						'text' => $text,
						'hits' => array(),
					);
					$nodes[ $id ]['hits'][] = $hit;
				}
				break;
			}
		}
		return count( $hits );
	}
}
