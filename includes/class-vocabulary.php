<?php
/**
 * Reference languages and verified publication labels, separate from verse data.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\References\BookNames;
use InlineBibleVerses\Storage\Catalog;
use InlineBibleVerses\Storage\EditionContent;
use InlineBibleVerses\Storage\PreflightFailure;
use InlineBibleVerses\Storage\Registry;

/** Resolve aliases by book identifier before either scanner sees a name. */
final class Vocabulary {
	public const OPTION   = 'ibverses_recognition';
	public const EDITS    = 'ibverses_aliases';
	private const INDEX   = 'ibverses_book_names';
	private const PRIMARY = array( 'toc2', 'toc1', 'toc3', 'h' );

	/**
	 * Unsaved settings for one admin preview.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $draft = null;
	/**
	 * Compiled dictionaries for this request.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static array $compiled = array();

	/**
	 * Validate the same language tag subset as imported editions.
	 *
	 * @param mixed $tag Language tag.
	 */
	public static function tag( $tag ): bool {
		return is_string( $tag ) && 1 === preg_match( '/^[a-z]{2,3}(?:-[a-z]{4})?(?:-[a-z]{2}|-[0-9]{3})?$/D', $tag );
	}

	/**
	 * No markup, control characters, arbitrary patterns or numeric-only names.
	 *
	 * @param mixed $name A literal label.
	 */
	public static function valid( $name ): bool {
		return is_string( $name ) && strlen( $name ) <= 320 && trim( $name ) === $name &&
			1 === preg_match( '/^[\p{L}\p{N}]/u', $name ) && ! preg_match( '/ {9}|\.\./', $name ) &&
			1 === preg_match( "/\\A[\\p{L}\\p{M}\\p{N} .'’ʼ‐‑-]{1,80}\\z/u", $name ) && 1 === preg_match( '/\p{L}/u', $name );
	}

	/**
	 * Retain the existing settings record for straightforward rollback.
	 *
	 * @param string $legacy Established English or Spanish preference.
	 * @return array<string,mixed>
	 */
	public static function preferences( string $legacy ): array {
		$value = get_option( self::OPTION );
		if ( is_array( $value ) && self::tag( $value['language'] ?? null ) &&
			is_array( $value['languages'] ?? null ) && count( $value['languages'] ) <= 11 &&
			array_values( array_filter( $value['languages'], array( self::class, 'tag' ) ) ) === $value['languages'] &&
			in_array( $value['separator'] ?? null, array( ':', ',' ), true ) && is_bool( $value['comma'] ?? null ) ) {
			return array_intersect_key( $value, array_flip( array( 'language', 'languages', 'separator', 'comma' ) ) );
		}
		return array(
			'language'  => $legacy,
			'languages' => array(),
			'separator' => ':',
			'comma'     => false,
		);
	}

	/**
	 * Only the settings page may supply a temporary preview.
	 *
	 * @param array<string,mixed>|null $options Validated form choices.
	 */
	public static function preview( ?array $options ): void {
		self::$draft    = $options;
		self::$compiled = array();
		BookNames::reset();
	}

	/**
	 * Use the preview values only during an explicit settings preview.
	 *
	 * @return array<string,mixed>
	 */
	public static function options(): array {
		return self::$draft ?? Settings::read();
	}

	/**
	 * Discard the derived index before changing any active source. An interrupted
	 * write then falls back to the live registry. All writers hold the site lock.
	 *
	 * @throws PreflightFailure If a stale index would survive the operation.
	 */
	public static function invalidate(): void {
		self::preview( null );
		// A failed delete can still cache an option as absent. Replace the array
		// with a non-array first so readers use the live registry until rebuild.
		if ( is_array( get_option( self::INDEX ) ) && ! update_option( self::INDEX, 'refresh', false ) ) {
			throw new PreflightFailure( 'storage_failed' );
		}
	}

	/**
	 * Keep a disabled name while any stored revision can supply it. Site aliases
	 * and built-in names exist independently of the imported editions.
	 *
	 * @throws PreflightFailure If an obsolete decision could not be removed.
	 */
	public static function prune(): void {
		$edits = self::edits();
		$check = array();
		foreach ( $edits as $index => $edit ) {
			if ( 'disable' !== $edit['mode'] || self::valid( $edit['restore'] ?? null ) ) {
				continue;
			}
			$lang = $edit['lang'];
			$book = $edit['book'];
			$name = BookNames::key( $edit['name'] );
			if ( ! in_array( $name, array_map( array( BookNames::class, 'key' ), BookNames::builtin( $lang )[ $book ] ?? array() ), true ) ) {
				$check[ $lang ][ $book ][ $name ] = $index;
			}
		}
		if ( ! $check ) {
			return;
		}
		// Include staged and superseded revisions, even when a catalog filter hides them.
		foreach ( Registry::keys() as $key ) {
			$lang = explode( '.', $key )[1] ?? '';
			if ( ! isset( $check[ $lang ] ) ) {
				continue;
			}
			$state = ( new Registry( $key ) )->read();
			foreach ( $state['copies'] as $copy ) {
				if ( ! EditionContent::verified_labels( $copy ) ) {
					// Preserve uncertain decisions until this language can be verified.
					unset( $check[ $lang ] );
					break;
				}
				foreach ( self::markers( $copy ) as $book => $markers ) {
					if ( ! isset( $check[ $lang ][ $book ] ) ) {
						continue;
					}
					foreach ( self::PRIMARY as $marker ) {
						$word = $markers[ $marker ] ?? '';
						if ( self::valid( $word ) && $word !== $book ) {
							unset( $check[ $lang ][ $book ][ BookNames::key( $word ) ] );
						}
					}
				}
			}
		}
		$keep = $edits;
		foreach ( $check as $books ) {
			foreach ( $books as $names ) {
				foreach ( $names as $index ) {
					unset( $keep[ $index ] );
				}
			}
		}
		if ( $keep !== $edits ) {
			if ( ! update_option( self::EDITS, array_values( $keep ), false ) ) {
				throw new PreflightFailure( 'storage_failed' );
			}
			if ( ! $keep ) {
				// Even if housekeeping fails, no obsolete name remains in the database.
				delete_option( self::EDITS );
			}
			self::preview( null );
		}
	}

	/**
	 * Use the recorded fields, or the two original labels for an older import.
	 *
	 * @param array<string,mixed> $copy Verified revision.
	 * @return array<string,array<string,string>>
	 */
	private static function markers( array $copy ): array {
		$names = EditionContent::source_names( $copy );
		foreach ( $copy['labels']['names'] as $book => $labels ) {
			$names[ $book ] ??= array(
				'toc1' => $labels[0],
				'toc2' => $labels[1],
			);
		}
		return $names;
	}

	/**
	 * Copy names only on activation, edition changes or a successful refresh.
	 * Do not scan every revision or any verse tables while rendering a post.
	 */
	public static function rebuild(): void {
		self::preview( null );
		try {
			$sources = self::collect();
			if ( ! update_option( self::INDEX, $sources, false ) && get_option( self::INDEX ) !== $sources ) {
				delete_option( self::INDEX );
			}
		} catch ( \Throwable $failure ) {
			delete_option( self::INDEX );
		}
	}

	/**
	 * Active labels grouped by language and edition.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function collect(): array {
		$sources = array();
		$entries = Catalog::entries();
		foreach ( Settings::active() as $key => $active ) {
			$id     = $active['id'];
			$record = $entries[ $id ] ?? null;
			$state  = ( new Registry( $key ) )->read();
			$copy   = $state['copies'][ $id ] ?? null;
			if ( ! $copy || ! $record || ( $state['active']['id'] ?? '' ) !== $id || ! EditionContent::verified_labels( $copy ) ) {
				continue;
			}
			foreach ( self::markers( $copy ) as $book => $fields ) {
				if ( ! isset( $record['books'][ $book ] ) ) {
					continue;
				}
				$sources[ $record['language'] ][ $key ][ $book ] = array_intersect_key( $fields, array_flip( array( 'h', 'toc1', 'toc2', 'toc3', 'toca1', 'toca2', 'toca3' ) ) );
			}
		}
		return $sources;
	}

	/**
	 * Look up the compact index of active book names.
	 *
	 * @return array<string,mixed>
	 */
	public static function sources(): array {
		$index = get_option( self::INDEX );
		if ( is_array( $index ) ) {
			return $index;
		}
		try {
			// A replacement build can serve readers before its first admin request.
			return self::collect();
		} catch ( \Throwable $failure ) {
			return array();
		}
	}

	/**
	 * Only bounded, well-formed local decisions.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function edits(): array {
		$edits = get_option( self::EDITS );
		$valid = array();
		foreach ( is_array( $edits ) ? array_slice( $edits, 0, 512 ) : array() as $edit ) {
			if ( is_array( $edit ) && self::tag( $edit['lang'] ?? null ) && self::valid( $edit['name'] ?? null ) &&
				is_string( $edit['book'] ?? null ) && preg_match( '/^(?![0-9]{3}$)[A-Z0-9]{3}$/D', $edit['book'] ) &&
				in_array( $edit['mode'] ?? '', array( 'add', 'disable' ), true ) ) {
				$valid[] = $edit;
			}
		}
		return $valid;
	}

	/**
	 * Primary names have display priority. Alternate-language labels are review only.
	 *
	 * @param string $lang Reference language.
	 * @return array<string,array<string,array<string,string>>> Book, literal name, source keys.
	 */
	public static function entries( string $lang ): array {
		$result = array();
		foreach ( BookNames::builtin( $lang ) as $book => $words ) {
			foreach ( $words as $word ) {
				$result[ $book ][ $word ]['builtin'] = 'builtin';
			}
		}
		foreach ( self::sources()[ $lang ] ?? array() as $source => $books ) {
			foreach ( $books as $book => $markers ) {
				if ( ! preg_match( '/^(?![0-9]{3}$)[A-Z0-9]{3}$/D', (string) $book ) || ! is_array( $markers ) ) {
					continue;
				}
				$result[ $book ] ??= array();
				foreach ( self::PRIMARY as $marker ) {
					$word = $markers[ $marker ] ?? '';
					if ( self::valid( $word ) && $word !== $book ) {
						$result[ $book ][ $word ][ $source ] = $marker;
					}
				}
			}
		}
		foreach ( self::edits() as $edit ) {
			if ( $lang === $edit['lang'] && 'add' === $edit['mode'] ) {
				$result[ $edit['book'] ][ $edit['name'] ]['manual'] = 'manual';
			}
		}
		return $result;
	}

	/**
	 * Combine only enabled dictionaries and block every ambiguous spelling.
	 *
	 * @param string $language Primary language.
	 * @return array<string,mixed>
	 */
	public static function resolve( string $language ): array {
		$site = get_current_blog_id() . '/' . $language;
		if ( isset( self::$compiled[ $site ] ) ) {
			return self::$compiled[ $site ];
		}
		$by_name  = array();
		$disabled = array();
		$all      = array();
		$display  = array();
		$blocked  = array();
		foreach ( self::edits() as $edit ) {
			if ( 'disable' === $edit['mode'] ) {
				$disabled[ $edit['lang'] ][ $edit['book'] ][ BookNames::key( $edit['name'] ) ] = true;
			}
		}
		$languages = array_unique( array_merge( array( $language ), self::options()['languages'] ) );
		foreach ( $languages as $lang ) {
			$builtin = BookNames::builtin( $lang );
			foreach ( self::entries( $lang ) as $book => $names ) {
				foreach ( $names as $name => $origin ) {
					$key = BookNames::key( $name );
					if ( isset( $disabled[ $lang ][ $book ][ $key ] ) ) {
						$blocked[ $key ] = $name;
						continue;
					}
					$by_name[ $key ][ $book ][ $lang ] = $name;

					$all[ $book ][ $key ] ??= $name;
					if ( $language === $lang && ! isset( $builtin[ $book ][1] ) && $name !== $book ) {
						$display[ $book ][0] ??= $name;
						if ( in_array( 'toc3', $origin, true ) ) {
							$display[ $book ][1] ??= $name;
						}
					}
				}
				if ( $language === $lang && isset( $builtin[ $book ][1] ) ) {
					$display[ $book ] = array_slice( $builtin[ $book ], 0, 3 );
				}
			}
		}
		$conflicts = array();
		foreach ( $by_name as $key => $books ) {
			if ( count( $books ) > 1 ) {
				$conflicts[ $key ] = $books;
				$blocked[ $key ]   = current( current( $books ) );
			} else {
				unset( $blocked[ $key ] );
			}
		}
		$labels = array();
		foreach ( $all as $book => $names ) {
			$allowed = array_diff_key( $names, $conflicts );
			if ( ! $allowed ) {
				continue;
			}
			if ( array( $book ) === array_values( $allowed ) ) {
				$labels[ $book ] = array( $book );
				continue;
			}
			$first = current( $allowed );
			$slots = array();
			foreach ( array( 0, 1, 2 ) as $index ) {
				$name    = $display[ $book ][ $index ] ?? '';
				$slots[] = $allowed[ BookNames::key( $name ) ] ?? $slots[1] ?? $first;
			}
			$labels[ $book ] = array_merge( $slots, array_values( array_diff( $allowed, $slots ) ) );
		}
		self::$compiled[ $site ] = array(
			'labels'    => $labels,
			'blocked'   => array_values( $blocked ),
			'conflicts' => $conflicts,
		);
		return self::$compiled[ $site ];
	}

	/**
	 * Return the unambiguous display names and accepted aliases.
	 *
	 * @param string $language Primary language.
	 * @return array<string,list<string>>
	 */
	public static function labels( string $language ): array {
		return self::resolve( $language )['labels'];
	}

	/**
	 * Identify unsafe names for editor guidance.
	 *
	 * @param string $language Primary language.
	 * @return list<string>
	 */
	public static function blocked( string $language ): array {
		return self::resolve( $language )['blocked'];
	}
}
