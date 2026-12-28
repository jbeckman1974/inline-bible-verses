<?php
/**
 * Site administrator controls for the edition library.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Storage\Catalog;
use InlineBibleVerses\Storage\PreflightFailure;
use InlineBibleVerses\Storage\Registry;
use InlineBibleVerses\Storage\Switcher;

/** Register the library page and authorize revision changes. */
final class Admin {
	/** Stable registry mode and operation for WordPress copies. */
	private const STORE = Registry::TABLE_MODE;

	/**
	 * Create the site registry on activation.
	 *
	 * @param bool $network_wide Whether this is a network activation.
	 */
	public static function activate( bool $network_wide ): void {
		if ( $network_wide ) {
			wp_die( esc_html__( 'Activate the library on one site at a time.', 'inline-bible-verses' ) );
		}
		global $wpdb;
		$previous = $wpdb->suppress_errors();
		try {
			Registry::install();
		} catch ( \Throwable $error ) {
			wp_die( esc_html__( 'Activate the library on one site at a time. Check table permissions, prefix length and compatibility.', 'inline-bible-verses' ) );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** Limit administration and transfer scripts to the settings page. */
	public static function register(): void {
		$page = add_options_page(
			__( 'Inline Bible Verses', 'inline-bible-verses' ),
			__( 'Inline Bible Verses', 'inline-bible-verses' ),
			'manage_options',
			'inline-bible-verses',
			array( self::class, 'render' )
		);
		add_action( 'load-' . $page, array( self::class, 'help' ) );
		add_action( 'load-' . $page, array( TransfersPanel::class, 'enqueue' ) );
		add_action( 'load-' . $page, array( Preferences::class, 'load' ) );
	}

	/** Keep instructions with each library action. */
	public static function help(): void {
		get_current_screen()?->add_help_tab(
			array(
				'id'      => 'ibverses-storage',
				'title'   => __( 'Storage inspection', 'inline-bible-verses' ),
				'content' => '<p>' . esc_html__( 'Inspect storage to check the current site for missing, incomplete or unregistered translation tables. The report leaves your translations and reader settings unchanged. Follow the suggested action for each issue. Keep your backup and original files. A table name alone cannot confirm ownership.', 'inline-bible-verses' ) . '</p>',
			)
		);
		get_current_screen()?->add_help_tab(
			array(
				'id'      => 'ibverses-library',
				'title'   => __( 'Library', 'inline-bible-verses' ),
				'content' => '<p>' . esc_html__( 'Get more translations opens the public download guide on GitHub. Download one edition, then choose Import translation. The site keeps the importing account ID until the import finishes or is discarded.', 'inline-bible-verses' ) .
					'</p><p>' . esc_html__( 'Use HTTPS with JavaScript, Web Crypto and access to the WordPress REST API. Site settings access is required to manage translations. Import also requires upload permission. Downloads require export permission. Select one ZIP of USFM or USJ books or select the loose books together. The limits are 256 UTF-8 books, 8 MiB per book, 64 MiB total after opening and 68 MiB per ZIP. Use one edition in one format. Chapters and verses may start late or skip numbers. For a selection from a larger export, choose a separate partial edition and enter a different edition ID. Stored and Deflate ZIPs open in your browser. Extract multi-edition backups first. For annotated USFM, review the reading copy choices and any exclusions before staging. Verify their order and final verse numbers. Supply missing details for outside files. You are responsible for permission to use translations you add.', 'inline-bible-verses' ) .
					'</p><p>' . esc_html__( 'Choose Stage translation. If a request fails, note the step and any HTTP status for your administrator. After a pause, retry with the same files and details. Discard unfinished import clears partial work after confirmation. A staged copy leaves the current selection unchanged.', 'inline-bible-verses' ) .
					'</p><p>' . esc_html__( 'Choose Reload library. Search by title or code, or filter by language. Activate uses the available code shown. Check the default box to use that edition for untagged references too. Change the default and edit codes later in Reader settings. Switch back restores the previous copy.', 'inline-bible-verses' ) . '</p><p>' . esc_html__( 'In Manage translation, Deactivate stops previews for that edition and clears its code and default assignment. The books stay available for export or reactivation. Delete removes all revisions of that edition and any names unique to them. Built-in names and names you added stay available.', 'inline-bible-verses' ) . '</p>',
			)
		);
		get_current_screen()?->add_help_tab(
			array(
				'id'      => 'ibverses-transfers',
				'title'   => __( 'Backups and removal', 'inline-bible-verses' ),
				'content' => '<p>' . esc_html__( 'Choose Export USFM or Export USJ for a revision. Prepare for uninstall offers a ZIP of all retained revisions, including staged and previous copies. Keep it private. Import an individual edition ZIP directly. For a multi-edition backup, extract it and select all books from one edition folder at a time. Back up site settings separately.', 'inline-bible-verses' ) .
					'</p><p>' . esc_html__( 'Select a translation, choose Delete and then Confirm. This removes all its revisions and its registry record, and clears its citation code and default selection. Press Escape to cancel. To delete a whole language, clear the search, filter by that language and choose Delete language. Finish or discard a paused import first. Deactivation preserves imports and settings. WordPress Delete removes verified copies and settings. If ownership cannot be verified, resolve the warning before retrying.', 'inline-bible-verses' ) . '</p>',
			)
		);
		get_current_screen()?->add_help_tab(
			array(
				'id'      => 'ibverses-references',
				'title'   => __( 'References', 'inline-bible-verses' ),
				'content' => '<p>' . esc_html__( 'Type a reference such as Luke 3:16 or John 4:3–5:10 (KJV). Choose a default and assign each translation code under Reader settings. Missing, ambiguous or invalid references stay plain. Display labels can preserve the original or use full, abbreviated or short book names. On WordPress 6.7 or later, try an individual published post. To include Pages, enable Show scripture previews on Pages in Reading and save. Hover or focus for a preview, then click, tap or press Enter to read. Use Read full passage for a longer selection. At high zoom, press Enter to give the passage more room. Tab to the text to scroll, then Tab again to continue. Press Escape or choose Close to return. Use Scripture check in the editor to keep a single occurrence as plain text or restore its preview. Automatic detection never resaves posts. Deactivate the plugin to show the saved references and any translation codes as ordinary text. Refresh page caches and check as a signed-out visitor. Settings, imported copies and individual exclusions are retained. The reader follows the site theme by default. Under Appearance choose a light or dark palette, adjust colors and size, or remove the appearance override to restore the theme.', 'inline-bible-verses' ) .
					'</p><p>' . esc_html__( 'Psalms Chapter 19:1 also works. You can put a colon after a reference to introduce a quotation. Simple notes such as [the people] can share the paragraph. Keep shortcodes in separate paragraphs. Readers can also open previews in plain image captions.', 'inline-bible-verses' ) . '</p>',
			)
		);
	}

	/**
	 * Sign the choices displayed next to this generation.
	 *
	 * @param string              $op Operation.
	 * @param string              $id Catalog identifier.
	 * @param int                 $generation Active generation.
	 * @param array<string,mixed> $saved Reader settings.
	 */
	public static function action( string $op, string $id, int $generation, array $saved ): string {
		$action = 'ibverses_' . $op . '_' . $id . '_' . $generation;
		if ( in_array( $op, array( 'activate', 'default', 'deactivate' ), true ) ) {
			$action .= '_' . hash( 'sha256', (string) wp_json_encode( array( $saved['default'], $saved['bindings'] ) ) );
		}
		return $action;
	}

	/**
	 * Return a public-safe explanation without database details.
	 *
	 * @param string $code Internal status.
	 */
	private static function message( string $code ): string {
		switch ( $code ) {
			case 'code_conflict':
				return __( 'The revision uses a different translation code. Clear the existing assignment in Reader settings and save before switching revisions.', 'inline-bible-verses' );
			case 'unassigned':
				return __( 'Translation activated without a citation code. Set it as the default or assign a free code in Reader settings to enable previews.', 'inline-bible-verses' );
			case 'inactive':
				return __( 'Translation deactivated. You can still export it or activate it again. Check your default and citation codes in Reader settings.', 'inline-bible-verses' );
			case 'activated':
				return __( 'Translation activated. Review its citation code and default status below.', 'inline-bible-verses' );
			case 'default':
				return __( 'Default translation saved. Check an untagged reference in a published post.', 'inline-bible-verses' );
			case 'choices_failed':
				return __( 'The source is active, but reader settings could not be saved. Review the default and codes in Reader settings.', 'inline-bible-verses' );
			case 'selected':
				return __( 'Source verified and selected. Review the default and codes in Reader settings.', 'inline-bible-verses' );
			case 'copy_mismatch':
				return __( 'The stored copy failed verification. Keep the current source and restore a verified backup.', 'inline-bible-verses' );
			case 'removed':
				return __( 'Translation data deleted.', 'inline-bible-verses' );
			case 'detach_failed':
				return __( 'Could not update reader settings. No translations were deleted. Check the saved settings and try again.', 'inline-bible-verses' );
			case 'owner_mismatch':
				return __( 'A table no longer matches its ownership record. Check the database backup and table ownership before trying again.', 'inline-bible-verses' );
			case 'removal_pending':
				return __( 'Removal did not finish. Check table permissions, reload the library and repeat the confirmed removal to finish cleanup.', 'inline-bible-verses' );
			case 'incomplete':
				return __( 'The library is incomplete. Restore the catalog or finish the interrupted removal.', 'inline-bible-verses' );
			case 'pending':
				return __( 'Finish or discard the unfinished import before removing its translation or language.', 'inline-bible-verses' );
			case 'busy':
				return __( 'Another operation is in progress. Refresh the page and retry.', 'inline-bible-verses' );
			case 'unavailable':
				return __( 'Choose a verified copy in the translation library. If none is available, restore a backup or import a new edition.', 'inline-bible-verses' );
			default:
				return __( 'Operation stopped. Reload the library and check the approved source, available space and database permissions.', 'inline-bible-verses' );
		}
	}

	/**
	 * Verify a site administrator’s selection against the current registry.
	 *
	 * @param array<string,mixed>|null $post  Unslashed request or null for the admin form.
	 * @param string                   $focus Verified edition to reopen after a quick action.
	 */
	public static function handle( ?array $post = null, string &$focus = '' ): string {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return 'denied';
		}
		$fields = array( 'operation', 'edition', 'generation', '_wpnonce' );
		if ( null === $post ) {
			$post = array();
			if ( isset( $_POST['make_default'] ) ) {
				$fields[] = 'make_default';
			}
			foreach ( $fields as $field ) {
				if ( ! isset( $_POST[ $field ] ) || ! is_string( $_POST[ $field ] ) ) {
					return 'denied';
				}
				$value = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
				// The allowed ASCII alphabet never requires slashes. Reject rewritten tokens.
				if ( $value !== $_POST[ $field ] || ! preg_match( '/^[a-zA-Z0-9_]{1,64}$/D', $value ) ) {
					return 'denied';
				}
				$post[ $field ] = $value;
			}
		}
		foreach ( $fields as $field ) {
			if ( ! isset( $post[ $field ] ) || ! is_string( $post[ $field ] ) || strlen( $post[ $field ] ) > 64 ) {
				return 'denied';
			}
		}
		$op         = $post['operation'];
		$id         = $post['edition'];
		$generation = $post['generation'];
		$make       = array_key_exists( 'make_default', $post );
		if ( ! preg_match( '/^(0|[1-9][0-9]{0,14})$/D', $generation ) ||
			! in_array( $op, array( self::STORE, 'previous', 'activate', 'default', 'deactivate' ), true ) ||
			! preg_match( '/^[a-f0-9]{64}$/D', $id ) || ( $make && ( 'activate' !== $op || '1' !== $post['make_default'] ) ) ||
			! wp_verify_nonce( $post['_wpnonce'], self::action( $op, $id, (int) $generation, Settings::read() ) ) ) {
			return 'denied';
		}
		$previous = $wpdb->suppress_errors();
		try {
			return ( new Registry( '@upload' ) )->exclusive(
				static function () use ( $id, $op, $generation, $post, $make, &$focus ) {
					if ( ! wp_verify_nonce( $post['_wpnonce'], self::action( $op, $id, (int) $generation, Settings::read() ) ) ) {
						return 'busy';
					}
					$record = Catalog::entries()[ $id ] ?? null;
					if ( ! $record ) {
						return 'denied';
					}
					if ( 'deactivate' === $op ) {
						$focus = $id;
						return Switcher::deactivate( $id, $record, (int) $generation );
					}
					if ( ! in_array( $op, array( 'activate', 'default' ), true ) ) {
						return Switcher::select( $id, $record, $op, (int) $generation );
					}
					if ( 'default' === $op ) {
						$state = ( new Registry( Catalog::key( $record ) ) )->read();
						if ( ( $state['active']['id'] ?? null ) !== $id || self::STORE !== ( $state['active']['mode'] ?? null ) ) {
							return 'unavailable';
						}
					}
					Switcher::select( $id, $record, self::STORE, (int) $generation );
					$focus = $id;
					try {
						if ( Settings::library_choices( $record, 'activate' === $op, $make || 'default' === $op ) ) {
							$choices = Settings::read();
							$key     = Catalog::key( $record );
							if ( $key !== $choices['default'] && ! in_array( $key, $choices['bindings'], true ) ) {
								return 'unassigned';
							}
							return $make || 'default' === $op ? 'default' : 'activated';
						}
					} catch ( \Throwable $failure ) {
						return 'choices_failed';
					}
					return 'choices_failed';
				}
			);
		} catch ( PreflightFailure $error ) {
			return $error->getMessage();
		} catch ( \Throwable $error ) {
			return 'storage_failed';
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** Accept revision changes only over POST. */
	public static function submit(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$focus  = '';
		$result = 'POST' === $method ? self::handle( null, $focus ) : 'denied';
		self::finish( $result, $focus );
	}

	/**
	 * Redirect after a library action or stop an unauthorized request.
	 *
	 * @param string $result Internal status code.
	 * @param string $focus  Verified edition anchor.
	 * @return never
	 */
	public static function finish( string $result, string $focus = '' ): void {
		if ( 'denied' === $result ) {
			wp_die( esc_html__( 'This action is not authorized. Reload the library and try again.', 'inline-bible-verses' ), '', array( 'response' => 403 ) );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'ibverses_result' => $result,
					'ibverses_notice' => wp_create_nonce( 'ibverses_result_' . $result ),
				),
				admin_url( 'options-general.php?page=inline-bible-verses' . ( preg_match( '/^[a-f0-9]{64}$/D', $focus ) ? '#ibverses-edition-' . $focus : '#ibverses-library' ) )
			)
		);
		exit;
	}

	/**
	 * Show the library before reader settings and backup controls.
	 *
	 * @throws Storage\PreflightFailure Caught locally if registry ownership is uncertain.
	 */
	public static function render(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><div class="ibverses-library" id="ibverses-library">';
		echo '<div class="ibverses-mast"><div><div class="ibverses-kicker"><span class="dashicons dashicons-book-alt" aria-hidden="true"></span> ' . esc_html__( 'Inline Bible Verses', 'inline-bible-verses' ) . '</div>';
		echo '<h1>' . esc_html__( 'Translation library', 'inline-bible-verses' ) . '</h1></div>';
		EditionBrowser::import_button();
		echo '</div>';
		if ( isset( $_GET['ibverses_result'], $_GET['ibverses_notice'] ) && is_string( $_GET['ibverses_result'] ) && is_string( $_GET['ibverses_notice'] ) ) {
			$result = sanitize_key( wp_unslash( $_GET['ibverses_result'] ) );
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['ibverses_notice'] ) ), 'ibverses_result_' . $result ) ) {
				echo '<p role="status" class="ibverses-notice">' . esc_html( self::message( $result ) ) . '</p>';
			}
		}
		$panel    = null;
		$books    = array();
		$previous = $wpdb->suppress_errors();
		try {
			if ( ! Storage\Registry::ready() ) {
				throw new Storage\PreflightFailure( 'owner_mismatch' );
			}
			$inventory = new Storage\Inventory();
			$inventory->check_storage();
			$panel = new LibraryPanel( $inventory );
			TransfersPanel::upload();
			$books = ( new EditionBrowser( $inventory, $panel ) )->render();
		} catch ( \Throwable $error ) {
			echo '<p role="alert">' . esc_html__( 'The library could not load. Check the registry, ownership labels and catalog against a trusted backup.', 'inline-bible-verses' ) . '</p>';
			$panel = null;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( $panel ) {
			BookReview::render( $books );
		}
		Inspection::render();
		echo '</div><div id="ibverses-translations"><h2>' . esc_html__( 'Reader settings', 'inline-bible-verses' ) . '</h2>';
		Preferences::render();
		echo '</div>';
		if ( $panel ) {
			$panel->manage();
		}
		echo '</div>';
	}
}
