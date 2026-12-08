/**
 * The chat SPA host of the editor runtime (spec/gutenberg-engine/02-markup.md §5.3 driver 2), enqueued on
 * wp-admin pages for administrators while the engine flag is on (Validate\RuntimeHost).
 *
 * - Every POLL_MS (while the tab is visible) it claims a runtime job nobody ran from
 *   admin-ajax.php?action=wpos_gb_runtime_claim, loads its runtime URL in a hidden same-origin iframe, waits for
 *   the page's `wpos-gb-runtime:ready` message, calls `runJob` over postMessage and sends the write-backs it
 *   returns (gb_apply / gb_validate inputs) to the gb REST routes with the REST nonce, in order.
 * - Messages are accepted only from the iframe it created and only from this origin; calls are posted to this
 *   origin only. Past timeoutMs the job is given up (gb_runtime_unavailable): nothing is written back.
 * - window.wposGbRuntimeHost.run({doc, base_hash, runtime}) and the window event `wpos:gb-runtime-job`
 *   (detail {doc, base_hash, runtime}) run a job handed over directly (for the chat app); every finished job
 *   is announced as `wpos:gb-runtime-result` (detail {doc, job, result, responses}).
 */
(function () {
	'use strict';

	var cfg = window.wposGbRuntimeHostConfig;
	if (!cfg || !window.fetch || !window.Promise || window.top !== window) {
		return;
	}
	var origin = window.location.origin;
	var ROUTES = { gb_apply: 'document/ops', gb_validate: 'validate' };
	var busy = false;

	function unavailable(reason) {
		return { ok: false, error: { code: 'gb_runtime_unavailable', reason: reason } };
	}

	function runtimeUrl(runtime) {
		try {
			var u = new URL(runtime.url, origin);
			if (u.origin !== origin || !/\/admin-post\.php$/.test(u.pathname) || u.searchParams.get('action') !== 'wpos_gb_runtime') {
				return null;
			}
			return u.href;
		} catch (e) {
			return null;
		}
	}

	/** Run one job in a hidden iframe; resolves runJob's result (never rejects). */
	function run(entry) {
		var runtime = entry && entry.runtime;
		var href = runtime && runtimeUrl(runtime);
		if (!href) {
			return Promise.resolve(unavailable('bad_job'));
		}
		return new Promise(function (resolve) {
			var frame = document.createElement('iframe');
			var id = 'j' + Math.random().toString(36).slice(2);
			var done = false;
			var finish = function (result) {
				if (done) {
					return;
				}
				done = true;
				clearTimeout(timer);
				window.removeEventListener('message', onMessage);
				if (frame.parentNode) {
					frame.parentNode.removeChild(frame);
				}
				resolve(result);
			};
			var timer = setTimeout(function () { finish(unavailable('timeout')); }, cfg.timeoutMs || 45000);
			var onMessage = function (event) {
				var d = event.data;
				if (event.origin !== origin || event.source !== frame.contentWindow || !d || d.v !== cfg.protocol) {
					return;
				}
				if (d.type === 'wpos-gb-runtime:ready') {
					frame.contentWindow.postMessage({
						type: 'wpos-gb-runtime:call', v: cfg.protocol, id: id, fn: 'runJob',
						input: { doc: entry.doc || '', base_hash: entry.base_hash || '', runtime: runtime },
						options: { timeoutMs: cfg.timeoutMs || 45000 }
					}, origin);
				} else if (d.type === 'wpos-gb-runtime:failed') {
					finish(unavailable('runtime_failed'));
				} else if (d.type === 'wpos-gb-runtime:result' && d.id === id) {
					finish(d.ok ? d.result : unavailable((d.error && d.error.reason) || 'error'));
				}
			};
			window.addEventListener('message', onMessage);
			frame.setAttribute('aria-hidden', 'true');
			frame.setAttribute('tabindex', '-1');
			frame.title = 'WPOS editor runtime';
			frame.style.cssText = 'position:absolute;width:0;height:0;border:0;visibility:hidden;left:-9999px;top:-9999px;';
			frame.src = href;
			document.body.appendChild(frame);
		});
	}

	/** Send the write-backs in order; resolves [{tool, status, body}]. */
	function submit(result) {
		var responses = [];
		var chain = Promise.resolve();
		((result && result.ok && result.writebacks) || []).forEach(function (w) {
			var route = ROUTES[w && w.tool];
			if (!route) {
				return;
			}
			chain = chain.then(function () {
				return fetch(cfg.restUrl + route, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.restNonce },
					body: JSON.stringify(w.input)
				}).then(function (r) {
					return r.json().catch(function () { return null; }).then(function (body) {
						responses.push({ tool: w.tool, status: r.status, body: body });
					});
				}, function () {
					responses.push({ tool: w.tool, status: 0, body: null });
				});
			});
		});
		return chain.then(function () { return responses; });
	}

	function handle(entry) {
		return run(entry).then(function (result) {
			return submit(result).then(function (responses) {
				var detail = { doc: entry.doc || '', job: entry.runtime && entry.runtime.job, result: result, responses: responses };
				try {
					window.dispatchEvent(new CustomEvent('wpos:gb-runtime-result', { detail: detail }));
				} catch (e) { /* old browsers */ }
				return detail;
			});
		});
	}

	function claim() {
		if (busy || document.hidden) {
			return Promise.resolve(null);
		}
		busy = true;
		var body = new URLSearchParams();
		body.set('action', cfg.action);
		body.set('nonce', cfg.nonce);
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (res) {
				var entry = res && res.success && res.data && res.data.job;
				return entry ? handle(entry) : null;
			})
			.catch(function () { return null; })
			.then(function (v) { busy = false; return v; });
	}

	window.addEventListener('wpos:gb-runtime-job', function (event) {
		if (event && event.detail && event.detail.runtime) {
			handle(event.detail);
		}
	});
	window.wposGbRuntimeHost = Object.freeze({ run: handle, claim: claim });
	setTimeout(claim, 2000);
	setInterval(claim, Math.max(2000, cfg.pollMs || 10000));
}());
