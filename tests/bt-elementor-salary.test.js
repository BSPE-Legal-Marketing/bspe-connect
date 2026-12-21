const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../public/assets/bt-elementor-salary.js'), 'utf8');

test('BT Elementor salary validation and form isolation', () => {
  const listeners = {};
  const document = { querySelectorAll: () => [], addEventListener: (name, cb) => { listeners[name] = cb; } };
  vm.runInNewContext(source, { document });
  const form = { matches: () => true };
  const input = { form, type: 'number', value: '', error: '', matches: () => true,
    setAttribute() {}, setCustomValidity(value) { this.error = value; }, reportValidity() {} };
  const run = (value, event = 'input') => { input.value = value; listeners[event]({ target: input }); return input.error; };
  const message = 'Please enter your yearly salary before taxes (for example 45,000).';
  for (const value of ['600', '999', '$999']) assert.equal(run(value), message);
  for (const value of ['', '1000', '1,000', '45000']) assert.equal(run(value), '');
  assert.match(run('nonnumeric'), /number/);
  run('1,000', 'change'); assert.equal(input.value, '1000');
  form.matches = () => false;
  input.error = '';
  assert.equal(run('600'), '');
});
