<?php
/**
 * One isolated WordPress passage table for each imported generation.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

/** Manage one revision in an isolated site-local table. */
final class PassageTable {
	/**
	 * Generated table identifier.
	 *
	 * @var string
	 */
	private string $name;
	/**
	 * Expected table comment.
	 *
	 * @var string
	 */
	private string $marker;
	/**
	 * Last sequence number of this writer.
	 *
	 * @var int
	 */
	private int $written = 0;

	/**
	 * Build the expected table identity.
	 *
	 * @param int    $slot Random registry slot.
	 * @param string $owner Ownership token.
	 * @throws PreflightFailure For invalid ownership credentials.
	 */
	public function __construct( int $slot, string $owner ) {
		$this->name = Registry::passage_table( $slot );
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $owner ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$this->marker = 'ibverses-v1-' . $owner;
	}

	/**
	 * Create the registered table without adopting an existing name.
	 *
	 * @throws PreflightFailure On collision or write failure.
	 */
	public function create(): void {
		global $wpdb;
		// A collision must fail. Never adopt a table we did not create.
		if ( null !== Registry::marker( $this->name ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$created = maybe_create_table(
			$this->name,
			$wpdb->prepare(
				'CREATE TABLE %i (
					seq int unsigned NOT NULL,
					book char(3) NOT NULL,
					chapter smallint unsigned NOT NULL,
					first_verse smallint unsigned NOT NULL,
					last_verse smallint unsigned NOT NULL,
					part tinyint unsigned NOT NULL,
					kind varchar(8) NOT NULL,
					plain_text mediumtext NOT NULL,
					marked_text mediumtext NOT NULL,
					PRIMARY KEY (seq),
					UNIQUE KEY passage (book,chapter,first_verse,part,kind)
				) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin COMMENT=%s',
				$this->name,
				$this->marker
			)
		);
		if ( ! $created || ! $this->confirm_owner() ) {
			throw new PreflightFailure( 'storage_failed' );
		}
	}

	/**
	 * Return false only for a missing table. Unknown ownership must stop removal.
	 *
	 * @throws PreflightFailure When a table belongs to someone else.
	 */
	public function confirm_owner(): bool {
		$marker = Registry::marker( $this->name );
		if ( null !== $marker && $marker !== $this->marker ) {
			throw new PreflightFailure( 'owner_mismatch' );
		}
		return null !== $marker;
	}

	/**
	 * Discard only the matching abandoned table.
	 *
	 * @throws PreflightFailure If an owned table cannot be removed.
	 */
	public function discard_pending(): void {
		global $wpdb;
		if ( ! $this->confirm_owner() ) {
			return;
		}
		if ( false === $wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $this->name ) ) || null !== Registry::marker( $this->name ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
	}

	/**
	 * Write one validated request at the last committed offset.
	 *
	 * @param iterable<array<int,int|string>> $records Normalized readings.
	 * @param int                             $offset Committed row count.
	 * @throws PreflightFailure If a partial batch cannot be replaced.
	 */
	public function stage( iterable $records, int $offset = 0 ): void {
		global $wpdb;
		$this->assert_owner();
		// A disconnected client can leave an unacknowledged tail. Only retry in a scratch table.
		if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE seq > %d', $this->name, $offset ) ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$this->written = $offset;
		$batch         = array();
		$bytes         = 0;
		foreach ( $records as $record ) {
			$line = EditionContent::encode( $record, true ) . "\n";
			if ( $batch && ( count( $batch ) >= 100 || $bytes + strlen( $line ) > 262144 ) ) {
				$this->insert( $batch );
				$batch = array();
				$bytes = 0;
			}
			$bytes  += strlen( $line );
			$batch[] = $record;
		}
		if ( $batch ) {
			$this->insert( $batch );
		}
	}

	/**
	 * Insert a batch with fixed placeholder types.
	 *
	 * @param list<array<int,int|string>> $batch Bounded, validated rows.
	 * @throws PreflightFailure If the write is incomplete.
	 */
	private function insert( array $batch ): void {
		global $wpdb;
		$args = array( $this->name );
		foreach ( $batch as $record ) {
			if ( 8 !== count( $record ) || array_values( $record ) !== $record ) {
				throw new PreflightFailure( 'storage_failed' );
			}
			$args[] = ++$this->written;
			array_push( $args, ...$record );
		}
		// One table identifier, then one sequence number and eight fields per row.
		// Keep the placeholder pattern literal and reject any mismatch before binding.
		if ( ! $batch || count( $batch ) > 100 || count( $args ) !== 1 + 9 * count( $batch ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (seq,book,chapter,first_verse,last_verse,part,kind,plain_text,marked_text) VALUES ' .
				implode( ',', array_fill( 0, count( $batch ), '(%d,%s,%d,%d,%d,%d,%s,%s,%s)' ) ),
				$args
			)
		);
		if ( count( $batch ) !== $written ) {
			throw new PreflightFailure( 'storage_failed' );
		}
	}

	/**
	 * Require the registered owner and storage engine.
	 *
	 * @throws PreflightFailure For a missing or changed table.
	 */
	private function assert_owner(): void {
		if ( Registry::marker( $this->name ) !== $this->marker ) {
			throw new PreflightFailure( 'copy_mismatch' );
		}
	}

	/**
	 * Prevent a heading from splitting a bridged verse.
	 *
	 * @throws PreflightFailure If an anchor would be lost during export.
	 */
	public function check_anchors(): void {
		global $wpdb;
		$this->assert_owner();
		$invalid = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM %i h JOIN %i v ON h.book = v.book AND h.chapter = v.chapter
				WHERE h.kind = 'heading' AND v.kind <> 'heading'
				AND v.first_verse < h.first_verse AND v.last_verse >= h.first_verse LIMIT 1",
				$this->name,
				$this->name
			)
		);
		if ( $invalid || $wpdb->last_error ) {
			throw new PreflightFailure( 'invalid_coverage' );
		}
	}

	/**
	 * Determine whether stored readings include pronunciation marks.
	 *
	 * @throws PreflightFailure When marked readings cannot be checked.
	 */
	public function pronunciation(): string {
		global $wpdb;
		$this->assert_owner();
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE marked_text <> '' LIMIT 1", $this->name ) );
		if ( $wpdb->last_error ) {
			throw new PreflightFailure( 'copy_mismatch' );
		}
		return $found ? 'marked' : 'literal';
	}

	/**
	 * Bound one export response by count and encoded size.
	 *
	 * @param int $offset Rows already received.
	 * @param int $total Registered row count.
	 * @return list<array<int,int|string>>
	 */
	public function page( int $offset, int $total ): array {
		$this->assert_owner();
		$rows  = array();
		$bytes = 0;
		foreach ( $this->stream( $offset, $total ) as $row ) {
			$rows[] = $row;
			$bytes += strlen( EditionContent::encode( $row, true ) );
			if ( count( $rows ) >= 500 || $bytes >= 262144 ) {
				break;
			}
		}
		return $rows;
	}

	/**
	 * Check contiguous sequence numbers in bounded pages.
	 *
	 * @param int  $position Last row already read.
	 * @param int  $total    Registered row count.
	 * @param bool $exact Require the final row to be the actual end of the table.
	 * @return \Generator<int,array<int,int|string>>
	 * @throws PreflightFailure When a stored sequence is incomplete.
	 */
	private function stream( int $position, int $total, bool $exact = false ): \Generator {
		global $wpdb;
		while ( $position < $total || $exact ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT seq,book,chapter,first_verse,last_verse,part,kind,plain_text,marked_text
					FROM %i WHERE seq >= %d ORDER BY seq LIMIT 50',
					$this->name,
					0 === $position ? 0 : $position + 1
				),
				ARRAY_N
			);
			if ( ! $wpdb->last_error && array() === $rows && $position === $total ) {
				return;
			}
			if ( ! $rows || $wpdb->last_error ) {
				throw new PreflightFailure( 'copy_mismatch' );
			}
			foreach ( $rows as $row ) {
				if ( ++$position !== (int) $row[0] || $position > $total ) {
					throw new PreflightFailure( 'copy_mismatch' );
				}
				yield array( $row[1], (int) $row[2], (int) $row[3], (int) $row[4], (int) $row[5], $row[6], $row[7], $row[8] );
			}
			if ( count( $rows ) < 50 && $position === $total ) {
				return;
			}
		}
	}

	/**
	 * Compare stored rows with the registered digest and count.
	 *
	 * @param array<string,mixed> $copy Expected row count and checksum.
	 * @throws PreflightFailure For any difference in the stored readings.
	 */
	public function verify( array $copy ): void {
		$this->assert_owner();
		if ( ! is_int( $copy['rows'] ) || $copy['rows'] < 1 ) {
			throw new PreflightFailure( 'copy_mismatch' );
		}
		$hash = hash_init( 'sha256' );
		foreach ( $this->stream( 0, $copy['rows'], true ) as $record ) {
			hash_update( $hash, EditionContent::encode( $record, true ) . "\n" );
		}
		if ( ! hash_equals( $copy['digest'], hash_final( $hash ) ) ) {
			throw new PreflightFailure( 'copy_mismatch' );
		}
	}
}
