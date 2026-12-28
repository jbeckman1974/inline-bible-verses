<?php
/**
 * Operator-approved local editions and checked site imports.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

/** Resolve stored identities after site policy has been applied. */
final class Catalog {
	/**
	 * Return the language-specific edition key.
	 *
	 * @param array<string, mixed> $entry Verified catalog entry.
	 */
	public static function key( array $entry ): string {
		return $entry['translation_id'] . '.' . $entry['language'] . '.' . $entry['edition_id'];
	}

	/**
	 * Return site imports and operator-provided editions after applying site policy.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function entries(): array {
		return self::with_uploads( self::uploads() );
	}

	/**
	 * Read site-managed import records keyed by the file digest.
	 *
	 * @return array<string,array<string,mixed>>
	 * @throws PreflightFailure If the stored collection is invalid or too large.
	 */
	public static function uploads(): array {
		$files = get_option( 'ibverses_files_v1', array() );
		if ( ! is_array( $files ) || count( $files ) > 500 ) {
			throw new PreflightFailure( 'invalid_approval' );
		}
		foreach ( $files as $hash => $file ) {
			if ( ! is_array( $file ) || ( $file['sha256'] ?? null ) !== $hash || isset( $file['exchange'] ) ) {
				throw new PreflightFailure( 'invalid_approval' );
			}
		}
		return $files;
	}

	/**
	 * Try the proposed catalog before committing it. Site policy can still revoke an entry.
	 *
	 * @param array<string,array<string,mixed>> $files Imported technical metadata indexed by file digest.
	 * @return array<string,array<string,mixed>>
	 * @throws PreflightFailure If an entry is malformed or a revision conflicts.
	 */
	public static function with_uploads( array $files ): array {
		/**
		 * Supply independently approved edition records from trusted site configuration.
		 *
		 * @param array $records List of checked edition records.
		 */
		return self::index( apply_filters( 'ibverses_approved_editions', array_values( $files ) ) );
	}

	/**
	 * Validate the output of site filters before indexing it for reads.
	 *
	 * @param mixed $records A filter can return a value of any type.
	 * @return array<string,array<string,mixed>>
	 * @throws PreflightFailure When records are invalid or ambiguous.
	 */
	private static function index( mixed $records ): array {
		if ( ! is_array( $records ) || count( $records ) > 500 ) {
			throw new PreflightFailure( 'invalid_approval' );
		}
		$entries = array();
		$seen    = array();
		foreach ( $records as $record ) {
			if ( ! is_array( $record ) ) {
				throw new PreflightFailure( 'invalid_approval' );
			}
			$approval = $record;
			unset( $approval['exchange'] );
			EditionSource::validate_approval( $approval );
			if ( array_key_exists( 'exchange', $record ) ) {
				self::exchange_approval( $record );
			}
			$revision = self::key( $record ) . '.r' . $record['revision'];
			if ( isset( $seen[ $revision ] ) ) {
				throw new PreflightFailure( 'invalid_approval' );
			}
			$seen[ $revision ] = true;
			// Reordering fields must not change identity. Include the approved companion.
			ksort( $record );
			ksort( $record['counts'] );
			if ( isset( $record['exchange'] ) ) {
				ksort( $record['exchange'] );
			}
			// Preserve existing registry IDs, then discard legacy metadata.
			$id = hash( 'sha256', EditionContent::encode( $record ) );
			unset( $record['source_sha256'], $record['distribution'] );
			$entries[ $id ] = $record;
		}
		return $entries;
	}

	/**
	 * Validate historic companion metadata used only to recover the original catalog ID.
	 *
	 * @param array<string,mixed> $record Catalog record.
	 * @return array<string,mixed>
	 * @throws PreflightFailure For malformed legacy metadata.
	 */
	private static function exchange_approval( array $record ): array {
		$extra = $record['exchange'] ?? null;
		if ( ! is_array( $extra ) || count( $extra ) !== 2 || ! isset( $extra['bytes'], $extra['sha256'] ) ) {
			throw new PreflightFailure( 'invalid_exchange' );
		}
		unset( $record['exchange'] );
		$approval = $extra + $record;
		EditionSource::validate_approval( $approval );
		return $approval;
	}
}
