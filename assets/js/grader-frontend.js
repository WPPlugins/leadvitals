/* LeadVitals: front-end flow. No dependencies. Pro adds its report sections through window.LeadVitals.pro. */
(function () {
	'use strict';

	var cfg = window.LEADVITALS_CONFIG;
	var root = document.getElementById('lbg-wrapper');
	if (!cfg || !root) {
		return;
	}

	var NS = 'http://www.w3.org/2000/svg';
	var STEPS = [
		'Finding your Google Maps listing',
		'Checking your rating and reviews',
		'Testing mobile speed',
		'Checking your website and AI-search signals',
		'Scoring everything',
		'Writing your report'
	];
	var INDUSTRY_TITLES = {
		general: 'Quote and estimate checks'
	};

	var state = {
		teaser: null,
		audit: null,
		business: '',
		city: '',
		lastFocus: null,
		timer: null
	};

	/* ---------- small helpers ---------- */

	function q(sel, ctx) {
		return (ctx || root).querySelector(sel);
	}

	// Builds elements with textContent only, so server data can never inject markup.
	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) {
			node.className = cls;
		}
		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}
		return node;
	}

	function clear(node) {
		while (node.firstChild) {
			node.removeChild(node.firstChild);
		}
	}

	function showStep(n) {
		var steps = root.querySelectorAll('.lbg-step');
		for (var i = 0; i < steps.length; i++) {
			steps[i].hidden = steps[i].getAttribute('data-step') !== String(n);
		}
		root.classList.toggle('lbg-on-report', n === 5);
		var card = q('.lbg-card');
		if (card && card.scrollIntoView) {
			card.scrollIntoView({ behavior: 'smooth', block: 'start' });
		}
	}

	function setError(name, message) {
		var box = q('[data-error="' + name + '"]');
		if (!box) {
			return;
		}
		box.textContent = message || '';
		box.hidden = !message;
	}

	function scoreColor(score) {
		if (score >= 75) {
			return '#16a34a';
		}
		if (score >= 50) {
			return '#d97706';
		}
		return '#dc2626';
	}

	function scoreLabel(score) {
		if (score >= 75) {
			return 'Looking strong';
		}
		if (score >= 50) {
			return 'Room to improve';
		}
		return 'Needs attention';
	}

	/*
	 * Some managed hosts wall off the REST API from logged-out visitors: /wp-json/ answers 401 before WordPress
	 * runs. When that happens the widget switches to admin-ajax.php for the rest of the visit, which hands the
	 * request to the same route on the server (same token, limits and checks). Only answers that can't have come
	 * from LeadVitals itself trigger the switch, so a real "page expired" or a typo in a field never does.
	 */
	var useAjax = false;

	function endpoint(path) {
		if (!useAjax) {
			return cfg.restUrl + path;
		}
		var parts = path.split('?');
		return cfg.ajaxUrl + '&route=' + encodeURIComponent(parts[0]) + (parts[1] ? '&' + parts[1] : '');
	}

	function walled(status, data) {
		if (useAjax || !cfg.ajaxUrl) {
			return false;
		}
		var ours = data && typeof data.code === 'string' && (data.code.indexOf('leadvitals_') === 0 || data.code === 'rest_invalid_param' || data.code === 'rest_missing_callback_param');
		if (ours) {
			return false;
		}
		return status === 401 || status === 403 || status === 404 || status === 405;
	}

	function readJson(res) {
		return res.text().then(function (text) {
			var data = null;
			try {
				data = text ? JSON.parse(text) : null;
			} catch (e) {
				data = null;
			}
			return { res: res, data: data };
		});
	}

	// Sends once over REST; if the host's wall answers, switches to admin-ajax and sends again. A wall answers before
	// WordPress runs, so the first try never reached the scan and the retry can't run a paid scan twice.
	function send(path, init) {
		var attempt = function () {
			return fetch(endpoint(path), init()).then(readJson);
		};
		return attempt().then(function (r) {
			if (walled(r.res.status, r.data)) {
				useAjax = true;
				return attempt();
			}
			return r;
		});
	}

	function postJson(path, body) {
		return send(path, function () {
			var headers = {
				'Content-Type': 'application/json',
				'X-LeadVitals-Nonce': cfg.nonce
			};
			// Only a logged-in visitor sends WordPress's own REST nonce (it keeps them logged in for this request, so the
			// nonce above still matches). A logged-out visitor must not send one: a stale copy is rejected outright.
			if (cfg.loggedIn && cfg.restNonce && !useAjax) {
				headers['X-WP-Nonce'] = cfg.restNonce;
			}
			return {
				method: 'POST',
				credentials: 'same-origin',
				headers: headers,
				body: JSON.stringify(body)
			};
		}).then(function (r) {
			var res = r.res;
			var data = r.data;
			if (!res.ok) {
				var msg = data && data.message ? data.message : 'Something went wrong. Please try again.';
				if (res.status === 403) {
					msg = 'This page has expired. Please refresh it and try again.';
				}
				var err = new Error(msg);
				err.status = res.status;
				throw err;
			}
			if (!data) {
				throw new Error('We got an unexpected reply. Please try again.');
			}
			return data;
		});
	}

	/*
	 * Hosts cache the page, and a cached copy carries an old security token. A logged-out visitor therefore asks the
	 * server for a fresh one (unique URL, never cached) before the first request, then reuses it for ten minutes. If
	 * that call fails the embedded token is used as before. Logged-in pages are never cached, so they keep theirs.
	 */
	var nonceFresh = false;
	var noncePending = null;

	function refreshNonce() {
		if (cfg.loggedIn || nonceFresh) {
			return Promise.resolve();
		}
		if (noncePending) {
			return noncePending;
		}
		noncePending = send('nonce?_=' + Date.now(), function () {
			return { method: 'GET', credentials: 'omit', cache: 'no-store' };
		})
			.then(function (r) {
				var data = r.res.ok ? r.data : null;
				if (data && data.nonce) {
					cfg.nonce = data.nonce;
					nonceFresh = true;
					setTimeout(function () {
						nonceFresh = false;
					}, 10 * 60 * 1000);
				}
			})
			.catch(function () {})
			.then(function () {
				noncePending = null;
			});
		return noncePending;
	}

	function api(path, body) {
		return refreshNonce().then(function () {
			return postJson(path, body);
		});
	}

	/*
	 * What Pro builds on. Pro's script loads after this one and sets lv.pro;
	 * nothing here calls it until a report is shown.
	 */
	var lv = window.LeadVitals = {
		cfg: cfg,
		root: root,
		q: q,
		el: el,
		clear: clear,
		setError: setError,
		scoreColor: scoreColor,
		steps: STEPS,
		industryTitles: INDUSTRY_TITLES,
		getAudit: function () {
			return state.audit;
		},
		pro: null
	};

	/* ---------- gauge ---------- */

	function buildGauge(container, score) {
		clear(container);
		var r = 60;
		var circ = 2 * Math.PI * r;

		var svg = document.createElementNS(NS, 'svg');
		svg.setAttribute('viewBox', '0 0 140 140');
		svg.setAttribute('class', 'lbg-gauge');
		svg.setAttribute('role', 'img');
		svg.setAttribute('aria-label', 'Score ' + score + ' out of 100');

		var track = document.createElementNS(NS, 'circle');
		track.setAttribute('class', 'lbg-gauge-track');
		track.setAttribute('cx', '70');
		track.setAttribute('cy', '70');
		track.setAttribute('r', String(r));
		track.setAttribute('fill', 'none');
		track.setAttribute('stroke', '#e5e7eb');
		track.setAttribute('stroke-width', '12');

		var fill = document.createElementNS(NS, 'circle');
		fill.setAttribute('class', 'lbg-gauge-fill');
		fill.setAttribute('cx', '70');
		fill.setAttribute('cy', '70');
		fill.setAttribute('r', String(r));
		fill.setAttribute('stroke', scoreColor(score));
		fill.setAttribute('fill', 'none');
		fill.setAttribute('stroke-width', '12');
		fill.setAttribute('stroke-linecap', 'round');
		fill.setAttribute('transform', 'rotate(-90 70 70)');
		fill.setAttribute('stroke-dasharray', String(circ));
		fill.setAttribute('stroke-dashoffset', String(circ));

		var num = document.createElementNS(NS, 'text');
		num.setAttribute('class', 'lbg-gauge-num');
		num.setAttribute('x', '70');
		num.setAttribute('y', '76');
		num.setAttribute('text-anchor', 'middle');
		num.setAttribute('font-size', '38');
		num.setAttribute('font-weight', '800');
		num.setAttribute('font-family', 'Arial, Helvetica, sans-serif');
		num.setAttribute('fill', '#111827');
		num.textContent = '0';

		var of = document.createElementNS(NS, 'text');
		of.setAttribute('class', 'lbg-gauge-of');
		of.setAttribute('x', '70');
		of.setAttribute('y', '94');
		of.setAttribute('text-anchor', 'middle');
		of.setAttribute('font-size', '11');
		of.setAttribute('font-family', 'Arial, Helvetica, sans-serif');
		of.setAttribute('fill', '#6b7280');
		of.textContent = 'out of 100';

		svg.appendChild(track);
		svg.appendChild(fill);
		svg.appendChild(num);
		svg.appendChild(of);
		container.appendChild(svg);

		var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		if (reduce) {
			fill.setAttribute('stroke-dashoffset', String(circ * (1 - score / 100)));
			num.textContent = String(score);
			return;
		}

		// Next frame so the CSS transition runs from the empty state.
		window.requestAnimationFrame(function () {
			window.requestAnimationFrame(function () {
				fill.setAttribute('stroke-dashoffset', String(circ * (1 - score / 100)));
			});
		});

		var start = null;
		var duration = 1400;
		function tick(ts) {
			if (start === null) {
				start = ts;
			}
			var p = Math.min(1, (ts - start) / duration);
			var eased = 1 - Math.pow(1 - p, 3);
			num.textContent = String(Math.round(score * eased));
			if (p < 1) {
				window.requestAnimationFrame(tick);
			}
		}
		window.requestAnimationFrame(tick);
	}

	/* ---------- step 2: live progress ---------- */

	function startSimulator() {
		var bar = q('.lbg-progress-bar');
		var wrap = q('.lbg-progress');
		var status = q('[data-status]');
		var list = q('[data-steps]');
		var i = 0;
		var pct = 4;

		clear(list);
		var items = lv.steps.map(function (label) {
			var li = el('li', 'lbg-pstep', label);
			list.appendChild(li);
			return li;
		});

		function paint() {
			var active = Math.min(i, items.length - 1);
			items.forEach(function (li, n) {
				li.className = 'lbg-pstep' + (n < active ? ' lbg-done' : (n === active ? ' lbg-active' : ''));
			});
			status.textContent = lv.steps[active] + '...';
			bar.style.width = pct + '%';
			wrap.setAttribute('aria-valuenow', String(Math.round(pct)));
		}
		paint();

		state.timer = window.setInterval(function () {
			i += 1;
			// Creep towards 92% and wait there; the real response finishes the bar.
			pct = Math.min(92, pct + (92 - pct) * 0.22);
			paint();
		}, 3200);
	}

	function stopSimulator(done) {
		if (state.timer) {
			window.clearInterval(state.timer);
			state.timer = null;
		}
		if (done) {
			q('.lbg-progress-bar').style.width = '100%';
			q('.lbg-progress').setAttribute('aria-valuenow', '100');
			var items = root.querySelectorAll('.lbg-pstep');
			for (var n = 0; n < items.length; n++) {
				items[n].className = 'lbg-pstep lbg-done';
			}
		}
	}

	/* ---------- step 3: teaser ---------- */

	function renderTeaser(t) {
		buildGauge(q('[data-gauge]'), t.overall_score);
		q('[data-score-heading]').textContent = t.business_name + ': ' + scoreLabel(t.overall_score);
		q('[data-summary]').textContent = t.summary || '';
		var healthy = !!t.healthy;
		q('[data-teaser-flaw]').textContent = healthy
			? (t.teaser_flaw || 'Your online presence is in great shape.')
			: (t.teaser_flaw || 'We found areas to improve in your online presence.');
		var badge = q('[data-teaser-badge]');
		badge.textContent = t.is_unlisted ? 'Critical risk' : (healthy ? 'Looking strong' : 'Problem found');
		badge.classList.toggle('lbg-badge-bad', !healthy);
		badge.classList.toggle('lbg-badge-good', healthy);
		q('.lbg-teaser').classList.toggle('lbg-teaser-critical', !!t.is_unlisted);

		// Only WordPress admins receive this: why the business was called unlisted.
		var old = q('[data-admin-debug]');
		if (old) {
			old.parentNode.removeChild(old);
		}
		if (t.admin_debug) {
			var d = t.admin_debug, msg;
			if (t.is_unlisted) {
				var names = (d.google_returned || []).join(', ');
				msg = 'Searched for "' + d.query + '". ' + (names ? 'Google returned: ' + names + ', and none matched.' : 'Google returned no results at all.');
			} else {
				msg = 'Google main type: ' + (d.primary_type || 'none') + '. Other types: ' + ((d.google_types || []).join(', ') || 'none') + '. '
					+ (!cfg.pro ? 'Competitor comparison is part of LeadVitals Pro.' : (d.competitor_query ? 'Competitors searched as "' + d.competitor_query + '".' : 'No usable type, so no competitor search.'));
			}
			var note = el('p', 'lbg-admin-debug', 'Admin only (visitors do not see this). ' + msg);
			note.setAttribute('data-admin-debug', '');
			q('.lbg-teaser').appendChild(note);
		}
	}

	/* ---------- step 5: full report ---------- */

	function fillList(selector, items) {
		var ul = q(selector);
		clear(ul);
		(items || []).forEach(function (text) {
			ul.appendChild(el('li', '', text));
		});
	}

	function renderAeo(audit) {
		var section = q('[data-section="aeo"]');
		var box = q('[data-aeo]');
		var aeo = audit.aeo;
		if (!aeo) {
			section.hidden = true;
			return;
		}
		section.hidden = false;
		clear(box);

		var head = el('div', 'lbg-aeo-head');
		head.appendChild(el('span', 'lbg-aeo-score', aeo.score + '/100'));
		var meter = el('div', 'lbg-meter');
		var fill = el('span', 'lbg-meter-fill');
		fill.style.width = Math.max(0, Math.min(100, aeo.score)) + '%';
		fill.style.background = scoreColor(aeo.score);
		meter.appendChild(fill);
		head.appendChild(meter);
		box.appendChild(head);
		box.appendChild(el('p', 'lbg-fine lbg-left', 'How clearly your website tells Google AI Overviews and AI assistants who you are, where you are and what you do.'));

		var ul = el('ul', 'lbg-checks');
		(aeo.checks || []).forEach(function (c) {
			var li = el('li', c.ok ? 'lbg-check-pass' : 'lbg-check-fail');
			li.appendChild(el('strong', '', c.label));
			if (!c.ok && c.hint) {
				li.appendChild(el('span', 'lbg-check-hint', c.hint));
			}
			ul.appendChild(li);
		});
		box.appendChild(ul);
	}

	function renderNiche(audit) {
		var section = q('[data-section="niche"]');
		var ul = q('[data-niche]');
		var checks = audit.niche_checks || [];
		if (!checks.length) {
			section.hidden = true;
			return;
		}
		section.hidden = false;
		q('[data-niche-title]').textContent = INDUSTRY_TITLES[audit.checks_set || audit.industry] || INDUSTRY_TITLES.general;
		clear(ul);
		checks.forEach(function (c) {
			var cls = c.status === 'pass' ? 'lbg-check-pass' : (c.status === 'fail' ? 'lbg-check-fail' : 'lbg-check-unknown');
			var li = el('li', cls);
			li.appendChild(el('strong', '', c.label));
			if (c.status === 'fail' && c.hint) {
				li.appendChild(el('span', 'lbg-check-hint', c.hint));
			} else if (c.status === 'unknown') {
				li.appendChild(el('span', 'lbg-check-hint', 'We could not read the website to check this.'));
			}
			ul.appendChild(li);
		});
	}

	function renderPlan(audit) {
		var section = q('[data-section="plan"]');
		var box = q('[data-plan]');
		var plan = audit.action_plan || [];
		if (!plan.length) {
			section.hidden = true;
			return;
		}
		section.hidden = false;
		clear(box);
		plan.forEach(function (p) {
			var card = el('div', 'lbg-phase lbg-avoid');
			card.appendChild(el('span', 'lbg-phase-tag', p.phase));
			card.appendChild(el('strong', 'lbg-phase-focus', p.focus));
			var ul = el('ul', 'lbg-phase-list');
			(p.actions || []).forEach(function (a) {
				ul.appendChild(el('li', '', a));
			});
			card.appendChild(ul);
			box.appendChild(card);
		});
	}

	function renderFull(audit) {
		buildGauge(q('[data-gauge-full]'), audit.overall_score);
		q('[data-full-heading]').textContent = audit.business_name + ': ' + audit.overall_score + '/100';
		q('[data-full-summary]').textContent = audit.summary || '';
		q('[data-report-date]').textContent = '- ' + new Date().toLocaleDateString('en-CA', { year: 'numeric', month: 'long', day: 'numeric' });

		var alertBox = q('[data-unlisted-alert]');
		clear(alertBox);
		if (audit.is_unlisted) {
			alertBox.appendChild(el('strong', '', audit.critical_flag || 'CRITICAL RISK: Business Not Listed on Google Maps'));
			alertBox.appendChild(el('p', '', 'Customers searching Google Maps cannot find this business. Fixing this is the first job.'));
			alertBox.hidden = false;
		} else {
			alertBox.hidden = true;
		}

		renderAeo(audit);
		renderNiche(audit);
		var healthy = !!audit.healthy;
		q('[data-section="problems"]').hidden = healthy;
		q('[data-section="fix"]').hidden = healthy;
		q('[data-section="healthy"]').hidden = !healthy;
		q('[data-plan-title]').textContent = healthy ? '30-day maintenance plan' : '30-day action blueprint';
		fillList('[data-flaws]', audit.top_flaws);
		fillList('[data-leaks]', audit.revenue_leaks);
		fillList('[data-wins]', audit.wins);
		q('[data-fix]').textContent = audit.quick_fix_recommendation || '';
		fillList('[data-maintain]', healthy ? audit.maintain : []);
		fillList('[data-polish]', healthy ? audit.polish : []);
		q('[data-polish-wrap]').hidden = !(healthy && audit.polish && audit.polish.length);
		renderPlan(audit);

		var credit = q('[data-credit]');
		if (cfg.showPoweredBy) {
			credit.textContent = 'Powered by LeadVitals';
			credit.hidden = false;
		} else {
			credit.hidden = true;
		}

		if (lv.pro && lv.pro.renderFull) {
			lv.pro.renderFull(audit);
		}

		var cta = q('[data-cta]');
		var ctaUrl = healthy ? cfg.healthyCtaUrl : cfg.ctaUrl;
		if (ctaUrl) {
			cta.textContent = (healthy ? cfg.healthyCtaText : cfg.ctaText) || 'Book a free strategy call';
			cta.href = ctaUrl;
			cta.hidden = false;
		} else {
			cta.hidden = true;
		}
	}

	/* ---------- step 4: gate modal ---------- */

	function openGate() {
		var modal = q('[data-modal]');
		state.lastFocus = document.activeElement;
		modal.hidden = false;
		var first = q('#lbg-name');
		if (first) {
			first.focus();
		}
	}

	function closeGate() {
		var modal = q('[data-modal]');
		modal.hidden = true;
		if (state.lastFocus && state.lastFocus.focus) {
			state.lastFocus.focus();
		}
	}

	function markInvalid(input, bad) {
		input.classList.toggle('lbg-invalid', !!bad);
	}

	/* ---------- wiring ---------- */

	var scanForm = q('[data-form="scan"]');
	var leadForm = q('[data-form="lead"]');

	scanForm.addEventListener('submit', function (e) {
		e.preventDefault();
		setError('scan', '');

		var nameInput = scanForm.elements.business_name;
		var cityInput = scanForm.elements.city;
		var name = nameInput.value.trim();
		var city = cityInput.value.trim();
		var industry = scanForm.elements.industry ? scanForm.elements.industry.value : '';

		markInvalid(nameInput, name.length < 2);
		markInvalid(cityInput, city.length < 2);
		if (name.length < 2 || city.length < 2) {
			setError('scan', 'Please enter your business name and city.');
			return;
		}

		var btn = scanForm.querySelector('button[type="submit"]');
		btn.disabled = true;
		state.business = name;
		state.city = city;

		showStep(2);
		startSimulator();

		api('scan', { business_name: name, city: city, industry: industry }).then(function (teaser) {
			state.teaser = teaser;
			stopSimulator(true);
			// Brief pause so the full bar is visible.
			window.setTimeout(function () {
				renderTeaser(teaser);
				showStep(3);
				btn.disabled = false;
			}, 500);
		}).catch(function (err) {
			stopSimulator(false);
			showStep(1);
			setError('scan', err.message);
			btn.disabled = false;
		});
	});

	q('[data-open-gate]').addEventListener('click', openGate);
	q('[data-close-gate]').addEventListener('click', closeGate);

	q('[data-modal]').addEventListener('click', function (e) {
		if (e.target === e.currentTarget) {
			closeGate();
		}
	});

	document.addEventListener('keydown', function (e) {
		var modal = q('[data-modal]');
		if (e.key === 'Escape' && modal && !modal.hidden) {
			closeGate();
		}
	});

	leadForm.addEventListener('submit', function (e) {
		e.preventDefault();
		setError('lead', '');

		var f = leadForm.elements;
		var name = f.name.value.trim();
		var email = f.email.value.trim();
		var phone = f.phone.value.trim();
		var phoneDigits = phone.replace(/\D/g, '');

		var badName = name.length < 2;
		var badEmail = !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
		var badPhone = phoneDigits.length < 7 || phoneDigits.length > 15;

		markInvalid(f.name, badName);
		markInvalid(f.email, badEmail);
		markInvalid(f.phone, badPhone);

		if (badName || badEmail || badPhone) {
			setError('lead', 'Please fill in your name, a valid email and a valid phone number.');
			return;
		}
		if (!state.teaser) {
			setError('lead', 'Your report has expired. Please run the scan again.');
			return;
		}

		var btn = leadForm.querySelector('button[type="submit"]');
		btn.disabled = true;

		api('capture-lead', {
			name: name,
			email: email,
			phone: phone,
			business_name: state.teaser.business_name || state.business,
			audit_id: state.teaser.audit_id,
			leadvitals_trap: f.leadvitals_trap.value
		}).then(function (res) {
			if (!res.audit) {
				throw new Error('We could not load your report. Please try again.');
			}
			state.audit = res.audit;
			closeGate();
			renderFull(res.audit);
			showStep(5);
			btn.disabled = false;
		}).catch(function (err) {
			setError('lead', err.message);
			btn.disabled = false;
		});
	});
})();
