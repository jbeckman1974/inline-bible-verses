<?php
/**
 * Reader preferences on the site library screen.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Content\Appearance;
use InlineBibleVerses\Content\Article;
use InlineBibleVerses\References\Labels;
use InlineBibleVerses\References\Parser;
use InlineBibleVerses\References\Resolver;

/** Admin-only controls and a read-only sample using the article renderer. */
final class Preferences {
	/**
	 * Current form values.
	 *
	 * @var array<string,mixed>
	 */
	private static array $options = array();

	/**
	 * Validated draft checkbox value or the saved Page scope.
	 *
	 * @var bool
	 */
	private static bool $pages = false;

	/**
	 * Active edition choices.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static array $active = array();

	/**
	 * Result of a form submission.
	 *
	 * @var string
	 */
	private static string $status = '';

	/**
	 * Optional sample for this request only.
	 *
	 * @var string
	 */
	private static string $reference = '';

	/** Load assets and process the form only on this settings screen. */
	public static function load(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$previous = $wpdb->suppress_errors();
		try {
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
			if ( 'POST' === $method ) {
				BookReview::submit();
				$result          = Settings::submit();
				self::$status    = $result['status'];
				self::$options   = $result['options'] ?? array();
				self::$reference = $result['reference'] ?? '';
			}
			self::$pages   = $result['pages'] ?? Settings::pages_enabled();
			self::$active  = Settings::active();
			self::$options = self::$options ? self::$options : Settings::read();
			wp_enqueue_script( 'ibverses-preferences', plugins_url( 'assets/preferences.js', dirname( __DIR__ ) . '/inline-bible-verses.php' ), array(), VERSION, true );
			Appearance::enqueue( self::$options['appearance'] );
			wp_enqueue_style( 'ibverses-preferences', plugins_url( 'assets/preferences.css', dirname( __DIR__ ) . '/inline-bible-verses.php' ), array( 'ibverses-reader' ), VERSION );
			get_current_screen()?->add_help_tab(
				array(
					'id'      => 'ibverses-preferences',
					'title'   => __( 'Reader settings', 'inline-bible-verses' ),
					'content' => '<p>' . esc_html__( 'Select an active edition for untagged references. Expand Edit translation codes to assign suffixes. Leave a code blank to keep that suffix plain. Choose a reference language separately from the translation. Enable up to 11 more languages. Commas are optional and colons always work. Review overlapping names under Book names. An ambiguous name stays plain until its meaning is clear. Original labels and plain names are the defaults. Use one reference to test labels, marks and the opening length. Joined verses count as one entry.', 'inline-bible-verses' ) .
						'</p><p>' . esc_html__( 'The Book names section lists each book in your active translations once. Select Show all supported books to review other titles. This filter only changes the list on this screen.', 'inline-bible-verses' ) .
						'</p><p>' . esc_html__( 'Posts are eligible by default. To include published WordPress Pages, select Show scripture previews on Pages under Reading, then Save changes. This also enables Scripture check in Page editors. Clear the checkbox and save to return to Posts only. Neither choice changes the saved text.', 'inline-bible-verses' ) .
						'</p><p>' . esc_html__( 'Preview changes and Reset appearance do not save. The site theme, empty overrides and three opening entries are the defaults. Save changes applies the entire form. If your form expired, reload and check the active editions. Clear external page caches after changes and verify a signed-out post.', 'inline-bible-verses' ) .
						'</p><p>' . esc_html__( 'Persistent passage caching is off by default. Enable it only for a trusted WordPress object cache. Any selected edition can be cached for five minutes. The reader already shares work within a post. It can group nearby verses in a WordPress copy. An external cache can add time, so compare the same post with this setting off and on. Without a provider the reader uses the active source.', 'inline-bible-verses' ) . '</p>',
				)
			);
		} catch ( \Throwable $failure ) {
			self::$options = array();
			self::$status  = 'failed';
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** Display fixed notices only. */
	private static function notice(): void {
		$messages = array(
			'save'    => __( 'Reader settings saved. Check a signed-out post and refresh any external page caches.', 'inline-bible-verses' ),
			'preview' => __( 'Preview only. Save changes to apply these settings.', 'inline-bible-verses' ),
			'reset'   => __( 'Site appearance restored in the preview. Save changes to apply it.', 'inline-bible-verses' ),
			'denied'  => __( 'This form expired or the library changed. Reload and try again.', 'inline-bible-verses' ),
			'limit'   => __( 'Choose up to 12 reference languages including the default.', 'inline-bible-verses' ),
			'codes'   => __( 'Assign up to 32 unique codes. Use the edition code or add a suffix such as -ES. Nothing was saved.', 'inline-bible-verses' ),
			'style'   => __( 'Check the preset, dimensions and six-digit colors. Text and accent need 4.5:1 contrast with the background and border needs 3:1. Nothing was saved.', 'inline-bible-verses' ),
			'missing' => __( 'Restore the missing editions or confirm removal of their settings. Nothing was saved.', 'inline-bible-verses' ),
			'invalid' => __( 'Check the fields and active editions, then try again. Nothing was saved.', 'inline-bible-verses' ),
			'failed'  => __( 'Check the catalog, database permissions and saved settings before trying again.', 'inline-bible-verses' ),
		);
		if ( isset( $messages[ self::$status ] ) ) {
			$kind = in_array( self::$status, array( 'save', 'preview', 'reset' ), true ) ? 'info' : 'error';
			echo '<div class="notice inline notice-' . esc_attr( $kind ) . '" role="status"><p>' . esc_html( $messages[ self::$status ] ) . '</p></div>';
		}
	}

	/**
	 * Print an enumerated control.
	 *
	 * @param string               $field Setting name.
	 * @param string               $title Field label.
	 * @param array<string,string> $choices Valid values.
	 */
	private static function select( string $field, string $title, array $choices ): void {
		$value = 'preset' === $field ? self::$options['appearance']['preset'] : self::$options[ $field ];
		echo '<label><span>' . esc_html( $title ) . '</span><select name="ibverses[' . esc_attr( $field ) . ']">';
		foreach ( $choices as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $value, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
	}

	/**
	 * Include an explicit unchecked value.
	 *
	 * @param string $field Setting name.
	 * @param string $title Field label.
	 */
	private static function checkbox( string $field, string $title ): void {
		$value = 'pages' === $field ? self::$pages : self::$options[ $field ];
		echo '<input type="hidden" name="ibverses[' . esc_attr( $field ) . ']" value="0">';
		echo '<label class="ibverses-check"><input type="checkbox" name="ibverses[' . esc_attr( $field ) . ']" value="1"' .
			checked( $value, true, false ) . '> ' . esc_html( $title ) . '</label>';
	}

	/** Show exact keys so equally named translations remain distinguishable. */
	private static function editions(): void {
		$choices = array( '' => __( 'None · keep untagged text plain', 'inline-bible-verses' ) );
		foreach ( self::$active as $key => $entry ) {
			$choices[ $key ] = $entry['code'] . ' · ' . $key;
		}
		ReferenceDemo::render( self::$options, $choices, self::$active );
		echo '<p class="description">' . esc_html__( 'The default handles untagged references such as Luke 3:16 in published Posts and, if enabled under Reading, Pages. Save changes to apply your choices.', 'inline-bible-verses' ) . '</p>';
		$saved   = Settings::read();
		$missing = array_diff( array_merge( array( $saved['default'] ), array_values( $saved['bindings'] ) ), array_keys( $choices ) );
		if ( $missing ) {
			echo '<p>' . esc_html__( 'Unavailable editions', 'inline-bible-verses' ) . ' · ' . esc_html( implode( ', ', array_unique( $missing ) ) ) . '</p>';
			echo '<label class="ibverses-check"><input type="checkbox" name="ibverses_clear_missing" value="1"> ' .
				esc_html__( 'Remove unavailable selections when I save', 'inline-bible-verses' ) . '</label>';
		}
		if ( ! self::$active ) {
			return;
		}
		echo '<details class="ibverses-codes"' . ( 'codes' === self::$status ? ' open' : '' ) . '><summary>' .
			esc_html__( 'Edit translation codes', 'inline-bible-verses' ) . '</summary><p class="description">' .
			esc_html__( 'Enter KJV to recognize (KJV). Leave blank to keep that suffix plain. For duplicates use distinct codes such as DEMO-EN and DEMO-ES. Up to 32 codes, 2–16 characters each.', 'inline-bible-verses' ) . '</p>';
		$codes = array_flip( self::$options['bindings'] );
		foreach ( self::$active as $key => $entry ) {
			echo '<label class="ibverses-code"><span>' . esc_html( $choices[ $key ] ) . '</span><input type="text" maxlength="16" name="ibverses[codes][' .
				esc_attr( $key ) . ']" value="' . esc_attr( $codes[ $key ] ?? '' ) . '"></label>';
		}
		echo '</details>';
	}

	/** Initial reading and input vocabulary. */
	private static function reading(): void {
		echo '<h2>' . esc_html__( 'Reading', 'inline-bible-verses' ) . '</h2>';
		self::checkbox( 'pages', __( 'Show scripture previews on Pages', 'inline-bible-verses' ) );
		echo '<p class="description">' . esc_html__( 'Off by default. Include individual published Pages alongside Posts and enable Scripture check in the Page editor. Archives, excerpts and password-protected content stay plain.', 'inline-bible-verses' ) . '</p>';
		self::select(
			'label',
			__( 'Book labels', 'inline-bible-verses' ),
			array(
				'original'    => __( 'As written', 'inline-bible-verses' ),
				'full'        => __( 'Full', 'inline-bible-verses' ),
				'abbreviated' => __( 'Abbreviated', 'inline-bible-verses' ),
				'short'       => __( 'Short', 'inline-bible-verses' ),
			)
		);
		echo '<label><span>' . esc_html__( 'Opening entries (1–10)', 'inline-bible-verses' ) . '</span><input type="number" min="1" max="10" required name="ibverses[length]" value="' . esc_attr( (string) self::$options['length'] ) . '"></label>';
		echo '<p class="description">' . esc_html__( 'Show three by default. Joined verses count once. Readers can expand the rest.', 'inline-bible-verses' ) . '</p>';
		self::checkbox( 'marked', __( 'Show pronunciation marks', 'inline-bible-verses' ) );
		echo '<p class="description">' . esc_html__( 'Off by default. Use marked names where supplied. Ordinary accents stay visible.', 'inline-bible-verses' ) . '</p>';
	}

	/** No stylesheet or general CSS input. */
	private static function appearance(): void {
		echo '<h2>' . esc_html__( 'Appearance', 'inline-bible-verses' ) . '</h2>';
		self::select(
			'preset',
			__( 'Color preset', 'inline-bible-verses' ),
			array(
				'inherit' => __( 'Use site theme', 'inline-bible-verses' ),
				'light'   => __( 'Light', 'inline-bible-verses' ),
				'dark'    => __( 'Dark', 'inline-bible-verses' ),
			)
		);
		echo '<p class="description">' . esc_html__( 'Leave overrides blank for defaults. Custom colors use #RRGGBB. With the site theme, any custom color starts from the light palette.', 'inline-bible-verses' ) . '</p><div class="ibverses-grid">';
		$colors = array(
			'text'    => __( 'Text', 'inline-bible-verses' ),
			'surface' => __( 'Background', 'inline-bible-verses' ),
			'accent'  => __( 'Accent', 'inline-bible-verses' ),
			'border'  => __( 'Border', 'inline-bible-verses' ),
		);
		foreach ( $colors as $key => $title ) {
			echo '<label><span>' . esc_html( $title ) . '</span><input type="text" maxlength="7" name="ibverses[' . esc_attr( $key ) . ']" value="' . esc_attr( self::$options['appearance'][ $key ] ?? '' ) . '"></label>';
		}
		$sizes = array(
			'width'   => __( 'Width (280–720 px)', 'inline-bible-verses' ),
			'spacing' => __( 'Side spacing (8–32 px)', 'inline-bible-verses' ),
		);
		foreach ( $sizes as $key => $title ) {
			echo '<label><span>' . esc_html( $title ) . '</span><input type="number" min="' . ( 'width' === $key ? '280' : '8' ) . '" max="' . ( 'width' === $key ? '720' : '32' ) . '" name="ibverses[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) ( self::$options['appearance'][ $key ] ?? '' ) ) . '"></label>';
		}
		echo '</div><button class="button" type="submit" formnovalidate name="ibverses_action" value="reset">' . esc_html__( 'Reset appearance', 'inline-bible-verses' ) . '</button>';
	}

	/** Render one complete reference. Do not disclose internal errors or choose another edition. */
	private static function sample(): void {
		global $wpdb;
		$previous = $wpdb->suppress_errors();
		$local    = static function () {
			return false;
		};
		add_filter( 'ibverses_persistent_cache', $local, PHP_INT_MAX );
		try {
			$options  = self::$options;
			$language = $options['language'];
			$example  = '' !== self::$reference ? self::$reference : ReferenceDemo::example( $options );
			$matches  = Parser::scan( $example, $language );
			if ( 1 !== count( $matches ) || $matches[0]['original'] !== $example ) {
				echo '<p>' . esc_html__( 'Enter one complete reference in the selected book language.', 'inline-bible-verses' ) . '</p>';
				return;
			}
			$batch  = new Resolver( $options, true );
			$result = $matches[0] + $batch->resolve( $matches[0] );
			if ( in_array( $result['status'], array( 'present', 'omitted' ), true ) && $batch->current() ) {
				echo '<p class="ibverses-identity">' . esc_html( $result['edition'] . ' · r' . $result['revision'] . ' · ' . $result['language'] ) . '</p>';
				$html = Article::preview( Labels::format( $result, $language, $options['label'] ), $result, $options['length'], true );
				echo wp_kses(
					$html,
					array(
						'span'   => array_fill_keys( array( 'class', 'role', 'aria-labelledby', 'id', 'dir', 'lang', 'tabindex', 'hidden' ), true ),
						'button' => array_fill_keys( array( 'class', 'type', 'hidden', 'aria-controls', 'aria-expanded' ), true ),
						'strong' => array( 'id' => true ),
						'b'      => array(),
						'em'     => array(),
					)
				);
				return;
			}
			if ( 'no_default' === $result['status'] ) {
				echo '<p>' . esc_html__( 'Choose a default translation or try a reference with an assigned code.', 'inline-bible-verses' ) . '</p>';
				return;
			}
			if ( in_array( $result['status'], array( 'ambiguous', 'unavailable', 'unbound' ), true ) ) {
				echo '<p>' . esc_html__( 'Translation unavailable. Check the active source and code. The reference will stay plain.', 'inline-bible-verses' ) . '</p>';
				return;
			}
		} catch ( \Throwable $error ) {
			echo '<p>' . esc_html__( 'The sample could not load. Check the source in the Library.', 'inline-bible-verses' ) . '</p>';
			return;
		} finally {
			remove_filter( 'ibverses_persistent_cache', $local, PHP_INT_MAX );
			$wpdb->suppress_errors( $previous );
		}
		echo '<p>' . esc_html__( 'Passage unavailable. Check the chapter, range and edition coverage.', 'inline-bible-verses' ) . '</p>';
	}

	/** Render a single form separate from the library operations. */
	public static function render(): void {
		self::notice();
		if ( ! self::$options ) {
			return;
		}
		echo '<form class="ibverses-settings" method="post" action="' . esc_url( admin_url( 'options-general.php?page=inline-bible-verses#ibverses-translations' ) ) . '">';
		wp_nonce_field( Settings::action( self::$active ), '_ibverses_token', false );
		// An implicit Enter in any text field must preview, never reset or save.
		echo '<button type="submit" hidden name="ibverses_action" value="preview">' . esc_html__( 'Preview changes', 'inline-bible-verses' ) . '</button>';
		echo '<div class="ibverses-fields"><section><h2>' . esc_html__( 'Translations', 'inline-bible-verses' ) . '</h2>';
		echo '<a class="ibverses-jump" href="#ibverses-library">' . esc_html__( 'Manage library', 'inline-bible-verses' ) . '</a>';
		self::editions();
		echo '</section><section>';
		self::reading();
		echo '</section><section>';
		self::appearance();
		echo '</section><section><h2>' . esc_html__( 'Performance', 'inline-bible-verses' ) . '</h2>';
		self::checkbox( 'persistent', __( 'Use persistent passage caching', 'inline-bible-verses' ) );
		echo '<p class="description">' . esc_html__( 'Off by default. An external object cache can reuse passage text for five minutes for all selected editions. Nearby verses can load together even with this off.', 'inline-bible-verses' ) . '</p><p>' .
			esc_html( wp_using_ext_object_cache() ? __( 'WordPress reports an external object cache.', 'inline-bible-verses' ) : __( 'No external cache detected. The reader uses the verified WordPress copy.', 'inline-bible-verses' ) ) . '</p></section></div>';
		echo '<section id="ibverses-preview"><h2>' . esc_html__( 'Reader preview', 'inline-bible-verses' ) . '</h2>';
		echo '<label><span>' . esc_html__( 'Sample reference', 'inline-bible-verses' ) . '</span><input type="text" name="ibverses_example" maxlength="512" placeholder="' . esc_attr( ReferenceDemo::example( self::$options ) ) . '" value="' . esc_attr( self::$reference ) . '"></label>';
		echo '<p class="description">' . esc_html__( 'Try a reference in any enabled language. Leave blank for an example. The sample is never saved.', 'inline-bible-verses' ) . '</p>';
		echo '<div class="ibverses-actions"><button class="button" name="ibverses_action" value="preview" type="submit">' . esc_html__( 'Preview changes', 'inline-bible-verses' ) . '</button> ';
		echo '<button class="button button-primary" name="ibverses_action" value="save" type="submit">' . esc_html__( 'Save changes', 'inline-bible-verses' ) . '</button></div>';
		Vocabulary::preview( self::$options );
		try {
			self::sample();
		} finally {
			Vocabulary::preview( null );
		}
		echo '<p class="description">' . esc_html__( 'The preview uses the form values and available width. On phones, previews adjust to the visible screen. Check the published theme separately. Site filters can override preferences.', 'inline-bible-verses' ) . '</p>';
		echo '</section></form>';
	}
}
