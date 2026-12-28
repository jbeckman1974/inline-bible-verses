<?php
/**
 * Render one eligible article using one bounded public resolver.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Content;

use InlineBibleVerses\References\Labels;
use InlineBibleVerses\References\Resolver;

/** Request-local passage output for the main post filter. */
final class Article {
	/**
	 * Return the original HTML on any storage or processing failure.
	 *
	 * @param string $html Rendered main post body.
	 */
	public static function render( string $html ): string {
		global $wpdb;
		$previous = $wpdb->suppress_errors();
		try {
			$options = apply_filters( 'ibverses_reference_settings', array() );
			if ( ! is_array( $options ) || ( empty( $options['default'] ) && empty( $options['bindings'] ) ) ) {
				return $html;
			}
			$language = $options['language'] ?? 'en';
			$style    = $options['label'] ?? 'original';
			$length   = $options['length'] ?? 3;
			$length   = is_int( $length ) && $length >= 1 && $length <= 10 ? $length : 3;
			$batch    = new Resolver( $options, true );
			$output   = TextNodes::rewrite(
				$html,
				$language,
				static function ( array $candidate ) use ( $batch, $language, $style, $length ): string {
					$result = $candidate + $batch->resolve( $candidate );
					if ( ! in_array( $result['status'], array( 'present', 'omitted' ), true ) ) {
						return '';
					}
					return self::preview( Labels::format( $result, $language, $style ), $result, $length );
				},
				array( $batch, 'plan' )
			);
			if ( $output === $html || ! $batch->current() ) {
				return $html;
			}
			Appearance::enqueue( $options['appearance'] ?? array() );
			return $output;
		} catch ( \Throwable $failure ) {
			return $html;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Keep all passage text in the native popover. Only the enhanced reader
	 * collapses longer passages, so a missing script cannot hide the ending.
	 *
	 * @param string              $label Formatted reference with its original suffix.
	 * @param array<string,mixed> $result Resolved passage.
	 * @param int                 $length Initial number of reading entries.
	 * @param bool                $sample Show a fixed sample in the settings panel.
	 */
	public static function preview( string $label, array $result, int $length, bool $sample = false ): string {
		$id    = esc_attr( wp_unique_id( 'ibverses-passage-' ) );
		$title = '' === $result['code'] ? $label : rtrim( explode( '(', $label, 2 )[0] );
		$code  = '' === $result['code'] ? $result['edition_code'] : $result['code'];
		$name  = TextNodes::text( '' === $result['code'] ? $label . ' · ' . $code : $label );
		$html  = '<span class="ibverses-ref">';
		if ( $sample ) {
			$html .= '<span class="ibverses-passage ibverses-sample" role="group" aria-labelledby="' . $id . '-title">';
		} else {
			$html .= '<button type="button" class="ibverses-cite" aria-haspopup="dialog" aria-label="' . $name
				. '" aria-controls="' . $id . '" popovertarget="' . $id . '">' . TextNodes::text( $label ) . '</button>'
				. '<span class="ibverses-passage" popover="auto" role="dialog" aria-labelledby="' . $id . '-title" id="' . $id . '">';
		}
		$html .= '<span class="ibverses-head"><strong id="' . $id . '-title">' . TextNodes::text( $title )
			. ' <span class="ibverses-version">' . TextNodes::text( $code ) . '</span></strong> ';
		if ( ! $sample ) {
			$html .= '<button class="ibverses-close" type="button" popovertarget="' . $id . '" popovertargetaction="hide">'
				. esc_html__( 'Close', 'inline-bible-verses' ) . '</button>';
		}
		$html .= '</span> ';
		// Combine verse parts before deciding where to offer expansion.
		$rows = array();
		foreach ( $result['rows'] as $row ) {
			if ( $row['part'] > 1 ) {
				$rows[ count( $rows ) - 1 ]['text'] .= ' ' . $row['text'];
			} else {
				$rows[] = $row;
			}
		}
		$long = count( $rows ) > $length;
		if ( $long ) {
			$html .= '<button type="button" class="ibverses-expand" hidden aria-controls="' . $id . '-more" aria-expanded="false">'
				. '<span>' . esc_html__( 'Read full passage', 'inline-bible-verses' ) . '</span>'
				. '<span hidden>' . esc_html__( 'Show less', 'inline-bible-verses' ) . '</span></button> ';
		}
		$html   .= '<span class="ibverses-reading" tabindex="0" role="region" aria-labelledby="' . $id . '-title">';
		$chapter = null;
		foreach ( $rows as $index => $row ) {
			if ( $long && $length === $index ) {
				$html .= '<span class="ibverses-more" id="' . $id . '-more">';
			}
			if ( $row['chapter'] !== $chapter ) {
				$chapter = $row['chapter'];
				/* translators: %d: chapter number in a scripture passage. */
				$html .= '<span class="ibverses-chapter">' . esc_html( sprintf( __( 'Chapter %d', 'inline-bible-verses' ), $chapter ) ) . '</span> ';
			}
			$number = (string) $row['first'];
			if ( $row['last'] !== $row['first'] ) {
				$number .= '–' . $row['last'];
			}
			$html .= '<span class="ibverses-verse"><b>' . TextNodes::text( $number ) . '</b> ';
			if ( 'omitted' === $row['status'] ) {
				$html .= '<em>' . esc_html__( 'Omitted in this edition.', 'inline-bible-verses' ) . '</em>';
			} else {
				$html .= '<span dir="auto" lang="' . esc_attr( $result['language'] ) . '">' . TextNodes::text( $row['text'] ) . '</span>';
			}
			$html .= '</span> ';
		}
		return $html . ( $long ? '</span>' : '' ) . '</span></span></span>';
	}
}
