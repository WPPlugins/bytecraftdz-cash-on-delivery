/* ByteCraftDZ Cash on Delivery for WooCommerce - admin */
jQuery(function ($) {
	'use strict';

	// Color pickers.
	$('.dzcod-color').wpColorPicker();

	// Sortable form fields.
	$('.dzcod-sortable').sortable({
		handle: '.dzcod-handle',
		axis: 'y',
		helper: function (e, tr) {
			var $orig = tr.children();
			var $helper = tr.clone();
			$helper.children().each(function (i) { $(this).width($orig.eq(i).width()); });
			return $helper;
		}
	});

	// Add a custom field row.
	$('.dzcod-add-field').on('click', function () {
		var key = 'custom_' + Date.now().toString(36);
		var html = $('#tmpl-dzcod-field-row').html().replace(/__KEY__/g, key);
		var $row = $(html);
		$('.dzcod-sortable').append($row);
		$row.find('input[type="text"]').first().trigger('focus');
		toggleOptions($row.find('.dzcod-custom-type'));
	});

	// Remove a custom field row.
	$(document).on('click', '.dzcod-remove-field', function () {
		$(this).closest('tr').remove();
	});

	// Show the options box only for dropdown / radio custom fields.
	function toggleOptions($select) {
		$select.each(function () {
			var show = ['select', 'radio'].indexOf($(this).val()) !== -1;
			$(this).siblings('.dzcod-custom-options').toggle(show);
		});
	}
	toggleOptions($('.dzcod-custom-type'));
	$(document).on('change', '.dzcod-custom-type', function () { toggleOptions($(this)); });

	// Shipping: apply default prices to every wilaya.
	$('.dzcod-fill-rates').on('click', function () {
		var home = $('input[name="dzcod[shipping][default_home]"]').val();
		var desk = $('input[name="dzcod[shipping][default_desk]"]').val();
		$('.dzcod-rate-home').val(home);
		$('.dzcod-rate-desk').val(desk);
	});

	// Shipping: toggle all wilayas.
	$('.dzcod-toggle-all').on('change', function () {
		$('.dzcod-rate-active').prop('checked', this.checked);
	});
});

// Delivery prices section follows its checkbox.
jQuery(function ($) {
	$('input[name="dzcod[shipping][enable_prices]"][type="checkbox"]').on('change', function () {
		$('.dzcod-prices-section').toggle(this.checked);
	});
});
