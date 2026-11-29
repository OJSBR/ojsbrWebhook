/**
 * @file plugins/generic/ojsbrWebhook/js/settings.js
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Endpoints of the webhook settings form: add, remove and test one, and the "all events"
 * switch. The form is loaded in a modal each time it is opened, so the handlers are
 * delegated and bound once per page.
 */
(function($) {
	'use strict';

	if (!$ || window.ojsbrWebhookSettingsBound) {
		return;
	}
	window.ojsbrWebhookSettingsBound = true;

	var formSelector = '#ojsbrWebhookSettingsForm';

	/**
	 * Every input of an endpoint is named field[row] or field[row][]; a new row gets a new key.
	 */
	function renameRow(row, index) {
		row.find('input').each(function() {
			var input = $(this);
			input.attr('name', input.attr('name').replace(/^([^\[]+)\[[^\]]*\]/, '$1[' + index + ']'));
		});
	}

	$(document).on('click', formSelector + ' #ojsbrWebhookAddEndpoint', function(e) {
		e.preventDefault();
		var list = $(this).closest('form').find('#ojsbrWebhookEndpoints');
		var template = list.find('.ojsbrWebhookEndpoint').last();
		var row = template.clone();
		renameRow(row, 'new' + Date.now());
		row.find('input:text').val('');
		row.find('input:checkbox').each(function() {
			// The defaults of a blank row: active, on the defaults of the template's events.
			$(this).prop('checked', this.defaultChecked);
		});
		row.find('.ojsbrWebhookTestResult').text('');
		list.append(row);
		row.find('.ojsbrWebhookAllEvents').trigger('change');
	});

	$(document).on('click', formSelector + ' .ojsbrWebhookRemoveEndpoint', function(e) {
		e.preventDefault();
		var rows = $(this).closest('#ojsbrWebhookEndpoints').find('.ojsbrWebhookEndpoint');
		var row = $(this).closest('.ojsbrWebhookEndpoint');
		if (rows.length > 1) {
			row.remove();
		} else {
			// The last endpoint is emptied, so there is always one to fill in.
			row.find('input:text').val('');
		}
	});

	$(document).on('change', formSelector + ' .ojsbrWebhookAllEvents', function() {
		$(this).closest('.ojsbrWebhookEndpoint').find('.ojsbrWebhookEvents').toggleClass('ojsbrWebhookAllChecked', this.checked);
	});

	$(document).on('click', formSelector + ' .ojsbrWebhookTestEndpoint', function(e) {
		e.preventDefault();
		var button = $(this);
		var form = button.closest('form');
		var row = button.closest('.ojsbrWebhookEndpoint');
		var result = row.find('.ojsbrWebhookTestResult');

		button.prop('disabled', true);
		result.text(form.data('testing')).removeClass('ojsbrWebhookTestOk ojsbrWebhookTestError');

		$.ajax({
			url: form.data('testUrl'),
			method: 'POST',
			dataType: 'json',
			data: {
				csrfToken: form.find('input[name="csrfToken"]').val(),
				url: row.find('input[name^="endpointUrl"]').val(),
				secret: row.find('input[name^="endpointSecret"]').val(),
				event: row.find('.ojsbrWebhookTestEventSelect').val()
			}
		})
			.done(function(response) {
				var ok = response && response.status === true;
				result.text(response && response.content ? response.content : form.data('testFailed'))
					.addClass(ok ? 'ojsbrWebhookTestOk' : 'ojsbrWebhookTestError');
			})
			.fail(function(xhr) {
				result.text(form.data('testFailed') + ' ' + xhr.status).addClass('ojsbrWebhookTestError');
			})
			.always(function() {
				button.prop('disabled', false);
			});
	});
})(window.jQuery);
