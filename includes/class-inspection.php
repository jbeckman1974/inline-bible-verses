<?php
/**
 * On-demand administrator inspection and optional maintenance notification.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Storage\InspectionReport;

/** A manual report is read-only. Only explicit maintenance can set a notice. */
final class Inspection {
	private const FLAG   = 'ibverses_inspection_attention';
	private const HEALTH = 'ibverses_inspection_health';

	/** Reuse WordPress's existing Site Health event only after explicit site opt-in. */
	public static function site_health(): void {
		if ( 'yes' === get_option( self::HEALTH ) ) {
			self::maintenance();
		}
	}

	/** Called only by the site's own maintenance integration. No schedule or remote endpoint. */
	public static function maintenance(): void {
		if ( InspectionReport::run()->attention() ) {
			update_option( self::FLAG, '1', false );
		} else {
			delete_option( self::FLAG );
		}
	}

	/** Send administrators straight to the panel without running a check on login. */
	private static function url(): string {
		return admin_url( 'options-general.php?page=inline-bible-verses#ibverses-inspection' );
	}

	/** Request explicit review without exposing site metadata or running a scan. */
	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( self::FLAG ) ) {
			return;
		}
		// The signed recheck presents a fresh status on this same page.
		if ( isset( $_POST['ibverses_inspect'], $_POST['ibverses_inspect_nonce'] ) &&
			is_string( $_POST['ibverses_inspect'] ) && is_string( $_POST['ibverses_inspect_nonce'] ) &&
			'recheck' === sanitize_key( wp_unslash( $_POST['ibverses_inspect'] ) ) &&
			wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ibverses_inspect_nonce'] ) ), 'ibverses_inspect_recheck' ) ) {
			return;
		}
		echo '<div class="notice notice-warning ibverses-inspection-notice"><p>';
		echo esc_html__( 'Inline Bible Verses found a storage issue during maintenance.', 'inline-bible-verses' ) . ' ';
		echo '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Review storage', 'inline-bible-verses' ) . '</a></p></div>';
	}

	/** Authenticate each operation separately, including an explicit recheck of a flagged site. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$flagged = (bool) get_option( self::FLAG );
		$enabled = 'yes' === get_option( self::HEALTH );
		$toggle  = $enabled ? 'disable' : 'enable';
		$report  = null;
		$invalid = false;
		if ( isset( $_POST['ibverses_inspect'], $_SERVER['REQUEST_METHOD'] ) && 'post' === sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			$action = is_string( $_POST['ibverses_inspect'] ) ? sanitize_key( wp_unslash( $_POST['ibverses_inspect'] ) ) : '';
			if ( ! isset( $_POST['ibverses_names'] ) && ! isset( $_POST['ibverses_action'] ) && ( 'report' === $action || $toggle === $action || ( 'recheck' === $action && $flagged ) ) &&
				isset( $_POST['ibverses_inspect_nonce'] ) && is_string( $_POST['ibverses_inspect_nonce'] ) &&
				wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ibverses_inspect_nonce'] ) ), 'ibverses_inspect_' . $action ) ) {
				if ( $toggle === $action ) {
					if ( $enabled ) {
						delete_option( self::HEALTH );
					} else {
						update_option( self::HEALTH, 'yes', false );
					}
					$enabled = 'yes' === get_option( self::HEALTH );
					$toggle  = $enabled ? 'disable' : 'enable';
				} else {
					$report = InspectionReport::run();
					if ( 'recheck' === $action && ! $report->attention() ) {
						delete_option( self::FLAG );
						$flagged = (bool) get_option( self::FLAG );
					}
				}
			} else {
				$invalid = true;
			}
		}
		echo '<section class="ibverses-inspection" id="ibverses-inspection" aria-labelledby="ibverses-inspection-title" tabindex="-1">';
		echo '<h2 id="ibverses-inspection-title">' . esc_html__( 'Storage inspection', 'inline-bible-verses' ) . '</h2>';
		echo '<p>' . esc_html__( 'Checks this site’s registry, ownership labels and row counts. This report does not change your data or verify the text.', 'inline-bible-verses' ) . '</p>';
		echo '<div class="ibverses-inspection-actions"><form action="' . esc_url( self::url() ) . '" method="post">';
		wp_nonce_field( 'ibverses_inspect_report', 'ibverses_inspect_nonce', false );
		echo '<button type="submit" class="button" name="ibverses_inspect" value="report">' . esc_html__( 'Inspect storage', 'inline-bible-verses' ) . '</button></form>';
		if ( $flagged ) {
			echo '<form action="' . esc_url( self::url() ) . '" method="post">';
			echo '<input type="hidden" name="ibverses_inspect_nonce" value="' . esc_attr( wp_create_nonce( 'ibverses_inspect_recheck' ) ) . '">';
			echo '<button type="submit" class="button" name="ibverses_inspect" value="recheck">' . esc_html__( 'Recheck and clear notice if resolved', 'inline-bible-verses' ) . '</button></form>';
		}
		echo '</div>';
		if ( $invalid ) {
			echo '<p role="alert">' . esc_html__( 'The inspection request expired. Please try again.', 'inline-bible-verses' ) . '</p>';
		} elseif ( $report ) {
			self::results( $report );
		}
		echo '<form class="ibverses-inspection-health" action="' . esc_url( self::url() ) . '" method="post">';
		echo '<p>' . esc_html__( 'Optional checks run during scheduled WordPress Site Health maintenance. Only a notice is saved if an administrator needs to review a problem.', 'inline-bible-verses' ) . '</p>';
		echo '<input type="hidden" name="ibverses_inspect_nonce" value="' . esc_attr( wp_create_nonce( 'ibverses_inspect_' . $toggle ) ) . '">';
		echo '<button type="submit" class="button" name="ibverses_inspect" value="' . esc_attr( $toggle ) . '">' . ( $enabled
			? esc_html__( 'Disable checks during Site Health maintenance', 'inline-bible-verses' )
			: esc_html__( 'Enable checks during Site Health maintenance', 'inline-bible-verses' ) ) . '</button>';
		echo '</form></section>';
	}

	/**
	 * Keep warnings and next steps visible even if the registry itself is unavailable.
	 *
	 * @param InspectionReport $report Read-only snapshot.
	 */
	private static function results( InspectionReport $report ): void {
		echo '<div class="ibverses-inspection-report">';
		echo '<p role="status"><strong>' . ( $report->attention()
			? esc_html__( 'Storage needs attention. Back up the database before making any changes.', 'inline-bible-verses' )
			: esc_html__( 'No storage issues found.', 'inline-bible-verses' ) ) . '</strong></p>';
		if ( $report->unavailable ) {
			echo '<p>' . esc_html__( 'The registry is unavailable. Restore the registry and translation tables from the same backup.', 'inline-bible-verses' ) . '</p>';
		}
		if ( $report->incomplete ) {
			echo '<p>' . esc_html__( 'Some records could not be checked. Ask your host to verify the database and compare it with a trusted backup.', 'inline-bible-verses' ) . '</p>';
		}
		if ( $report->rows ) {
			self::table( $report );
		}
		echo '</div>';
	}

	/**
	 * Translate fixed codes only and escape every cell. Use exact site identifiers for support.
	 *
	 * @param InspectionReport $report Metadata only.
	 */
	private static function table( InspectionReport $report ): void {
		$headers = array(
			__( 'Physical table', 'inline-bible-verses' ),
			__( 'Edition', 'inline-bible-verses' ),
			__( 'Language', 'inline-bible-verses' ),
			__( 'Revision', 'inline-bible-verses' ),
			__( 'Registration', 'inline-bible-verses' ),
			__( 'Ownership', 'inline-bible-verses' ),
			__( 'Rows found / expected', 'inline-bible-verses' ),
			__( 'Recommended action', 'inline-bible-verses' ),
		);
		$labels  = array(
			'registered' => __( 'Registered', 'inline-bible-verses' ),
			'pending'    => __( 'Pending import', 'inline-bible-verses' ),
			'both'       => __( 'Registered with pending import', 'inline-bible-verses' ),
			'extra'      => __( 'Unregistered', 'inline-bible-verses' ),
			'catalog'    => __( 'Catalog only', 'inline-bible-verses' ),
			'hidden'     => __( 'Catalog entry missing', 'inline-bible-verses' ),
			'labels'     => __( 'Book labels missing or damaged', 'inline-bible-verses' ),
			'retiring'   => __( 'Removal interrupted', 'inline-bible-verses' ),
			'broken'     => __( 'Registration incomplete', 'inline-bible-verses' ),
			'mismatch'   => __( 'Row count mismatch', 'inline-bible-verses' ),
			'matches'    => __( 'Matches', 'inline-bible-verses' ),
			'blank'      => __( 'Label missing', 'inline-bible-verses' ),
			'conflict'   => __( 'Conflict', 'inline-bible-verses' ),
			'missing'    => __( 'Table missing', 'inline-bible-verses' ),
			'unknown'    => __( 'Unverified', 'inline-bible-verses' ),
		);
		$actions = array(
			''         => __( 'No action needed.', 'inline-bible-verses' ),
			'resume'   => __( 'Resume with the same files or discard the unfinished import in the library.', 'inline-bible-verses' ),
			'restore'  => __( 'Restore a matching backup or reimport a verified edition.', 'inline-bible-verses' ),
			'preserve' => __( 'Preserve this table. Verify its origin against a trusted backup before any change.', 'inline-bible-verses' ),
			'retry'    => __( 'Check the catalog and registry against a backup before retrying removal.', 'inline-bible-verses' ),
			'catalog'  => __( 'Check the site’s import permissions and catalog against a trusted backup.', 'inline-bible-verses' ),
		);
		echo '<div class="ibverses-inspection-scroll" role="region" aria-labelledby="ibverses-inspection-title" tabindex="0"><table class="widefat striped">';
		echo '<caption class="screen-reader-text">' . esc_html__( 'Storage inspection', 'inline-bible-verses' ) . '</caption><thead><tr>';
		foreach ( $headers as $header ) {
			echo '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $report->rows as $row ) {
			$parts  = explode( '.', (string) ( $row['key'] ?? '' ) );
			$actual = $row['actual'] ?? null;
			$count  = ! is_int( $actual ) ? '—' : number_format_i18n( $actual ) . ( $actual > 220000 ? '+' : '' );
			echo '<tr><th scope="row"><bdi>' . esc_html( $row['table'] ?? '—' ) . '</bdi></th>';
			echo '<td><bdi>' . esc_html( isset( $parts[2] ) ? $parts[0] . ' · ' . $parts[2] : '—' ) . '</bdi></td>';
			echo '<td>' . esc_html( $parts[1] ?? '—' ) . '</td><td>' . esc_html( (string) ( $row['revision'] ?? '—' ) ) . '</td>';
			echo '<td>' . esc_html( $labels[ $row['registration'] ?? 'unknown' ] ?? $labels['unknown'] ) . '</td><td>' . esc_html( $labels[ $row['ownership'] ?? 'unknown' ] ?? $labels['unknown'] ) . '</td>';
			echo '<td><bdi dir="ltr">' . esc_html( $count . ' / ' . ( is_int( $row['expected'] ?? null ) ? number_format_i18n( $row['expected'] ) : '—' ) ) . '</bdi></td>';
			echo '<td>' . esc_html( $actions[ $row['action'] ?? 'preserve' ] ?? $actions['preserve'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
