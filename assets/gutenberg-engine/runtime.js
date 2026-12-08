/**
 * The editor runtime (spec/gutenberg-engine/02-markup.md §5.1): a pure function host inside the site's own
 * block editor scripts, printed by Validate\RuntimeScreen on admin-post.php?action=wpos_gb_runtime.
 *
 * window.wposGb = {
 *   version: 1,                    the protocol (EditorBridge::PROTOCOL)
 *   ready: Promise,                core blocks registered, third-party editor scripts loaded
 *   validate(content)    -> [{path, name, valid, deprecated, issues, registered}]
 *   materialize(blocks)  -> [{path, html, save: "markup"|"inner_only"|"none", registered, error?}]
 *   migrate(content)     -> {content, changed: [paths]}
 *   runJob({doc, base_hash, runtime}, {timeoutMs}) -> {ok, job, outputs, writebacks, warnings} | {ok: false, error}
 * }
 * Every function takes and returns plain JSON and resolves a Promise, so a headless browser can call it with
 * page.evaluate() and the chat SPA host through postMessage (same origin only, from the parent frame only).
 *
 * It makes no request to the site and stores nothing. WordPress 7.1.5 sources it relies on:
 * wp-includes/js/dist/blocks.js (parse → parseRawBlock / applyBlockValidation / applyBlockDeprecatedVersions,
 * validateBlock, createBlock, getSaveElement, getSaveContent, serialize, getInnerBlocksProps → serialize(inner,
 * {isInnerBlocks: true})), block-library.js (registerCoreBlocks, called by wp.editPost.initializeEditor in
 * wp-admin/edit-form-blocks.php, which this page does not run) and block-serialization-default-parser.js.
 */
(function () {
	'use strict';

	var VERSION = 1;
	var SLOT = 'wpos/runtime-slot';
	var MARK = '<!--wpos:inner-->';
	var SLOT_RE = /<!-- wp:wpos\/runtime-slot (?:\{[\s\S]*?\} )?\/-->/g;
	var MAX_ISSUES = 10;
	var MAX_ISSUE_CHARS = 2000;
	var MAX_OPS = 200;

	var wp = window.wp || {};
	var B = wp.blocks;

	function setup() {
		// The post editor registers core blocks in initializeEditor() after every plugin script has loaded.
		if (wp.blockLibrary && !B.getBlockType('core/paragraph')) {
			wp.blockLibrary.registerCoreBlocks();
		}
		var settings = window.wposGbRuntimeSettings;
		if (settings && wp.data && wp.data.dispatch && wp.blockEditor) {
			try {
				wp.data.dispatch(wp.blockEditor.store).updateSettings(settings);
			} catch (e) { /* settings are optional for save() */ }
		}
		if (!B.getBlockType(SLOT)) {
			// The inner-block placeholder of materialize(): serializes to a void delimiter, replaced by MARK.
			B.registerBlockType(SLOT, {
				apiVersion: 3,
				title: 'WPOS inner slot',
				category: 'text',
				attributes: {},
				supports: { inserter: false, html: false, reusable: false, className: false, customClassName: false },
				edit: function () { return null; },
				save: function () { return null; }
			});
		}
	}

	var ready = new Promise(function (resolve, reject) {
		if (!B || !wp.domReady) {
			reject(new Error('wp.blocks is not loaded'));
			return;
		}
		wp.domReady(function () {
			try {
				setup();
			} catch (e) {
				reject(e);
				return;
			}
			// Let other domReady callbacks (late registrations) run first.
			setTimeout(resolve, 0);
		});
	});

	function fmt(args) {
		if (!args || !args.length) {
			return '';
		}
		var rest = Array.prototype.slice.call(args, 1);
		var text = String(args[0]).replace(/%[sdoO]/g, function () {
			var v = rest.shift();
			if (v && typeof v === 'object') {
				// The validator's %o arguments: a block type, or an HTML token of simple-html-tokenizer.
				if (v.name) {
					return String(v.name);
				}
				if (v.tagName) {
					return '<' + (v.type === 'EndTag' ? '/' : '') + v.tagName + '>';
				}
				if (typeof v.chars === 'string') {
					return JSON.stringify(v.chars);
				}
				try {
					return JSON.stringify(v).slice(0, 200);
				} catch (e) {
					return '[object]';
				}
			}
			return String(v);
		});
		if (rest.length) {
			text += ' ' + rest.map(String).join(' ');
		}
		return text.length > MAX_ISSUE_CHARS ? text.slice(0, MAX_ISSUE_CHARS) + '…' : text;
	}

	function issuesOf(block) {
		return (block.validationIssues || []).slice(0, MAX_ISSUES).map(function (i) {
			return fmt(i && i.args);
		});
	}

	function isFallback(name) {
		return name === B.getFreeformContentHandlerName() || name === B.getUnregisteredTypeHandlerName();
	}

	function walk(blocks, prefix, visit) {
		blocks.forEach(function (block, i) {
			var path = prefix === '' ? String(i) : prefix + '.' + i;
			visit(block, path);
			walk(block.innerBlocks || [], path, visit);
		});
	}

	function validateSync(content) {
		if (typeof content !== 'string') {
			throw new Error('validate takes block markup');
		}
		var out = [];
		walk(B.parse(content), '', function (block, path) {
			var name = block.name;
			if (name === B.getUnregisteredTypeHandlerName()) {
				out.push({
					path: path,
					name: (block.attributes && block.attributes.originalName) || name,
					valid: true,
					deprecated: false,
					issues: ['Block "' + ((block.attributes && block.attributes.originalName) || name) + '" is not registered in the editor runtime.'],
					registered: false
				});
				return;
			}
			var valid = !!block.isValid;
			var deprecated = false;
			if (valid && !isFallback(name) && name !== 'core/html') {
				// parse() marks a block valid after a deprecation migrated it; the current save() of the
				// migrated attributes then no longer equals the stored markup.
				try {
					deprecated = !B.validateBlock(block)[0];
				} catch (e) {
					deprecated = false;
				}
			}
			out.push({ path: path, name: name, valid: valid, deprecated: deprecated, issues: valid ? [] : issuesOf(block), registered: true });
		});
		return out;
	}

	function classify(element, html) {
		if (element === null || element === undefined || element === false) {
			return 'none';
		}
		return html.split(MARK).join('').trim() === '' ? 'inner_only' : 'markup';
	}

	function materializeSync(blocks) {
		if (!Array.isArray(blocks)) {
			throw new Error('materialize takes a list of blocks');
		}
		return blocks.map(function (b) {
			var path = String(b && b.path);
			var name = b && b.name;
			var type = typeof name === 'string' ? B.getBlockType(name) : null;
			if (!type || name === SLOT) {
				return { path: path, name: typeof name === 'string' ? name : null, html: '', save: 'none', registered: false };
			}
			try {
				var count = Math.max(0, parseInt(b.inner_count, 10) || 0);
				var inner = [];
				for (var i = 0; i < count; i++) {
					inner.push(B.createBlock(SLOT));
				}
				var block = B.createBlock(name, b.attrs && typeof b.attrs === 'object' ? b.attrs : {}, inner);
				var element = B.getSaveElement(type, block.attributes, block.innerBlocks);
				var html = B.getSaveContent(type, block.attributes, block.innerBlocks).replace(SLOT_RE, MARK);
				var save = classify(element, html);
				return { path: path, html: save === 'none' ? '' : html, save: save, registered: true };
			} catch (e) {
				return { path: path, html: '', save: 'none', registered: true, error: String(e && e.message ? e.message : e) };
			}
		});
	}

	function sortKeys(v) {
		if (Array.isArray(v)) {
			return v.map(sortKeys);
		}
		if (v && typeof v === 'object') {
			var o = {};
			Object.keys(v).sort().forEach(function (k) { o[k] = sortKeys(v[k]); });
			return o;
		}
		return v;
	}

	function rawNodes(blocks) {
		// Top-level whitespace between blocks is not a node (the engine's Tree "gaps", 01 §4).
		return blocks.filter(function (b) {
			return b.blockName !== null || (b.innerHTML || '').trim() !== '';
		});
	}

	function ownOf(raw) {
		return JSON.stringify([
			raw.blockName || B.getFreeformContentHandlerName(),
			sortKeys(raw.attrs || {}),
			(raw.innerContent || []).map(function (s) { return s === null ? null : s.trim(); })
		]);
	}

	function diff(before, after, prefix, changed) {
		var n = Math.max(before.length, after.length);
		for (var i = 0; i < n; i++) {
			var path = prefix === '' ? String(i) : prefix + '.' + i;
			var a = before[i];
			var b = after[i];
			if (!b) {
				continue;
			}
			if (!a || ownOf(a) !== ownOf(b) || (a.innerBlocks || []).length !== (b.innerBlocks || []).length) {
				changed.push(path);
				if (!a || (a.innerBlocks || []).length !== (b.innerBlocks || []).length) {
					continue;
				}
			}
			diff(a.innerBlocks || [], b.innerBlocks || [], path, changed);
		}
	}

	function migrateSync(content) {
		if (typeof content !== 'string') {
			throw new Error('migrate takes block markup');
		}
		var out = B.serialize(B.parse(content));
		var changed = [];
		var parser = wp.blockSerializationDefaultParser;
		if (parser && out !== content) {
			diff(rawNodes(parser.parse(content)), rawNodes(parser.parse(out)), '', changed);
		}
		return { content: out, changed: changed };
	}

	function wrap(fn) {
		return function (input) {
			return ready.then(function () { return fn(input); });
		};
	}

	var api = {
		validate: wrap(validateSync),
		materialize: wrap(materializeSync),
		migrate: wrap(migrateSync)
	};

	function withTimeout(promise, ms) {
		return new Promise(function (resolve, reject) {
			var t = setTimeout(function () { reject(new Error('timeout')); }, ms);
			promise.then(function (v) { clearTimeout(t); resolve(v); }, function (e) { clearTimeout(t); reject(e); });
		});
	}

	function writebacksOf(doc, baseHash, job, outputs, warnings) {
		var out = [];
		outputs.forEach(function (o) {
			if (o.fn === 'materialize') {
				var ops = [];
				o.output.forEach(function (r) {
					if (!r.registered) {
						warnings.push({ code: 'gb_runtime_unregistered', path: r.path, name: r.name || null });
						return;
					}
					if (r.error) {
						warnings.push({ code: 'gb_runtime_unavailable', path: r.path, reason: 'save() failed: ' + r.error });
						return;
					}
					// save "none": an empty html makes the void delimiter (the dynamic path, 02 §5.4).
					ops.push({ op: 'set', target: r.path, html: r.html, job: job });
				});
				for (var i = 0; i < ops.length; i += MAX_OPS) {
					out.push({ tool: 'gb_apply', input: { doc: doc, base_hash: baseHash, ops: ops.slice(i, i + MAX_OPS) } });
				}
			} else if (o.fn === 'validate') {
				var input = { job: job, results: o.output.map(function (r) {
					return { path: r.path, name: r.name, valid: r.valid, deprecated: r.deprecated, issues: r.issues };
				}) };
				if (doc) {
					input.doc = doc;
				} else {
					input.content = o.input;
				}
				out.push({ tool: 'gb_validate', input: input });
			} else if (o.fn === 'migrate' && o.output.changed.length) {
				warnings.push({ code: 'gb_markup_migrated', count: o.output.changed.length, paths: o.output.changed });
			}
		});
		return out;
	}

	/** Run every call of a runtime job (common.json runtime_job) and build its write-backs. */
	api.runJob = function (spec, options) {
		var started = Date.now();
		var budget = Math.max(1000, (options && options.timeoutMs) || 45000);
		var left = function () { return Math.max(1, budget - (Date.now() - started)); };
		var runtime = spec && spec.runtime;
		if (!runtime || typeof runtime.job !== 'string' || !Array.isArray(runtime.calls)) {
			return Promise.resolve({ ok: false, error: { code: 'gb_runtime_unavailable', reason: 'bad_job' } });
		}
		var doc = typeof spec.doc === 'string' ? spec.doc : '';
		var baseHash = typeof spec.base_hash === 'string' ? spec.base_hash : '';
		return withTimeout(ready, left()).then(function () {
			var outputs = runtime.calls.map(function (call) {
				var fn = call && call.fn;
				if (fn === 'validate') {
					return { fn: fn, input: call.input, output: validateSync(call.input) };
				}
				if (fn === 'materialize') {
					return { fn: fn, output: materializeSync(call.input) };
				}
				if (fn === 'migrate') {
					return { fn: fn, output: migrateSync(call.input) };
				}
				throw new Error('unknown call ' + fn);
			});
			if (Date.now() - started > budget) {
				throw new Error('timeout');
			}
			var warnings = [];
			var writebacks = writebacksOf(doc, baseHash, runtime.job, outputs, warnings);
			outputs.forEach(function (o) { delete o.input; });
			return { ok: true, job: runtime.job, outputs: outputs, writebacks: writebacks, warnings: warnings };
		}).catch(function (e) {
			var reason = e && e.message === 'timeout' ? 'timeout' : String(e && e.message ? e.message : e);
			return { ok: false, error: { code: 'gb_runtime_unavailable', reason: reason } };
		});
	};

	api.version = VERSION;
	api.ready = ready;
	window.wposGb = Object.freeze(api);

	// postMessage: only the same-origin parent frame (the chat SPA host) may call; replies go to it alone.
	var origin = window.location.origin;
	var CALLS = { validate: 1, materialize: 1, migrate: 1, runJob: 1 };
	window.addEventListener('message', function (event) {
		var d = event.data;
		if (event.origin !== origin || event.source !== window.parent || window.parent === window
			|| !d || d.type !== 'wpos-gb-runtime:call' || d.v !== VERSION || !CALLS[d.fn]) {
			return;
		}
		var reply = function (msg) {
			msg.type = 'wpos-gb-runtime:result';
			msg.v = VERSION;
			msg.id = d.id;
			event.source.postMessage(msg, origin);
		};
		var run = d.fn === 'runJob' ? api.runJob(d.input, d.options) : api[d.fn](d.input);
		run.then(function (result) { reply({ ok: true, result: result }); }, function (e) {
			reply({ ok: false, error: { code: 'gb_runtime_unavailable', reason: String(e && e.message ? e.message : e) } });
		});
	});
	ready.then(function () {
		if (window.parent !== window) {
			window.parent.postMessage({ type: 'wpos-gb-runtime:ready', v: VERSION }, origin);
		}
	}, function () {
		if (window.parent !== window) {
			window.parent.postMessage({ type: 'wpos-gb-runtime:failed', v: VERSION }, origin);
		}
	});
}());
