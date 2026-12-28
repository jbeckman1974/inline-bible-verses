<?php
/**
 * Literal names and fixed built-in vocabularies. No patterns from imports.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\References;

use InlineBibleVerses\Vocabulary;

/** Maps a book label to its USFM identifier, independently of edition codes. */
final class BookNames {
	/**
	 * Additional USFM book identifiers, matched literally in either vocabulary.
	 * PSS collides with the English Psalms abbreviation and uses a full name.
	 */
	private const IDENTIFIERS = array(
		'TOB',
		'JDT',
		'ESG',
		'WIS',
		'SIR',
		'BAR',
		'LJE',
		'S3Y',
		'SUS',
		'BEL',
		'1MA',
		'2MA',
		'3MA',
		'4MA',
		'1ES',
		'2ES',
		'MAN',
		'PS2',
		'ODA',
		'EZA',
		'5EZ',
		'6EZ',
		'DAG',
		'PS3',
		'2BA',
		'LBA',
		'JUB',
		'ENO',
		'1MQ',
		'2MQ',
		'3MQ',
		'REP',
		'4BA',
		'LAO',
	);

	/**
	 * Dictionary rows grouped by language, then by USFM identifier.
	 *
	 * @var array<string,array<string,list<string>>>
	 */
	private static array $books = array();

	/**
	 * Request-local index. A blank identifier reserves an ambiguous name.
	 *
	 * @var array<string,array{names:array<string,string>,literal:array<string,bool>,width:int}>
	 */
	private static array $indexes = array();

	/** Clear derived names when a site, source or preview selection changes. */
	public static function reset(): void {
		self::$indexes = array();
	}

	/**
	 * Load one vocabulary from a closed list of paths.
	 *
	 * @param string $language Language tag.
	 * @return array<string,list<string>>
	 */
	public static function builtin( string $language ): array {
		if ( ! isset( self::$books[ $language ] ) ) {
			$labels = match ( $language ) {
				'en' => require __DIR__ . '/books-en.php',
				'es' => require __DIR__ . '/books-es.php',
				'de' => require __DIR__ . '/books-de.php',
				'fr' => require __DIR__ . '/books-fr.php',
				'it' => require __DIR__ . '/books-it.php',
				'zh-hans' => require __DIR__ . '/books-zh-hans.php',
				'zh-hant' => require __DIR__ . '/books-zh-hant.php',
				default => array(),
			};
			if ( ! $labels ) {
				return array();
			}
			foreach ( self::IDENTIFIERS as $id ) {
				$labels[ $id ] ??= array( $id );
			}
			self::$books[ $language ] = $labels;
		}
		return self::$books[ $language ];
	}

	/**
	 * Full, abbreviated, short, then aliases. Never use an unresolved name.
	 *
	 * @param string $language Primary reference language.
	 * @return array<string,list<string>>
	 */
	public static function labels( string $language ): array {
		return Vocabulary::labels( $language );
	}

	/**
	 * Compare labels without altering offsets in the source. Share this key with
	 * the review panel. Without mbstring, keep non-ASCII case exact in both runtimes.
	 *
	 * @param string $name Book label.
	 */
	public static function key( string $name ): string {
		$name = trim( (string) preg_replace( '/\h+/u', ' ', $name ) );
		$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtr( $name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
		$name = strtr(
			$name,
			array(
				'’' => "'",
				'‘' => "'",
				'ς' => 'σ',
			)
		);
		$name = (string) preg_replace( '/\.$/D', '', $name );
		if ( preg_match( '/^i{1,3} /', $name, $roman ) ) {
			$name = ( strlen( $roman[0] ) - 1 ) . substr( $name, strlen( $roman[0] ) );
		}
		return (string) preg_replace( '/^([1-5])\.? *(?=\p{L})/u', '$1', $name );
	}

	/**
	 * Build a literal lookup, never a growing regular expression.
	 *
	 * @param string $language Primary reference language.
	 * @return array{names:array<string,string>,literal:array<string,bool>,width:int}
	 */
	private static function index( string $language ): array {
		$site = get_current_blog_id() . '/' . $language;
		if ( ! isset( self::$indexes[ $site ] ) ) {
			$names   = array();
			$literal = array();
			foreach ( self::labels( $language ) as $id => $labels ) {
				if ( in_array( $id, $labels, true ) ) {
					$literal[ $id ] = true;
				}
				foreach ( array_unique( $labels ) as $label ) {
					if ( '' !== $label ) {
						$key           = self::key( $label );
						$names[ $key ] = isset( $names[ $key ] ) && $names[ $key ] !== $id ? '' : $id;
					}
				}
			}
			foreach ( Vocabulary::blocked( $language ) as $label ) {
				$names[ self::key( $label ) ] = '';
			}
			// Allow one extra token for a spaced or Roman numeral before the name.
			$width = 1;
			foreach ( array_keys( $names ) as $key ) {
				$width = max( $width, 1 + (int) preg_match_all( '~[\p{L}\p{N}]+~u', $key ) );
			}
			self::$indexes[ $site ] = array(
				'names'   => $names,
				'literal' => $literal,
				'width'   => $width,
			);
		}
		return self::$indexes[ $site ];
	}

	/**
	 * Find the longest known label before a numeric pair, including blocked ones.
	 * Looking back at most one citation bounds work even for a large dictionary.
	 *
	 * @param string $text Original prose.
	 * @param int    $at Byte position of the chapter.
	 * @param string $language Primary reference language.
	 * @return array{int,string,string}|null Original offset, book span, identifier.
	 */
	public static function before( string $text, int $at, string $language ): ?array {
		$from = max( 0, $at - 512 );
		while ( $from < $at && ( ord( $text[ $from ] ) & 0xc0 ) === 0x80 ) {
			++$from;
		}
		$before = substr( $text, $from, $at - $from );
		$label  = (string) preg_replace( '~\h{1,16}\z~u', '', $before );
		if ( '' === $label || preg_match( '~\h\z~u', $label ) ||
			( $label === $before && ! preg_match( '~\p{Han}\z~u', $label ) ) ) {
			return null;
		}
		$index = self::index( $language );
		if ( ! preg_match_all( '~(?<![\p{L}\p{N}\p{M}_@#:/\\\\])(?=[\p{L}\p{N}])~u', $label, $starts, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( array_slice( $starts[0], -$index['width'] ) as $start ) {
			$name = substr( $label, $start[1] );
			if ( strlen( $name ) > 384 || preg_match( '~\h{9}~u', $name ) ) {
				continue;
			}
			$key = self::key( $name );
			$id  = $index['names'][ $key ] ?? null;
			if ( null === $id ) {
				continue;
			}
			if ( isset( $index['literal'][ $id ] ) && strtolower( $id ) === $key && rtrim( $name, '.' ) !== $id ) {
				return null;
			}
			return array( $from + $start[1], $name, $id );
		}
		return null;
	}
}
