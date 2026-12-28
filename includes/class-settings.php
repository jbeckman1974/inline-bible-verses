<?php
/**
 * Site preferences for the reader and editor.
 *
 * @package InlineBibleVerses
 */

declare(strict_types=1);

namespace InlineBibleVerses;

use InlineBibleVerses\Content\Appearance;
use InlineBibleVerses\Storage\Catalog;
use InlineBibleVerses\Storage\Registry;

/** Only the site settings form can authorize a complete replacement. */
final class Settings {
	public const OPTION    = 'ibverses_settings';
	private const PAGES    = 'ibverses_pages';
	private const DEFAULTS = array(
		'default'    => '',
		'bindings'   => array(),
		'language'   => 'en',
		'label'      => 'original',
		'marked'     => false,
		'length'     => 3,
		'appearance' => array( 'preset' => 'inherit' ),
		'persistent' => false,
	);

	/**
	 * Validated replacement during update_option only.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $pending = null;

	/**
	 * Only validated settings submissions can alter the Page preference.
	 *
	 * @var string|null
	 */
	private static ?string $pending_pages = null;

	/** Register on admin_init. Do not expose a second write path via options.php or REST. */
	public static function register(): void {
		register_setting(
			'ibverses_preferences',
			self::OPTION,
			array(
				'type'              => 'array',
				'show_in_rest'      => false,
				'sanitize_callback' => array( self::class, 'sanitize' ),
			)
		);
		add_filter(
			'sanitize_option_' . self::PAGES,
			static function ( $value ) {
				return null !== self::$pending_pages && self::$pending_pages === $value ? $value : get_option( self::PAGES );
			}
		);
	}

	/** Keep the exact reader option shape for upgrades and rollback. Pages are opt-in. */
	public static function pages_enabled(): bool {
		return '1' === get_option( self::PAGES );
	}

	/**
	 * Use the same content types in the reader and editor.
	 *
	 * @param string $type WordPress post type.
	 */
	public static function supports_type( string $type ): bool {
		return 'post' === $type || ( 'page' === $type && self::pages_enabled() );
	}

	/**
	 * WordPress also sanitizes on the first add. Reject unrelated writes both times.
	 *
	 * @param mixed $value Proposed setting.
	 * @return mixed
	 */
	public static function sanitize( $value ) {
		return null !== self::$pending && $value === self::$pending ? $value : get_option( self::OPTION );
	}

	/**
	 * Validate stored data too. Preserve a missing key so it can be restored explicitly.
	 *
	 * @return array<string,mixed>
	 */
	public static function read(): array {
		$saved = self::legacy();
		return array_replace( $saved, Vocabulary::preferences( $saved['language'] ) );
	}

	/**
	 * Original settings, including the rollback language.
	 *
	 * @return array<string,mixed>
	 */
	private static function legacy(): array {
		$saved = get_option( self::OPTION );
		if ( ! is_array( $saved ) || array_diff_key( self::DEFAULTS, $saved ) || array_diff_key( $saved, self::DEFAULTS )
			|| ! is_array( $saved['bindings'] ) || count( $saved['bindings'] ) > 32
			|| ! is_bool( $saved['marked'] ) || ! is_bool( $saved['persistent'] )
			|| ! in_array( $saved['language'], array( 'en', 'es' ), true )
			|| ! in_array( $saved['label'], array( 'original', 'full', 'abbreviated', 'short' ), true )
			|| ! is_int( $saved['length'] ) || $saved['length'] < 1 || $saved['length'] > 10
			|| ! is_array( $saved['appearance'] ) || ! isset( $saved['appearance']['preset'] )
			|| ( self::DEFAULTS['appearance'] !== $saved['appearance'] && '' === Appearance::css( $saved['appearance'] ) ) ) {
			return self::DEFAULTS;
		}
		$keys = array();
		foreach ( $saved['bindings'] as $code => $key ) {
			if ( ! is_string( $code ) || ! preg_match( '/^[A-Z][A-Z0-9-]{1,15}$/D', $code ) ||
				! self::valid_key( $key ) || isset( $keys[ $key ] ) ) {
				return self::DEFAULTS;
			}
			$keys[ $key ] = true;
		}
		return '' === $saved['default'] || self::valid_key( $saved['default'] ) ? $saved : self::DEFAULTS;
	}

	/**
	 * Match the edition key structure before any field is displayed.
	 *
	 * @param mixed $key Stored identifier.
	 */
	private static function valid_key( $key ): bool {
		return is_string( $key ) && strlen( $key ) <= 80 && 1 === preg_match( '/^[a-z][a-z0-9-]*\.[a-z0-9-]+\.[a-z0-9-]+$/D', $key );
	}

	/**
	 * Preserve site operator overrides.
	 *
	 * @param array<string,mixed> $settings Earlier filters.
	 * @return array<string,mixed>
	 */
	public static function references( array $settings ): array {
		$saved = self::read();
		unset( $saved['persistent'] );
		return $settings + $saved;
	}

	/**
	 * Active exact keys with no file metadata.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function active(): array {
		$active = array();
		$seen   = array();
		$items  = Catalog::entries();
		foreach ( $items as $item ) {
			$key = Catalog::key( $item );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$state        = ( new Registry( $key ) )->read();
			$id           = $state['active']['id'] ?? '';
			if ( Registry::TABLE_MODE === ( $state['active']['mode'] ?? null ) && isset( $items[ $id ], $state['copies'][ $id ] ) && Catalog::key( $items[ $id ] ) === $key ) {
				$active[ $key ] = array(
					'code'       => $items[ $id ]['code'],
					'id'         => $id,
					'generation' => $state['generation'],
				);
			}
		}
		ksort( $active );
		return $active;
	}

	/**
	 * Bind the form to the site, saved preferences and active source generations.
	 *
	 * @param array<string,array<string,mixed>> $active Current sources.
	 */
	public static function action( array $active ): string {
		return 'ibverses_settings_' . hash( 'sha256', (string) wp_json_encode( array( get_current_blog_id(), self::read(), self::pages_enabled(), Vocabulary::edits(), $active ) ) );
	}

	/**
	 * Reject truncated forms, nested input and unsupported options before conversion.
	 *
	 * @param array<string,mixed>               $fields Unslashed form controls.
	 * @param array<string,array<string,mixed>> $active Current sources.
	 * @return array<string,mixed>|string Validated preferences or a fixed error code.
	 */
	private static function parse( array $fields, array $active ) {
		$codes = $fields['codes'] ?? array();
		$extra = $fields['languages'] ?? array();
		unset( $fields['codes'], $fields['languages'] );
		if ( ! is_array( $extra ) || count( $extra ) > 12 || array_values( array_filter( $extra, array( Vocabulary::class, 'tag' ) ) ) !== $extra ) {
			return 'invalid';
		}
		$keys = array( 'default', 'language', 'label', 'length', 'preset', 'text', 'surface', 'accent', 'border', 'width', 'spacing', 'marked', 'persistent', 'comma', 'separator' );
		if ( ! is_array( $codes ) || array_diff_key( $codes, $active ) || array_diff_key( $active, $codes )
			|| array_diff( array_keys( $fields ), $keys ) || array_diff( $keys, array_keys( $fields ) ) ) {
			return 'invalid';
		}
		foreach ( $fields as $value ) {
			if ( ! is_string( $value ) || strlen( $value ) > 80 ) {
				return 'invalid';
			}
		}
		if ( ( '' !== $fields['default'] && ! isset( $active[ $fields['default'] ] ) )
			|| ! Vocabulary::tag( $fields['language'] ) || ! in_array( $fields['separator'], array( ':', ',' ), true )
			|| ! in_array( $fields['comma'], array( '0', '1' ), true )
			|| ! in_array( $fields['label'], array( 'original', 'full', 'abbreviated', 'short' ), true )
			|| ! in_array( $fields['marked'], array( '0', '1' ), true )
			|| ! in_array( $fields['persistent'], array( '0', '1' ), true )
			|| ! preg_match( '/^(?:[1-9]|10)$/D', $fields['length'] ) ) {
			return 'invalid';
		}
		$extra = array_values( array_diff( array_unique( $extra ), array( $fields['language'] ) ) );
		if ( count( $extra ) > 11 ) {
			return 'limit';
		}
		$bindings = array();
		foreach ( $codes as $key => $code ) {
			if ( '' === $code ) {
				continue;
			}
			if ( ! is_string( $code ) || ! preg_match( '/^[A-Za-z][A-Za-z0-9-]{1,15}$/D', $code ) ) {
				return 'codes';
			}
			$code = strtoupper( $code );
			$base = $active[ $key ]['code'];
			if ( isset( $bindings[ $code ] ) || count( $bindings ) >= 32 ||
				! self::matches_base( $code, $base ) ) {
				return 'codes';
			}
			$bindings[ $code ] = $key;
		}
		$style = array( 'preset' => $fields['preset'] );
		foreach ( array( 'text', 'surface', 'accent', 'border', 'width', 'spacing' ) as $field ) {
			$value = $fields[ $field ];
			if ( '' === $value ) {
				continue;
			}
			if ( in_array( $field, array( 'width', 'spacing' ), true ) ) {
				if ( ! preg_match( '/^[1-9][0-9]{0,2}$/D', $value ) ) {
					return 'style';
				}
				$value = (int) $value;
			}
			$style[ $field ] = $value;
		}
		if ( array( 'preset' => 'inherit' ) !== $style && '' === Appearance::css( $style ) ) {
			return 'style';
		}
		return array(
			'default'    => $fields['default'],
			'bindings'   => $bindings,
			'language'   => $fields['language'],
			'label'      => $fields['label'],
			'marked'     => '1' === $fields['marked'],
			'length'     => (int) $fields['length'],
			'appearance' => $style,
			'persistent' => '1' === $fields['persistent'],
			'languages'  => $extra,
			'separator'  => $fields['separator'],
			'comma'      => ',' === $fields['separator'] || '1' === $fields['comma'],
		);
	}

	/**
	 * Process only the current site admin form. Preview and reset never write.
	 *
	 * @param array<string,mixed>|null $post Unslashed request or null for the admin form.
	 * @return array{status:string,options?:array<string,mixed>,reference?:string,pages?:bool}
	 */
	public static function submit( ?array $post = null ): array {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$post   = $post ?? wp_unslash( $_POST );
		// The inspection form shares this screen but has its own action and nonce.
		if ( isset( $post['ibverses_inspect'] ) || isset( $post['ibverses_names'] ) ) {
			return array( 'status' => '' );
		}
		if ( ! current_user_can( 'manage_options' ) || 'POST' !== $method
			|| ! is_string( $post['_ibverses_token'] ?? null ) || ! is_array( $post['ibverses'] ?? null )
			|| ! in_array( $post['ibverses_action'] ?? null, array( 'preview', 'reset', 'save' ), true ) ) {
			return array( 'status' => 'denied' );
		}
		$active = self::active();
		$action = self::action( $active );
		if ( ! wp_verify_nonce( $post['_ibverses_token'], $action ) ) {
			return array( 'status' => 'denied' );
		}
		if ( 'save' !== $post['ibverses_action'] ) {
			return self::process( $post, $active );
		}
		// A binding must not appear between deletion preflight and retirement.
		try {
			return ( new Registry( '@upload' ) )->exclusive(
				static function () use ( $post, $action ) {
					$current = self::active();
					if ( self::action( $current ) !== $action ) {
						return array( 'status' => 'denied' );
					}
					return self::process( $post, $current );
				}
			);
		} catch ( \Throwable $failure ) {
			return array( 'status' => 'failed' );
		}
	}

	/**
	 * Save validated reader preferences while holding the site operation lock.
	 *
	 * @param array<string,mixed> $options Validated reader settings.
	 */
	private static function store( array $options ): bool {
		if ( get_option( self::OPTION ) === $options ) {
			return true;
		}
		self::$pending = $options;
		try {
			return update_option( self::OPTION, $options, false );
		} finally {
			self::$pending = null;
		}
	}

	/**
	 * Check the current selections while holding the site lock for a save.
	 *
	 * @param array<string,mixed>               $post   Unslashed settings form.
	 * @param array<string,array<string,mixed>> $active Current sources.
	 * @return array{status:string,options?:array<string,mixed>,reference?:string,pages?:bool}
	 */
	private static function process( array $post, array $active ): array {
		$mode    = $post['ibverses_action'];
		$fields  = $post['ibverses'];
		$current = self::read();
		$missing = array_diff( array_merge( array( $current['default'] ), array_values( $current['bindings'] ) ), array( '' ), array_keys( $active ) );
		if ( $missing && 'save' === $mode && '1' !== ( $post['ibverses_clear_missing'] ?? '' ) ) {
			return array( 'status' => 'missing' );
		}
		if ( 'reset' === $mode ) {
			$fields['preset'] = 'inherit';
			foreach ( array( 'text', 'surface', 'accent', 'border', 'width', 'spacing' ) as $key ) {
				$fields[ $key ] = '';
			}
		}
		if ( ! in_array( $fields['pages'] ?? null, array( '0', '1' ), true ) ) {
			return array( 'status' => 'invalid' );
		}
		$pages = $fields['pages'];
		unset( $fields['pages'] );
		$options = self::parse( $fields, $active );
		if ( is_string( $options ) ) {
			return array( 'status' => $options );
		}
		if ( 'save' === $mode ) {
			$before  = self::legacy();
			$reader  = array_intersect_key( $options, self::DEFAULTS );
			$profile = array_intersect_key( $options, Vocabulary::preferences( $before['language'] ) );
			if ( ! in_array( $options['language'], array( 'en', 'es' ), true ) ) {
				$reader['language'] = $before['language'];
			}
			if ( ! self::store( $reader ) ) {
				return array( 'status' => 'failed' );
			}
			$previous = self::pages_enabled();
			if ( ! self::save_pages( $pages ) ) {
				self::store( $before );
				return array( 'status' => 'failed' );
			}
			if ( get_option( Vocabulary::OPTION ) !== $profile && ! update_option( Vocabulary::OPTION, $profile, false ) ) {
				self::save_pages( $previous ? '1' : '0' );
				self::store( $before );
				return array( 'status' => 'failed' );
			}
			Vocabulary::preview( null );
			if ( self::pages_enabled() !== $previous || array_intersect_key( $current, $profile ) !== $profile ) {
				CachePolicy::settings();
			}
		}
		$example = $post['ibverses_example'] ?? '';
		return array(
			'status'    => $mode,
			'options'   => $options,
			'pages'     => '1' === $pages,
			'reference' => is_string( $example ) && strlen( $example ) <= 512 ? sanitize_text_field( $example ) : '',
		);
	}

	/**
	 * Keep Pages opt-in and roll back if another setting cannot be saved.
	 *
	 * @param string $value Validated checkbox.
	 */
	private static function save_pages( string $value ): bool {
		if ( ( '1' === $value ) === self::pages_enabled() ) {
			return true;
		}
		self::$pending_pages = $value;
		try {
			return update_option( self::PAGES, $value, false );
		} finally {
			self::$pending_pages = null;
		}
	}

	/**
	 * A site suffix must still identify the base code on the target revision.
	 *
	 * @param string $code Assigned citation.
	 * @param string $base Edition code.
	 */
	private static function matches_base( string $code, string $base ): bool {
		return $code === $base || 1 === preg_match( '/^' . preg_quote( $base, '/' ) . '-[A-Z0-9]+(?:-[A-Z0-9]+)*$/D', $code );
	}

	/**
	 * Check before activation and rollback so an existing citation never silently stops working.
	 *
	 * @param array<string,mixed> $saved Current settings.
	 * @param array<string,mixed> $entry Verified catalog record.
	 */
	public static function code_conflict( array $saved, array $entry ): bool {
		$existing = array_search( Catalog::key( $entry ), $saved['bindings'], true );
		return is_string( $existing ) && ! self::matches_base( $existing, $entry['code'] );
	}

	/**
	 * Keep custom assignments. Never replace an existing citation code.
	 *
	 * @param array<string,mixed> $saved Current settings.
	 * @param array<string,mixed> $entry Verified catalog record.
	 */
	public static function suggest_code( array $saved, array $entry ): string {
		$bindings = $saved['bindings'];
		$existing = array_search( Catalog::key( $entry ), $bindings, true );
		if ( is_string( $existing ) ) {
			return self::matches_base( $existing, $entry['code'] ) ? $existing : '';
		}
		if ( count( $bindings ) < 32 ) {
			$base = $entry['code'];
			foreach ( array( $base, $base . '-' . strtoupper( $entry['language'] ) ) as $code ) {
				if ( ! isset( $bindings[ $code ] ) && preg_match( '/^[A-Z][A-Z0-9-]{1,15}$/D', $code ) ) {
					return $code;
				}
			}
		}
		return '';
	}

	/**
	 * Detach only the selected editions after ownership checks, under the site lock.
	 *
	 * @param array<int,string> $keys Edition keys resolved from the signed inventory.
	 * @param callable|null     $commit Optional reversible selection change.
	 * @throws \Throwable If the selection change fails after detaching.
	 */
	public static function detach_editions( array $keys, ?callable $commit = null ): bool {
		$saved  = self::legacy();
		$stored = get_option( self::OPTION );
		if ( ! current_user_can( 'manage_options' ) || ( false !== $stored && $stored !== $saved ) ) {
			return false;
		}
		$options             = $saved;
		$options['bindings'] = array_diff( $saved['bindings'], $keys );
		if ( in_array( $saved['default'], $keys, true ) ) {
			$options['default'] = '';
		}
		if ( $options !== $saved && ( ! self::store( $options ) || get_option( self::OPTION ) !== $options ) ) {
			return false;
		}
		if ( $commit ) {
			try {
				$commit();
			} catch ( \Throwable $failure ) {
				// A rejected registry write leaves the original edition active.
				if ( $options !== $saved && ! self::store( $saved ) ) {
					return false;
				}
				throw $failure;
			}
		}
		return true;
	}

	/**
	 * Apply just the reviewed reader choices after verification under the site lock.
	 *
	 * @param array<string,mixed> $entry Verified catalog record.
	 * @param bool                $assign Assign the suggested code on activation.
	 * @param bool                $make_default Use for untagged references.
	 */
	public static function library_choices( array $entry, bool $assign, bool $make_default ): bool {
		$saved  = self::legacy();
		$stored = get_option( self::OPTION );
		$key    = Catalog::key( $entry );
		if ( ! current_user_can( 'manage_options' ) || ! self::valid_key( $key ) || self::code_conflict( $saved, $entry ) || ( false !== $stored && $stored !== $saved ) ) {
			return false;
		}
		$options = $saved;
		if ( $assign ) {
			$code = self::suggest_code( $saved, $entry );
			if ( '' !== $code ) {
				$options['bindings'][ $code ] = $key;
			}
		}
		if ( $make_default ) {
			$options['default'] = $key;
		}
		return $options === $saved || self::store( $options );
	}
}
