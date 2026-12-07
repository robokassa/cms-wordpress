(function ($) {
	'use strict';

	$(document.body).on('change.robokassa', 'form.checkout input[name="payment_method"]', function () {
		$(document.body).trigger('update_checkout');
	});

	$(function () {
		var params = new URLSearchParams(window.location.search);
		var requested = String(params.get('payment_method') || '').toLowerCase();
		var methods = window.robokassaCheckoutMethods || [];
		var target = methods.find(function (method) {
			return method.gateway_id === requested || String(method.alias || '').toLowerCase() === requested;
		});
		var gateway = target ? target.gateway_id : (params.get('source') === 'robokassa_widget' ? 'robokassa' : '');
		if (gateway) {
			$('form.checkout input[name="payment_method"]').filter(function () {
				return this.value === gateway && !this.disabled;
			}).prop('checked', true).trigger('change');
		}
	});
}(jQuery));
