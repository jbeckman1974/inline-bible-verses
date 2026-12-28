<?php
/**
 * Bounded request reuse. A site can also opt in to persistent object caching.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

use InlineBibleVerses\CachePolicy;

/** Reuse verified readings within a request or in an optional provider. */
final class PassageCache {
	private const GROUP = 'ibverses_passages_v1';
	private const TTL   = 300;
	/**
	 * Request-local encoded readings.
	 *
	 * @var array<string,string>
	 */
	private static array $local = array();

	/**
	 * Encoded passages and whether each needs a provider write.
	 *
	 * @var array<string,array{string,bool}>
	 */
	private array $pending = array();

	/**
	 * Total bytes awaiting publication.
	 *
	 * @var int
	 */
	private int $bytes = 0;

	/**
	 * Verified hits and known misses from the current provider batch.
	 *
	 * @var array<string,string|false>
	 */
	private array $batch = array();

	/**
	 * Check for a missing or rejected signed item.
	 *
	 * @internal
	 * @param string $key Exact passage cache key.
	 */
	public function missed( string $key ): bool {
		return false === ( $this->batch[ $key ] ?? null );
	}

	/**
	 * Verify the key and size before accepting provider data.
	 *
	 * @param string $key Exact passage cache key.
	 * @param mixed  $item Untrusted provider response.
	 */
	private static function verify( string $key, mixed $item ): string|false {
		if ( is_string( $item ) && strlen( $item ) <= 262208 ) {
			$data = substr( $item, 64 );
			if ( hash_equals( hash_hmac( 'sha256', $key . $data, wp_salt() ), substr( $item, 0, 64 ) ) ) {
				return $data;
			}
		}
		return false;
	}

	/**
	 * Fetch a bounded group when rendering reaches its first key.
	 *
	 * @param string                       $key Exact passage cache key.
	 * @param array<string,array{int,int}> $neighbors Eligible requests in reading order from the same edition and chapter.
	 */
	private function fetch( string $key, array $neighbors ): string|false {
		if ( isset( $this->batch[ $key ] ) ) {
			return $this->batch[ $key ];
		}
		if ( isset( $neighbors[ $key ] ) && count( $neighbors ) > 1 && wp_cache_supports( 'get_multiple' ) ) {
			$keys = array_keys( $neighbors );
			$keys = array_slice( $keys, (int) array_search( $key, $keys, true ), 8 );
			if ( count( $keys ) > 1 ) {
				$this->batch = array();
				$items       = wp_cache_get_multiple( $keys, self::GROUP );
				foreach ( $keys as $id ) {
					$this->batch[ $id ] = self::verify( $id, $items[ $id ] ?? false );
				}
				return $this->batch[ $key ];
			}
		}
		return self::verify( $key, wp_cache_get( $key, self::GROUP ) );
	}

	/**
	 * Check whether a request already has a local result.
	 *
	 * @internal
	 * @param string $key Exact passage cache key.
	 */
	public static function local( string $key ): bool {
		return isset( self::$local[ $key ] );
	}

	/** Called only after the entire article passes its closing source checks. */
	public function commit(): void {
		foreach ( $this->pending as $key => list( $encoded, $write ) ) {
			self::store( $key, $encoded, $write );
		}
		$this->pending = array();
		$this->bytes   = 0;
	}

	/**
	 * Load or reuse a passage and defer article writes until validation.
	 *
	 * @param string                       $key Exact passage cache key.
	 * @param string                       $edition Exact edition key.
	 * @param callable                     $read Read the verified source on a miss.
	 * @param self|null                    $article Pending writes for this article.
	 * @param array<string,array{int,int}> $neighbors Eligible requests in reading order from the same edition and chapter.
	 * @return array<string,mixed>
	 * @throws PreflightFailure If the encoded passage exceeds the byte limit.
	 */
	public static function remember( string $key, string $edition, callable $read, ?self $article = null, array $neighbors = array() ): array {
		if ( isset( self::$local[ $key ] ) ) {
			return json_decode( self::$local[ $key ], true, 16, JSON_THROW_ON_ERROR );
		}
		$persistent = false;
		$direct     = false;
		$encoded    = false;
		try {
			/** Opt in globally or by exact edition key. The default is request-local. */
			$persistent = wp_using_ext_object_cache() && CachePolicy::persistent( $edition );
			$direct     = ! $persistent;
			if ( $persistent ) {
				$encoded = $article ? $article->fetch( $key, $neighbors ) : self::verify( $key, wp_cache_get( $key, self::GROUP ) );
			}
		} catch ( \Throwable $failure ) {
			$persistent = false;
		}
		$write = $persistent && false === $encoded;
		if ( false === $encoded ) {
			$value   = $read( $direct );
			$encoded = EditionContent::encode( $value, true );
			if ( strlen( $encoded ) > 262144 ) {
				throw new PreflightFailure( 'too_large' );
			}
		}
		if ( ! $article ) {
			self::store( $key, $encoded, $write );
		} elseif ( $article->bytes + strlen( $encoded ) <= 524288 && count( $article->pending ) < 64 ) {
			$article->bytes          += strlen( $encoded );
			$article->pending[ $key ] = array( $encoded, $write );
		}
		return json_decode( $encoded, true, 16, JSON_THROW_ON_ERROR );
	}

	/**
	 * Publish a verified reading locally and optionally to the provider.
	 *
	 * @param string $key     Exact passage cache key.
	 * @param string $encoded Encoded passage.
	 * @param bool   $write   Whether to write to the provider.
	 */
	private static function store( string $key, string $encoded, bool $write ): void {
		if ( count( self::$local ) >= 16 ) {
			array_shift( self::$local );
		}
		self::$local[ $key ] = $encoded;
		if ( $write ) {
			try {
				$item = hash_hmac( 'sha256', $key . $encoded, wp_salt() ) . $encoded;
				wp_cache_set( $key, $item, self::GROUP, self::TTL );
			} catch ( \Throwable $failure ) {
				// The request-local entry remains available.
				return;
			}
		}
	}
}
