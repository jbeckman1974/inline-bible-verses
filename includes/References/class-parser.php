<?php
/**
 * Recognize complete references in an already eligible plain-text node.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\References;

use InlineBibleVerses\Vocabulary;

/** Pure syntax and byte spans. This layer never chooses a translation or reads a passage. */
final class Parser {
	private const MAX_INPUT      = 65536;
	private const MAX_CANDIDATES = 128;
	private const MAX_MATCHES    = 64;
	private const MAX_ITEMS      = 16;
	private const MAX_SPAN       = 512;

	/**
	 * Cheap prefilter shared by both content passes. Avoid reading the
	 * dictionaries or checking comma preferences for ordinary prose.
	 *
	 * @param string $text Original text or article.
	 * @param bool   $html The HTML processor has yet to decode entities.
	 */
	public static function possible( string $text, bool $html = false ): bool {
		if ( $html && str_contains( $text, '&' ) &&
			( str_contains( $text, ':' ) || str_contains( $text, '：' ) || str_contains( $text, ',' ) || str_contains( $text, '&#' ) ) ) {
			return true;
		}
		return 1 === preg_match( '~[0-9]\h{0,4}[:：]\h{0,4}[0-9]~u', $text ) ||
			( 1 === preg_match( '~[0-9]\h{0,4},\h{0,4}[0-9]~u', $text ) && Vocabulary::options()['comma'] );
	}

	/**
	 * Return only complete candidates. Invalid numbers still need edition-aware validation.
	 *
	 * @param string $text One eligible plain-text segment.
	 * @param string $language Input vocabulary.
	 * @return list<array<string,mixed>>
	 */
	public static function scan( string $text, string $language = 'en' ): array {
		if ( strlen( $text ) > self::MAX_INPUT || str_contains( $text, "\0" ) || 1 !== preg_match( '//u', $text ) ) {
			return array();
		}
		if ( ! self::possible( $text ) ) {
			return array();
		}
		// Find numeric pairs first. Alias counts never affect the regex size.
		$pattern = Vocabulary::options()['comma']
			? '~(?<![0-9])[0-9]{1,3}\h{0,4}[:：,]\h{0,4}[0-9]{1,3}~u'
			: '~(?<![0-9])[0-9]{1,3}\h{0,4}[:：]\h{0,4}[0-9]{1,3}~u';
		$books   = array();
		$cursor  = 0;
		$tries   = 0;
		while ( preg_match( $pattern, $text, $match, PREG_OFFSET_CAPTURE, $cursor ) ) {
			if ( ++$tries > self::MAX_CANDIDATES ) {
				return array();
			}
			list( $pair, $at ) = $match[0];
			$cursor            = $at + strlen( $pair );
			$found             = BookNames::before( $text, $at, $language );
			// Prefer an exact configured name, then allow "Psalms Chapter 19:1".
			if ( null === $found && 1 === preg_match( '~(?<=\h)chapter\h{1,16}\z~iu', substr( $text, 0, $at ), $word ) ) {
				$found = BookNames::before( $text, $at - strlen( $word[0] ), $language );
			}
			if ( null !== $found ) {
				list( $start, $name, $book ) = $found;
				$books[ $start ]             = array( $name, $book );
			}
		}
		$result   = array();
		$boundary = 0;
		foreach ( $books as $start => list( $name, $book ) ) {
			if ( '' === $book || $start < $boundary || ! self::suitable( $text, $start, $name, $boundary ) ) {
				continue;
			}
			$candidate = self::citation( $text, $start, $name, $book, $books );
			if ( null === $candidate ) {
				continue;
			}
			if ( count( $result ) >= self::MAX_MATCHES ) {
				return array();
			}
			$result[] = $candidate;
			$boundary = $start + $candidate['length'];
		}
		return $result;
	}

	/**
	 * Reject ambiguous numbers, obvious scheduling prose and URL/email fragments.
	 *
	 * @param string $text Original segment.
	 * @param int    $start Byte offset of the candidate book.
	 * @param string $name Book alias as written.
	 * @param int    $boundary End of the preceding citation, or zero.
	 */
	private static function suitable( string $text, int $start, string $name, int $boundary ): bool {
		// A preceding complete citation is never a numeric qualifier for the next book.
		$from = max( $boundary, $start - 160 );
		while ( $from < $start && ( ord( $text[ $from ] ) & 0xc0 ) === 0x80 ) {
			++$from;
		}
		$before = substr( $text, $from, $start - $from );
		// A sentence may end in a number. Reserve dotted book numbers (1–5).
		if ( str_ends_with( $before, '-' ) || 0 !== preg_match( '~(?:^|[^\p{L}\p{N}:：])(?:[0-9]+|(?:[1-5]|[0-9]+(?:st|nd|rd|th)|[IVX]{1,6}|first|second|third|fourth)\.?)\s+\z~iu', $before )
			|| 0 !== preg_match( '~(?:[0-9]\s*[\p{Pd}−]\s*|[/:：@?&=.#%]\S*|\b(?:call|meet|text|email|meeting with|lunch with|the job)\h+)\z~iu', $before ) ) {
			return false;
		}
		// Do not reinterpret common lowercase words as English or Spanish book names.
		return ! in_array( rtrim( $name, '.' ), array( 'am', 'job', 'mark', 'acts', 'song', 'is', 'de', 'la', 'es', 'le', 'se', 're', 'mr', 'mal' ), true );
	}

	/**
	 * Read one list or range and its optional translation code.
	 *
	 * @param string                          $text Original segment.
	 * @param int                             $start Byte offset of the book.
	 * @param string                          $name Exact book label.
	 * @param string                          $book USFM identifier.
	 * @param array<int,array{string,string}> $books Starting offsets of adjacent citations.
	 * @return array<string,mixed>|null
	 */
	private static function citation( string $text, int $start, string $name, string $book, array $books ): ?array {
		$pos = $start + strlen( $name );
		if ( 1 !== preg_match( '~\G(?:\h{1,16}chapter\h{1,16}|\h{0,16})([0-9]{1,3})\h{0,4}([:：,])\h{0,4}([0-9]{1,3})~iu', $text, $first, 0, $pos ) ) {
			return null;
		}
		$pos    += strlen( $first[0] );
		$chapter = (int) $first[1];
		$verse   = (int) $first[3];
		$comma   = ',' === $first[2];
		// Colon citations retain their existing comma-separated verse lists.
		$endpoint_pattern = $comma
			? '~\G(\h{0,16}[-‐‑–]\h{0,16})(?:([0-9]{1,3})\h{0,4}[:：,]\h{0,4})?([0-9]{1,3})~u'
			: '~\G(\h{0,16}[-‐‑–]\h{0,16})(?:([0-9]{1,3})\h{0,4}[:：]\h{0,4})?([0-9]{1,3})~u';
		$ranges           = array();
		do {
			if ( count( $ranges ) >= self::MAX_ITEMS || $pos - $start > self::MAX_SPAN ) {
				return null;
			}
			$last = $chapter;
			$end  = $verse;
			if ( 1 === preg_match( $endpoint_pattern, $text, $range, 0, $pos ) ) {
				// In an unsupported cross-book range, a book number is not a verse.
				$endpoint = $pos + strlen( $range[1] );
				if ( isset( $books[ $endpoint ] ) || 1 === preg_match( '~\G[1-5]\h{0,8}\p{L}++\.?\h+[0-9]{1,3}\h*[:：,]~u', $text, $unused, 0, $endpoint ) ) {
					return null;
				}
				$pos += strlen( $range[0] );
				$last = '' === $range[2] ? $chapter : (int) $range[2];
				$end  = (int) $range[3];
			}
			$ranges[] = array( $chapter, $verse, $last, $end );
			if ( 1 !== preg_match( '~\G(\h{0,16},\h{0,16})(?:([0-9]{1,3})\h{0,4}[:：]\h{0,4})?([0-9]{1,3})~u', $text, $next, 0, $pos ) ) {
				break;
			}
			// A following numbered book starts a separate citation, never a list item.
			$after_comma = $pos + strlen( $next[1] );
			if ( isset( $books[ $after_comma ] ) ) {
				break;
			}
			if ( $comma || 1 === preg_match( '~\G[0-9]{1,3}\h+\p{L}++\.?\h+[0-9]{1,3}\h*[:：,]~u', $text, $unused, 0, $after_comma ) ) {
				return null;
			}
			$pos    += strlen( $next[0] );
			$chapter = '' === $next[2] ? $last : (int) $next[2];
			$verse   = (int) $next[3];
		} while ( true );

		$code = '';
		if ( 1 === preg_match( '~\G\h{0,16}\(\h{0,4}([A-Za-z][A-Za-z0-9-]{1,15})\h{0,4}\)~u', $text, $suffix, 0, $pos ) ) {
			$pos += strlen( $suffix[0] );
			$code = strtoupper( $suffix[1] );
		}
		if ( $pos - $start > self::MAX_SPAN || ! self::complete( $text, $pos, $books ) ) {
			return null;
		}
		return array(
			'offset'   => $start,
			'length'   => $pos - $start,
			'original' => substr( $text, $start, $pos - $start ),
			'name'     => $name,
			'book'     => $book,
			'ranges'   => $ranges,
			'code'     => $code,
		);
	}

	/**
	 * Refuse partial numbers, dangling operators and uncertain edition requests.
	 *
	 * @param string                          $text Original segment.
	 * @param int                             $pos Byte offset immediately after the candidate.
	 * @param array<int,array{string,string}> $books Starting offsets of adjacent citations.
	 */
	private static function complete( string $text, int $pos, array $books ): bool {
		if ( 1 === preg_match( '~\G\s*+,\s*+(?=\p{N})~u', $text, $comma, 0, $pos ) ) {
			$next = $pos + strlen( $comma[0] );
			return isset( $books[ $next ] );
		}
		// Do not split a translation request or range interrupted by a note.
		if ( 0 !== preg_match( '~\G(?:\s*+\[[^\[\]]*+\])++\s*+[(,:：;\p{Pd}−]~u', $text, $unused, 0, $pos ) ) {
			return false;
		}
		// A colon can introduce a quotation, but never accept part of a time.
		if ( 0 !== preg_match( '~\G(?:[\p{L}\p{M}\p{N}_/@#]|\.\p{N}|\s*+(?:[:：](?!\s*+\z|\s++\p{L}|\s*+[\p{Pi}"\'„‚「『])|[/\p{Pd}−]|;\s*\p{N}{1,3}\s*[:：,]|,\s*[,\p{Pd}−]|(?:[ap]\.?m\.?|utc|gmt)\b))~iu', $text, $unused, 0, $pos ) ) {
			return false;
		}
		if ( 0 !== preg_match( '~\G\s*+\(~u', $text, $unused, 0, $pos ) ) {
			// Recognized prose cues are separate. Never fall back on a malformed code.
			return 1 === preg_match( '~\G\h*+\((?:see|compare|read|note|véase|ver)\h{1,8}\p{L}[^()\r\n]{0,96}\)~iu', $text, $unused, 0, $pos );
		}
		return true;
	}
}
