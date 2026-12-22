const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Exercise the production event bridge without booting the rest of the DOM-heavy bundle.
const source = fs.readFileSync(path.join(__dirname, '..', 'public/assets/bspe-connect.js'), 'utf8');
const start = source.indexOf('\t// ----- Optional GA4 lead event');
const end = source.indexOf("\n\tvar bar = root.querySelector('[data-bspe-bar]');", start);
assert.notEqual(start, -1, 'GA4 bridge start marker exists');
assert.notEqual(end, -1, 'GA4 bridge end marker exists');
const code = source.slice(start, end);

function harness(setting, gtag) {
	const listeners = new Map();
	const window = {
		addEventListener(type, listener) {
			const group = listeners.get(type) || [];
			group.push(listener);
			listeners.set(type, group);
		},
		dispatch(type) {
			for (const listener of listeners.get(type) || []) listener({ type });
		},
	};
	if (gtag !== undefined) window.gtag = gtag;
	vm.runInNewContext(code, { data: { ga4GenerateLead: setting }, window });
	return window;
}

function plain(value) {
	return JSON.parse(JSON.stringify(value));
}

test('GA4 generate_lead is off by default', () => {
	const calls = [];
	const window = harness(false, (...args) => calls.push(args));
	window.dispatch('bspe:form_submit');
	window.dispatch('bspe:form_success');
	assert.deepEqual(calls, []);
});

test('GA4 generate_lead fires exactly once for each successful submission', () => {
	const calls = [];
	const window = harness('1', (...args) => calls.push(args));

	window.dispatch('bspe:form_submit');
	window.dispatch('bspe:form_success');
	window.dispatch('bspe:form_success');
	assert.deepEqual(plain(calls), [ [ 'event', 'generate_lead', { form_id: 'bspe_connect' } ] ]);

	window.dispatch('bspe:form_submit');
	window.dispatch('bspe:form_success');
	assert.deepEqual(plain(calls), [
		[ 'event', 'generate_lead', { form_id: 'bspe_connect' } ],
		[ 'event', 'generate_lead', { form_id: 'bspe_connect' } ],
	]);
});

test('GA4 generate_lead does not throw when gtag is missing', () => {
	const window = harness(true);
	window.dispatch('bspe:form_submit');
	assert.doesNotThrow(() => window.dispatch('bspe:form_success'));
});
