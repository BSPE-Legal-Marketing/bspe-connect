<?php
/**
 * Bare-PHP tests for the 3.9.0 custom form. Run: php tests/php/run.php
 */
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/connect-stubs.php';
$root = dirname( __DIR__, 2 );
require $root . '/includes/class-settings.php';
require $root . '/includes/class-real-value.php';
require $root . '/includes/class-text-validation.php';
require $root . '/includes/class-custom-form.php';
require $root . '/includes/class-cache-purge.php';
require $root . '/includes/class-elementor-import.php';
require $root . '/includes/class-elementor-validation.php';
require $root . '/includes/class-form-handler.php';
define( 'BSPE_CONNECT_BASENAME', 'bspe-connect-main/bspe-connect.php' );
require $root . '/includes/class-updater.php';
require $root . '/includes/class-webhook.php';
require $root . '/includes/class-submissions.php';
require $root . '/includes/class-form-api.php';
require $root . '/admin/class-settings-saver.php';
require __DIR__ . '/fixtures.php';

use BSPE\Connect\Custom_Form;
use BSPE\Connect\Elementor_Import;
use BSPE\Connect\Form_Handler;
use BSPE\Connect\Submissions;
use BSPE\Connect\Webhook;
use BSPE\Connect\Form_Api;
use BSPE\Connect\Settings;
use BSPE\Connect\Admin\Settings_Saver;

$fails = 0; $passes = 0;
function check( $cond, $label ) { global $fails, $passes; if ( $cond ) { $passes++; } else { $fails++; echo "FAIL: $label\n"; } }
function eq( $a, $b, $label ) { check( $a === $b, $label . ' — got ' . var_export( $a, true ) . ', want ' . var_export( $b, true ) ); }

/* ---------- Elementor import (global widget on page 97 → template 8355) */
$conv = Elementor_Import::convert( 97, 'bdb0bf3' );
check( is_array( $conv ), 'convert returns array' );
eq( count( $conv['steps'] ), 3, 'three steps' );
eq( array_column( $conv['steps'][0]['fields'], 'key' ), [ 'fname', 'lname', 'phone', 'email' ], 'step 1 keys (honeypots skipped)' );
eq( array_column( $conv['steps'][1]['fields'], 'key' ), [ 'city', 'state', 'employer_name', 'employer_city' ], 'step 2 keys' );
eq( array_column( $conv['steps'][2]['fields'], 'key' ), [ 'salary', 'still_employed', 'spanish', 'situation' ], 'step 3 keys' );
eq( $conv['steps'][2]['fields'][0]['type'], 'number', 'salary is number (template wins over stale stub copy)' );
eq( $conv['steps'][2]['fields'][0]['label'], 'Annual Salary', 'salary label from template' );
eq( $conv['steps'][2]['fields'][1]['placeholder'], 'Still Employed', 'select placeholder from empty option, not the stale "Anual Salary"' );
eq( $conv['steps'][1]['fields'][1]['placeholder'], 'Your location - State', 'state placeholder' );
eq( $conv['steps'][0]['title'], '', 'step title empty with step_type none' );
eq( $conv['back_label'], 'Back', 'back label from step previous_button BACK' );
eq( $conv['submit_label'], 'Submit', 'SUBMIT → Submit' );
eq( $conv['source']['form_id'], 'bdb0bf3', 'form id kept from stub' );
eq( $conv['source']['template_id'], 8355, 'template id recorded' );
check( in_array( 'subject (honeypot)', $conv['_skipped'], true ), 'honeypot reported as skipped' );

$conv2 = Elementor_Import::convert( 8355 );
eq( count( $conv2['steps'] ), 3, 'template post converts directly' );
check( is_wp_error( Elementor_Import::convert( 97, 'nope' ) ), 'unknown form id → WP_Error' );

/* ---------- normalize */
unset( $conv['_skipped'] );
$n = Custom_Form::normalize( $conv );
eq( $n['errors'], [], 'imported form normalizes without errors' );
$cfg = $n['config'];
$state = $cfg['steps'][1]['fields'][1];
eq( count( $state['options'] ), 50, '50 state options (placeholder line dropped; note AZ is missing on the site too)' );
eq( $state['options'][0], [ 'value' => 'AL', 'label' => 'AL' ], 'first state option' );
$roles = Custom_Form::effective_roles( $cfg );
eq( $roles, [ 'first_name' => 'fname', 'last_name' => 'lname', 'message' => 'situation', 'phone' => 'phone', 'email' => 'email' ], 'roles inferred' );

$bad = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [
	[ 'key' => 'a', 'type' => 'text', 'label' => 'A' ],
	[ 'key' => 'a', 'type' => 'text', 'label' => 'A again' ],
	[ 'key' => 'b', 'type' => 'banana', 'label' => 'B' ],
	[ 'key' => 'c', 'type' => 'text', 'label' => 'C', 'role' => 'phone' ],
	[ 'key' => '9x', 'type' => 'text', 'label' => 'D' ],
	[ 'key' => 'e', 'type' => 'select', 'label' => 'E', 'options' => [] ],
] ] ] ] );
eq( count( $bad['errors'] ), 5, 'five schema errors (dup key, bad type, wrong role type, bad key, no options): ' . implode( ' | ', $bad['errors'] ) );

$derived = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [ [ 'type' => 'text', 'label' => 'Your City!' ], [ 'type' => 'radio', 'label' => 'Pick', 'options' => "One|1\nTwo|2\n|\nTwo|2" ] ] ] ] ] );
eq( $derived['config']['steps'][0]['fields'][0]['key'], 'your_city', 'key derived from label' );
eq( $derived['config']['steps'][0]['fields'][1]['options'], [ [ 'value' => '1', 'label' => 'One' ], [ 'value' => '2', 'label' => 'Two' ] ], 'options parsed + deduped' );
check( count( $derived['warnings'] ) >= 2, 'warnings for derived key + no phone/email' );

/* ---------- required real answers, minlength and number constraints */
$rules = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [
	[ 'key' => 'name', 'type' => 'text', 'required' => true ],
	[ 'key' => 'story', 'type' => 'textarea', 'required' => true, 'minlength' => 4 ],
	[ 'key' => 'optional', 'type' => 'text' ],
	[ 'key' => 'salary', 'type' => 'number', 'required' => true, 'min' => 1, 'max' => 100000, 'step' => 1 ],
] ] ] ] );
eq( $rules['errors'], [], 'rules schema valid' );
$rule_cfg = $rules['config'];
$base = [ 'name' => 'Al', 'story' => 'José', 'optional' => '', 'salary' => '45000' ];
eq( Custom_Form::collect( $base, $rule_cfg )['errors'], [], 'valid answers and optional empty accepted' );
foreach ( [ '.', '-', 'X' ] as $bad_answer ) {
	$result = Custom_Form::collect( array_merge( $base, [ 'name' => $bad_answer ] ), $rule_cfg );
	eq( $result['errors']['name'] ?? '', 'Please enter a real answer, not a placeholder.', 'same placeholder policy for role-tagged names: ' . $bad_answer );
}
foreach ( [ 'Al', 'José', 'J', '李' ] as $name ) {
	check( ! isset( Custom_Form::collect( array_merge( $base, [ 'name' => $name ] ), $rule_cfg )['errors']['name'] ), 'unlisted answer accepted: ' . $name );
}
check( isset( Custom_Form::collect( array_merge( $base, [ 'story' => '.' ] ), $rule_cfg )['errors']['story'] ), 'textarea placeholder rejected' );
check( isset( Custom_Form::collect( array_merge( $base, [ 'name' => '0' ] ), $rule_cfg )['errors']['name'] ), 'a name of only 0 is refused (3.10.3)' );
check( isset( Custom_Form::collect( array_merge( $base, [ 'story' => 'abc' ] ), $rule_cfg )['errors']['story'] ), 'textarea minlength enforced' );
foreach ( [ '0', '100001', '1.5' ] as $number ) {
	check( isset( Custom_Form::collect( array_merge( $base, [ 'salary' => $number ] ), $rule_cfg )['errors']['salary'] ), 'number constraint rejected: ' . $number );
}
foreach ( [ 0, 501, '1.5' ] as $length ) {
	$invalid = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [ [ 'key' => 'a', 'type' => 'text', 'minlength' => $length ] ] ] ] ] );
	check( ! empty( $invalid['errors'] ), 'invalid minlength rejected' );
}

/* ---------- collect */
$bt_salary = $cfg['steps'][2]['fields'][0];
check( $bt_salary['required'] && null === $bt_salary['min'], 'BT fixture salary is required and has no minimum' );
foreach ( [ '', '0', '$0.00' ] as $zero ) {
	check( isset( Custom_Form::collect( [ 'salary' => $zero ], $cfg )['errors']['salary'] ), 'BT fixture refuses salary ' . $zero );
}
foreach ( [ true, false ] as $required ) {
	foreach ( [ null, 0, 1, -1 ] as $min ) {
		$number_cfg = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [
			[ 'key' => 'amount', 'type' => 'number', 'required' => $required, 'min' => $min ],
		] ] ] ] )['config'];
		foreach ( [ '0', '$0.00' ] as $zero ) {
			eq( empty( Custom_Form::collect( [ 'amount' => $zero ], $number_cfg )['errors'] ), 0 === $min, 'only explicit min zero permits zero when filled' );
		}
		foreach ( [ '', " \t\u{00A0}" ] as $blank ) {
			eq( empty( Custom_Form::collect( [ 'amount' => $blank ], $number_cfg )['errors'] ), ! $required, 'only optional numbers can be blank' );
		}
		foreach ( [ 'abc', '12abc', '$', '.', '--', '1e2' ] as $invalid ) {
			check( isset( Custom_Form::collect( [ 'amount' => $invalid ], $number_cfg )['errors']['amount'] ), 'nonempty malformed number rejected: ' . $invalid );
		}
		eq( Custom_Form::collect( [ 'amount' => '$1,234.50' ], $number_cfg )['errors'], [], 'formatted currency still accepted' );
	}
}
// The browser suite runs these exact same cases against validateWrap().
$text_cases = json_decode( file_get_contents( $root . '/tests/fixtures/text-validation.json' ), true, 512, JSON_THROW_ON_ERROR );
foreach ( $text_cases as $case ) {
	$field = [ 'key' => 'answer', 'type' => $case['type'], 'required' => $case['required'] ];
	if ( isset( $case['maxlength'] ) ) {
		$field['maxlength'] = $case['maxlength'];
	}
	$text_cfg = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [ $field ] ] ] ] )['config'];
	$result   = Custom_Form::collect( [ 'answer' => $case['input'] ], $text_cfg );
	$label    = wp_json_encode( $case );
	eq( empty( $result['errors'] ), $case['accept'], 'shared text validation case ' . $label );
	if ( array_key_exists( 'stored', $case ) ) {
		eq( $result['values']['answer'], $case['stored'], 'shared stored text case ' . $label );
	}
}
$good = [
	'fname' => ' John ', 'lname' => 'Smith', 'phone' => '+1 (305) 555-0199', 'email' => 'john@example.com',
	'city' => 'Austin', 'state' => 'TX', 'employer_name' => 'Acme', 'employer_city' => 'Dallas',
	'salary' => '$65,000', 'still_employed' => 'No', 'spanish' => 'Yes', 'situation' => "Fired after\ncomplaining.",
	'evil' => 'ignored',
];
$c = Custom_Form::collect( $good, $cfg );
eq( $c['errors'], [], 'valid submission has no errors' );
eq( $c['values']['phone'], '3055550199', 'phone normalized, leading 1 dropped' );
eq( $c['values']['salary'], '65000', 'salary stripped to digits' );
check( ! isset( $c['values']['evil'] ), 'unknown keys ignored' );
eq( $c['core']['name'], 'John Smith', 'core name from first+last' );
eq( $c['core']['message'], "Fired after\ncomplaining.", 'message role → situation' );

$c2 = Custom_Form::collect( [ 'fname' => 'J', 'phone' => '555', 'email' => 'nope', 'state' => 'ZZ', 'salary' => 'abc' ], $cfg );
eq( $c2['errors']['phone'] ?? '', 'Please enter a 10-digit US phone number.', 'short phone rejected' );
eq( $c2['errors']['email'] ?? '', 'Please enter a valid email address.', 'bad email rejected' );
eq( $c2['errors']['state'] ?? '', 'Please choose one of the options.', 'state outside options rejected' );
eq( $c2['errors']['lname'] ?? '', 'This field is required.', 'missing required text' );
eq( $c2['errors']['still_employed'] ?? '', 'Please make a selection.', 'missing required select' );
check( isset( $c2['errors']['salary'] ), 'non-numeric salary rejected' );

$hidden_cfg = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [ [ 'key' => 'src', 'type' => 'hidden', 'default' => 'bar' ], [ 'key' => 'ok', 'type' => 'checkbox', 'label' => 'I agree to the <a href="/privacy">policy</a><script>x</script>', 'required' => true ] ] ] ] ] )['config'];
$h = Custom_Form::collect( [ 'src' => 'tampered' ], $hidden_cfg );
eq( $h['values']['src'], 'bar', 'hidden field ignores browser value' );
eq( $h['errors']['ok'] ?? '', 'Please check this box to continue.', 'required checkbox' );
check( false === strpos( $hidden_cfg['steps'][0]['fields'][1]['label'], '<script' ) && false !== strpos( $hidden_cfg['steps'][0]['fields'][1]['label'], '<a href' ), 'checkbox label keeps link, drops script' );

/* ---------- webhook payload */
$p = Webhook::build_payload( $c['core'], $c['values'], $c['rows'], [ 'form_mode' => 'custom', 'source' => 'email', 'page_url' => 'https://btattorneys.test/', 'submission_id' => 7 ] );
eq( $p['phone_e164'], '+13055550199', 'phone_e164' );
eq( $p['phone_formatted'], '(305) 555-0199', 'phone_formatted' );
eq( $p['first_name'], 'John', 'first_name' );
eq( $p['state'], 'TX', 'custom key top level' );
check( ! isset( $p['field_phone'] ) && '3055550199' === $p['phone'], 'custom "phone" that fills the core phone is not duplicated' );
$p2 = Webhook::build_payload( [ 'name' => 'A', 'phone' => '5551234567' ], [ 'name' => 'Different' ], [], [] );
eq( $p2['field_name'] ?? null, 'Different', 'colliding key with a different value kept as field_<key>' );
check( ! in_array( 'field_phone', Webhook::payload_keys( $cfg ), true ) && in_array( 'employer_city', Webhook::payload_keys( $cfg ), true ), 'payload_keys lists custom keys without duplicates' );
check( false !== strpos( $p['summary'], 'Annual Salary: 65000' ), 'summary has labelled lines' );
$std = Webhook::build_payload( [ 'name' => 'Mary Ann Lee', 'phone' => '5551112222', 'email' => 'm@x.com', 'message' => 'hi', 'contact_pref' => '' ], [], [], [ 'source' => 'text' ] );
eq( [ $std['first_name'], $std['last_name'], $std['form_mode'] ], [ 'Mary', 'Ann Lee', 'standard' ], 'standard payload splits name' );
foreach ( [ 'event', 'source', 'submitted_at', 'name', 'phone', 'email', 'message', 'contact_pref', 'page_url', 'site_name', 'firm_name', 'submission_id' ] as $k ) {
	check( array_key_exists( $k, $std ), "standard payload keeps legacy key $k" );
}

/* ---------- API: update form, dry run, conflict, revisions, restore */
$GLOBALS['t_options']['bspe_connect_settings'] = Settings::defaults();
$req = new WP_REST_Request( [ 'mode' => 'custom', 'custom' => $conv, 'dry_run' => true ] );
$r = Form_Api::route_update_form( $req );
check( $r instanceof WP_REST_Response && true === $r->data['dry_run'] && false === $r->data['applied'], 'dry run does not apply' );
eq( Settings::get( 'form.mode' ), 'standard', 'dry run left mode alone' );
$rev = $r->data['form']['revision'];

$r = Form_Api::route_update_form( new WP_REST_Request( [ 'mode' => 'custom', 'custom' => $conv, 'actor' => [ 'app' => 'fleet', 'name' => 'Claude' ], 'webhook' => [ 'url' => 'https://hooks.zapier.com/hooks/catch/1/abc/', 'enabled' => true ] ] ) );
check( $r instanceof WP_REST_Response && $r->data['applied'], 'apply works' );
eq( Settings::get( 'form.mode' ), 'custom', 'mode saved' );
check( Custom_Form::is_active(), 'custom form active' );
check( in_array( 'mode: standard → custom', $r->data['changes'], true ), 'change list names the mode switch' );
eq( count( Form_Api::revisions() ), 1, 'one revision recorded' );

$r = Form_Api::route_update_form( new WP_REST_Request( [ 'mode' => 'standard', 'if_revision' => 'stale000' ] ) );
check( is_wp_error( $r ) && 409 === $r->get_error_data()['status'], 'stale if_revision → 409' );

$r = Form_Api::route_update_form( new WP_REST_Request( [ 'custom' => [ 'steps' => [ [ 'fields' => [ [ 'key' => 'x', 'type' => 'nope' ] ] ] ] ] ] ) );
check( is_wp_error( $r ) && 'bspe_connect_invalid_form' === $r->get_error_code(), 'invalid schema refused' );
eq( count( Custom_Form::all_fields( Custom_Form::config() ) ), 12, 'refused write left the form intact' );

$t = Form_Api::route_test_webhook( new WP_REST_Request( [] ) );
check( $t->data['delivered'] && true === $t->data['payload']['test'], 'test webhook sends a test payload' );
eq( $t->data['payload']['state'], 'AL', 'sample payload uses first option' );
eq( end( $GLOBALS['t_http'] )[0], 'https://hooks.zapier.com/hooks/catch/1/abc/', 'test webhook posted to the configured URL' );

$revs = Form_Api::route_list_revisions( new WP_REST_Request( [] ) )->data['revisions'];
$r = Form_Api::route_restore( new WP_REST_Request( [ 'revision_id' => $revs[0]['id'] ] ) );
check( $r instanceof WP_REST_Response && $r->data['applied'], 'restore applied' );
eq( Settings::get( 'form.mode' ), 'standard', 'restore brought back standard mode' );
eq( count( Form_Api::revisions() ), 2, 'restore itself is revisioned' );

/* ---------- API: settings patch through the tab sanitizers */
$before = Settings::all();
eq( $before['utilities']['ga4_generate_lead'], false, 'GA4 generate_lead defaults off' );
$r = Form_Api::route_patch_settings( new WP_REST_Request( [ 'patch' => [ 'utilities' => [ 'ga4_generate_lead' => true ] ], 'dry_run' => true ] ) );
check( $r instanceof WP_REST_Response && true === $r->data['dry_run'] && false === $r->data['applied'], 'GA4 setting dry run does not apply' );
eq( Settings::get( 'utilities.ga4_generate_lead' ), false, 'GA4 setting stays off after dry run' );
$r = Form_Api::route_patch_settings( new WP_REST_Request( [ 'patch' => [ 'utilities' => [ 'ga4_generate_lead' => true ] ] ] ) );
check( $r instanceof WP_REST_Response && $r->data['applied'], 'GA4 setting patch applied' );
eq( Settings::get( 'utilities.ga4_generate_lead' ), true, 'GA4 setting sanitized on' );
$r = Form_Api::route_patch_settings( new WP_REST_Request( [ 'patch' => [ 'utilities' => [ 'ga4_generate_lead' => false ] ] ] ) );
check( $r instanceof WP_REST_Response && $r->data['applied'], 'GA4 setting can be patched off' );
eq( Settings::get( 'utilities.ga4_generate_lead' ), false, 'GA4 setting sanitized off' );
$r = Form_Api::route_patch_settings( new WP_REST_Request( [ 'patch' => [ 'buttons' => [ 'call' => [ 'phone' => '(512) 555-0100' ] ], 'welcome_bubble' => [ 'heading' => 'Hi <b>there</b>' ] ] ] ) );
check( $r instanceof WP_REST_Response && $r->data['applied'], 'settings patch applied: ' . json_encode( $r->data ?? $r ) );
$after = Settings::all();
eq( $after['welcome_bubble']['heading'], 'Hi there', 'patched heading sanitized' );
eq( $after['welcome_bubble']['enabled'], $before['welcome_bubble']['enabled'], 'unpatched toggle kept' );
eq( $after['buttons']['connect']['enabled'], $before['buttons']['connect']['enabled'], 'other button untouched' );
$r = Form_Api::route_patch_settings( new WP_REST_Request( [ 'patch' => [ 'form' => [ 'custom' => [] ] ] ] ) );
check( is_wp_error( $r ), 'custom via settings patch refused' );
$r = Form_Api::route_patch_settings( new WP_REST_Request( [ 'patch' => [ 'nope' => [] ] ] ) );
check( is_wp_error( $r ), 'unknown section refused' );

/* ---------- admin save path keeps custom form when the builder field is absent */
$cur = Settings::get( 'form' );
$cur['custom'] = $cfg;
$saved = ( function ( $in, $c ) { $m = new ReflectionMethod( Settings_Saver::class, 'sanitize_form' ); return $m->invoke( null, $in, $c ); } )( [ 'mode' => 'custom' ], $cur );
eq( count( Custom_Form::all_fields( $saved['custom'] ) ), 12, 'admin save without custom_json keeps stored custom form' );
$saved2 = ( function ( $in, $c ) { $m = new ReflectionMethod( Settings_Saver::class, 'sanitize_form' ); return $m->invoke( null, $in, $c ); } )( [ 'mode' => 'custom', 'custom_json' => json_encode( $cfg ) ], $cur );
eq( $saved2['custom']['steps'][0]['fields'][0]['key'], 'fname', 'admin save with custom_json stores normalized form' );

/* ---------- review fixes */
$lt = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [ [ 'key' => 'salary_band', 'type' => 'select', 'label' => 'Salary <b>band</b>', 'options' => "< $50,000\n$50,000 - $100,000" ], [ 'key' => 'multi', 'type' => 'checkboxes', 'label' => 'M', 'options' => "a\nb" ], [ 'key' => 'email', 'type' => 'email', 'label' => 'Email' ] ] ] ] ] )['config'];
eq( $lt['steps'][0]['fields'][0]['options'][0]['value'], '< $50,000', '"<" kept as typed in option values' );
eq( $lt['steps'][0]['fields'][0]['label'], 'Salary band', 'tags still stripped from labels' );
$ltc = Custom_Form::collect( [ 'salary_band' => '< $50,000', 'multi' => [ [ 'x' ], 'a' ], 'email' => 'a@b.co' ], $lt );
eq( $ltc['values']['salary_band'], '< $50,000', 'option with "<" accepted' );
eq( $ltc['values']['multi'], 'a', 'nested array ignored without warnings' );
eq( Custom_Form::plain_text( "Line one\r\n\r\n\r\n\r\nLine <script>x</script>two < three", true ), "Line one\n\nLine two < three", 'multiline plain text' );

$GLOBALS['t_options']['bspe_connect_settings'] = Settings::defaults();
eq( Custom_Form::signature(), 's', 'standard signature' );
$GLOBALS['t_options']['bspe_connect_settings']['form']['mode'] = 'custom';
$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $cfg;
$sig1 = Custom_Form::signature();
$legacy_shape = [];
foreach ( Custom_Form::all_fields( $cfg ) as $f ) {
	$legacy_shape[] = [ $f['key'], $f['type'], ! empty( $f['required'] ), array_column( (array) ( $f['options'] ?? [] ), 'value' ), $f['phone_format'] ?? '', $f['min'] ?? null, $f['max'] ?? null ];
}
eq( $sig1, 'c' . substr( md5( wp_json_encode( $legacy_shape ) ), 0, 10 ), 'pre-upgrade cached form signature remains valid' );
$with_length = $cfg;
$with_length['steps'][0]['fields'][0]['minlength'] = 2;
$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $with_length;
check( Custom_Form::signature() !== $sig1, 'configured minlength changes signature' );
$with_step = $cfg;
$with_step['steps'][2]['fields'][0]['step'] = 2;
$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $with_step;
check( Custom_Form::signature() !== $sig1, 'configured step changes signature' );
eq( Custom_Form::signature( true ), $sig1, 'pre-upgrade signature with existing step is preserved' );
check( Custom_Form::accepts_signature( $sig1 ), 'cached pre-upgrade step form accepted by stale guard' );
check( Custom_Form::accepts_signature( Custom_Form::signature() ), 'current constrained signature accepted' );
check( ! Custom_Form::accepts_signature( 'cdeadbeef00' ), 'unrelated stale form rejected' );
check( 'c' === $sig1[0] && 11 === strlen( $sig1 ), 'custom signature shape' );
$cfg_relabel = $cfg; $cfg_relabel['steps'][0]['fields'][0]['label'] = 'Your first name';
$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $cfg_relabel;
eq( Custom_Form::signature(), $sig1, 'relabel keeps signature (cached pages still valid)' );
$cfg_req = $cfg; $cfg_req['steps'][1]['fields'][0]['required'] = false;
$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $cfg_req;
check( Custom_Form::signature() !== $sig1, 'required change alters signature' );
eq( Custom_Form::answered_count( Custom_Form::collect( [], $cfg )['rows'] ), 0, 'nothing answered' );

/* ---------- Direct AJAX POSTs: verify the signature guard and persisted values. */
$wpdb = new class {
	public $prefix = 'wp_';
	public $insert_id = 1;
	public $rows = [];
	public function insert( $table, $row, $formats ) { $this->rows[] = $row; return 1; }
	public function update( ...$args ) { return 1; }
};
function post_custom( string $signature, array $answers, array $extra = [] ): Test_Json_Response {
	$original_post = $_POST;
	$remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
	unset( $_SERVER['REMOTE_ADDR'] );
	$_POST = [ 'bspe_connect_nonce' => 'nonce', 'bspe_form_sig' => $signature, Custom_Form::POST_KEY => $answers ] + $extra;
	try {
		Form_Handler::handle();
	} catch ( Test_Json_Response $response ) {
		return $response;
	} finally {
		$_POST = $original_post;
		if ( null !== $remote_addr ) {
			$_SERVER['REMOTE_ADDR'] = $remote_addr;
		}
	}
	throw new RuntimeException( 'AJAX handler did not send a response' );
}

$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $with_step;
$step_two_sig = Custom_Form::signature();
$cached_answers = array_replace( $good, [ 'salary' => '2', 'city' => 'Y', 'situation' => 'N' ] );
$accepted = post_custom( $sig1, $cached_answers );
check( $accepted->success, 'pre-upgrade signature accepts valid step=2 and one-character text and textarea' );
$saved_rows = Submissions::decode_fields( $wpdb->rows[0]['fields_json'] ?? null );
$saved_values = array_column( $saved_rows, 'value', 'key' );
eq( [ $saved_values['salary'] ?? null, $saved_values['city'] ?? null, $saved_values['situation'] ?? null ], [ '2', 'Y', 'N' ], 'valid cached POST persists the exact accepted answers' );

$changed_step = $with_step;
$changed_step['steps'][2]['fields'][0]['step'] = 1.5;
$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $changed_step;
check( Custom_Form::signature() !== $step_two_sig, 'changing an existing step changes the current signature' );
eq( post_custom( $step_two_sig, $cached_answers )->status, 409, 'stale current-format signature is refused after step change' );
$rejected = post_custom( $sig1, $cached_answers );
eq( $rejected->status, 400, 'legacy signature reaches validation after a step change' );
eq( $rejected->data['errors']['salary'] ?? '', 'Please enter a valid increment of 1.5.', 'legacy POST is checked against the new step' );
$truncated_step = array_replace( $cached_answers, [ 'salary' => str_repeat( '0', 38 ) . '1.5' ] );
eq( post_custom( $sig1, $truncated_step )->data['errors']['salary'] ?? '', 'Please enter a valid increment of 1.5.', 'legacy POST checks step on truncated 1., not raw 1.5' );
eq( count( $wpdb->rows ), 1, 'invalid cached submissions never get stored' );
$valid_prefix = str_repeat( '0', 39 ) . '3';
check( post_custom( $sig1, array_replace( $cached_answers, [ 'salary' => '$' . $valid_prefix . '2' ] ) )->success, 'same cached signature accepts an answer valid after truncation for the new step' );
$saved_values = array_column( Submissions::decode_fields( $wpdb->rows[1]['fields_json'] ?? null ), 'value', 'key' );
eq( $saved_values['salary'] ?? null, $valid_prefix, 'stored value exactly matches the sanitized prefix checked against step' );

$long_zero = str_repeat( '0', 40 ) . '1';
foreach ( [ $cfg, $rule_cfg ] as $active_cfg ) {
	$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $active_cfg;
	$answers = array_replace( $active_cfg === $cfg ? $good : $base, [ 'salary' => $long_zero ] );
	$response = post_custom( Custom_Form::signature(), $answers );
	eq( $response->status, 400, 'overlong direct POST fails the final-value minimum check' );
	check( isset( $response->data['errors']['salary'] ), '40 stored zeros rejected with either default or explicit minimum' );
}
eq( count( $wpdb->rows ), 2, 'invalid truncated numeric values never reach persistence' );

$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $cfg;
$response = post_custom( $sig1, array_replace( $good, [ 'city' => ' X ', 'situation' => 'N/A' ] ) );
eq( array_keys( $response->data['errors'] ?? [] ), [ 'city', 'situation' ], 'direct POST refuses shared placeholders in both text types' );
$response = post_custom( $sig1, array_replace( $good, [ 'city' => '<3>', 'situation' => '<foo' ] ) );
eq( $response->data['errors'] ?? [], [ 'city' => 'This field is required.', 'situation' => 'This field is required.' ], 'direct POST treats tag-only and unfinished markup as blank like the browser' );

$optional_only = Custom_Form::normalize( [ 'steps' => [ [ 'fields' => [
	[ 'key' => 'answer', 'type' => 'text' ], [ 'key' => 'details', 'type' => 'textarea' ], [ 'key' => 'amount', 'type' => 'number' ],
] ] ] ] )['config'];
$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $optional_only;
$optional_sig = Custom_Form::signature();
foreach ( [ 'abc', '$', '$0.00' ] as $bad ) {
	$response = post_custom( $optional_sig, [ 'answer' => 'Y', 'amount' => $bad ] );
	check( isset( $response->data['errors']['amount'] ), 'optional-only POST rejects malformed or placeholder number ' . $bad );
}
check( post_custom( $optional_sig, [ 'answer' => 'Y', 'amount' => '' ] )->success, 'optional-only POST permits an omitted number' );
check( post_custom( $optional_sig, [ 'answer' => 'None', 'details' => 'None.' ] )->success, 'optional-only POST accepts legitimate negative answers' );
$response = post_custom( $optional_sig, [ 'answer' => 'x x', 'details' => 'Ｎ／Ａ n/a' ] );
eq( array_keys( $response->data['errors'] ?? [] ), [ 'answer', 'details' ], 'optional-only POST refuses repeated placeholders' );

// restore defaults to layout only
$GLOBALS['t_options']['bspe_connect_settings'] = Settings::defaults();
$GLOBALS['t_options']['bspe_connect_settings']['form']['mail_to'] = 'old@firm.test';
$GLOBALS['t_options'][ Form_Api::REVISIONS_OPTION ] = [];
Form_Api::route_update_form( new WP_REST_Request( [ 'mode' => 'custom', 'custom' => $conv ] ) );
Form_Api::route_update_form( new WP_REST_Request( [ 'mail' => [ 'to' => 'new@firm.test' ], 'webhook' => [ 'url' => 'https://hooks.zapier.com/hooks/catch/1/rotated/' ] ] ) );
$revs = Form_Api::revisions();
$first = end( $revs ); // state before the custom form existed
$dry = Form_Api::route_restore( new WP_REST_Request( [ 'revision_id' => $first['id'], 'dry_run' => true ] ) );
check( $dry->data['dry_run'] && in_array( 'mode: custom → standard', $dry->data['changes'], true ) && ! in_array( 'mail_to changed', $dry->data['changes'], true ), 'layout restore preview excludes mail_to' );
Form_Api::route_restore( new WP_REST_Request( [ 'revision_id' => $first['id'] ] ) );
eq( Settings::get( 'form.mail_to' ), 'new@firm.test', 'layout restore keeps current mail_to' );
eq( Settings::get( 'form.webhook.url' ), 'https://hooks.zapier.com/hooks/catch/1/rotated/', 'layout restore keeps rotated webhook' );
eq( Settings::get( 'form.mode' ), 'standard', 'layout restore reverted mode' );
Form_Api::route_restore( new WP_REST_Request( [ 'revision_id' => $first['id'], 'scope' => 'all' ] ) );
eq( Settings::get( 'form.mail_to' ), 'old@firm.test', 'scope all restores mail_to too' );
check( count( $GLOBALS['t_purges'] ) >= 4, 'every applied form change purged the page cache (' . count( $GLOBALS['t_purges'] ) . ')' );

// standard-mode save with a broken draft: saves, keeps stored custom, warns
$stored = Settings::get( 'form' ); $stored['custom'] = $cfg;
$m = new ReflectionMethod( Settings_Saver::class, 'sanitize_form' );
$prop = new ReflectionProperty( Settings_Saver::class, 'form_errors' );
$warn = new ReflectionProperty( Settings_Saver::class, 'form_warnings' );
$prop->setValue( null, [] ); $warn->setValue( null, [] );
$out = $m->invoke( null, [ 'mode' => 'standard', 'mail_to' => 'x@firm.test', 'custom_json' => json_encode( [ 'steps' => [ [ 'fields' => [ [ 'type' => 'text' ] ] ] ] ] ) ], $stored );
eq( $prop->getValue(), [], 'standard mode: draft errors do not block' );
check( count( $warn->getValue() ) > 0, 'standard mode: draft errors reported as warnings' );
eq( count( Custom_Form::all_fields( $out['custom'] ) ), 12, 'standard mode: stored custom form kept' );
$prop->setValue( null, [] ); $warn->setValue( null, [] );
$m->invoke( null, [ 'mode' => 'custom', 'custom_json' => json_encode( [ 'steps' => [ [ 'fields' => [ [ 'type' => 'text' ] ] ] ] ] ) ], $stored );
check( count( $prop->getValue() ) > 0, 'custom mode: draft errors still block' );

/* ---------- real values (2026-12-16: "." / "-" / $0 reached Lawmatics) */
use BSPE\Connect\Real_Value;
use BSPE\Connect\Elementor_Validation;
foreach ( [ '.', '-', '...', ' - ', '?!', '___', '0', '000', 'xxx', 'aaaa', '1111', '. .' ] as $junk ) {
	check( '' !== Real_Value::text_problem( $junk ), "text junk refused: '$junk'" );
}
foreach ( [ 'Miami', 'Bank OZK', 'Wynwood-Miami, FL', 'NY', '10001', 'Acme 2', 'José', 'Li' ] as $ok ) {
	eq( Real_Value::text_problem( $ok ), '', "real text accepted: '$ok'" );
}
check( '' !== Real_Value::text_problem( '42', Real_Value::NAME ), 'name needs a letter' );
eq( Real_Value::text_problem( "O'Brien-Smith", Real_Value::NAME ), '', 'real name accepted' );
check( '' !== Real_Value::text_problem( '12345', Real_Value::WORDS ), 'textarea needs a letter' );
eq( Real_Value::text_problem( "Fired after I complained.\nPlease call.", Real_Value::WORDS ), '', 'real textarea accepted' );
eq( Real_Value::text_problem( '' ), '', 'empty left to the required check' );
// 3.10.3: both rule sets apply everywhere (3.10.2 dropped "0", "aaa" and digit-only names on custom forms).
check( '' !== Real_Value::text_problem( 'n/a' ), 'shared placeholder word n/a refused on standard + Elementor forms' );
check( '' !== Real_Value::text_problem( 'X', Real_Value::NAME ), 'single x refused as a name' );
eq( Real_Value::text_problem( 'N/A; I changed jobs.', Real_Value::WORDS ), '', 'real answer mentioning N/A accepted' );
$bt_union = Custom_Form::collect( [ 'fname' => '123', 'lname' => 'aaa', 'city' => '0', 'employer_name' => 'n/a', 'situation' => '1111' ], $cfg )['errors'];
foreach ( [ 'fname', 'lname', 'city', 'employer_name', 'situation' ] as $k ) {
	check( isset( $bt_union[ $k ] ), "BT custom form refuses junk in $k (3.10.3 union)" );
}
eq( $bt_union['fname'] ?? '', 'Please enter your real name.', 'digit-only first name gets the name message' );
check( '' !== Real_Value::number_problem( '0' ), 'salary 0 refused' );
check( '' !== Real_Value::number_problem( '-5' ), 'negative refused' );
eq( Real_Value::number_problem( '65000' ), '', 'salary accepted' );
eq( Real_Value::number_problem( '0', 0.0 ), '', 'explicit min 0 allows 0' );
foreach ( [ '0000000000', '1234567890', '1055550199', '3051550199', '5555555555', '123' ] as $num ) {
	check( '' !== Real_Value::phone_problem( $num, 'us' ), "fake US phone refused: $num" );
}
eq( Real_Value::phone_problem( '3055550199', 'us' ), '', 'real US phone accepted' );
eq( Real_Value::phone_problem( Real_Value::us_digits( '13055550199' ), 'us' ), '', 'US phone with country code accepted' );
eq( Real_Value::phone_problem( '442071234567', 'intl' ), '', 'real intl phone accepted (12 digits)' );
check( '' !== Real_Value::phone_problem( '123456', 'intl' ), 'intl too short refused' );
check( '' !== Real_Value::phone_problem( '7777777', 'intl' ), 'intl repeated refused' );

// Custom form (BT Law): exact text placeholders, fake phone and zero salary.
$junk = Custom_Form::collect( [ 'fname' => '.', 'lname' => '-', 'phone' => '0000000000', 'email' => 'a@b.co', 'city' => '.', 'state' => 'FL', 'employer_name' => '-', 'employer_city' => '0', 'salary' => '0', 'still_employed' => 'No', 'spanish' => 'No', 'situation' => '?' ], $cfg );
eq( array_keys( $junk['errors'] ), [ 'fname', 'lname', 'phone', 'city', 'employer_name', 'employer_city', 'salary', 'situation' ], 'BT Law refuses placeholders, including text 0 (3.10.3)' );
eq( $junk['errors']['fname'], 'Please enter a real answer, not a placeholder.', 'custom text placeholder message' );
eq( $junk['errors']['salary'], 'Please enter an amount above 0.', 'salary message' );
eq( Custom_Form::collect( $good, $cfg )['errors'], [], 'real submission still accepted' );

// Standard form.
$vf = new ReflectionMethod( \BSPE\Connect\Form_Handler::class, 'validate_fields' );
$GLOBALS['t_options']['bspe_connect_settings'] = Settings::defaults();
$std_errors = $vf->invoke( null, [ 'name' => '.', 'phone' => '1111111111', 'email' => 'a@b.co', 'message' => '-', 'contact_pref' => '' ] );
eq( array_keys( $std_errors ), [ 'name', 'message', 'phone' ], 'standard form refuses placeholder name, message and fake phone' );
eq( $vf->invoke( null, [ 'name' => 'Mary Lee', 'phone' => '3055550199', 'email' => 'a@b.co', 'message' => 'Need help with a claim.', 'contact_pref' => '' ] ), [], 'standard form accepts real values' );

// Elementor Pro form fields, shaped like Form_Record::get('fields').
$ef = [
	'fname'         => [ 'id' => 'fname', 'type' => 'text', 'title' => 'First Name', 'value' => 'Maria' ],
	'lname'         => [ 'id' => 'lname', 'type' => 'text', 'title' => 'Last Name', 'value' => '9' ],
	'phone'         => [ 'id' => 'phone', 'type' => 'tel', 'title' => 'Phone number', 'value' => '(000) 000-0000' ],
	'city'          => [ 'id' => 'city', 'type' => 'text', 'title' => 'Your location - City', 'value' => '.' ],
	'employer_name' => [ 'id' => 'employer_name', 'type' => 'text', 'title' => 'Employer Name', 'value' => '-' ],
	'salary'        => [ 'id' => 'salary', 'type' => 'number', 'title' => 'Annual Salary', 'value' => '0' ],
	'situation'     => [ 'id' => 'situation', 'type' => 'textarea', 'title' => 'Describe your situation', 'value' => 'I was fired.' ],
	'subject'       => [ 'id' => 'subject', 'type' => 'honeypot', 'value' => '' ],
	'step'          => [ 'id' => 'step', 'type' => 'step', 'value' => '' ],
	'opt'           => [ 'id' => 'opt', 'type' => 'text', 'title' => 'Optional note', 'value' => '' ],
];
eq( array_keys( Elementor_Validation::problems( $ef, [] ) ), [ 'lname', 'phone', 'city', 'employer_name', 'salary' ], 'Elementor: junk fields refused, real and empty optional ones left alone' );
eq( array_keys( Elementor_Validation::problems( [ 'kids' => [ 'id' => 'kids', 'type' => 'number', 'value' => '0' ] ], [ 'kids' => [ 'field_min' => '0' ] ] ) ), [], 'Elementor: number with Min 0 may be 0' );
$GLOBALS['t_rec_errors'] = [];
$rec = new class( $ef ) { private $f; public function __construct( $f ) { $this->f = $f; } public function get( $k ) { return 'fields' === $k ? $this->f : [ 'form_name' => 'Connect with team form', 'form_fields' => [] ]; } };
$ajx = new class { public function add_error( $id, $m ) { $GLOBALS['t_rec_errors'][ $id ] = $m; } };
Elementor_Validation::validate( $rec, $ajx );
eq( count( $GLOBALS['t_rec_errors'] ), 5, 'Elementor hook adds one error per junk field' );
$GLOBALS['t_options']['bspe_connect_settings']['utilities']['real_value_forms'] = false;
$GLOBALS['t_rec_errors'] = [];
Elementor_Validation::validate( $rec, $ajx );
eq( count( $GLOBALS['t_rec_errors'] ), 0, 'Elementor check off when the utility is switched off' );
$GLOBALS['t_options']['bspe_connect_settings'] = Settings::defaults();
$GLOBALS['t_home_url'] = 'https://btattorneys.com';
$bt_message = 'Please enter your yearly salary before taxes (for example 45,000).';
$bt_fields = [ 'salary' => [ 'id' => 'salary', 'type' => 'number', 'value' => '' ] ];
foreach ( [ '600', '999', '$999' ] as $amount ) {
	$bt_fields['salary']['value'] = $amount;
	eq( Elementor_Validation::problems( $bt_fields, [], 'Connect with team form' )['salary'] ?? '', $bt_message, 'Elementor BT refuses ' . $amount );
}
foreach ( [ '', '1000', '1,000', '45000' ] as $amount ) {
	$bt_fields['salary']['value'] = $amount;
	eq( Elementor_Validation::problems( $bt_fields, [], 'Connect with team form' ), [], 'Elementor BT accepts ' . $amount );
}
$bt_fields['salary']['value'] = 'nonnumeric';
check( isset( Elementor_Validation::problems( $bt_fields, [], 'Connect with team form' )['salary'] ), 'Elementor BT refuses nonnumeric' );
$bt_fields['salary']['value'] = '600';
$GLOBALS['t_rec_errors'] = [];
Elementor_Validation::validate( new class( $bt_fields ) { private $fields; public function __construct( $fields ) { $this->fields = $fields; } public function get( $key ) { return 'fields' === $key ? $this->fields : [ 'form_name' => 'Connect with team form', 'form_fields' => [] ]; } }, $ajx );
eq( $GLOBALS['t_rec_errors']['salary'] ?? '', $bt_message, 'Elementor hook enforces BT salary rule' );
eq( Elementor_Validation::problems( $bt_fields, [], 'Other form' ), [], 'other Elementor form unaffected' );
$GLOBALS['t_home_url'] = 'https://other.example';
eq( Elementor_Validation::problems( $bt_fields, [], 'Connect with team form' ), [], 'other Elementor site unaffected' );
$GLOBALS['t_home_url'] = 'https://btattorneys.test';

/* ---------- updater (2026-12-16: Fleet update refused "could not determine release version") */
$upd = new ReflectionClass( \BSPE\Connect\Updater::class );
$ext = $upd->getMethod( 'extract_version_from_url' );
eq( $ext->invoke( null, 'https://github.com/BSPE-Legal-Marketing/bspe-connect/releases/download/v3.10.0/bspe-connect.zip' ), '3.10.0', 'release asset URL gives its version' );
eq( $ext->invoke( null, 'https://api.github.com/repos/BSPE-Legal-Marketing/bspe-connect/zipball/v3.9.2' ), '', 'source zipball gives no version' );
$api = $upd->getMethod( 'is_release_asset_api_url' );
check( $api->invoke( null, 'https://api.github.com/repos/BSPE-Legal-Marketing/bspe-connect/releases/assets/123456' ), 'API asset URL recognised' );
check( ! $api->invoke( null, 'https://api.github.com/repos/BSPE-Legal-Marketing/bspe-connect/zipball/v3.9.2' ), 'zipball is not an asset URL' );
check( ! $api->invoke( null, 'https://api.github.com/repos/someone-else/bspe-connect/releases/assets/1' ), 'other repo refused' );
$GLOBALS['t_site_transients']['update_plugins'] = (object) [ 'response' => [ 'bspe-connect-main/bspe-connect.php' => (object) [ 'new_version' => '3.10.1' ] ] ];
eq( $upd->getMethod( 'offered_version' )->invoke( null ), '3.10.1', 'offered version read from the update list' );
$res = \BSPE\Connect\Updater::verify_and_download_zip( false, 'https://api.github.com/repos/BSPE-Legal-Marketing/bspe-connect/zipball/v3.9.2', null, [ 'plugin' => 'bspe-connect-main/bspe-connect.php' ] );
check( is_wp_error( $res ) && false !== strpos( $res->get_error_message(), 'source zip' ), 'source-zip offer refused with a message that says what to do' );
eq( \BSPE\Connect\Updater::verify_and_download_zip( false, 'https://example.com/other.zip', null, [ 'plugin' => 'akismet/akismet.php' ] ), false, 'other plugins untouched' );

/* ---------- BT Law salary policy */
$GLOBALS['t_home_url'] = 'https://btattorneys.com';
$salary_message = 'Please enter your yearly salary before taxes (for example 45,000).';
foreach ( [ '600', '999', '$999' ] as $amount ) {
	eq( Custom_Form::collect( [ 'salary' => $amount ], $cfg )['errors']['salary'] ?? '', $salary_message, 'BT rejects salary ' . $amount );
}
foreach ( [ '1000', '1,000', '45000' ] as $amount ) {
	check( ! isset( Custom_Form::collect( [ 'salary' => $amount ], $cfg )['errors']['salary'] ), 'BT accepts salary ' . $amount );
}
check( isset( Custom_Form::collect( [ 'salary' => 'nonnumeric' ], $cfg )['errors']['salary'] ), 'BT rejects nonnumeric salary' );
$optional_cfg = $cfg;
$optional_cfg['steps'][2]['fields'][0]['required'] = false;
check( ! isset( Custom_Form::collect( [ 'salary' => '' ], $optional_cfg )['errors']['salary'] ), 'BT optional salary remains optional' );
$GLOBALS['t_home_url'] = 'https://other.example';
check( ! isset( Custom_Form::collect( [ 'salary' => '600' ], $cfg )['errors']['salary'] ), 'other sites unaffected' );
$GLOBALS['t_home_url'] = 'https://btattorneys.com';

/* ---------- regressions for BT salary */
$GLOBALS['t_home_url'] = 'https://btattorneys.com';
$spanish_form = 'Formulario de conexión con el equipo';
$spanish_message = 'Por favor, indique su salario anual antes de impuestos (por ejemplo, 45,000).';
foreach ( [ '999.6', '999.99999999999999', '000999.99999999999999', '-1000' ] as $amount ) {
    eq( Custom_Form::collect( [ 'salary' => $amount ], $cfg )['errors']['salary'] ?? '', $salary_message, 'custom exact salary ' . $amount );
    $bt_fields['salary']['value'] = $amount;
    eq( Elementor_Validation::problems( $bt_fields, [], 'Connect with team form' )['salary'] ?? '', $salary_message, 'Elementor exact salary ' . $amount );
    eq( Elementor_Validation::problems( $bt_fields, [], $spanish_form )['salary'] ?? '', $spanish_message, 'Spanish Elementor exact salary ' . $amount );
}
foreach ( [ '1000', '0001000.000', '1000.00000000000001', '10000', '', "\u{00A0}", "\u{0085}", "\u{180E}", "\u{FEFF}" ] as $amount ) {
    $bt_fields['salary']['value'] = $amount;
    eq( Elementor_Validation::problems( $bt_fields, [], $spanish_form ), [], 'Spanish Elementor accepts ' . $amount );
    eq( Elementor_Validation::problems( $bt_fields, [], 'Connect with team form' ), [], 'English Elementor accepts ' . $amount );
}
$bt_fields['salary']['value'] = '600';
$GLOBALS['t_options']['bspe_connect_settings']['utilities']['real_value_forms'] = false;
$GLOBALS['t_rec_errors'] = [];
Elementor_Validation::validate( new class( $bt_fields, $spanish_form ) { private $fields; private $name; public function __construct( $fields, $name ) { $this->fields = $fields; $this->name = $name; } public function get( $key ) { return 'fields' === $key ? $this->fields : [ 'form_name' => $this->name, 'form_fields' => [] ]; } }, $ajx );
eq( $GLOBALS['t_rec_errors']['salary'] ?? '', $spanish_message, 'BT salary enforced when utility disabled' );
eq( Elementor_Validation::problems( $bt_fields, [], 'Other form', false ), [], 'disabled utility leaves other BT forms alone' );
$bt_fields['salary']['value'] = '';
eq( Elementor_Validation::problems( $bt_fields, [], $spanish_form, false ), [], 'disabled utility leaves blank to Elementor required check' );
$GLOBALS['t_home_url'] = 'https://other.example';
$bt_fields['salary']['value'] = '600';
eq( Elementor_Validation::problems( $bt_fields, [], $spanish_form, false ), [], 'disabled utility leaves other sites alone' );
$GLOBALS['t_home_url'] = 'https://btattorneys.com';
check( isset( Custom_Form::collect( [ 'salary' => '' ], $cfg )['errors']['salary'] ), 'BT required salary still required' );

/* ---------- BT salary through Elementor Pro's own coercion (4.3.2 and 4.4.2) */
// [ error under the salary field or '', value the later actions receive ]
$submit_salary = function ( array $sent, string $form, bool $required = true, string $id = 'salary' ) use ( $ajx ): array {
	$GLOBALS['t_rec_errors'] = [];
	$record = new Test_Form_Record( $sent, $form, $required, $id );
	Elementor_Validation::validate( $record, $ajx );
	return [ $GLOBALS['t_rec_errors'][ $id ] ?? '', $record->get( 'fields' )[ $id ]['value'] ];
};
$whitespace = [ '', ' ', "\t\n", "\u{00A0}", "\u{0085}", "\u{180E}", "\u{3000}", "\u{FEFF}" ];
foreach ( [ true, false ] as $utility ) {
	$GLOBALS['t_options']['bspe_connect_settings']['utilities']['real_value_forms'] = $utility;
	foreach ( [ 'Connect with team form' => $salary_message, $spanish_form => $spanish_message ] as $form => $want ) {
		$tag = ' (' . ( $form === $spanish_form ? 'es' : 'en' ) . ', utility ' . ( $utility ? 'on' : 'off' ) . ')';
		foreach ( [ '999.99999999999999', '999.' . str_repeat( '9', 400 ), '0', '999', '$999', '-45000', '-0.5', '999,99', '1000,50', str_repeat( '0', 400 ) . '999' ] as $raw ) {
			eq( $submit_salary( [ 'salary' => $raw ], $form )[0], $want, 'BT raw salary refused: ' . substr( $raw, 0, 24 ) . $tag );
		}
		foreach ( [ '45000abc', '1e5', '$', '٤٥٠٠٠', "45000\xFF", [ '45000' ], [ '999.99999999999999' ], [ '1000', '1' ] ] as $raw ) {
			eq( $submit_salary( [ 'salary' => $raw ], $form )[0], 'Please enter a number.', 'BT raw salary is not a number: ' . json_encode( $raw, JSON_INVALID_UTF8_SUBSTITUTE ) . $tag );
		}
		foreach ( [ '1000' => 1000, '1000.00' => 1000, '1,000' => 1000, ' 45,000 ' => 45000, '$45,000' => 45000, "\u{00A0}45000" => 45000, '1,234,567.89' => 1234567, str_repeat( '9', 40 ) => PHP_INT_MAX, str_repeat( '9', 400 ) => PHP_INT_MAX ] as $raw => $amount ) {
			eq( $submit_salary( [ 'salary' => (string) $raw ], $form ), [ '', $amount ], 'BT accepted salary reaches the actions whole: ' . substr( (string) $raw, 0, 45 ) . $tag );
		}
		foreach ( $whitespace as $raw ) {
			eq( $submit_salary( [ 'salary' => $raw ], $form )[0], $want, 'BT required blank salary refused: ' . json_encode( $raw ) . $tag );
			eq( $submit_salary( [ 'salary' => $raw ], $form, false ), [ '', '' ], 'BT optional blank salary accepted: ' . json_encode( $raw ) . $tag );
		}
		eq( $submit_salary( [], $form )[0], $want, 'BT required salary not submitted refused' . $tag );
		eq( $submit_salary( [], $form, false ), [ '', '' ], 'BT optional salary not submitted accepted' . $tag );
		$no_raw = [ 'salary' => [ 'id' => 'salary', 'type' => 'number', 'value' => 999 ] ];
		eq( Elementor_Validation::problems( $no_raw, [], $form, $utility )['salary'] ?? '', $want, 'BT salary without raw_value judged on value' . $tag );
	}
	eq( $submit_salary( [ 'salary' => '1,000' ], 'Other form' ), [ '', 1 ], 'other Elementor form keeps Elementor value' );
	eq( $submit_salary( [ 'bonus' => '1,000' ], 'Connect with team form', true, 'bonus' ), [ '', 1 ], 'other field on the BT form keeps Elementor value' );
	$GLOBALS['t_home_url'] = 'https://other.example';
	eq( $submit_salary( [ 'salary' => '1,000' ], 'Connect with team form' ), [ '', 1 ], 'other site keeps Elementor value' );
	$GLOBALS['t_home_url'] = 'https://btattorneys.com';
}
$GLOBALS['t_options']['bspe_connect_settings'] = Settings::defaults();
$GLOBALS['t_options']['bspe_connect_settings'] = Settings::defaults();

/* ---------- template renders */
$GLOBALS['t_options']['bspe_connect_settings']['form']['mode'] = 'custom';
$GLOBALS['t_options']['bspe_connect_settings']['form']['custom'] = $cfg;
$turnstile_enabled = false; $turnstile_site_key = '';
ob_start();
require $root . '/public/templates/form-custom.php';
$html = ob_get_clean();
$dom = new DOMDocument();
libxml_use_internal_errors( true );
$dom->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>' );
$xp = new DOMXPath( $dom );
eq( $xp->query( '//fieldset[@data-bspe-step]' )->length, 3, 'three fieldsets rendered' );
eq( $xp->query( '//fieldset[@data-bspe-step][@hidden]' )->length, 2, 'steps 2 and 3 start hidden' );
eq( $xp->query( '//*[@name="bspe_f[state]"]/option' )->length, 51, 'state select: placeholder + 50 options' );
eq( $xp->query( '//input[@name="bspe_f[phone]"][@data-bspe-phone-mask]' )->length, 1, 'phone mask on tel' );
eq( $xp->query( '//input[@name="bspe_f[fname]"]' )->item( 0 )->getAttribute( 'autocomplete' ), 'given-name', 'first name autocomplete' );
eq( $xp->query( '//*[@name="bspe_f[salary]"]' )->item( 0 )->getAttribute( 'maxlength' ), (string) Custom_Form::NUMBER_MAX_LENGTH, 'number input uses the server length limit' );
eq( $xp->query( '//*[@data-field="salary"]' )->item( 0 )->getAttribute( 'data-bt-salary-message' ), $salary_message, 'BT salary policy rendered for browser' );
eq( $xp->query( '//button[@data-bspe-submit][@hidden]' )->length, 1, 'submit hidden until last step' );
eq( $xp->query( '//*[@data-bspe-progress-label]' )->item( 0 )->textContent, 'Step 1 of 3', 'progress label' );
eq( $xp->query( '//textarea[@name="bspe_f[situation]"]' )->length, 1, 'situation textarea' );
eq( $xp->query( '//*[@data-bspe-error]' )->length, 12, 'one error slot per field' );
file_put_contents( sys_get_temp_dir() . '/bspe-cf-render.html', $html );

// Lead source: the line comes from the BSPE Connector only, and only when its switch is on.
eq( Form_Handler::lead_source_line(), '', 'no connector: no lead-source line' );
eval( 'final class BSPE_Lead_Source { public static $on = false; public static $records = 0;
	public static function enabled() { return self::$on; }
	public static function record() { self::$records++; return "Likely source: Google - page https://firm.example/dwi/"; } }' );
eq( Form_Handler::lead_source_line(), '', 'connector switch off: no line' );
eq( \BSPE_Lead_Source::$records, 0, 'connector switch off: lead not counted by us' );
\BSPE_Lead_Source::$on = true;
eq( Form_Handler::lead_source_line(), 'Likely source: Google - page https://firm.example/dwi/', 'connector switch on: line returned' );
eq( \BSPE_Lead_Source::$records, 1, 'connector switch on: lead counted once' );

/* ---------- BT salary on the BSPE Connect bar form: decimal commas and Spanish copy */
$render_bar = function ( string $locale ) use ( $root ): array {
	$GLOBALS['t_locale'] = $locale;
	$turnstile_enabled = false; $turnstile_site_key = '';
	ob_start();
	require $root . '/public/templates/form-custom.php';
	$dom = new DOMDocument();
	$dom->loadHTML( '<?xml encoding="utf-8"?><div>' . ob_get_clean() . '</div>' );
	$xp = new DOMXPath( $dom );
	$hidden = [];
	foreach ( $xp->query( '//input[@type="hidden"][not(starts-with(@name,"bspe_f["))]' ) as $input ) {
		$hidden[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
	}
	$GLOBALS['t_locale'] = 'en_US'; // admin-ajax.php is the same URL for both languages.
	return [ $xp->query( '//*[@data-field="salary"]' )->item( 0 )->getAttribute( 'data-bt-salary-message' ), $hidden ];
};
$bar_salary = function ( string $amount, array $hidden ) use ( $good ): array {
	$response = post_custom( Custom_Form::signature(), array_replace( $good, [ 'salary' => $amount ] ), $hidden );
	return [ $response->status, $response->data['errors']['salary'] ?? '' ];
};
foreach ( [ 'en_US' => $salary_message, 'es_US' => $spanish_message, 'es' => $spanish_message, 'es_ES' => $spanish_message, 'est' => $salary_message ] as $locale => $want ) {
	[ $page_message, $hidden ] = $render_bar( $locale );
	$tag = ' (' . $locale . ')';
	eq( $page_message, $want, 'BT bar form salary message on the page' . $tag );
	$stored = count( $wpdb->rows );
	foreach ( [ '999,99', '45,00', '1000,50', '1,0000', '1,000,00', '1.000,00', '45,', '999,99' . str_repeat( '0', 40 ), '600', '999.99999999999999', '-45000' ] as $amount ) {
		eq( $bar_salary( $amount, $hidden ), [ 400, $want ], 'BT bar form refuses salary ' . substr( $amount, 0, 20 ) . $tag );
	}
	eq( count( $wpdb->rows ), $stored, 'BT bar form stores no refused salary' . $tag );
	foreach ( [ '1000' => '1000', '1,000' => '1000', '$45,000' => '45000', ' 45,000 ' => '45000', '45,000 $' => '45000', '1,234,567.89' => '1234567.89' ] as $amount => $saved ) {
		eq( $bar_salary( (string) $amount, $hidden ), [ 200, '' ], 'BT bar form accepts salary ' . $amount . $tag );
		eq( array_column( Submissions::decode_fields( end( $wpdb->rows )['fields_json'] ), 'value', 'key' )['salary'], $saved, 'BT bar form stores salary ' . $amount . $tag );
	}
}
$GLOBALS['t_locale'] = 'es_US';
eq( $bar_salary( '600', [] ), [ 400, $spanish_message ], 'BT bar form cached without its language uses the request locale' );
eq( $bar_salary( '600', [ 'bspe_form_lang' => [ 'es' ] ] ), [ 400, $spanish_message ], 'BT bar form ignores a malformed language' );
$GLOBALS['t_locale'] = 'en_US';
$GLOBALS['t_home_url'] = 'https://other.example';
eq( $render_bar( 'es_US' ), [ '', [] ], 'other sites get no BT salary markup' );
eq( $bar_salary( '999,99', [] ), [ 200, '' ], 'other sites keep their comma handling' );
$GLOBALS['t_home_url'] = 'https://btattorneys.com';

echo "\n$passes passed, $fails failed\n";
exit( $fails ? 1 : 0 );
