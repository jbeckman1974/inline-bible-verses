<?php
/**
 * Validation of site-local edition records.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

/** Support both historic and current technical catalog records. */
final class EditionSource {
	public const MAX_BYTES = 67108864;
	public const MAX_GAPS  = 5000;
	private const LIMITS   = array(
		'books'             => 256,
		'chapters'          => 5000,
		'positions'         => 200000,
		'text_rows'         => 200000,
		'omitted_positions' => 200000,
		'headings'          => 20000,
	);

	/**
	 * Validate the operator's technical record before accepting a catalog entry.
	 *
	 * @param array<string, mixed> $record Operator catalog entry.
	 * @throws PreflightFailure When metadata is incomplete or outside the supported limits.
	 */
	public static function validate_approval( array $record ): void {
		$rules   = array(
			'translation_id' => '/^[a-z][a-z0-9-]{0,31}$/D',
			'language'       => '/^[a-z]{2,3}(?:-[a-z]{4})?(?:-[a-z]{2}|-[0-9]{3})?$/D',
			'edition_id'     => '/^[a-z0-9][a-z0-9-]{0,31}$/D',
			'code'           => '/^[A-Z][A-Z0-9-]{1,15}$/D',
			'versification'  => '/^[^\p{Cc}]{1,128}$/uD',
			'coverage'       => '/^(?:complete|partial)$/D',
			'sha256'         => '/^[a-f0-9]{64}$/D',
		);
		$version = $record['format_version'] ?? null;
		// Preserve the shape of old catalog records. Neither value controls access.
		if ( 1 === $version && array_key_exists( 'distribution', $record ) ) {
			$rules['distribution']  = '/^[^\p{Cc}]{1,64}$/uD';
			$rules['source_sha256'] = '/^[a-f0-9]{64}$/D';
		}
		foreach ( $rules as $field => $pattern ) {
			if ( ! is_string( $record[ $field ] ?? null ) || 1 !== preg_match( $pattern, $record[ $field ] ) ) {
				throw new PreflightFailure( 'invalid_approval' );
			}
		}
		$gaps = $record['gaps'] ?? array();
		if ( ! is_array( $gaps ) || count( $gaps ) > self::MAX_GAPS || array_values( $gaps ) !== $gaps ||
			count( $record ) !== count( $rules ) + 5 + (int) (bool) $gaps || ! in_array( $version, array( 1, 2 ), true ) ||
			! is_int( $record['revision'] ?? null ) || $record['revision'] < 1 || $record['revision'] > 2147483647 ||
			! is_int( $record['bytes'] ?? null ) || $record['bytes'] < 1 || $record['bytes'] > self::MAX_BYTES ||
			! is_array( $record['books'] ?? null ) || ! is_array( $record['counts'] ?? null ) ||
			count( $record['counts'] ) !== count( self::LIMITS ) ) {
			throw new PreflightFailure( 'invalid_approval' );
		}
		$counts = $record['counts'];
		foreach ( self::LIMITS as $name => $max ) {
			if ( ! is_int( $counts[ $name ] ?? null ) || $counts[ $name ] < 0 || $counts[ $name ] > $max ) {
				throw new PreflightFailure( 'invalid_approval' );
			}
		}
		if ( ! $record['books'] || count( $record['books'] ) !== $counts['books'] ) {
			throw new PreflightFailure( 'invalid_approval' );
		}
		$slots     = 0;
		$chapters  = 0;
		$positions = 0;
		foreach ( $record['books'] as $book => $limits ) {
			if ( ! is_string( $book ) || ! preg_match( '/^[A-Z0-9]{3}$/D', $book ) ||
				! is_array( $limits ) || ! $limits || ! end( $limits ) || count( $limits ) > 999 ) {
				throw new PreflightFailure( 'invalid_approval' );
			}
			$index = 0;
			foreach ( $limits as $key => $last ) {
				if ( $key !== $index++ || ! is_int( $last ) || $last < 0 || $last > 999 || ( 0 === $last && 1 === $version ) ) {
					throw new PreflightFailure( 'invalid_approval' );
				}
				$chapters  += (int) ( $last > 0 );
				$positions += $last;
			}
			$slots += $index;
		}
		if ( $slots > self::LIMITS['chapters'] || $positions > self::LIMITS['positions'] || ( $gaps && 2 !== $version ) ) {
			throw new PreflightFailure( 'invalid_approval' );
		}
		$previous = null;
		foreach ( $gaps as $gap ) {
			if ( ! is_array( $gap ) || count( $gap ) !== 4 || array_values( $gap ) !== $gap ) {
				throw new PreflightFailure( 'invalid_approval' );
			}
			list( $book, $chapter, $start, $end ) = $gap;
			if ( ! is_string( $book ) || ! is_int( $chapter ) || $chapter < 1 || ! is_int( $start ) ||
				! is_int( $end ) || $start < 1 || $end < $start || $end >= ( $record['books'][ $book ][ $chapter - 1 ] ?? 0 ) ||
				( $previous && array( $book, $chapter, $start ) <= $previous ) ) {
				throw new PreflightFailure( 'invalid_approval' );
			}
			$previous   = array( $book, $chapter, $end + 1 );
			$positions -= $end - $start + 1;
		}
		if ( $chapters !== $counts['chapters'] || $positions !== $counts['positions'] ) {
			throw new PreflightFailure( 'invalid_approval' );
		}
	}

	/**
	 * Test one chapter against the validated, sorted gaps. Explicit omissions have rows.
	 *
	 * @internal
	 * @param list<array{string,int,int,int}> $gaps Missing spans, sorted by book, chapter and start.
	 * @param string                          $book Book ID.
	 * @param int                             $chapter Chapter number.
	 * @param int                             $from First verse requested.
	 * @param int                             $to Last verse requested.
	 */
	public static function has_gap( array $gaps, string $book, int $chapter, int $from, int $to ): bool {
		// Find the final gap whose first position does not exceed the end of the request.
		$low    = 0;
		$high   = count( $gaps );
		$target = array( $book, $chapter, $to, 999 );
		while ( $low < $high ) {
			$mid = intdiv( $low + $high, 2 );
			if ( $gaps[ $mid ] <= $target ) {
				$low = $mid + 1;
			} else {
				$high = $mid;
			}
		}
		return $low > 0 && $book === $gaps[ $low - 1 ][0] && $chapter === $gaps[ $low - 1 ][1] && $from <= $gaps[ $low - 1 ][3];
	}
}
