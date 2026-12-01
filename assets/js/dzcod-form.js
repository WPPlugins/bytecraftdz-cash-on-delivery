/* ByteCraftDZ Cash on Delivery for WooCommerce - front-end form */
(function () {
	'use strict';

	var D = window.dzcodData || {};
	var T = D.i18n || {};
	var S = D.settings || {};
	var startTime = Date.now();

	function $(sel, ctx) { return (ctx || document).querySelector(sel); }
	function $$(sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); }

	function formatPrice(n) {
		var c = D.currency || {};
		var dec = parseInt(c.decimals, 10) || 0;
		var parts = Math.abs(n).toFixed(dec).split('.');
		parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, c.thousSep || ' ');
		var num = (n < 0 ? '-' : '') + parts.join(c.decSep || '.');
		var sym = c.symbol || '';
		switch (c.position) {
			case 'left': return sym + num;
			case 'left_space': return sym + ' ' + num;
			case 'right': return num + sym;
			default: return num + ' ' + sym;
		}
	}

	function esc(s) {
		return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
	}

	function updateCartCount(count) {
		if (!S.cartCountSelector) return;
		$$(S.cartCountSelector).forEach(function (el) { el.textContent = count; });
	}

	function initForm(wrap) {
		var form = $('form', wrap);
		var P;
		try { P = JSON.parse(wrap.getAttribute('data-product')); } catch (e) { return; }

		var state = { variation: null };
		var qtyInput = $('[name="quantity"]', form);
		var wilayaSel = $('select[name="wilaya"]', form);
		var communeSel = $('.dzcod-commune-select', form);
		var communeTxt = $('.dzcod-commune-text', form);
		var submitBtn = $('.dzcod-submit', form);
		var msgBox = $('.dzcod-message', form);
		var isVariable = P.type === 'variable';
		var isCart = P.type === 'cart';

		// ---------------------------------------------------------------
		// Variations
		// ---------------------------------------------------------------
		function selectedAttributes() {
			var out = {};
			$$('.dzcod-attr', form).forEach(function (el) {
				var input = $('.dzcod-attr-input, .dzcod-attr-select', el);
				out[el.getAttribute('data-attr')] = input ? input.value : '';
			});
			return out;
		}

		function findVariation(sel) {
			var list = P.variations || [];
			for (var i = 0; i < list.length; i++) {
				var v = list[i], ok = true;
				for (var key in sel) {
					if (!sel[key]) return null;
					var val = v.attributes[key];
					if (val !== '' && val !== undefined && val !== sel[key]) { ok = false; break; }
				}
				if (ok) return v;
			}
			return null;
		}

		// Is there a purchasable variation for this option, given the other selections?
		function optionAvailable(attrKey, value, sel) {
			var list = P.variations || [];
			return list.some(function (v) {
				if (!v.inStock || !v.purchasable) return false;
				for (var key in sel) {
					var want = key === attrKey ? value : sel[key];
					if (!want) continue;
					var val = v.attributes[key];
					if (val !== '' && val !== undefined && val !== want) return false;
				}
				return true;
			});
		}

		var gallery = null;
		function galleryImg() {
			if (gallery !== null) return gallery;
			var scope = wrap.closest('.product') || document;
			var img = $('.woocommerce-product-gallery__image img, .woocommerce-product-gallery img', scope);
			gallery = img ? { img: img, src: img.getAttribute('src'), srcset: img.getAttribute('srcset') } : false;
			return gallery;
		}

		function updateGallery(v) {
			if (!S.updateGalleryImage) return;
			var g = galleryImg();
			if (!g) return;
			if (v && v.image) {
				g.img.setAttribute('src', v.image);
				if (v.srcset) g.img.setAttribute('srcset', v.srcset); else g.img.removeAttribute('srcset');
			} else {
				g.img.setAttribute('src', g.src);
				if (g.srcset) g.img.setAttribute('srcset', g.srcset);
			}
		}

		// Main product price (the "min – max" range) replaced by the selected variation's price.
		var mainPrice = null;
		function mainPriceEl() {
			if (mainPrice !== null) return mainPrice;
			var scope = wrap.closest('.product') || document;
			var el = $$('p.price, .wp-block-woocommerce-product-price, .wc-block-components-product-price', scope).filter(function (e) {
				return !e.closest('.dzcod-wrap') && !e.closest('ul.products, .related, .upsells');
			})[0];
			mainPrice = el ? { el: el, html: el.innerHTML } : false;
			return mainPrice;
		}

		function updatePrice(v) {
			var p = mainPriceEl();
			if (!p) return;
			if (v && v.priceHtml) {
				p.el.innerHTML = v.priceHtml;
			} else if (v) {
				p.el.innerHTML = (v.regular > v.price ? '<del>' + formatPrice(v.regular) + '</del> ' : '') + '<ins>' + formatPrice(v.price) + '</ins>';
			} else {
				p.el.innerHTML = p.html;
			}
		}

		function refreshVariation() {
			var sel = selectedAttributes();
			state.variation = findVariation(sel);

			$$('.dzcod-attr', form).forEach(function (el) {
				var key = el.getAttribute('data-attr');
				var label = $('.dzcod-attr-value', el);
				var chosen = '';
				$$('.dzcod-swatch', el).forEach(function (b) {
					var val = b.getAttribute('data-value');
					var active = val === sel[key];
					b.classList.toggle('is-active', active);
					b.classList.toggle('is-disabled', !optionAvailable(key, val, sel));
					if (active) chosen = b.getAttribute('title');
				});
				var select = $('.dzcod-attr-select', el);
				if (select) {
					$$('option', select).forEach(function (o) {
						if (o.value) o.disabled = !optionAvailable(key, o.value, sel);
					});
					if (select.value) chosen = select.options[select.selectedIndex].text;
				}
				if (label) label.textContent = chosen;
			});

			var v = state.variation;
			$('[name="variation_id"]', form).value = v ? v.id : '';
			if (v) clearError($('.dzcod-variations', form));
			updateGallery(v);
			updatePrice(v);
			clampQty();
			update();
		}

		function addSwatchImages() {
			if (!S.variationImages) return;
			var first = $('.dzcod-attr', form);
			if (!first) return;
			var key = first.getAttribute('data-attr');
			$$('.dzcod-swatch', first).forEach(function (b) {
				var val = b.getAttribute('data-value');
				var match = (P.variations || []).filter(function (v) { return v.attributes[key] === val && v.thumb; })[0];
				if (match) {
					var img = document.createElement('img');
					img.src = match.thumb;
					img.alt = '';
					img.loading = 'lazy';
					b.insertBefore(img, b.firstChild);
					b.classList.add('has-image');
				}
			});
		}

		if (isVariable) {
			addSwatchImages();
			$$('.dzcod-attr', form).forEach(function (el) {
				var input = $('.dzcod-attr-input', el);
				var select = $('.dzcod-attr-select', el);
				var def = el.getAttribute('data-default');

				$$('.dzcod-swatch', el).forEach(function (b) {
					b.addEventListener('click', function () {
						if (b.classList.contains('is-disabled') && !b.classList.contains('is-active')) {
							// Let the customer pick it anyway: reset the other choices.
							$$('.dzcod-attr-input', form).forEach(function (i) { if (i !== input) i.value = ''; });
							$$('.dzcod-attr-select', form).forEach(function (s) { s.value = ''; });
						}
						input.value = b.classList.contains('is-active') ? '' : b.getAttribute('data-value');
						refreshVariation();
					});
				});
				if (select) select.addEventListener('change', refreshVariation);

				if (def) {
					if (input) input.value = def;
					if (select) select.value = def;
				}
			});
			// Auto-select attributes that only have one option.
			$$('.dzcod-attr', form).forEach(function (el) {
				var btns = $$('.dzcod-swatch', el);
				var input = $('.dzcod-attr-input', el);
				if (input && !input.value && btns.length === 1) input.value = btns[0].getAttribute('data-value');
				var select = $('.dzcod-attr-select', el);
				if (select && !select.value && select.options.length === 2) select.value = select.options[1].value;
			});
		}

		// ---------------------------------------------------------------
		// Quantity
		// ---------------------------------------------------------------
		function maxQty() {
			if (isVariable) return state.variation ? state.variation.maxQty : 0;
			return P.maxQty || 0;
		}

		function getQty() {
			var q = qtyInput ? parseInt(qtyInput.value, 10) : 1;
			return isNaN(q) || q < 1 ? 1 : q;
		}

		function clampQty() {
			if (!qtyInput || qtyInput.type === 'hidden' || offers.length) return;
			var q = getQty(), max = maxQty();
			if (max > 0 && q > max) q = max;
			qtyInput.value = q;
			if (max > 0) qtyInput.max = max; else qtyInput.removeAttribute('max');
		}

		// Quantity offers: "2 for 4500". The offer sets the quantity and the product total.
		var offers = P.offers || [];
		function currentOffer() {
			if (!offers.length) return null;
			var r = $('[name="offer"]:checked', form);
			var o = r ? offers[parseInt(r.value, 10)] : null;
			return o || null;
		}
		$$('[name="offer"]', form).forEach(function (r) {
			r.addEventListener('change', function () {
				var o = currentOffer();
				if (o && qtyInput) qtyInput.value = o.qty;
				$$('.dzcod-offer', form).forEach(function (el) { el.classList.toggle('is-active', $('input', el).checked); });
				update();
			});
		});
		function updateOfferSavings() {
			var unit = unitPrice();
			$$('.dzcod-offer', form).forEach(function (el) {
				var o = offers[parseInt(el.getAttribute('data-index'), 10)];
				var saveEl = $('.dzcod-offer-save', el);
				if (!o || !saveEl) return;
				var saved = unit === null ? 0 : unit * o.qty - o.price;
				saveEl.textContent = saved > 0 ? (T.txt_save || '') + ' ' + formatPrice(saved) : '';
			});
		}

		$$('.dzcod-qty-btn', form).forEach(function (b) {
			b.addEventListener('click', function () {
				qtyInput.value = getQty() + parseInt(b.getAttribute('data-step'), 10);
				clampQty();
				update();
			});
		});
		if (qtyInput) qtyInput.addEventListener('input', function () { update(); });
		if (qtyInput) qtyInput.addEventListener('change', function () { clampQty(); update(); });

		// ---------------------------------------------------------------
		// Wilaya / commune / delivery
		// ---------------------------------------------------------------
		function wilayaCode() { return wilayaSel ? wilayaSel.value : '0'; }

		function deliveryType() {
			var checked = $('[name="delivery_type"]:checked', form) || $('input[type="hidden"][name="delivery_type"]', form);
			return checked ? checked.value : 'home';
		}

		function unitPrice() {
			if (isVariable) return state.variation ? state.variation.price : null;
			return P.price;
		}

		function communeValue() {
			var el = (communeSel && !communeSel.disabled) ? communeSel : communeTxt;
			return el ? el.value : '';
		}

		function communeKey(name) {
			return String(name || '').replace(/\s+/g, ' ').trim().toLowerCase();
		}

		function companyKey() {
			var c = $('[name="company"]:checked', form);
			return c ? c.value : ((D.shipping && D.shipping.defaultCompany) || '');
		}

		// Cost of a delivery type: 0 when prices are disabled, undefined before the wilaya is chosen, null when not offered.
		function shippingFor(type, subtotal, company) {
			var sh = D.shipping || {};
			if ((sh.types || []).indexOf(type) === -1) return null;
			if (!sh.enabled) return 0;
			var code = wilayaCode();
			if (wilayaSel && !code) return undefined; // Wilaya not chosen yet.
			var comp = (sh.companies || {})[company || companyKey()];
			var r = comp && comp.rates ? comp.rates[code] : null;
			// Commune exception.
			var ex = comp && comp.communes && comp.communes[code] ? comp.communes[code][communeKey(communeValue())] : null;
			if (ex && ex.hasOwnProperty(type)) r = ex;
			if (!r || r[type] === null || r[type] === undefined) return null; // Unavailable.
			var cost = parseFloat(r[type]);
			var free = D.shipping.freeOver || 0;
			if (free > 0 && subtotal >= free) cost = 0;
			return cost;
		}

		function updateDeliveryOptions(subtotal) {
			// Company options: show the price of the selected delivery type.
			$$('.dzcod-company-option', form).forEach(function (opt) {
				var input = $('input', opt);
				var cost = shippingFor(deliveryType(), subtotal, opt.getAttribute('data-company'));
				opt.classList.toggle('is-active', input.checked);
				var priceEl = $('.dzcod-delivery-price', opt);
				if (cost === null) priceEl.textContent = T.txt_unavailable;
				else if (cost === undefined || !D.shipping.showPrice) priceEl.textContent = '';
				else priceEl.textContent = cost === 0 ? T.txt_free : formatPrice(cost);
			});

			var options = $$('.dzcod-delivery-option[data-type]', form);
			if (!options.length) return;
			var needSwitch = false;
			options.forEach(function (opt) {
				var type = opt.getAttribute('data-type');
				var cost = shippingFor(type, subtotal);
				var radio = $('input', opt);
				var priceEl = $('.dzcod-delivery-price', opt);
				var unavailable = cost === null;
				radio.disabled = unavailable;
				opt.classList.toggle('is-disabled', unavailable);
				opt.classList.toggle('is-active', radio.checked);
				if (unavailable) priceEl.textContent = T.txt_unavailable;
				else if (cost === undefined || !D.shipping.showPrice) priceEl.textContent = '';
				else priceEl.textContent = cost === 0 ? T.txt_free : formatPrice(cost);
				if (unavailable && radio.checked) needSwitch = true;
			});
			if (needSwitch) {
				var alt = options.filter(function (o) { return !$('input', o).disabled; })[0];
				if (alt) {
					$('input', alt).checked = true;
					options.forEach(function (o) { o.classList.toggle('is-active', $('input', o).checked); });
				}
			}
		}

		function fillCommunes() {
			if (!communeTxt) return;
			var list = (D.communes || {})[wilayaCode()];
			if (communeSel && list && list.length) {
				communeSel.innerHTML = '';
				var ph = document.createElement('option');
				ph.value = '';
				ph.textContent = T.txt_select_commune || '';
				communeSel.appendChild(ph);
				list.forEach(function (name) {
					var o = document.createElement('option');
					o.value = name;
					o.textContent = name;
					communeSel.appendChild(o);
				});
				communeSel.hidden = false;
				communeSel.disabled = false;
				communeTxt.hidden = true;
				communeTxt.disabled = true;
			} else {
				if (communeSel) { communeSel.hidden = true; communeSel.disabled = true; }
				communeTxt.hidden = false;
				communeTxt.disabled = false;
			}
		}

		if (wilayaSel) {
			wilayaSel.addEventListener('change', function () {
				fillCommunes();
				update();
			});
		}
		if (communeSel) communeSel.addEventListener('change', update);
		if (communeTxt) communeTxt.addEventListener('change', update);
		$$('[name="delivery_type"], [name="company"]', form).forEach(function (r) { r.addEventListener('change', update); });

		// ---------------------------------------------------------------
		// Summary
		// ---------------------------------------------------------------
		function update() {
			var offer = isCart ? null : currentOffer();
			if (offer && qtyInput) qtyInput.value = offer.qty;
			var qty = getQty();
			var price = isCart ? P.subtotal : unitPrice();
			var subtotal = isCart ? P.subtotal : (price === null ? 0 : (offer ? offer.price : price * qty));
			if (offer) updateOfferSavings();
			updateDeliveryOptions(subtotal);

			var ship = shippingFor(deliveryType(), subtotal);

			var sumQty = $('.dzcod-sum-qty', form);
			if (sumQty) sumQty.textContent = qty > 1 ? '× ' + qty : '';
			var sumProduct = $('.dzcod-sum-product', form);
			if (sumProduct) sumProduct.textContent = price === null ? '—' : formatPrice(subtotal);

			var shipEl = $('.dzcod-sum-shipping', form);
			if (shipEl) {
				if (ship === undefined) shipEl.textContent = T.txt_select_wilaya || '';
				else if (ship === null) shipEl.textContent = T.txt_unavailable || '';
				else shipEl.textContent = ship === 0 ? T.txt_free : formatPrice(ship);
			}

			var totalEl = $('.dzcod-sum-total', form);
			if (totalEl) totalEl.textContent = price === null ? '—' : formatPrice(subtotal + (typeof ship === 'number' ? ship : 0));
		}

		// ---------------------------------------------------------------
		// Validation & submit
		// ---------------------------------------------------------------
		function setError(container, message) {
			if (!container) return;
			var el = $('.dzcod-error', container);
			container.classList.add('has-error');
			if (el) el.textContent = message;
		}
		function clearError(container) {
			if (!container) return;
			container.classList.remove('has-error');
			var el = $('.dzcod-error', container);
			if (el) el.textContent = '';
		}

		function normalizePhone(v) {
			return v.replace(/[^\d+]/g, '').replace(/^(\+213|00213|213)/, '0');
		}

		function validate() {
			var ok = true;
			if (isVariable && !state.variation) {
				setError($('.dzcod-variations', form), T.msg_variation);
				ok = false;
			} else if (isVariable && (!state.variation.inStock || !state.variation.purchasable)) {
				setError($('.dzcod-variations', form), T.txt_out_of_stock);
				ok = false;
			}
			$$('.dzcod-field', form).forEach(function (field) {
				clearError(field);
				var inputs = $$('input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea', field);
				if (!inputs.length) return;
				var first = inputs[0];
				var value = first.type === 'radio'
					? (($('input:checked', field) || {}).value || '')
					: first.value.trim();

				if (first.required && !value && first.type !== 'radio') {
					setError(field, T.msg_required); ok = false; return;
				}
				if (first.type === 'radio' && field.getAttribute('data-field') !== 'delivery_type' && !value && field.querySelector('.dzcod-req')) {
					setError(field, T.msg_required); ok = false; return;
				}
				if (value && first.type === 'tel' && S.phoneValidation && !/^0[567]\d{8}$/.test(normalizePhone(value))) {
					setError(field, T.msg_phone); ok = false; return;
				}
				if (value && first.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) {
					setError(field, T.msg_email); ok = false;
				}
			});
			return ok;
		}

		function showMessage(text, type) {
			msgBox.hidden = false;
			msgBox.className = 'dzcod-message dzcod-message-' + type;
			msgBox.innerHTML = text;
		}

		function track(res) {
			var value = res.total, currency = res.currency;
			try {
				if (S.fbPixel && typeof window.fbq === 'function') {
					window.fbq('track', 'Purchase', { value: value, currency: currency, content_ids: [String(P.id)], content_type: 'product' }, { eventID: 'dzcod_' + res.orderId });
				}
				if (S.tiktokPixel && window.ttq && typeof window.ttq.track === 'function') {
					window.ttq.track('CompletePayment', { value: value, currency: currency, content_id: String(P.id), content_type: 'product' });
				}
			} catch (e) { /* ignore tracking errors */ }
			document.dispatchEvent(new CustomEvent('dzcod:order', { detail: res }));
		}

		$$('input, select, textarea', form).forEach(function (el) {
			el.addEventListener('input', function () {
				var f = el.closest('.dzcod-field');
				if (f && f.classList.contains('has-error')) clearError(f);
			});
		});

		// ---------------------------------------------------------------
		// Abandoned orders: save the details once a valid phone is typed
		// ---------------------------------------------------------------
		var leadTimer = null, leadSent = '', orderDone = false;
		function saveLead() {
			// Never while the order is being sent: it would re-create the lead the order just removed.
			if (!S.leads || orderDone || form.classList.contains('is-loading')) return;
			var phoneEl = $('[name="phone"]', form);
			var phone = phoneEl ? normalizePhone(phoneEl.value) : '';
			if (!/^0[567]\d{8}$/.test(phone)) return;
			var fd = new FormData(form);
			var sig = [phone, fd.get('name'), fd.get('wilaya'), fd.get('commune'), fd.get('address'), fd.get('variation_id'), fd.get('quantity')].join('|');
			if (sig === leadSent) return;
			leadSent = sig;
			fd.append('action', 'dzcod_save_lead');
			fd.append('nonce', D.nonce || '');
			fetch(D.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () {});
		}
		if (S.leads) {
			$$('input, select, textarea', form).forEach(function (el) {
				el.addEventListener('change', function () {
					clearTimeout(leadTimer);
					leadTimer = setTimeout(saveLead, 1500);
				});
			});
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (form.classList.contains('is-loading')) return;
			msgBox.hidden = true;

			if (!validate()) {
				var err = $('.has-error', form);
				if (err) err.scrollIntoView({ behavior: 'smooth', block: 'center' });
				return;
			}

			var fd = new FormData(form);
			fd.append('action', 'dzcod_place_order');
			fd.append('nonce', D.nonce || '');
			fd.append('dzcod_elapsed', Math.floor((Date.now() - startTime) / 1000));

			form.classList.add('is-loading');
			submitBtn.disabled = true;
			clearTimeout(leadTimer);

			fetch(D.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
				.then(function (r) { return r.json(); })
				.then(function (res) {
					if (res && res.success) {
						orderDone = true;
						clearTimeout(leadTimer);
						track(res.data);
						if (res.data.redirect) {
							window.location.href = res.data.redirect;
							return;
						}
						if (isCart) {
							var box = $('.dzcod-cart-box', wrap);
							if (box) box.remove();
							form.querySelectorAll('.dzcod-fields, .dzcod-summary, .dzcod-actions').forEach(function (el) { el.remove(); });
							updateCartCount(0);
							showMessage(res.data.message, 'success');
							return;
						}
						form.reset();
						fillCommunes();
						if (isVariable) refreshVariation(); else update();
						showMessage(res.data.message, 'success');
						form.classList.remove('is-loading');
						submitBtn.disabled = false;
						return;
					}
					var data = (res && res.data) || {};
					var fields = data.fields || {};
					Object.keys(fields).forEach(function (key) {
						setError($('.dzcod-field[data-field="' + key + '"]', form), fields[key]);
					});
					showMessage(data.message || T.msg_error, 'error');
					form.classList.remove('is-loading');
					submitBtn.disabled = false;
				})
				.catch(function () {
					showMessage(T.msg_error, 'error');
					form.classList.remove('is-loading');
					submitBtn.disabled = false;
				});
		});

		// ---------------------------------------------------------------
		// Add to cart (product form)
		// ---------------------------------------------------------------
		var addBtn = $('.dzcod-add-cart', form);
		if (addBtn) {
			addBtn.addEventListener('click', function () {
				msgBox.hidden = true;
				if (isVariable && (!state.variation || !state.variation.inStock || !state.variation.purchasable)) {
					var box = $('.dzcod-variations', form);
					setError(box, state.variation ? T.txt_out_of_stock : T.msg_variation);
					if (box) box.scrollIntoView({ behavior: 'smooth', block: 'center' });
					return;
				}
				var fd = new FormData();
				fd.append('action', 'dzcod_add_to_cart');
				fd.append('nonce', D.nonce || '');
				fd.append('product_id', P.id);
				fd.append('quantity', getQty());
				if (isVariable) {
					fd.append('variation_id', state.variation.id);
					var sel = selectedAttributes();
					Object.keys(sel).forEach(function (k) { fd.append('attributes[' + k + ']', sel[k]); });
				}
				addBtn.disabled = true;
				addBtn.classList.add('is-loading');
				fetch(D.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						addBtn.disabled = false;
						addBtn.classList.remove('is-loading');
						if (!res || !res.success) {
							showMessage(esc((res && res.data && res.data.message) || T.msg_error), 'error');
							return;
						}
						updateCartCount(res.data.count);
						try {
							if (S.fbPixel && typeof window.fbq === 'function') window.fbq('track', 'AddToCart', { value: res.data.value, currency: res.data.currency, content_ids: [String(P.id)], content_type: 'product' });
							if (S.tiktokPixel && window.ttq && typeof window.ttq.track === 'function') window.ttq.track('AddToCart', { value: res.data.value, currency: res.data.currency, content_id: String(P.id) });
						} catch (e) { /* ignore */ }
						document.dispatchEvent(new CustomEvent('dzcod:added', { detail: res.data }));
						if (S.cartAfterAdd === 'cart') {
							window.location.href = res.data.cartUrl;
							return;
						}
						showMessage(esc(T.txt_added) + ' <a href="' + esc(res.data.cartUrl) + '">' + esc(T.txt_view_cart) + '</a>', 'success');
					})
					.catch(function () {
						addBtn.disabled = false;
						addBtn.classList.remove('is-loading');
						showMessage(esc(T.msg_error), 'error');
					});
			});
		}

		// ---------------------------------------------------------------
		// Cart page: quantities and removal
		// ---------------------------------------------------------------
		if (isCart) {
			var itemsBox = $('.dzcod-cart-items', wrap);
			var qtyTimer;
			var sendUpdate = function (key, qty) {
				wrap.classList.add('is-updating');
				var fd = new FormData();
				fd.append('action', 'dzcod_cart_update');
				fd.append('nonce', D.nonce || '');
				fd.append('key', key);
				fd.append('quantity', qty);
				fetch(D.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						wrap.classList.remove('is-updating');
						if (!res || !res.success) return;
						if (res.data.empty) { window.location.reload(); return; }
						itemsBox.innerHTML = res.data.html;
						P.subtotal = res.data.subtotal;
						updateCartCount(res.data.count);
						update();
					})
					.catch(function () { wrap.classList.remove('is-updating'); });
			};
			itemsBox.addEventListener('click', function (e) {
				var item = e.target.closest('.dzcod-cart-item');
				if (!item) return;
				if (e.target.closest('.dzcod-cart-remove')) {
					item.classList.add('is-removing');
					sendUpdate(item.getAttribute('data-key'), 0);
					return;
				}
				var b = e.target.closest('.dzcod-qty-btn');
				if (!b) return;
				var input = $('.dzcod-qty-input', item);
				var q = Math.max(1, (parseInt(input.value, 10) || 1) + parseInt(b.getAttribute('data-step'), 10));
				var max = parseInt(input.getAttribute('max'), 10);
				if (max > 0 && q > max) q = max;
				input.value = q;
				clearTimeout(qtyTimer);
				qtyTimer = setTimeout(function () { sendUpdate(item.getAttribute('data-key'), q); }, 400);
			});
			itemsBox.addEventListener('change', function (e) {
				if (!e.target.classList.contains('dzcod-qty-input')) return;
				var item = e.target.closest('.dzcod-cart-item');
				sendUpdate(item.getAttribute('data-key'), Math.max(1, parseInt(e.target.value, 10) || 1));
			});
		}

		fillCommunes();
		if (isVariable) refreshVariation(); else update();
		return form;
	}

	// Sticky "order now" button, shown while the first form is off screen.
	function initSticky(wrap) {
		if (!S.stickyButton || !('IntersectionObserver' in window)) return;
		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'dzcod-sticky';
		btn.textContent = S.buttonText || '';
		var dir = wrap.getAttribute('dir');
		if (dir) btn.setAttribute('dir', dir);
		document.body.appendChild(btn);

		btn.addEventListener('click', function () {
			wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
			var first = $('.dzcod-input:not([hidden])', wrap);
			if (first) setTimeout(function () { first.focus({ preventScroll: true }); }, 500);
		});

		new IntersectionObserver(function (entries) {
			btn.classList.toggle('is-visible', !entries[0].isIntersecting);
		}).observe(wrap);
	}

	function boot() {
		var wraps = $$('.dzcod-wrap');
		wraps.forEach(function (w) {
			if (w.getAttribute('data-dzcod-ready')) return;
			w.setAttribute('data-dzcod-ready', '1');
			initForm(w);
		});
		var productWraps = wraps.filter(function (w) { return !w.classList.contains('dzcod-cart-wrap'); });
		if (productWraps.length && !$('.dzcod-sticky')) initSticky(productWraps[0]);
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
	else boot();

	window.dzcodInit = boot; // For forms injected later (popups, AJAX).
})();
