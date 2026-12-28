<?php
/**
 * Authenticated, site-local library operations.
 *
 * SPDX-License-Identifier: GPL-3.0-only
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Storage\Inventory;
use InlineBibleVerses\Storage\PreflightFailure;
use InlineBibleVerses\Storage\Registry;
use InlineBibleVerses\Storage\Removal;

/** Only POSTed, signed forms can remove imports or deactivate the plugin. */
final class Management {
	/** Plugin identifier used by the WordPress deactivation API. */
	public const PLUGIN = 'inline-bible-verses/inline-bible-verses.php';

	/** Check the state again after the WordPress API has completed. */
	private static function deactivate(): string {
		deactivate_plugins( self::PLUGIN, false, false );
		return is_plugin_active( self::PLUGIN ) ? 'storage_failed' : 'deactivated';
	}

	/** Handle one request. All permission and nonce checks precede changes. */
	public static function submit(): void {
		global $wpdb;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$fields = array();
		foreach ( array( 'operation', 'target', 'snapshot', '_wpnonce', 'confirm' ) as $name ) {
			if ( ! isset( $_POST[ $name ] ) || ! is_string( $_POST[ $name ] ) ) {
				Admin::finish( 'denied' );
			}
			$value = sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
			// Reject tokens altered by unslashing or sanitization.
			if ( $value !== $_POST[ $name ] || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $value ) ) {
				Admin::finish( 'denied' );
			}
			$fields[ $name ] = $value;
		}
		$op     = $fields['operation'];
		$target = $fields['target'];
		$stamp  = $fields['snapshot'];
		$nonce  = $fields['_wpnonce'];
		if ( 'POST' !== $method || ! current_user_can( 'manage_options' ) || ! $target || ! $nonce ||
			! preg_match( '/^[a-f0-9]{64}$/D', $stamp ) || ! wp_verify_nonce( $nonce, Inventory::action( $op, $target, $stamp ) ) ||
			! in_array( $op, array( 'remove', 'remove_language', 'deactivate' ), true ) || 'yes' !== $fields['confirm'] ) {
			Admin::finish( 'denied' );
		}
		$previous = $wpdb->suppress_errors();
		try {
			$result = ( new Registry( '@upload' ) )->exclusive(
				static function () use ( $op, $target, $stamp ) {
					$inventory = new Inventory();
					if ( ! hash_equals( $inventory->management_stamp, $stamp ) ) {
						return 'denied';
					}
					if ( 'remove' === $op || 'remove_language' === $op ) {
						return Removal::run( $inventory, $target, 'remove_language' === $op );
					}
					if ( 'all' === $target && current_user_can( 'deactivate_plugin', self::PLUGIN ) &&
						! is_plugin_active_for_network( self::PLUGIN ) && is_plugin_active( self::PLUGIN ) ) {
						return self::deactivate();
					}
					return 'denied';
				}
			);
		} catch ( PreflightFailure $failure ) {
			$result = $failure->getMessage();
		} catch ( \Throwable $failure ) {
			$result = 'storage_failed';
		} finally {
			$wpdb->suppress_errors( $previous );
		}
		if ( 'deactivated' === $result ) {
			wp_safe_redirect( admin_url( 'plugins.php?deactivate=true' ) );
			exit;
		}
		Admin::finish( $result );
	}
}
