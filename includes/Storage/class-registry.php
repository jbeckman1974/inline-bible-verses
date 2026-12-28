<?php
/**
 * Site-local, versioned registry. Only a single row changes during cutover.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

/** Coordinates administrative writes with a site-specific database lock and epoch. */
final class Registry {
	/** Stable mode token used by existing registry pointers. */
	public const TABLE_MODE = 'wordpress';

	/**
	 * Site registry table.
	 *
	 * @var string
	 */
	private string $table;
	/**
	 * Registry row key.
	 *
	 * @var string
	 */
	private string $edition;
	/**
	 * Database lock name.
	 *
	 * @var string
	 */
	private string $lock;
	/**
	 * Last observed row version.
	 *
	 * @var int
	 */
	private int $epoch = 0;

	/**
	 * Address an edition or the site transfer lock.
	 *
	 * @param string $edition Internal edition key.
	 * @throws PreflightFailure When the database is unavailable.
	 */
	public function __construct( string $edition ) {
		global $wpdb;
		if ( ! defined( 'DB_NAME' ) ) {
			throw new PreflightFailure( 'unsupported_site' );
		}
		$this->table   = self::name( 'registry' );
		$this->edition = $edition;
		$this->lock    = 'ibverses_' . substr( hash( 'sha256', DB_NAME . '/' . $wpdb->prefix . '/' . $edition ), 0, 48 );
	}

	/**
	 * Build a site-local identifier.
	 *
	 * @param string $suffix Internal table suffix.
	 * @throws PreflightFailure For unsupported database identifiers.
	 */
	private static function name( string $suffix ): string {
		global $wpdb;
		$table = $wpdb->prefix . 'ibv_' . $suffix;
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $table ) || ! $wpdb->has_cap( 'identifier_placeholders' ) ) {
			throw new PreflightFailure( 'unsupported_site' );
		}
		return $table;
	}

	/**
	 * Get the table name from its numeric slot.
	 *
	 * @param int $slot Registered slot.
	 * @throws PreflightFailure When the slot is outside the allowed range.
	 */
	public static function passage_table( int $slot ): string {
		if ( $slot < 1000000000 || $slot > 2000000000 ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		return self::name( 'v_' . $slot );
	}

	/**
	 * Create or check the site registry.
	 *
	 * @throws PreflightFailure If the site cannot safely store readings.
	 */
	public static function install(): void {
		global $wpdb;
		$table = self::name( 'registry' );
		self::passage_table( 1000000000 );
		$marker = self::marker( $table );
		if ( null === $marker ) {
			if ( self::suspected_slots() || get_option( 'ibverses_files_v1', array() ) ) {
				throw new PreflightFailure( 'owner_mismatch' );
			}
		} elseif ( 'ibverses-registry-v1' !== $marker ) {
			throw new PreflightFailure( 'owner_mismatch' );
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$schema = $wpdb->prepare(
			"CREATE TABLE %i (
				edition varchar(130) NOT NULL,
				epoch bigint(20) unsigned NOT NULL,
				state longtext NOT NULL,
				PRIMARY KEY  (edition)
			) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin COMMENT='ibverses-registry-v1'",
			$table
		);
		if ( null === $marker && ! maybe_create_table( $table, $schema ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		// WordPress 6.7 reports a spurious change for a quoted table name. Only the
		// comparison uses the bare, strictly validated name. Never auto-alter a restore.
		$comparison = str_replace( "`{$table}`", $table, $schema );
		if ( 'ibverses-registry-v1' !== self::marker( $table ) || dbDelta( $comparison, false ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
	}

	/** Check the registry itself before offering an import. */
	public static function ready(): bool {
		self::passage_table( 1000000000 );
		return 'ibverses-registry-v1' === self::marker( self::name( 'registry' ) );
	}

	/**
	 * Read exact table metadata, or the current site's passage namespace for recovery checks.
	 * This must always be live, even when an object cache is enabled.
	 *
	 * @param string $name    Literal identifier or site prefix.
	 * @param bool   $partial Include the whole passage namespace.
	 * @return list<array<string,string|null>>
	 * @throws PreflightFailure When ownership cannot be determined.
	 */
	private static function metadata( string $name, bool $partial ): array {
		global $wpdb;
		$pattern = $wpdb->esc_like( $name ) . ( $partial ? '%' : '' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME, ENGINE, TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s',
				$pattern
			),
			ARRAY_A
		);
		if ( $wpdb->last_error || ! is_array( $rows ) || ( ! $partial && count( $rows ) > 1 ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		return array_values( $rows );
	}

	/**
	 * Return null only when no table exists. A blank comment is an ownership mismatch.
	 *
	 * @param string $table Validated table name.
	 */
	public static function marker( string $table ): ?string {
		$rows = self::metadata( $table, false );
		if ( ! $rows ) {
			return null;
		}
		return 'InnoDB' === $rows[0]['ENGINE'] ? (string) $rows[0]['TABLE_COMMENT'] : 'unsupported';
	}

	/**
	 * Find potential remnants after a partial restore. A name can trigger a warning,
	 * but never authorizes a deletion. Ignore other applications' markers.
	 *
	 * @return array<int,bool> Suspected passage slots for this site.
	 */
	public static function suspected_slots(): array {
		$prefix = self::name( 'v_' );
		$slots  = array();
		foreach ( self::metadata( $prefix, true ) as $row ) {
			$suffix  = substr( (string) $row['TABLE_NAME'], strlen( $prefix ) );
			$comment = (string) $row['TABLE_COMMENT'];
			if ( ! preg_match( '/^(?:1[0-9]{9}|2000000000)$/D', $suffix ) ) {
				continue;
			}
			if ( '' === $comment || str_starts_with( $comment, 'ibverses-v1-' ) ) {
				$slots[ (int) $suffix ] = true;
			}
		}
		return $slots;
	}

	/**
	 * Refuse to report success when a dropped table is still present.
	 *
	 * @param string $table Validated registry table.
	 * @throws PreflightFailure If the table still exists.
	 */
	public static function require_absent( string $table ): void {
		if ( null !== self::marker( $table ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
	}

	/**
	 * Include hidden registry entries when checking whether a backup would be complete.
	 *
	 * @return list<string>
	 * @throws PreflightFailure When the registry is missing or unreadable.
	 */
	public static function keys(): array {
		return array_keys( self::versions() );
	}

	/**
	 * Share the same uncached snapshot for library checks and uninstall.
	 *
	 * @return array<string,int> Edition keys in registry order and their write epochs.
	 * @throws PreflightFailure When the registry cannot be enumerated.
	 */
	public static function versions(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT edition, epoch FROM %i ORDER BY edition', self::name( 'registry' ) ), ARRAY_A );
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$versions = array();
		foreach ( $rows as $row ) {
			$versions[ $row['edition'] ] = (int) $row['epoch'];
		}
		return $versions;
	}

	/**
	 * Read a registry row and remember its epoch.
	 *
	 * @return array<string,mixed>
	 * @throws PreflightFailure When the registry cannot be read.
	 */
	public function read(): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT epoch, state FROM %i WHERE edition = %s', $this->table, $this->edition ), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$this->epoch = (int) ( $row['epoch'] ?? 0 );
		if ( ! $row ) {
			return array(
				'generation' => 0,
				'active'     => null,
				'previous'   => null,
				'copies'     => array(),
				'pending'    => null,
			);
		}
		return json_decode( $row['state'], true, 16, JSON_THROW_ON_ERROR );
	}

	/**
	 * Serialize admin operations. Abandoned locks expire with their SQL connections.
	 *
	 * @template T
	 * @param callable $work Operation under the site or edition lock.
	 * @phpstan-param callable(array<string,mixed>):T $work
	 * @return T
	 * @throws PreflightFailure On a busy or unrecognized registry.
	 */
	public function exclusive( callable $work ): mixed {
		global $wpdb;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->lock ) ) ) {
			throw new PreflightFailure( 'busy' );
		}
		try {
			if ( 'ibverses-registry-v1' !== self::marker( $this->table ) ) {
				throw new PreflightFailure( 'storage_failed' );
			}
			return $work( $this->read() );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock ) );
		}
	}

	/**
	 * Retire a verified edition after its last table is gone. The caller holds
	 * the site lock and this edition lock, in that order. Reserve the next
	 * version first so even a lost response cannot cause version reuse.
	 *
	 * @param int $generation Final generation observed under the edition lock.
	 * @throws PreflightFailure On lost ownership, overflow or a failed write.
	 */
	public function forget( int $generation ): void {
		global $wpdb;
		if ( '@upload' === $this->edition || $this->epoch < 1 || $generation < 1 ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$site  = new self( '@upload' );
		$state = $site->read();
		$last  = max( $this->epoch, $generation );
		if ( $last >= min( PHP_INT_MAX, 999999999999999 ) - 1 || ! is_int( $state['generation'] ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		if ( $state['generation'] <= $last ) {
			$state['generation'] = $last + 1;
			$site->save( $state );
		}
		$removed = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE edition = %s AND epoch = %d AND IS_USED_LOCK(%s) = CONNECTION_ID() AND IS_USED_LOCK(%s) = CONNECTION_ID()',
				$this->table,
				$this->edition,
				$this->epoch,
				$site->lock,
				$this->lock
			)
		);
		if ( 1 !== $removed ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$this->epoch = 0;
	}

	/**
	 * Write only while our connection owns the lock and the epoch is unchanged.
	 *
	 * @param array<string,mixed> $state Site-local edition state.
	 * @throws PreflightFailure If another write won or the lock was lost.
	 */
	public function save( array $state ): void {
		global $wpdb;
		// New edition rows must start above all versions retired on this site.
		// Existing rows and the shared transfer row keep their own write epochs.
		if ( 0 === $this->epoch && '@upload' !== $this->edition ) {
			$floor = ( new self( '@upload' ) )->read()['generation'];
			if ( ! is_int( $floor ) || $floor < 0 || $floor >= min( PHP_INT_MAX, 999999999999999 ) ) {
				throw new PreflightFailure( 'storage_failed' );
			}
			$state['generation'] = max( $floor, $state['generation'] );
		}
		$json = EditionContent::encode( $state );
		if ( 0 === $this->epoch ) {
			$first   = max( 1, $floor ?? 0 );
			$changed = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (edition, epoch, state) SELECT %s, %d, %s WHERE IS_USED_LOCK(%s) = CONNECTION_ID()',
					$this->table,
					$this->edition,
					$first,
					$json,
					$this->lock
				)
			);
		} else {
			$changed = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET epoch = epoch + 1, state = %s WHERE edition = %s AND epoch = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()',
					$this->table,
					$json,
					$this->edition,
					$this->epoch,
					$this->lock
				)
			);
		}
		if ( 1 !== $changed ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$this->epoch = $first ?? ( $this->epoch + 1 );
	}
}
