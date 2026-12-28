<?php
/**
 * Site-local passage generations and rendered-page eviction.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Storage\Removal;

/** Integrate with WordPress without connecting to a cache server. */
final class CachePolicy {
	/**
	 * Operator policy takes precedence at any filter priority.
	 *
	 * @param string $edition Exact edition key.
	 */
	public static function persistent( string $edition ): bool {
		return true === apply_filters( 'ibverses_persistent_cache', Settings::read()['persistent'], $edition );
	}

	/** Scope signed passages to the current settings generation on this site. */
	public static function generation(): string {
		$epoch = get_option( 'ibverses_cache_epoch', '' );
		return VERSION . '/' . ( is_string( $epoch ) && wp_is_uuid( $epoch, 4 ) ? $epoch : '' );
	}

	/** Retry deferred maintenance without repeatedly clearing page caches. */
	public static function check_build(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$build = get_option( 'ibverses_reader_build' );
		if ( VERSION . '-pending' === $build ) {
			if ( Removal::upgrade() ) {
				update_option( 'ibverses_reader_build', VERSION, false );
			}
		} elseif ( VERSION !== $build ) {
			self::activated();
		}
	}

	/** Also cover reactivation of the same release. */
	public static function activated(): void {
		update_option( 'ibverses_reader_build', Removal::upgrade() ? VERSION : VERSION . '-pending', false );
		self::refresh( 'activate' );
	}

	/** Keep settings and imported copies for reactivation. */
	public static function deactivated(): void {
		self::refresh( 'deactivate' );
	}

	/**
	 * Match individual and bulk WordPress updates of this plugin only.
	 *
	 * @param mixed               $upgrader WordPress upgrader.
	 * @param array<string,mixed> $context Update context.
	 */
	public static function upgraded( $upgrader, array $context ): void {
		$plugins = $context['plugins'] ?? array( $context['plugin'] ?? '' );
		$file    = plugin_basename( dirname( __DIR__ ) . '/inline-bible-verses.php' );
		if ( 'plugin' === ( $context['type'] ?? '' ) && 'update' === ( $context['action'] ?? '' ) &&
			is_array( $plugins ) && in_array( $file, $plugins, true ) ) {
			self::refresh( 'update' );
		}
	}

	/** Called only after WordPress has written the changed option. */
	public static function settings(): void {
		self::refresh( 'settings' );
	}

	/** A new registry generation already isolates changed source data. */
	public static function source(): void {
		self::pages( 'source' );
	}

	/**
	 * Old entries expire after five minutes. Never flush an unrelated cache.
	 *
	 * @param string $reason Lifecycle event.
	 */
	private static function refresh( string $reason ): void {
		update_option( 'ibverses_cache_epoch', wp_generate_uuid4(), false );
		self::pages( $reason );
	}

	/**
	 * WP Super Cache also clears a shared directory in its multisite branch.
	 * Leave network and other providers to site-aware host integrations.
	 *
	 * @param string $reason Lifecycle event.
	 */
	private static function pages( string $reason ): void {
		try {
			if ( ! is_multisite() && function_exists( 'wp_cache_clear_cache' ) && function_exists( 'prune_super_cache' ) ) {
				wp_cache_clear_cache();
			}
			/** Let a site-aware host refresh cached HTML after the change. */
			do_action( 'ibverses_refresh_pages', get_current_blog_id(), $reason );
		} catch ( \Throwable $error ) {
			// A provider failure must not turn a committed change into a failed save.
			do_action( 'ibverses_page_refresh_failed', get_current_blog_id(), $reason );
		}
	}
}
