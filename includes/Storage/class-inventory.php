<?php
/**
 * A snapshot of the current site's managed revisions for an administrator.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

use InlineBibleVerses\Settings;

/** Resolve every action through the catalog. Form fields never name a table or a file. */
final class Inventory {
	/**
	 * Authorized revisions.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public array $entries;

	/**
	 * Site registry rows by edition key.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	public array $states = array();

	/**
	 * Matched catalog records and stored revisions.
	 *
	 * @var array<string,array{record:array<string,mixed>,copy:array<string,mixed>}>
	 */
	public array $items = array();

	/**
	 * One representative ID per edition, grouped by exact language tag.
	 *
	 * @var array<string,array<string,string>>
	 */
	public array $groups = array();

	/**
	 * Language tags with stored copies outside the current operator catalog.
	 *
	 * @var array<string,bool>
	 */
	public array $hidden = array();

	/**
	 * Some imported copies cannot currently be included.
	 *
	 * @var bool
	 */
	public bool $incomplete = false;

	/**
	 * Fingerprint of the visible catalog and registry state.
	 *
	 * @var string
	 */
	public string $stamp;

	/**
	 * Bind management confirmation to the assignments shown when the library opened.
	 *
	 * @var string
	 */
	public string $management_stamp;

	/** Check the physical inventory on the library screen, never on reader requests. */
	public function check_storage(): void {
		$untracked = Registry::suspected_slots();
		foreach ( $this->items as $item ) {
			unset( $untracked[ $item['copy']['slot'] ] );
		}
		$job = ( new Registry( '@upload' ) )->read()['pending'];
		if ( $job ) {
			unset( $untracked[ $job['slot'] ] );
		}
		if ( $untracked ) {
			$this->incomplete = true;
		}
	}

	/** Include staged and previous revisions. Never export an unlisted copy. */
	public function __construct() {
		$this->entries = Catalog::entries();
		$keys          = Registry::keys();
		$uploads       = Catalog::uploads();
		foreach ( $this->entries as $id => $record ) {
			$key = Catalog::key( $record );

			$this->states[ $key ] ??= ( new Registry( $key ) )->read();
			$copy                   = $this->states[ $key ]['copies'][ $id ] ?? null;
			if ( $copy ) {
				$this->items[ $id ] = array(
					'record' => $record,
					'copy'   => $copy,
				);
			}
			if ( $copy || isset( $uploads[ $record['sha256'] ] ) ) {
				$this->groups[ $record['language'] ][ $key ] ??= $id;
			}
		}
		foreach ( $keys as $key ) {
			$state = $this->states[ $key ] ?? ( new Registry( $key ) )->read();
			if ( array_diff_key( $state['copies'], $this->items ) ) {
				$parts                              = explode( '.', $key );
				$this->hidden[ $parts[1] ?? 'all' ] = true;
				$this->incomplete                   = true;
			}
			if ( ! empty( $state['retiring'] ) ) {
				$this->incomplete = true;
			}
		}
		$this->stamp = hash( 'sha256', EditionContent::encode( array( get_current_blog_id(), array_keys( $this->entries ), $this->states, $this->hidden, $this->incomplete ) ) );

		$saved                  = Settings::read();
		$this->management_stamp = hash( 'sha256', (string) wp_json_encode( array( $this->stamp, $saved['default'], $saved['bindings'] ) ) );
	}

	/**
	 * Force a new confirmation after an upload, switch or change in removal scope.
	 *
	 * @param string $operation Fixed action.
	 * @param string $target    Revision, exact language or all.
	 * @param string $stamp     Snapshot identifier.
	 */
	public static function action( string $operation, string $target, string $stamp ): string {
		return 'ibverses_manage_' . $operation . '_' . $target . '_' . $stamp;
	}

	/**
	 * Resolve all verified imports or an exact revision.
	 *
	 * @param string $target Catalog ID or all.
	 * @return array<string,array{record:array<string,mixed>,copy:array<string,mixed>}>
	 * @throws PreflightFailure If the requested export would be incomplete.
	 */
	public function exports( string $target ): array {
		if ( 'all' === $target && $this->items ) {
			if ( $this->incomplete ) {
				throw new PreflightFailure( 'incomplete' );
			}
			return $this->items;
		}
		if ( ! isset( $this->items[ $target ] ) ) {
			throw new PreflightFailure( 'denied' );
		}
		return array( $target => $this->items[ $target ] );
	}
}
