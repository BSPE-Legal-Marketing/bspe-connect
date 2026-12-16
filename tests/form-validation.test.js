const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

// Exercise the actual browser validation functions with lightweight field wrappers.
const source = fs.readFileSync(require('node:path').join(__dirname, '../public/assets/bspe-connect.js'), 'utf8');
const code = source.slice(source.indexOf('\tfunction wrapValue(wrap)'), source.indexOf('\n\tfunction validateStep(index)'));
const context = { i18n: { minlength: 'Al menos %s caracteres.', step: 'Incremento de %s.' } };
context.setFieldError = (_key, error) => { context.error = error; };
context.clearFieldError = () => { context.error = ''; };
vm.runInNewContext(code, context);
function validate(type, value, attrs = {}) {
  const all = { 'data-field': 'test', 'data-type': type, ...attrs };
  const wrap = { getAttribute: key => Object.hasOwn(all, key) ? String(all[key]) : null,
    hasAttribute: key => Object.hasOwn(all, key), querySelector: () => ({ value }) };
  context.validateWrap(wrap);
  return context.error;
}
test('required salary with no minimum rejects zero, explicit zero minimum permits it', () => {
  for (const value of ['0', '$0.00']) assert.match(validate('number', value, { 'data-required': '' }), /above 0/);
  assert.equal(validate('number', '0', { 'data-required': '', 'data-min': 0 }), '');
  assert.equal(validate('number', '0'), '');
});
test('single-character names remain valid while punctuation is rejected', () => {
  for (const value of ['J', '李']) assert.equal(validate('text', value, { 'data-required': '', 'data-kind': 'name' }), '');
  assert.notEqual(validate('text', '.', { 'data-required': '', 'data-kind': 'name' }), '');
});
test('minlength and increment errors use localized formats and values', () => {
  assert.equal(validate('text', 'ab', { 'data-minlength': 4 }), 'Al menos 4 caracteres.');
  assert.equal(validate('number', '3', { 'data-step': 2 }), 'Incremento de 2.');
});
