<?php
/**
 * Remove verified WordPress copies when WordPress uninstalls this plugin.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Uninstall;

use InlineBibleVerses\Storage\PassageTable;
use InlineBibleVerses\Storage\PreflightFailure;
use InlineBibleVerses\Storage\Registry;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) || ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/Storage/class-preflightfailure.php';
require_once __DIR__ . '/includes/Storage/class-registry.php';
require_once __DIR__ . '/includes/Storage/class-passagetable.php';

/**
 * Include every saved revision and any unfinished staging table.
 *
 * @param array<string,mixed> $state Site registry row, read under the edition lock.
 * @param bool                $remove Drop verified tables after the complete preflight.
 * @return list<int> Registered slots, including pending work.
 * @throws PreflightFailure When the registry cannot be processed safely.
 */
function copies( array $state, bool $remove ): array {
	$copies = $state['copies'] ?? null;
	if ( ! is_array( $copies ) ) {
		throw new PreflightFailure( 'storage_failed' );
	}
	if ( isset( $state['pending'] ) ) {
		$copies[] = $state['pending'];
	}
	foreach ( $copies as $copy ) {
		if ( ! is_array( $copy ) || ! is_int( $copy['slot'] ?? null ) || ! is_string( $copy['owner'] ?? null ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
		$table = new PassageTable( $copy['slot'], $copy['owner'] );
		if ( $remove ) {
			$table->discard_pending();
		} else {
			$table->confirm_owner();
		}
	}
	return array_column( $copies, 'slot' );
}

/**
 * Drop the registry last so an interrupted cleanup can be retried.
 *
 * @throws PreflightFailure On an unsafe prefix, read error or failed removal.
 */
function site(): void {
	global $wpdb;
	$table = $wpdb->prefix . 'ibv_registry';
	if ( $wpdb->get_blog_prefix() !== $wpdb->prefix || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $table ) || ! $wpdb->has_cap( 'identifier_placeholders' ) ) {
		throw new PreflightFailure( 'unsupported_site' );
	}
	$marker = Registry::marker( $table );
	if ( 'ibverses-registry-v1' === $marker ) {
		// Hold the site lock across both passes. Every importer also takes it first.
		( new Registry( '@upload' ) )->exclusive(
			static function ( array $upload ) use ( $table, $wpdb ): void {
				$versions = Registry::versions();
				foreach ( array( false, true ) as $remove ) {
					$untracked = Registry::suspected_slots();
					foreach ( array_keys( $versions ) as $edition ) {
						if ( '@upload' === $edition ) {
							$slots = copies( $upload, $remove );
						} else {
							$slots = ( new Registry( $edition ) )->exclusive( static fn( array $state ): array => copies( $state, $remove ) );
						}
						foreach ( $slots as $slot ) {
							unset( $untracked[ $slot ] );
						}
					}
					if ( $untracked || Registry::versions() !== $versions || 'ibverses-registry-v1' !== Registry::marker( $table ) ) {
						throw new PreflightFailure( 'storage_failed' );
					}
				}
				// Keep the registry until both the tables and catalog have been removed.
				if ( ! delete_option( 'ibverses_files_v1' ) && ( $wpdb->last_error || false !== get_option( 'ibverses_files_v1' ) ) ) {
					throw new PreflightFailure( 'storage_failed' );
				}
				if ( Registry::suspected_slots() || false === $wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $table ) ) ) {
					throw new PreflightFailure( 'storage_failed' );
				}
				Registry::require_absent( $table );
			}
		);
	} elseif ( null !== $marker || Registry::suspected_slots() || get_option( 'ibverses_files_v1', array() ) ) {
		// The site may have lost the registry or its ownership label during a restore.
		throw new PreflightFailure( 'owner_mismatch' );
	} elseif ( false === get_option( 'ibverses_reader_build' ) && false === get_option( 'ibverses_inspection_attention' ) && false === get_option( 'ibverses_inspection_health' ) ) {
		return;
	}
	// Leave saved posts and pages intact.
	// Leave the build marker until the other options are gone so deletion can resume.
	foreach ( array( 'ibverses_inspection_health', 'ibverses_inspection_attention', 'ibverses_settings', 'ibverses_aliases', 'ibverses_book_names', 'ibverses_recognition', 'ibverses_pages', 'ibverses_files_v1', 'ibverses_cache_epoch', 'ibverses_reader_build' ) as $name ) {
		if ( ! delete_option( $name ) && ( $wpdb->last_error || false !== get_option( $name ) ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
	}
}

/**
 * Sites activate individually, but WordPress removes the shared plugin only once.
 *
 * @throws PreflightFailure On a failed site inventory.
 */
function run(): void {
	global $wpdb;
	$previous = $wpdb->suppress_errors();
	try {
		if ( ! is_multisite() ) {
			site();
			return;
		}
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => 100,
					'offset'  => $offset,
					'orderby' => 'id',
					'order'   => 'ASC',
				)
			);
			if ( $wpdb->last_error ) {
				throw new PreflightFailure( 'storage_failed' );
			}
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				try {
					site();
				} finally {
					restore_current_blog();
				}
			}
			$count   = count( $ids );
			$offset += $count;
		} while ( 100 === $count );
	} finally {
		$wpdb->suppress_errors( $previous );
	}
}

try {
	run();
} catch ( \Throwable $failure ) {
	wp_die( esc_html__( 'Inline Bible Verses could not finish removing its tables. Check the registry, table ownership and database permissions before retrying. Restore missing ownership information from a trusted backup.', 'inline-bible-verses' ) );
}
