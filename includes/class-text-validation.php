<?php
/** Shared browser/server rules for custom-form text and textarea answers. */

namespace BSPE\Connect;

defined( 'ABSPATH' ) || exit;

final class Text_Validation {

	/** The same policy is passed to the browser by Frontend. */
	public static function rules(): array {
		static $rules;
		if ( null === $rules ) {
			$rules = json_decode( file_get_contents( __DIR__ . '/validation-rules.json' ), true, 512, JSON_THROW_ON_ERROR );
		}
		return $rules;
	}

	/** Prepare the stored answer. Preserve its case, punctuation and textarea line breaks. */
	public static function clean( string $value, bool $multiline, int $max ): string {
		$rules = self::rules();
		$value = wp_check_invalid_utf8( $value );
		// Apply the same markup rules as the browser, not PHP-specific strip_tags().
		foreach ( $rules['stripMarkup'] as $pattern ) {
			$value = preg_replace( '~' . $pattern . '~iu', '', $value ) ?? '';
		}
		$value = self::replace( 'stripControls', '', $value );
		if ( $multiline ) {
			$value = str_replace( [ "\r\n", "\r" ], "\n", $value );
			$value = self::replace( 'inlineWhitespace', ' ', $value );
			$value = preg_replace( '/\n{3,}/', "\n\n", $value ) ?? '';
		} else {
			$value = self::replace( 'whitespace', ' ', $value );
		}
		return self::trim( mb_substr( self::trim( $value ), 0, $max, 'UTF-8' ) );
	}

	/** Compare the final stored value against the shared list, without rewriting it. */
	public static function is_placeholder( string $value ): bool {
		$key = trim( self::replace( 'whitespace', ' ', $value ), ' ' );
		if ( '' === $key ) {
			return false; // Requiredness is checked separately.
		}
		$key = mb_strtolower( self::normalize( $key ), 'UTF-8' );
		$key = self::replace( 'trailingPunctuation', '', $key );
		if ( '' === $key ) {
			return true; // The original answer contained only punctuation and spaces.
		}

		// A run of placeholder tokens is still a placeholder, but one such token
		// inside a real answer does not make the whole answer invalid.
		$words = self::rules()['placeholderWords'];
		foreach ( explode( ' ', $key ) as $token ) {
			$token = self::replace( 'trailingPunctuation', '', $token );
			if ( ! in_array( $token, $words, true ) && ! in_array( self::replace( 'repeatedCharacter', '$1', $token ), $words, true ) ) {
				return false;
			}
		}
		return true;
	}

	private static function replace( string $rule, string $replacement, string $value ): string {
		return preg_replace( '~' . self::rules()[ $rule ] . '~u', $replacement, $value ) ?? '';
	}

	private static function trim( string $value ): string {
		$whitespace = self::rules()['whitespace'];
		return preg_replace( '~^' . $whitespace . '|' . $whitespace . '$~u', '', $value ) ?? '';
	}

	private static function normalize( string $value ): string {
		if ( ! class_exists( '\Normalizer' ) ) {
			// ext-intl is not required by WordPress. Use the bundled Symfony
			// polyfill (v1.37.0, MIT) if the host has no Normalizer available.
			$polyfill = dirname( __DIR__ ) . '/vendor/symfony/polyfill-intl-normalizer/';
			if ( ! class_exists( '\Symfony\Polyfill\Intl\Normalizer\Normalizer' ) ) {
				require_once $polyfill . 'Normalizer.php';
			}
			require_once $polyfill . 'Resources/stubs/Normalizer.php';
		}
		$form       = constant( 'Normalizer::' . self::rules()['normalization'] );
		$normalized = \Normalizer::normalize( $value, $form );
		return false === $normalized ? $value : $normalized;
	}
}
