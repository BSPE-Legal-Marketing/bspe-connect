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

test('Spanish form and exact threshold', () => {
  const listeners = {};
  const document = { querySelectorAll: () => [], addEventListener: (name, cb) => { listeners[name] = cb; } };
  vm.runInNewContext(source, { document });
  const name = 'Formulario de conexión con el equipo';
  const form = { matches: selector => selector.includes('name="' + name + '"'), getAttribute: () => name };
  const input = { form, type: 'text', value: '', error: '', matches: () => true, setAttribute() {}, setCustomValidity(v) { this.error = v; }, reportValidity() {} };
  const run = value => { input.value = value; listeners.input({target: input}); return input.error; };
  const message = 'Por favor, introduzca su salario anual antes de impuestos (por ejemplo, 45,000).';
  for (const value of ['600', '999.6', '999.99999999999999', '000999.99999999999999']) assert.equal(run(value), message, value);
  for (const value of ['1000', '0001000.0', '', '\u00a0', '\u0085', '\u180e', '\ufeff']) assert.equal(run(value), '', value);
});

test('English form compares exact decimal values', () => {
  const listeners = {};
  const document = { querySelectorAll: () => [], addEventListener: (name, cb) => { listeners[name] = cb; } };
  vm.runInNewContext(source, { document });
  const form = { matches: () => true, getAttribute: () => 'Connect with team form' };
  const input = { form, type: 'text', value: '999.99999999999999', matches: () => true, setAttribute() {}, setCustomValidity(v) { this.error = v; } };
  listeners.input({target: input});
  assert.equal(input.error, 'Please enter your yearly salary before taxes (for example 45,000).');
});
