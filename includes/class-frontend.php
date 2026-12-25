<?php
/**
 * Frontend orchestration: display rules, asset enqueueing, bar rendering.
 *
 * @package BSPE\Connect
 */

namespace BSPE\Connect;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the front-of-site lifecycle for the contact bar:
 *   - decides whether the bar should appear on the current view
 *   - enqueues the public CSS/JS only when rendering would happen
 *   - emits inline CSS variables driven by the Design settings
 *   - prints the bar + welcome bubble in wp_footer
 *
 * The bar template itself lives in public/templates/. Forms (Phase 3) and
 * analytics event delivery (Phase 5) hook into the same JS via custom
 * events dispatched from the public bundle.
 */
final class Frontend {

	public const HANDLE = 'bspe-connect';

	/** Cached should_show_bar() result for the current request. */
	private static ?bool $should_show = null;

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', [ self::class, 'maybe_enqueue_assets' ], 20 );
		add_action( 'wp_head', [ self::class, 'print_inline_css_vars' ], 100 );
		add_action( 'wp_footer', [ self::class, 'render_bar' ], 100 );
		// Live-chat provider script — printed late in the footer, after
		// the bar, only when chat is enabled and the bar context applies.
		add_action( 'wp_footer', [ self::class, 'print_chat_widget' ], 105 );
		// Stamp optimizer opt-out attributes on our own asset tags so page
		// optimizers (NitroPack, WP Rocket, LiteSpeed, Autoptimize) leave
		// the bar's CSS/JS alone instead of deferring / re-bundling them —
		// deferred CSS is what causes the unstyled-bar flash on load.
		add_filter( 'style_loader_tag', [ self::class, 'mark_tag_optimizer_exempt' ], 10, 2 );
		add_filter( 'script_loader_tag', [ self::class, 'mark_tag_optimizer_exempt' ], 10, 2 );
	}

	/**
	 * Adds the opt-out attributes each major optimizer honors to our style
	 * and script tags (plugin CSS/JS + the Font Awesome sheet):
	 *   - nitro-exclude            NitroPack: skip this resource entirely
	 *   - nowprocket               WP Rocket: no delay/defer/combine
	 *   - data-no-optimize="1"     LiteSpeed Cache
	 *   - data-noptimize="1"       Autoptimize
	 *   - data-no-defer="1"        LiteSpeed / misc defer plugins
	 * Unknown attributes are ignored by browsers, so stacking them is safe
	 * on sites running any (or none) of these optimizers.
	 *
	 * @param string $tag    Full HTML tag as WordPress will print it.
	 * @param string $handle Asset handle.
	 */
	public static function mark_tag_optimizer_exempt( string $tag, string $handle ): string {
		if ( self::HANDLE !== $handle && 'bspe-connect-fa' !== $handle ) {
			return $tag;
		}
		if ( false !== strpos( $tag, 'nitro-exclude' ) ) {
			return $tag; // already stamped (filter ran twice)
		}
		$attrs = 'nitro-exclude nowprocket data-no-optimize="1" data-noptimize="1" data-no-defer="1"';
		$tag   = str_replace( '<link ', '<link ' . $attrs . ' ', $tag );
		$tag   = str_replace( '<script ', '<script ' . $attrs . ' ', $tag );
		return $tag;
	}

	/**
	 * Decides whether the bar should render on the current request. Cached
	 * for the request to avoid re-walking display rules on every hook.
	 */
	public static function should_show_bar(): bool {
		if ( null !== self::$should_show ) {
			return self::$should_show;
		}

		if ( is_admin() || is_feed() || is_robots() || is_trackback() ) {
			return self::$should_show = false;
		}

		if ( ! Settings::get( 'enabled', false ) ) {
			return self::$should_show = false;
		}

		if ( ! self::has_any_button_enabled() ) {
			return self::$should_show = false;
		}

		$rules = Settings::get( 'display_rules', [] );
		$mode  = is_array( $rules ) && isset( $rules['mode'] ) ? (string) $rules['mode'] : 'sitewide';
		$slugs = is_array( $rules ) && isset( $rules['slugs'] ) ? self::parse_slugs( (string) $rules['slugs'] ) : [];

		$current_slug = self::current_post_slug();

		switch ( $mode ) {
			case 'sitewide':
				$show = true;
				break;
			case 'pages_only':
				$show = is_page();
				break;
			case 'posts_only':
				$show = is_singular( 'post' );
				break;
			case 'pages_except':
				$show = is_page() && ! in_array( $current_slug, $slugs, true );
				break;
			case 'posts_except':
				$show = is_singular( 'post' ) && ! in_array( $current_slug, $slugs, true );
				break;
			case 'sitewide_except_pages':
				$show = ! ( is_page() && in_array( $current_slug, $slugs, true ) );
				break;
			case 'sitewide_except_posts':
				$show = ! ( is_singular( 'post' ) && in_array( $current_slug, $slugs, true ) );
				break;
			default:
				$show = true;
		}

		/**
		 * Final filter so site code can force-hide the bar on a given route.
		 *
		 * @param bool $show Computed visibility.
		 */
		return self::$should_show = (bool) apply_filters( 'bspe_connect_should_show_bar', $show );
	}

	/**
	 * Parse comma- or newline-separated slug list into trimmed array.
	 *
	 * @return string[]
	 */
	private static function parse_slugs( string $raw ): array {
		$raw = str_replace( [ "\r\n", "\r", "\n" ], ',', $raw );
		$out = [];
		foreach ( explode( ',', $raw ) as $slug ) {
			$slug = trim( $slug );
			if ( '' !== $slug ) {
				$out[] = sanitize_title( $slug );
			}
		}
		return $out;
	}

	private static function current_post_slug(): string {
		$id = get_queried_object_id();
		if ( ! $id ) {
			return '';
		}
		$slug = get_post_field( 'post_name', $id );
		return is_string( $slug ) ? $slug : '';
	}

	private static function has_any_button_enabled(): bool {
		foreach ( [ 'connect', 'call', 'text', 'email' ] as $key ) {
			if ( Settings::get( "buttons.{$key}.enabled", false ) ) {
				return true;
			}
		}
		// Chat counts too: a firm may run a chat-only bar, or use chat
		// with no bar button (native launcher only) — either way the
		// plugin still needs to load its assets + the provider script.
		if ( Settings::get( 'chat.enabled', false ) ) {
			return true;
		}
		return false;
	}

	public static function maybe_enqueue_assets(): void {
		if ( ! self::should_show_bar() ) {
			return;
		}

		wp_enqueue_style(
			self::HANDLE,
			BSPE_CONNECT_URL . 'public/assets/bspe-connect.css',
			[],
			BSPE_CONNECT_VERSION
		);

		wp_enqueue_script(
			self::HANDLE,
			BSPE_CONNECT_URL . 'public/assets/bspe-connect.js',
			[],
			BSPE_CONNECT_VERSION,
			true
		);

		wp_localize_script(
			self::HANDLE,
			'BSPE_CONNECT_DATA',
			[
				'textValidationRules' => Text_Validation::rules(),
				'numberMaxLength'   => Custom_Form::NUMBER_MAX_LENGTH,
				'showDelay'        => (int) Settings::get( 'display.show_delay', 3 ),
				'scrollThreshold'  => max( 0, (int) Settings::get( 'display.scroll_threshold', 0 ) ),
				'hideOnScrollUp'   => (bool) Settings::get( 'display.hide_on_scroll_up', false ),
				'mobileBreakpoint' => (int) Settings::get( 'display.mobile_breakpoint', 768 ),
				'ga4GenerateLead'   => (bool) Settings::get( 'utilities.ga4_generate_lead', false ),
				'ajaxUrl'          => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
				'bubble'           => [
					'enabled' => (bool) Settings::get( 'welcome_bubble.enabled', true ),
					'trigger' => (string) Settings::get( 'welcome_bubble.trigger', 'auto' ),
					'delay'   => (int) Settings::get( 'welcome_bubble.delay', 3 ),
					'repeat'  => (string) Settings::get( 'welcome_bubble.repeat', 'session' ),
				],
				'restEndpoint'     => esc_url_raw( rest_url( 'bspe-connect/v1/event' ) ),
				'restNonce'        => wp_create_nonce( 'wp_rest' ),
				// Strings the JS shows directly. Routed through gettext so
				// WPML / Polylang / .po files can translate them — the JS
				// falls back to English when a key is absent.
				'i18n'             => [
					'submitError'  => __( 'Something went wrong. Please try again.', 'bspe-connect' ),
					'networkError' => __( 'Network error. Please try again.', 'bspe-connect' ),
					// Multi-step (custom) form, client-side step checks.
					'required'     => __( 'This field is required.', 'bspe-connect' ),
					'choose'       => __( 'Please make a selection.', 'bspe-connect' ),
					'check'        => __( 'Please check this box to continue.', 'bspe-connect' ),
					'email'        => __( 'Please enter a valid email address.', 'bspe-connect' ),
					'phone'        => __( 'Please enter a 10-digit US phone number.', 'bspe-connect' ),
					'phoneIntl'    => __( 'Please enter a valid phone number.', 'bspe-connect' ),
					'number'       => __( 'Please enter a number.', 'bspe-connect' ),
					/* translators: %s: minimum number of characters. */
					'minlength'    => __( 'Please enter at least %s characters.', 'bspe-connect' ),
					/* translators: %s: allowed numeric increment. */
					'step'         => __( 'Please enter a valid increment of %s.', 'bspe-connect' ),
					'range'        => __( 'Please enter a number in the allowed range.', 'bspe-connect' ),
					// Real-value rules (Real_Value on the server).
					'placeholder'  => __( 'Please enter a real answer, not a placeholder.', 'bspe-connect' ),
					'name'         => __( 'Please enter your real name.', 'bspe-connect' ),
					'words'        => __( 'Please describe it in a few words.', 'bspe-connect' ),
					'phoneReal'    => __( 'Please enter a real phone number.', 'bspe-connect' ),
					'positive'     => __( 'Please enter an amount above 0.', 'bspe-connect' ),
					'nonZero'      => __( 'Please enter a non-zero amount.', 'bspe-connect' ),
				],
				'chat'             => [
					'enabled'       => (bool) Settings::get( 'chat.enabled', false ),
					// Ordered list of selectors the Chat button tries to
					// click to open the provider's chat. A configured
					// override wins; otherwise we fall back to the known
					// provider launchers.
					'openSelectors' => self::chat_open_selectors(),
				],
			]
		);

		// Google Font enqueue if the design setting requests one.
		if ( 'google' === Settings::get( 'design.font_mode', 'inherit' ) ) {
			$font = (string) Settings::get( 'design.google_font', 'DM Sans' );
			if ( '' !== $font ) {
				$font_url = sprintf(
					'https://fonts.googleapis.com/css2?family=%s:wght@400;500;600;700&display=swap',
					rawurlencode( $font )
				);
				wp_enqueue_style( 'bspe-connect-font', $font_url, [], null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			}
		}

		// Cloudflare Turnstile widget — only when both flag and key are configured.
		$turnstile_enabled  = (bool) Settings::get( 'form.antispam.turnstile_enabled', false );
		$turnstile_site_key = (string) Settings::get( 'form.antispam.turnstile_site_key', '' );
		if ( $turnstile_enabled && '' !== $turnstile_site_key ) {
			wp_enqueue_script(
				'bspe-connect-turnstile',
				'https://challenges.cloudflare.com/turnstile/v0/api.js',
				[],
				null,  // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
				[ 'in_footer' => true, 'strategy' => 'defer' ]
			);
		}

		// Icon library CDNs — only enqueue what the configured buttons actually need.
		self::enqueue_icon_libraries();
	}

	/**
	 * Walk the configured buttons and enqueue the CDN style/script for each
	 * unique third-party icon library in use. Brand icons are bundled —
	 * nothing to load for those.
	 */
	private static function enqueue_icon_libraries(): void {
		// Only Font Awesome is supported (v2.1.4+). Enqueue the CDN if any
		// configured button uses fa-solid or fa-regular.
		$needs_fa = false;
		foreach ( [ 'connect', 'call', 'text', 'email' ] as $key ) {
			if ( ! Settings::get( "buttons.{$key}.enabled", false ) ) {
				continue;
			}
			$lib = (string) Settings::get( "buttons.{$key}.icon_library", 'fa-solid' );
			if ( 0 === strpos( $lib, 'fa-' ) ) {
				$needs_fa = true;
				break;
			}
		}

		// The Chat button can use a Font Awesome icon too.
		if ( ! $needs_fa
			&& Settings::get( 'chat.enabled', false )
			&& Settings::get( 'chat.show_button', true )
			&& 0 === strpos( (string) Settings::get( 'chat.button_icon_library', 'fa-solid' ), 'fa-' )
			&& '' !== (string) Settings::get( 'chat.button_icon', '' ) ) {
			$needs_fa = true;
		}

		if ( $needs_fa ) {
			wp_enqueue_style(
				'bspe-connect-fa',
				'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css',
				[],
				'6.5.0'
			);
		}
	}

	/**
	 * Emits CSS custom properties driven by Design settings. Goes in
	 * wp_head so values are applied before the bar renders in the footer.
	 */
	public static function print_inline_css_vars(): void {
		if ( ! self::should_show_bar() ) {
			return;
		}

		$colors = Settings::get( 'design.colors', [] );
		$colors = is_array( $colors ) ? $colors : [];
		$pairs  = [
			'--bspe-bar-bg'    => self::sanitize_color( $colors['bar_bg'] ?? '#351E28' ),
			'--bspe-button-bg' => self::sanitize_color( $colors['button_bg'] ?? '#351E28' ),
			'--bspe-button-fg' => self::sanitize_color( $colors['button_fg'] ?? '#FAF7F2' ),
			'--bspe-bubble-bg' => self::sanitize_color( $colors['bubble_bg'] ?? '#FAF7F2' ),
			'--bspe-bubble-fg' => self::sanitize_color( $colors['bubble_fg'] ?? '#351E28' ),
			'--bspe-accent'    => self::sanitize_color( $colors['accent'] ?? '#3AAFB9' ),
		];

		$breakpoint = (int) Settings::get( 'display.mobile_breakpoint', 768 );

		// Font family
		$font_family = '';
		if ( 'google' === Settings::get( 'design.font_mode', 'inherit' ) ) {
			$font        = (string) Settings::get( 'design.google_font', 'DM Sans' );
			$font_family = sprintf( '"%s", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif', esc_attr( $font ) );
		}

		$icon_size  = max( 12, min( 48, (int) Settings::get( 'design.icon_size', 16 ) ) );
		$label_size = max( 8,  min( 20, (int) Settings::get( 'design.label_size', 12 ) ) );

		$label_weight = (int) Settings::get( 'design.label_weight', 500 );
		if ( ! in_array( $label_weight, [ 400, 500, 600, 700 ], true ) ) {
			$label_weight = 500;
		}
		$label_transform = Settings::get( 'design.label_uppercase', false ) ? 'uppercase' : 'none';
		// Per-side button padding. If only the legacy button_padding_y is
		// stored (pre-v2.2.0), use it for top + bottom and apply 4px to
		// the horizontal sides.
		$pad_legacy_y    = (int) Settings::get( 'design.button_padding_y', -1 );
		$default_top     = $pad_legacy_y >= 0 ? $pad_legacy_y : 6;
		$default_bottom  = $pad_legacy_y >= 0 ? $pad_legacy_y : 6;
		$pad_top         = max( 0, min( 32, (int) Settings::get( 'design.button_padding_top',    $default_top ) ) );
		$pad_right       = max( 0, min( 32, (int) Settings::get( 'design.button_padding_right',  4 ) ) );
		$pad_bottom      = max( 0, min( 32, (int) Settings::get( 'design.button_padding_bottom', $default_bottom ) ) );
		$pad_left        = max( 0, min( 32, (int) Settings::get( 'design.button_padding_left',   4 ) ) );
		$icon_label_gap  = max( 0, min( 16, (int) Settings::get( 'design.icon_label_gap', 2 ) ) );

		echo "<style id=\"bspe-connect-vars\">\n";
		echo ":root, .bspe-connect, #bspe-connect {\n";
		foreach ( $pairs as $name => $value ) {
			echo "\t" . esc_html( $name ) . ': ' . esc_html( $value ) . ";\n"; // phpcs:ignore Squiz.PHP.EmbeddedPhp.SpacingBeforeOpen
		}
		echo "\t--bspe-icon-size: " . esc_html( (string) $icon_size ) . "px;\n";
		echo "\t--bspe-label-size: " . esc_html( (string) $label_size ) . "px;\n";
		echo "\t--bspe-label-weight: " . esc_html( (string) $label_weight ) . ";\n";
		echo "\t--bspe-label-transform: " . esc_html( $label_transform ) . ";\n";
		echo "\t--bspe-button-padding-top: "    . esc_html( (string) $pad_top )    . "px;\n";
		echo "\t--bspe-button-padding-right: "  . esc_html( (string) $pad_right )  . "px;\n";
		echo "\t--bspe-button-padding-bottom: " . esc_html( (string) $pad_bottom ) . "px;\n";
		echo "\t--bspe-button-padding-left: "   . esc_html( (string) $pad_left )   . "px;\n";
		echo "\t--bspe-icon-label-gap: " . esc_html( (string) $icon_label_gap ) . "px;\n";
		if ( '' !== $font_family ) {
			echo "\t--bspe-font-family: " . wp_kses_post( $font_family ) . ";\n";
		}
		echo "}\n";

		// Per-button label overrides — only emit a rule if the user has
		// set a non-empty value on that button. Each rule scopes the
		// CSS variables to a specific button class so the existing
		// .bspe-connect__btn rule reads the per-button value.
		//
		// `!important` on the custom property means the per-button override
		// wins decisively over the global var on `.bspe-connect` even when
		// some intermediate rule (theme reset, page-builder kit) tries to
		// stomp values on `:root` or `body`.
		foreach ( [ 'connect', 'call', 'text', 'email' ] as $btn_key ) {
			$btn_weight    = (string) Settings::get( "buttons.{$btn_key}.label_weight",    '' );
			$btn_uppercase = (string) Settings::get( "buttons.{$btn_key}.label_uppercase", '' );

			$declarations = [];
			if ( in_array( $btn_weight, [ '400', '500', '600', '700' ], true ) ) {
				$declarations[] = '--bspe-label-weight: ' . esc_html( $btn_weight ) . ' !important';
			}
			if ( 'yes' === $btn_uppercase ) {
				$declarations[] = '--bspe-label-transform: uppercase !important';
			} elseif ( 'no' === $btn_uppercase ) {
				$declarations[] = '--bspe-label-transform: none !important';
			}

			if ( ! empty( $declarations ) ) {
				// Double-class selector + id prefix gives specificity 1,2,0
				// — beats the wrapper var rule (1,1,0) and almost any
				// theme-side override.
				echo '#bspe-connect .bspe-connect__btn.bspe-connect__btn--' . esc_html( $btn_key ) . " {\n";
				foreach ( $declarations as $decl ) {
					echo "\t" . $decl . ";\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- decl values are escaped above
				}
				echo "}\n";
			}
		}

		// Hide AT or above the configured breakpoint. Setting "768" means
		// "viewports 768px and wider don't see the bar" — matching common
		// Bootstrap-style breakpoint conventions where the value is the
		// first non-mobile width.
		echo '@media (min-width: ' . esc_html( (string) $breakpoint ) . "px) {\n";
		echo "\t.bspe-connect { display: none !important; }\n";
		echo "}\n";

		// Below the breakpoint, reserve bottom padding on the page body so
		// a visitor who scrolls to the very end of a long post can still
		// see the footer above the fixed bar instead of having it hidden
		// underneath.
		//
		// This CSS value is only a NO-JS FALLBACK. The frontend script
		// (syncBodyClearance) measures the bar's real rendered height and
		// overrides this with the exact value (no extra gap) via an inline
		// !important style, which beats this stylesheet !important rule.
		// We deliberately err slightly high here (so the no-JS case never
		// clips the footer) while the JS path keeps the gap tight. The
		// estimate can't be exact in PHP anyway — it can't know the bar's
		// min-height var or the iOS safe-area-inset, both of which JS's
		// offsetHeight captures for free.
		$pad_top    = max( 0, (int) Settings::get( 'design.button_padding_top',    6 ) );
		$pad_bottom = max( 0, (int) Settings::get( 'design.button_padding_bottom', 6 ) );
		$gap        = max( 0, (int) Settings::get( 'design.icon_label_gap',        2 ) );
		$icon_size  = max( 0, (int) Settings::get( 'design.icon_size',            16 ) );
		$label_size = max( 0, (int) Settings::get( 'design.label_size',           12 ) );
		$bar_h      = $pad_top + $icon_size + $gap + $label_size + $pad_bottom + 16; // fallback buffer for bar min-height + safe-area

		echo '@media (max-width: ' . esc_html( (string) ( $breakpoint - 1 ) ) . "px) {\n";
		echo "\tbody { padding-bottom: " . esc_html( (string) $bar_h ) . "px !important; }\n";
		echo "}\n";

		// Intaker's own floating launcher sits at the bottom-right and
		// overlaps the mobile bar. Keep it clear of the bar (at least the
		// JS-measured --bspe-bar-h + 10px, or the configured distance if
		// that is higher) and shrink it a little. Mobile-only: on desktop
		// there's no bar to clear. Applied whenever the site isn't using
		// the Custom provider — Intaker often arrives through the theme or
		// GTM with our chat setting off, and these #icw rules match nothing
		// when it's absent.
		$custom_chat = Settings::get( 'chat.enabled', false ) && 'custom' === (string) Settings::get( 'chat.provider', 'intaker' );
		if ( ! $custom_chat ) {
			$bottom  = max( 0, min( 400, (int) Settings::get( 'chat.launcher_bottom_px', 36 ) ) );
			$scale   = max( 30, min( 100, (int) Settings::get( 'chat.launcher_scale', 85 ) ) );
			$scale_f = number_format( $scale / 100, 2, '.', '' );

			echo '@media (max-width: ' . esc_html( (string) ( $breakpoint - 1 ) ) . "px) {\n";
			// Position + scale ONLY the collapsed launcher. While the video
			// preview or the chat frame is open (#icw.icw--open) Intaker's
			// own sizing must win: lifting the open preview pushed its top
			// off-screen. The bar hides while it's open (bspe-chat-open), so
			// the panel can sit flush on the screen bottom at full height.
			echo "\t#icw:not(.icw--open) { bottom: max(" . esc_html( (string) $bottom ) . "px, calc(var(--bspe-bar-h, 0px) + 10px)) !important; }\n";
			echo "\t#icw:not(.icw--open) .icw--launcher--item, #icw:not(.icw--open) .widget-button, #icw:not(.icw--open) .icw--multiContact-chat-icon { transform: scale(" . esc_html( $scale_f ) . ") !important; transform-origin: bottom right !important; }\n";
			echo "\t#icw.icw--open:not(.icw--is-frame) { bottom: 0 !important; max-height: 100% !important; max-height: 100dvh !important; }\n";
			// Full-screen chat: Intaker's container fills the screen but it
			// sizes the iframe inside with an inline pixel height (666px on
			// an 812px phone), leaving a white band above the video.
			echo "\t#icw.icw--is-frame #icw--frame { top: 0 !important; height: 100% !important; max-height: 100% !important; }\n";
			echo "}\n";

			// Hide Intaker's own floating "Call us" element. The bar
			// already carries a Call button, so it's a redundant
			// duplicate. Emitted OUTSIDE the mobile media query (redundant
			// on every viewport). Selector set derived from Intaker's
			// chat.min.js source — BOTH call buttons are IDs, not classes:
			//   - the multiContact call button is <button
			//     id="icw--multiContact-call" class="icw--multiContact--button">
			//   - the compact contact widget's green "CALL US" button is
			//     <button id="icw--call--button" class="widget-button">,
			//     inside <div id="icw--call--content"> which Intaker appends
			//     DIRECTLY to <body> (a sibling of #icw, not a child — which
			//     is why hiding #icw never touched it).
			// The legacy .class variants stay as a belt-and-suspenders match.
			// Intaker's whole floating contact widget (#icw--call--content:
			// the blue "Text us" plus Call / WhatsApp / Messenger buttons,
			// bottom-left) goes too, on every screen size: the firm only
			// wants the chat launcher.
			if ( Settings::get( 'chat.hide_intaker_call', true ) ) {
				echo "#icw--multiContact-call, #icw--call--button, .icw--multiContact-call, .icw--multiContact-call-icon, .icw--call--button, #icw--call--content, #icw--compact--mode--widgets--container, #icw--sms--button { display: none !important; }\n";
			}
		}

		// Anti-flash (FOUC) guard. Optimization plugins (NitroPack et al.)
		// defer our stylesheet, so for a beat the bar's raw markup renders
		// unstyled — plain stacked links with tofu boxes where the icon font
		// hasn't loaded. This inline rule (always present in the HTML head)
		// keeps the root invisible until the real stylesheet applies; the
		// stylesheet reveals it with `#bspe-connect.bspe-connect
		// { visibility: visible }` — deliberately HIGHER specificity (1,1,0
		// vs 1,0,0) so it wins regardless of the order an optimizer injects
		// styles in. By the time the sheet is live, the bar is position:fixed
		// and translated off-screen until the show-delay, so nothing flashes.
		echo "#bspe-connect { visibility: hidden; }\n";

		// While the visitor has the site's own mobile menu (hamburger) open,
		// hide our bar and the third-party chat / accessibility launchers we
		// sit beside. All three are pinned near the 32-bit max z-index (we do
		// it deliberately so the welcome bubble beats them during normal
		// browsing), so without this they'd float on top of the full-screen
		// menu. The frontend JS detects the open menu (Elementor's toggle,
		// common body classes, aria-expanded) and stamps `html.bspe-menu-open`;
		// these rules do the hiding. #icw is Intaker's chat root;
		// #icw--call--content is Intaker's contact-buttons widget (green
		// "Call us" / "Text us"), which Intaker appends DIRECTLY to <body> as
		// a sibling of #icw — it must be listed separately or it floats over
		// the menu; .userway_buttons_wrapper is UserWay. All third-party
		// selectors harmlessly match nothing when absent. Emitted outside the
		// media query: the flag is only ever set while a menu/overlay is
		// open, and hiding a stray desktop overlay's floaters is equally
		// desirable.
		echo "html.bspe-menu-open #bspe-connect, html.bspe-menu-open #icw, html.bspe-menu-open #icw--call--content, html.bspe-menu-open .userway_buttons_wrapper { display: none !important; }\n";

		// While Intaker's panel is open the JS stamps `html.bspe-chat-open`;
		// hide only our bar so it stops covering the panel's answer chips,
		// input row and Send button.
		echo "html.bspe-chat-open #bspe-connect { display: none !important; }\n";

		echo "</style>\n";
	}

	/**
	 * Reduce a user-supplied color to a safe `#RRGGBB` (or rgba(...)) value.
	 * Falls back to the provided default when the input is unrecognized.
	 */
	private static function sanitize_color( string $color, string $fallback = '#351E28' ): string {
		$color = trim( $color );
		if ( preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $color ) ) {
			return $color;
		}
		if ( preg_match( '/^rgba?\(\s*\d+(\s*,\s*\d+){2,3}(\s*,\s*[\d.]+)?\s*\)$/i', $color ) ) {
			return $color;
		}
		return $fallback;
	}

	public static function render_bar(): void {
		if ( ! self::should_show_bar() ) {
			return;
		}

		$buttons        = self::resolve_button_list();
		$bubble_enabled = (bool) Settings::get( 'welcome_bubble.enabled', true );
		$bubble         = self::resolve_bubble_data();
		$pointer_pos    = self::compute_pointer_position( $buttons );

		require BSPE_CONNECT_DIR . 'public/templates/bar.php';
	}

	/**
	 * Build an ordered list of enabled buttons with everything the template
	 * needs to render. Order is fixed: connect, call, text, email.
	 *
	 * @return array<int, array<string,mixed>>
	 */
	private static function resolve_button_list(): array {
		$out      = [];
		$settings = Settings::get( 'buttons', [] );
		if ( ! is_array( $settings ) ) {
			$settings = [];
		}

		foreach ( [ 'connect', 'call', 'text', 'email' ] as $key ) {
			$cfg = $settings[ $key ] ?? [];
			if ( ! ( $cfg['enabled'] ?? false ) ) {
				continue;
			}

			[ $icon_library, $icon_key ] = self::migrate_icon_settings(
				(string) ( $cfg['icon_library'] ?? 'fa-solid' ),
				(string) ( $cfg['icon'] ?? '' ),
				$key
			);

			$entry = [
				'key'          => $key,
				'label'        => (string) ( $cfg['label'] ?? ucfirst( $key ) ),
				'icon_library' => $icon_library,
				'icon'         => $icon_key,
				'icon_url'     => '',
				'href'         => '#',
				'tag'          => 'button',
				'attrs'        => [],
				'mode'         => '',
			];

			switch ( $key ) {
				case 'connect':
					// Image mode removed in v2.1.2 — Connect is label + optional library icon only.
					break;
				case 'call':
					$phone = self::normalize_phone_for_uri( (string) ( $cfg['phone'] ?? '' ) );
					if ( '' !== $phone ) {
						$entry['tag']  = 'a';
						$entry['href'] = 'tel:' . $phone;
					}
					break;
				case 'text':
					$entry['mode'] = (string) ( $cfg['mode'] ?? 'sms' );
					$phone         = self::normalize_phone_for_uri( (string) ( $cfg['phone'] ?? '' ) );
					if ( 'sms' === $entry['mode'] && '' !== $phone ) {
						$entry['tag']  = 'a';
						$entry['href'] = 'sms:' . $phone;
					}
					break;
				case 'email':
					// Always opens the modal (Phase 3 wires in form rendering).
					break;
			}

			$out[] = $entry;
		}

		// Chat button — appended last. Distinct from the four core
		// buttons: it isn't in the buttons[] settings group, it's driven
		// by the chat[] group. Rendered as a plain <button data-action=
		// "chat"> that the frontend JS wires to open the provider chat.
		if ( Settings::get( 'chat.enabled', false ) && Settings::get( 'chat.show_button', true ) ) {
			$chat_lib  = (string) Settings::get( 'chat.button_icon_library', 'fa-solid' );
			if ( ! in_array( $chat_lib, [ 'none', 'fa-solid', 'fa-regular' ], true ) ) {
				$chat_lib = 'fa-solid';
			}
			$chat_icon = preg_replace( '/[^a-z0-9-]/i', '', (string) Settings::get( 'chat.button_icon', 'comment-dots' ) );
			$out[] = [
				'key'          => 'chat',
				'label'        => (string) Settings::get( 'chat.button_label', 'Chat' ),
				'icon_library' => ( 'none' === $chat_lib || '' === $chat_icon ) ? 'none' : $chat_lib,
				'icon'         => $chat_icon,
				'icon_url'     => '',
				'href'         => '#',
				'tag'          => 'button',
				'attrs'        => [],
				'mode'         => '',
			];
		}

		return $out;
	}

	/**
	 * Resolve the ordered list of CSS selectors the Chat button will try
	 * to click to open the provider's chat. An admin override comes
	 * first; then the known launcher selectors for the configured
	 * provider. Intaker renders an in-page launcher with these classes
	 * (verified against their chat.min.js).
	 *
	 * @return string[]
	 */
	private static function chat_open_selectors(): array {
		$selectors = [];

		$override = trim( (string) Settings::get( 'chat.open_selector', '' ) );
		if ( '' !== $override ) {
			$selectors[] = $override;
		}

		$provider = (string) Settings::get( 'chat.provider', 'intaker' );
		if ( 'intaker' === $provider ) {
			$selectors[] = '.icw--launcher--item';
			$selectors[] = '.widget-button';
		}

		return array_values( array_unique( array_filter( $selectors ) ) );
	}

	/**
	 * Print the live-chat provider script in the footer. Same gating as
	 * the bar (display rules + plugin enabled), plus chat.enabled. The
	 * provider's own floating launcher is intentionally left visible —
	 * the firm wanted both the native launcher AND the bar's Chat button.
	 *
	 * For Intaker we build the canonical embed snippet from the saved
	 * account ODL. For Custom we print the admin-pasted script verbatim
	 * (admin-trusted, manage_options-gated, same trust model as any
	 * header/footer-script plugin).
	 */
	public static function print_chat_widget(): void {
		if ( ! self::should_show_bar() ) {
			return;
		}
		if ( ! Settings::get( 'chat.enabled', false ) ) {
			return;
		}

		$provider = (string) Settings::get( 'chat.provider', 'intaker' );

		if ( 'custom' === $provider ) {
			$script = (string) Settings::get( 'chat.custom_script', '' );
			if ( '' === trim( $script ) ) {
				return;
			}
			echo "\n<!-- BSPE Connect: custom chat widget -->\n";
			// Admin-authored markup/script — output verbatim. Only
			// manage_options users can set it (Settings_Saver gates on
			// capability + nonce), so this is the same trust model as a
			// theme footer-script field.
			echo $script . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- admin-trusted custom script
			return;
		}

		// Intaker: build the embed from the saved account ODL. The ODL is
		// an account slug; restrict to a safe charset and JS-escape it
		// into the snippet.
		$odl = preg_replace( '/[^a-z0-9_-]/i', '', (string) Settings::get( 'chat.intaker_odl', '' ) );
		if ( '' === $odl ) {
			return;
		}
		?>
<!-- BSPE Connect: Intaker chat widget (loads on the first real interaction) -->
<?php
	// Intaker counts every browser that loads its widget as a visit, so
	// loading it on page load let scrapers that drive a real Chrome use up
	// the firm's visit allowance (moudgilinjurylaw.com, 29 Nov 2026: ~6,350
	// proxy addresses in 30 minutes). The widget now loads on the first
	// trusted pointer, touch, wheel, key or click event, never in a
	// browser that reports itself automated (navigator.webdriver), and
	// at once when the bar's Chat button calls BSPEConnectLoadChat().
	// `scroll` is deliberately not a trigger: page scripts and scrapers
	// scroll programmatically to fire lazy-loading.
	//
	// The optimizer opt-out attributes still matter: NitroPack (and other
	// delay-JS optimizers) would otherwise hold this listener itself until
	// the first interaction, so the first interaction would only arm it.
?>
<script nitro-exclude nowprocket data-no-optimize="1" data-noptimize="1" data-no-defer="1">(function (w, d, odl) {
	(w.Intaker = w.Intaker || {}).odl = odl;
	var started = false;
	var events = ['pointerdown', 'mousemove', 'touchstart', 'keydown', 'wheel', 'click'];
	var opts = { capture: true, passive: true };
	function load() {
		if (started) { return; }
		started = true;
		for (var i = 0; i < events.length; i++) { w.removeEventListener(events[i], onUse, opts); }
		var f = d.getElementsByTagName('script')[0], j = d.createElement('script');
		j.async = true;
		j.src = 'https://intaker.azureedge.net/widget/chat.min.js';
		f.parentNode.insertBefore(j, f);
	}
	function onUse(e) {
		if (e && e.isTrusted === false) { return; }
		load();
	}
	w.BSPEConnectLoadChat = load;
	if (w.navigator && w.navigator.webdriver) { return; }
	for (var i = 0; i < events.length; i++) { w.addEventListener(events[i], onUse, opts); }
})(window, document, '<?php echo esc_js( $odl ); ?>');</script>
		<?php
	}

	/**
	 * Normalize an admin-entered phone string for use inside a tel: or
	 * sms: URI. Rules:
	 *
	 *   - Strip every non-digit character (parentheses, dashes, spaces…)
	 *   - Preserve a leading `+` only if the admin's input started with
	 *     one. So `(555) 123-4567` → `5551234567`, but
	 *     `+1 (555) 123-4567` → `+15551234567`.
	 *   - Accept either a 10-digit US-shape number (no plus) or a
	 *     plus-prefixed E.164 number (10-15 digits). Anything outside
	 *     those returns '' so the call/text button stays inert rather
	 *     than producing a broken tel: link.
	 */
	private static function normalize_phone_for_uri( string $value ): string {
		$value    = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$had_plus = ( '+' === $value[0] );
		$digits   = preg_replace( '/\D/', '', $value ) ?? '';
		if ( '' === $digits ) {
			return '';
		}
		if ( $had_plus ) {
			$len = strlen( $digits );
			return ( $len >= 10 && $len <= 15 ) ? '+' . $digits : '';
		}
		return ( strlen( $digits ) === 10 ) ? $digits : '';
	}

	/**
	 * Migrate pre-v2.1.4 icon settings (brand, ion-*, dripicons) to a
	 * supported library + name on the fly so existing client configs
	 * keep rendering after upgrade until the next save.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function migrate_icon_settings( string $library, string $icon, string $type ): array {
		$library = strtolower( trim( $library ) );
		$icon    = trim( $icon );

		// "none" stays as-is — no icon rendered.
		if ( 'none' === $library ) {
			return [ 'none', '' ];
		}

		if ( 'fa-solid' === $library || 'fa-regular' === $library ) {
			if ( '' === $icon ) {
				$icon = self::default_fa_icon_for_type( $type );
			}
			return [ $library, $icon ];
		}

		// Legacy library values — map to fa-solid + a sensible icon.
		$legacy_map = [
			'connect-1' => 'comments',
			'connect-2' => 'comment-dots',
			'connect-3' => 'message',
			'call-1'    => 'phone',
			'call-2'    => 'mobile',
			'call-3'    => 'phone-volume',
			'text-1'    => 'comment-dots',
			'text-2'    => 'comments',
			'text-3'    => 'message',
			'email-1'   => 'envelope',
			'email-2'   => 'envelope-open',
			'email-3'   => 'at',
		];

		if ( isset( $legacy_map[ $icon ] ) ) {
			return [ 'fa-solid', $legacy_map[ $icon ] ];
		}

		// Anything we can't map → button-type default.
		return [ 'fa-solid', self::default_fa_icon_for_type( $type ) ];
	}

	private static function default_fa_icon_for_type( string $type ): string {
		switch ( $type ) {
			case 'connect': return 'comments';
			case 'call':    return 'phone';
			case 'text':    return 'comment-dots';
			case 'email':   return 'envelope';
		}
		return 'phone';
	}

	private static function icon_url( string $icon_key, string $type ): string {
		$icon_key = preg_replace( '/[^a-z0-9-]/i', '', $icon_key ) ?? '';
		$path     = BSPE_CONNECT_DIR . 'public/assets/icons/' . $icon_key . '.svg';
		if ( file_exists( $path ) ) {
			return BSPE_CONNECT_URL . 'public/assets/icons/' . $icon_key . '.svg';
		}
		// Fallback to {type}-1.svg.
		$fallback = BSPE_CONNECT_DIR . 'public/assets/icons/' . $type . '-1.svg';
		if ( file_exists( $fallback ) ) {
			return BSPE_CONNECT_URL . 'public/assets/icons/' . $type . '-1.svg';
		}
		return '';
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function resolve_bubble_data(): array {
		$bubble    = Settings::get( 'welcome_bubble', [] );
		$bubble    = is_array( $bubble ) ? $bubble : [];
		$firm_name = (string) Settings::get( 'design.firm_name', '' );
		if ( '' === $firm_name ) {
			$firm_name = (string) get_bloginfo( 'name' );
		}

		$heading = (string) ( $bubble['heading'] ?? '' );
		$message = (string) ( $bubble['message'] ?? '' );

		// Apply template variables. Kept narrow so server never reflects user input.
		$replacements = [
			'{firm_name}' => $firm_name,
			'{site_name}' => (string) get_bloginfo( 'name' ),
		];
		$heading = strtr( $heading, $replacements );
		$message = strtr( $message, $replacements );

		$avatar_url = '';
		if ( ! empty( $bubble['show_avatar'] ) && ! empty( $bubble['avatar_id'] ) ) {
			$avatar_url = (string) wp_get_attachment_image_url( (int) $bubble['avatar_id'], 'thumbnail' );
		}

		return [
			'heading'    => $heading,
			'message'    => $message,
			'avatar_url' => $avatar_url,
		];
	}

	/**
	 * Returns a percentage (e.g. "12.5%") for the bubble triangle pointer
	 * based on Connect's index in the enabled-buttons list.
	 *
	 * @param array<int, array<string,mixed>> $buttons
	 */
	private static function compute_pointer_position( array $buttons ): string {
		$count   = max( 1, count( $buttons ) );
		$index   = -1;
		foreach ( $buttons as $i => $b ) {
			if ( ( $b['key'] ?? '' ) === 'connect' ) {
				$index = $i;
				break;
			}
		}
		if ( $index < 0 ) {
			return '50%'; // Connect not enabled — pointer hidden via template.
		}
		$pos = ( $index + 0.5 ) / $count * 100;
		return rtrim( rtrim( number_format( $pos, 2, '.', '' ), '0' ), '.' ) . '%';
	}
}
