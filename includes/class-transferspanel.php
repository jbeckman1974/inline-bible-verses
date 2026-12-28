<?php
/**
 * Site administrator controls for browser-based scripture transfers.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Storage\Registry;
use InlineBibleVerses\Storage\Transfer;

/** Load only on the plugin settings screen. REST checks every permission again. */
final class TransfersPanel {
	/** Keep the codec independent of WordPress and the admin interface. */
	public static function enqueue(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$base = plugins_url( 'assets/', dirname( __DIR__ ) . '/inline-bible-verses.php' );
		wp_enqueue_style( 'ibverses-transfers', $base . 'transfers.css', array(), VERSION );
		wp_enqueue_style( 'ibverses-library', $base . 'library.css', array( 'ibverses-transfers', 'dashicons' ), VERSION );
		wp_enqueue_script( 'ibverses-library', $base . 'library.js', array( 'wp-i18n' ), VERSION, true );
		wp_set_script_translations( 'ibverses-library', 'inline-bible-verses', dirname( __DIR__ ) . '/languages' );
		wp_enqueue_script( 'ibverses-scripture', $base . 'scripture.js', array(), VERSION, true );
		wp_enqueue_script( 'ibverses-archive', $base . 'archive.js', array(), VERSION, true );
		wp_enqueue_script( 'ibverses-reading-copy', $base . 'reading-copy.js', array(), VERSION, true );
		wp_enqueue_script( 'ibverses-transfers', $base . 'transfers.js', array( 'ibverses-scripture', 'ibverses-archive', 'ibverses-reading-copy', 'wp-i18n' ), VERSION, true );
		wp_set_script_translations( 'ibverses-transfers', 'inline-bible-verses', dirname( __DIR__ ) . '/languages' );
	}

	/** Each operation announces its progress next to the initiating control. */
	private static function progress(): void {
		echo '<div class="ibverses-meter" hidden><progress aria-label="' . esc_attr__( 'Transfer progress', 'inline-bible-verses' ) . '"></progress> ';
		echo '<button type="button" class="button ibverses-stop">' . esc_html__( 'Pause', 'inline-bible-verses' ) . '</button></div>';
		echo '<p class="ibverses-status" role="status" aria-live="polite" aria-atomic="true"></p>';
	}

	/** Show transfer prerequisites even if a role lacks the upload capability. */
	public static function upload(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$job = ( new Registry( '@upload' ) )->read()['pending'];
		if ( $job ) {
			/* translators: 1: Edition code, 2: imported rows, 3: total rows. */
			$notice = sprintf( __( 'Unfinished import of %1$s (%2$d of %3$d rows). Choose Import translation to resume with the same files or discard this import.', 'inline-bible-verses' ), $job['record']['code'], $job['offset'], $job['rows'] );
			echo '<p id="ibverses-pending" role="status" class="ibverses-notice">' . esc_html( $notice ) . '</p>';
		}
		echo '<section id="ibverses-transfers" class="ibverses-transfer" data-url="' . esc_url( rest_url( 'inline-bible-verses/v1/transfer' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '">';
		// The browser dismisses the fallback only after its own checks pass.
		echo '<details class="ibverses-checks" open><summary>' . esc_html__( 'System checks', 'inline-bible-verses' ) . '</summary>';
		if ( ! Registry::ready() ) {
			echo '<p class="ibverses-error">' . esc_html__( 'Check the InnoDB registry and database permissions.', 'inline-bible-verses' ) . '</p>';
		}
		if ( ! is_ssl() ) {
			echo '<p class="ibverses-error">' . esc_html__( 'Use HTTPS for secure transfers.', 'inline-bible-verses' ) . '</p>';
		}
		echo '<p class="ibverses-unavailable">' . esc_html__( 'Transfers are unavailable. Check HTTPS, JavaScript, Web Crypto and access to the WordPress REST API.', 'inline-bible-verses' ) . '</p></details>';
		if ( current_user_can( 'upload_files' ) ) {
			echo '<h3>' . esc_html__( 'Import a translation', 'inline-bible-verses' ) . '</h3>';
			echo '<p id="ibverses-file-limits">' . esc_html__( 'Select one ZIP containing all the books of a translation, or select the individual book files together. Use USFM or USJ. The ZIP limit is 68 MiB.', 'inline-bible-verses' ) . '</p>';
			echo '<div class="ibverses-chooser" hidden><label for="ibverses-books">' . esc_html__( 'Translation ZIP or USFM / USJ books', 'inline-bible-verses' ) . '</label> ';
			echo '<input id="ibverses-books" type="file" accept=".zip,.usfm,.usj" multiple aria-describedby="ibverses-file-limits">';
			echo '<fieldset class="ibverses-reading-options" hidden><legend>' . esc_html__( 'Annotated USFM', 'inline-bible-verses' ) . '</legend>';
			echo '<p class="ibverses-inventory"></p><label><input type="checkbox" id="ibverses-reading-copy"> ' . esc_html__( 'Create a plain reading copy from these books', 'inline-bible-verses' ) . '</label>';
			echo '<p class="description">' . esc_html__( 'Keep the Scripture text. Omit supported footnotes, word attributes, presentation styles and introductory files. Keep the original ZIP for notes and publisher terms.', 'inline-bible-verses' ) . '</p>';
			echo '</fieldset>';
			echo '<div class="ibverses-subset" hidden><label><input type="checkbox" id="ibverses-subset"> ' . esc_html__( 'Import just these books as a separate partial edition', 'inline-bible-verses' ) . '</label>';
			echo '<p class="description">' . esc_html__( 'For a full restore, select the complete set. For an intentional selection, enter a different edition ID and a descriptive title.', 'inline-bible-verses' ) . '</p></div>';
			echo '<p class="ibverses-summary" dir="auto"></p>';
			self::metadata();
			if ( ! $job && get_option( 'ibverses_files_v1', array() ) ) {
				echo '<p><label><input type="checkbox" id="ibverses-refresh-names" aria-describedby="ibverses-refresh-help"> ' . esc_html__( 'Refresh book names only', 'inline-bible-verses' ) . '</label></p>';
				echo '<p class="description" id="ibverses-refresh-help">' . esc_html__( 'Recover names from an earlier import. Choose the original files and use the same edition details. The verses and your settings stay unchanged.', 'inline-bible-verses' ) . '</p>';
			}
			echo '<div class="ibverses-buttons"><button type="button" class="button button-primary ibverses-stage" disabled>' . esc_html__( 'Stage translation', 'inline-bible-verses' ) . '</button>';
			$discard = $job ? wp_create_nonce( Transfer::discard_action( $job ) ) : '';
			echo '<button type="button" class="button ibverses-discard" data-discard="' . esc_attr( $discard ) . '"' . ( $job ? '' : ' hidden' ) . '>' . esc_html__( 'Discard unfinished import', 'inline-bible-verses' ) . '</button></div>';
			self::progress();
			echo '<a class="ibverses-return button button-primary" hidden href="' . esc_url( admin_url( 'options-general.php?page=inline-bible-verses#ibverses-library' ) ) . '">' . esc_html__( 'Reload library', 'inline-bible-verses' ) . '</a></div>';
		}
		echo '</section>';
	}

	/** External books may not declare an edition. Never replace an embedded identity. */
	private static function metadata(): void {
		$fields = array(
			'title'          => array( __( 'Translation title', 'inline-bible-verses' ), 256, '', '' ),
			'translation_id' => array( __( 'Translation ID', 'inline-bible-verses' ), 32, 'demo', '' ),
			'language'       => array( __( 'Language tag', 'inline-bible-verses' ), 14, 'en', '' ),
			'code'           => array( __( 'Citation code', 'inline-bible-verses' ), 16, 'DEMO', '' ),
			'edition_id'     => array( __( 'Edition ID', 'inline-bible-verses' ), 32, '', 'standard' ),
			'versification'  => array( __( 'Numbering profile', 'inline-bible-verses' ), 128, '', 'custom' ),
		);
		echo '<fieldset hidden disabled><legend>' . esc_html__( 'Edition details', 'inline-bible-verses' ) . '</legend>';
		echo '<p class="description">' . esc_html__( 'Fill in the missing details. Verify the language, order and final verse of each book. Use lowercase IDs and language tags, and an uppercase citation code.', 'inline-bible-verses' ) . '</p>';
		echo '<div class="ibverses-identity-fields">';
		foreach ( $fields as $name => $field ) {
			echo '<label>' . esc_html( $field[0] ) . '<input type="text" required name="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) $field[1] ) . '" placeholder="' . esc_attr( $field[2] ) . '" value="' . esc_attr( $field[3] ) . '" autocomplete="off"></label>';
		}
		echo '<label>' . esc_html__( 'Revision', 'inline-bible-verses' ) . '<input required name="revision" type="number" min="1" max="2147483647" value="1"></label>';
		echo '<label>' . esc_html__( 'Coverage', 'inline-bible-verses' ) . '<select name="coverage">';
		echo '<option value="partial">' . esc_html__( 'Partial', 'inline-bible-verses' ) . '</option>';
		echo '<option value="complete">' . esc_html__( 'Complete', 'inline-bible-verses' ) . '</option></select></label>';
		echo '<label>' . esc_html__( 'Pronunciation marks', 'inline-bible-verses' ) . '<select name="pronunciation">';
		echo '<option value="literal">' . esc_html__( 'Keep text as written', 'inline-bible-verses' ) . '</option>';
		echo '<option value="marked">' . esc_html__( 'Treat middle dots and stress marks as pronunciation', 'inline-bible-verses' ) . '</option></select></label>';
		echo '</div></fieldset>';
	}

	/**
	 * Offer the same two formats for an individual revision and the full library.
	 *
	 * @param string $target Exact catalog ID or all.
	 */
	public static function download( string $target ): void {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'export' ) ) {
			return;
		}
		$all     = 'all' === $target;
		$heading = $all ? 'ibverses-prepare' : 'ibverses-edition-' . $target;
		echo '<div class="ibverses-transfer ibverses-download" hidden role="group" aria-labelledby="' . esc_attr( $heading ) . '" data-target="' . esc_attr( $target ) . '"><div class="ibverses-buttons">';
		echo '<button type="button" class="button" data-format="usfm">' . esc_html( $all ? __( 'Export all USFM', 'inline-bible-verses' ) : __( 'Export USFM', 'inline-bible-verses' ) ) . '</button>';
		echo '<button type="button" class="button" data-format="usj">' . esc_html( $all ? __( 'Export all USJ', 'inline-bible-verses' ) : __( 'Export USJ', 'inline-bible-verses' ) ) . '</button></div>';
		self::progress();
		echo '</div>';
	}
}
