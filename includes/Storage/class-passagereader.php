<?php
/**
 * Read overlapping rows using the selected, verified source.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

/** Read bounded ranges from an owned revision. */
final class PassageReader {
	/**
	 * Active table name.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Check ownership before cache use.
	 *
	 * @param array<string,mixed> $state Registry snapshot.
	 * @throws PreflightFailure When the active table is unavailable.
	 */
	public static function selected( array $state ): self {
		$id = $state['active']['id'];
		if ( Registry::TABLE_MODE !== $state['active']['mode'] || ! isset( $state['copies'][ $id ] ) ) {
			throw new PreflightFailure( 'unavailable' );
		}
		$copy          = $state['copies'][ $id ];
		$reader        = new self();
		$reader->table = Registry::passage_table( $copy['slot'] );
		if ( Registry::marker( $reader->table ) !== 'ibverses-v1-' . $copy['owner'] ) {
			throw new PreflightFailure( 'unavailable' );
		}
		return $reader;
	}

	/**
	 * Return only omitted positions for the local editor. No verse text or private data.
	 *
	 * @return list<array{string,int,int,int}>
	 * @throws PreflightFailure If the source fails or the omission limit is exceeded.
	 */
	public function omissions(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT book,chapter,first_verse,last_verse FROM %i WHERE kind='omitted' LIMIT 513", $this->table ),
			ARRAY_N
		);
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			throw new PreflightFailure( 'read_failed' );
		}
		if ( count( $rows ) > 512 ) {
			throw new PreflightFailure( 'too_large' );
		}
		$positions = array();
		foreach ( $rows as $row ) {
			$positions[] = array( (string) $row[0], (int) $row[1], (int) $row[2], (int) $row[3] );
		}
		return $positions;
	}

	/**
	 * Read verse rows in order, including partial overlaps.
	 *
	 * @param string $book Standard book code.
	 * @param int    $chapter Chapter number.
	 * @param int    $start First verse.
	 * @param int    $end Final verse.
	 * @return \Generator<int,array<int,mixed>>
	 * @throws PreflightFailure When a range query fails.
	 */
	public function rows( string $book, int $chapter, int $start, int $end ): \Generator {
		global $wpdb;
		// wpdb buffers a full result. Cap each fetch even for long split verses.
		$offset = 0;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT first_verse,last_verse,part,kind,plain_text,marked_text FROM %i
					WHERE book=%s AND chapter=%d AND first_verse<=%d AND last_verse>=%d AND kind<>'heading'
					ORDER BY first_verse,part LIMIT 32 OFFSET %d",
					$this->table,
					$book,
					$chapter,
					$end,
					$start,
					$offset
				),
				ARRAY_N
			);
			if ( $wpdb->last_error || ! is_array( $rows ) ) {
				throw new PreflightFailure( 'read_failed' );
			}
			yield from $rows;
			$received = count( $rows );
			$offset  += $received;
		} while ( 32 === $received && $offset <= 500 );
	}
}
