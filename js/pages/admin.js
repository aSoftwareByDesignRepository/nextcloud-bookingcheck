/* Admin pages — BCK.api contract: {json:} in, resolved data out, ApiError on failure. */
(function () {
	'use strict';
	if (!window.BCK) { return; }

	function reload() { window.location.reload(); }
	function fail(e) { BCK.handleError(e); }
	function esc(s) { return BCK.esc(s == null ? '' : String(s)); }
	/* BCK.esc (textContent→innerHTML) leaves quotes intact — attribute-safe variant. */
	function escAttr(s) { return esc(s).replace(/"/g, '&quot;'); }

	/* List tables must emit bck-table--cards + data-cell per labelled column —
	 * the shared card transform (≤768px) otherwise leaves trailing cells in a
	 * clipped horizontal scroll trap (DS §3.7, applies to JS-built rows too). */
	function tableBox(cols, rows, emptyMsg) {
		if (!rows.length) {
			return '<div class="bck-empty-state"><p class="bck-empty-state__text">'
				+ esc(emptyMsg) + '</p></div>';
		}
		var head = cols.map(function (c) {
			return '<th scope="col">' + (c === ''
				? '<span class="bck-sr-only">' + esc(BCK.t('Actions')) + '</span>'
				: esc(c)) + '</th>';
		}).join('');
		var html = '<div class="bck-table-wrap"><table class="bck-table bck-table--cards bck-table--hover"><thead><tr>'
			+ head + '</tr></thead><tbody>';
		html += rows.map(function (cells) {
			return '<tr>' + cells.map(function (cell, i) {
				return (cols[i] || '') === ''
					? '<td class="bck-table-actions-col">' + cell + '</td>'
					: '<td data-cell="' + escAttr(cols[i]) + '">' + cell + '</td>';
			}).join('') + '</tr>';
		}).join('');
		return html + '</tbody></table></div>';
	}

	/* ---- offering edit: progressive disclosure ----
	 * Fields that only apply under a given type/toggle stay hidden until
	 * they matter (hidden inputs still post — "off" semantics survive).
	 * With JS off everything stays visible — the form still works. */
	var typeSel = document.getElementById('bck-type');
	var bookSeriesWrap = document.getElementById('bck-bookseries-wrap');
	var passScopeWrap = document.getElementById('bck-passscope-wrap');
	var bookSeriesChk = bookSeriesWrap
		? bookSeriesWrap.querySelector('input[type="checkbox"][name="book_series"]') : null;
	function applyTypeVisibility() {
		if (!typeSel) { return; }
		if (bookSeriesWrap) {
			var showSeries = typeSel.value === 'course';
			bookSeriesWrap.hidden = !showSeries;
			// a hidden toggle must not keep its state — it would save
			// invisibly onto a type it does not apply to
			if (!showSeries && bookSeriesChk) { bookSeriesChk.checked = false; }
		}
		if (passScopeWrap) { passScopeWrap.hidden = typeSel.value !== 'pass'; }
	}
	if (typeSel) {
		typeSel.addEventListener('change', applyTypeVisibility);
		applyTypeVisibility();
	}
	var shareChk = document.querySelector('input[type="checkbox"][name="sharing_enabled"]');
	var shareScopeField = document.getElementById('bck-shscope-field');
	var quotaWrap = document.getElementById('bck-uploadquota-wrap');
	function applyShareVisibility() {
		var on = !!(shareChk && shareChk.checked);
		if (shareScopeField) { shareScopeField.hidden = !on; }
		if (quotaWrap) { quotaWrap.hidden = !on; }
	}
	if (shareChk) {
		shareChk.addEventListener('change', applyShareVisibility);
		applyShareVisibility();
	}
	var dynPctInput = document.getElementById('bck-dynbp');
	var dynStepField = document.getElementById('bck-dynstep-field');
	function applyDynVisibility() {
		if (dynStepField) {
			dynStepField.hidden = !(dynPctInput && parseInt(dynPctInput.value, 10) > 0);
		}
	}
	if (dynPctInput) {
		dynPctInput.addEventListener('input', applyDynVisibility);
		dynPctInput.addEventListener('change', applyDynVisibility);
		applyDynVisibility();
	}

	// generic JSON form posts: <form data-bck-form data-bck-method="PUT"
	// action="/apps/bookingcheck/api/..."> — FormData → JSON, then follow up.
	document.addEventListener('submit', function (ev) {
		var form = ev.target.closest('form[data-bck-form]');
		if (!form) { return; }
		ev.preventDefault();
		var url = form.getAttribute('action') || '';
		var base = BCK.appBase() + (BCK.boot.apiBase || '/api');
		var path = url.indexOf(base) === 0 ? url.slice(base.length) : url;
		var payload = {};
		new FormData(form).forEach(function (v, k) { payload[k] = String(v); });
		// offering form: price is entered in currency units, API wants cents
		if (form.getAttribute('data-bck-form') === 'offering' && payload.price !== undefined) {
			var p = parseFloat(String(payload.price).replace(',', '.'));
			payload.price_cents = isFinite(p) ? String(Math.round(p * 100)) : '';
			delete payload.price;
		}
		var btn = form.querySelector('[type="submit"]');
		if (btn) { btn.disabled = true; }
		BCK.api(path, { method: form.getAttribute('data-bck-method') || 'POST', json: payload })
			.then(function (d) {
				window.location.href = BCK.appBase() + '/offerings' + (d && d.id ? '/' + d.id : '');
			})
			.catch(function (e) { fail(e); if (btn) { btn.disabled = false; } });
	});

	// generic DELETE buttons: <button data-bck-delete="/api-suffix">
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-delete]');
		if (!btn) { return; }
		btn.disabled = true;
		BCK.api(btn.getAttribute('data-bck-delete'), { method: 'DELETE' })
			.then(reload)
			.catch(function (e) { fail(e); btn.disabled = false; });
	});

	// order detail actions
	var orderEl = document.querySelector('[data-bck-order-id]');
	if (orderEl) {
		var oid = orderEl.getAttribute('data-bck-order-id');
		var currency = orderEl.getAttribute('data-bck-order-currency') || '';
		document.addEventListener('click', function (ev) {
			var btn = ev.target.closest('[data-bck-order-action]');
			if (!btn) { return; }
			var action = btn.getAttribute('data-bck-order-action');
			if (action === 'refund') {
				// quote → confirm → commit: the server only accepts the exact
				// quoted amount echoed back (full refunds only in v1).
				btn.disabled = true;
				BCK.api('/orders/' + oid + '/refund-quote', { method: 'POST', json: {} })
					.then(function (b) {
						var q = (b && b.data) || {};
						var cur = q.currency || currency;
						var text = (q.amount_cents / 100).toFixed(2).replace('.', ',');
						var wrap = BCK.el('div', { class: 'bck-field' });
						wrap.innerHTML =
							'<p>' + BCK.esc(BCK.t('This refunds the full %1$s %2$s at the payment provider, releases the seats, and revokes all tickets.', [cur, text])) + '</p>';
						BCK.openDialog({
							title: BCK.t('Refund this booking?'),
							body: wrap,
							submitLabel: BCK.t('Refund'),
							danger: true,
							onSubmit: function () {
								return BCK.api('/orders/' + oid + '/refund', {
									method: 'POST',
									json: { amount_cents: q.amount_cents }
								}).then(reload);
							}
						});
					})
					.catch(function (e) { fail(e); })
					.finally(function () { btn.disabled = false; });
				return;
			}
			btn.disabled = true;
			BCK.api('/orders/' + oid + '/' + action, { method: 'POST', json: {} })
				.then(reload)
				.catch(function (e) { fail(e); btn.disabled = false; });
		});
	}

	// review moderation — route is POST /api/reviews/{id} with {to}
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-moderate]');
		if (!btn) { return; }
		btn.disabled = true;
		BCK.api('/reviews/' + btn.getAttribute('data-bck-moderate') , {
			method: 'POST',
			json: { to: btn.getAttribute('data-bck-to') }
		}).then(reload)
			.catch(function (e) { fail(e); btn.disabled = false; });
	});

	// abuse report moderation — POST abuse/{id}/resolve {action}
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-abuse]');
		if (!btn) { return; }
		btn.disabled = true;
		BCK.api('/abuse/' + btn.getAttribute('data-bck-abuse') + '/resolve', {
			method: 'POST',
			json: { action: btn.getAttribute('data-bck-action') }
		}).then(reload)
			.catch(function (e) { fail(e); btn.disabled = false; });
	});

	// offering lifecycle — POST /api/offerings/{id}/transition {to}.
	// Lossy directions carry data-bck-confirm for a real dialog first.
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-offer-transition]');
		if (!btn) { return; }
		var oid = btn.getAttribute('data-bck-offer-transition');
		var to = btn.getAttribute('data-bck-to');
		var fire = function () {
			btn.disabled = true;
			BCK.api('/offerings/' + oid + '/transition', {
				method: 'POST', json: { to: to }
			}).then(reload)
				.catch(function (e) { fail(e); btn.disabled = false; });
		};
		var confirmKey = btn.getAttribute('data-bck-confirm');
		if (confirmKey === 'archive') {
			BCK.confirmDialog(
				BCK.t('Archive this offering?'),
				BCK.t('Archived offerings disappear from the booking link — existing orders and tickets stay valid.'),
				{ confirmLabel: BCK.t('Archive') }
			).then(function (ok) { if (ok) { fire(); } });
			return;
		}
		if (confirmKey === 'unpublish') {
			BCK.confirmDialog(
				BCK.t('Unpublish this offering?'),
				BCK.t('The booking link stops working until you publish again.'),
				{ confirmLabel: BCK.t('Unpublish'), danger: false }
			).then(function (ok) { if (ok) { fire(); } });
			return;
		}
		fire();
	});

	// waitlist remove
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-waitlist-remove]');
		if (!btn) { return; }
		btn.disabled = true;
		BCK.api('/waitlist/' + btn.getAttribute('data-bck-waitlist-remove'), { method: 'DELETE' })
			.then(reload)
			.catch(function (e) { fail(e); btn.disabled = false; });
	});

	// roster picker → load attendee list
	var picker = document.querySelector('[data-bck-roster-picker]');
	var listBox = document.getElementById('bck-roster-list');
	if (picker && listBox) {
		var rosterCsvBtn = document.getElementById('bck-roster-csv');
		picker.addEventListener('change', function () {
			var sel = picker.value.split(':');
			// FM-02: direct CSV for the picked occurrence (offering-scoped,
			// occurrence-filtered — the server re-checks ownership).
			if (rosterCsvBtn) {
				var opt = picker.selectedOptions && picker.selectedOptions[0];
				var oid = opt ? opt.getAttribute('data-offering') : null;
				if (sel.length === 2 && sel[1] && oid) {
					rosterCsvBtn.href = BCK.appBase() + (BCK.boot.apiBase || '/api')
						+ '/reports/roster/' + oid + '.csv?target_type=' + sel[0]
						+ '&target_id=' + sel[1];
					rosterCsvBtn.hidden = false;
					rosterCsvBtn.removeAttribute('aria-disabled');
				} else {
					rosterCsvBtn.hidden = true;
				}
			}
			if (sel.length !== 2 || !sel[1]) { return; }
			BCK.api('/targets/' + sel[0] + '/' + sel[1] + '/roster', { method: 'GET' })
				.then(function (data) {
					var rows = (data && data.roster) || [];
					if (!rows.length) {
						listBox.innerHTML = '<div class="bck-card__body"><div class="bck-empty-state"><p class="bck-empty-state__text">'
							+ BCK.t('Nobody booked yet.') + '</p></div></div>';
						return;
					}
					listBox.innerHTML = '<div class="bck-card__body bck-card__body--table">'
						+ tableBox(
							[BCK.t('Name'), BCK.t('Seat'), BCK.t('Status'), ''],
							rows.map(function (t) {
								var checked = !!t.checked_in_at;
								var notes = (t.answers || []).map(function (a) {
									return esc(a.label + ': ' + a.value);
								}).join(' · ');
								return [
									esc(t.attendee_name || '')
										+ (notes ? '<br><span class="bck-roster-notes">' + notes + '</span>' : ''),
									esc(t.seat_no || ''),
									checked ? BCK.t('In') : BCK.t('Out'),
									'<button class="bck-btn bck-btn--small bck-btn--primary" data-bck-checkin="'
										+ t.id + '" data-bck-undo="' + (checked ? '1' : '0') + '">'
										+ (checked ? BCK.t('Undo') : BCK.t('Check in')) + '</button>'
								];
							}), BCK.t('Nobody booked yet.'))
						+ '</div>';
				})
				.catch(fail);
		});
		// first visit = one fewer click: load the next upcoming date right away
		if (!picker.value && picker.options.length > 1) {
			picker.selectedIndex = 1;
			picker.dispatchEvent(new Event('change'));
		}
	}

	// scan-page check-in — QR-token bound, works for admin and door sessions
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-scan-checkin]');
		if (!btn) { return; }
		btn.disabled = true;
		BCK.api('/scan/check-in', { method: 'POST', json: { code: btn.getAttribute('data-bck-scan-checkin') } })
			.then(function (d) {
				// AC-2: a second scan is a warning, never a silent green
				var mark = ' — ' + ((d && d.already) ? BCK.t('ALREADY IN') : BCK.t('in'));
				var li = btn.closest('li');
				if (li) {
					var s = li.querySelector('span');
					if (s) { s.textContent = s.textContent + mark; }
				}
				var p = btn.parentElement && btn.parentElement.querySelector('.bck-callout__text');
				if (p && !li) {
					p.textContent = (d && d.already)
						? (d.attendee_name || BCK.t('Ticket')) + ' — ' + BCK.t('already checked in earlier')
						: (d.attendee_name || BCK.t('Ticket')) + ' — ' + BCK.t('checked in');
				}
				btn.remove();
			})
			.catch(function (e) { fail(e); btn.disabled = false; });
	});

	// check-in / undo (roster + scan share this)
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-checkin]');
		if (!btn) { return; }
		var undo = btn.getAttribute('data-bck-undo') === '1';
		var inScan = btn.closest('#bck-scan-result') !== null;
		btn.disabled = true;
		BCK.api('/attendees/' + btn.getAttribute('data-bck-checkin') + '/check-in',
			{ method: undo ? 'DELETE' : 'POST' })
			.then(function () {
				if (inScan) {
					// multi-ticket door flow — keep the list, swap the row
					var li = btn.closest('li');
					if (li) {
						var s = li.querySelector('span');
						if (s) { s.textContent = s.textContent + ' — ' + BCK.t('in'); }
					}
					btn.remove();
					return;
				}
				reload();
			})
			.catch(function (e) { fail(e); btn.disabled = false; });
	});

	// door entry — a companion token mints a least-privileged scan session
	var doorForm = document.getElementById('bck-door-form');
	if (doorForm) {
		doorForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var err = document.getElementById('bck-door-error');
			var token = String(new FormData(doorForm).get('token') || '').trim();
			if (!token) { return; }
			var btn = doorForm.querySelector('button[type="submit"]');
			if (btn) { btn.disabled = true; }
			BCK.api('/scan/session', { method: 'POST', json: { token: token } })
				.then(function () { window.location.reload(); })
				.catch(function (e) {
					if (err) {
						err.textContent = (e && e.message) || BCK.t('Invalid device token.');
						err.hidden = false;
					}
					if (btn) { btn.disabled = false; }
				});
		});
	}
	var doorOut = document.getElementById('bck-door-out');
	if (doorOut) {
		doorOut.addEventListener('click', function () {
			doorOut.disabled = true;
			BCK.api('/scan/session-close', { method: 'POST', json: {} })
				.then(function () { window.location.reload(); })
				.catch(function () { doorOut.disabled = false; });
		});
	}

	// scan form — lookup then one-tap check-in
	var scanForm = document.getElementById('bck-scan-form');
	var scanResult = document.getElementById('bck-scan-result');
	if (scanForm && scanResult) {
		scanForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var code = String(new FormData(scanForm).get('code') || '').trim();
			if (!code) { return; }
			BCK.api('/scan/lookup', { method: 'POST', json: { code: code } })
				.then(function (d) {
					scanResult.innerHTML = '';
					// check-in re-posts the ticket's QR token (never an
					// enumerable id) through the door-safe scan endpoint
					var mkBtn = function (qr) {
						var btn = document.createElement('button');
						btn.type = 'button';
						btn.className = 'bck-btn bck-btn--primary';
						btn.setAttribute('data-bck-scan-checkin', String(qr));
						btn.textContent = BCK.t('Check in');
						return btn;
					};
					if (d.tickets) {
						// order-ref lookup — one booking, a row per live ticket
						scanResult.className = 'bck-callout bck-callout--success';
						var hp = document.createElement('p');
						hp.className = 'bck-callout__text';
						hp.textContent = d.order_ref + ':';
						scanResult.appendChild(hp);
						var ul = document.createElement('ul');
						ul.className = 'bck-scan-list';
						d.tickets.forEach(function (t) {
							var li = document.createElement('li');
							var span = document.createElement('span');
							span.textContent = (t.attendee_name || BCK.t('Ticket'))
								+ (t.seat_no ? ' · ' + BCK.tf('seat %s', [String(t.seat_no)]) : '')
								+ (t.checked_in_at ? ' — ' + BCK.t('in') : '');
							li.appendChild(span);
							if (!t.checked_in_at && t.qr) { li.appendChild(mkBtn(t.qr)); }
							ul.appendChild(li);
						});
						scanResult.appendChild(ul);
					} else {
						scanResult.className = 'bck-callout bck-callout--' + (d.checked_in ? 'warning' : 'success');
						var p = document.createElement('p');
						p.className = 'bck-callout__text';
						p.textContent = (d.attendee_name || BCK.t('Ticket')) + ' — '
							+ (d.checked_in ? BCK.t('already checked in') : BCK.t('valid'));
						scanResult.appendChild(p);
						if (!d.checked_in && d.qr) { scanResult.appendChild(mkBtn(d.qr)); }
					}
					scanResult.hidden = false;
				})
				.catch(function (e) {
					scanResult.className = 'bck-callout bck-callout--danger';
					scanResult.textContent = (e && e.message) || BCK.t('No ticket found for this code.');
					scanResult.hidden = false;
				});
		});
	}

	// per-offering integrations: <input type=checkbox data-bck-integration="deck|talk" data-bck-offering="id">
	document.addEventListener('change', function (ev) {
		var el = ev.target.closest('[data-bck-integration]');
		if (!el) { return; }
		var oid = el.getAttribute('data-bck-offering');
		var kind = el.getAttribute('data-bck-integration');
		el.disabled = true;
		BCK.api('/offerings/' + oid + '/integration', {
			method: 'POST', json: { kind: kind, on: el.checked ? '1' : '0' }
		}).then(function (d) {
			if (d && d.unavailable) {
				el.checked = false;
				BCK.toast('error', BCK.t('That integration is not installed.'));
			} else {
				BCK.toast('success', el.checked ? BCK.t('Connected.') : BCK.t('Disconnected.'));
			}
			el.disabled = false;
		}).catch(function (e) {
			el.checked = !el.checked; // revert on failure
			fail(e);
			el.disabled = false;
		});
	});

	// ---- "New …" dialogs: promo / voucher / resource / webhook ----
	function field(labelText, control, hint) {
		var wrap = BCK.el('div', { class: 'bck-field' });
		var label = BCK.el('label', { class: 'bck-label', text: labelText });
		label.setAttribute('for', control.id);
		wrap.appendChild(label);
		wrap.appendChild(control);
		if (hint) { wrap.appendChild(BCK.el('p', { class: 'bck-field__hint', text: hint })); }
		return wrap;
	}
	function input(name, attrs) {
		var i = BCK.el('input', attrs || {});
		i.name = name; i.id = 'bck-dlg-' + name;
		return i;
	}
	function moneyToCents(v) {
		var p = parseFloat(String(v).replace(',', '.'));
		return isFinite(p) ? String(Math.round(p * 100)) : '';
	}

	var promoBtn = document.getElementById('bck-new-promo');
	if (promoBtn) {
		promoBtn.addEventListener('click', function () {
			var kindSel = BCK.el('select', {});
			kindSel.name = 'kind'; kindSel.id = 'bck-dlg-kind';
			[['percent', BCK.t('Percent off')], ['fixed', BCK.t('Fixed amount off')]]
				.forEach(function (o) {
					var op = document.createElement('option');
					op.value = o[0]; op.textContent = o[1];
					kindSel.appendChild(op);
				});
			var pctWrap = field(BCK.t('Percent'), input('percent_bps',
				{ type: 'number', min: '1', max: '10000', inputmode: 'numeric' }), BCK.t('In basis points — 1000 = 10 percent.'));
			var amtWrap = field(BCK.t('Amount'), input('amount', { type: 'number', min: '0.01', step: '0.01', inputmode: 'decimal' }));
			var curWrap = field(BCK.t('Currency'), input('currency',
				{ type: 'text', minlength: '3', maxlength: '3', pattern: '[A-Za-z]{3}', value: 'EUR' }));
			amtWrap.hidden = true; curWrap.hidden = true;
			kindSel.addEventListener('change', function () {
				var fixed = kindSel.value === 'fixed';
				pctWrap.hidden = fixed; amtWrap.hidden = !fixed; curWrap.hidden = !fixed;
			});
			var body = BCK.el('div', {});
			body.appendChild(field(BCK.t('Code'), input('code',
				{ type: 'text', required: 'required', maxlength: '32', pattern: '[A-Za-z0-9_\\-]{3,32}' }), BCK.t('3–32 chars, A–Z 0–9.')));
			body.appendChild(field(BCK.t('Discount type'), kindSel));
			body.appendChild(pctWrap); body.appendChild(amtWrap); body.appendChild(curWrap);
			BCK.openDialog({
				title: BCK.t('New promotion'),
				body: body,
				submitLabel: BCK.t('Create'),
				onSubmit: function (fd) {
					var payload = { code: String(fd.get('code') || ''), kind: kindSel.value };
					if (kindSel.value === 'percent') {
						payload.percent_bps = String(fd.get('percent_bps') || '');
					} else {
						payload.amount_cents = moneyToCents(fd.get('amount'));
						payload.currency = String(fd.get('currency') || '');
					}
					return BCK.api('/promos', { method: 'POST', json: payload }).then(reload);
				}
			});
		});
	}

	var voucherBtn = document.getElementById('bck-new-voucher');
	if (voucherBtn) {
		voucherBtn.addEventListener('click', function () {
			var body = BCK.el('div', {});
			body.appendChild(field(BCK.t('Credit'), input('credit',
				{ type: 'number', min: '0.01', step: '0.01', inputmode: 'decimal', required: 'required' })));
			body.appendChild(field(BCK.t('Currency'), input('currency',
				{ type: 'text', minlength: '3', maxlength: '3', pattern: '[A-Za-z]{3}', value: 'EUR', required: 'required' })));
			body.appendChild(field(BCK.t('Max uses'), input('max_uses',
				{ type: 'number', min: '1', max: '100000', inputmode: 'numeric', value: '1' })));
			BCK.openDialog({
				title: BCK.t('New voucher'),
				body: body,
				submitLabel: BCK.t('Create'),
				onSubmit: function (fd) {
					return BCK.api('/vouchers', {
						method: 'POST',
						json: {
							credit_cents: moneyToCents(fd.get('credit')),
							currency: String(fd.get('currency') || ''),
							max_uses: String(fd.get('max_uses') || '1')
						}
					}).then(function (d) {
						// the code is minted server-side — show it once, large
						var code = (d && d.code) || '';
						var p = BCK.el('p', { class: 'bck-callout__text' });
						p.innerHTML = BCK.esc(BCK.t('Voucher code:')) + ' <code>' + BCK.esc(code) + '</code>';
						BCK.openDialog({ title: BCK.t('Voucher created'), body: p, submitLabel: BCK.t('Done') });
						reload();
					});
				}
			});
		});
	}

	var resBtn = document.getElementById('bck-new-resource');
	if (resBtn) {
		resBtn.addEventListener('click', function () {
			var offerings = [];
			try { offerings = JSON.parse((document.getElementById('bck-resource-offerings') || {}).textContent || '[]'); } catch (e) {}
			if (!offerings.length) {
				BCK.toast('error', BCK.t('Create an offering first.'));
				return;
			}
			var offSel = BCK.el('select', {});
			offSel.name = 'offering_id'; offSel.id = 'bck-dlg-offering_id';
			offerings.forEach(function (o) {
				var op = document.createElement('option');
				op.value = String(o.id); op.textContent = o.title;
				offSel.appendChild(op);
			});
			var body = BCK.el('div', {});
			body.appendChild(field(BCK.t('Offering'), offSel));
			body.appendChild(field(BCK.t('Name'), input('name',
				{ type: 'text', required: 'required', maxlength: '190' }), BCK.t('E.g. “Room A” or “Trainer: Kim”.')));
			body.appendChild(field(BCK.t('Capacity'), input('capacity',
				{ type: 'number', min: '1', max: '100000', inputmode: 'numeric', required: 'required' }), BCK.t('How many seats this pool sells per slot.')));
			BCK.openDialog({
				title: BCK.t('New resource'),
				body: body,
				submitLabel: BCK.t('Create'),
				onSubmit: function (fd) {
					return BCK.api('/resources', {
						method: 'POST',
						json: {
							offering_id: String(fd.get('offering_id') || ''),
							name: String(fd.get('name') || ''),
							capacity: String(fd.get('capacity') || '')
						}
					}).then(reload);
				}
			});
		});
	}

	var whBtn = document.getElementById('bck-new-webhook');
	if (whBtn) {
		whBtn.addEventListener('click', function () {
			var events = [];
			try { events = JSON.parse((document.getElementById('bck-webhook-events') || {}).textContent || '[]'); } catch (e) {}
			var body = BCK.el('div', {});
			body.appendChild(field(BCK.t('Endpoint URL'), input('url',
				{ type: 'url', required: 'required', placeholder: 'https://example.com/hook' }), BCK.t('https:// only — verified again at delivery time.')));
			var evField = BCK.el('fieldset', { class: 'bck-fieldset' });
			evField.appendChild(BCK.el('legend', { class: 'bck-fieldset__legend', text: BCK.t('Events') }));
			events.forEach(function (name) {
				var lab = BCK.el('label', { class: 'bck-checkbox' });
				var cb = document.createElement('input');
				cb.type = 'checkbox'; cb.name = 'events[]'; cb.value = name;
				lab.appendChild(cb);
				lab.appendChild(BCK.el('span', { text: name }));
				evField.appendChild(lab);
			});
			body.appendChild(evField);
			BCK.openDialog({
				title: BCK.t('New webhook'),
				body: body,
				submitLabel: BCK.t('Create'),
				onSubmit: function (fd) {
					var picked = fd.getAll('events[]');
					if (!picked.length) {
						return Promise.reject(new Error(BCK.t('Pick at least one event.')));
					}
					return BCK.api('/webhooks', {
						method: 'POST',
						json: { url: String(fd.get('url') || ''), events: picked }
					}).then(reload);
				}
			});
		});
	}

	// share fields select their contents on focus — data-bck-select
	// (inline onfocus would violate the CSP)
	document.addEventListener('focusin', function (ev) {
		var f = ev.target.closest ? ev.target.closest('[data-bck-select]') : null;
		if (f && f.select) { f.select(); }
	});

	// webhook secret rotation
	// copy-to-clipboard for share snippets — data-bck-copy="#elementId"
	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-copy]');
		if (!btn) { return; }
		var src = document.querySelector(btn.getAttribute('data-bck-copy'));
		if (!src) { return; }
		var text = ('value' in src) ? src.value : src.textContent;
		var done = function () { BCK.toast('success', BCK.t('Copied.')); };
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () {
				src.select && src.select(); document.execCommand('copy'); done();
			});
		} else {
			src.select && src.select(); document.execCommand('copy'); done();
		}
	});

	document.addEventListener('click', function (ev) {
		var btn = ev.target.closest('[data-bck-webhook-rotate]');
		if (!btn) { return; }
		btn.disabled = true;
		BCK.api('/webhooks/' + btn.getAttribute('data-bck-webhook-rotate'), {
			method: 'PUT', json: { rotate_secret: '1' }
		}).then(function () {
			BCK.toast('success', BCK.t('Secret rotated — old one stays valid 24h.'));
			btn.disabled = false;
		}).catch(function (e) { fail(e); btn.disabled = false; });
	});

	/* ---------- offering detail page ---------- */

	var detailRoot = document.querySelector('[data-bck-offering-detail]');
	if (detailRoot) {
		var offeringId = detailRoot.getAttribute('data-bck-offering-detail');

		function err(el, msg) { if (el) { el.hidden = !msg; el.textContent = msg || ''; } }

		function cents(c) { return (parseInt(c, 10) / 100).toFixed(2); }
		function dt(s) { return s ? String(s).slice(0, 16).replace('T', ' ') : '—'; }

		// ---- share card: link + embed snippets (values only — markup is
		// PHP-rendered so every label is translatable and nothing hits
		// innerHTML) ----
		function renderShareCard(o) {
			var card = document.getElementById('bck-share-card');
			var link = document.getElementById('bck-share-link');
			var embed = document.getElementById('bck-share-embed');
			var note = document.getElementById('bck-share-note');
			if (!card || !link || !o || !o.slug) { return; }
			var base = window.location.origin + BCK.appBase();
			link.value = base + '/pub/o/' + encodeURIComponent(o.slug);
			card.hidden = false;
			if (o.status !== 'published') {
				note.textContent = BCK.t('Publish this offering to get the embed code.');
				note.hidden = false;
				return;
			}
			var domains = [];
			try { domains = JSON.parse(o.embedDomains || '[]') || []; } catch (e) {}
			if (!domains.length) {
				note.textContent = BCK.t('Allow websites under Edit to get the embed code.');
				note.hidden = false;
				return;
			}
			var enc = encodeURIComponent(o.slug);
			var iframeTitle = String(o.title || 'Booking')
				.replace(/&/g, '&amp;').replace(/</g, '&lt;')
				.replace(/>/g, '&gt;').replace(/"/g, '&quot;');
			document.getElementById('bck-share-iframe').value =
				'<iframe src="' + base + '/pub/embed/o/' + enc + '"'
				+ ' style="width:100%;max-width:480px;border:0;min-height:420px"'
				+ ' title="' + iframeTitle + '"'
				+ ' loading="lazy"></iframe>';
			document.getElementById('bck-share-sdk').value =
				'<script src="' + base + '/pub/sdk.js" async></' + 'script>\n'
				+ '<bck-booking slug="' + enc + '" base="' + base + '"></bck-booking>';
			embed.hidden = false;
		}

		// ---- lifecycle actions (summary footer) ----
		// The server transition map is draft→published, published→
		// draft|archived, archived→draft — the buttons mirror it 1:1.
		var actionsBox = document.getElementById('bck-offering-actions');
		var actionFor = {
			draft: ['bck-offer-publish'],
			published: ['bck-offer-unpublish', 'bck-offer-archive'],
			archived: ['bck-offer-restore']
		};
		var statusLabels = {
			draft: BCK.t('Draft'), published: BCK.t('Published'),
			paused: BCK.t('Paused'), archived: BCK.t('Archived')
		};
		var statusBadge = {
			published: 'success', draft: 'neutral', paused: 'warn', archived: 'neutral'
		};
		var occLabels = {
			scheduled: BCK.t('Scheduled'), cancelled: BCK.t('Cancelled'), done: BCK.t('Done')
		};
		var dupBtn = document.getElementById('bck-offer-duplicate');
		if (dupBtn) {
			dupBtn.addEventListener('click', function () {
				dupBtn.disabled = true;
				BCK.api('/offerings/' + offeringId + '/duplicate', { method: 'POST', json: {} })
					.then(function (d) {
						window.location.href = BCK.appBase() + '/offerings/'
							+ (d && d.id ? parseInt(d.id, 10) : offeringId);
					}).catch(function (e) { fail(e); dupBtn.disabled = false; });
			});
		}

		// ---- summary ----
		var summaryBox = document.getElementById('bck-offering-summary');
		var summaryBody = document.getElementById('bck-offering-summary-body') || summaryBox;
		var offering = null;
		BCK.api('/offerings/' + offeringId).then(function (d) {
			offering = d && d.offering;
			if (!offering) { throw new Error('empty'); }
			var st = String(offering.status || '');
			summaryBody.innerHTML = '<h2 class="bck-card__title">' + esc(offering.title) + '</h2>'
				+ '<p>' + esc(offering.type) + ' · '
				+ esc(offering.currency) + ' ' + cents(offering.priceCents)
				+ ' · <span class="bck-badge bck-badge--' + (statusBadge[st] || 'info') + '">'
				+ esc(statusLabels[st] || st) + '</span></p>';
			if (actionsBox) {
				(actionFor[st] || []).forEach(function (id) {
					var b = document.getElementById(id);
					if (b) { b.hidden = false; }
				});
				actionsBox.hidden = false;
			}
			if (offering.type === 'timeslot') {
				var tplField = document.getElementById('bck-occ-tpl-field');
				var seriesChk = document.getElementById('bck-occ-series');
				if (tplField) { tplField.hidden = false; }
				if (seriesChk) { seriesChk.closest('.bck-field').hidden = true; }
				loadTemplates();
			}
			renderShareCard(offering);
		}).catch(function () {
			summaryBody.innerHTML = '<p class="bck-empty-state__text">'
				+ BCK.t('Offering not found.') + '</p>';
		});

		// ---- occurrences ----
		var occList = document.getElementById('bck-occ-list');
		var tplSelect = document.getElementById('bck-occ-tpl');
		function loadOcc() {
			BCK.api('/offerings/' + offeringId + '/slots').then(function (d) {
				var rows = [];
				var items = (d && (d.events || d.slots)) || [];
				items.forEach(function (e) {
					var del = (parseInt(e.sold, 10) === 0 && parseInt(e.held, 10) === 0)
						? '<button class="bck-btn bck-btn--small" data-bck-del-occ="' + e.id + '">'
							+ BCK.t('Delete') + '</button>' : '';
					var edit = '<button class="bck-btn bck-btn--small" data-bck-edit-occ="' + e.id
						+ '" data-starts="' + esc(e.startsAt) + '" data-ends="' + esc(e.endsAt)
						+ '" data-cap="' + parseInt(e.capacity, 10) + '">'
						+ BCK.t('Edit') + '</button>';
					rows.push([
						esc(dt(e.startsAt)), esc(dt(e.endsAt)),
						e.sold + '/' + e.capacity,
						esc(occLabels[e.status] || e.status || ''),
						edit + del
					]);
				});
				occList.innerHTML = tableBox(
					[BCK.t('Starts'), BCK.t('Ends'), BCK.t('Sold/Seats'), BCK.t('Status'), ''],
					rows, BCK.t('No dates yet — add the first one below.'));
			}).catch(fail);
		}
		loadOcc();

		// ---- attendee uploads (moderation) ----
		var upList = document.getElementById('bck-upload-list');
		function loadUploads() {
			if (!upList) { return; }
			BCK.api('/offerings/' + offeringId + '/uploads').then(function (d) {
				var items = (d && d.uploads) || [];
				upList.innerHTML = tableBox(
					[BCK.t('Name'), BCK.t('By'), BCK.t('Size'), BCK.t('Date'), ''],
					items.map(function (u) {
						var mb = (parseInt(u.sizeBytes, 10) / 1048576).toFixed(1);
						return [
							'<a href="' + BCK.appBase() + '/api/uploads/'
								+ u.id + '/file">' + BCK.tf('File #%s', [String(u.id)]) + '</a>',
							esc(u.displayName),
							mb + ' MB',
							esc(dt(u.createdAt)),
							'<button class="bck-btn bck-btn--small" data-bck-delete="/uploads/'
								+ u.id + '">' + BCK.t('Remove') + '</button>'
						];
					}), BCK.t('No shared files yet.'));
			}).catch(function () {
				upList.innerHTML = '';
			});
		}
		loadUploads();

		// ---- broadcasts ----
		var bcForm = document.getElementById('bck-broadcast-form');
		var bcOccField = document.getElementById('bck-bc-occ-field');
		var bcOccSel = document.getElementById('bck-bc-occ');
		var bcList = document.getElementById('bck-broadcast-list');
		function loadBroadcasts() {
			if (!bcList) { return; }
			BCK.api('/offerings/' + offeringId + '/broadcasts').then(function (d) {
				var items = (d && d.broadcasts) || [];
				bcList.innerHTML = tableBox(
					[BCK.t('Subject'), BCK.t('Scope'), BCK.t('Sent'), BCK.t('Recipients'), BCK.t('Attachment')],
					items.map(function (b) {
						return [
							esc(b.subject), esc(b.scope),
							esc(dt(b.sentAt)), esc(b.rcptCount),
							esc(b.attachmentName || '—')
						];
					}), BCK.t('No messages sent yet.'));
			}).catch(function () {
				bcList.innerHTML = '';
			});
		}
		loadBroadcasts();
		if (bcForm) {
			// occurrence filter — typed target ids from the loaded occurrence list
			BCK.api('/offerings/' + offeringId + '/slots').then(function (d) {
				var items = (d && (d.events || d.slots)) || [];
				var isSlot = !!(d && d.slots);
				var opts = '', seenSeries = {};
				items.forEach(function (e) {
					if (e.seriesId && !seenSeries[e.seriesId]) {
						seenSeries[e.seriesId] = true;
						opts += '<option value="series:' + parseInt(e.seriesId, 10) + '">'
							+ BCK.tf('Whole series #%s', [String(e.seriesId)]) + '</option>';
					}
					if (!e.seriesId) {
						var t = isSlot ? 'slot' : 'event';
						opts += '<option value="' + t + ':' + parseInt(e.id, 10) + '">'
							+ esc(dt(e.startsAt)) + '</option>';
					}
				});
				if (opts !== '' && bcOccSel && bcOccField) {
					bcOccSel.innerHTML += opts;
					bcOccField.hidden = false;
				}
			}).catch(fail);

			// FM-03: attachment picker — show selected name + allow remove
			var bcFile = document.getElementById('bck-bc-file');
			var bcFilePicked = document.getElementById('bck-bc-file-picked');
			var bcFileName = document.getElementById('bck-bc-file-name');
			var bcFileErr = document.getElementById('bck-bc-file-error');
			if (bcFile) {
				bcFile.addEventListener('change', function () {
					var f = bcFile.files && bcFile.files[0];
					if (bcFileErr) { bcFileErr.hidden = true; bcFileErr.textContent = ''; }
					if (bcFilePicked && bcFileName) {
						bcFileName.textContent = f ? f.name : '';
						bcFilePicked.hidden = !f;
					}
				});
				var bcFileRemove = document.getElementById('bck-bc-file-remove');
				if (bcFileRemove) {
					bcFileRemove.addEventListener('click', function () {
						bcFile.value = '';
						if (bcFilePicked) { bcFilePicked.hidden = true; }
						if (bcFileErr) { bcFileErr.hidden = true; bcFileErr.textContent = ''; }
					});
				}
			}

			bcForm.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var e1 = bcForm.querySelector('.bck-field-error');
				var fd = new FormData(bcForm);
				var occ = String(fd.get('occurrence') || '').split(':');
				var file = bcFile && bcFile.files && bcFile.files[0];
				var call;
				if (file) {
					// multipart path — only when a file is actually attached;
					// JSON callers keep the existing contract byte-for-byte
					var mfd = new FormData();
					mfd.append('subject', String(fd.get('subject') || ''));
					mfd.append('body', String(fd.get('body') || ''));
					if (occ.length === 2) {
						mfd.append('target_type', occ[0]);
						mfd.append('target_id', occ[1]);
					}
					mfd.append('attachment', file);
					call = { method: 'POST', formData: mfd };
				} else {
					var payload = {
						subject: String(fd.get('subject') || ''),
						body: String(fd.get('body') || '')
					};
					if (occ.length === 2) {
						payload.target_type = occ[0];
						payload.target_id = parseInt(occ[1], 10);
					}
					call = { method: 'POST', json: payload };
				}
				var btn = bcForm.querySelector('button[type="submit"]');
				if (btn) { btn.disabled = true; }
				BCK.api('/offerings/' + offeringId + '/broadcasts', call).then(function (d2) {
						bcForm.reset(); err(e1, '');
						if (bcFilePicked) { bcFilePicked.hidden = true; }
						if (btn) { btn.disabled = false; }
						loadBroadcasts();
						BCK.toast('success', BCK.tf('Queued for %s recipients.', [String(d2 && d2.recipients || 0)]));
					}).catch(function (x) {
						if (btn) { btn.disabled = false; }
						var msg = (x && x.message) || BCK.t('Could not send.');
						// attachment errors land on the file field, not the summary
						if (bcFileErr && x && x.fields && x.fields.attachment) {
							bcFileErr.textContent = x.fields.attachment;
							bcFileErr.hidden = false;
						} else {
							err(e1, msg);
						}
					});
			});
		}

		function loadTemplates() {
			BCK.api('/offerings/' + offeringId + '/slot-templates').then(function (d) {
				var tpls = (d && d.templates) || [];
				tplSelect.innerHTML = tpls.map(function (t) {
					return '<option value="' + t.id + '">'
						+ esc(t.durationMin + ' min · ' + t.capPerSlot + ' seats') + '</option>';
				}).join('');

				var card = document.getElementById('bck-tpl-card');
				if (card) { card.hidden = false; }
				var resSel = document.getElementById('bck-tpl-resource');
				if (resSel && resSel.options.length <= 1) {
					((d && d.resources) || []).forEach(function (r) {
						var op = document.createElement('option');
						op.value = String(r.id);
						op.textContent = r.name + ' (' + r.capacity + ')';
						resSel.appendChild(op);
					});
				}
				var resNames = {};
				((d && d.resources) || []).forEach(function (r) { resNames[r.id] = r.name; });
				var tplList = document.getElementById('bck-tpl-list');
				if (tplList) {
					tplList.innerHTML = tableBox(
						[BCK.t('Pattern'), BCK.t('Length'), BCK.t('Seats'), BCK.t('Pool'), ''],
						tpls.map(function (t) {
							return [
								'<code>' + esc(String(t.weeklyRrule || '').replace(/\r?\n/g, ' · ')) + '</code>',
								t.durationMin + ' min',
								t.capPerSlot,
								esc(resNames[t.resourceId] || '—'),
								'<button class="bck-btn bck-btn--small" data-bck-del-tpl="'
									+ t.id + '">' + BCK.t('Delete') + '</button>'
							];
						}), BCK.t('No recurring patterns yet — add one below.'));
				}
			}).catch(fail);
		}

		var tplForm = document.getElementById('bck-tpl-form');
		if (tplForm) {
			tplForm.addEventListener('submit', function (ev) {
				ev.preventDefault();
				var e1 = tplForm.querySelector('.bck-field-error');
				var fd = new FormData(tplForm);
				var payload = {
					duration_min: String(fd.get('duration_min') || ''),
					cap_per_slot: String(fd.get('cap_per_slot') || ''),
					weekly_rrule: String(fd.get('weekly_rrule') || ''),
					horizon_days: String(fd.get('horizon_days') || '60'),
					lead_min: String(fd.get('lead_min') || '0')
				};
				if (fd.get('resource_id')) { payload.resource_id = String(fd.get('resource_id')); }
				BCK.api('/offerings/' + offeringId + '/slot-templates',
					{ method: 'POST', json: payload }).then(function (d) {
					tplForm.reset(); err(e1, '');
					loadTemplates(); loadOcc();
					BCK.toast('success', BCK.tf('%s slots created.', [String(d && d.materialized || 0)]));
				}).catch(function (x) {
					err(e1, (x && x.message) || BCK.t('Could not create the pattern.'));
				});
			});
		}

		var seriesChkEl = document.getElementById('bck-occ-series');
		if (seriesChkEl) {
			seriesChkEl.addEventListener('change', function () {
				document.getElementById('bck-occ-weeks-field').hidden = !seriesChkEl.checked;
			});
		}

		var occForm = document.getElementById('bck-occ-form');
		occForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var e1 = occForm.querySelector('.bck-field-error');
			var fd = new FormData(occForm);
			var series = seriesChkEl && !seriesChkEl.closest('.bck-field').hidden && seriesChkEl.checked;
			var payload = {
				starts_at: fd.get('starts_at'), ends_at: fd.get('ends_at'),
				capacity: fd.get('capacity')
			};
			if (offering && offering.type === 'timeslot') { payload.tpl_id = fd.get('tpl_id'); }
			if (series) { payload.weeks = fd.get('weeks'); }
			var path = series ? '/offerings/' + offeringId + '/slot-series'
				: '/offerings/' + offeringId + '/slots';
			BCK.api(path, { method: 'POST', json: payload }).then(function () {
				occForm.reset(); err(e1, ''); loadOcc();
				BCK.toast('success', BCK.t('Added.'));
			}).catch(function (x) {
				err(e1, (x && x.message) || BCK.t('Could not add the date.'));
			});
		});

		// ---- sub-entity lists (pricecats / addons / intake / materials) ----
		function bindSection(listId, apiList, key, cols, rowFn, form, apiCreate, apiDelete, emptyMsg) {
			var listEl = document.getElementById(listId);
			function load() {
				BCK.api(apiList).then(function (d) {
					listEl.innerHTML = tableBox(cols, ((d && d[key]) || []).map(rowFn), emptyMsg);
				}).catch(fail);
			}
			load();
			if (form) {
				form.addEventListener('submit', function (ev) {
					ev.preventDefault();
					var e1 = form.querySelector('.bck-field-error');
					var payload = {};
					new FormData(form).forEach(function (v, k) { payload[k] = String(v); });
					BCK.api(apiCreate, { method: 'POST', json: payload }).then(function () {
						form.reset(); err(e1, ''); load();
						BCK.toast('success', BCK.t('Added.'));
					}).catch(function (x) {
						err(e1, (x && x.message) || BCK.t('Could not save.'));
					});
				});
			}
			return load;
		}

		bindSection('bck-pricecat-list',
			'/offerings/' + offeringId + '/price-categories', 'pricecats',
			[BCK.t('Name'), BCK.t('Price'), ''],
			function (p) {
				return [
					esc(p.name), cents(p.priceCents),
					'<button class="bck-btn bck-btn--small" data-bck-delete="/price-categories/'
						+ p.id + '">' + BCK.t('Delete') + '</button>'
				];
			},
			document.getElementById('bck-pricecat-form'),
			'/offerings/' + offeringId + '/price-categories',
			'/price-categories/', BCK.t('No price categories yet.'));

		bindSection('bck-addon-list',
			'/offerings/' + offeringId + '/addons', 'addons',
			[BCK.t('Name'), BCK.t('Price'), ''],
			function (a) {
				return [
					esc(a.name), cents(a.priceCents),
					'<button class="bck-btn bck-btn--small" data-bck-delete="/addons/'
						+ a.id + '">' + BCK.t('Delete') + '</button>'
				];
			},
			document.getElementById('bck-addon-form'),
			'/offerings/' + offeringId + '/addons',
			'/addons/', BCK.t('No add-ons yet.'));

		var intakeKindSel = document.getElementById('bck-iq-kind');
		if (intakeKindSel) {
			intakeKindSel.addEventListener('change', function () {
				document.getElementById('bck-iq-options-field').hidden =
					intakeKindSel.value !== 'select';
			});
		}
		bindSection('bck-intake-list',
			'/offerings/' + offeringId + '/intake', 'questions',
			[BCK.t('Question'), BCK.t('Type'), BCK.t('Required'), BCK.t('Visible to'), ''],
			function (q) {
				var del = parseInt(q.active, 10) === 1
					? '<button class="bck-btn bck-btn--small" data-bck-delete="/intake/'
						+ q.id + '">' + BCK.t('Remove') + '</button>'
					: '<span class="bck-badge bck-badge--info">' + BCK.t('inactive') + '</span>';
				return [
					esc(q.label), esc(q.kind),
					parseInt(q.required, 10) ? BCK.t('yes') : '—',
					esc(q.visibleTo), del
				];
			},
			document.getElementById('bck-intake-form'),
			'/offerings/' + offeringId + '/intake',
			'/intake/', BCK.t('No questions yet.'));

		// materials need a real multipart upload — FormData, not JSON
		var matForm = document.getElementById('bck-material-form');
		var matList = document.getElementById('bck-material-list');
		function loadMaterials() {
			BCK.api('/offerings/' + offeringId + '/materials').then(function (d) {
				var items = (d && d.materials) || [];
				matList.innerHTML = tableBox([BCK.t('Title'), ''],
					items.map(function (m) {
						return [
							esc(m.title),
							'<button class="bck-btn bck-btn--small" data-bck-delete="/materials/'
								+ m.id + '">' + BCK.t('Delete') + '</button>'
						];
					}), BCK.t('No materials yet.'));
			}).catch(fail);
		}
		loadMaterials();
		matForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var e1 = matForm.querySelector('.bck-field-error');
			var fd = new FormData(matForm);
			if (!fd.get('file') || !fd.get('file').size) {
				err(e1, BCK.t('Choose a file.'));
				return;
			}
			BCK.api('/offerings/' + offeringId + '/materials',
				{ method: 'POST', formData: fd }).then(function () {
				matForm.reset(); err(e1, ''); loadMaterials();
				BCK.toast('success', BCK.t('Uploaded.'));
			}).catch(function (x) {
				err(e1, (x && x.message) || BCK.t('Upload failed.'));
			});
		});

		// shared delete/edit dispatch (occ + sub-entities)
		document.addEventListener('click', function (ev) {
			var editBtn = ev.target.closest('[data-bck-edit-occ]');
			if (editBtn) {
				var occId = editBtn.getAttribute('data-bck-edit-occ');
				var body = BCK.el('div', {});
				body.appendChild(field(BCK.t('Starts'),
					input('occ_starts', { type: 'datetime-local', required: 'required' })));
				body.appendChild(field(BCK.t('Ends'),
					input('occ_ends', { type: 'datetime-local', required: 'required' })));
				body.appendChild(field(BCK.t('Seats'),
					input('occ_cap', { type: 'number', min: '1', max: '100000',
						inputmode: 'numeric', required: 'required' }),
					BCK.t('Cannot go below the seats already sold.')));
				body.querySelector('#bck-dlg-occ_starts').value =
					String(editBtn.getAttribute('data-starts') || '').slice(0, 16);
				body.querySelector('#bck-dlg-occ_ends').value =
					String(editBtn.getAttribute('data-ends') || '').slice(0, 16);
				body.querySelector('#bck-dlg-occ_cap').value =
					editBtn.getAttribute('data-cap') || '';
				BCK.openDialog({
					title: BCK.t('Edit date'),
					body: body,
					submitLabel: BCK.t('Save'),
					onSubmit: function (fd) {
						return BCK.api('/slots/' + occId, {
							method: 'PUT',
							json: {
								starts_at: fd.get('occ_starts'),
								ends_at: fd.get('occ_ends'),
								capacity: fd.get('occ_cap')
							}
						}).then(function () { loadOcc(); });
					}
				});
				return;
			}
			var occBtn = ev.target.closest('[data-bck-del-occ]');
			if (occBtn) {
				occBtn.disabled = true;
				BCK.api('/slots/' + occBtn.getAttribute('data-bck-del-occ'), { method: 'DELETE' })
					.then(loadOcc).catch(function (e) { fail(e); occBtn.disabled = false; });
				return;
			}
			var tplBtn = ev.target.closest('[data-bck-del-tpl]');
			if (tplBtn) {
				tplBtn.disabled = true;
				BCK.api('/slot-templates/' + tplBtn.getAttribute('data-bck-del-tpl'),
					{ method: 'DELETE' })
					.then(function () { loadTemplates(); loadOcc(); })
					.catch(function (e) { fail(e); tplBtn.disabled = false; });
				return;
			}
		});

		// header Edit button
		var editBtn = document.getElementById('bck-edit-offering');
		if (editBtn) {
			editBtn.addEventListener('click', function () {
				window.location.href = BCK.appBase() + '/offerings/' + offeringId + '/edit';
			});
		}
	}
}());

(function () {
	'use strict';
	/* ---- FM-01: manual booking form ---- */
	var manualForm = document.getElementById('bck-manual-form');
	var teacher = document.getElementById('bck-manual-teacher');
	var teacherDismiss = document.getElementById('bck-manual-teacher-dismiss');
	if (teacherDismiss && teacher) {
		teacherDismiss.addEventListener('click', function () { teacher.hidden = true; });
	}
	if (manualForm) {
		var offeringSel = document.getElementById('bck-manual-offering');
		var targetSel = document.getElementById('bck-manual-target');
		var seatsIn = document.getElementById('bck-manual-seats');
		var emailIn = document.getElementById('bck-manual-email');
		var sendChk = document.getElementById('bck-manual-send');
		var idemIn = document.getElementById('bck-manual-idem');
		var amountIn = document.getElementById('bck-manual-amount');
		var totalOut = document.getElementById('bck-manual-total');
		var summary = document.getElementById('bck-manual-summary');
		var doneBox = document.getElementById('bck-manual-done');
		var invoiceCard = document.getElementById('bck-paymode-invoice');
		var freeCard = document.getElementById('bck-paymode-free');
		var submitBtn = document.getElementById('bck-manual-submit');
		var lastTotal = null;

		function mintIdem() {
			var b = new Uint8Array(12);
			(window.crypto || window.msCrypto).getRandomValues(b);
			var s = '';
			for (var i = 0; i < b.length; i++) { s += b[i].toString(16).padStart(2, '0'); }
			return 'a' + s; // 25 chars — matches ^[A-Za-z0-9_-]{8,36}$
		}
		if (idemIn && !idemIn.value) { idemIn.value = mintIdem(); }

		function money(cents, cur) {
			try {
				return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur || 'EUR' }).format(cents / 100);
			} catch (e) { return (cur || 'EUR') + ' ' + (cents / 100).toFixed(2); }
		}
		function splitTarget() {
			var v = targetSel ? targetSel.value : '';
			var m = /^(event|slot|series):(\d+)$/.exec(v || '');
			return m ? { type: m[1], id: parseInt(m[2], 10) } : null;
		}
		function selectedInvoiceAllowed() {
			var opt = offeringSel && offeringSel.selectedOptions && offeringSel.selectedOptions[0];
			return !!(opt && opt.getAttribute('data-invoice') === '1');
		}
		// only the picked offering's occurrences stay reachable — the
		// server still 404s any forged cross-offering pair (MOM-01)
		function filterTargets() {
			var oid = offeringSel ? offeringSel.value : '';
			if (!targetSel) { return; }
			var firstEnabled = null;
			Array.prototype.forEach.call(targetSel.querySelectorAll('optgroup'), function (g) {
				var on = oid !== '' && g.getAttribute('data-offering') === oid;
				g.hidden = !on;
				Array.prototype.forEach.call(g.querySelectorAll('option'), function (o) {
					var show = on && o.getAttribute('data-past') !== '1';
					o.hidden = !show;
					o.disabled = !show;
					if (show && firstEnabled === null) { firstEnabled = o; }
				});
			});
			var cur = targetSel.selectedOptions && targetSel.selectedOptions[0];
			if (!cur || cur.disabled) {
				targetSel.value = firstEnabled ? firstEnabled.value : '';
			}
		}
		function applyModeVisibility() {
			var t = lastTotal;
			if (invoiceCard) { invoiceCard.hidden = !(t !== null && t > 0 && selectedInvoiceAllowed()); }
			if (freeCard) { freeCard.hidden = !(t === 0); }
			var checked = manualForm.querySelector('input[name="payment_mode"]:checked');
			if (checked && checked.closest('label').hidden) {
				manualForm.querySelector('input[name="payment_mode"][value="paid_manual"]').checked = true;
			}
		}
		function applySendVisibility() {
			if (!sendChk) { return; }
			var hasMail = !!(emailIn && emailIn.value.trim() !== '');
			sendChk.disabled = !hasMail;
			if (!hasMail) { sendChk.checked = false; }
		}
		var quoteTimer = null;
		function quote() {
			var t = splitTarget();
			if (!offeringSel || !offeringSel.value || !t) {
				lastTotal = null; applyModeVisibility();
				if (totalOut) { totalOut.textContent = BCK.t('calculated automatically'); }
				if (amountIn) { amountIn.value = ''; }
				return;
			}
			var seats = parseInt(seatsIn && seatsIn.value, 10) || 0;
			var url = '/orders/manual-quote?offering_id=' + offeringSel.value
				+ '&target_type=' + t.type + '&target_id=' + t.id + '&seats=' + seats;
			BCK.api(url, { method: 'GET' }).then(function (d) {
				lastTotal = d.totalCents;
				if (totalOut) { totalOut.textContent = money(d.totalCents, d.currency); }
				if (amountIn) { amountIn.value = String(d.totalCents); }
				applyModeVisibility();
			}).catch(function () {
				lastTotal = null;
				if (totalOut) { totalOut.textContent = BCK.t('Total not available for this selection.'); }
				if (amountIn) { amountIn.value = ''; }
				applyModeVisibility();
			});
		}
		function quoteSoon() {
			window.clearTimeout(quoteTimer);
			quoteTimer = window.setTimeout(quote, 250);
		}
		if (offeringSel) { offeringSel.addEventListener('change', function () { filterTargets(); quoteSoon(); }); }
		if (targetSel) { targetSel.addEventListener('change', quoteSoon); }
		if (seatsIn) { seatsIn.addEventListener('input', quoteSoon); }
		if (emailIn) { emailIn.addEventListener('input', applySendVisibility); }
		filterTargets(); applySendVisibility(); quote();

		/* FM-01/FM-03: previous buyer picker (read-only, non-blocking). */
		var buyerSearch = document.getElementById('bck-manual-buyer-search');
		var buyerResults = document.getElementById('bck-manual-buyer-results');
		var buyerStatus = document.getElementById('bck-manual-buyer-status');
		var nameIn = document.getElementById('bck-manual-name');
		var companyIn = document.getElementById('bck-manual-company');
		var localeIn = document.getElementById('bck-manual-locale');
		var buyerTimer = null;
		var buyerActive = -1;
		var buyerItems = [];
		function setBuyerStatus(msg) { if (buyerStatus) { buyerStatus.textContent = msg || ''; } }
		function closeBuyerResults() {
			buyerItems = []; buyerActive = -1;
			if (buyerResults) { buyerResults.innerHTML = ''; buyerResults.hidden = true; }
			if (buyerSearch) { buyerSearch.setAttribute('aria-expanded', 'false'); buyerSearch.removeAttribute('aria-activedescendant'); }
		}
		function renderBuyerResults(items) {
			if (!buyerResults) { return; }
			buyerItems = items || [];
			buyerActive = -1;
			buyerResults.innerHTML = '';
			if (buyerItems.length === 0) {
				buyerResults.hidden = true;
				if (buyerSearch) { buyerSearch.setAttribute('aria-expanded', 'false'); }
				return;
			}
			buyerItems.forEach(function (b, idx) {
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'bck-buyer-result';
				btn.id = 'bck-manual-buyer-opt-' + idx;
				btn.setAttribute('role', 'option');
				btn.setAttribute('aria-selected', 'false');
				var name = document.createElement('span');
				name.className = 'bck-buyer-result__name';
				name.textContent = b.buyerName || b.buyerEmail || '';
				var meta = document.createElement('span');
				meta.className = 'bck-buyer-result__meta';
				var parts = [];
				if (b.buyerEmail) { parts.push(b.buyerEmail); }
				if (b.buyerCompany) { parts.push(b.buyerCompany); }
				meta.textContent = parts.join(' · ');
				btn.appendChild(name);
				btn.appendChild(meta);
				if (b.source === 'customercheck') {
					var src = document.createElement('span');
					src.className = 'bck-buyer-result__source';
					src.textContent = BCK.t('CustomerCheck');
					meta.appendChild(src);
				}
				btn.addEventListener('mousedown', function (e) { e.preventDefault(); selectBuyer(idx); });
				btn.addEventListener('click', function () { selectBuyer(idx); });
				buyerResults.appendChild(btn);
			});
			buyerResults.hidden = false;
			if (buyerSearch) { buyerSearch.setAttribute('aria-expanded', 'true'); }
		}
		function markBuyerActive(idx) {
			if (!buyerResults) { return; }
			var opts = buyerResults.querySelectorAll('[role="option"]');
			Array.prototype.forEach.call(opts, function (el, i) {
				var on = i === idx;
				el.classList.toggle('is-active', on);
				el.setAttribute('aria-selected', on ? 'true' : 'false');
			});
			buyerActive = idx;
			if (buyerSearch) {
				if (idx >= 0 && opts[idx]) { buyerSearch.setAttribute('aria-activedescendant', opts[idx].id); }
				else { buyerSearch.removeAttribute('aria-activedescendant'); }
			}
		}
		function selectBuyer(idx) {
			var b = buyerItems[idx];
			if (!b) { return; }
			if (nameIn) { nameIn.value = b.buyerName || ''; }
			if (emailIn) { emailIn.value = b.buyerEmail || ''; emailIn.dispatchEvent(new Event('input', { bubbles: true })); }
			if (companyIn) { companyIn.value = b.buyerCompany || ''; }
			if (localeIn && b.buyerLocale) { localeIn.value = b.buyerLocale; }
			setBuyerStatus(BCK.t('Details filled. Please check them before saving.'));
			closeBuyerResults();
			if (buyerSearch) { buyerSearch.value = b.buyerName || b.buyerEmail || ''; }
			// Move focus to next logical field (email if empty, else seats).
			var next = (emailIn && !emailIn.value) ? emailIn : seatsIn;
			if (next && typeof next.focus === 'function') { next.focus(); }
		}
		function lookupBuyers() {
			if (!buyerSearch) { return; }
			var q = (buyerSearch.value || '').trim();
			if (q.length < 2) { closeBuyerResults(); setBuyerStatus(''); return; }
			setBuyerStatus(BCK.t('Searching…'));
			BCK.api('/orders/buyers?q=' + encodeURIComponent(q) + '&limit=10', { method: 'GET' }).then(function (d) {
				var items = (d && d.buyers) ? d.buyers : [];
				if ((buyerSearch.value || '').trim() !== q) { return; } // stale response
				if (items.length === 0) {
					closeBuyerResults();
					setBuyerStatus(BCK.t('No matching person found. You can type the details below.'));
					return;
				}
				setBuyerStatus('');
				renderBuyerResults(items);
			}).catch(function () {
				closeBuyerResults();
				setBuyerStatus(BCK.t('Could not load suggestions. You can type the details below.'));
			});
		}
		if (buyerSearch) {
			buyerSearch.addEventListener('input', function () {
				window.clearTimeout(buyerTimer);
				buyerTimer = window.setTimeout(lookupBuyers, 250);
			});
			buyerSearch.addEventListener('keydown', function (ev) {
				if (!buyerResults || buyerResults.hidden) {
					if (ev.key === 'ArrowDown') { lookupBuyers(); }
					return;
				}
				var max = buyerItems.length - 1;
				if (ev.key === 'ArrowDown') {
					ev.preventDefault();
					markBuyerActive(buyerActive < max ? buyerActive + 1 : 0);
				} else if (ev.key === 'ArrowUp') {
					ev.preventDefault();
					markBuyerActive(buyerActive > 0 ? buyerActive - 1 : max);
				} else if (ev.key === 'Enter') {
					if (buyerActive >= 0) { ev.preventDefault(); selectBuyer(buyerActive); }
				} else if (ev.key === 'Escape') {
					ev.preventDefault();
					closeBuyerResults();
					setBuyerStatus('');
				}
			});
			buyerSearch.addEventListener('blur', function () {
				// Delay so click/mousedown on option can fire.
				window.setTimeout(function () {
					if (buyerResults && !buyerResults.contains(document.activeElement) && document.activeElement !== buyerSearch) {
						closeBuyerResults();
					}
				}, 120);
			});
		}

		manualForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var t = splitTarget();
			if (!t || !offeringSel.value) {
				if (summary) {
					summary.hidden = false;
					summary.querySelector('.bck-callout__text').textContent = BCK.t('Pick an offering and a date first.');
					summary.focus && summary.focus();
				}
				return;
			}
			if (amountIn && amountIn.value === '') {
				// no server-echoed total yet — recompute, then resubmit
				quoteSoon();
				return;
			}
			if (submitBtn) { submitBtn.disabled = true; }
			BCK.api('/orders/manual', {
				method: 'POST',
				json: {
					offering_id: parseInt(offeringSel.value, 10),
					target_type: t.type,
					target_id: t.id,
					seats: parseInt(seatsIn && seatsIn.value, 10) || 0,
					buyer_name: (document.getElementById('bck-manual-name') || {}).value || '',
					buyer_email: emailIn ? emailIn.value : '',
					buyer_company: (document.getElementById('bck-manual-company') || {}).value || '',
					buyer_locale: (document.getElementById('bck-manual-locale') || {}).value || '',
					payment_mode: (manualForm.querySelector('input[name="payment_mode"]:checked') || {}).value || 'paid_manual',
					amount_confirmed_cents: parseInt(amountIn.value, 10),
					send_confirmation: !!(sendChk && sendChk.checked && !sendChk.disabled),
					note: (document.getElementById('bck-manual-note') || {}).value || '',
					idem_token: idemIn ? idemIn.value : mintIdem()
				}
			}).then(function (d) {
				if (doneBox) {
					var h = document.getElementById('bck-manual-done-h');
					h.textContent = BCK.t('Booking %s created.', [d.ref || '']);
					var open = document.getElementById('bck-manual-open');
					if (open) { open.href = BCK.appBase() + '/orders/' + d.orderId; }
					manualForm.closest('.bck-card').hidden = true;
					doneBox.hidden = false;
					h.focus();
				}
				BCK.toast('success', BCK.t('Booking created.'));
			}).catch(function (e) {
				if (summary) {
					summary.hidden = false;
					summary.querySelector('.bck-callout__text').textContent =
						(e && e.message) ? e.message : BCK.t('Please check the highlighted fields.');
				}
				BCK.handleError(e); // field errors + focus first invalid
			}).finally(function () {
				if (submitBtn) { submitBtn.disabled = false; }
			});
		});
		var again = document.getElementById('bck-manual-again');
		if (again) {
			again.addEventListener('click', function () {
				if (doneBox) { doneBox.hidden = true; }
				manualForm.closest('.bck-card').hidden = false;
				manualForm.reset();
				if (idemIn) { idemIn.value = mintIdem(); }
				if (amountIn) { amountIn.value = ''; }
				lastTotal = null;
				filterTargets(); applySendVisibility(); applyModeVisibility(); quote();
				if (offeringSel) { offeringSel.focus(); }
			});
		}
	}
}());
