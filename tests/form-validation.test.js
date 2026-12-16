const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Exercise the actual browser step validation with lightweight DOM wrappers.
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');
const source = read('public/assets/bspe-connect.js');
const code = source.slice(source.indexOf('\tfunction wrapValue(wrap)'), source.indexOf('\n\tfunction validateStep(index)'));
// Use the production PHP values that class-frontend.php localizes to JS.
const php = read('includes/class-real-value.php');
const placeholderValues = [...php.match(/public const PLACEHOLDERS = \[([^\]]+)\]/)[1].matchAll(/'([^']+)'/g)].map(m => m[1]);
const numberMaxLength = Number(read('includes/class-custom-form.php').match(/public const NUMBER_MAX_LENGTH = (\d+);/)[1]);
const context = {
  data: { placeholderValues, numberMaxLength },
  i18n: { minlength: 'Al menos %1$s caracteres.', step: 'Incremento de %s.' },
};
context.setFieldError = (_key, error) => { context.error = error; };
context.clearFieldError = () => { context.error = ''; };
vm.runInNewContext(code, context);

function validate(type, value, attrs = {}, maxLength = -1) {
  const all = { 'data-field': 'test', 'data-type': type, ...attrs };
  const wrap = {
    getAttribute: key => Object.hasOwn(all, key) ? String(all[key]) : null,
    hasAttribute: key => Object.hasOwn(all, key),
    querySelector: () => ({ value, maxLength }),
  };
  const ok = context.validateWrap(wrap);
  assert.equal(ok, context.error === '');
  return context.error;
}

const required = { 'data-required': '1' };

test('required salary with no minimum refuses blank, zero and $0.00; only explicit min 0 allows zero', () => {
  assert.match(validate('number', ' \t\u00a0', required), /required/);
  for (const value of ['0', '$0.00']) {
    assert.match(validate('number', value, required), /above 0/);
    assert.equal(validate('number', value, { ...required, 'data-min': 0 }), '');
    assert.match(validate('number', value, { ...required, 'data-min': 1 }), /range/);
    assert.match(validate('number', value, { ...required, 'data-min': -1 }), /non-zero/);
  }
  assert.equal(validate('number', '$65,000', required), '');
});

test('browser checks the number that will be stored, including step, after currency stripping and truncation', () => {
  const longZero = '$' + '0'.repeat(40) + '1';
  assert.match(validate('number', longZero, required), /above 0/);
  assert.match(validate('number', longZero, { ...required, 'data-min': 1 }), /range/);
  assert.equal(validate('number', longZero, { ...required, 'data-min': 0 }), '');
  assert.equal(validate('number', '0'.repeat(38) + '1.5', { ...required, 'data-step': 1.5 }), 'Incremento de 1.5.');
  assert.equal(validate('number', '$' + '0'.repeat(39) + '32', { ...required, 'data-step': 1.5 }), '');
});

test('text and textarea refuse only the shared tokens when filled, without any name/initial exception', () => {
  for (const type of ['text', 'textarea']) {
    for (const attrs of [{}, required, { ...required, 'data-kind': 'name' }]) {
      for (const value of ['.', '-', 'x', 'X', 'n/a', 'na', 'none', '?', '\u00a0N/A\u202f', '<b>NA</b>']) {
        assert.match(validate(type, value, attrs), /placeholder/, value);
      }
      for (const value of ['J', '李', 'Y', 'N', '0', '1', '000', '...', '1111', 'xxx', 'na neighbor', '😀']) {
        assert.equal(validate(type, value, attrs), '', value);
      }
    }
  }
});

test('whitespace is empty; valid optional fields can be omitted but still validate when filled', () => {
  for (const value of ['', ' \t\u00a0\ufeff']) {
    for (const type of ['number', 'text', 'textarea']) {
      assert.equal(validate(type, value), '');
      assert.match(validate(type, value, required), /required/);
    }
  }
  for (const value of ['abc', '12abc', '$', '.', '--', '1e2']) assert.match(validate('number', value), /enter a number/, value);
  for (const value of ['0', '$0.00']) assert.match(validate('number', value), /above 0/, value);
  assert.equal(validate('number', '$0.00', { 'data-min': 0 }), '');
  assert.equal(validate('number', '$1,234.50'), '');
});

test('text checks are applied after canonicalization and use localized length/increment messages', () => {
  assert.match(validate('text', '.abc', required, 1), /placeholder/);
  assert.match(validate('textarea', '?abc', required, 1), /placeholder/);
  assert.equal(validate('textarea', '😀', { 'data-minlength': 2 }), 'Al menos 2 caracteres.');
  assert.equal(validate('text', 'A    B', { 'data-minlength': 4 }), 'Al menos 4 caracteres.');
  assert.equal(validate('number', '3', { 'data-step': 2 }), 'Incremento de 2.');
});
