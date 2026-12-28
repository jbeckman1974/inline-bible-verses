<?php
/**
 * Bounded reader presentation options.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses\Content;

/** Emit only known custom properties and literal, validated values. */
final class Appearance {
	private const LIGHT = array(
		'text'    => '#222923',
		'surface' => '#fffefa',
		'accent'  => '#236246',
		'border'  => '#79877e',
	);
	private const DARK  = array(
		'text'    => '#f5f2e9',
		'surface' => '#18221f',
		'accent'  => '#9fe4c2',
		'border'  => '#82988e',
	);
	private const SIZES = array(
		'width'   => array( 280, 720 ),
		'spacing' => array( 8, 32 ),
	);

	/**
	 * Load first-party assets only for a changed article.
	 *
	 * @param mixed $options Optional presentation settings.
	 */
	public static function enqueue( $options ): void {
		$base = plugins_url( 'assets/', dirname( __DIR__, 2 ) . '/inline-bible-verses.php' );
		wp_enqueue_style( 'ibverses-reader', $base . 'reader.css', array(), \InlineBibleVerses\VERSION );
		$css = self::css( $options );
		if ( '' !== $css ) {
			wp_add_inline_style( 'ibverses-reader', $css );
		}
		wp_enqueue_script( 'ibverses-reader', $base . 'reader.js', array(), \InlineBibleVerses\VERSION, true );
	}

	/**
	 * Reject the entire override on an invalid key, type, size or contrast.
	 * Unspecified custom colors use the selected palette as a complete set.
	 *
	 * @param mixed $options Untrusted candidate.
	 */
	public static function css( $options ): string {
		if ( ! is_array( $options ) || array_diff_key( $options, self::LIGHT, self::SIZES, array( 'preset' => true ) ) ) {
			return '';
		}
		$preset = array_key_exists( 'preset', $options ) ? $options['preset'] : 'inherit';
		if ( ! in_array( $preset, array( 'inherit', 'light', 'dark' ), true ) ) {
			return '';
		}
		$css = '';
		foreach ( self::SIZES as $key => $bounds ) {
			if ( array_key_exists( $key, $options ) ) {
				$value = $options[ $key ];
				if ( ! is_int( $value ) || $value < $bounds[0] || $value > $bounds[1] ) {
					return '';
				}
				$css .= '--ibverses-' . $key . ':' . $value . 'px;';
			}
		}
		$colors = array_intersect_key( $options, self::LIGHT );
		if ( $colors || 'inherit' !== $preset ) {
			$colors += 'dark' === $preset ? self::DARK : self::LIGHT;
			foreach ( $colors as $key => $color ) {
				if ( ! is_string( $color ) || ! preg_match( '/^#[0-9a-fA-F]{6}$/D', $color ) ) {
					return '';
				}
				$css .= '--ibverses-' . $key . ':' . $color . ';';
			}
			$base = self::luminance( $colors['surface'] );
			foreach ( array( 'text', 'accent', 'border' ) as $key ) {
				$level = self::luminance( $colors[ $key ] );
				$ratio = ( max( $level, $base ) + 0.05 ) / ( min( $level, $base ) + 0.05 );
				if ( $ratio < ( 'border' === $key ? 3.0 : 4.5 ) ) {
					return '';
				}
			}
		}
		return '' === $css ? '' : '.ibverses-ref .ibverses-passage{' . $css . '}';
	}

	/**
	 * Relative luminance for an opaque sRGB color.
	 *
	 * @param string $hex Validated six-digit hex color with leading hash.
	 */
	private static function luminance( string $hex ): float {
		$total   = 0.0;
		$weights = array(
			1 => 0.2126,
			3 => 0.7152,
			5 => 0.0722,
		);
		foreach ( $weights as $index => $weight ) {
			$value  = hexdec( substr( $hex, $index, 2 ) ) / 255;
			$total += $weight * ( $value <= 0.04045 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4 );
		}
		return $total;
	}
}
