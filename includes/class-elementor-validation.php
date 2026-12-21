<?php
/**
 * Real-value validation for Elementor Pro forms.
 *
 * @package BSPE\Connect
 */

namespace BSPE\Connect;

defined( 'ABSPATH' ) || exit;

/**
 * Elementor's own "required" only checks that a field is not empty, so "."
 * in Employer Name or 0 in Annual Salary passes and goes on to the email,
 * the webhook and the CRM. This hooks Elementor Pro's validation step —
 * which runs BEFORE any form action (email, webhook, Zapier, save) — and
 * applies the same Real_Value rules as the BSPE Connect form. A failed check
 * becomes an error under that field and no action runs.
 *
 * Checked (only when the visitor typed something; emptiness stays
 * Elementor's "required" decision):
 *   text      real text; a name field (key/label "First Name", fname…) needs a letter
 *   textarea  needs a letter
 *   tel       7-15 digits, not one repeated digit, not a counting run
 *   number    above 0, unless the field's own Min allows less
 *
 * Site utility, on by default: Settings → General → Site utilities.
 */
final class Elementor_Validation {

	public static function init(): void {
		add_action( 'elementor_pro/forms/validation', [ self::class, 'validate' ], 20, 2 );
		add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue_bt_salary' ] );
	}

	public static function enabled(): bool {
		return (bool) Settings::get( 'utilities.real_value_forms', true );
	}

	public static function enqueue_bt_salary(): void {
		if ( self::is_bt_site() ) {
			wp_enqueue_script( 'bspe-bt-elementor-salary', BSPE_CONNECT_URL . 'public/assets/bt-elementor-salary.js', [], BSPE_CONNECT_VERSION, true );
		}
	}

	private static function is_bt_site(): bool {
		return in_array( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), [ 'btattorneys.com', 'www.btattorneys.com' ], true );
	}

	/**
	 * @param object $record       \ElementorPro\Modules\Forms\Classes\Form_Record
	 * @param object $ajax_handler \ElementorPro\Modules\Forms\Classes\Ajax_Handler
	 */
	public static function validate( $record, $ajax_handler ): void {
		if ( ! is_object( $record ) || ! is_object( $ajax_handler ) || ! method_exists( $record, 'get' ) || ! method_exists( $ajax_handler, 'add_error' ) ) {
			return;
		}

		$fields = $record->get( 'fields' );
		if ( ! is_array( $fields ) ) {
			return;
		}

		$form_settings = $record->get( 'form_settings' );
		$form_name = is_array( $form_settings ) ? (string) ( $form_settings['form_name'] ?? '' ) : '';
		$errors = self::problems( $fields, self::field_settings( $record ), $form_name, self::enabled() );
		foreach ( $errors as $id => $message ) {
			$ajax_handler->add_error( $id, $message );
		}

		// Elementor's intval() turns "1,000" into 1 and a blank into 0; give the actions the accepted answer.
		// An accepted amount is never 0, but intval() gives 0 past 308 digits: use its usual cap.
		foreach ( $fields as $id => $field ) {
			if ( ! is_array( $field ) || isset( $errors['salary'] ) || ! self::is_bt_salary( (string) ( $field['id'] ?? $id ), (string) ( $field['type'] ?? '' ), $form_name ) || ! method_exists( $record, 'update_field' ) ) {
				continue;
			}
			$text = self::salary_text( $field );
			$record->update_field( $id, 'value', '' === $text ? '' : ( intval( str_replace( [ '$', ',' ], '', (string) $text ) ) ?: PHP_INT_MAX ) );
		}

		if ( ! empty( $errors ) ) {
			Logger::log( 'warn', 'Elementor form submission refused — placeholder values', [
				'form'   => (string) ( $record->get( 'form_settings' )['form_name'] ?? '' ),
				'fields' => array_keys( $errors ),
			] );
		}
	}

	/**
	 * Pure check, separated for tests.
	 *
	 * @param array<string,array<string,mixed>> $fields   Elementor record fields, keyed by field id.
	 * @param array<string,array<string,mixed>> $settings The form's field settings, keyed by custom_id.
	 * @return array<string,string> field id => message
	 */
	public static function problems( array $fields, array $settings, string $form_name = '', bool $general_enabled = true ): array {
		$errors = [];
		foreach ( $fields as $id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$id    = (string) ( $field['id'] ?? $id );
			$type  = (string) ( $field['type'] ?? 'text' );
			if ( self::is_bt_salary( $id, $type, $form_name ) ) {
				$problem = self::salary_problem( $field, $settings[ $id ] ?? [], $form_name, $general_enabled );
				if ( '' !== $problem ) {
					$errors[ $id ] = $problem;
				}
				continue;
			}
			$value = is_scalar( $field['value'] ?? null ) ? trim( (string) $field['value'] ) : '';
			if ( '' === $value || ! $general_enabled ) {
				continue;
			}

			switch ( $type ) {
				case 'text':
					$kind    = Real_Value::looks_like_name( $id, (string) ( $field['title'] ?? '' ) ) ? Real_Value::NAME : Real_Value::TEXT;
					$problem = Real_Value::text_problem( $value, $kind );
					break;
				case 'textarea':
					$problem = Real_Value::text_problem( $value, Real_Value::WORDS );
					break;
				case 'tel':
					$problem = Real_Value::phone_problem( preg_replace( '/\D/', '', $value ) ?? '', 'intl' );
					break;
				case 'number':
					$min     = self::number_setting( $settings[ $id ]['field_min'] ?? null );
					$max     = self::number_setting( $settings[ $id ]['field_max'] ?? null );
					$problem = Real_Value::number_problem( preg_replace( '/[^0-9.\-]/', '', $value ) ?? '', $min, $max );
					break;
				default:
					$problem = '';
			}

			if ( '' !== $problem ) {
				$errors[ $id ] = $problem;
			}
		}
		return $errors;
	}

	private static function is_bt_salary( string $id, string $type, string $form_name ): bool {
		return 'salary' === $id && 'number' === $type && in_array( $form_name, [ 'Connect with team form', 'Formulario de conexión con el equipo' ], true ) && self::is_bt_site();
	}

	/**
	 * The salary as typed, without whitespace. Elementor's "value" is already
	 * an intval() (999.99999999999999 → 1000), so read "raw_value" when it is there.
	 *
	 * @param array<string,mixed> $field
	 * @return string|null null = not text (an array, or broken UTF-8)
	 */
	private static function salary_text( array $field ): ?string {
		$raw = $field['raw_value'] ?? $field['value'] ?? '';
		return is_scalar( $raw ) ? preg_replace( '/[\s\x{FEFF}]/u', '', (string) $raw ) : null;
	}

	/**
	 * BT Law's yearly salary: at least 1000, and a required one may not be blank
	 * (Elementor's own required check sees the 0 that intval() makes of a blank).
	 *
	 * @param array<string,mixed> $field
	 * @param array<string,mixed> $settings
	 */
	private static function salary_problem( array $field, array $settings, string $form_name, bool $general_enabled ): string {
		$message = 'Formulario de conexión con el equipo' === $form_name
			? __( 'Por favor, indique su salario anual antes de impuestos (por ejemplo, 45,000).', 'bspe-connect' )
			: __( 'Please enter your yearly salary before taxes (for example 45,000).', 'bspe-connect' );
		$text = self::salary_text( $field );
		if ( '' === $text ) {
			return empty( $field['required'] ) ? '' : $message;
		}
		$clean = str_replace( [ '$', ',' ], '', (string) $text );
		if ( ! preg_match( '/^-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/D', $clean ) ) {
			return __( 'Please enter a number.', 'bspe-connect' );
		}
		// A comma not followed by three digits is a decimal comma: 999,99 is not 99999.
		if ( Real_Value::below_one_thousand( $clean ) || preg_match( '/,(?![0-9]{3}(?![0-9]))/', (string) $text ) ) {
			return $message;
		}
		return $general_enabled ? Real_Value::number_problem( $clean, self::number_setting( $settings['field_min'] ?? null ), self::number_setting( $settings['field_max'] ?? null ) ) : '';
	}

	/**
	 * The form's field settings keyed by custom_id (for number Min/Max).
	 *
	 * @param object $record
	 * @return array<string,array<string,mixed>>
	 */
	private static function field_settings( $record ): array {
		$settings = $record->get( 'form_settings' );
		$out      = [];
		foreach ( (array) ( is_array( $settings ) ? ( $settings['form_fields'] ?? [] ) : [] ) as $f ) {
			if ( is_array( $f ) && ! empty( $f['custom_id'] ) ) {
				$out[ (string) $f['custom_id'] ] = $f;
			}
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 */
	private static function number_setting( $raw ): ?float {
		return ( null === $raw || '' === $raw || ! is_numeric( $raw ) ) ? null : (float) $raw;
	}
}
