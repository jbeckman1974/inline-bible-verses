<?php
/**
 * An interactive example of reference recognition and edition selection.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\References\BookNames;

/** Provide display data only. The reader preview performs the actual lookup. */
final class ReferenceDemo {
	/**
	 * Built-in choices, imported languages and local additions.
	 *
	 * @return array<string,string>
	 */
	public static function languages(): array {
		$list  = array(
			'en'      => __( 'English', 'inline-bible-verses' ),
			'es'      => __( 'Spanish', 'inline-bible-verses' ),
			'de'      => __( 'German', 'inline-bible-verses' ),
			'fr'      => __( 'French', 'inline-bible-verses' ),
			'it'      => __( 'Italian', 'inline-bible-verses' ),
			'zh-hans' => __( 'Simplified Chinese', 'inline-bible-verses' ),
			'zh-hant' => __( 'Traditional Chinese', 'inline-bible-verses' ),
		);
		$saved = Settings::read();
		foreach ( array_merge( array_keys( Vocabulary::sources() ), array_column( Vocabulary::edits(), 'lang' ), $saved['languages'], array( $saved['language'] ) ) as $tag ) {
			if ( Vocabulary::tag( $tag ) ) {
				$list[ $tag ] ??= $tag;
			}
		}
		return $list;
	}

	/**
	 * Suggest an enabled book in the reference language even for a partial Bible.
	 *
	 * @param array<string,mixed> $options Preview form values.
	 */
	public static function example( array $options ): string {
		$labels = Vocabulary::labels( $options['language'] );
		$name   = $labels['JHN'][0] ?? array_values( $labels )[0][0] ?? '';
		return $name . ( preg_match( '/\p{Han}$/u', $name ) ? '' : ' ' ) . '3' . $options['separator'] . '16';
	}

	/**
	 * Only pass names for the example, including which other languages block them.
	 *
	 * @param array<string,string> $languages Available languages.
	 * @return array<string,mixed>
	 */
	private static function examples( array $languages ): array {
		$examples = array();
		$collides = array();
		try {
			Vocabulary::preview( array( 'languages' => array() ) );
			foreach ( $languages as $lang => $label ) {
				$aliases = Vocabulary::labels( $lang );
				$words   = $aliases['JHN'] ?? array();
				foreach ( Vocabulary::resolve( $lang )['conflicts'] as $key => $books ) {
					$collides[ $key ][ $lang ] = true;
				}
				foreach ( $aliases as $book => $names ) {
					if ( 'JHN' !== $book ) {
						foreach ( $names as $word ) {
							$collides[ BookNames::key( $word ) ][ $lang ] = true;
						}
					}
				}
				$examples[ $lang ] = array_unique( array_slice( $words, 0, 3 ) );
			}
		} finally {
			Vocabulary::preview( null );
		}
		foreach ( $examples as $lang => $words ) {
			$examples[ $lang ] = array();
			foreach ( $words as $word ) {
				$examples[ $lang ][] = array(
					'name'  => $word . ( preg_match( '/\p{Han}$/u', $word ) ? '' : ' ' ),
					'avoid' => array_keys( $collides[ BookNames::key( $word ) ] ?? array() ),
				);
			}
		}
		return $examples;
	}

	/**
	 * Settings controls also drive the live example. Only named fields are saved.
	 *
	 * @param array<string,mixed>               $options Settings.
	 * @param array<string,string>              $choices Default edition choices.
	 * @param array<string,array<string,mixed>> $active Active editions.
	 */
	public static function render( array $options, array $choices, array $active ): void {
		$languages = self::languages();
		echo '<div class="ibverses-grid"><label><span>' . esc_html__( 'Default reference language', 'inline-bible-verses' ) . '</span><select name="ibverses[language]">';
		foreach ( $languages as $lang => $label ) {
			echo '<option value="' . esc_attr( $lang ) . '"' . selected( $options['language'], $lang, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label><label><span>' . esc_html__( 'Chapter and verse separator', 'inline-bible-verses' ) . '</span><select name="ibverses[separator]">';
		echo '<option value=":">' . esc_html__( 'Colon (3:16)', 'inline-bible-verses' ) . '</option><option value=","' . selected( $options['separator'], ',', false ) . '>' . esc_html__( 'Comma (3,16)', 'inline-bible-verses' ) . '</option></select></label></div>';
		echo '<input type="hidden" name="ibverses[comma]" value="0"><label class="ibverses-check"><input type="checkbox" name="ibverses[comma]" value="1"' . checked( $options['comma'], true, false ) . '> ' .
			esc_html__( 'Also recognize commas when the colon is preferred', 'inline-bible-verses' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Colons always work. Choosing a comma also enables it for recognition. Original punctuation stays as written.', 'inline-bible-verses' ) . '</p>';
		echo '<details class="ibverses-more"><summary>' . esc_html__( 'Additional reference languages', 'inline-bible-verses' ) . '</summary><div class="ibverses-grid">';
		foreach ( $languages as $lang => $label ) {
			echo '<label><input type="checkbox" name="ibverses[languages][]" value="' . esc_attr( $lang ) . '"' . checked( in_array( $lang, $options['languages'], true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</div><p class="description">' . esc_html__( 'Choose up to 11 more. The default is always included. Check overlapping names under Book names.', 'inline-bible-verses' ) . '</p></details>';
		echo '<label><span>' . esc_html__( 'Default translation', 'inline-bible-verses' ) . '</span><select name="ibverses[default]">';
		foreach ( $choices as $key => $label ) {
			$tag = explode( '.', $key )[1] ?? '';
			echo '<option value="' . esc_attr( $key ) . '" data-code="' . esc_attr( $active[ $key ]['code'] ?? '' ) . '" data-language="' . esc_attr( $languages[ $tag ] ?? $tag ) . '"' . selected( $options['default'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<div class="ibverses-demo" hidden data-examples="' . esc_attr( (string) wp_json_encode( self::examples( $languages ) ) ) . '" data-plain="' . esc_attr__( 'Plain text', 'inline-bible-verses' ) . '">';
		echo '<strong>' . esc_html__( 'Example in a post', 'inline-bible-verses' ) . '</strong>';
		echo '<label><input type="checkbox" id="ibverses-short"> ' . esc_html__( 'Try a shorter name', 'inline-bible-verses' ) . '</label>';
		if ( $active ) {
			echo '<label><input type="checkbox" id="ibverses-explicit"> ' . esc_html__( 'Request the King James Version with (KJV)', 'inline-bible-verses' ) . '</label>';
		}
		echo '<div aria-live="polite" aria-atomic="true"><bdi id="ibverses-citation"></bdi><table><tbody>';
		foreach ( array(
			'book'     => __( 'Book identifier', 'inline-bible-verses' ),
			'passage'  => __( 'Passage', 'inline-bible-verses' ),
			'edition'  => __( 'Translation', 'inline-bible-verses' ),
			'language' => __( 'Passage language', 'inline-bible-verses' ),
			'other'    => __( 'Also recognized', 'inline-bible-verses' ),
		) as $field => $title ) {
			echo '<tr><th scope="row">' . esc_html( $title ) . '</th><td id="ibverses-demo-' . esc_attr( $field ) . '">' . ( 'passage' === $field ? esc_html__( 'Chapter 3, verse 16', 'inline-bible-verses' ) : '' ) . '</td></tr>';
		}
		echo '</tbody></table></div><p class="description">' . esc_html__( 'This example shows your choices. Use Preview changes to check the passage before saving.', 'inline-bible-verses' ) . '</p></div>';
	}
}
