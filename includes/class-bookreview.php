<?php
/**
 * Site-local decisions on book aliases. Never modify publication labels.
 *
 * @package WPBibleVerses
 */

declare(strict_types=1);

namespace WpBibleVerses;

use WpBibleVerses\References\BookNames;
use WpBibleVerses\Storage\Registry;

/** Each action changes one name and is bound to the displayed library. */
final class BookReview {
	/**
	 * Status of this request only.
	 *
	 * @var string
	 */
	private static string $notice = '';

	/**
	 * Language to show after a review action.
	 *
	 * @var string
	 */
	private static string $view = '';

	/**
	 * Book to show after a review action.
	 *
	 * @var string
	 */
	private static string $selected = '';

	/**
	 * A temporary view choice, never a reader setting.
	 *
	 * @var bool
	 */
	private static bool $all = false;

	/** Tie the review to the settings and source revisions that produced it. */
	private static function action(): string {
		return 'wpbv_names_' . Settings::action( Settings::active() );
	}

	/** Handle only our own form on the settings screen. */
	public static function submit(): void {
		if ( ! isset( $_POST['wpbv_names'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::$notice = 'invalid';
		$token        = isset( $_POST['_wpbv_names'] ) && is_string( $_POST['_wpbv_names'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpbv_names'] ) ) : '';
		if ( isset( $_POST['wpbv_action'] ) || isset( $_POST['wpbv_inspect'] ) || ! wp_verify_nonce( $token, self::action() ) ) {
			return;
		}
		$post = wp_unslash( $_POST );
		$mode = $post['wpbv_names'];
		$lang = $post['ibv_lang'] ?? null;
		$book = $post['ibv_book'] ?? null;
		$name = $post['ibv_name'] ?? null;
		if ( ! Vocabulary::tag( $lang ) || ( isset( $post['ibv_all'] ) && '1' !== $post['ibv_all'] ) ) {
			return;
		}
		// Without JavaScript the filter can be submitted with an empty book list.
		if ( 'filter' === $mode && null === $book ) {
			$book = 'JHN';
		}
		if ( ! is_string( $book ) || ! preg_match( '/^(?![0-9]{3}$)[A-Z0-9]{3}$/D', $book ) ) {
			return;
		}
		self::$all      = isset( $post['ibv_all'] );
		self::$view     = $lang;
		self::$selected = $book;
		if ( 'view' === $mode || 'filter' === $mode ) {
			self::$notice = '';
			return;
		}
		if ( ! Vocabulary::valid( $name ) || ! in_array( $mode, array( 'add', 'disable', 'undo' ), true ) ) {
			return;
		}
		try {
			$done = ( new Registry( '@upload' ) )->exclusive(
				static function () use ( $token, $lang, $book, $name, $mode ): bool {
					if ( ! wp_verify_nonce( $token, self::action() ) ) {
						return false;
					}
					$edits = Vocabulary::edits();
					$prior = null;
					foreach ( $edits as $i => $edit ) {
						if ( $book === $edit['book'] && $lang === $edit['lang'] && BookNames::key( $name ) === BookNames::key( $edit['name'] ) ) {
							$prior = $edit;
							unset( $edits[ $i ] );
						}
					}
					if ( 'undo' === $mode ) {
						if ( ! $prior ) {
							return false;
						}
						// Restore a disabled local alias before offering to remove it.
						if ( 'disable' === $prior['mode'] && Vocabulary::valid( $prior['restore'] ?? null ) ) {
							$mode    = 'add';
							$name    = $prior['restore'];
							$edits[] = compact( 'lang', 'book', 'name', 'mode' );
						}
					} else {
						if ( count( $edits ) >= 512 || ( 'disable' === $mode && ! isset( Vocabulary::entries( $lang )[ $book ][ $name ] ) ) ) {
							return false;
						}
						$next = compact( 'lang', 'book', 'name', 'mode' );
						if ( 'disable' === $mode && $prior ) {
							if ( 'disable' === $prior['mode'] ) {
								return false;
							}
							$next['restore'] = $prior['name'];
						}
						$edits[] = $next;
					}
					$edits = array_values( $edits );
					return get_option( Vocabulary::EDITS ) === $edits || update_option( Vocabulary::EDITS, $edits, false );
				}
			);
			if ( $done ) {
				Vocabulary::preview( null );
				CachePolicy::settings();
				self::$notice = 'saved';
			}
		} catch ( \Throwable $error ) {
			self::$notice = 'invalid';
		}
	}

	/**
	 * Use ordinary forms for keyboard users and sites that block scripts.
	 *
	 * @param string $token Current review nonce.
	 * @param bool   $review Use the visible filter checkbox for the review form.
	 */
	private static function start( string $token, bool $review = false ): void {
		echo '<form' . ( $review ? ' id="ibv-review-form"' : '' ) . ' method="post" action="' . esc_url( admin_url( 'options-general.php?page=inline-bible-verses#wpbv-names' ) ) . '">';
		echo '<input type="hidden" name="_wpbv_names" value="' . esc_attr( $token ) . '">';
		if ( ! $review ) {
			echo '<input type="hidden" name="ibv_all" value="1"' . disabled( ! self::$all, true, false ) . '>';
		}
	}

	/**
	 * Offer one reversible change to a name.
	 *
	 * @param string $token Current review nonce.
	 * @param string $lang Language tag.
	 * @param string $book Stable book identifier.
	 * @param string $name Literal label.
	 * @param bool   $undo Restore the ordinary mapping.
	 */
	private static function button( string $token, string $lang, string $book, string $name, bool $undo ): void {
		self::start( $token );
		foreach ( compact( 'lang', 'book', 'name' ) as $key => $value ) {
			echo '<input type="hidden" name="ibv_' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<button type="submit" class="button button-small" name="wpbv_names" value="' . ( $undo ? 'undo' : 'disable' ) . '">' .
			esc_html( $undo ? __( 'Undo', 'inline-bible-verses' ) : __( 'Disable', 'inline-bible-verses' ) ) .
			'<span class="screen-reader-text"> ' . esc_html( $name . ' · ' . $book . ' · ' . $lang ) . '</span></button></form>';
	}

	/**
	 * Keep every meaning of a shared name together, even if one book is filtered out.
	 *
	 * @param array<string,array<string,string>> $books Spellings by book and language.
	 * @param array<string,string>               $titles Localized book titles.
	 * @param array<string,bool>                 $active Books in active editions.
	 */
	private static function conflict( array $books, array $titles, array $active ): void {
		$other     = ! array_intersect_key( $books, $active );
		$spellings = array();
		$meanings  = array();
		foreach ( $books as $book => $words ) {
			foreach ( $words as $word ) {
				$spellings[ $word ] = $word;
			}
			$meanings[ $book ] = $titles[ $book ];
		}
		// Two custom books can even have the same title.
		if ( count( array_unique( $meanings ) ) !== count( $meanings ) ) {
			foreach ( $meanings as $book => $title ) {
				$meanings[ $book ] = $title . ' (' . $book . ')';
			}
		}
		echo '<li' . ( $other ? ' data-other-book' : '' ) . ( $other && ! self::$all ? ' hidden' : '' ) . '>';
		echo '<strong><bdi>' . esc_html( implode( ' / ', $spellings ) ) . '</bdi></strong> — ' . esc_html( wp_sprintf( '%l', array_values( $meanings ) ) ) . '</li>';
	}

	/**
	 * Show actual conflicts first, with one reversible decision per meaning.
	 *
	 * @param array<string,bool> $active Books in the active editions.
	 */
	public static function render( array $active ): void {
		$settings  = Settings::read();
		$token     = wp_create_nonce( self::action() );
		$lang      = $settings['language'];
		$languages = ReferenceDemo::languages();
		$index     = Vocabulary::resolve( $lang );
		$conflicts = $index['conflicts'];
		$edits     = Vocabulary::edits();
		$catalog   = $active;
		$issues    = 0;
		$partial   = false;
		foreach ( $conflicts as $books ) {
			// A missing table can leave a custom spelling in the last name index.
			foreach ( array_keys( $books ) as $id ) {
				if ( is_string( $id ) ) {
					$catalog[ $id ] = true;
				}
			}
			if ( array_intersect_key( $books, $active ) ) {
				++$issues;
				$partial = $partial || array_diff_key( $books, $active );
			}
		}
		$titles  = BookList::titles( $catalog, $edits );
		$visible = self::$all ? $titles : array_intersect_key( $titles, $active );
		/* translators: 1: distinct books in active translations, 2: conflicting names. */
		$current = sprintf( __( 'Books in active translations %1$d · Names to review %2$d', 'inline-bible-verses' ), count( $active ), $issues );
		/* translators: 1: all supported books, 2: conflicting names. */
		$total = sprintf( __( 'Supported books %1$d · Names to review %2$d', 'inline-bible-verses' ), count( $titles ), count( $conflicts ) );
		echo '<section id="wpbv-names" aria-labelledby="wpbv-names-title" data-titles="' . esc_attr( (string) wp_json_encode( $titles ) ) . '" data-active="' . esc_attr( (string) wp_json_encode( array_keys( $active ) ) ) . '">';
		echo '<div class="ibv-name-heading"><h2 id="wpbv-names-title">' . esc_html__( 'Book names', 'inline-bible-verses' ) . '</h2>';
		echo '<label><input type="checkbox" form="ibv-review-form" name="ibv_all" value="1" aria-controls="ibv-book-choices wpbv-book-ids"' . checked( self::$all, true, false ) . '> ' . esc_html__( 'Show all supported books', 'inline-bible-verses' ) . '</label>';
		echo '<noscript><button class="button" form="ibv-review-form" name="wpbv_names" value="filter">' . esc_html__( 'Apply filter', 'inline-bible-verses' ) . '</button></noscript></div>';
		echo '<p role="status" id="ibv-name-count" data-current="' . esc_attr( $current ) . '" data-total="' . esc_attr( $total ) . '">' . esc_html( self::$all ? $total : $current ) . '</p>';
		if ( '' !== self::$notice ) {
			echo '<p role="status">' . esc_html( 'saved' === self::$notice ? __( 'Book names updated. Check the enabled languages in Reader settings.', 'inline-bible-verses' ) : __( 'No change. Reload and check the language, book and name. You can save up to 512 changes.', 'inline-bible-verses' ) ) . '</p>';
		}
		echo '<p class="ibv-no-books"' . ( $visible ? ' hidden' : '' ) . '>' . esc_html__( 'No active translations. Activate a translation or select Show all supported books to review names.', 'inline-bible-verses' ) . '</p>';
		echo '<div class="ibv-book-controls"' . ( $visible ? '' : ' hidden' ) . '>';
		if ( $conflicts ) {
			echo '<div class="ibv-name-warning" role="note" aria-labelledby="ibv-shared-names"' . ( self::$all || $issues ? '' : ' hidden' ) . '>';
			echo '<h3 id="ibv-shared-names">' . esc_html__( 'Shared book names and abbreviations', 'inline-bible-verses' ) . '</h3><ul>';
			foreach ( $conflicts as $books ) {
				self::conflict( $books, $titles, $active );
			}
			echo '</ul><p>' . esc_html__( 'References using these names stay plain. Choose Disable below for each unwanted meaning. Previews resume when only one book matches.', 'inline-bible-verses' ) . '</p>';
			if ( $partial ) {
				echo '<p class="ibv-other-meanings"' . ( self::$all ? ' hidden' : '' ) . '>' . esc_html__( 'Select Show all supported books to compare meanings outside your active translations.', 'inline-bible-verses' ) . '</p>';
			}
			echo '</div>';
		}
		echo '<p>' . esc_html__( 'Each change applies to the chosen book and language across all editions. Exports keep the original names.', 'inline-bible-verses' ) . '</p>';
		if ( $conflicts || $edits ) {
			$show_rows = self::$all || $issues || array_intersect( array_keys( $active ), array_column( $edits, 'book' ) );
			echo '<div class="wpbv-alias-grid"' . ( $show_rows ? '' : ' hidden' ) . '><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'inline-bible-verses' ) . '</th><th>' . esc_html__( 'Language', 'inline-bible-verses' ) . '</th><th>' . esc_html__( 'Book', 'inline-bible-verses' ) . '</th><th>' . esc_html__( 'Source', 'inline-bible-verses' ) . '</th><th>' . esc_html__( 'Action', 'inline-bible-verses' ) . '</th></tr></thead><tbody>';
			$rows = array();
			foreach ( $conflicts as $books ) {
				foreach ( $books as $id => $meanings ) {
					foreach ( $meanings as $tag => $word ) {
						$rows[ $tag ] ??= Vocabulary::entries( $tag );
						self::row( $token, $tag, $id, $titles[ $id ], isset( $active[ $id ] ), $word, self::origins( $rows[ $tag ][ $id ][ $word ] ), false );
					}
				}
			}
			foreach ( $edits as $edit ) {
				self::row( $token, $edit['lang'], $edit['book'], $titles[ $edit['book'] ], isset( $active[ $edit['book'] ] ), $edit['name'], 'add' === $edit['mode'] ? __( 'Added here', 'inline-bible-verses' ) : __( 'Disabled here', 'inline-bible-verses' ), true );
			}
			echo '</tbody></table></div>';
		}
		echo '<h3>' . esc_html__( 'Add a book name', 'inline-bible-verses' ) . '</h3>';
		self::start( $token );
		echo '<div class="wpbv-alias-fields"><label>' . esc_html__( 'Language tag', 'inline-bible-verses' ) . '<input required name="ibv_lang" list="wpbv-lang-tags" maxlength="12" value="' . esc_attr( $lang ) . '"></label><datalist id="wpbv-lang-tags">';
		foreach ( $languages as $tag => $title ) {
			echo '<option value="' . esc_attr( $tag ) . '">' . esc_html( $title ) . '</option>';
		}
		echo '</datalist><label>' . esc_html__( 'Book identifier', 'inline-bible-verses' ) . '<input required name="ibv_book" list="wpbv-book-ids" maxlength="3" placeholder="JHN"></label><datalist id="wpbv-book-ids">';
		foreach ( $visible as $id => $title ) {
			echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</option>';
		}
		echo '</datalist><label>' . esc_html__( 'Name or abbreviation', 'inline-bible-verses' ) . '<input required name="ibv_name" maxlength="80"></label><button class="button" name="wpbv_names" value="add">' . esc_html__( 'Add name', 'inline-bible-verses' ) . '</button></div></form>';
		echo '<p>' . esc_html__( 'Use a lowercase tag such as de, an uppercase identifier such as JHN and a literal name such as Johannes. Enable the language under Reader settings. To restore a disabled name, choose Undo.', 'inline-bible-verses' ) . '</p>';
		self::catalog( $token, $lang, $languages, $visible );
		echo '</div></section>';
	}

	/**
	 * Describe the origin of each spelling.
	 *
	 * @param array<string,string> $sources Source keys and field markers.
	 */
	private static function origins( array $sources ): string {
		$text = array();
		foreach ( $sources as $source => $marker ) {
			$text[] = match ( $source ) {
				'builtin' => __( 'Built in', 'inline-bible-verses' ),
				'manual' => __( 'Added here', 'inline-bible-verses' ),
				default => $source . ' · ' . $marker,
			};
		}
		return implode( ', ', $text );
	}

	/**
	 * Display a single decision with its book and language.
	 *
	 * @param string $token Review nonce.
	 * @param string $lang Language tag.
	 * @param string $book Book identifier.
	 * @param string $title Descriptive title.
	 * @param bool   $active Included by an active edition.
	 * @param string $name Alias.
	 * @param string $source Label origin.
	 * @param bool   $undo Whether this is a local decision.
	 */
	private static function row( string $token, string $lang, string $book, string $title, bool $active, string $name, string $source, bool $undo ): void {
		echo '<tr' . ( $active ? '' : ' data-other-book' ) . ( $active || self::$all ? '' : ' hidden' ) . '>';
		echo '<td><bdi>' . esc_html( $name ) . '</bdi></td><td>' . esc_html( $lang ) . '</td><td>' . esc_html( $title . ' · ' . $book ) . '</td><td>' . esc_html( $source ) . '</td><td>';
		self::button( $token, $lang, $book, $name, $undo );
		echo '</td></tr>';
	}

	/**
	 * Narrow the review to a single language and book to keep large libraries small.
	 *
	 * @param string               $token Review nonce.
	 * @param string               $lang Primary language.
	 * @param array<string,string> $languages Language choices.
	 * @param array<string,string> $visible Visible book titles.
	 */
	private static function catalog( string $token, string $lang, array $languages, array $visible ): void {
		$lang = isset( $languages[ self::$view ] ) ? self::$view : $lang;
		$book = isset( $visible[ self::$selected ] ) ? self::$selected : 'JHN';
		if ( ! isset( $visible[ $book ] ) ) {
			$book = array_key_first( $visible ) ?? '';
		}
		echo '<h3>' . esc_html__( 'Review a book', 'inline-bible-verses' ) . '</h3>';
		self::start( $token, true );
		echo '<div class="wpbv-alias-fields"><label>' . esc_html__( 'Language', 'inline-bible-verses' ) . '<select name="ibv_lang">';
		foreach ( $languages as $tag => $title ) {
			echo '<option value="' . esc_attr( $tag ) . '"' . selected( $lang, $tag, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select></label><label>' . esc_html__( 'Book', 'inline-bible-verses' ) . '<select id="ibv-book-choices" name="ibv_book"' . disabled( ! $visible, true, false ) . '>';
		foreach ( $visible as $id => $title ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $book, $id, false ) . '>' . esc_html( $title . ' · ' . $id ) . '</option>';
		}
		echo '</select></label><button class="button" name="wpbv_names" value="view">' . esc_html__( 'Show names', 'inline-bible-verses' ) . '</button></div></form>';
		if ( '' === $book ) {
			return;
		}
		echo '<div class="ibv-reviewed" data-book="' . esc_attr( $book ) . '" data-language="' . esc_attr( $lang ) . '">';
		$entries = Vocabulary::entries( $lang );
		$hidden  = array();
		foreach ( Vocabulary::edits() as $edit ) {
			if ( $lang === $edit['lang'] && $book === $edit['book'] && 'disable' === $edit['mode'] ) {
				$hidden[ BookNames::key( $edit['name'] ) ] = true;
			}
		}
		foreach ( $entries[ $book ] ?? array() as $word => $origin ) {
			if ( ! isset( $hidden[ BookNames::key( $word ) ] ) ) {
				echo '<div class="wpbv-alias-line"><bdi>' . esc_html( $word ) . '</bdi><span>' . esc_html( self::origins( $origin ) ) . '</span>';
				self::button( $token, $lang, $book, $word, false );
				echo '</div>';
			}
		}
		foreach ( Vocabulary::sources()[ $lang ] ?? array() as $key => $books ) {
			foreach ( array( 'toca1', 'toca2', 'toca3' ) as $marker ) {
				if ( isset( $books[ $book ][ $marker ] ) ) {
					echo '<p>' . esc_html__( 'Alternate name. Confirm its language with Add name to use it.', 'inline-bible-verses' ) . ' <bdi>' . esc_html( $books[ $book ][ $marker ] ) . '</bdi> · ' . esc_html( $key . ' · ' . $marker ) . '</p>';
				}
			}
		}
		echo '</div>';
	}
}
