<?php
/**
 * Server-side constraints for normalized USFM and USJ readings.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

/** Do not trust book labels, limits or verse order supplied by a browser. */
final class TransferRows {
	/**
	 * Build a resumable job from the declared book boundaries.
	 *
	 * @param array<string,mixed> $request Parsed start request.
	 * @return array<string,mixed>
	 * @throws PreflightFailure When metadata fails validation.
	 */
	public static function begin( array $request ): array {
		$meta   = $request['meta'] ?? null;
		$books  = $request['books'] ?? null;
		$rows   = $request['rows'] ?? null;
		$digest = $request['digest'] ?? null;
		if ( array_key_exists( 'book_order', $request ) ) {
			$books = self::expand_books( $request['book_order'], $books );
		}
		if ( ! is_array( $meta ) || ! is_array( $books ) || ! $books || count( $books ) > 256 ||
			array_values( $books ) !== $books || ( $meta['books'] ?? null ) !== count( $books ) ||
			! is_string( $meta['title'] ?? null ) || ! in_array( $meta['pronunciation'] ?? null, array( 'literal', 'marked' ), true ) ||
			! is_int( $rows ) || $rows < 1 || $rows > 220000 || ! is_string( $digest ) || ! preg_match( '/^[a-f0-9]{64}$/D', $digest ) ) {
			throw new PreflightFailure( 'invalid_metadata' );
		}
		EditionContent::check_fields( $meta );
		$labels = array(
			'title' => $meta['title'],
			'names' => array(),
		);
		$mode   = $meta['pronunciation'];
		unset( $meta['books'], $meta['title'], $meta['pronunciation'] );
		ksort( $meta );
		$map       = array();
		$chapters  = 0;
		$positions = 0;
		foreach ( $books as $book ) {
			if ( ! is_array( $book ) || count( $book ) !== 4 || ! is_string( $book['book'] ?? null ) ||
				! preg_match( '/^(?![0-9]{3}$)[A-Z0-9]{3}$/D', $book['book'] ) || isset( $map[ $book['book'] ] ) ||
				! is_string( $book['full_name'] ?? null ) || ! is_string( $book['short_name'] ?? null ) ||
				! is_array( $book['chapters'] ?? null ) ) {
				throw new PreflightFailure( 'invalid_metadata' );
			}
			EditionContent::check_fields( $book );
			$labels['names'][ $book['book'] ] = array( $book['full_name'], $book['short_name'] );
			$map[ $book['book'] ]             = $book['chapters'];
			if ( ! $book['chapters'] || ! end( $book['chapters'] ) ) {
				throw new PreflightFailure( 'invalid_coverage' );
			}
			foreach ( $book['chapters'] as $limit ) {
				if ( ! is_int( $limit ) || $limit < 0 || $limit > 999 ) {
					throw new PreflightFailure( 'invalid_coverage' );
				}
				$chapters  += (int) ( $limit > 0 );
				$positions += $limit;
			}
		}
		$counts = array(
			'books'             => count( $books ),
			'chapters'          => $chapters,
			'positions'         => $positions,
			'text_rows'         => 0,
			'omitted_positions' => 0,
			'headings'          => 0,
		);
		if ( count( $meta ) !== 7 ) {
			throw new PreflightFailure( 'invalid_metadata' );
		}
		$record = array(
			'format_version' => 2,
			'sha256'         => hash( 'sha256', EditionContent::encode( array( $meta, $map, $labels, $mode, $digest, $rows ) ) ),
			'bytes'          => 1,
			'books'          => $map,
			'counts'         => $counts,
		) + $meta;
		EditionSource::validate_approval( $record );
		return array(
			'record'        => $record,
			'labels'        => $labels,
			'pronunciation' => $mode,
			'rows'          => $rows,
			'digest'        => $digest,
			'offset'        => 0,
			'bytes'         => 0,
			'remaining'     => $positions,
			'cursor'        => null,
			'part'          => 0,
			'last'          => 0,
			'heading'       => null,
		);
	}

	/**
	 * Restore the ordered book list before the shared checks and job fingerprint.
	 *
	 * @param mixed $order Space-separated book codes.
	 * @param mixed $books Labels and comma-separated chapter limits by book code.
	 * @return list<array<string,mixed>>
	 * @throws PreflightFailure For inconsistent books or malformed chapter limits.
	 */
	private static function expand_books( mixed $order, mixed $books ): array {
		if ( ! is_string( $order ) || strlen( $order ) > 1023 || ! is_array( $books ) || count( $books ) > 256 ) {
			throw new PreflightFailure( 'invalid_metadata' );
		}
		$codes = explode( ' ', $order );
		if ( count( $codes ) !== count( $books ) ) {
			throw new PreflightFailure( 'invalid_metadata' );
		}
		$list  = array();
		$total = 0;
		foreach ( $codes as $code ) {
			$book = $books[ $code ] ?? null;
			unset( $books[ $code ] );
			if ( ! preg_match( '/^(?![0-9]{3}$)[A-Z0-9]{3}$/D', $code ) || ! is_array( $book ) || count( $book ) !== 3 ||
				! is_string( $book['full_name'] ?? null ) || ! is_string( $book['short_name'] ?? null ) ) {
				throw new PreflightFailure( 'invalid_metadata' );
			}
			$limits = $book['chapters'] ?? null;
			if ( ! is_string( $limits ) || strlen( $limits ) > 3995 ) {
				throw new PreflightFailure( 'invalid_coverage' );
			}
			$chapters = explode( ',', $limits );
			$total   += count( $chapters );
			if ( count( $chapters ) > 999 || $total > 5000 ) {
				throw new PreflightFailure( 'invalid_coverage' );
			}
			foreach ( $chapters as $limit ) {
				if ( ! preg_match( '/^(?:0|[1-9][0-9]{0,2})$/D', $limit ) ) {
					throw new PreflightFailure( 'invalid_coverage' );
				}
			}
			$book['book']     = $code;
			$book['chapters'] = array_map( 'intval', $chapters );
			$list[]           = $book;
		}
		return $list;
	}

	/**
	 * One column per supported marker keeps even 256 books below common request field limits.
	 * Blank cells mean the source omitted that marker. Neither headings nor comments are names.
	 *
	 * @param mixed                              $columns Browser data in declared book order.
	 * @param array<string,array{string,string}> $labels Original pairs used for the edition identity.
	 * @return array<string,array<string,string>>
	 * @throws PreflightFailure For invalid fields, lengths or a different identity.
	 */
	public static function source_names( mixed $columns, array $labels ): array {
		$markers = array( 'h', 'toc1', 'toc2', 'toc3', 'toca1', 'toca2', 'toca3', 'mt', 'mt1' );
		if ( ! is_array( $columns ) || array_diff_key( $columns, array_flip( $markers ) ) || ! $labels || count( $labels ) > 256 ) {
			throw new PreflightFailure( 'invalid_metadata' );
		}
		$books = array_keys( $labels );
		$names = array_fill_keys( $books, array() );
		$bytes = 0;
		foreach ( $markers as $marker ) {
			if ( ! array_key_exists( $marker, $columns ) ) {
				continue;
			}
			$column = $columns[ $marker ];
			if ( ! is_string( $column ) ) {
				throw new PreflightFailure( 'invalid_metadata' );
			}
			$bytes += strlen( $column );
			if ( $bytes > 262144 ) {
				throw new PreflightFailure( 'file_limit' );
			}
			$values = explode( "\n", $column, count( $books ) + 1 );
			if ( count( $values ) !== count( $books ) ) {
				throw new PreflightFailure( 'invalid_metadata' );
			}
			foreach ( $values as $index => $value ) {
				if ( '' === $value ) {
					continue;
				}
				EditionContent::check_fields( array( 'title' => $value ) );
				if ( 0 !== preg_match( '/(?:^\s|\s$|[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\p{Zl}\p{Zp}])/uD', $value ) ) {
					throw new PreflightFailure( 'invalid_text' );
				}
				$names[ $books[ $index ] ][ $marker ] = $value;
			}
		}
		foreach ( $names as $book => $fields ) {
			$full  = $fields['toc1'] ?? $fields['h'] ?? $fields['mt1'] ?? $fields['mt'] ?? $book;
			$short = $fields['toc2'] ?? $fields['toc3'] ?? $book;
			$pair  = array(
				preg_match_all( '/./us', $full ) <= 128 ? $full : $book,
				preg_match_all( '/./us', $short ) <= 32 ? $short : $book,
			);
			if ( $labels[ $book ] !== $pair ) {
				throw new PreflightFailure( 'invalid_metadata' );
			}
		}
		return $names;
	}

	/**
	 * Resume exactly at the previous confirmed position.
	 *
	 * @param array<string,mixed> $job Pending transfer.
	 * @param mixed               $rows Untrusted batch.
	 * @throws PreflightFailure For oversized, malformed or out-of-order records.
	 */
	public static function append( array &$job, mixed $rows ): void {
		if ( ! is_array( $rows ) || ! $rows || count( $rows ) > 500 || array_values( $rows ) !== $rows ||
			$job['offset'] + count( $rows ) > $job['rows'] ) {
			throw new PreflightFailure( 'file_limit' );
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || count( $row ) !== 8 || array_values( $row ) !== $row ) {
				throw new PreflightFailure( 'invalid_format' );
			}
			list( $book, $chapter, $first, $last, $part, $status, $plain, $marked ) = $row;
			if ( ! is_string( $book ) || ! is_int( $chapter ) || $chapter < 1 || ! is_int( $first ) || $first < 1 ||
				! is_int( $last ) || ! is_int( $part ) || ! is_string( $plain ) || ! is_string( $marked ) ||
				empty( $job['record']['books'][ $book ][ $chapter - 1 ] ) ) {
				throw new PreflightFailure( 'invalid_coverage' );
			}
			$limit         = $job['record']['books'][ $book ][ $chapter - 1 ];
			$job['bytes'] += strlen( EditionContent::encode( $row, true ) ) + 1;
			if ( $job['bytes'] > EditionSource::MAX_BYTES ) {
				throw new PreflightFailure( 'file_limit' );
			}
			++$job['offset'];
			if ( 'heading' === $status ) {
				$key = array( $book, $chapter, $first );
				$old = $job['heading'];
				if ( $job['remaining'] || 1 === $job['part'] || $first > $limit + 1 || $last !== $first ||
					( isset( $job['record']['gaps'] ) && EditionSource::has_gap( $job['record']['gaps'], $book, $chapter, $first, $first ) ) ||
					'' !== $marked || ( null !== $old && $key < $old[0] ) ||
					( $old && $key === $old[0] ? $old[1] + 1 : 1 ) !== $part || $part > 99 ||
					++$job['record']['counts']['headings'] > 20000 ) {
					throw new PreflightFailure( 'invalid_coverage' );
				}
				EditionContent::check_fields( array( 'plain_text' => $plain ) );
				$job['heading'] = array( $key, $part );
				continue;
			}
			if ( $job['heading'] || $last > $limit || $part > 26 || ! in_array( $status, array( 'text', 'omitted' ), true ) ||
				( 'literal' === $job['pronunciation'] && '' !== $marked ) ||
				( 'marked' === $job['pronunciation'] && preg_match( '/[·ʹ]/u', $plain ) ) ) {
				throw new PreflightFailure( 'invalid_coverage' );
			}
			$verse = array(
				'first_verse' => $first,
				'last_verse'  => $last,
				'part'        => $part,
				'status'      => $status,
				'plain_text'  => '' === $plain ? null : $plain,
				'marked_text' => '' === $marked ? null : $marked,
			);
			EditionContent::check_fields( $verse );
			EditionContent::check_verse( $verse );
			$key = array( $book, $chapter );
			if ( $key !== $job['cursor'] ) {
				if ( 1 === $job['part'] || ( null !== $job['cursor'] && $key <= $job['cursor'] ) ) {
					throw new PreflightFailure( 'invalid_coverage' );
				}
				$job['cursor'] = $key;
				$job['part']   = 0;
				$job['last']   = 0;
			}
			if ( $part > 1 ) {
				if ( $first !== $job['last'] || $part !== $job['part'] + 1 ) {
					throw new PreflightFailure( 'invalid_coverage' );
				}
			} else {
				if ( 1 === $job['part'] || $first <= $job['last'] ) {
					throw new PreflightFailure( 'invalid_coverage' );
				}
				// Record skipped numbers separately. Only an explicit empty marker is an omission.
				if ( $first > $job['last'] + 1 ) {
					if ( count( $job['record']['gaps'] ?? array() ) >= EditionSource::MAX_GAPS ) {
						throw new PreflightFailure( 'file_limit' );
					}
					$job['record']['gaps'][]               = array( $book, $chapter, $job['last'] + 1, $first - 1 );
					$job['record']['counts']['positions'] -= $first - $job['last'] - 1;
				}
				// Any absent declared final verse or whole nonzero chapter keeps remaining positive.
				$job['remaining'] -= $last - $job['last'];
			}
			if ( $last > $first ) {
				$job['bridged'] = true;
			}
			$job['last'] = $last;
			$job['part'] = $part;
			if ( 'omitted' === $status ) {
				$job['record']['counts']['omitted_positions'] += $last - $first + 1;
			} elseif ( ++$job['record']['counts']['text_rows'] > 200000 ) {
				throw new PreflightFailure( 'file_limit' );
			}
		}
	}
}
