<?php
/**
 * Internal plain-text citation service for trusted PHP consumers.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\References\Labels;
use InlineBibleVerses\References\Parser;
use InlineBibleVerses\References\Resolver;

/** No public endpoint. Callers must check visibility first and escape output. */
final class References {
	/**
	 * Scan an eligible text node, never HTML. Offsets and lengths count UTF-8 bytes.
	 *
	 * @param string $text Eligible plain text, already separated from markup.
	 * @param string $language Source vocabulary, independent of the target edition.
	 * @return list<array<string,mixed>>
	 */
	public static function scan_v1( string $text, string $language = 'en' ): array {
		global $wpdb;
		$candidates = Parser::scan( $text, $language );
		if ( ! $candidates ) {
			return array();
		}
		$previous = $wpdb->suppress_errors();
		try {
			/**
			 * Configure the default edition, code bindings and label style.
			 *
			 * @param array $settings Site-specific settings supplied by the operator.
			 */
			$options  = apply_filters( 'ibverses_reference_settings', array() );
			$resolver = new Resolver( $options );
			$results  = array();
			foreach ( $candidates as $candidate ) {
				$result          = $candidate + $resolver->resolve( $candidate );
				$result['label'] = Labels::format( $result, $language, $options['label'] ?? 'original' );
				$results[]       = $result;
			}
			return $results;
		} catch ( \Throwable $failure ) {
			return array();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}
}
