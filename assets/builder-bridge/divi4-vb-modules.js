/**
 * WPOS Builder Bridge — Divi 4 Visual Builder module registration.
 *
 * Hand-written ES2015 (no transpile / build step required). Ships as part
 * of the plugin ZIP and is enqueued only on Divi VB pages.
 *
 * What this does
 * --------------
 * Divi 4's Visual Builder warns "this third party module is not fully
 * compatible" for any module declaring vb_support = 'partial'. To declare
 * vb_support = 'on' (which silences the warning), Divi requires a React
 * component registered against the module's shortcode slug via:
 *
 *   $(window).on('et_builder_api_ready', (e, API) => {
 *     API.registerModules([Component, …]);
 *   });
 *
 * where each Component is a React.Component subclass with `static slug`.
 *
 * EWB widgets are dynamic — admins create them at runtime — so we can't
 * ship a hand-rolled React component per widget. Instead this script
 * generates ONE thin React subclass per active widget, all sharing the
 * same render strategy: AJAX-fetch the widget's server-rendered HTML
 * from /wp-json/wpcursor-bridge/v1/divi-render-module and inject it via
 * dangerouslySetInnerHTML. This matches the public render path exactly
 * (same DiviModuleRenderer) and updates whenever Divi calls the
 * component's render() with new props.
 *
 * No JSX. Plain React.createElement. Compatible with React 16 (Divi 4)
 * without any build pipeline.
 *
 * Phase 1 scope: silence the warning, keep VB editing functional. Per-
 * field reactive rendering is a Phase 2 concern (would need a control
 * schema → Divi field mapping; pending).
 */
(function () {
	'use strict';

	// Bail if no jQuery (Divi guarantees it on VB pages but defend anyway).
	if (typeof window.jQuery === 'undefined') return;

	var $ = window.jQuery;

	// PHP-localized data: { slugs: [...], restUrl, nonce }.
	var BB = window.wposBuilderBridge || {};
	if (!Array.isArray(BB.slugs) || BB.slugs.length === 0) return;
	if (!BB.restUrl) return;

	// AJAX render the widget HTML for a given slug + attrs. Returns a
	// Promise<string>. Fails open with an empty string so the VB doesn't
	// crash when the REST call errors — it just shows blank, the user
	// fixes the slug and tries again.
	function fetchRenderedHtml(slug, attrs) {
		return fetch(BB.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': BB.nonce || '',
			},
			body: JSON.stringify({ slug: slug, attrs: attrs || {} }),
		})
			.then(function (r) {
				if (!r.ok) return { html: '' };
				return r.json();
			})
			.then(function (d) { return (d && typeof d.html === 'string') ? d.html : ''; })
			.catch(function () { return ''; });
	}

	// Stable key for memoization: the only props that affect server render
	// are the saved Divi shortcode attributes. Everything else (`content`
	// thunks, internal handlers) is identity-unstable across re-renders.
	function attrsKey(props) {
		var out = {};
		for (var k in props) {
			if (!Object.prototype.hasOwnProperty.call(props, k)) continue;
			var v = props[k];
			if (typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean' || v === null) {
				out[k] = v;
			}
		}
		try { return JSON.stringify(out); } catch (e) { return ''; }
	}

	// Build one React.Component subclass per slug. They all share the same
	// render strategy: lifecycle-hook into AJAX, dangerouslySetInnerHTML
	// the result.
	function makeRegister(API) {
		var React = window.React;
		if (!React || !React.Component) return;

		function makeClass(slug) {
			function WpcDiviModule(props) {
				React.Component.call(this, props);
				this.state = { html: '' };
				this._lastKey = null;
				this._mounted = false;
			}
			WpcDiviModule.prototype = Object.create(React.Component.prototype);
			WpcDiviModule.prototype.constructor = WpcDiviModule;
			WpcDiviModule.slug = slug;

			WpcDiviModule.prototype._refresh = function () {
				var self = this;
				var key = attrsKey(self.props);
				if (key === self._lastKey) return;
				self._lastKey = key;
				fetchRenderedHtml(slug, self.props).then(function (html) {
					if (!self._mounted) return;
					self.setState({ html: html });
				});
			};

			WpcDiviModule.prototype.componentDidMount = function () {
				this._mounted = true;
				this._refresh();
			};
			WpcDiviModule.prototype.componentDidUpdate = function () {
				this._refresh();
			};
			WpcDiviModule.prototype.componentWillUnmount = function () {
				this._mounted = false;
			};
			WpcDiviModule.prototype.render = function () {
				var html = this.state.html;
				if (!html) {
					return React.createElement(
						'div',
						{
							className: 'wpc-divi-vb-loading',
							style: {
								padding: '24px',
								textAlign: 'center',
								color: '#999',
								fontFamily: 'inherit',
								fontSize: '13px',
							},
						},
						'Loading WPOS widget…'
					);
				}
				return React.createElement('div', {
					className: 'wpc-divi-vb-rendered',
					dangerouslySetInnerHTML: { __html: html },
				});
			};

			return WpcDiviModule;
		}

		var components = BB.slugs.map(makeClass);
		try {
			API.registerModules(components);
		} catch (e) {
			if (window.console && window.console.error) {
				window.console.error('[WPOS BB] registerModules failed:', e);
			}
		}
	}

	$(window).on('et_builder_api_ready', function (event, API) {
		makeRegister(API);
	});
})();
