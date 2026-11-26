/* global fapshiAdminData, ajaxurl */
(function ($) {
	var s = fapshiAdminData.strings;

	// Copy webhook URL to clipboard.
	$(document).on('click', '#fapshi-copy-webhook', function () {
		var input = document.getElementById('fapshi-webhook-url');
		if (!input) { return; }
		input.select();
		if (navigator.clipboard) {
			navigator.clipboard.writeText(input.value);
		} else {
			document.execCommand('copy');
		}
		var $btn = $(this);
		$btn.text(s.copied);
		setTimeout(function () {
			$btn.text(s.copy);
		}, 2000);
	});

	function showGuide($result, message, guide) {
		var $link = $('<a>').attr({ href: guide, target: '_blank', rel: 'noopener noreferrer' })
			.text(s.activateDirectPay);
		$result.empty().append(document.createTextNode(message + ' ')).append($link)
			.css('color', '#d63638');
	}

	// Retry direct pay AJAX.
	$(document).on('click', '#fapshi-retry-direct-pay', function () {
		var $btn    = $(this);
		var $result = $('#fapshi-retry-result');
		$btn.prop('disabled', true);
		$result.text(s.retrying).css('color', '');

		$.post(ajaxurl, {
			action:   'fapshi_wc_retry_direct_pay',
			_wpnonce: $btn.data('nonce')
		})
		.done(function (res) {
			if (res.success) {
				$result.text(res.data.message).css('color', '#00a32a');
				$btn.closest('tr').fadeOut(600);
			} else {
				if (res.data && res.data.guide) {
					showGuide($result, res.data.message, res.data.guide);
				} else {
					$result.text(res.data.message).css('color', '#d63638');
				}
				$btn.prop('disabled', false);
			}
		})
		.fail(function () {
			$result.text(s.requestFailed).css('color', '#d63638');
			$btn.prop('disabled', false);
		});
	});

	// Test connection AJAX.
	$(document).on('click', '#fapshi-test-connection', function () {
		var $btn    = $(this);
		var $result = $('#fapshi-test-result');
		$btn.prop('disabled', true);
		$result.text(s.testing).css('color', '');

		// Test what is on screen, so unsaved changes (mode, credentials) are honoured.
		var live   = $('#woocommerce_fapshi_go_live').is(':checked');
		var prefix = live ? '#woocommerce_fapshi_live_' : '#woocommerce_fapshi_test_';

		$.post(ajaxurl, {
			action:       'fapshi_wc_test_connection',
			_wpnonce:     $btn.data('nonce'),
			go_live:      live ? 'yes' : 'no',
			api_user:     $(prefix + 'api_user').val() || '',
			api_key:      $(prefix + 'api_key').val() || '',
			payment_mode: $('#woocommerce_fapshi_payment_mode').val() || ''
		})
		.done(function (res) {
			if (res.success) {
				if (res.data && res.data.directPayWarning && res.data.guide) {
					showGuide($result, res.data.message, res.data.guide);
				} else {
					$result.text(res.data.message).css('color', '#00a32a');
				}
			} else {
				$result.text(res.data.message).css('color', '#d63638');
			}
		})
		.fail(function () {
			$result.text(s.requestFailed).css('color', '#d63638');
		})
		.always(function () {
			$btn.prop('disabled', false);
		});
	});
}(jQuery));
