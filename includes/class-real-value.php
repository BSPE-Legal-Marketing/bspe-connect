<?php
/**
 * "Real value" rules shared by every form the plugin guards.
 *
 * @package BSPE\Connect
 */

namespace BSPE\Connect;

defined( 'ABSPATH' ) || exit;

/**
 * A required field that holds "." or "-" or "0" is not answered: the lead
 * reaches the CRM with nothing the firm can use, and nobody notices until a
 * case manager opens it. These checks run on the server for the BSPE Connect
 * form (standard and custom) and for Elementor Pro forms (Elementor_Validation),
 * and the bar's JavaScript mirrors them so the visitor sees the message on the
 * step instead of after Submit.
 *
 * Every check answers '' (fine) or a visitor-facing message. An EMPTY value is
 * always fine here — whether a field may be empty is the "required" check's
 * job, so an optional field can still be skipped.
 *
 * What counts as junk:
 *   - no letter and no digit at all ("." "-" "..." "?!" "___")
 *   - only zeros ("0", "000")
 *   - one character repeated, 3 times or more ("xxx", "aaaa", "1111")
 *   - names and long text (messages, "describe your situation"): no letter
 *   - numbers: 0 or less, unless the field's own minimum allows it
 *   - phones: too few / too many digits, one digit repeated ("0000000000"),
 *     a counting run ("1234567890"), and for US numbers an area code or
 *     exchange starting with 0 or 1 (impossible in the North American plan)
 */
final class Real_Value {

	/** Text kinds: plain text, a person's name, free-form words (textarea). */
	public const TEXT  = 'text';
	public const NAME  = 'name';
	public const WORDS = 'words';

	/** Canonical lowercase placeholders, also sent to the browser. */
	public const PLACEHOLDERS = [ 'x', 'n/a', 'na', '-', '.', 'none', '?' ];

	/**
	 * @param string $kind self::TEXT | self::NAME | self::WORDS
	 */
	public static function text_problem( string $value, string $kind = self::TEXT ): string {
		$v = trim( $value );
		if ( '' === $v ) {
			return '';
		}
		$placeholder = in_array( strtolower( $v ), self::PLACEHOLDERS, true ) && ! ( self::NAME === $kind && 'x' === strtolower( $v ) );
		if ( $placeholder || ! preg_match( '/[\p{L}\p{N}]/u', $v ) || preg_match( '/^0+$/', $v ) || self::is_one_char_repeated( $v ) ) {
			return self::NAME === $kind
				? __( 'Please enter your real name.', 'bspe-connect' )
				: __( 'Please enter a real answer, not a placeholder.', 'bspe-connect' );
		}
		if ( self::NAME === $kind && ! preg_match( '/\p{L}/u', $v ) ) {
			return __( 'Please enter your real name.', 'bspe-connect' );
		}
		if ( self::WORDS === $kind && ! preg_match( '/\p{L}/u', $v ) ) {
			return __( 'Please describe it in a few words.', 'bspe-connect' );
		}
		return '';
	}

	/**
	 * @param float|null $min The field's own minimum; null = must be above 0.
	 * @param float|null $max The field's own maximum.
	 */
	public static function number_problem( string $clean, $min = null, $max = null, bool $positive_by_default = true ): string {
		if ( '' === $clean ) {
			return '';
		}
		if ( ! is_numeric( $clean ) ) {
			return __( 'Please enter a number.', 'bspe-connect' );
		}
		$num = (float) $clean;
		if ( $positive_by_default && null === $min && $num <= 0 ) {
			return __( 'Please enter an amount above 0.', 'bspe-connect' );
		}
		if ( ( null !== $min && $num < $min ) || ( null !== $max && $num > $max ) ) {
			return self::range_message( $min, $max );
		}
		return '';
	}

	/**
	 * @param string $digits Digits only.
	 * @param string $format 'us' = 10 digits (a leading country code 1 is
	 *                       dropped first), 'intl' = 7-15 digits.
	 */
	public static function phone_problem( string $digits, string $format = 'us' ): string {
		if ( '' === $digits ) {
			return '';
		}
		if ( 'intl' === $format ) {
			if ( strlen( $digits ) < 7 || strlen( $digits ) > 15 ) {
				return __( 'Please enter a valid phone number.', 'bspe-connect' );
			}
		} else {
			$digits = self::us_digits( $digits );
			if ( 10 !== strlen( $digits ) ) {
				return __( 'Please enter a 10-digit US phone number.', 'bspe-connect' );
			}
			// North American numbering: area code and exchange start with 2-9.
			if ( $digits[0] < '2' || $digits[3] < '2' ) {
				return __( 'Please enter a real phone number.', 'bspe-connect' );
			}
		}
		if ( 1 === count( array_unique( str_split( $digits ) ) ) || self::is_counting_run( $digits ) ) {
			return __( 'Please enter a real phone number.', 'bspe-connect' );
		}
		return '';
	}

	/** Drop a leading US country code 1 from an 11-digit number. */
	public static function us_digits( string $digits ): string {
		return ( 11 === strlen( $digits ) && '1' === $digits[0] ) ? substr( $digits, 1 ) : $digits;
	}

	/**
	 * Does a field key / label read like a person's name field?
	 * Used where no explicit role exists (Elementor forms).
	 */
	public static function looks_like_initial( string $key, string $label = '' ): bool {
		return (bool) preg_match( '/(^|[_\s-])(middle[_\s-]*)?initial$/i', $key ) || (bool) preg_match( '/^(middle\s+)?initial$/i', trim( $label ) );
	}

	public static function looks_like_name( string $key, string $label = '' ): bool {
		if ( self::looks_like_initial( $key, $label ) ) {
			return true;
		}
		$key = strtolower( $key );
		if ( in_array( $key, [ 'name', 'fname', 'lname', 'first_name', 'last_name', 'firstname', 'lastname', 'full_name', 'fullname', 'your_name', 'first', 'last', 'surname' ], true ) ) {
			return true;
		}
		$label = strtolower( trim( $label ) );
		return (bool) preg_match( '/^(your\s+)?(first|last|full|middle)?\s*name$|^(nombre|apellido|nombre completo)s?$/u', $label );
	}

	private static function is_one_char_repeated( string $v ): bool {
		$compact = preg_replace( '/\s+/u', '', $v ) ?? '';
		$compact = function_exists( 'mb_strtolower' ) ? mb_strtolower( $compact ) : strtolower( $compact );
		$chars   = preg_split( '//u', $compact, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
		return count( $chars ) >= 3 && 1 === count( array_unique( $chars ) );
	}

	private static function is_counting_run( string $digits ): bool {
		return false !== strpos( '01234567890123456789', $digits ) || false !== strpos( '98765432109876543210', $digits );
	}

	/**
	 * @param float|null $min
	 * @param float|null $max
	 */
	public static function range_message( $min, $max ): string {
		if ( null !== $min && null !== $max ) {
			/* translators: 1: minimum, 2: maximum */
			return sprintf( __( 'Please enter a number between %1$s and %2$s.', 'bspe-connect' ), self::num( (float) $min ), self::num( (float) $max ) );
		}
		if ( null !== $min ) {
			/* translators: %s: minimum */
			return sprintf( __( 'Please enter a number of at least %s.', 'bspe-connect' ), self::num( (float) $min ) );
		}
		/* translators: %s: maximum */
		return sprintf( __( 'Please enter a number no greater than %s.', 'bspe-connect' ), self::num( (float) $max ) );
	}

	private static function num( float $n ): string {
		return ( floor( $n ) === $n ) ? number_format( $n, 0, '.', ',' ) : (string) $n;
	}
}
