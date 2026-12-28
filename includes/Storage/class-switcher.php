<?php
/**
 * Validate a candidate and replace a single active pointer. Retain the previous source.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

use InlineBibleVerses\Settings;
use InlineBibleVerses\Vocabulary;

/** Select only complete, verified WordPress copies. */
final class Switcher {
	/**
	 * Keep all stored revisions available for export or explicit reactivation.
	 * The caller holds the site lock, the same as for selection and removal.
	 *
	 * @param string              $id Active revision.
	 * @param array<string,mixed> $record Selected entry.
	 * @param int                 $expected Observed generation.
	 * @throws PreflightFailure On a stale form or failed reader change.
	 */
	public static function deactivate( string $id, array $record, int $expected ): string {
		$key      = Catalog::key( $record );
		$registry = new Registry( $key );
		$registry->exclusive(
			static function ( array $state ) use ( $registry, $expected, $id, $key ): void {
				if ( ! empty( $state['retiring'] ) || $expected !== $state['generation'] ) {
					throw new PreflightFailure( 'busy' );
				}
				if ( ( $state['active']['id'] ?? null ) !== $id || Registry::TABLE_MODE !== ( $state['active']['mode'] ?? null ) || ! isset( $state['copies'][ $id ] ) ) {
					throw new PreflightFailure( 'unavailable' );
				}
				Vocabulary::invalidate();
				$state['active']   = null;
				$state['previous'] = null;
				++$state['generation'];
				$saved = Settings::detach_editions(
					array( $key ),
					static function () use ( $registry, $state ): void {
						$registry->save( $state );
					}
				);
				if ( ! $saved ) {
					throw new PreflightFailure( 'detach_failed' );
				}
			}
		);
		Vocabulary::rebuild();
		do_action( 'ibverses_source_changed' );
		return 'inactive';
	}

	/**
	 * Change the active revision without rewriting passages.
	 *
	 * @param string              $id Catalog ID.
	 * @param array<string,mixed> $record Selected entry.
	 * @param string              $mode WordPress copy or previous pointer.
	 * @param int                 $expected Observed generation.
	 * @throws PreflightFailure When the selection is stale or unavailable.
	 */
	public static function select( string $id, array $record, string $mode, int $expected ): string {
		$key      = Catalog::key( $record );
		$registry = new Registry( $key );
		$changed  = false;
		$result   = $registry->exclusive(
			static function ( array $state ) use ( $registry, $expected, $mode, $id, $record, $key, &$changed ) {
				if ( ! empty( $state['retiring'] ) ) {
					throw new PreflightFailure( 'removal_pending' );
				}
				if ( $expected !== $state['generation'] ) {
					throw new PreflightFailure( 'busy' );
				}
				$target = array(
					'id'   => $id,
					'mode' => $mode,
				);
				if ( 'previous' === $mode ) {
					if ( ( $state['active']['id'] ?? null ) !== $id || ! $state['previous'] ) {
						throw new PreflightFailure( 'unavailable' );
					}
					$target = $state['previous'];
					$id     = $target['id'];
					$record = Catalog::entries()[ $id ] ?? null;
					if ( ! $record || Catalog::key( $record ) !== $key ) {
						throw new PreflightFailure( 'unavailable' );
					}
				}
				if ( Settings::code_conflict( Settings::read(), $record ) ) {
					throw new PreflightFailure( 'code_conflict' );
				}
				$revision = $record['revision'];
				if ( isset( $state['revisions'][ $revision ] ) && $id !== $state['revisions'][ $revision ] ) {
					throw new PreflightFailure( 'revision_conflict' );
				}
				if ( Registry::TABLE_MODE === $target['mode'] && isset( $state['copies'][ $id ] ) ) {
					$copy = $state['copies'][ $id ];
					( new PassageTable( $copy['slot'], $copy['owner'] ) )->verify( $copy );
				} else {
					throw new PreflightFailure( 'unavailable' );
				}
				if ( $target === $state['active'] ) {
					return 'selected';
				}
				Vocabulary::invalidate();
				$state['revisions'][ $revision ] = $id;
				$state['previous']               = $state['active'];
				$state['active']                 = $target;
				++$state['generation'];
				$registry->save( $state );
				$changed = true;
				return 'selected';
			}
		);
		if ( $changed ) {
			Vocabulary::rebuild();
			// Notify page caches only after releasing the source lock.
			do_action( 'ibverses_source_changed' );
		}
		return $result;
	}
}
