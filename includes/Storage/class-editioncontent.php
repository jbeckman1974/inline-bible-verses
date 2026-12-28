<?php
/**
 * Validation of site-local edition records.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Storage;

/** Validate public labels and the optional marked reading. */
final class EditionContent {
	/**
	 * Keep stored JSON byte-compatible and never convert an encoding failure to an empty string.
	 *
	 * @param mixed $value   Validated data.
	 * @param bool  $unicode Preserve Unicode characters in reading and cache records.
	 * @throws PreflightFailure When encoding fails without raising a JSON exception.
	 */
	public static function encode( mixed $value, bool $unicode = false ): string {
		$encoded = wp_json_encode( $value, JSON_THROW_ON_ERROR | ( $unicode ? JSON_UNESCAPED_UNICODE : 0 ) );
		if ( false === $encoded ) {
			throw new PreflightFailure( 'invalid_text' );
		}
		return $encoded;
	}

	/**
	 * Check the original label checksum and any additional source markers separately.
	 *
	 * @param array<string,mixed> $copy Registered import.
	 */
	public static function verified_labels( array $copy ): bool {
		return is_array( $copy['labels'] ?? null ) && is_string( $copy['labels_sha256'] ?? null ) &&
			hash_equals( $copy['labels_sha256'], hash( 'sha256', self::encode( $copy['labels'] ) ) ) &&
			( ! array_key_exists( 'source_names', $copy ) || self::source_names( $copy ) );
	}

	/**
	 * Bind source fields to this copy, independently of its edition and resume identities.
	 *
	 * @param array<string,mixed>                $copy Verified reading.
	 * @param array<string,array<string,string>> $names Checked identification markers in book order.
	 * @return array<string,mixed>
	 */
	public static function with_names( array $copy, array $names ): array {
		$copy['source_names'] = array(
			'version' => 1,
			'names'   => $names,
			'check'   => self::names_check( $copy, $names ),
		);
		return $copy;
	}

	/**
	 * Reject detached or altered payloads before exposing any source markers.
	 *
	 * @param array<string,mixed> $copy Stored import.
	 * @return array<string,array<string,string>> Original markers, or none for a legacy copy.
	 */
	public static function source_names( array $copy ): array {
		$data = $copy['source_names'] ?? null;
		if ( 1 !== ( $data['version'] ?? null ) || ! is_string( $data['check'] ?? null ) ||
			! is_array( $data['names'] ?? null ) || ! is_array( $copy['labels']['names'] ?? null ) ||
			array_keys( $copy['labels']['names'] ) !== array_keys( $data['names'] ) ||
			! isset( $copy['owner'], $copy['digest'], $copy['labels_sha256'] ) ||
			! hash_equals( $data['check'], self::names_check( $copy, $data['names'] ) ) ) {
			return array();
		}
		return $data['names'];
	}

	/**
	 * Include the owner so that two copies with identical verse text remain separate.
	 *
	 * @param array<string,mixed>                $copy Stored reading.
	 * @param array<string,array<string,string>> $names Checked identification markers.
	 */
	private static function names_check( array $copy, array $names ): string {
		return hash( 'sha256', self::encode( array( 1, $copy['owner'], $copy['digest'], $copy['labels_sha256'], $names ) ) );
	}

	/**
	 * Check Unicode and reject unsupported text without rewriting Scripture.
	 *
	 * @param array<string, mixed> $row Edition row.
	 * @throws PreflightFailure When a field exceeds limits or contains invalid text.
	 */
	public static function check_fields( array $row ): void {
		$limits = array(
			'title'         => 256,
			'source'        => 1024,
			'source_sha256' => 64,
			'rights'        => 2048,
			'distribution'  => 64,
			'full_name'     => 128,
			'short_name'    => 32,
			'plain_text'    => isset( $row['status'] ) ? 16384 : 4096,
			'marked_text'   => 32768,
		);
		foreach ( $row as $name => $value ) {
			if ( null === $value && isset( $row['status'] ) && ( 'plain_text' === $name || 'marked_text' === $name ) ) {
				continue;
			}
			if ( isset( $limits[ $name ] ) && ( ! is_string( $value ) || strlen( $value ) > 4 * $limits[ $name ] ||
				preg_match_all( '/./us', $value ) > $limits[ $name ] ) ) {
				throw new PreflightFailure( 'invalid_text' );
			}
			if ( is_string( $value ) && ( str_contains( $value, '\\' ) || str_contains( $value, '|' ) || str_contains( $value, '�' ) || trim( $value ) !== $value || 0 !== preg_match( '/\p{Cc}/u', $value ) || 1 !== preg_match( '/\S/u', $value ) ) ) {
				throw new PreflightFailure( 'invalid_text' );
			}
		}
	}

	/**
	 * Validate one verse before checking its position in a batch.
	 *
	 * @param array<string,mixed> $row Verse data.
	 * @throws PreflightFailure For an inconsistent split, omission or marked reading.
	 */
	public static function check_verse( array $row ): void {
		$part   = $row['part'];
		$plain  = $row['plain_text'];
		$marked = $row['marked_text'];
		if ( ! is_int( $part ) || $part < 0 || $part > 99 || ! is_int( $row['last_verse'] ) ||
			$row['last_verse'] < $row['first_verse'] || ( $part && $row['last_verse'] !== $row['first_verse'] ) ) {
			throw new PreflightFailure( 'invalid_coverage' );
		}
		if ( 'omitted' === $row['status'] ) {
			if ( $part || null !== $plain || null !== $marked ) {
				throw new PreflightFailure( 'integrity_failed' );
			}
			return;
		}
		if ( 'text' !== $row['status'] || null === $plain || ( null !== $marked &&
			( $marked === $plain || str_replace( array( '·', 'ʹ' ), '', $marked ) !== $plain ) ) ) {
			throw new PreflightFailure( 'integrity_failed' );
		}
	}
}
