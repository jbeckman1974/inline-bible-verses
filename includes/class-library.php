<?php
/**
 * Versioned internal passage service. Consumers check visibility and escape output.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Storage\Catalog;
use InlineBibleVerses\Storage\EditionContent;
use InlineBibleVerses\Storage\EditionSource;
use InlineBibleVerses\Storage\PassageCache;
use InlineBibleVerses\Storage\PassageReader;
use InlineBibleVerses\Storage\PreflightFailure;
use InlineBibleVerses\Storage\Registry;

/** Read one article against a consistent edition snapshot. */
final class Library {
	private const TABLE_MODE = Registry::TABLE_MODE;

	/**
	 * Registry snapshots by edition for this article.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $states = array();

	/**
	 * Verified imported copies, indexed by edition.
	 *
	 * @var array<string,PassageReader>
	 */
	private array $tables = array();

	/**
	 * Whether a storage failure invalidated the article.
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Approved revisions at the start of the scan.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $approved;

	/**
	 * Blog ID that owns this scan.
	 *
	 * @var int
	 */
	private int $site;

	/**
	 * Cache entries awaiting the closing source checks.
	 *
	 * @var PassageCache
	 */
	private PassageCache $pending;

	/**
	 * Eligible requests by edition, book, chapter and cache key.
	 *
	 * @var array<string,array<string,array{int,int}>>
	 */
	private array $chapters = array();

	/**
	 * Requests covered by the most recent grouped read.
	 *
	 * @var array<string,bool>
	 */
	private array $window = array();

	/**
	 * Verified rows in the current window.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $rows = array();

	/**
	 * Pin the site and its approved revisions for one article.
	 *
	 * @internal
	 */
	public function __construct() {
		$this->site     = get_current_blog_id();
		$this->approved = Catalog::entries();
		$this->pending  = new PassageCache();
	}

	/**
	 * Return the approval snapshot.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function catalog(): array {
		return $this->approved;
	}

	/**
	 * Read each registry entry once before the closing checks.
	 *
	 * @param string $edition Exact edition key.
	 * @return array<string,mixed>
	 * @throws PreflightFailure If the site changed.
	 */
	public function state( string $edition ): array {
		if ( get_current_blog_id() !== $this->site ) {
			throw new PreflightFailure( 'unavailable' );
		}
		return $this->states[ $edition ] ??= ( new Registry( $edition ) )->read();
	}

	/** Recheck actual sources before publishing any markup or cache entries. */
	public function current(): bool {
		if ( $this->failed || get_current_blog_id() !== $this->site ) {
			return false;
		}
		if ( ! $this->states ) {
			return true;
		}
		$approved = Catalog::entries();
		foreach ( $this->states as $edition => $before ) {
			$id = $before['active']['id'] ?? '';
			if ( ! isset( $this->approved[ $id ] ) ) {
				continue;
			}
			$after = ( new Registry( $edition ) )->read();
			if ( ! isset( $approved[ $id ] ) || ( $after['active'] ?? null ) !== $before['active'] || ( $after['generation'] ?? null ) !== $before['generation'] ) {
				return false;
			}
			if ( isset( $this->tables[ $edition ] ) ) {
				if ( ( $after['copies'][ $id ] ?? null ) !== $before['copies'][ $id ] ) {
					return false;
				}
				// A table can be replaced without changing the registry.
				PassageReader::selected( $after );
			}
		}
		if ( get_current_blog_id() !== $this->site ) {
			return false;
		}
		$this->pending->commit();
		return true;
	}

	/**
	 * Derive the cache key from the active source and requested reading.
	 *
	 * @param array<string,mixed>       $state Registry snapshot.
	 * @param string                    $book Canonical book ID.
	 * @param array<int,array{int,int}> $ranges Inclusive chapter bounds.
	 * @param bool                      $marked Whether to prefer marked names.
	 */
	private static function key( array $state, string $book, array $ranges, bool $marked ): string {
		$id = $state['active']['id'];
		return hash( 'sha256', EditionContent::encode( array( 1, get_current_blog_id(), CachePolicy::generation(), $id, $state['active']['mode'], $state['generation'], $book, $ranges, $marked ) ) );
	}

	/**
	 * Record a validated same-chapter request without fetching text.
	 *
	 * @internal
	 * @param string $edition Exact edition key.
	 * @param string $book Canonical book ID.
	 * @param int    $chapter First chapter.
	 * @param int    $start First verse.
	 * @param int    $end Last verse, inclusive.
	 * @param bool   $marked Whether to prefer marked names.
	 */
	public function plan( string $edition, string $book, int $chapter, int $start, int $end, bool $marked ): void {
		$state = $this->state( $edition );
		if ( self::TABLE_MODE !== $state['active']['mode'] ) {
			return;
		}
		$key = self::key( $state, $book, array( $chapter => array( $start, $end ) ), $marked );
		if ( ! PassageCache::local( $key ) ) {
			$this->chapters[ "$edition/$book/$chapter" ][ $key ] = array( $start, $end );
		}
	}

	/**
	 * Read one bounded window without bridging unrequested gaps.
	 * The collector validates split rows, omissions, coverage, order and byte limits.
	 *
	 * @param PassageReader $reader Verified imported copy.
	 * @param string        $edition Exact edition key.
	 * @param string        $book Canonical book ID.
	 * @param int           $chapter First chapter.
	 * @param int           $start First verse.
	 * @param int           $end Last verse, inclusive.
	 * @param bool          $marked Whether to prefer marked names.
	 * @param string        $key Exact passage cache key.
	 * @param bool          $direct Whether the provider is disabled for this edition.
	 * @return list<array<string,mixed>>
	 * @throws PreflightFailure If the requested passage cannot be read safely.
	 */
	private function group( PassageReader $reader, string $edition, string $book, int $chapter, int $start, int $end, bool $marked, string $key, bool $direct ): array {
		if ( ! isset( $this->window[ $key ] ) ) {
			$chapter_keys = $this->chapters[ "$edition/$book/$chapter" ] ?? array();
			if ( ! isset( $chapter_keys[ $key ] ) || count( $chapter_keys ) < 2 ) {
				return self::collect( $reader, $book, array( $chapter => array( $start, $end ) ), $marked );
			}
			asort( $chapter_keys );
			$limit  = $end;
			$window = array( $key => true );
			foreach ( $chapter_keys as $other => list( $from, $to ) ) {
				if ( ( ! $direct && ! $this->pending->missed( $other ) ) || $from < $start || $from > $limit + 1 || $to - $start >= 64 ) {
					continue;
				}
				$limit            = max( $limit, $to );
				$window[ $other ] = true;
			}
			try {
				$this->rows   = self::collect( $reader, $book, array( $chapter => array( $start, $limit ) ), $marked );
				$this->window = $window;
			} catch ( PreflightFailure $failure ) {
				if ( 'too_large' !== $failure->getMessage() || $limit === $end ) {
					throw $failure;
				}
				return self::collect( $reader, $book, array( $chapter => array( $start, $end ) ), $marked );
			}
		}
		return array_values( array_filter( $this->rows, static fn( $row ) => $row['first'] <= $end && $row['last'] >= $start ) );
	}

	/**
	 * Read the exact edition and inclusive endpoints without substituting another source.
	 *
	 * @param string $edition Exact edition key.
	 * @param string $book Canonical book ID.
	 * @param int    $chapter First chapter.
	 * @param int    $start First verse.
	 * @param int    $last_chapter Final chapter.
	 * @param int    $end Last verse, inclusive.
	 * @param bool   $marked Whether to prefer marked names.
	 * @return array<string,mixed> Status and, on success, ordered plain data.
	 */
	public static function passage_v1( string $edition, string $book, int $chapter, int $start, int $last_chapter, int $end, bool $marked = false ): array {
		return self::read( $edition, $book, $chapter, $start, $last_chapter, $end, $marked, null );
	}

	/**
	 * Resolve a standalone passage or reuse an article snapshot.
	 *
	 * @internal
	 * @param string    $edition Exact edition key.
	 * @param string    $book Canonical book ID.
	 * @param int       $chapter First chapter.
	 * @param int       $start First verse.
	 * @param int       $last_chapter Final chapter.
	 * @param int       $end Last verse, inclusive.
	 * @param bool      $marked Whether to prefer marked names.
	 * @param self|null $article Article that must call current() before returning output.
	 * @return array<string,mixed>
	 */
	public static function read( string $edition, string $book, int $chapter, int $start, int $last_chapter, int $end, bool $marked, ?self $article ): array {
		global $wpdb;
		if ( ! preg_match( '/^[a-z][a-z0-9-]{0,31}\.[a-z]{2,3}(?:-[a-z]{4})?(?:-[a-z]{2}|-[0-9]{3})?\.[a-z0-9][a-z0-9-]{0,31}$/D', $edition )
			|| ! preg_match( '/^[A-Z0-9]{3}$/D', $book ) || $chapter < 1 || $last_chapter < $chapter || $last_chapter > 999
			|| min( $start, $end ) < 1 || max( $start, $end ) > 999 || ( $chapter === $last_chapter && $start > $end ) ) {
			return array( 'status' => 'invalid' );
		}
		$previous = $wpdb->suppress_errors();
		try {
			$state  = $article ? $article->state( $edition ) : ( new Registry( $edition ) )->read();
			$id     = $state['active']['id'] ?? '';
			$record = ( $article ? $article->approved : Catalog::entries() )[ $id ] ?? null;
			if ( ! $record || Catalog::key( $record ) !== $edition ) {
				return array( 'status' => 'unavailable' );
			}
			$bounds = $record['books'][ $book ] ?? null;
			if ( ! $bounds ) {
				return array( 'status' => 'partial' === $record['coverage'] ? 'missing' : 'invalid' );
			}
			if ( 0 === ( $bounds[ $chapter - 1 ] ?? null ) || 0 === ( $bounds[ $last_chapter - 1 ] ?? null ) ) {
				return array( 'status' => 'missing' );
			}
			if ( $start > ( $bounds[ $chapter - 1 ] ?? 0 ) || $end > ( $bounds[ $last_chapter - 1 ] ?? 0 ) ) {
				return array( 'status' => 'invalid' );
			}
			$ranges = array();
			$total  = 0;
			for ( $i = $chapter; $i <= $last_chapter; ++$i ) {
				$from = $i === $chapter ? $start : 1;
				$to   = $i === $last_chapter ? $end : $bounds[ $i - 1 ];
				if ( ! $to || ( isset( $record['gaps'] ) && EditionSource::has_gap( $record['gaps'], $book, $i, $from, $to ) ) ) {
					return array( 'status' => 'missing' );
				}
				$total += $to - $from + 1;
				if ( $total > 200 || count( $ranges ) >= 10 ) {
					return array( 'status' => 'too_large' );
				}
				$ranges[ $i ] = array( $from, $to );
			}
			if ( $article && self::TABLE_MODE === $state['active']['mode'] ) {
				$reader = $article->tables[ $edition ] ??= PassageReader::selected( $state );
			} else {
				$reader = PassageReader::selected( $state );
			}
			$key = self::key( $state, $book, $ranges, $marked );
			return PassageCache::remember(
				$key,
				$edition,
				static function ( bool $direct ) use ( $reader, $edition, $book, $ranges, $marked, $record, $article, $key, $chapter, $start, $end ) {
					$rows = $article && ( $direct || $article->pending->missed( $key ) ) && isset( $article->tables[ $edition ] ) && 1 === count( $ranges )
						? $article->group( $reader, $edition, $book, $chapter, $start, $end, $marked, $key, $direct )
						: self::collect( $reader, $book, $ranges, $marked );
					return array(
						'status'   => in_array( 'text', array_column( $rows, 'status' ), true ) ? 'present' : 'omitted',
						'edition'  => $edition,
						'revision' => $record['revision'],
						'book'     => $book,
						'rows'     => $rows,
					);
				},
				$article?->pending,
				$article->chapters[ "$edition/$book/$chapter" ] ?? array()
			);
		} catch ( \Throwable $error ) {
			if ( $article && ! ( $error instanceof PreflightFailure && 'too_large' === $error->getMessage() ) ) {
				$article->failed = true;
			}
			return array( 'status' => $error instanceof PreflightFailure && 'too_large' === $error->getMessage() ? 'too_large' : 'unavailable' );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Collect a complete passage within the reading limits.
	 *
	 * @param PassageReader             $reader Verified reader.
	 * @param string                    $book Book code.
	 * @param array<int,array{int,int}> $ranges Validated chapter bounds.
	 * @param bool                      $marked Prefer pronunciation marks.
	 * @return list<array<string,mixed>>
	 * @throws PreflightFailure When the requested text is unavailable or too large.
	 */
	private static function collect( PassageReader $reader, string $book, array $ranges, bool $marked ): array {
		$rows  = array();
		$bytes = 0;
		foreach ( $ranges as $chapter => list( $from, $to ) ) {
			$next = $from;
			$part = 0;
			foreach ( $reader->rows( $book, $chapter, $from, $to ) as $row ) {
				$first   = (int) $row[0];
				$last    = (int) $row[1];
				$current = (int) $row[2];
				$text    = $marked && '' !== ( $row[5] ?? '' ) ? $row[5] : ( $row[4] ?? '' );
				$bytes  += strlen( $text );
				if ( count( $rows ) >= 500 || $bytes > 262144 ) {
					throw new PreflightFailure( 'too_large' );
				}
				if ( $current && $part && $first === $next - 1 ) {
					if ( $current !== $part + 1 ) {
						throw new PreflightFailure( 'read_failed' );
					}
				} elseif ( 1 === $part || $current > 1 || max( $first, $from ) !== $next || $last < $next ) {
					throw new PreflightFailure( 'read_failed' );
				}
				if ( ! in_array( $row[3], array( 'omitted', 'text' ), true ) || ( 'omitted' === $row[3] ) !== ( '' === $text ) ) {
					throw new PreflightFailure( 'read_failed' );
				}
				$next   = $last + 1;
				$part   = $current;
				$rows[] = array(
					'chapter' => $chapter,
					'first'   => $first,
					'last'    => $last,
					'part'    => $part,
					'status'  => $row[3],
					'text'    => $text,
				);
			}
			if ( $next <= $to || 1 === $part ) {
				throw new PreflightFailure( 'read_failed' );
			}
		}
		return $rows;
	}
}
