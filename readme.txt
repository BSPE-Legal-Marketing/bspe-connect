=== BSPE Connect ===
Contributors: bspelegalmarketing
Tags: contact, lead-capture, mobile, law-firm
Requires at least: 6.0
Tested up to: 6.6
Requires PHP: 8.0
Stable tag: 3.10.6
License: Proprietary

Mobile contact bar with lead capture for BSPE Legal Marketing client sites.

== Description ==

BSPE Connect adds a bottom-fixed contact bar to mobile visitors with up to
four configurable buttons (Connect, Call, Text, Email), an optional welcome
bubble, and a built-in lead capture form. Submissions are stored in the
WordPress database and emailed to the firm.

Configured under the **BSPE Connect** admin menu.

== Installation ==

1. Download the latest release zip from the BSPE Legal Marketing GitHub
   Releases page (or receive it from BSPE).
2. Install via **Plugins → Add New → Upload Plugin** in WordPress.
3. Activate from the Plugins screen.
4. Configure under the new **BSPE Connect** admin menu.

Updates appear in WordPress as standard "Update available" notices — click
**Update** to install. Every update is verified before installation.

== Frequently Asked Questions ==

= Where do form submissions go? =

Submissions are emailed to the address configured under **Form → Mail
delivery**, and also kept inside WordPress so you can browse them under
the **Submissions** tab in the BSPE Connect admin menu.

= How do I update the plugin? =

When BSPE publishes a new version, WordPress shows an "Update available"
notice on your Plugins page. Click **Update** to install.

= How do I contact support? =

Reach out to BSPE Legal Marketing through your usual channel.

== Changelog ==

= 3.10.6 = Optional per-site GA4 lead tracking. A new General, Site utilities switch (off by default) sends one generate_lead event with form_id bspe_connect after each successful BSPE Connect form submission, using the site's existing gtag.

= 3.10.5 = Lead emails can carry one "Likely source: <source> - page <landing URL>" line under "Submitted from", and the lead is counted by source. It appears only on sites where the BSPE Connector (0.63.0+) has lead source switched on, a switch only BSPE controls; everywhere else the email is unchanged. Nothing new is stored by this plugin.

= 3.10.4 = BT Law annual salary fields reject amounts below 1,000 in the browser and on the server.

= 3.10.3 = One "real answers" rule everywhere. Custom forms again refuse text that is only zeros ("0", "000") or one repeated character ("aaa", "111"), names without a letter and messages without a letter, which 3.10.2 had started to accept; the standard form and Elementor forms now also refuse the placeholder words "x" and "n/a". Browser and server apply the same checks.

= 3.10.2 = Custom forms refuse placeholder answers such as '.', '-', 'x', 'n/a' in required fields and 0 / $0.00 in required number fields; browser and server use the same rules.

= 3.10.1 = Updates that refused to install ("could not determine release version") now go through. The update check offers only real releases with their bspe-connect.zip package: when GitHub's API is rate-limited (the limit is shared by every site on a server) it no longer falls back to the newest tag's source zip, which the checksum gate had to refuse. Sites with a GitHub token configured can now update too: the API download link has no version in it, so the version is read from the update offer and the zip is still checked against that release's published SHA-256. A source-zip offer now says what to do (Check for updates, then try again).

= 3.10.0 = Real answers only. The lead form (standard and custom) now refuses placeholder answers: text that has no letter or digit (".", "-", "..."), only zeros ("0"), or one character repeated ("xxx", "1111"); names and long text without a letter; amounts of 0 or less in number fields that set no minimum (so a $0 salary is refused; set Min 0 to allow 0); and fake phones (one repeated digit, a counting run like 1234567890, and US numbers whose area code or exchange starts with 0 or 1). The visitor sees the message under the field on that step, and the server checks again. New site utility, on by default: "Real answers in Elementor forms" applies the same rules to Elementor Pro forms before Elementor emails the lead or sends it to Zapier. Phone numbers there must have 7-15 digits.

= 3.9.2 = Intaker now loads on the visitor's first real interaction (pointer, touch, mouse wheel, key or click) instead of on page load, and never in a browser that reports itself automated. Intaker counts every browser that loads its widget as a visit, so scrapers driving a real Chrome were using up the firm's visit allowance. The bar's Chat button starts the download itself if it is pressed first, and keeps polling for the launcher as before. Scrolling alone does not load it, because page scripts and scrapers scroll programmatically.

= 3.9.1 = Fix: after a successful submission the emptied form stayed visible above the "Thanks" message (standard and custom forms). The form's own #bspe-connect display rule (added in 3.2.3) outranked the class-only success rule; the success rules now carry the same prefix.

= 3.9.0 = Custom multi-step lead form. Form tab, new "Form layout": Standard (the five fixed fields, unchanged) or Custom multi-step, built from steps of fields (text, email, phone, number, long text, dropdown, single / multiple choice, consent checkbox, date, hidden value) with required, half width, placeholder, help text, options and a "maps to" role that keeps Name / Phone / Email / Message filled. "Import fields" copies an Elementor Pro form from the site, global widgets included (keys, options, steps). The bar's form then shows a progress bar and Back / Next with per-step validation; the server re-validates against the saved schema. Submissions store every answer (new fields_json column, shown in the Submissions detail and the CSV "Form answers" column) and the email lists them in form order. The webhook also sends first_name, last_name, phone_e164 (+1…), phone_formatted, form_mode, summary and every custom field under its key; existing keys are unchanged. Every form change purges the page cache (NitroPack, LiteSpeed, WP Rocket, W3TC, WP Super Cache, SiteGround), and a submission from a page cached before the change is answered with "please refresh" instead of being lost. The phone mask now drops a pasted/autofilled +1 instead of cutting the last digit. New management REST API (bspe-connect/v1/manage/* for admins, and bspe-agent/v1/bspe-connect/* signed by the BSPE Fleet connector): status, read / update the form with dry runs and optimistic locking, list + import Elementor forms, revisions with restore (layout only by default; every change keeps the previous version), send a test lead to the webhook, and read / patch any settings section through the same sanitizers as the admin tabs. Custom form strings are registered for WPML String Translation.

= 3.8.2 = Hide Intaker's floating contact widget (the blue "Text us" button, plus its Call / WhatsApp / Messenger buttons, bottom-left) on every screen size, not only on mobile, whenever "Hide Intaker's Call us" is on (the default).
= 3.8.1 = Intaker on mobile: the collapsed launcher (face + "How can I help you?" bubble) now always sits above the bar (the configured distance or bar height + 10px, whichever is higher) instead of hanging over it; Intaker's floating bottom-left contact widget (Text us / Call us) is hidden on mobile, since the bar already has Call and Text; the open video preview is no longer lifted (its top was cut off); and the full-screen chat fills the whole screen height (Intaker sized its iframe in pixels, leaving a white band above the video). These rules now apply whenever the bar shows and the site is not on the Custom chat provider, so Intaker loaded by the theme or GTM is handled too.
= 3.8.0 = New Privacy tab: a small, non-blocking privacy notice and opt-out. Three profiles: US opt-out (tracking runs from the first page; OK / Opt out), US + California (adds Do Not Sell or Share wording and the California opt-out icon) and Strict opt-in (nothing that tracks runs before Accept). An inline guard printed first in <head> holds Clarity, CallRail, Meta Pixel and direct gtag.js after an opt-out, with Global Privacy Control, or before Accept in Strict (Consent Mode v2 + Clarity consent API, scripts rewritten to text/plain), while GTM keeps loading. The notice shows after 20 s of visible time across pages, once per session until the visitor chooses, never over an open chat, menu or popup; the choice is kept 12 months. Clarity masks every form, input and chat widget, Meta Pixel's automatic events are off, and the Pixel can be held on form pages. A "Your Privacy Choices" link (auto, #privacy-choices, or [bspe_privacy_choices]) reopens the choice. All decisions are made in the browser so NitroPack / LiteSpeed caches stay valid. Off by default. Also: the bar now hides while Intaker's chat panel (video preview or full chat) is open, so it no longer covers the panel's answer chips, input row and Send button.
= 3.7.3 = The form modal title ("Send us an email" / "Send us a text") is now a <p>, not an <h2>, so it stays out of the page's heading outline for SEO. Styling is unchanged: the rule is class-based with a #bspe-connect prefix, so it renders identically and theme paragraph styles cannot touch it (and it cannot affect other paragraphs). aria-labelledby still points at the same element, so the dialog keeps its accessible name. This was the only H tag in the plugin's frontend output.
= 3.7.2 = Remove the WPML schema stripper (added 3.7.0, narrowed 3.7.1): SEOPress manual schemas turned out not to leak onto translated pages on these sites, so per-language schemas are simply managed in SEOPress on each translation and the feature is unnecessary. Functionally identical to 3.6.8. Leftover stripper settings in the stored option are ignored. The WPML Skip-language check and admin-wide notice (3.6.7/3.6.8) remain.
= 3.7.1 = Schema stripper made surgical: acts only on configured languages (new "Strip on languages" field, default es; the site's default language is never stripped) and removes only UNMARKED application/ld+json blocks (script tags with no id/class attribute, which is how SEOPress prints Manual schemas including the Custom type). Schema tagged by its generator, like a theme's website-schema block, is kept. Verified against the live site markup: 3 JSON-LD blocks before, only the tagged website-schema after.
= 3.7.0 = New Site utility: "Strip schema on translated pages (WPML)". SEOPress custom schemas are authored once in the default language, so WPML serves the same English JSON-LD on every translated page. When on, wp_head is buffered on non-default-language pages and every application/ld+json block is removed (hardened buffer unwinding, default language read from WPML instead of hardcoding 'en'). A "Pages allowed to keep schema" ID list exempts translated pages that have their own correct schema. Warnings: an admin-wide notice when WPML is active and the stripper is off, a notice on the edit screen of any translated page whose schema will be stripped (with the ID to allow), and the same note injected into the SEOPress Schemas panel itself. Off by default; license-gated.
= 3.6.8 = The WPML "Skip language is off" notice is now shown on every wp-admin page (yellow warning, like the license notice) instead of only on the plugin's own pages, so it gets seen and fixed. It disappears as soon as Skip language is turned on in WPML.
= 3.6.7 = Replace the 3.6.6 hide-untranslated-languages filter with a read-only WPML check: WPML ships this natively ("Skip language" under WPML, Languages, Language switcher options), so the toggle and filter are removed. The Site utilities card now shows whether Skip language is on or off, and flags published WPML duplicates: WPML counts a duplicate as a translation, so duplicated pages keep their languages visible even with Skip on, which is the usual reason the option seems broken. The admin notice now points at WPML's own setting when Skip is off.
= 3.6.6 = New Site utility: "Hide untranslated languages (WPML)". When on, the WPML language switcher drops languages the current page has no published translation in (missing, draft, or automatic-duplicate translations), so visitors never land on untranslated copies or 404s. Archives, search and the 404 page are untouched, and the current language is never removed. Off by default; when WPML is detected and the toggle is off, an info notice on the plugin pages suggests enabling it. Licensed-gated like the other utilities.
= 3.6.5 = Fix the Chat button doing nothing on phones (iOS Safari): delay-JS optimizers (NitroPack) hold every script until the first user interaction — on a phone that first interaction is the Chat tap itself, so the provider only started loading then and the old 2.5s retry gave up before its launcher mounted. The printed Intaker snippet now carries the optimizer opt-out attributes, the launcher retry polls for ~15s, hidden launchers (e.g. the hidden green Call button sharing .widget-button) are skipped, and the synthetic click now fires the full pointerdown/mousedown/up/click sequence for widgets that bind pointer events.
= 3.6.4 = WPML / Polylang compatibility: new wpml-config.xml registers all settings-stored frontend strings (button labels, welcome bubble heading/message, chat button label, form headings/subheadings/submit/success message, mail subject/from name, firm name) as translatable admin texts in WPML String Translation. Template strings were already gettext ('bspe-connect' domain); the two hardcoded JS form-error strings are now localized too.
= 3.6.3 = Exclude the bar's CSS/JS from page optimizers and harden the anti-flash guard. The plugin now stamps opt-out attributes (nitro-exclude, nowprocket, data-no-optimize, data-noptimize, data-no-defer) on its own asset tags so NitroPack / WP Rocket / LiteSpeed / Autoptimize leave them alone. The bar div also ships with the `hidden` attribute (restored by the stylesheet, stripped by JS once the sheet is proven live), so even a partial critical-CSS extraction can never flash unstyled markup or reserve phantom footer padding.
= 3.6.2 = Actually hide Intaker's green "CALL US" button: it is the compact contact widget `<button id="icw--call--button">` inside `#icw--call--content`, which Intaker appends directly to <body> as a sibling of #icw — an ID (not a class) and outside the container we were hiding. Both the hide-call rule and the menu-yield rule now target it. Also fix the unstyled flash of the bar on page load under CSS-deferring optimizers (NitroPack): inline visibility guard in wp_head + higher-specificity reveal in the stylesheet.
= 3.6.1 = Fix menu-yield getting stuck: Elementor adds a `dialog-lightbox-body` class to the page on the first popup open and never removes it, so the bar + widgets stayed hidden after the menu closed. Detection now keys off only transient signals (scroll-lock class + the actually-visible modal), so everything reappears when the menu closes.
= 3.6.0 = Yield to the site's mobile menu: when the hamburger menu is open, the bar and the third-party chat (Intaker) + accessibility (UserWay) launchers are hidden so they no longer float on top of the full-screen menu. Theme-agnostic detection covers both nav-toggle menus (Elementor nav, aria-expanded/active toggles) and popup/off-canvas menus (Elementor popups, Popup Maker, scroll-lock body classes, full-screen fixed overlays).
= 3.5.9 = Fix Intaker "Call us" hide — target the button by ID (icw--multiContact-call) + the standalone call launcher; the class selector never matched.
= 3.5.8 = Hide Intaker's "Call us" on all viewports with a wider selector.
= 3.5.7 = Chat close now clears Intaker's page-dim blur reliably; new toggle hides Intaker's redundant floating "Call us" button (on by default).
= 3.5.6 = Intaker launcher default distance from bottom set to 36px.
= 3.5.5 = Chat button now toggles the chat open/closed (closing clears the page-dim backdrop); our launcher position/size no longer distorts the open Intaker chat panel.
= 3.5.4 = Intaker launcher position is now a direct distance-from-bottom (defaults to the corner, level with the accessibility icon); welcome bubble reliably sits above the UserWay icon (max z-index + pinned last in the DOM).
= 3.5.3 = Bar + welcome bubble now sit above third-party chat / accessibility widgets (raised the stacking order), so the welcome message is never buried.
= 3.5.2 = Intaker launcher position controls — nudge the floating chat launcher up above the bar and shrink it (Chat tab), so it stops overlapping the bar on mobile.
= 3.5.1 = Chat button now uses the same visual icon-library picker as the other buttons; Account ID placeholder relabeled "client id".
= 3.5.0 = New Chat feature — load Intaker or a custom chat provider, with an optional Chat button on the bar that opens it. Also fixes a double-unslash that could mangle backslashes in the In-Post Widget shortcode.
= 3.4.3 = Footer clearance gap set to 0 — footer sits flush above the bar, no gap.
= 3.4.2 = Footer clearance now measured precisely in JS (snug 5px gap) instead of an oversized estimate — removes the empty band above the bar.
= 3.4.1 = Webhook: removed the optional signing secret — just toggle + URL now.
= 3.4.0 = Form webhook — POST each submission as JSON to a CRM / Zapier / Make endpoint, with optional HMAC signing. On/off toggle.
= 3.3.3 = In-Post Widget: target Google Map embeds specifically (ignore YouTube/other iframes above the first heading).
= 3.3.2 = In-Post Widget: paragraph fallback when the post has no headings — after paragraph N (default 1).
= 3.3.1 = In-Post Widget: smarter placement (before first heading, or before iframe if one sits above); posts-only hardcoded; margin setting.
= 3.3.0 = New "In-Post Widget" tab — inject any shortcode after the Nth paragraph of post / page content.
= 3.2.4 = Hover flyout in the WP admin sidebar with quick-jump links to every plugin tab.
= 3.2.3 = Fix Elementor (and other page builders) injecting margins into the bubble / modal text.
= 3.2.2 = Loading spinner on the Save button while the AJAX save is in flight.
= 3.2.1 = Gate Site utilities (QR, external links, REST users hide) on the license.
= 3.2.0 = AJAX settings save — no more page reload when clicking Save.
= 3.1.5 = Defaults: Connect weight 600 + simpler mail subject/from; mobile breakpoint step 1; body padding so bar doesn't cover footer.
= 3.1.4 = QR: drop loading="lazy" to avoid conflicts with image-optimization plugins.
= 3.1.3 = QR: use quickchart.io image (rock-solid scanning); keep anchor + size + max-width settings.
= 3.1.2 = Phone tel:/sms: digits-only; QR larger quiet zone + hover/click link.
= 3.1.1 = QR code: fix format-info placement (codes weren't scanning); align left.
= 3.1.0 = Site utilities (page QR codes, external links in new tab, hide REST users).
= 3.0.3 = License tab header description softened.
= 3.0.2 = License tab moved to last position in the sidebar.
= 3.0.1 = License server URL locked to production endpoint.
= 3.0.0 = License activation required. New License tab; plugin is dormant until activated.
= 2.4.3 = Documentation trimmed.
= 2.4.2 = Reset all settings to defaults (typed confirm).
= 2.4.1 = Manual submission delete (per-row + delete-all).
= 2.4.0 = Submissions retention setting.
= 2.3.1 = Color palette mapping: inline color chips.
= 2.3.0 = Color palette presets (plugin defaults + website palette mapping).
= 2.2.x = Bug fixes, mobile improvements, security hardening.
= 2.1.x = Bar styling and form-handling improvements.
= 2.0.0 = First stable release.
