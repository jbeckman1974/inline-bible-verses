<?php
/**
 * Resolve one scan against a site's explicit translation choices.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\References;

use InlineBibleVerses\Library;
use InlineBibleVerses\Storage\Catalog;
use InlineBibleVerses\Storage\EditionSource;
use InlineBibleVerses\Storage\Registry;
use InlineBibleVerses\Storage\PassageReader;

/** Per-scan state, never retained across requests or changes to site settings. */
final class Resolver {
	/**
	 * Approved records keyed by immutable revision identity.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $approved;
	/**
	 * Suggested codes are for reporting ambiguity only.
	 *
	 * @var array<string,array<string,bool>>
	 */
	private array $suggestions = array();
	/**
	 * Explicit site bindings, with an empty key value reserved for conflicts.
	 *
	 * @var array<string,string>
	 */
	private array $bindings = array();
	/**
	 * Snapshot of each referenced active approval during this scan.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $active = array();
	/**
	 * Exact site default, or an empty string when unassigned.
	 *
	 * @var string
	 */
	private string $default;
	/**
	 * Prefer pronunciation marks when supplied by the edition.
	 *
	 * @var bool
	 */
	private bool $marked;
	/**
	 * Passage requests made by this scan.
	 *
	 * @var int
	 */
	private int $reads = 0;
	/**
	 * Encoded bytes consumed by this scan.
	 *
	 * @var int
	 */
	private int $bytes = 0;

	/**
	 * Request-local range results for a single article.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $parts = array();

	/**
	 * Only the display path may reuse verified article sources.
	 *
	 * @var Library|null
	 */
	private ?Library $article;

	/**
	 * Pin the operator choices for the duration of one scan.
	 *
	 * @param array<string,mixed> $options Site-managed exact keys and code bindings.
	 * @param bool                $display Pin active revisions and reuse lookups during display.
	 * @throws \InvalidArgumentException When the binding map is malformed.
	 */
	public function __construct( array $options, bool $display = false ) {
		$this->article = $display ? new Library() : null;
		$this->default = $options['default'] ?? '';
		$this->marked  = $options['marked'] ?? false;
		$bindings      = $options['bindings'] ?? array();
		if ( ! is_array( $bindings ) || count( $bindings ) > 500 ) {
			throw new \InvalidArgumentException( 'invalid_bindings' );
		}
		foreach ( $bindings as $code => $key ) {
			if ( ! is_string( $code ) || ! preg_match( '/^[A-Za-z][A-Za-z0-9-]{1,15}$/D', $code ) || ! is_string( $key ) || '' === $key ) {
				throw new \InvalidArgumentException( 'invalid_binding' );
			}
			$code = strtoupper( $code );
			if ( isset( $this->bindings[ $code ] ) && $this->bindings[ $code ] !== $key ) {
				$this->bindings[ $code ] = '';
				continue;
			}
			$this->bindings[ $code ] = $key;
		}
		$this->approved = $this->article?->catalog() ?? Catalog::entries();
		foreach ( $this->approved as $entry ) {
			$this->suggestions[ $entry['code'] ][ Catalog::key( $entry ) ] = true;
		}
	}

	/**
	 * Resolve only an exact approved key. Catalog suggestions never reassign a code.
	 *
	 * @param string $code Explicit normalized code or an empty string for the default.
	 * @return array<string,mixed>
	 */
	private function edition( string $code ): array {
		if ( '' !== $code && ! isset( $this->bindings[ $code ] ) ) {
			$count = count( $this->suggestions[ $code ] ?? array() );
			return array( 'status' => $count > 1 ? 'ambiguous' : ( $count ? 'unbound' : 'unavailable' ) );
		}
		$key = '' === $code ? $this->default : $this->bindings[ $code ];
		if ( '' === $key ) {
			return array( 'status' => '' === $code ? 'no_default' : 'ambiguous' );
		}
		if ( ! isset( $this->active[ $key ] ) ) {
			if ( strlen( $key ) > 80 || ! preg_match( '/^[a-z][a-z0-9-]*\.[a-z0-9-]+\.[a-z0-9-]+$/D', $key ) ) {
				return array( 'status' => 'unavailable' );
			}
			$registry = $this->article?->state( $key ) ?? ( new Registry( $key ) )->read();
			$id       = $registry['active']['id'] ?? '';
			$entry    = $this->approved[ $id ] ?? null;
			if ( Registry::TABLE_MODE !== ( $registry['active']['mode'] ?? null ) || ! isset( $registry['copies'][ $id ] ) ||
				! $entry || Catalog::key( $entry ) !== $key ) {
				return array( 'status' => 'unavailable' );
			}
			$this->active[ $key ] = $entry;
		}
		$entry = $this->active[ $key ];
		if ( '' !== $code && $code !== $entry['code'] && ! str_starts_with( $code, $entry['code'] . '-' ) ) {
			return array( 'status' => 'unavailable' );
		}
		return $entry;
	}

	/**
	 * Author guidance receives only validated bounds, explicit codes and omissions.
	 * The public renderer always checks the real source again.
	 *
	 * @return array<string,mixed>
	 */
	public function advice(): array {
		if ( ! $this->article || count( $this->bindings ) > 32 ) {
			return array();
		}
		$profiles = array();
		$codes    = array();
		$choices  = array();
		foreach ( array_merge( array( '' ), array_keys( $this->bindings ) ) as $code ) {
			$entry = $this->edition( $code );
			if ( isset( $entry['status'] ) ) {
				continue;
			}
			$key = Catalog::key( $entry );
			if ( ! isset( $profiles[ $key ] ) ) {
				try {
					$state            = $this->article->state( $key );
					$reader           = PassageReader::selected( $state );
					$profiles[ $key ] = array(
						'books'     => $entry['books'],
						'omissions' => $reader->omissions(),
					);
					if ( isset( $entry['gaps'] ) ) {
						$profiles[ $key ]['gaps'] = $entry['gaps'];
					}
				} catch ( \Throwable $failure ) {
					continue;
				}
			}
			$codes[ $code ] = $key;
			if ( '' !== $code ) {
				$choices[ $code ] = $code . ' (' . $entry['language'] . ')';
			}
		}
		return $this->current() ? array(
			'profiles'   => $profiles,
			'codes'      => $codes,
			'editions'   => $choices,
			'hasDefault' => isset( $codes[''] ),
		) : array();
	}

	/** Abort the whole article if an approval was removed or a source changed during rendering. */
	public function current(): bool {
		return $this->article?->current() ?? true;
	}

	/**
	 * Validate all list entries before fetching text, including the aggregate position limit.
	 *
	 * @param array<string,mixed>          $entry Active record.
	 * @param string                       $book Book ID.
	 * @param list<array{int,int,int,int}> $ranges Inclusive bounds in author order.
	 */
	private static function validate( array $entry, string $book, array $ranges ): string {
		$limits   = $entry['books'][ $book ];
		$total    = 0;
		$chapters = array();
		foreach ( $ranges as list( $chapter, $verse, $last, $end ) ) {
			if ( ! isset( $limits[ $chapter - 1 ], $limits[ $last - 1 ] ) ) {
				return 'invalid_chapter';
			}
			if ( ! $limits[ $chapter - 1 ] || ! $limits[ $last - 1 ] ) {
				return 'missing';
			}
			if ( $verse < 1 || $end < 1 || $verse > $limits[ $chapter - 1 ] || $end > $limits[ $last - 1 ] ) {
				return 'invalid_verse';
			}
			if ( $chapter > $last || ( $chapter === $last && $verse > $end ) ) {
				return 'reversed';
			}
			for ( $i = $chapter; $i <= $last; ++$i ) {
				$from = $i === $chapter ? $verse : 1;
				$to   = $i === $last ? $end : $limits[ $i - 1 ];
				if ( ! $to || ( isset( $entry['gaps'] ) && EditionSource::has_gap( $entry['gaps'], $book, $i, $from, $to ) ) ) {
					return 'missing';
				}
				$chapters[ $i ] = true;
				$total         += $to - $from + 1;
				if ( $total > 200 || count( $chapters ) > 10 ) {
					return 'too_large';
				}
			}
		}
		return '';
	}

	/**
	 * Plan only simple, valid citations. Lists and chapter breaks keep the normal reader.
	 *
	 * @param list<array<string,mixed>> $hits Complete eligible parser matches.
	 */
	public function plan( array $hits ): void {
		if ( ! $this->article || count( $hits ) < 2 || count( $hits ) > 64 ) {
			return;
		}
		$unique = array();
		foreach ( $hits as $hit ) {
			if ( 1 !== count( $hit['ranges'] ) ) {
				return;
			}
			$unique[ $hit['code'] . '/' . $hit['book'] . '/' . implode( '/', $hit['ranges'][0] ) ] = $hit;
		}
		if ( count( $unique ) < 2 ) {
			return;
		}
		foreach ( $unique as $hit ) {
			list( $chapter, $start, $last, $end ) = $hit['ranges'][0];
			if ( $chapter !== $last ) {
				continue;
			}
			$entry = $this->edition( $hit['code'] );
			$book  = $hit['book'];
			if ( isset( $entry['books'][ $book ] ) && '' === self::validate( $entry, $book, $hit['ranges'] ) ) {
				$this->article->plan( Catalog::key( $entry ), $book, $chapter, $start, $end, $this->marked );
			}
		}
	}

	/**
	 * One failed item rejects the entire citation. Nothing else can fill an omission.
	 *
	 * @param array<string,mixed> $candidate Internal parser result.
	 * @return array<string,mixed>
	 */
	public function resolve( array $candidate ): array {
		$entry = $this->edition( $candidate['code'] );
		if ( isset( $entry['status'] ) ) {
			return $entry;
		}
		$book   = $candidate['book'];
		$limits = $entry['books'][ $book ] ?? null;
		if ( ! $limits ) {
			return array( 'status' => 'partial' === $entry['coverage'] ? 'missing' : 'invalid_book' );
		}
		$reason = self::validate( $entry, $book, $candidate['ranges'] );
		if ( '' !== $reason ) {
			return array( 'status' => $reason );
		}
		$key  = Catalog::key( $entry );
		$rows = array();
		foreach ( $candidate['ranges'] as list( $chapter, $verse, $last, $end ) ) {
			// The catalog ID pins translation, language, edition and revision.
			$identity = $this->article ? $this->article->state( $key )['active']['id'] : '';
			$group    = implode( '/', array( $identity, $book, $chapter, $verse, $last, $end, (int) $this->marked ) );
			if ( $this->bytes >= 524288 ) {
				return array( 'status' => 'too_large' );
			}
			if ( isset( $this->parts[ $group ] ) ) {
				$part = $this->parts[ $group ];
			} else {
				if ( ++$this->reads > 64 ) {
					return array( 'status' => 'too_large' );
				}
				$part = Library::read( $key, $book, $chapter, $verse, $last, $end, $this->marked, $this->article );
				if ( $this->article ) {
					$this->parts[ $group ] = $part;
				}
			}
			if ( ! in_array( $part['status'], array( 'present', 'omitted' ), true ) ) {
				return array( 'status' => $part['status'] );
			}
			if ( $part['revision'] !== $entry['revision'] || $part['edition'] !== $key ) {
				return array( 'status' => 'unavailable' );
			}
			$encoded = wp_json_encode( $part, JSON_UNESCAPED_UNICODE );
			if ( false === $encoded ) {
				return array( 'status' => 'unavailable' );
			}
			$this->bytes += strlen( $encoded );
			if ( $this->bytes > 524288 || count( $rows ) + count( $part['rows'] ) > 500 ) {
				return array( 'status' => 'too_large' );
			}
			foreach ( $part['rows'] as $row ) {
				if ( $row['last'] > $row['first'] && end( $rows ) === $row ) {
					continue;
				}
				$rows[] = $row;
			}
		}
		return array(
			'status'       => in_array( 'text', array_column( $rows, 'status' ), true ) ? 'present' : 'omitted',
			'edition'      => $key,
			'edition_code' => $entry['code'],
			'language'     => $entry['language'],
			'revision'     => $entry['revision'],
			'rows'         => $rows,
		);
	}
}
