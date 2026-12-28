<?php
/**
 * Administrator-only transport for reading data parsed in the browser.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

use InlineBibleVerses\Vocabulary;

/** Keep one recoverable upload per site and never expose a public text endpoint. */
final class Transfer {
	private const LIMIT = 524288;

	/**
	 * Register the private administration endpoint.
	 */
	public static function register(): void {
		register_rest_route(
			'inline-bible-verses/v1',
			'/transfer',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( self::class, 'allowed' ),
				'callback'            => array( self::class, 'respond' ),
			)
		);
	}

	/**
	 * Check the nonce even with a separate authentication provider.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 */
	public static function allowed( \WP_REST_Request $request ): bool {
		return current_user_can( 'manage_options' ) &&
			(bool) wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' );
	}

	/**
	 * Bound and parse the JSON body independently of query parameters.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @throws PreflightFailure Caught here and returned as a fixed diagnostic.
	 */
	public static function respond( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;
		$previous = $wpdb->suppress_errors();
		try {
			$body = $request->get_body();
			if ( ! is_string( $body ) || ! $request->is_json_content_type() || strlen( $body ) > self::LIMIT ) {
				throw new PreflightFailure( 'file_limit' );
			}
			$data = json_decode( $body, true, 12 );
			if ( ! is_array( $data ) || ! is_string( $data['op'] ?? null ) ) {
				throw new PreflightFailure( 'invalid_format' );
			}
			$result = ( new self() )->dispatch( $data );
			$status = 200;
		} catch ( \Throwable $error ) {
			$code = $error instanceof PreflightFailure ? $error->getMessage() : 'storage_failed';
			$code = match ( $code ) {
				'invalid_approval' => 'invalid_metadata',
				'integrity_failed' => 'invalid_text',
				'invalid_format', 'invalid_metadata', 'invalid_coverage', 'invalid_text', 'file_limit',
				'revision_conflict', 'names_conflict', 'copy_mismatch', 'missing_labels', 'incomplete', 'pending', 'denied', 'busy' => $code,
				default => 'storage_failed',
			};
			$status = match ( $code ) {
				'denied' => 403,
				'storage_failed' => 500,
				'revision_conflict', 'names_conflict', 'copy_mismatch', 'pending', 'busy' => 409,
				default => 400,
			};
			$result = array( 'code' => $code );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		return new \WP_REST_Response( $result, $status, array( 'Cache-Control' => 'private, no-store' ) );
	}

	/**
	 * Authorize the operation before accessing any stored readings.
	 *
	 * @param array<string,mixed> $data Decoded request.
	 * @return array<string,mixed>
	 * @throws PreflightFailure For an invalid operation, stale token or failed transfer.
	 */
	public function dispatch( array $data ): array {
		$op = $data['op'] ?? '';
		if ( ! get_current_user_id() || ! current_user_can( 'manage_options' ) ) {
			throw new PreflightFailure( 'denied' );
		}
		if ( in_array( $op, array( 'list', 'read' ), true ) ) {
			if ( ! current_user_can( 'export' ) ) {
				throw new PreflightFailure( 'denied' );
			}
			return $this->download( $data );
		}
		if ( ! current_user_can( 'upload_files' ) || ! in_array( $op, array( 'start', 'append', 'finish', 'cancel', 'names' ), true ) ) {
			throw new PreflightFailure( 'denied' );
		}

		$lock   = new Registry( '@upload' );
		$result = $lock->exclusive(
			function ( array $state ) use ( $lock, $data, $op ) {
				if ( 'names' === $op ) {
					if ( $state['pending'] ) {
						throw new PreflightFailure( 'pending' );
					}
					$result = $this->refresh_names( $data );
					if ( 'refreshed' === $result['result'] ) {
						Vocabulary::rebuild();
					}
					return $result;
				}
				if ( 'start' === $op ) {
					return $this->start( $lock, $state, $data );
				}
				$job   = $state['pending'];
				$token = $data['token'] ?? null;
				if ( ! $job ) {
					throw new PreflightFailure( 'denied' );
				}
				// A reload may offer a manager a nonce for exactly the job and progress displayed.
				$review = $data['discard'] ?? null;
				$cancel = 'cancel' === $op && is_string( $review ) && wp_verify_nonce( $review, self::discard_action( $job ) );
				if ( ! $cancel && ( get_current_user_id() !== $job['user'] || ! is_string( $token ) || ! hash_equals( $job['token'], $token ) ) ) {
					throw new PreflightFailure( 'denied' );
				}

				$table = new PassageTable( $job['slot'], $job['owner'] );
				if ( 'append' === $op ) {
					if ( ( $data['offset'] ?? null ) !== $job['offset'] ) {
						throw new PreflightFailure( 'busy' );
					}
					TransferRows::append( $job, $data['rows'] ?? null );
					$table->stage( $data['rows'], $data['offset'] );
					$state['pending'] = $job;
					$lock->save( $state );
					return array( 'offset' => $job['offset'] );
				}

				$result = array( 'result' => 'cancelled' );
				if ( 'finish' === $op ) {
					if ( $job['offset'] !== $job['rows'] || $job['remaining'] || 1 === $job['part'] ) {
						throw new PreflightFailure( 'incomplete' );
					}
					if ( array_key_exists( 'source_names', $data ) ) {
						$job['source_names'] = TransferRows::source_names( $data['source_names'], $job['labels']['names'] );
					}
					$table->verify( $job );
					if ( $job['record']['counts']['headings'] && ! empty( $job['bridged'] ) ) {
						$table->check_anchors();
					}
					$job['record']['bytes'] = $job['bytes'];
					$result                 = $this->commit( $job );
				}
				// A lost response can leave a completed table referenced by both registry rows.
				$edition = ( new Registry( Catalog::key( $job['record'] ) ) )->read();
				if ( ! in_array( $job['slot'], array_column( $edition['copies'], 'slot' ), true ) ) {
					$table->discard_pending();
					if ( 'cancel' === $op ) {
						self::rollback_catalog( $job, $edition );
					}
				}
				$state['pending'] = null;
				$lock->save( $state );
				if ( 'repaired' === $result['result'] ) {
					Vocabulary::rebuild();
				}
				return $result;
			}
		);
		// Notify readers only after releasing both locks.
		if ( 'refreshed' === ( $result['result'] ?? null ) || 'repaired' === ( $result['result'] ?? null ) ) {
			do_action( 'ibverses_source_changed' );
		}
		return $result;
	}

	/**
	 * Restore the original markers for an exact, verified revision without staging verse rows.
	 * Never call identify() here. A refresh must not create a catalog entry or a table.
	 *
	 * @param array<string,mixed> $data Original file fingerprint and marker columns.
	 * @return array{result:string,id:string}
	 * @throws PreflightFailure For a missing, changed or incomplete copy.
	 */
	private function refresh_names( array $data ): array {
		$job      = TransferRows::begin( $data );
		$names    = TransferRows::source_names( $data['source_names'] ?? null, $job['labels']['names'] );
		$record   = $job['record'];
		$key      = Catalog::key( $record );
		$registry = new Registry( $key );
		return $registry->exclusive(
			static function ( array $state ) use ( $registry, $record, $key, $job, $names ) {
				if ( ! empty( $state['retiring'] ) || $state['pending'] ) {
					throw new PreflightFailure( 'busy' );
				}
				$id = $state['revisions'][ $record['revision'] ] ?? null;
				if ( ! is_string( $id ) ) {
					throw new PreflightFailure( 'names_conflict' );
				}
				$copy   = $state['copies'][ $id ] ?? null;
				$stored = Catalog::entries()[ $id ] ?? null;
				if ( ! $copy || ! $stored || Catalog::key( $stored ) !== $key ||
					$record['revision'] !== $stored['revision'] || ! hash_equals( $stored['sha256'], $record['sha256'] ) ||
					$copy['rows'] !== $job['rows'] || ! hash_equals( $copy['digest'], $job['digest'] ) ||
					! EditionContent::verified_labels( $copy ) || $copy['labels'] !== $job['labels'] ) {
					throw new PreflightFailure( 'names_conflict' );
				}
				( new PassageTable( $copy['slot'], $copy['owner'] ) )->verify( $copy );
				if ( isset( $copy['source_names'] ) ) {
					if ( EditionContent::source_names( $copy ) !== $names ) {
						throw new PreflightFailure( 'names_conflict' );
					}
					$result = 'unchanged';
				} else {
					if ( ( $state['active']['id'] ?? null ) === $id ) {
						Vocabulary::invalidate();
						++$state['generation'];
					}
					$state['copies'][ $id ] = EditionContent::with_names( $copy, $names );
					$registry->save( $state );
					$result = 'refreshed';
				}
				return array(
					'result' => $result,
					'id'     => $id,
				);
			}
		);
	}

	/**
	 * Derive a discard confirmation without exposing another operator's transfer token.
	 *
	 * @param array<string,mixed> $job Pending job at the time the form was opened.
	 */
	public static function discard_action( array $job ): string {
		return 'ibverses_discard_' . get_current_blog_id() . '_' . $job['token'] . '_' . $job['offset'];
	}

	/**
	 * Undo only a new, unfinished catalog write. The site lock is held throughout.
	 *
	 * @param array<string,mixed> $job Reserved upload.
	 * @param array<string,mixed> $edition Saved edition state after any final write.
	 * @throws PreflightFailure If an interrupted registration cannot safely be reconciled.
	 */
	private static function rollback_catalog( array $job, array $edition ): void {
		if ( empty( $job['new_entry'] ) || $job['offset'] !== $job['rows'] ) {
			return;
		}
		$files  = Catalog::uploads();
		$record = $job['record'];
		$key    = $record['sha256'];
		if ( ! isset( $files[ $key ] ) ) {
			return;
		}
		$record['bytes'] = $job['bytes'];
		ksort( $record['counts'] );
		if ( $files[ $key ] !== $record || isset( $edition['revisions'][ $record['revision'] ] ) ) {
			throw new PreflightFailure( 'incomplete' );
		}
		unset( $files[ $key ] );
		Catalog::with_uploads( $files );
		if ( ! update_option( 'ibverses_files_v1', $files, false ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
	}

	/**
	 * Resume the same job or reserve a new isolated table.
	 *
	 * @param Registry            $lock Site operation lock.
	 * @param array<string,mixed> $state Current site job.
	 * @param array<string,mixed> $data Start request.
	 * @return array<string,mixed>
	 * @throws PreflightFailure If another import needs attention.
	 */
	private function start( Registry $lock, array $state, array $data ): array {
		$next = TransferRows::begin( $data );
		$job  = $state['pending'];
		if ( $job ) {
			if ( get_current_user_id() !== $job['user'] || $next['record']['sha256'] !== $job['record']['sha256'] ) {
				throw new PreflightFailure( 'pending' );
			}
			$table = new PassageTable( $job['slot'], $job['owner'] );
			if ( ! $table->confirm_owner() ) {
				if ( 0 !== $job['offset'] ) {
					throw new PreflightFailure( 'copy_mismatch' );
				}
				// Reservation succeeded but table creation was interrupted.
				$table->create();
			}
		} else {
			$job = $next + array(
				'user'      => get_current_user_id(),
				'token'     => bin2hex( random_bytes( 32 ) ),
				'owner'     => bin2hex( random_bytes( 16 ) ),
				'slot'      => random_int( 1000000000, 2000000000 ),
				'new_entry' => ! isset( Catalog::uploads()[ $next['record']['sha256'] ] ),
			);
			if ( null !== Registry::marker( Registry::passage_table( $job['slot'] ) ) ) {
				throw new PreflightFailure( 'busy' );
			}
			$state['pending'] = $job;
			$lock->save( $state );
			( new PassageTable( $job['slot'], $job['owner'] ) )->create();
		}
		return array(
			'token'  => $job['token'],
			'offset' => $job['offset'],
		);
	}

	/**
	 * Preserve legacy identities and prevent a revision from changing.
	 *
	 * @param array<string,mixed> $record Validated record.
	 * @param array<string,mixed> $state  Registered copies and revision history.
	 * @throws PreflightFailure When a revision conflicts or cannot be registered.
	 */
	private function identify( array $record, array $state ): string {
		EditionSource::validate_approval( $record );
		// Catalog IDs canonicalize counters, but book order remains significant.
		ksort( $record['counts'] );
		foreach ( Catalog::entries() as $id => $old ) {
			if ( Catalog::key( $record ) !== Catalog::key( $old ) || $record['revision'] !== $old['revision'] ) {
				continue;
			}
			if ( ( $record['gaps'] ?? array() ) !== ( $old['gaps'] ?? array() ) ) {
				throw new PreflightFailure( 'revision_conflict' );
			}
			// A catalog-only legacy record cannot authenticate a newly supplied text.
			if ( ! isset( $state['copies'][ $id ] ) && ! hash_equals( $old['sha256'], $record['sha256'] ) ) {
				throw new PreflightFailure( 'revision_conflict' );
			}
			foreach ( array( 'code', 'coverage', 'versification', 'books', 'counts' ) as $field ) {
				if ( $record[ $field ] !== $old[ $field ] ) {
					throw new PreflightFailure( 'revision_conflict' );
				}
			}
			return $id;
		}
		// Hidden revisions still reserve their identity. Check raw options before any write.
		$files = Catalog::uploads();
		if ( count( $files ) >= 500 || isset( $files[ $record['sha256'] ] ) ||
			isset( $state['revisions'][ $record['revision'] ] ) ) {
			throw new PreflightFailure( 'revision_conflict' );
		}
		foreach ( $files as $stored ) {
			EditionSource::validate_approval( $stored );
			if ( Catalog::key( $stored ) === Catalog::key( $record ) && $stored['revision'] === $record['revision'] ) {
				throw new PreflightFailure( 'revision_conflict' );
			}
		}
		$files[ $record['sha256'] ] = $record;
		foreach ( Catalog::with_uploads( $files ) as $id => $candidate ) {
			if ( $candidate['sha256'] === $record['sha256'] && Catalog::key( $candidate ) === Catalog::key( $record ) &&
				$candidate['revision'] === $record['revision'] ) {
				if ( ! update_option( 'ibverses_files_v1', $files, false ) ) {
					throw new PreflightFailure( 'storage_failed' );
				}
				return $id;
			}
		}
		throw new PreflightFailure( 'denied' );
	}

	/**
	 * Register a verified revision without switching the active reader.
	 *
	 * @param array<string,mixed> $job Complete, verified transfer.
	 * @return array{result:string,id:string} Verified revision to highlight in the library.
	 * @throws PreflightFailure When an existing copy cannot be safely reused.
	 */
	private function commit( array $job ): array {
		$registry = new Registry( Catalog::key( $job['record'] ) );
		return $registry->exclusive(
			function ( array $state ) use ( $registry, $job ) {
				if ( ! empty( $state['retiring'] ) || $state['pending'] ) {
					throw new PreflightFailure( 'busy' );
				}
				$id       = $this->identify( $job['record'], $state );
				$revision = $job['record']['revision'];
				if ( isset( $state['revisions'][ $revision ] ) && $id !== $state['revisions'][ $revision ] ) {
					throw new PreflightFailure( 'revision_conflict' );
				}
				$copy = $state['copies'][ $id ] ?? null;
				if ( $copy ) {
					if ( $copy['rows'] !== $job['rows'] || ! hash_equals( $copy['digest'], $job['digest'] ) ) {
						throw new PreflightFailure( 'revision_conflict' );
					}
					( new PassageTable( $copy['slot'], $copy['owner'] ) )->verify( $copy );
					if ( EditionContent::verified_labels( $copy ) ) {
						if ( $copy['labels'] !== $job['labels'] ||
							( $copy['pronunciation'] ?? $job['pronunciation'] ) !== $job['pronunciation'] ) {
							throw new PreflightFailure( 'revision_conflict' );
						}
						return array(
							'result' => 'already_staged',
							'id'     => $id,
						);
					}
					if ( isset( $copy['labels_sha256'] ) ) {
						throw new PreflightFailure( 'copy_mismatch' );
					}
					if ( ( $state['active']['id'] ?? null ) === $id ) {
						Vocabulary::invalidate();
						++$state['generation'];
					}
					$result = 'repaired';
				} else {
					$copy   = array_intersect_key( $job, array_flip( array( 'slot', 'owner', 'rows', 'digest' ) ) );
					$result = 'staged';
				}
				$copy['labels']                  = $job['labels'];
				$copy['labels_sha256']           = hash( 'sha256', EditionContent::encode( $job['labels'] ) );
				$copy['pronunciation']           = $job['pronunciation'];
				$state['copies'][ $id ]          = isset( $job['source_names'] ) ? EditionContent::with_names( $copy, $job['source_names'] ) : $copy;
				$state['revisions'][ $revision ] = $id;
				$registry->save( $state );
				return array(
					'result' => $result,
					'id'     => $id,
				);
			}
		);
	}

	/**
	 * Serve an inventory snapshot or a single page of rows.
	 *
	 * @param array<string,mixed> $data Validated operation, untrusted parameters.
	 * @return array<string,mixed>
	 * @throws PreflightFailure For an incomplete export or changed snapshot.
	 */
	private function download( array $data ): array {
		$inventory = new Inventory();
		if ( 'read' === $data['op'] ) {
			$id     = $data['id'] ?? null;
			$offset = $data['offset'] ?? null;
			if ( ! is_string( $id ) || ! isset( $inventory->items[ $id ] ) || ( $data['stamp'] ?? null ) !== $inventory->stamp ||
				! is_int( $offset ) || $offset < 0 ) {
				throw new PreflightFailure( 'incomplete' );
			}
			$copy = $inventory->items[ $id ]['copy'];
			if ( $offset >= $copy['rows'] ) {
				throw new PreflightFailure( 'incomplete' );
			}
			return array( 'rows' => ( new PassageTable( $copy['slot'], $copy['owner'] ) )->page( $offset, $copy['rows'] ) );
		}

		$target = $data['target'] ?? null;
		if ( ! is_string( $target ) ) {
			throw new PreflightFailure( 'denied' );
		}
		$items = array();
		foreach ( $inventory->exports( $target ) as $id => $entry ) {
			$copy   = $entry['copy'];
			$record = $entry['record'];
			if ( ! EditionContent::verified_labels( $copy ) ) {
				throw new PreflightFailure( 'missing_labels' );
			}
			$books = array();
			$names = EditionContent::source_names( $copy );
			foreach ( $record['books'] as $book => $limits ) {
				list( $full, $short ) = $copy['labels']['names'][ $book ];
				$books[]              = array(
					'book'       => $book,
					'chapters'   => $limits,
					'full_name'  => $full,
					'short_name' => $short,
				) + ( isset( $names[ $book ] ) ? array( 'source_names' => (object) $names[ $book ] ) : array() );
			}
			$meta                  = array_intersect_key( $record, array_flip( array( 'translation_id', 'language', 'edition_id', 'revision', 'code', 'versification', 'coverage' ) ) );
			$meta['books']         = count( $books );
			$meta['title']         = $copy['labels']['title'];
			$meta['pronunciation'] = $copy['pronunciation'] ?? ( new PassageTable( $copy['slot'], $copy['owner'] ) )->pronunciation();
			$items[]               = array(
				'id'     => $id,
				'meta'   => $meta,
				'books'  => $books,
				'rows'   => $copy['rows'],
				'digest' => $copy['digest'],
			);
		}
		return array(
			'stamp' => $inventory->stamp,
			'items' => $items,
		);
	}
}
