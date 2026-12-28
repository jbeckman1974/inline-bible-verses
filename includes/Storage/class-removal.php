<?php
/**
 * Remove explicitly selected imports while preserving external sources and other editions.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

use InlineBibleVerses\Settings;
use InlineBibleVerses\Vocabulary;

/** The caller holds the same site lock used for uploads, settings and selection. */
final class Removal {
	/**
	 * Prune only the exact empty records left by completed legacy deletions.
	 * A paused transfer or a lock conflict defers the upgrade to a later visit.
	 */
	public static function upgrade(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		global $wpdb;
		$previous = $wpdb->suppress_errors();
		try {
			return ( new Registry( '@upload' ) )->exclusive(
				static function ( array $site ): bool {
					Vocabulary::invalidate();
					Vocabulary::rebuild();
					if ( null !== $site['pending'] ) {
						return false;
					}
					$files    = Catalog::uploads();
					$settings = Settings::read();
					$keep     = array_fill_keys( array_values( $settings['bindings'] ), true );

					$keep[ $settings['default'] ] = true;
					// Include uploads hidden by site filters as well as external entries.
					foreach ( array_merge( $files, Catalog::with_uploads( $files ) ) as $entry ) {
						$keep[ Catalog::key( $entry ) ] = true;
					}
					foreach ( Registry::keys() as $key ) {
						if ( ! isset( $keep[ $key ] ) && preg_match( '/^[a-z][a-z0-9-]{0,31}\.[a-z]{2,3}(?:-[a-z]{4})?(?:-[a-z]{2}|-[0-9]{3})?\.[a-z0-9][a-z0-9-]{0,31}$/D', $key ) ) {
							self::prune( $key );
						}
					}
					Vocabulary::prune();
					return true;
				}
			);
		} catch ( \Throwable $failure ) {
			return false;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Recheck every field under lock. Unknown state may be needed for recovery.
	 *
	 * @param string $key Unlisted edition identifier.
	 */
	private static function prune( string $key ): void {
		$registry = new Registry( $key );
		$registry->exclusive(
			static function ( array $state ) use ( $registry ): void {
				$generation = $state['generation'] ?? null;
				if ( ! is_int( $generation ) || $generation < 1 ) {
					return;
				}
				ksort( $state );
				$empty = array(
					'active'     => null,
					'copies'     => array(),
					'generation' => $generation,
					'pending'    => null,
					'previous'   => null,
					'revisions'  => array(),
				);
				if ( $state === $empty ) {
					$registry->forget( $generation );
				}
			}
		);
	}

	/**
	 * Resolve the target against a freshly authenticated snapshot.
	 *
	 * @param Inventory $inventory Current site.
	 * @param string    $target    Representative revision ID or exact language.
	 * @param bool      $language  Whether to include every edition in that language.
	 * @return list<string>
	 * @throws PreflightFailure On an unknown target.
	 */
	private static function keys( Inventory $inventory, string $target, bool $language ): array {
		if ( $language && isset( $inventory->groups[ $target ] ) ) {
			if ( isset( $inventory->hidden[ $target ] ) ) {
				throw new PreflightFailure( 'incomplete' );
			}
			return array_keys( $inventory->groups[ $target ] );
		}
		if ( ! $language && isset( $inventory->entries[ $target ] ) ) {
			$entry = $inventory->entries[ $target ];
			$key   = Catalog::key( $entry );
			if ( ( $inventory->groups[ $entry['language'] ][ $key ] ?? null ) === $target ) {
				return array( $key );
			}
		}
		throw new PreflightFailure( 'denied' );
	}

	/**
	 * Check the whole group before touching the first table. MySQL DDL commits independently.
	 *
	 * @param Inventory $inventory Current site.
	 * @param string    $target    Revision ID or language.
	 * @param bool      $language  Delete the exact language group.
	 * @throws PreflightFailure On a hidden copy, unsafe settings or an interrupted operation.
	 */
	public static function run( Inventory $inventory, string $target, bool $language ): string {
		$keys    = self::keys( $inventory, $target, $language );
		$pending = ( new Registry( '@upload' ) )->read()['pending']['record'] ?? null;
		if ( $pending && ( ( $language && $pending['language'] === $target ) || in_array( Catalog::key( $pending ), $keys, true ) ) ) {
			throw new PreflightFailure( 'pending' );
		}
		$files = Catalog::uploads();
		$keep  = $files;
		foreach ( $inventory->entries as $record ) {
			if ( in_array( Catalog::key( $record ), $keys, true ) ) {
				unset( $keep[ $record['sha256'] ] );
			}
		}
		Catalog::with_uploads( $keep );
		$tables = array();
		$slots  = array();
		foreach ( $keys as $key ) {
			$state = $inventory->states[ $key ];
			foreach ( $state['copies'] as $id => $copy ) {
				if ( ! isset( $inventory->items[ $id ] ) || Catalog::key( $inventory->entries[ $id ] ) !== $key ) {
					throw new PreflightFailure( 'incomplete' );
				}
			}
			$copies = $state['copies'];
			if ( $state['pending'] ) {
				$copies[] = $state['pending'];
			}
			$tables[ $key ] = array();
			foreach ( $copies as $copy ) {
				if ( isset( $slots[ $copy['slot'] ] ) ) {
					throw new PreflightFailure( 'owner_mismatch' );
				}
				$slots[ $copy['slot'] ] = true;
				$table                  = new PassageTable( $copy['slot'], $copy['owner'] );
				$table->confirm_owner();
				$tables[ $key ][] = $table;
			}
		}
		// No reader settings change until every table in the requested scope has passed preflight.
		Vocabulary::invalidate();
		if ( ! Settings::detach_editions( $keys ) ) {
			throw new PreflightFailure( 'detach_failed' );
		}
		try {
			foreach ( $keys as $key ) {
				self::retire( $key, $inventory->states[ $key ], $tables[ $key ] );
			}
			Vocabulary::prune();
			if ( $files !== $keep && ! update_option( 'ibverses_files_v1', $keep, false ) ) {
				throw new PreflightFailure( 'removal_pending' );
			}
		} catch ( \Throwable $failure ) {
			throw new PreflightFailure( 'removal_pending' );
		} finally {
			Vocabulary::rebuild();
			do_action( 'ibverses_source_changed' );
		}
		return 'removed';
	}

	/**
	 * Retain the ownership records across interruption. Never re-enable a partially dropped set.
	 *
	 * @param string                  $key      Exact edition.
	 * @param array<string,mixed>     $expected Snapshot before retirement.
	 * @param array<int,PassageTable> $tables   Checked owned tables.
	 */
	private static function retire( string $key, array $expected, array $tables ): void {
		$registry = new Registry( $key );
		$registry->exclusive(
			static function ( array $state ) use ( $registry, $expected, $tables ) {
				if ( $state !== $expected ) {
					throw new PreflightFailure( 'busy' );
				}
				$state['retiring'] = true;
				$state['active']   = null;
				$state['previous'] = null;
				++$state['generation'];
				$registry->save( $state );
				foreach ( $tables as $table ) {
					$table->confirm_owner();
					$table->discard_pending();
				}
				$registry->forget( $state['generation'] );
				return 'retired';
			}
		);
	}
}
