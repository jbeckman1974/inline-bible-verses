<?php
/**
 * Presentation-only labels, independent of the edition's verse text.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\References;

/** Replace only the book span of a fully resolved citation. */
final class Labels {
	private const STYLES = array(
		'full'        => 0,
		'abbreviated' => 1,
		'short'       => 2,
	);

	/**
	 * Select the label without rewriting the source citation.
	 *
	 * @param array<string,mixed> $result A resolved internal candidate.
	 * @param string              $language Vocabulary used for the book name.
	 * @param string              $style Original, full, abbreviated or short.
	 */
	public static function format( array $result, string $language, string $style ): string {
		$original = $result['original'];
		if ( ! isset( self::STYLES[ $style ] ) || ! in_array( $result['status'], array( 'present', 'omitted' ), true ) ) {
			return $original;
		}
		$label = BookNames::labels( $language )[ $result['book'] ][ self::STYLES[ $style ] ] ?? null;
		if ( null === $label || '' === $label ) {
			return $original;
		}
		// A Chinese label may touch the chapter. Separate a replacement in Latin script.
		$rest = substr( $original, strlen( $result['name'] ) );
		$gap  = preg_match( '/^[0-9]/', $rest ) && ! preg_match( '/\p{Han}$/u', $label ) ? ' ' : '';
		return $label . $gap . $rest;
	}
}
