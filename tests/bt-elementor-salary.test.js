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
  const message = 'Por favor, indique su salario anual antes de impuestos (por ejemplo, 45,000).';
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

for (const [name, message] of [
  ['Connect with team form', 'Please enter your yearly salary before taxes (for example 45,000).'],
  ['Formulario de conexión con el equipo', 'Por favor, indique su salario anual antes de impuestos (por ejemplo, 45,000).'],
]) {
  const page = required => {
    const listeners = {};
    const document = { querySelectorAll: () => [], addEventListener: (type, cb) => { listeners[type] = cb; } };
    vm.runInNewContext(source, { document });
    const input = { type: 'number', required, value: '', error: '', matches: () => true, setAttribute() {}, setCustomValidity(v) { this.error = v; }, reportValidity() {} };
    const form = { matches: selector => selector.includes('name="' + name + '"'), getAttribute: () => name, querySelector: () => input };
    input.form = form;
    return (value, type = 'submit') => {
      let blocked = false;
      input.value = value;
      listeners[type]({ target: type === 'submit' ? form : input, preventDefault() { blocked = true; }, stopImmediatePropagation() {} });
      return { error: input.error, blocked };
    };
  };
  const blanks = ['', ' ', '\t', '\u00a0', '\u0085', '\u180e', '\u3000', '\ufeff', ' \u00a0 '];

  test('required salary refuses blank and whitespace-only: ' + name, () => {
    const run = page(true);
    for (const value of blanks) {
      assert.equal(run(value, 'input').error, message, JSON.stringify(value));
      assert.deepEqual(run(value), { error: message, blocked: true }, JSON.stringify(value));
    }
    assert.deepEqual(run('45,000'), { error: '', blocked: false });
  });

  test('optional salary accepts blank and whitespace-only: ' + name, () => {
    const run = page(false);
    for (const value of blanks) assert.deepEqual(run(value), { error: '', blocked: false }, JSON.stringify(value));
    assert.deepEqual(run('600'), { error: message, blocked: true });
  });

  test('decimal comma is not read as thousands: ' + name, () => {
    const run = page(true);
    for (const value of ['999,99', '1000,50']) assert.deepEqual(run(value), { error: message, blocked: true }, value);
    assert.deepEqual(run('1,234,567.89'), { error: '', blocked: false });
  });
}
