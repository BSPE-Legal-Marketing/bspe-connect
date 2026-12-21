/* BT Law's Elementor Connect form: the server enforces the same rule. */
(function () {
	'use strict';
	var formSelector = 'form.elementor-form[name="Connect with team form"], form.elementor-form[name="Formulario de conexión con el equipo"]';
	var fieldSelector = '[name="form_fields[salary]"]';
	var message = 'Please enter your yearly salary before taxes (for example 45,000).';
	function clean(value) { return value.replace(/[\s\u0085\u180e$,]/g, ''); }
	function setup(input) {
		if (!input || !input.form || !input.form.matches(formSelector)) { return false; }
		// Elementor renders a number input, which cannot accept currency formatting.
		if (input.type === 'number') { input.type = 'text'; input.setAttribute('inputmode', 'decimal'); }
		return true;
	}
	function validate(input, normalize) {
		if (!setup(input)) { return true; }
		var raw = input.value.replace(/^[\s\u0085\u180e]+|[\s\u0085\u180e]+$/g, '');
		var value = clean(raw);
		var error = '';
		var salaryMessage = input.form.getAttribute && input.form.getAttribute('name') === 'Formulario de conexión con el equipo'
			? 'Por favor, indique su salario anual antes de impuestos (por ejemplo, 45,000).' : message;
		if (raw === '') {
			// As a text input, a lone space would satisfy the browser's own required check.
			if (input.required) { error = salaryMessage; }
		} else if (!/^-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/.test(value)) { error = 'Please enter a number.'; }
		// A comma not followed by three digits is a decimal comma: 999,99 is not 99999.
		else if (value.charAt(0) === '-' || value.split('.')[0].replace(/^0+/, '').length < 4 || /,(?!\d{3}(?!\d))/.test(raw.replace(/[\s\u0085\u180e$]/g, ''))) {
			error = salaryMessage;
		}
		input.setCustomValidity(error);
		if (normalize && !error && raw !== '') { input.value = value; }
		return !error;
	}
	document.querySelectorAll(formSelector.split(', ').map(function (selector) { return selector + ' ' + fieldSelector; }).join(', ')).forEach(setup);
	document.addEventListener('focusin', function (event) {
		if (event.target.matches(fieldSelector)) { setup(event.target); }
	}, true);
	document.addEventListener('input', function (event) {
		if (event.target.matches(fieldSelector)) { validate(event.target, false); }
	}, true);
	document.addEventListener('change', function (event) {
		if (event.target.matches(fieldSelector)) { validate(event.target, true); }
	}, true);
	document.addEventListener('submit', function (event) {
		if (!event.target.matches(formSelector)) { return; }
		var input = event.target.querySelector(fieldSelector);
		if (input && !validate(input, true)) {
			event.preventDefault();
			event.stopImmediatePropagation();
			input.reportValidity();
		}
	}, true);
}());
