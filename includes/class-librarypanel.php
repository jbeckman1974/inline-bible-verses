<?php
/**
 * Transfer checks, revision downloads and library management forms.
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

/** Render controls only for operations available to this administrator. */
final class LibraryPanel {
	/**
	 * Verified site inventory.
	 *
	 * @var Inventory
	 */
	private Inventory $inventory;

	/**
	 * Use the same inventory for confirmation and rendering.
	 *
	 * @param Inventory $inventory Site catalog with stored revisions.
	 */
	public function __construct( Inventory $inventory ) {
		$this->inventory = $inventory;
	}

	/**
	 * Bind one form to the operation, site, scope and current snapshot.
	 *
	 * @param string $op     Operation.
	 * @param string $target Exact target.
	 * @param string $label  Translated button text.
	 * @param string $prompt Confirmation for removal or deactivation.
	 */
	private function form( string $op, string $target, string $label, string $prompt ): void {
		$class = match ( $op ) {
			'remove'          => 'ibverses-remove-one',
			'remove_language' => 'ibverses-remove-all',
			default           => 'ibverses-deactivate-plugin',
		};
		echo '<form class="' . esc_attr( $class ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="ibverses_manage">';
		echo '<input type="hidden" name="operation" value="' . esc_attr( $op ) . '">';
		echo '<input type="hidden" name="target" value="' . esc_attr( $target ) . '">';
		echo '<input type="hidden" name="snapshot" value="' . esc_attr( $this->inventory->management_stamp ) . '">';
		$nonce = wp_create_nonce( Inventory::action( $op, $target, $this->inventory->management_stamp ) );
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( $nonce ) . '">';
		if ( 'deactivate' === $op ) {
			echo '<p><label><input type="checkbox" name="confirm" value="yes" required> ' . esc_html( $prompt ) . '</label></p>';
			submit_button( $label, 'secondary', '', true );
		} else {
			echo '<span>' . esc_html( $prompt ) . '</span>';
			echo '<button class="button ibverses-danger" type="submit" name="confirm" value="yes">' . esc_html( $label ) . '</button>';
			echo '<button hidden type="button" class="ibverses-cancel" aria-label="' . esc_attr__( 'Cancel', 'inline-bible-verses' ) . '"><span aria-hidden="true" class="dashicons dashicons-no-alt"></span></button>';
		}
		echo '</form>';
	}

	/**
	 * Keep the signed form separate from its trigger, including without JavaScript.
	 *
	 * @param string $op     Edition or exact language removal.
	 * @param string $target Representative ID or language tag.
	 * @param string $id     Unique DOM suffix.
	 * @param string $prompt Concise scope confirmation.
	 */
	private function popover( string $op, string $target, string $id, string $prompt ): void {
		$single = 'remove' === $op;
		$label  = $single ? __( 'Delete', 'inline-bible-verses' ) : __( 'Delete language', 'inline-bible-verses' );
		$style  = $single ? 'button ibverses-danger' : 'button-link';
		echo '<div class="ibverses-delete-anchor">';
		echo '<button type="button" hidden class="' . esc_attr( $style ) . ' ibverses-delete" aria-expanded="false" aria-controls="ibverses-removal-' . esc_attr( $id ) . '">';
		if ( $single ) {
			echo '<span class="dashicons dashicons-trash" aria-hidden="true"></span> ';
		}
		echo esc_html( $label ) . '</button>';
		echo '<details class="ibverses-removal" id="ibverses-removal-' . esc_attr( $id ) . '"><summary>' . esc_html( $label ) . '</summary>';
		echo '<div class="ibverses-popover" role="group" tabindex="-1" aria-label="' . esc_attr( $prompt ) . '">';
		$this->form( $op, $target, __( 'Confirm', 'inline-bible-verses' ), $prompt );
		echo '</div></details></div>';
	}

	/**
	 * Keep revision downloads beside the edition-wide action.
	 *
	 * @param string              $id    Catalog entry.
	 * @param array<string,mixed> $saved Current reader assignments.
	 * @param callable|null       $deactivate Signed edition form for the active revision only.
	 */
	public function revision( string $id, array $saved, ?callable $deactivate = null ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$record = $this->inventory->entries[ $id ];
		$key    = Catalog::key( $record );
		$target = $this->inventory->groups[ $record['language'] ][ $key ] ?? '';
		$export = current_user_can( 'export' ) && isset( $this->inventory->items[ $id ] ) && EditionContent::verified_labels( $this->inventory->items[ $id ]['copy'] );
		if ( ! $export && ! $target && ! $deactivate ) {
			return;
		}
		echo '<div class="ibverses-exports"><div><h3>' . esc_html__( 'Manage translation', 'inline-bible-verses' ) . '</h3>';
		if ( $export ) {
			echo '<p>' . ( 1 === count( $record['books'] ) ? esc_html__( 'One book file', 'inline-bible-verses' ) : esc_html__( 'One file per book in a ZIP', 'inline-bible-verses' ) ) . '</p>';
		}
		echo '</div><div class="ibverses-tools-row">';
		if ( $export ) {
			TransfersPanel::download( $id );
		}
		if ( $deactivate ) {
			$deactivate();
		}
		if ( $target ) {
			$bound = array_search( $key, $saved['bindings'], true );
			$code  = false === $bound ? $record['code'] : $bound;
			if ( $key === $saved['default'] ) {
				/* translators: %s: Citation code of the current default translation. */
				$code = sprintf( __( '%s (default)', 'inline-bible-verses' ), $code );
			}
			$count = count( $this->inventory->states[ $key ]['copies'] );
			if ( $count > 1 ) {
				/* translators: 1: Number of stored revisions, 2: Translation code. */
				$prompt = sprintf( __( 'Delete all %1$d revisions of %2$s?', 'inline-bible-verses' ), $count, $code );
			} else {
				/* translators: %s: Translation code. */
				$prompt = sprintf( __( 'Delete %s?', 'inline-bible-verses' ), $code );
			}
			$this->popover( 'remove', $target, $id, $prompt );
		}
		echo '</div></div>';
	}

	/** Show bulk deletion only under an explicit language filter, away from individual editions. */
	public function languages(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		foreach ( $this->inventory->groups as $tag => $group ) {
			echo '<div class="ibverses-remove-language" data-language="' . esc_attr( $tag ) . '" hidden>';
			if ( isset( $this->inventory->hidden[ $tag ] ) ) {
				echo '<p>' . esc_html__( 'Restore hidden translations before deleting this language.', 'inline-bible-verses' ) . '</p>';
			} else {
				$count = count( $group );
				/* translators: 1: Number of editions, 2: Exact language tag. */
				$prompt = sprintf( _n( 'Delete %1$d edition in %2$s?', 'Delete all %1$d editions in %2$s?', $count, 'inline-bible-verses' ), $count, $tag );
				$this->popover( 'remove_language', $tag, 'lang-' . $tag, $prompt );
			}
			echo '</div>';
		}
	}

	/** A combined backup must never quietly omit a stored revision. */
	private function backup(): void {
		if ( $this->inventory->incomplete ) {
			echo '<p>' . esc_html__( 'The catalog is missing an imported revision or a removal was interrupted. Restore the catalog or complete removal before exporting all.', 'inline-bible-verses' ) . '</p>';
			return;
		}
		if ( ! $this->inventory->items ) {
			echo '<p>' . esc_html__( 'No imported copies to download. Keep your original files separately.', 'inline-bible-verses' ) . '</p>';
			return;
		}
		foreach ( $this->inventory->items as $item ) {
			if ( ! EditionContent::verified_labels( $item['copy'] ) ) {
				echo '<p>' . esc_html__( 'Restore the missing titles and book names before exporting all translations.', 'inline-bible-verses' ) . '</p>';
				return;
			}
		}
		if ( current_user_can( 'export' ) ) {
			echo '<p>' . esc_html__( 'Download all retained revisions as a ZIP up to 128 MiB. For larger libraries, export revisions separately. Keep backups private and restore one edition at a time.', 'inline-bible-verses' ) . '</p>';
			TransfersPanel::download( 'all' );
		}
	}

	/**
	 * Link from the Plugins screen while this plugin is still loaded.
	 *
	 * @param array<string,string> $links WordPress plugin actions.
	 * @return array<string,string>
	 */
	public static function links( array $links ): array {
		if ( current_user_can( 'manage_options' ) ) {
			$links['ibverses_prepare'] = '<a href="' . esc_url( admin_url( 'options-general.php?page=inline-bible-verses#ibverses-prepare' ) ) . '">' . esc_html__( 'Prepare for uninstall', 'inline-bible-verses' ) . '</a>';
		}
		return $links;
	}

	/** Offer a backup while the plugin still runs. Deactivation remains reversible. */
	public function manage(): void {
		echo '<hr><h3 id="ibverses-prepare">' . esc_html__( 'Prepare for uninstall', 'inline-bible-verses' ) . '</h3>';
		echo '<p>' . esc_html__( 'Would you like to export your translations first? Back up the whole site for settings and recovery. Deactivation keeps your data. WordPress Delete removes all imported revisions and preferences without another export prompt.', 'inline-bible-verses' ) . '</p>';
		$this->backup();
		if ( current_user_can( 'deactivate_plugin', Management::PLUGIN ) && ! is_plugin_active_for_network( Management::PLUGIN ) ) {
			$this->form( 'deactivate', 'all', __( 'Deactivate and return to Plugins', 'inline-bible-verses' ), __( 'I saved the translations I need or choose to continue without exporting.', 'inline-bible-verses' ) );
		}
	}
}
