<?php
/**
 * AJAX form submission handler with anti-spam pipeline.
 *
 * @package BSPE\Connect
 */

namespace BSPE\Connect;

defined( 'ABSPATH' ) || exit;

/**
 * Handles `wp-admin/admin-ajax.php?action=bspe_connect_submit`.
 *
 * Pipeline order (spec §7):
 *   1. Nonce check
 *   2. Honeypot (silent reject = success response to bot)
 *   3. Time check (silent reject)
 *   4. Rate limit (per hashed IP)
 *   5. Turnstile verification (if enabled)
 *   6. Field validation
 *   7. DB insert
 *   8. Email send
 *   9. Increment rate-limit counter
 */
final class Form_Handler {

	public const ACTION       = 'bspe_connect_submit';
	public const NONCE_ACTION = 'bspe_connect_form';

	public const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'handle' ] );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, [ self::class, 'handle' ] );
	}

	public static function handle(): void {
		Logger::log( 'info', 'Form submit received', [
			'source'    => isset( $_POST['bspe_source'] ) ? sanitize_key( wp_unslash( (string) $_POST['bspe_source'] ) ) : 'unknown',
			'has_nonce' => isset( $_POST['bspe_connect_nonce'] ),
			'has_ts'    => isset( $_POST['bspe_connect_form_ts'] ),
			'ua'        => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ), 0, 200 ) : '', // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders
		] );

		// 1. Nonce.
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'bspe_connect_nonce', false ) ) {
			Logger::log( 'error', 'Nonce check failed (likely page cache serving stale tokens)' );
			self::error_response( [ '_form' => __( 'Your session expired. Please refresh the page and try again.', 'bspe-connect' ) ] );
		}

		// 2. Honeypot — silently accept then drop.
		$honeypot = isset( $_POST['bspe_website'] ) ? trim( wp_unslash( (string) $_POST['bspe_website'] ) ) : '';
		if ( '' !== $honeypot ) {
			Logger::log( 'warn', 'Honeypot triggered — silently dropping submission', [ 'value_len' => strlen( $honeypot ) ] );
			wp_send_json_success( [ 'message' => self::success_message() ] );
		}

		// 3. Time check.
		$min_seconds = (int) Settings::get( 'form.antispam.min_seconds', 2 );
		$ts_raw      = isset( $_POST['bspe_connect_form_ts'] ) ? (string) wp_unslash( $_POST['bspe_connect_form_ts'] ) : '';
		$form_ts     = (int) $ts_raw;
		if ( $min_seconds > 0 && $form_ts > 0 && ( time() - $form_ts ) < $min_seconds ) {
			Logger::log( 'warn', 'Time-trap triggered — silently dropping submission', [ 'delta_seconds' => time() - $form_ts, 'min_seconds' => $min_seconds ] );
			wp_send_json_success( [ 'message' => self::success_message() ] );
		}

		// 4. Rate limit.
		$ip_raw  = Submissions::client_ip();
		$ip_hash = Submissions::hash_ip( $ip_raw );
		if ( '' !== $ip_hash ) {
			$rate_key   = 'bspe_connect_rl_' . $ip_hash;
			$rate_count = (int) get_transient( $rate_key );
			$rate_limit = (int) Settings::get( 'form.antispam.rate_limit', 5 );
			if ( $rate_limit > 0 && $rate_count >= $rate_limit ) {
				Logger::log( 'warn', 'Rate limit hit', [ 'count' => $rate_count, 'limit' => $rate_limit ] );
				self::error_response( [ '_form' => __( 'Too many submissions from your address. Please try again later.', 'bspe-connect' ) ], 429 );
			}
		}

		// 5. Turnstile verification (only if enabled and a secret is configured).
		// The secret may come from wp-config.php (preferred — keeps the secret out
		// of the database / options export) or from settings as a fallback.
		$turnstile_enabled = (bool) Settings::get( 'form.antispam.turnstile_enabled', false );
		$secret_key        = self::resolve_turnstile_secret();
		if ( $turnstile_enabled && '' !== $secret_key ) {
			$token = isset( $_POST['cf-turnstile-response'] ) ? trim( wp_unslash( (string) $_POST['cf-turnstile-response'] ) ) : '';
			if ( '' === $token || ! self::verify_turnstile( $token, $secret_key, $ip_raw ) ) {
				Logger::log( 'error', 'Turnstile verification failed', [ 'token_present' => '' !== $token ] );
				self::error_response( [ '_form' => __( 'Captcha verification failed. Please try again.', 'bspe-connect' ) ] );
			}
		}

		// 6. Sanitize + validate. Custom (multi-step) mode parses the
		// bspe_f[…] inputs against the stored schema; standard mode keeps
		// the original five fixed fields.
		$source = self::clean_source( isset( $_POST['bspe_source'] ) ? (string) wp_unslash( $_POST['bspe_source'] ) : '' );
		$custom = Custom_Form::is_active();
		$rows   = [];
		$values = [];

		// 6a. Stale page cache guard. The form markup carries the signature
		// of the form it was rendered for. A page cached before the form
		// changed would post fields the server no longer reads (or miss the
		// ones it requires) — tell the visitor to refresh instead of losing
		// the lead. Pages cached by 3.8.x carry no signature: fine for the
		// standard form, refused once the site is in custom mode.
		$posted_sig   = isset( $_POST['bspe_form_sig'] ) ? sanitize_key( wp_unslash( (string) $_POST['bspe_form_sig'] ) ) : '';
		$expected_sig = Custom_Form::signature();
		// The legacy signature only checks field shape. Never take constraints
		// from the page: both signatures follow the same current-schema validation.
		$stale        = $custom ? ! Custom_Form::accepts_signature( $posted_sig ) : ( '' !== $posted_sig && 's' !== $posted_sig );
		if ( $stale ) {
			Logger::log( 'warn', 'Submission from a stale cached form refused — purge the page cache', [ 'posted' => $posted_sig, 'expected' => $expected_sig ] );
			self::error_response( [ '_form' => __( 'This form was just updated. Please refresh the page and try again.', 'bspe-connect' ) ], 409 );
		}

		if ( $custom ) {
			$config = Custom_Form::config();
			$raw    = isset( $_POST[ Custom_Form::POST_KEY ] ) && is_array( $_POST[ Custom_Form::POST_KEY ] ) ? wp_unslash( $_POST[ Custom_Form::POST_KEY ] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Custom_Form::collect sanitizes per field type.
			// admin-ajax.php is the same URL in every language, so the form says which one it was shown in.
			$lang   = isset( $_POST['bspe_form_lang'] ) && is_string( $_POST['bspe_form_lang'] ) ? sanitize_key( wp_unslash( $_POST['bspe_form_lang'] ) ) : '';
			$parsed = Custom_Form::collect( $raw, $config, $lang );
			$errors = $parsed['errors'];
			$fields = $parsed['core'];
			$rows   = $parsed['rows'];
			$values = $parsed['values'];
			if ( empty( $errors ) && 0 === Custom_Form::answered_count( $rows ) ) {
				$errors = [ '_form' => __( 'Please fill in the form before sending.', 'bspe-connect' ) ];
			}
		} else {
			$fields = self::collect_fields();
			$errors = self::validate_fields( $fields );
		}

		if ( ! empty( $errors ) ) {
			Logger::log( 'warn', 'Validation failed', [ 'errors' => $errors, 'source' => $source, 'mode' => $custom ? 'custom' : 'standard' ] );
			self::error_response( $errors );
		}

		// 7. Persist submission.
		$page_url   = self::sanitize_referer( isset( $_POST['bspe_page_url'] ) ? (string) wp_unslash( $_POST['bspe_page_url'] ) : '' );
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ), 0, 500 ) : ''; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders

		$row_id = Submissions::insert( [
			'submitted_at'  => current_time( 'mysql' ),
			'source_button' => $source,
			'name'          => $fields['name'],
			'phone'         => $fields['phone'],
			'email'         => $fields['email'],
			'message'       => $fields['message'],
			'contact_pref'  => $fields['contact_pref'],
			'fields_json'   => $custom ? Submissions::encode_fields( $rows ) : '',
			'page_url'      => $page_url,
			'user_agent'    => $user_agent,
			'ip_hash'       => $ip_hash,
			'mail_status'   => 'pending',
		] );

		// 8. Send email.
		$mail_vars = [
			'site_name'    => (string) get_bloginfo( 'name' ),
			'firm_name'    => (string) ( Settings::get( 'design.firm_name', '' ) ?: get_bloginfo( 'name' ) ),
			'source'       => $source,
			'page_url'     => $page_url,
			'name'         => $fields['name'],
			'phone'        => $fields['phone'],
			'email'        => $fields['email'],
			'message'      => $fields['message'],
			'contact_pref' => $fields['contact_pref'] ?? '',
		];
		if ( $custom ) {
			$mail_vars['rows'] = $rows;
		}
		// Only when BSPE switched lead source on for this site (see lead_source_line()).
		$lead_source = self::lead_source_line();
		if ( '' !== $lead_source ) {
			$mail_vars['lead_source'] = $lead_source;
		}

		$mail_ok = Mailer::send( $mail_vars );
		if ( $row_id ) {
			Submissions::update_mail_status( $row_id, $mail_ok ? 'sent' : 'failed' );
		}

		Logger::log(
			$mail_ok ? 'info' : 'error',
			$mail_ok ? 'Submission saved + email dispatched' : 'Submission saved but mail send failed',
			[
				'submission_id' => $row_id,
				'source'        => $source,
				'mode'          => $custom ? 'custom' : 'standard',
				'mail_to'       => (string) Settings::get( 'form.mail_to', '' ),
				'mail_from'     => (string) Settings::get( 'form.mail_from', '' ),
				'mail_status'   => $mail_ok ? 'sent' : 'failed',
				'page_url'      => $page_url,
			]
		);

		// 8b. Outbound webhook (CRM / Zapier / etc.). Self-gates on the
		// form.webhook.enabled setting. A failed webhook is logged but
		// never blocks the submission from succeeding — the lead is
		// already saved + emailed at this point.
		Webhook::maybe_send( Webhook::build_payload( $fields, $values, $rows, [
			'form_mode'     => $custom ? 'custom' : 'standard',
			'source'        => $source,
			'page_url'      => $page_url,
			'submission_id' => (int) $row_id,
		] ) );

		// 9. Increment rate-limit transient (1-hour window).
		if ( '' !== $ip_hash ) {
			$rate_key = 'bspe_connect_rl_' . $ip_hash;
			$current  = (int) get_transient( $rate_key );
			set_transient( $rate_key, $current + 1, HOUR_IN_SECONDS );
		}

		wp_send_json_success( [ 'message' => self::success_message() ] );
	}

	/* -----------------------------------------------------------------
	 * Field collection + validation
	 * ----------------------------------------------------------------- */

	/**
	 * @return array<string,string>
	 */
	private static function collect_fields(): array {
		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( (string) $_POST['email'] ) ) : '';
		$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['message'] ) ) : '';
		$pref    = isset( $_POST['contact_pref'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['contact_pref'] ) ) : '';

		// Phone — strip all non-digits, drop a leading US country code 1.
		$phone_raw = isset( $_POST['phone'] ) ? (string) wp_unslash( $_POST['phone'] ) : '';
		$phone     = Real_Value::us_digits( preg_replace( '/\D/', '', $phone_raw ) ?? '' );

		// Validate contact preference against the known set.
		$pref_valid = [ 'any', 'phone', 'text', 'email' ];
		if ( ! in_array( strtolower( $pref ), $pref_valid, true ) ) {
			$pref = '';
		} else {
			$pref = strtolower( $pref );
		}

		return [
			'name'         => substr( $name, 0, 255 ),
			'phone'        => substr( $phone, 0, 20 ),
			'email'        => substr( $email, 0, 255 ),
			'message'      => $message,
			'contact_pref' => $pref,
		];
	}

	/**
	 * @param array<string,string> $fields
	 *
	 * @return array<string,string>
	 */
	private static function validate_fields( array $fields ): array {
		$errors = [];
		$config = Settings::get( 'form.fields', [] );
		$config = is_array( $config ) ? $config : [];

		foreach ( [ 'name', 'email', 'message' ] as $key ) {
			$visible  = (bool) ( $config[ $key ]['visible']  ?? true );
			$required = (bool) ( $config[ $key ]['required'] ?? true );
			if ( $visible && $required && '' === trim( (string) $fields[ $key ] ) ) {
				$errors[ $key ] = self::required_message( $key );
			}
		}

		// Real values only: "." "-" "0" "xxx" is not a name or a message.
		$name_problem = Real_Value::text_problem( (string) $fields['name'], Real_Value::NAME );
		if ( ! isset( $errors['name'] ) && '' !== $name_problem ) {
			$errors['name'] = $name_problem;
		}
		$message_problem = Real_Value::text_problem( (string) $fields['message'], Real_Value::WORDS );
		if ( ! isset( $errors['message'] ) && '' !== $message_problem ) {
			$errors['message'] = $message_problem;
		}

		// Phone — required+visible AND a real 10-digit US number.
		$phone_visible  = (bool) ( $config['phone']['visible']  ?? true );
		$phone_required = (bool) ( $config['phone']['required'] ?? true );
		if ( $phone_visible ) {
			$phone_problem = Real_Value::phone_problem( $fields['phone'], 'us' );
			if ( $phone_required && '' === $fields['phone'] ) {
				$errors['phone'] = self::required_message( 'phone' );
			} elseif ( '' !== $phone_problem ) {
				$errors['phone'] = $phone_problem;
			}
		}

		// Email format check (only if non-empty).
		if ( '' !== $fields['email'] && ! is_email( $fields['email'] ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'bspe-connect' );
		}

		// Contact preference required + visible — only flag if visible AND required AND empty.
		$pref_visible  = (bool) ( $config['contact_pref']['visible']  ?? false );
		$pref_required = (bool) ( $config['contact_pref']['required'] ?? false );
		if ( $pref_visible && $pref_required && '' === $fields['contact_pref'] ) {
			$errors['contact_pref'] = __( 'Please choose your preferred contact method.', 'bspe-connect' );
		}

		return $errors;
	}

	private static function required_message( string $field ): string {
		switch ( $field ) {
			case 'name':
				return __( 'Please enter your name.', 'bspe-connect' );
			case 'phone':
				return __( 'Please enter your phone number.', 'bspe-connect' );
			case 'email':
				return __( 'Please enter your email address.', 'bspe-connect' );
			case 'message':
				return __( 'Please enter a message.', 'bspe-connect' );
			default:
				return __( 'This field is required.', 'bspe-connect' );
		}
	}

	/* -----------------------------------------------------------------
	 * Helpers
	 * ----------------------------------------------------------------- */

	/**
	 * The "Likely source: … - page …" line for this lead, or ''.
	 *
	 * Owned by the BSPE Connector (fleet-control): it holds the per-site switch only
	 * BSPE can turn on, reads the first-visit cookie it writes, and counts this lead
	 * by source in the same monthly count as Elementor Pro leads. Without the
	 * connector, or with the switch off, the email is exactly what it was.
	 * Never throws: a reporting line must not cost the firm a lead.
	 */
	public static function lead_source_line(): string {
		if ( ! class_exists( '\BSPE_Lead_Source' ) || ! method_exists( '\BSPE_Lead_Source', 'record' ) ) {
			return '';
		}
		try {
			if ( ! \BSPE_Lead_Source::enabled() ) {
				return '';
			}
			return substr( (string) \BSPE_Lead_Source::record(), 0, 600 );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	private static function clean_source( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return in_array( $raw, [ 'text', 'email' ], true ) ? $raw : 'email';
	}

	private static function sanitize_referer( string $raw ): string {
		$url = esc_url_raw( $raw, [ 'http', 'https' ] );
		return substr( (string) $url, 0, 500 );
	}

	private static function success_message(): string {
		$msg = (string) Settings::get( 'form.success_msg', '' );
		if ( '' === $msg ) {
			$msg = __( "Thanks. We'll be in touch shortly.", 'bspe-connect' );
		}
		return $msg;
	}

	/**
	 * @param array<string,string> $errors
	 */
	private static function error_response( array $errors, int $status = 400 ): void {
		wp_send_json_error( [ 'errors' => $errors ], $status );
	}

	/**
	 * Prefer BSPE_CONNECT_TURNSTILE_SECRET from wp-config.php so the secret
	 * never lands in the database or in a settings export. Falls back to
	 * the value saved in settings if the constant isn't defined.
	 */
	private static function resolve_turnstile_secret(): string {
		if ( defined( 'BSPE_CONNECT_TURNSTILE_SECRET' ) ) {
			$constant = (string) constant( 'BSPE_CONNECT_TURNSTILE_SECRET' );
			if ( '' !== trim( $constant ) ) {
				return $constant;
			}
		}
		return (string) Settings::get( 'form.antispam.turnstile_secret_key', '' );
	}

	private static function verify_turnstile( string $token, string $secret, string $remote_ip ): bool {
		$body = [
			'secret'   => $secret,
			'response' => $token,
		];
		if ( '' !== $remote_ip ) {
			$body['remoteip'] = $remote_ip;
		}

		$response = wp_remote_post( self::TURNSTILE_VERIFY_URL, [
			'timeout' => 5,
			'body'    => $body,
		] );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$payload = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $payload ) && ! empty( $payload['success'] );
	}
}
