<?php
/**
 * Read-only, site-local storage diagnostics.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

/** Build a display-safe snapshot. Never return raw records, tokens, labels or SQL errors. */
final class InspectionReport {
	/**
	 * Metadata and fixed diagnostic codes only.
	 *
	 * @var list<array<string,string|int|null>>
	 */
	public array $rows = array();

	/**
	 * Cannot authenticate the registry.
	 *
	 * @var bool
	 */
	public bool $unavailable = false;

	/**
	 * The results may be partial or stale.
	 *
	 * @var bool
	 */
	public bool $incomplete = false;

	/**
	 * Both completed and unfinished tables count as tracked.
	 *
	 * @var array<int,bool>
	 */
	private array $tracked = array();

	/**
	 * Deadline for starting additional work.
	 *
	 * @var float
	 */
	private float $deadline;

	/** Keep expensive work out of normal library and reader requests. */
	public static function run(): self {
		global $wpdb;
		$report           = new self();
		$report->deadline = microtime( true ) + 8;
		$previous         = $wpdb->suppress_errors();
		try {
			$report->collect();
		} catch ( \Throwable $error ) {
			$report->incomplete = true;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		return $report;
	}

	/** An incomplete inspection must never clear a maintenance warning. */
	public function attention(): bool {
		return $this->unavailable || $this->incomplete || (bool) array_filter( array_column( $this->rows, 'action' ) );
	}

	/** Cap work even when the underlying metadata is damaged. */
	private function limited(): bool {
		if ( count( $this->rows ) >= 1001 || microtime( true ) >= $this->deadline ) {
			$this->incomplete = true;
			return true;
		}
		return false;
	}

	/** Reconcile registered revisions, any interrupted upload and the physical namespace. */
	private function collect(): void {
		$versions = array();
		$uploads  = array();
		$entries  = array();
		try {
			$uploads = Catalog::uploads();
			$entries = Catalog::with_uploads( $uploads );
		} catch ( \Throwable $error ) {
			$this->incomplete = true;
		}
		try {
			$this->unavailable = ! Registry::ready();
			if ( ! $this->unavailable ) {
				$versions = Registry::versions();
			}
		} catch ( \Throwable $error ) {
			$this->unavailable = true;
		}
		if ( count( $versions ) > 501 ) {
			$this->incomplete = true;
		}
		$job = null;
		if ( isset( $versions['@upload'] ) ) {
			try {
				$site = ( new Registry( '@upload' ) )->read();
				if ( ! array_key_exists( 'pending', $site ) || array() !== ( $site['copies'] ?? null ) ) {
					$this->incomplete = true;
				}
				$job = $site['pending'] ?? null;
				if ( null !== $job ) {
					EditionSource::validate_approval( $job['record'] ?? array() );
					unset( $uploads[ $job['record']['sha256'] ] );
				}
			} catch ( \Throwable $error ) {
				$job              = null;
				$this->incomplete = true;
			}
		}
		foreach ( array_slice( $versions, 0, 501, true ) as $key => $epoch ) {
			if ( '@upload' === $key ) {
				continue;
			}
			if ( $this->limited() ) {
				return;
			}
			try {
				$this->edition( $key, $entries, $uploads, $job );
			} catch ( \Throwable $error ) {
				$this->incomplete = true;
			}
		}
		if ( $job && ! isset( $this->tracked[ $job['slot'] ?? 0 ] ) ) {
			$this->table( $job, Catalog::key( $job['record'] ), $job['record']['revision'], 'pending', 'resume' );
		}
		foreach ( $uploads as $record ) {
			if ( $this->limited() ) {
				return;
			}
			try {
				EditionSource::validate_approval( $record );
				$this->rows[] = array(
					'key'          => Catalog::key( $record ),
					'revision'     => $record['revision'],
					'registration' => $this->unavailable || $this->incomplete ? 'unknown' : 'catalog',
					'action'       => 'catalog',
				);
			} catch ( \Throwable $error ) {
				$this->incomplete = true;
			}
		}
		foreach ( array_diff_key( Registry::suspected_slots(), $this->tracked ) as $slot => $unused ) {
			if ( $this->limited() ) {
				return;
			}
			$name         = Registry::passage_table( $slot );
			$this->rows[] = array(
				'table'        => $name,
				'registration' => $this->unavailable || $this->incomplete ? 'unknown' : 'extra',
				'ownership'    => '' === Registry::marker( $name ) ? 'blank' : 'unknown',
				'action'       => 'preserve',
			);
		}
		if ( ! $this->unavailable && Registry::versions() !== $versions ) {
			$this->incomplete = true;
		}
	}

	/**
	 * Resolve even hidden copies through the registry, keeping only validated identifiers.
	 *
	 * @param string                            $key     Edition key.
	 * @param array<string,array<string,mixed>> $entries Authorized records.
	 * @param array<string,array<string,mixed>> $uploads Site-managed catalog, removing matched items.
	 * @param array<string,mixed>|null          $job     Current transfer, if any.
	 */
	private function edition( string $key, array $entries, array &$uploads, ?array $job ): void {
		if ( ! preg_match( '/^[a-z][a-z0-9-]{0,31}\.[a-z]{2,3}(?:-[a-z]{4})?(?:-[a-z]{2}|-[0-9]{3})?\.[a-z0-9][a-z0-9-]{0,31}$/D', $key ) ) {
			$this->incomplete = true;
			return;
		}
		$state     = ( new Registry( $key ) )->read();
		$copies    = $state['copies'] ?? null;
		$revisions = $state['revisions'] ?? array();
		if ( ! is_array( $copies ) || ! is_array( $revisions ) || count( $copies ) > 500 || count( $revisions ) > 500 ) {
			$this->incomplete = true;
			return;
		}
		foreach ( array( 'active', 'previous' ) as $pointer ) {
			if ( isset( $state[ $pointer ] ) && ! isset( $copies[ $state[ $pointer ]['id'] ?? '' ] ) ) {
				$this->incomplete = true;
			}
		}
		foreach ( $revisions as $number => $identifier ) {
			if ( ! is_int( $number ) || $number < 1 || ! is_string( $identifier ) || ! isset( $copies[ $identifier ] ) ) {
				$this->incomplete = true;
			}
		}
		if ( ! array_key_exists( 'pending', $state ) || null !== $state['pending'] || ( ! $copies && ! empty( $state['retiring'] ) ) ) {
			$this->incomplete = true;
		}
		foreach ( $copies as $id => $copy ) {
			if ( $this->limited() ) {
				return;
			}
			$record   = $entries[ $id ] ?? null;
			$revision = array_search( $id, $revisions, true );
			$known    = $record && Catalog::key( $record ) === $key;
			if ( $known ) {
				unset( $uploads[ $record['sha256'] ] );
			}
			$status = 'registered';
			$action = '';
			if ( ! $known ) {
				$status = 'hidden';
				$action = 'catalog';
			} elseif ( $revision !== $record['revision'] ) {
				$status   = 'broken';
				$action   = 'catalog';
				$revision = $record['revision'];
			} elseif ( ! EditionContent::verified_labels( $copy ) ) {
				$status = 'labels';
				$action = 'restore';
			}
			if ( ! empty( $state['retiring'] ) ) {
				$status = 'retiring';
				$action = 'retry';
			} elseif ( $job && ( $job['slot'] ?? null ) === ( $copy['slot'] ?? null ) ) {
				// A lost final response can leave one table referenced by both rows.
				$status = 'both';
				$action = ( $job['owner'] ?? null ) === ( $copy['owner'] ?? null ) && Catalog::key( $job['record'] ) === $key &&
					$job['record']['revision'] === $revision ? 'resume' : 'preserve';
			}
			$this->table( $copy, $key, is_int( $revision ) && $revision > 0 ? $revision : null, $status, $action );
		}
	}

	/**
	 * Never query the contents of an unregistered table or an unauthenticated copy.
	 *
	 * @param array<string,mixed> $copy     Registration or current upload job.
	 * @param string              $key      Checked edition key.
	 * @param int|null            $revision Known revision.
	 * @param string              $status   Registration status.
	 * @param string              $action   Suggested remedy.
	 */
	private function table( array $copy, string $key, ?int $revision, string $status, string $action ): void {
		$slot     = $copy['slot'] ?? null;
		$owner    = $copy['owner'] ?? null;
		$expected = $copy['rows'] ?? null;
		$row      = array(
			'key'          => $key,
			'revision'     => $revision,
			'registration' => $status,
			'ownership'    => 'unknown',
			'action'       => 'preserve',
		);
		try {
			$name                   = Registry::passage_table( $slot );
			$row['table']           = $name;
			$duplicate              = isset( $this->tracked[ $slot ] );
			$this->tracked[ $slot ] = true;
			$marker                 = Registry::marker( $name );
			if ( is_int( $expected ) && $expected > 0 && $expected <= 220000 ) {
				$row['expected'] = $expected;
			} else {
				$this->incomplete = true;
			}
			if ( null === $marker ) {
				$row['ownership'] = 'missing';
				$row['action']    = 'pending' === $status && 0 === ( $copy['offset'] ?? null ) ? 'resume' : 'restore';
			} elseif ( '' === $marker ) {
				$row['ownership'] = 'blank';
			} elseif ( $duplicate || ! is_string( $owner ) || ! preg_match( '/^[a-f0-9]{32}$/D', $owner ) ||
				! hash_equals( 'ibverses-v1-' . $owner, $marker ) || 'preserve' === $action ) {
				$row['ownership'] = 'conflict';
			} else {
				$row['ownership'] = 'matches';
				$row['actual']    = self::count_rows( $name );
				$row['action']    = $action;
				if ( null === $row['actual'] ) {
					$this->incomplete = true;
					$row['action']    = 'preserve';
				} elseif ( 'pending' !== $status && $expected !== $row['actual'] ) {
					$row['registration'] = 'mismatch';
					$row['action']       = 'restore';
				}
			}
		} catch ( \Throwable $error ) {
			$this->incomplete = true;
		}
		$this->rows[] = $row;
	}

	/**
	 * Live counts are essential for detecting a partial restore. Stop at one over the import limit.
	 *
	 * @param string $name Site-local identifier authenticated against the registered owner.
	 */
	private static function count_rows( string $name ): ?int {
		global $wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM (SELECT 1 FROM %i LIMIT 220001) AS ibv_rows', $name ) );
		return $wpdb->last_error || null === $count ? null : (int) $count;
	}
}
