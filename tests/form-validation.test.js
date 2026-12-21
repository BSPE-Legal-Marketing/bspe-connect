const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Exercise the actual browser step validation with lightweight DOM wrappers.
const read = file => fs.readFileSync(path.join(__dirname, '..', file), 'utf8');
const source = read('public/assets/bspe-connect.js');
const code = source.slice(source.indexOf('\tfunction wrapValue(wrap)'), source.indexOf('\n\tfunction validateStep(index)'));
// Use the production text policy localized by class-frontend.php, and
// the same cases that exercise Custom_Form::collect in PHP.
const textValidationRules = JSON.parse(read('includes/validation-rules.json'));
const textCases = JSON.parse(read('tests/fixtures/text-validation.json'));
const numberMaxLength = Number(read('includes/class-custom-form.php').match(/public const NUMBER_MAX_LENGTH = (\d+);/)[1]);
const context = {
  data: { textValidationRules, numberMaxLength },
  i18n: { minlength: 'Al menos %1$s caracteres.', step: 'Incremento de %s.' },
};
context.setFieldError = (_key, error) => { context.error = error; };
context.clearFieldError = () => { context.error = ''; };
vm.runInNewContext(code, context);

function makeWrap(type, value, attrs, maxLength) {
  const all = { 'data-field': 'test', 'data-type': type, ...attrs };
  return {
    getAttribute: key => Object.hasOwn(all, key) ? String(all[key]) : null,
    hasAttribute: key => Object.hasOwn(all, key),
    querySelector: () => ({ value, maxLength }),
  };
}

function validate(type, value, attrs = {}, maxLength = -1) {
  const ok = context.validateWrap(makeWrap(type, value, attrs, maxLength));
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

test('BT salary threshold is scoped to rendered policy and preserves optionality', () => {
  const message = 'Please enter your yearly salary before taxes (for example 45,000).';
  const attrs = { 'data-bt-salary-message': message };
  for (const value of ['600', '999', '$999', '999.6', '999.99999999999999', '000999.99999999999999']) assert.equal(validate('number', value, attrs), message);
  for (const value of ['1000', '1,000', '45000', '']) assert.equal(validate('number', value, attrs), '');
  assert.match(validate('number', 'nonnumeric', attrs), /number/);
  assert.equal(validate('number', '600'), '');
});

test('BT bar form refuses a comma that is not a thousands separator, in the form language', () => {
  for (const message of [
    'Please enter your yearly salary before taxes (for example 45,000).',
    'Por favor, indique su salario anual antes de impuestos (por ejemplo, 45,000).',
  ]) {
    const attrs = { ...required, 'data-bt-salary-message': message };
    for (const value of ['999,99', '45,00', '1000,50', '1,0000', '1,000,00', '1.000,00', '45,', '999,99' + '0'.repeat(40), '600', '999.99999999999999', '-45000']) {
      assert.equal(validate('number', value, attrs), message, value);
    }
    for (const value of ['1000', '1,000', '$45,000', ' 45,000 ', '45,000 $', '1,234,567.89']) assert.equal(validate('number', value, attrs), '', value);
  }
  assert.equal(validate('number', '999,99', required), '');
});

test('browser checks the number that will be stored, including step, after currency stripping and truncation', () => {
  const longZero = '$' + '0'.repeat(40) + '1';
  assert.match(validate('number', longZero, required), /above 0/);
  assert.match(validate('number', longZero, { ...required, 'data-min': 1 }), /range/);
  assert.equal(validate('number', longZero, { ...required, 'data-min': 0 }), '');
  assert.equal(validate('number', '0'.repeat(38) + '1.5', { ...required, 'data-step': 1.5 }), 'Incremento de 1.5.');
  assert.equal(validate('number', '$' + '0'.repeat(39) + '32', { ...required, 'data-step': 1.5 }), '');
});

test('custom text validation matches the shared PHP/JS cases', () => {
  for (const row of textCases) {
    const label = JSON.stringify(row);
    const attrs = row.required ? required : {};
    assert.equal(validate(row.type, row.input, attrs, row.maxlength) === '', row.accept, label);
    if (Object.hasOwn(row, 'stored')) {
      const wrap = makeWrap(row.type, row.input, attrs, row.maxlength);
      assert.equal(context.cleanTextAnswer(row.input, wrap, row.type === 'textarea', textValidationRules), row.stored, label);
    }
  }
});

test('cached markup without localized rules defers text validation to PHP', () => {
  delete context.data.textValidationRules;
  try {
    assert.equal(validate('text', 'x x', required), '');
    assert.match(validate('number', '0', required), /above 0/);
  } finally {
    context.data.textValidationRules = textValidationRules;
  }
});

test('whitespace is empty; optional numbers can be omitted but still validate when filled', () => {
  for (const value of ['', ' \t\u00a0\ufeff']) {
    assert.equal(validate('number', value), '');
    assert.match(validate('number', value, required), /required/);
  }
  for (const value of ['abc', '12abc', '$', '.', '--', '1e2']) assert.match(validate('number', value), /enter a number/, value);
  for (const value of ['0', '$0.00']) assert.match(validate('number', value), /above 0/, value);
  assert.equal(validate('number', '$0.00', { 'data-min': 0 }), '');
  assert.equal(validate('number', '$1,234.50'), '');
});

test('text checks are applied after canonicalization and use localized length/increment messages', () => {
  assert.match(validate('text', '.abc', required, 1), /placeholder/);
  assert.match(validate('textarea', '?abc', required, 1), /placeholder/);
  assert.equal(validate('textarea', '\u{1D49C}', { 'data-minlength': 2 }), 'Al menos 2 caracteres.'); // one letter outside the BMP counts as 1 character
  assert.equal(validate('text', '123', { ...required, 'data-kind': 'name' }), 'Please enter your real name.');
  assert.equal(validate('textarea', '12345', required), 'Please describe it in a few words.');
  assert.equal(validate('text', 'A    B', { 'data-minlength': 4 }), 'Al menos 4 caracteres.');
  assert.equal(validate('number', '3', { 'data-step': 2 }), 'Incremento de 2.');
});
