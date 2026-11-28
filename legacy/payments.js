qpp_containers = []; to_list = []; to_totals = [];


/* strip non number from ammount */
document.addEventListener('DOMContentLoaded', function (event) {
	var x = document.getElementsByName("amount");
	if (null !== x) {
		qpp_convert_commas(x)
	}
	var y = document.getElementsByName("otheramount");
	if (null !== y) {
		qpp_convert_commas(y)
	}


})

function qpp_convert_commas(x) {
	var i;
	for (i = 0; i < x.length; i++) {
		x[i].addEventListener(
			'blur',
			function () {
				this.value = this.value.trim();
				if('other' == this.value ){
					return;
				}
				let result = this.value.replace(/[^\d.]/g, '');
				if (/[,]\d{2}$/.test(this.value)) {
					result = result.replace(/(\d{2})$/, '.$1');
				}
				this.value = result;
			},
			false
		);
	}

}


function qppclear(thisfield, defaulttext) {if (thisfield.value == defaulttext) {thisfield.value = "";}}
function qpprecall(thisfield, defaulttext) {if (thisfield.value == "") {thisfield.value = defaulttext;}}

/*
	Add Conformaty
*/
jQuery('document').ready(function() {

	$ = jQuery;

	for (i = 0; i < to_list.length; i++) {
		qpp_containers.push($(to_list[i]).find('p.pay-button input').get(0));

		$(to_list[i]).qpp();
	}

	$("select option:selected").click();

});

function qppcheck(form) {
    form.find("#qppchecking").show();
    form.find(".submit").hide();
}

function qppuncheck(form) {
    form.find("#qppchecking").hide();
    form.find(".submit").show();
}

function handleValidationResponse(e,f) {
	fp = f.closest('.qpp-style');
	var element = '';
	if (typeof e === 'object') {
		if (e.responseJSON === undefined) {
			if (e.responseText === undefined) {
				/*
					Normalize so that it works even if the handling is wrong
				*/
				var obj = {'responseJSON':e}
				e = obj;
			} else {
				e.responseJSON = JSON.parse(e.responseText);
			}
		}
	} else {
		var obj = {'responseJSON':JSON.parse(e)};
		e = obj;
	}
	if (e.responseJSON) {
		data = e.responseJSON;
		if (data.errors.length) { // errors found
			/* Remove all prior errors */
			f.find('input[type=text]').css('border-color','');

			// Display error header
			// Check if header exists:
			if (!fp.find('.qpp-header').length) {
				f.prepend("<h2 class='qpp-header' id='qpp_reload'></h2>")
			}
			if (!fp.find('.qpp-blurb').length) {
				fp.find('.qpp-header').after("<p class='qpp-blurb'></p>");
			}
			fp.find('.qpp-header').css('color',data.error_color).html(data.display);
			fp.find('.qpp-blurb').css('color',data.error_color).html(data.blurb);
			fp.find('.qpp-terms').css('color',data.error_color);

			for (i = 0; i < data.errors.length; i++) {
				error = data.errors[i];
				element = f.find('[name='+error.name+']');
				if (element.length) element.css({'outline':'1px solid '+data.error_color});
			}

			/*
				Scroll To Top Of Form
			*/
			qppuncheck(f);
			$('html, body').animate({
				scrollTop: Math.max(fp.offset().top - 100,0),
			}, 300);
		} else {
			/*
				Successful validation!

				Disable this callback and officially submit the form.
			*/
			if (data.hasOwnProperty('ic')) {

				/*
					return the data.ic object
				*/
				return data;

			} else if (data.redirect) {
				/*
				 * Stripe. There is no form to post, only somewhere to send the
				 * customer, so go there. Checked before the form handling below,
				 * which looks for a form this response does not contain.
				 */
				f.hide();
				f.parent().find('.qpp-loading').show();
				window.location.href = data.redirect;
			} else {
				// Hide form, show loading screen
				f.hide();
				f.parent().find('.qpp-loading').show();

				/*
					Scroll To Top Of Form
				*/
				$('html, body').animate({
					scrollTop: Math.max(fp.offset().top - 100,0),
				}, 300);

				f.unbind('submit');

				// Invoke submit
				container = $('<div style="display: none;" class="hidden-form"></div>');
				// Parsed into a detached document, so nothing in it runs until the form is placed.
				container.append($($.parseHTML(data.html, null, false)).find('form'));
				f.append(container);

				f.find('.hidden-form form').submit();
			}
		}
	} else {
		// Catastrophic error... no handler for this.
	}

	return false;
}
function qpp_show_form(el) {
	if (el.length) {
		$('html:not(:animated), body:not(:animated)').animate({
			scrollTop: el.offset().top - 155
		}, 800);
	}
}

function qppcheck() {
    $ = jQuery;
    $("#qppchecking").show();
    $(".submit").hide();
}

function refreshNonce(callback) {
	// Simple check if we can refresh the nonce
	if (typeof qpp_data === 'undefined' || !qpp_data.ajax_url) {
		if (typeof callback === 'function') callback();
		return;
	}
	
	// Check if we have a nonce field
	if ($('#qpp_payment_nonce').length === 0) {
		if (typeof callback === 'function') callback();
		return;
	}
	
	$.post(qpp_data.ajax_url, {      //POST request
		action: "qpp_refresh_nonce"
	}, function(response) {            //callback
		if (response && response.data && response.data.nonce) {
			$('#qpp_payment_nonce').val(response.data.nonce);
		}
		// Always call the callback when done, regardless of success
		if (typeof callback === 'function') callback();
	}).fail(function() {
		// Always call the callback when done, even on failure
		if (typeof callback === 'function') callback();
	});
}

function validateForm(ev) {
	var f = $(this);
	var c = f.find('input[clicked=true]');

	if (window.qpp_premium && qpp_premium.submitsNormally && qpp_premium.submitsNormally(c)) {
		return true;
	}

	qppcheck(f);
	// reset the buttons' clicked state
	f.find("input[type=image],input[type=submit]").removeAttr("clicked");

	// Process the form directly without refreshing the nonce
	// The nonce should already be refreshed by interaction

	// Intercept request and handle with AJAX
	var fd = $(f).serialize();
	fd += '&' + c.attr('name') + '=' + c.val() + '&action=qpp_validate_form';
	
	$.post(qpp_data.ajax_url, fd, function(e) {
		handleValidationResponse(e, f);
	}, 'JSON');

	ev.preventDefault();
	return false;
}

jQuery(document).ready(function() {
	$ = jQuery;
	
	if (typeof qpp_data === 'undefined' || !qpp_data.ajax_url) {
		console.error('qpp_data.ajax_url is not available. Nonce refresh functionality will not work.');
	}


	/*
		Scroll to .qpp-complete
	*/
	qpp_show_form($('.qpp-complete'));

	// Refresh nonce when user interacts with the form
	// This helps prevent nonce validation failures due to cached pages
	var nonceRefreshTimer;
	$('.qpp-style form').on('focus click', 'input, select, textarea', function(e) {
		// Debounce the nonce refresh to avoid too many requests
		clearTimeout(nonceRefreshTimer);
		nonceRefreshTimer = setTimeout(function() {
			refreshNonce();
		}, 500);
	});

	/*
		Add in some catches to detect which button was clicked in a form!
	*/
	$(".qpp-style input[type=submit], .qpp-style input[type=image]").click(function() {
		$("input[type=submit]", $(this).parents("form")).removeAttr("clicked");
		$(this).attr("clicked", "true");
	});

	/*
		Fix all fields which have a value (Normally from reloads or back buttons)
	*/
	if (typeof qpp_ic !== 'undefined') {

		/*
			Set up Paypal

		*/

		buttons = [];
		if (qpp_containers.length > 0) {
			for (i in qpp_containers) {

				buttons.push({'button':qpp_containers[i],'click':function(event) {

					var x = paypal.checkout;
					event.preventDefault();
					/*
						Open modal
					*/
					paypal.checkout.initXO();

					/*
						Collect Important Data
					*/
					$target = event.target;
					c = $($target);
					$ = jQuery;
					form = c.closest('form');
					f = form.get(0);

					var k = form.closest('div');
					k.find('form').hide();
					k.find('.qpp-validating-form').show();

					var fd = $(form).serialize();
					fd += '&' + c.attr('name') + '=' + c.val() + '&action=qpp_validate_form';
					$.ajax({
						type:'POST',
						url:qpp_data.ajax_url,
						data:fd,
						success:function(e) {
							var data = handleValidationResponse(e,form);

							if (data) {

								/*
									Call .startFlow()
								*/
								k.find('.qpp-validating-form').hide();
								k.find('.qpp-processing-form').show();

								paypal.checkout.startFlow(data.ic.token);
							} else {

								k.find('.qpp-validating-form, .qpp-processing-form').hide();
								if (e.success == false) {
									form.show();
								}

								paypal.checkout.closeFlow();
							}
						},
						error:function(e) {
							k.find('.qpp-validating-form, .qpp-processing-form').hide();
							form.show();
							paypal.checkout.closeFlow();
						},
						dataType:'JSON'
					});
				}});
			}
			paypal.checkout.setup(qpp_ic.id,{
				environment:qpp_ic.environment.toLowerCase(),
				buttons:buttons
			});
		}

		$('.qpp-style form').submit(function() {
			var c = f.find('input[clicked=true]');

			if (window.qpp_premium && qpp_premium.submitsNormally && qpp_premium.submitsNormally(c)) return true;

			return false;
		});
	} else {
		$('.qpp-style form').submit(validateForm);
	}


	jQuery('.qpp_label_tiny').find('input, textarea').focus(function() {
		$(this).closest('.qpp_label_tiny').addClass('qpp_input_content');
	});
	jQuery('.qpp_label_tiny').find('input, textarea').blur(function() {
		if (!$(this).val()) {
			$(this).closest('.qpp_label_tiny').removeClass('qpp_input_content');
		}
	});
	jQuery('.qpp_label_tiny').find('input, textarea').change(function() {
		if (!$(this).val()) {
			$(this).closest('.qpp_label_tiny').removeClass('qpp_input_content');
		} else {
			$(this).closest('.qpp_label_tiny').addClass('qpp_input_content');
		}
	});

	/*
		Apply content classes to tiny inputs for existing content
	*/
	jQuery('.qpp_label_tiny').find('input, textarea').each(function() {
		if ($(this).val()) {
			$(this).closest('.qpp_label_tiny').addClass('qpp_input_content');
		}
	});
});

(function ( $ ) {

	var commands = {'updateTotal':updateTotal,'getFields':getFields,'showOther':showOther,'hideOther':hideOther};
	var form = {}, fields = {};


	/*
		Function: Initialize
		@Description	The plugin psuedo-constructor
	*/
	function initialize() {

		var instance = $(this).attr('id');

		$(this).data('instance',instance);
		form[instance] = $(this);
		fields[instance] = {};

		// Set up price factoring elements
		form[instance].find('select, input').each(function() {


			// Give the parent form id as unique ID
			$(this).data("instance",instance);

			// if the input is a submit button, exit
			if ($(this).attr('type') == "submit") return;

			// If the input is a radio or checkbox create an object for the group instead of the element
			if ($(this).attr('type') == "radio" || $(this).attr('type') == "checkbox") {
				// add click to updateTotal
				$(this).click(updateTotal);

				// check if this group exists already
				if (!fields[instance][this.name]) fields[instance][this.name] = form[instance].find("[name='"+this.name+"']");
				else return;
			} else {

				// add keyup to change TEXT elements
				if ($(this).attr('type') == 'text') $(this).keyup(updateTotal);
				else {
					// add change event to drop downs
					$(this).change(updateTotal);
				}

				// append field to the fields object.
				fields[instance][this.name] = $(this);
			}
		});

		/*
			Set up the 'otheramount' drop box
		*/
		var f = fields[instance];
		if (f.use_other_amount !== undefined) {

			/*
				Set up the onchange option
			*/
			if (f.amount.prop("tagName").toLowerCase() == 'select') {

				/*
					Has an other amount field
				*/
				if (f.use_other_amount == 'true' || f.amount.qpp_value() == 'other') {
					showOther.apply($(this).data('instance'));
				} else {
					hideOther.apply($(this).data('instance'));
				}

			} else {
				// Radio
				f.amount.change(function() {
					if (this.value == 'other') {
						f.use_other_amount.val('true');
						f.otheramount.focus();
						showOther.apply($(this).data('instance'));
						updateTotal.apply(f.otheramount.get(0));
					} else {
						f.otheramount.val('');
						f.otheramount.blur();
						f.use_other_amount.val('false');
						hideOther.apply($(this).data('instance'));
						updateTotal.apply(f.otheramount.get(0));
					}
				});

				f.otheramount.focus(function(event) {
					// Create indicator
					if (f.amount.qpp_value() != 'otheramount') {
						/*
							Check the other radio button
						*/
						f.amount.prop('checked','false');
						f.amount.filter('[value=otheramount]').prop('checked','true');
						f.use_other_amount.val('true');
						updateTotal.apply(f.otheramount.get(0));
					}
				});
			}
		}

		// Paid features (slider and so on) set themselves up from payments__premium_only.js.
		if (window.qpp_premium && qpp_premium.init) {
			qpp_premium.init(form[instance], function() { updateTotal.apply($('#'+instance)); });
		}

		// Update Amount
		updateTotal.apply(this);

	}

	/*
		@Method	formatMoney
		@Description	Formats numbers into money notation
	*/
	function formatMoney(n, c, d, t){
		var c = isNaN(c = Math.abs(c)) ? 2 : c,
			d = d == undefined ? "." : d,
			t = t == undefined ? "," : t,
			s = n < 0 ? "-" : "",
			i = parseInt(n = Math.abs(+n || 0).toFixed(c)) + "",
			j = (j = i.length) > 3 ? j % 3 : 0;
		return s + (j ? i.substr(0, j) + t : "") + i.substr(j).replace(/(\d{3})(?=\d)/g, "$1" + t) + (c ? d + Math.abs(n - i).toFixed(c).slice(2) : "");
	}

	/*
		@Method checkOther
		@Description	Checks the status of the other input
	*/
	function checkOther(f) {

		var instance = f.amount.data('instance');

		if (f.amount.qpp_value() == 'other') {
			showOther.apply(instance);
		} else {
			hideOther.apply(instance);
		}

	}

	/*
		@Method	updateTotal
		@Description	updates the total on live-updates
	*/
	function updateTotal() {

		var instance = $(this).data('instance');
		var f = fields[instance];
		var P = window.qpp_premium || {};

		if (typeof f.use_other_amount !== 'undefined') checkOther(f);

		// Multiple products and combined amounts come from payments__premium_only.js.
		var AMT = P.amount ? P.amount(f) : undefined;

		if (AMT === undefined) {
			if (f.use_other_amount !== undefined && f.use_other_amount.val() == 'true') {
				AMT = f.otheramount.qpp_value();
			} else {
				AMT = f.amount.qpp_value();
			}
			AMT = parseFloat(String(AMT).replace(/^\D+/g, "")) || 0;
		}

		// Quantity
		var QTY = 1;

		if (f.quantity) {
			QTY = parseInt(f.quantity.qpp_value()) || 1;
		}

		// Sub Total
		var SUB		= QTY * AMT;
		// Coupons and postage come from payments__premium_only.js.
		var DISC	= P.discount ? P.discount(f, SUB, $('#'+instance), formatMoney) : 0;
		var POSTAGE	= P.postage ? P.postage(f, SUB) : 0;

		var TOTAL = Number(POSTAGE) + Number(SUB);

		// Apply the discount (will equal zero if no coupon is activated)
		TOTAL	= TOTAL - DISC;

		f.total.val(formatMoney(TOTAL));

	}

	/*
		@Method	getFields
		@Description	Public method.
	*/
	function getFields() {
		return fields[this];
	}

	/*
		@Method showOther
		@Description	Shows the 'otheramount' input
	*/
	function showOther() {
		var f = fields[this];
		f.use_other_amount.val('true');
		f.otheramount.show();
	}

	/*
		@Method hideOther
		@Description	Hides the 'otheramount' input
	*/
	function hideOther() {
		var f = fields[this];
		f.use_other_amount.val('false');
		f.otheramount.hide();
		f.otheramount.val('').blur();
	}

	/*
		@Method	.fn.qpp
		@Description	Plugin definition
	*/
	$.fn.qpp = function() {
		if (typeof arguments[0] === 'string') {

            var property = arguments[1];

            //remove the command name from the arguments
            var args = Array.prototype.slice.call(arguments);
            args.splice(0, 1);

            x = commands[arguments[0]].apply(this.data('instance'), args);
			return x;
        }
        else {
			initialize.apply(this, arguments);
        }

		return $(this);

	}

	/*
		@Method	fn.qpp_value
		@Description	Gets the value of Text, Hidden, Radio, Checkbox, Select elements in 1 call.
	*/
	$.fn.qpp_value = function() {

		// get the value whether its a radio or text
		if ($(this).attr('type') == 'radio' || $(this).attr('type') == 'checkbox') {
			return $(this).filter(':checked,:selected').val();
		}

		return $(this).val();

	}
}( jQuery ));
