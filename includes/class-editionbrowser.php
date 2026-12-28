<?php
/**
 * Searchable site library. The server owns all forms, labels and destinations.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Storage\Catalog;
use InlineBibleVerses\Storage\EditionContent;
use InlineBibleVerses\Storage\Inventory;
use InlineBibleVerses\Storage\Registry;
use InlineBibleVerses\Storage\PassageTable;

/** Present revisions separately, including previous copies retained for rollback. */
final class EditionBrowser {
	/**
	 * Reader choices at the time the library was displayed.
	 *
	 * @var array<string,mixed>
	 */
	private array $saved;

	/**
	 * Share the current site inventory with the download and removal controls.
	 *
	 * @param Inventory    $inventory Checked entries and revision state.
	 * @param LibraryPanel $panel Downloads and backups.
	 */
	public function __construct( private Inventory $inventory, private LibraryPanel $panel ) {
		$this->saved = Settings::read();
	}

	/** Both entry points open one file chooser. */
	public static function import_button(): void {
		if ( current_user_can( 'upload_files' ) ) {
			echo '<button type="button" hidden class="button button-primary ibverses-import" aria-expanded="false" aria-controls="ibverses-transfers"><span aria-hidden="true" class="dashicons dashicons-plus-alt2"></span> ' . esc_html__( 'Import translation', 'inline-bible-verses' ) . '</button>';
		}
	}

	/**
	 * Localized display state. Revisions sharing a default key are not all active.
	 *
	 * @param string $state Display state.
	 */
	private static function badge( string $state ): void {
		$labels = array(
			'staged'  => array( 'clock', __( 'Staged', 'inline-bible-verses' ) ),
			'active'  => array( 'yes', __( 'Active', 'inline-bible-verses' ) ),
			'default' => array( 'star-filled', __( 'Default', 'inline-bible-verses' ) ),
			'missing' => array( 'warning', __( 'Unavailable', 'inline-bible-verses' ) ),
		);

		list( $icon, $text ) = $labels[ $state ];
		echo '<span class="ibverses-edition-status ibverses-' . esc_attr( $state ) . '"><span class="dashicons dashicons-' . esc_attr( $icon ) . '" aria-hidden="true"></span> ' . esc_html( $text ) . '</span>';
	}

	/** One user-initiated link, with keyboard and touch help. No background requests. */
	private static function resources(): void {
		echo '<div class="ibverses-resources"><a href="https://github.com/jbeckman1974/inline-bible-verses/#translation-resources" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get more translations', 'inline-bible-verses' ) . '</a>';
		echo '<details class="ibverses-help"><summary aria-label="' . esc_attr__( 'About translation downloads', 'inline-bible-verses' ) . '"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span></summary>';
		echo '<div>' . esc_html__( 'Translations are not included, but there are many public domain versions available for free download online.', 'inline-bible-verses' ) . ' ';
		/* translators: %s: Public GitHub repository URL. */
		echo esc_html( sprintf( __( 'Visit %s for more translations and languages.', 'inline-bible-verses' ), 'https://github.com/jbeckman1974/inline-bible-verses/' ) );
		echo '</div></details></div>';
	}

	/**
	 * Keep unpublished download destinations inactive in pre-release builds.
	 *
	 * @param string $version Installed plugin version.
	 */
	private static function starter( string $version ): void {
		echo '<div id="ibverses-starter">';
		$label = __( 'Download the English King James Version', 'inline-bible-verses' );
		if ( version_compare( $version, '1.0.0', '>=' ) ) {
			echo '<a class="button ibverses-kjv" href="https://github.com/jbeckman1974/inline-bible-verses/releases/download/1.0.1/kjv-usfm.zip" rel="noreferrer">' . esc_html( $label ) . '</a>';
		} else {
			echo '<button type="button" class="button ibverses-kjv" disabled>' . esc_html( $label ) . '</button>';
			echo '<p>' . esc_html__( 'Available with the first public release. You can import your own ZIP now.', 'inline-bible-verses' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Only check ownership on the administration screen. Never scan all the verse text here.
	 *
	 * @param array<string,mixed> $copy Registered revision.
	 */
	private static function available( array $copy ): bool {
		try {
			return ( new PassageTable( $copy['slot'], $copy['owner'] ) )->confirm_owner();
		} catch ( \Throwable $failure ) {
			return false;
		}
	}

	/**
	 * Compute the same status and assignment for both panes.
	 *
	 * @param string              $id Entry identifier.
	 * @param array<string,mixed> $record Approved edition.
	 * @return array<string,mixed>
	 */
	private function describe( string $id, array $record ): array {
		$key     = Catalog::key( $record );
		$state   = $this->inventory->states[ $key ];
		$copy    = $state['copies'][ $id ] ?? null;
		$active  = ( $state['active']['id'] ?? null ) === $id && Registry::TABLE_MODE === $state['active']['mode'];
		$bound   = array_search( $key, $this->saved['bindings'], true );
		$status  = $copy ? 'staged' : 'missing';
		$labeled = $copy && EditionContent::verified_labels( $copy );
		if ( $copy && ( ! empty( $state['retiring'] ) || ! self::available( $copy ) ) ) {
			$status = 'missing';
		} elseif ( $active && $copy ) {
			$status = $this->saved['default'] === $key ? 'default' : 'active';
		}
		return array(
			'id'       => $id,
			'key'      => $key,
			'record'   => $record,
			'labeled'  => $labeled,
			'title'    => $labeled ? $copy['labels']['title'] : $record['code'],
			'status'   => $status,
			'code'     => $active ? (string) $bound : Settings::suggest_code( $this->saved, $record ),
			'language' => $record['language'],
		);
	}

	/**
	 * Reuse the same availability checks for the library and the book picker.
	 *
	 * @return array<string,bool> Distinct books supplied by available active revisions.
	 */
	public function render(): array {
		$active    = array();
		$items     = array();
		$languages = array();
		foreach ( $this->inventory->entries as $id => $record ) {
			$item                             = $this->describe( $id, $record );
			$items[]                          = $item;
			$languages[ $record['language'] ] = true;
			if ( in_array( $item['status'], array( 'active', 'default' ), true ) ) {
				foreach ( array_keys( $record['books'] ) as $book ) {
					if ( is_string( $book ) ) {
						$active[ $book ] = true;
					}
				}
			}
		}
		if ( $this->inventory->incomplete || in_array( 'missing', array_column( $items, 'status' ), true ) ) {
			echo '<p role="alert" class="ibverses-notice">' . esc_html__( 'Some translations are incomplete or unavailable. Check the affected editions and your backup before deleting anything. Tables with uncertain ownership are preserved.', 'inline-bible-verses' ) . '</p>';
		}
		ksort( $languages );
		echo '<div class="ibverses-box"><section class="ibverses-index" aria-labelledby="ibverses-editions">';
		echo '<div class="ibverses-tools"><div class="ibverses-smallheading"><h2 id="ibverses-editions">' . esc_html__( 'Translations', 'inline-bible-verses' ) . '</h2><span class="ibverses-count" aria-live="polite" aria-atomic="true">' . count( $items ) . '</span></div>';
		echo '<div class="ibverses-toolbar"><label class="ibverses-search"><span class="dashicons dashicons-search" aria-hidden="true"></span>';
		echo '<input type="search" id="ibverses-search" autocomplete="off" disabled placeholder="' . esc_attr__( 'Search translations', 'inline-bible-verses' ) . '" aria-label="' . esc_attr__( 'Search by title, code or language', 'inline-bible-verses' ) . '"></label>';
		echo '<label class="ibverses-filter"><select id="ibverses-language" disabled aria-label="' . esc_attr__( 'Filter by language', 'inline-bible-verses' ) . '"><option value="">' . esc_html__( 'All languages', 'inline-bible-verses' ) . '</option>';
		foreach ( array_keys( $languages ) as $tag ) {
			echo '<option value="' . esc_attr( $tag ) . '" data-ibverses-lang="' . esc_attr( $tag ) . '">' . esc_html( $tag ) . '</option>';
		}
		echo '</select></label></div>';
		$this->panel->languages();
		echo '</div><div class="ibverses-list">';
		foreach ( $items as $item ) {
			$this->row( $item );
		}
		echo '<p class="ibverses-noresults" id="ibverses-no-editions"' . ( $items ? ' hidden' : '' ) . '>';
		echo $items ? esc_html__( 'No matching translations.', 'inline-bible-verses' ) : esc_html__( 'No translations imported yet.', 'inline-bible-verses' );
		echo '</p></div></section><div class="ibverses-detail">';
		foreach ( $items as $item ) {
			$this->details( $item );
		}
		echo '<div class="ibverses-empty"' . ( $items ? ' hidden' : '' ) . '><span class="dashicons dashicons-book-alt" aria-hidden="true"></span>';
		if ( $items ) {
			echo '<h2>' . esc_html__( 'No matches', 'inline-bible-verses' ) . '</h2><p>' . esc_html__( 'Try a different title, code or language.', 'inline-bible-verses' ) . '</p>';
			echo '<button class="ibverses-clear button button-primary" type="button">' . esc_html__( 'Clear filters', 'inline-bible-verses' ) . '</button>';
		} else {
			echo '<h2>' . esc_html__( 'Import your first translation', 'inline-bible-verses' ) . '</h2>';
			echo '<p>' . esc_html__( 'Select a translation ZIP or all the USFM or USJ books for one edition. Review it before activating it for readers.', 'inline-bible-verses' ) . '</p>';
			self::import_button();
			if ( ! $this->inventory->incomplete ) {
				self::starter( VERSION );
			}
			self::resources();
		}
		echo '</div></div></div>';
		return $active;
	}

	/**
	 * Keep full titles for search and assistive technology.
	 *
	 * @param array<string,mixed> $item Described revision.
	 */
	private function row( array $item ): void {
		$tag  = $item['language'];
		$code = $item['code'] ? $item['code'] : $item['record']['code'];
		echo '<button type="button" class="ibverses-row" aria-pressed="false" aria-controls="ibverses-edition-' . esc_attr( $item['id'] ) . '" data-language="' . esc_attr( $tag ) . '" data-key="' . esc_attr( $item['key'] . ' ' . $item['record']['code'] ) . '">';
		echo '<span><span class="ibverses-name" dir="auto">' . esc_html( $item['title'] ) . '</span><span class="ibverses-sub">' . esc_html( $code ) . ' · <span data-ibverses-lang="' . esc_attr( $tag ) . '">' . esc_html( $tag ) . '</span>';
		if ( count( $this->inventory->states[ $item['key'] ]['copies'] ) > 1 ) {
			echo ' · r' . (int) $item['record']['revision'];
		}
		echo '</span></span>';
		self::badge( $item['status'] );
		echo '</button>';
	}

	/**
	 * Detail for exactly one catalog record.
	 *
	 * @param array<string,mixed> $item Described revision.
	 */
	private function details( array $item ): void {
		$id     = $item['id'];
		$record = $item['record'];
		$tag    = $item['language'];
		$books  = count( $record['books'] );
		echo '<section tabindex="-1" class="ibverses-pane" id="ibverses-edition-' . esc_attr( $id ) . '" aria-labelledby="ibverses-title-' . esc_attr( $id ) . '">';
		echo '<div class="ibverses-intro"><div class="ibverses-idmark"><span class="dashicons dashicons-book-alt" aria-hidden="true"></span> ' . esc_html__( 'Edition details', 'inline-bible-verses' ) . '</div>';
		self::badge( $item['status'] );
		echo '</div><h2 class="ibverses-title" dir="auto" id="ibverses-title-' . esc_attr( $id ) . '">' . esc_html( $item['title'] ) . '</h2>';
		echo '<p class="ibverses-imprint">' . esc_html( $record['translation_id'] . ' · ' . $record['edition_id'] ) . '</p>';
		echo '<dl class="ibverses-spec"><div><dt>' . esc_html__( 'Language', 'inline-bible-verses' ) . '</dt><dd data-ibverses-lang="' . esc_attr( $tag ) . '">' . esc_html( $tag ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Citation code', 'inline-bible-verses' ) . '</dt><dd>' . esc_html( $item['code'] ? $item['code'] : __( 'Unassigned', 'inline-bible-verses' ) ) . '</dd></div>';
		/* translators: %d: number of books in this revision. */
		$coverage = sprintf( _n( '%d book', '%d books', $books, 'inline-bible-verses' ), $books );
		echo '<div><dt>' . esc_html__( 'Coverage', 'inline-bible-verses' ) . '</dt><dd>' . esc_html( $coverage ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Revision', 'inline-bible-verses' ) . '</dt><dd>' . (int) $record['revision'] . '</dd></div></dl>';
		if ( 'missing' === $item['status'] ) {
			echo '<p>' . esc_html__( 'This revision has no verified copy. Restore a backup or import the books as a new edition.', 'inline-bible-verses' ) . '</p>';
		} else {
			$this->controls( $item );
			if ( ! $item['labeled'] ) {
				echo '<p>' . esc_html__( 'Restore the original title and book names before exporting.', 'inline-bible-verses' ) . '</p>';
			}
		}
		$active = in_array( $item['status'], array( 'active', 'default' ), true );
		$this->panel->revision( $id, $this->saved, $active ? fn() => $this->form( $item, 'deactivate' ) : null );
		self::resources();
		echo '</section>';
	}

	/**
	 * State changes always use individual signed POST forms.
	 *
	 * @param array<string,mixed> $item Described revision.
	 */
	private function controls( array $item ): void {
		$state   = $this->inventory->states[ $item['key'] ];
		$staged  = 'staged' === $item['status'];
		$default = $this->saved['default'] === $item['key'];
		$code    = $item['code'];
		$title   = $default ? __( 'Default translation', 'inline-bible-verses' ) : __( 'Active translation', 'inline-bible-verses' );
		$title   = $staged ? __( 'Ready to activate', 'inline-bible-verses' ) : $title;
		echo '<div class="ibverses-action' . ( $staged ? '' : ' ibverses-ready' ) . '"><h3><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html( $title ) . '</h3>';
		if ( $staged && Settings::code_conflict( $this->saved, $item['record'] ) ) {
			echo '<p>' . esc_html__( 'This revision uses a different translation code. To switch, clear the current code in Reader settings and save first. References using the old code will stay plain.', 'inline-bible-verses' ) . '</p></div>';
			return;
		}
		if ( $code ) {
			if ( $staged ) {
				/* translators: %s: Translation citation code. */
				$explain = __( 'Activate to show previews for references like John 4:3 (%s).', 'inline-bible-verses' );
			} else {
				/* translators: %s: Translation citation code. */
				$explain = __( 'Readers see this edition for John 4:3 (%s).', 'inline-bible-verses' );
			}
			echo '<p>' . esc_html( sprintf( $explain, $code ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No citation code assigned. To enable tagged references, assign an available code to the active edition in Reader settings.', 'inline-bible-verses' ) . '</p>';
		}
		if ( $staged ) {
			if ( $state['active'] ) {
				echo '<p>' . esc_html__( 'Activation replaces the current revision of this edition and keeps its existing assignments.', 'inline-bible-verses' ) . '</p>';
			}
			$this->form( $item, 'activate' );
		} else {
			if ( $default ) {
				echo '<p>' . esc_html__( 'References without a code, like John 4:3, use this translation.', 'inline-bible-verses' ) . '</p>';
			} else {
				$this->form( $item, 'default' );
			}
			if ( Registry::TABLE_MODE === ( $state['previous']['mode'] ?? null ) ) {
				$this->form( $item, 'previous' );
			}
		}
		echo '</div>';
	}

	/**
	 * Review the default change before activating a revision.
	 *
	 * @param array<string,mixed> $item Described revision.
	 * @param string              $op Operation.
	 */
	private function form( array $item, string $op ): void {
		$id         = $item['id'];
		$generation = $this->inventory->states[ $item['key'] ]['generation'];
		$code       = $item['code'] ? $item['code'] : $item['record']['code'];
		echo '<form class="ibverses-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="ibverses_library">';
		echo '<input type="hidden" name="operation" value="' . esc_attr( $op ) . '">';
		echo '<input type="hidden" name="edition" value="' . esc_attr( $id ) . '">';
		echo '<input type="hidden" name="generation" value="' . esc_attr( (string) $generation ) . '">';
		wp_nonce_field( Admin::action( $op, $id, $generation, $this->saved ), '_wpnonce', false );
		if ( 'activate' === $op ) {
			if ( $item['key'] !== $this->saved['default'] ) {
				echo '<label class="ibverses-library-check"><input type="checkbox" name="make_default" value="1"><span>';
				/* translators: %s: translation code. */
				echo esc_html( sprintf( __( 'Use %s for references without a code, like John 4:3', 'inline-bible-verses' ), $code ) );
				if ( $this->saved['default'] ) {
					$current = array_search( $this->saved['default'], $this->saved['bindings'], true );
					/* translators: %s: current default citation code. */
					$note = $current ? sprintf( __( 'This replaces %s as the default.', 'inline-bible-verses' ), $current ) : __( 'This changes the current default.', 'inline-bible-verses' );
					echo '<small>' . esc_html( $note ) . '</small>';
				}
				echo '</span></label>';
			}
			/* translators: %s: translation code. */
			$label = sprintf( __( 'Activate %s', 'inline-bible-verses' ), $code );
		} elseif ( 'deactivate' === $op ) {
			$label = __( 'Deactivate', 'inline-bible-verses' );
		} elseif ( 'default' === $op ) {
			/* translators: %s: translation code. */
			$label = sprintf( __( 'Set %s as default', 'inline-bible-verses' ), $code );
		} else {
			$label = __( 'Switch back', 'inline-bible-verses' );
		}
		$style = in_array( $op, array( 'previous', 'deactivate' ), true ) ? 'button-secondary' : 'button-primary';
		echo '<button type="submit" class="button ' . esc_attr( $style ) . ' ibverses-' . esc_attr( $op ) . '">' . esc_html( $label ) . '</button></form>';
	}
}
