<?php
/**
 * Descriptive titles for the administration screen only.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\References\BookNames;

/** Keep display titles independent of the aliases that trigger previews. */
final class BookList {
	/**
	 * Supplement the existing translated dictionaries with titles for code-only entries.
	 *
	 * @return array<string,string>
	 */
	private static function standard(): array {
		$locale = strtolower( str_replace( '_', '-', get_user_locale() ) );
		$tag    = explode( '-', $locale )[0];
		if ( 'zh' === $tag ) {
			$tag = preg_match( '/^zh-(tw|hk|mo|hant)/', $locale ) ? 'zh-hant' : 'zh-hans';
		}
		$known  = BookNames::builtin( $tag ) + BookNames::builtin( 'en' );
		$titles = array();
		foreach ( $known as $id => $labels ) {
			if ( count( $labels ) > 1 ) {
				$titles[ $id ] = $labels[0];
			}
		}
		return $titles + array(
			'TOB' => __( 'Tobit', 'inline-bible-verses' ),
			'JDT' => __( 'Judith', 'inline-bible-verses' ),
			'ESG' => __( 'Greek Esther', 'inline-bible-verses' ),
			'WIS' => __( 'Wisdom of Solomon', 'inline-bible-verses' ),
			'SIR' => __( 'Sirach', 'inline-bible-verses' ),
			'BAR' => __( 'Baruch', 'inline-bible-verses' ),
			'LJE' => __( 'Letter of Jeremiah', 'inline-bible-verses' ),
			'S3Y' => __( 'Song of the Three Young Men', 'inline-bible-verses' ),
			'SUS' => __( 'Susanna', 'inline-bible-verses' ),
			'BEL' => __( 'Bel and the Dragon', 'inline-bible-verses' ),
			'1MA' => __( '1 Maccabees', 'inline-bible-verses' ),
			'2MA' => __( '2 Maccabees', 'inline-bible-verses' ),
			'3MA' => __( '3 Maccabees', 'inline-bible-verses' ),
			'4MA' => __( '4 Maccabees', 'inline-bible-verses' ),
			'1ES' => __( '1 Esdras', 'inline-bible-verses' ),
			'2ES' => __( '2 Esdras', 'inline-bible-verses' ),
			'MAN' => __( 'Prayer of Manasseh', 'inline-bible-verses' ),
			'PS2' => __( 'Psalm 151', 'inline-bible-verses' ),
			'ODA' => __( 'Odes', 'inline-bible-verses' ),
			'EZA' => __( 'Apocalypse of Ezra', 'inline-bible-verses' ),
			'5EZ' => __( '5 Ezra', 'inline-bible-verses' ),
			'6EZ' => __( '6 Ezra', 'inline-bible-verses' ),
			'DAG' => __( 'Greek Daniel', 'inline-bible-verses' ),
			'PS3' => __( 'Psalms 152–155', 'inline-bible-verses' ),
			'2BA' => __( '2 Baruch', 'inline-bible-verses' ),
			'LBA' => __( 'Letter of Baruch', 'inline-bible-verses' ),
			'JUB' => __( 'Jubilees', 'inline-bible-verses' ),
			'ENO' => __( 'Enoch', 'inline-bible-verses' ),
			'1MQ' => __( '1 Meqabyan', 'inline-bible-verses' ),
			'2MQ' => __( '2 Meqabyan', 'inline-bible-verses' ),
			'3MQ' => __( '3 Meqabyan', 'inline-bible-verses' ),
			'REP' => __( 'Reproof', 'inline-bible-verses' ),
			'4BA' => __( '4 Baruch', 'inline-bible-verses' ),
			'LAO' => __( 'Letter to the Laodiceans', 'inline-bible-verses' ),
		);
	}

	/**
	 * Use an edition title or a local name for an unfamiliar identifier.
	 * Include the identifier even when no title was provided by the source.
	 *
	 * @param array<string,bool>              $catalog Books in active revisions and any unresolved conflicts.
	 * @param array<int,array<string,string>> $edits Site decisions.
	 * @return array<string,string>
	 */
	public static function titles( array $catalog, array $edits ): array {
		$titles = self::standard();
		$extra  = array_diff_key( $catalog, $titles );
		if ( $extra ) {
			foreach ( Vocabulary::sources() as $editions ) {
				foreach ( $editions as $books ) {
					foreach ( array_intersect_key( $books, $extra ) as $id => $fields ) {
						foreach ( array( 'toc2', 'toc1', 'h', 'toc3' ) as $field ) {
							$name = $fields[ $field ] ?? '';
							if ( $id !== $name && Vocabulary::valid( $name ) ) {
								$titles[ $id ] = $name;
								unset( $extra[ $id ] );
								break;
							}
						}
					}
				}
			}
		}
		foreach ( $edits as $edit ) {
			$titles[ $edit['book'] ] ??= $edit['name'];
		}
		foreach ( $extra as $id => $included ) {
			$titles[ $id ] ??= __( 'Untitled book', 'inline-bible-verses' );
		}
		return $titles;
	}
}
