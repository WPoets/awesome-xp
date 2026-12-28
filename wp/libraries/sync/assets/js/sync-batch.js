/**
 * AWX Sync: "Bulk Sync" screen (source sites).
 *
 * Check (one request per page) → combined summary with ticks → run (one
 * request per step) → result per page with retry. Drives the
 * awesome/sync-batch-* abilities; what is shown follows the batch status, so
 * reloading or coming back later continues where it stopped. No build step.
 */
(function (wp) {
	if (!wp || !wp.element || !window.awxSyncBatch) {
		return;
	}
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var Fragment = wp.element.Fragment;
	var C = wp.components;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var cfg = window.awxSyncBatch;

	function ability(name, input) {
		return wp.apiFetch({ path: cfg.abilities + 'awesome/sync-batch-' + name + '/execute', method: 'POST', data: Object.assign({ batch_id: cfg.batchId }, input || {}) }).then(function (res) {
			if (!res || res.success === false) {
				var e = (res && res.error) || {};
				var err = new Error(e.message || __('Request failed.', 'awesome-xp'));
				err.code = e.code || 'error';
				err.nextStep = e.next_step || '';
				throw err;
			}
			return res.data;
		});
	}

	function human(bytes) {
		bytes = Number(bytes) || 0;
		if (bytes >= 1048576) { return (bytes / 1048576).toFixed(1) + ' MB'; }
		if (bytes >= 1024) { return Math.round(bytes / 1024) + ' KB'; }
		return bytes + ' B';
	}

	var POST_STATUS = { publish: __('Published', 'awesome-xp'), draft: __('Draft', 'awesome-xp'), pending: __('Pending', 'awesome-xp'), private: __('Private', 'awesome-xp'), future: __('Scheduled', 'awesome-xp') };
	var ITEM_STATUS = {
		pending: __('Not checked yet', 'awesome-xp'), ready: __('Ready', 'awesome-xp'), blocked: __('Blocked', 'awesome-xp'), unchanged: __('Up to date', 'awesome-xp'), error: __('Cannot be read', 'awesome-xp'),
		queued: __('Waiting', 'awesome-xp'), running: __('Syncing', 'awesome-xp'), done: __('Synced', 'awesome-xp'), failed: __('Failed', 'awesome-xp'), skipped: __('Skipped', 'awesome-xp'), cancelled: __('Cancelled', 'awesome-xp')
	};

	function Notice(props) {
		return el(C.Notice, { status: props.status || 'info', isDismissible: false }, props.children);
	}

	/** Pages held back because a page they refer to by ID was left out: post id => title of that page. */
	function heldBack(items, exclude) {
		var out = {}, byId = {}, changed = true;
		items.forEach(function (i) { byId[i.post_id] = i; });
		while (changed) {
			changed = false;
			items.forEach(function (i) {
				if (i.status !== 'ready' || exclude[i.post_id] || out[i.post_id]) { return; }
				(i.needs || []).forEach(function (id) {
					if (!out[i.post_id] && (exclude[id] || out[id])) { out[i.post_id] = byId[id].title; changed = true; }
				});
			});
		}
		return out;
	}

	function change(i) {
		if (!i.action || i.action === 'none') { return '—'; }
		var from = i.from_status ? (POST_STATUS[i.from_status] || i.from_status) : __('New', 'awesome-xp');
		var to = POST_STATUS[i.to_status] || i.to_status;
		var parts = [];
		if (i.media_count) { parts.push(sprintf(_n('%d file', '%d files', i.media_count, 'awesome-xp'), i.media_count)); }
		if (i.blocks_count) { parts.push(sprintf(_n('%d reusable block', '%d reusable blocks', i.blocks_count, 'awesome-xp'), i.blocks_count)); }
		return el(Fragment, null,
			i.action === 'create' ? __('Create', 'awesome-xp') : __('Update', 'awesome-xp'),
			el('br'), from === to ? to : from + ' → ' + to,
			parts.length ? el('div', { className: 'description' }, parts.join(', ')) : null
		);
	}

	function Notes(props) {
		var i = props.item;
		var list = [];
		if (props.heldBy) { list.push(['error', sprintf(__('Will be left out too: it refers to "%s".', 'awesome-xp'), props.heldBy)]); }
		if (i.error) { list.push([i.status === 'skipped' ? 'warning' : 'error', i.error.message]); }
		i.blockers.forEach(function (b) { list.push(['error', b.message]); });
		// The Overwrite tick, and the reason of a skipped page, say this already.
		i.warnings.forEach(function (w) { if (w.code !== 'edited_on_prod' && w.code !== 'no_sync_history') { list.push(['warning', w.message]); } });
		return el(Fragment, null,
			list.length ? el('ul', { className: 'awx-batch-notes' }, list.map(function (n, k) { return el('li', { key: k, className: 'is-' + n[0] }, n[1]); })) : null,
			props.children
		);
	}

	/** What the target has now next to what it gets, for every field that differs. */
	function Fields(props) {
		var i = props.item;
		var empty = function () { return el('em', null, __('(empty)', 'awesome-xp')); };
		return el('div', { className: 'awx-fields' + (props.checked ? ' is-confirmed' : '') },
			el('table', null,
				el('thead', null, el('tr', null, el('th', { scope: 'col' }, __('Field', 'awesome-xp')), el('th', { scope: 'col' }, __('On the target now', 'awesome-xp')), el('th', { scope: 'col' }, __('Will become', 'awesome-xp')))),
				el('tbody', null, i.fields.map(function (f) {
					return el('tr', { key: f.key },
						el('th', { scope: 'row', title: f.key }, f.label, f.edited ? el('div', { className: 'awx-field-edited' }, __('edited on the target', 'awesome-xp')) : null),
						el('td', { className: 'is-from' }, f.from === '' ? empty() : f.from),
						el('td', { className: 'is-to' }, f.to === '' ? empty() : f.to)
					);
				}))
			),
			props.onChange ? el('label', null, el('input', { type: 'checkbox', checked: props.checked, onChange: function (ev) { props.onChange(ev.target.checked); } }), ' ', sprintf(_n('Replace this field on the target', 'Replace these %d fields on the target', i.fields.length, 'awesome-xp'), i.fields.length)) : null
		);
	}

	function Summary(props) {
		// Counted from the pages that are ticked now, so it follows the user's choices.
		var s = Object.assign({}, props.view.summary, { create: 0, update: 0, publishes: 0, unpublishes: 0, media_count: 0, media_bytes: 0 });
		var c = props.view.counts, lines = [], media = {}, blocks = {};
		props.going.forEach(function (i) {
			s[i.action === 'create' ? 'create' : 'update']++;
			if (i.to_status === 'publish' && i.from_status !== 'publish') { s.publishes++; }
			if (i.from_status === 'publish' && i.to_status !== 'publish') { s.unpublishes++; }
			Object.assign(media, i.media);
			i.blocks.forEach(function (b) { blocks[b] = true; });
		});
		Object.keys(media).forEach(function (k) { s.media_count++; s.media_bytes += media[k]; });
		s.blocks_count = Object.keys(blocks).length;
		if (s.create) { lines.push(sprintf(__('%d to create', 'awesome-xp'), s.create)); }
		if (s.update) { lines.push(sprintf(__('%d to update', 'awesome-xp'), s.update)); }
		if (!props.going.length) { lines.push(__('Nothing yet: no page is ticked and ready.', 'awesome-xp')); }
		if (s.publishes) { lines.push(sprintf(_n('%d page goes live on the target', '%d pages go live on the target', s.publishes, 'awesome-xp'), s.publishes)); }
		if (s.unpublishes) { lines.push(sprintf(_n('%d live page is taken offline on the target', '%d live pages are taken offline on the target', s.unpublishes, 'awesome-xp'), s.unpublishes)); }
		if (s.media_count) { lines.push(sprintf(_n('%1$d file to transfer (%2$s)', '%1$d files to transfer (%2$s)', s.media_count, 'awesome-xp'), s.media_count, human(s.media_bytes))); }
		if (s.blocks_count) { lines.push(sprintf(_n('%d reusable block to update', '%d reusable blocks to update', s.blocks_count, 'awesome-xp'), s.blocks_count)); }
		if (s.terms_created.length) { lines.push(__('New terms:', 'awesome-xp') + ' ' + s.terms_created.join(', ')); }
		if (c.unchanged) { lines.push(sprintf(__('%d already up to date', 'awesome-xp'), c.unchanged)); }
		if ((c.blocked || 0) + (c.error || 0)) { lines.push(sprintf(__('%d cannot be synced; see the notes below', 'awesome-xp'), (c.blocked || 0) + (c.error || 0))); }
		return el('div', { className: 'awx-batch-summary' },
			el('h2', null, __('What will happen on', 'awesome-xp') + ' ' + props.view.target_url),
			el('ul', null, lines.map(function (l, k) { return el('li', { key: k }, l); })),
			s.blocks_count && s.affected_pages.length ? el('details', null,
				el('summary', null, sprintf(_n('%d other page uses these reusable blocks and changes too', '%d other pages use these reusable blocks and change too', s.affected_pages.length, 'awesome-xp'), s.affected_pages.length)),
				el('ul', null, s.affected_pages.map(function (p) { return el('li', { key: p.id }, el('a', { href: p.permalink, target: '_blank', rel: 'noreferrer' }, p.title || '#' + p.id)); }))
			) : null
		);
	}

	function App() {
		var v = useState(null), view = v[0], setView = v[1];
		var b = useState(''), busy = b[0], setBusy = b[1]; // '' | prepare | step | other
		var e = useState(null), error = e[0], setError = e[1];
		var x = useState({}), exclude = x[0], setExclude = x[1];
		var o = useState({}), overwrite = o[0], setOverwrite = o[1];
		var g = useState({}), fields = g[0], setFields = g[1]; // posts whose field differences are confirmed
		var stop = useRef(false);

		function call(name, input) {
			setBusy('other'); setError(null);
			return ability(name, input).then(function (d) { setView(d); setBusy(''); return d; }, fail);
		}
		function fail(err) { setBusy(''); setError(err); return null; }

		/** Repeat prepare or step until the batch leaves the given status, or the user pauses. */
		function loop(name, status) {
			stop.current = false;
			setBusy(name); setError(null);
			function next() {
				if (stop.current) { setBusy(''); return; }
				return ability(name).then(function (d) {
					setView(d);
					if (d.status === status) { return next(); }
					setBusy('');
				});
			}
			return next().catch(fail);
		}
		function check(d) { if (d && d.status === 'planning') { setExclude({}); setOverwrite({}); setFields({}); return loop('prepare', 'planning'); } }

		// Checking writes nothing, so it continues by itself; a run that was interrupted waits for a click.
		useEffect(function () { call('status').then(check); }, []);

		useEffect(function () {
			if (busy !== 'step') { return; }
			var warn = function (ev) { ev.preventDefault(); ev.returnValue = ''; };
			window.addEventListener('beforeunload', warn);
			return function () { window.removeEventListener('beforeunload', warn); };
		}, [busy]);

		if (!view) {
			return error ? el(Notice, { status: 'error' }, error.message) : el('p', null, el(C.Spinner), ' ', __('Loading…', 'awesome-xp'));
		}

		var items = view.items;
		var choosing = view.status === 'awaiting_confirm';
		var held = choosing ? heldBack(items, exclude) : {};
		var ready = items.filter(function (i) { return i.status === 'ready'; });
		var going = ready.filter(function (i) { return !exclude[i.post_id] && !held[i.post_id] && (!i.needs_overwrite || overwrite[i.post_id]) && (!i.fields.length || fields[i.post_id]); });
		var waiting = ready.filter(function (i) { return !exclude[i.post_id] && !held[i.post_id] && i.needs_overwrite && !overwrite[i.post_id]; });

		var differing = ready.filter(function (i) { return !exclude[i.post_id] && !held[i.post_id] && i.fields.length; });
		var unconfirmed = differing.filter(function (i) { return !fields[i.post_id]; });

		function toggle(set, map, id, on) { var m = Object.assign({}, map); if (on) { m[id] = true; } else { delete m[id]; } set(m); }
		function ids(map) { return Object.keys(map).map(Number); }

		function start() {
			call('confirm', { exclude: ids(exclude), overwrite: ids(overwrite).filter(function (id) { return !exclude[id]; }), confirm_fields: ids(fields).filter(function (id) { return !exclude[id]; }) }).then(function (d) {
				if (d && d.status === 'running') { loop('step', 'running'); }
			});
		}
		function cancel() {
			var started = view.status !== 'planning' && view.status !== 'awaiting_confirm';
			if (started && !window.confirm(__('Stop this bulk sync for good? Pages already synced stay on the target.', 'awesome-xp'))) { return; }
			call('cancel');
		}
		function button(label, onClick, primary, disabled) {
			// The class gives WordPress 5.8, which has no `variant` yet, the same look.
			return el(C.Button, { variant: primary ? 'primary' : 'secondary', className: primary ? 'is-primary' : 'is-secondary', onClick: onClick, disabled: !!disabled || (busy !== '' && busy !== 'step' && busy !== 'prepare') }, label);
		}

		var c = view.counts, top = null, actions = [];
		var pausing = stop.current && busy;
		if (view.status === 'planning') {
			top = el('p', { className: 'description' }, __('Checking the pages. Nothing is written on the target yet.', 'awesome-xp'));
			actions = [busy ? null : button(__('Continue checking', 'awesome-xp'), function () { loop('prepare', 'planning'); }, true), busy === 'prepare' ? null : button(__('Cancel', 'awesome-xp'), cancel)];
		} else if (choosing) {
			top = el(Fragment, null,
				el(Summary, { view: view, going: going }),
				differing.length ? el(Notice, { status: unconfirmed.length ? 'warning' : 'info' },
					sprintf(_n('%d page has fields that differ on the target. Check the differences below; the page is skipped until you confirm them.', '%d pages have fields that differ on the target. Check the differences below; each page is skipped until you confirm them.', differing.length, 'awesome-xp'), differing.length),
					el('p', null, el('label', null, el('input', { type: 'checkbox', className: 'awx-confirm-all', checked: !unconfirmed.length, onChange: function (ev) {
						var m = {};
						if (ev.target.checked) { differing.forEach(function (i) { m[i.post_id] = true; }); }
						setFields(m);
					} }), ' ', __('I checked them all: replace the fields on every page', 'awesome-xp')))
				) : null,
				waiting.length ? el(Notice, { status: 'warning' }, sprintf(_n('%d page was edited on the target and is skipped unless you tick Overwrite.', '%d pages were edited on the target and are skipped unless you tick Overwrite.', waiting.length, 'awesome-xp'), waiting.length)) : null
			);
			actions = [
				button(sprintf(_n('Sync %d page', 'Sync %d pages', going.length, 'awesome-xp'), going.length), start, true, !going.length),
				button(__('Cancel', 'awesome-xp'), cancel)
			];
		} else if (view.status === 'running') {
			if (busy === 'step') {
				actions = [button(pausing ? __('Pausing…', 'awesome-xp') : __('Pause', 'awesome-xp'), function () { stop.current = true; setView(Object.assign({}, view)); }, false, pausing)];
			} else {
				top = el(Notice, { status: 'info' }, __('This bulk sync is not finished.', 'awesome-xp'));
				actions = [button(__('Continue', 'awesome-xp'), function () { loop('step', 'running'); }, true), button(__('Stop for good', 'awesome-xp'), cancel)];
			}
		} else {
			var left = items.filter(function (i) { return ['done', 'unchanged', 'skipped'].indexOf(i.status) < 0; }).length;
			var text = { done: __('Finished.', 'awesome-xp'), partial: __('Finished, but not every page was synced.', 'awesome-xp'), failed: __('The sync did not succeed.', 'awesome-xp'), cancelled: __('This bulk sync was cancelled.', 'awesome-xp') }[view.status];
			top = el(Notice, { status: { done: 'success', partial: 'warning', failed: 'error' }[view.status] || 'info' },
				text + ' ' + sprintf(__('%1$d synced, %2$d already up to date, %3$d skipped, %4$d not synced.', 'awesome-xp'), c.done || 0, c.unchanged || 0, c.skipped || 0, left),
				view.error ? el('p', null, view.error.replace(/^\w+: /, '')) : null,
				view.summary.drafts_left.length ? el('p', null, __('Empty drafts stay on the target until these pages are synced:', 'awesome-xp') + ' ' + view.summary.drafts_left.join(', ')) : null
			);
			if ((view.status === 'partial' || view.status === 'failed') && left) {
				actions.push(button(sprintf(_n('Retry %d page', 'Retry %d pages', left, 'awesome-xp'), left), function () { call('retry').then(check); }, true));
			}
			actions.push(el(C.Button, { key: 'list', variant: 'secondary', className: 'is-secondary', href: cfg.listUrl + items[0].type }, __('Back to the list', 'awesome-xp')));
		}

		var p = view.progress, now = view.status === 'planning' ? p.prepared : p.done;
		var showBar = view.status === 'planning' || view.status === 'running';
		var current = items.filter(function (i) { return i.status === 'running'; })[0];
		var ticks = ready.length && ready.every(function (i) { return !exclude[i.post_id]; });

		return el(Fragment, null,
			error ? el(Notice, { status: 'error' }, error.message + (error.nextStep ? ' ' + error.nextStep : '')) : null,
			top,
			showBar ? el('div', { className: 'awx-batch-progress' },
				el('progress', { max: p.total, value: now, 'aria-label': __('Progress', 'awesome-xp') }),
				el('p', { 'aria-live': 'polite' }, busy ? el(C.Spinner) : null, ' ', sprintf(__('%1$d of %2$d pages', 'awesome-xp'), now, p.total), current ? ' · ' + current.title : '')
			) : null,
			el('div', { className: 'awx-batch-actions' }, actions.map(function (a, k) { return el(Fragment, { key: k }, a); })),
			el('div', { className: 'awx-batch-scroll' }, el('table', { className: 'wp-list-table widefat awx-batch-table' },
				el('thead', null, el('tr', null,
					choosing ? el('td', { className: 'awx-col-tick' }, ready.length ? el('input', { type: 'checkbox', checked: !!ticks, 'aria-label': __('Select all', 'awesome-xp'), onChange: function (ev) {
						var m = {};
						if (!ev.target.checked) { ready.forEach(function (i) { m[i.post_id] = true; }); }
						setExclude(m);
					} }) : null) : null,
					el('th', { scope: 'col', className: 'awx-col-title' }, __('Page', 'awesome-xp')),
					el('th', { scope: 'col', className: 'awx-col-change' }, __('Change', 'awesome-xp')),
					el('th', { scope: 'col', className: 'awx-col-state' }, __('Status', 'awesome-xp')),
					el('th', { scope: 'col' }, __('Notes', 'awesome-xp'))
				)),
				el('tbody', null, items.map(function (i) {
					var name = i.title || '#' + i.post_id;
					var isReady = i.status === 'ready';
					var out = choosing && isReady && (exclude[i.post_id] || held[i.post_id]);
					var ask = choosing && isReady && !out && i.needs_overwrite;
					var showFields = i.fields.length && (i.status === 'ready' ? choosing && !out : ['queued', 'running', 'blocked'].indexOf(i.status) < 0);
					return el(Fragment, { key: i.item_id }, el('tr', { className: out ? 'is-left-out' : '' },
						choosing ? el('td', { className: 'awx-col-tick' }, isReady ? el('input', { type: 'checkbox', checked: !exclude[i.post_id], 'aria-label': sprintf(__('Sync %s', 'awesome-xp'), name), onChange: function (ev) { toggle(setExclude, exclude, i.post_id, !ev.target.checked); } }) : null) : null,
						el('td', null, el('a', { href: cfg.editUrl + i.post_id }, el('strong', null, name)), i.permalink ? el('div', null, el('a', { href: i.permalink, target: '_blank', rel: 'noreferrer' }, __('View on target', 'awesome-xp'))) : null),
						el('td', null, change(i)),
						el('td', null, el('span', { className: 'awx-batch-badge is-' + i.status }, ITEM_STATUS[i.status] || i.status), i.status === 'running' && i.progress ? el('div', { className: 'description' }, i.progress.done + ' / ' + i.progress.total) : null),
						el('td', null, el(Notes, { item: i, heldBy: held[i.post_id] },
							ask ? el('label', null, el('input', { type: 'checkbox', checked: !!overwrite[i.post_id], onChange: function (ev) { toggle(setOverwrite, overwrite, i.post_id, ev.target.checked); } }), ' ', __('Overwrite the version on the target (it was edited there; a revision is kept)', 'awesome-xp')) : null,
							isReady && i.fields_kept.length ? el('p', { className: 'description' }, sprintf(__('Only on the target, kept: %s', 'awesome-xp'), i.fields_kept.join(', '))) : null
						))
					), showFields ? el('tr', { className: 'awx-fields-row' }, el('td', { colSpan: choosing ? 5 : 4 },
						i.status === 'ready'
							? el(Fields, { item: i, checked: !!fields[i.post_id], onChange: function (on) { toggle(setFields, fields, i.post_id, on); } })
							: el('details', null, el('summary', null, sprintf(_n('%d field difference', '%d field differences', i.fields.length, 'awesome-xp'), i.fields.length)), el(Fields, { item: i, checked: i.status === 'done' }))
					)) : null);
				}))
			)),
			el('p', null, el('a', { href: cfg.batchesUrl }, __('All bulk syncs', 'awesome-xp')))
		);
	}

	var root = document.getElementById('awx-sync-batch-app');
	if (root) {
		if (wp.element.createRoot) { wp.element.createRoot(root).render(el(App)); } else { wp.element.render(el(App), root); }
	}
})(window.wp);
