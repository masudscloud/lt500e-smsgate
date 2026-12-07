'use strict';
'require view';
'require dom';
'require poll';
'require ui';
'require smsgate.common as sg';

// SMS Gateway for OpenWrt - messages
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only

const NEW = '\u0000new';

function readSeen() {
	try { return JSON.parse(localStorage.getItem('smsgate.seen') || '{}') || {}; }
	catch (e) { return {}; }
}

function writeSeen(v) {
	try { localStorage.setItem('smsgate.seen', JSON.stringify(v)); }
	catch (e) { }
}

function peerKey(p) {
	const n = sg.normNumber(p);
	return /^\+?[0-9]+$/.test(n) ? n.replace(/^00/, '+') : String(p ?? '').trim();
}

function canReply(peer) {
	return sg.validNumber(peer);
}

return view.extend({
	state: null,

	load: function() {
		return Promise.all([
			L.resolveDefault(sg.api.list(), null),
			L.resolveDefault(sg.api.status(), null)
		]);
	},

	/* ---------- data ---------- */

	buildItems: function(list) {
		const items = [], onModem = {}, seen = {};

		for (const m of (list?.inbox ?? []))
			onModem[m.uid] = m;

		for (const h of (list?.history ?? [])) {
			if (h.type == 'in') {
				const m = onModem[h.uid];
				seen[h.uid] = true;
				items.push({
					dir: 'in', peer: h.peer, text: m ? m.text : h.text, sort: h.ts, show: h.sms_ts ?? h.ts,
					uid: h.uid, id: h.id, partial: m ? m.partial : h.partial, parts: m?.parts, total: m?.total,
					server: h.server, rules: h.rules, onModem: !!m
				});
			}
			else if (h.type == 'out') {
				items.push({
					dir: 'out', peer: h.peer, text: h.text, sort: h.ts, show: h.ts,
					id: h.id, status: h.status, error: h.error, source: h.source
				});
			}
		}

		for (const m of (list?.inbox ?? [])) {
			if (seen[m.uid])
				continue;
			const d = sg.parseSmsTs(m.ts);
			items.push({
				dir: 'in', peer: m.sender, text: m.text, sort: d ? d.getTime() / 1000 : 0, show: m.ts,
				uid: m.uid, partial: m.partial, parts: m.parts, total: m.total, onModem: true
			});
		}

		const threads = {};
		for (const it of items) {
			const k = peerKey(it.peer);
			(threads[k] = threads[k] ?? { key: k, peer: it.peer, items: [] }).items.push(it);
		}
		for (const k in threads) {
			threads[k].items.sort((a, b) => a.sort - b.sort);
			threads[k].last = threads[k].items[threads[k].items.length - 1];
		}
		return threads;
	},

	unread: function(t) {
		const s = this.state.seen[t.key] ?? 0;
		return t.items.filter(i => i.dir == 'in' && i.sort > s).length;
	},

	markSeen: function(t) {
		if (!t || !t.last)
			return;
		this.state.seen[t.key] = Math.max(this.state.seen[t.key] ?? 0, t.last.sort);
		writeSeen(this.state.seen);
	},

	/* ---------- rendering ---------- */

	renderThreads: function() {
		const S = this.state, q = S.filter.toLowerCase();
		let list = Object.values(S.threads).sort((a, b) => b.last.sort - a.last.sort);

		if (q)
			list = list.filter(t => t.peer.toLowerCase().includes(q) || t.items.some(i => (i.text ?? '').toLowerCase().includes(q)));

		if (!list.length) {
			dom.content(S.threadsEl, E('div', { 'class': 'sg-empty' }, [
				E('span', { 'class': 'sg-big' }, q ? '🔎' : '📭'),
				q ? _('Nothing matches "%s"').format(S.filter) : _('No messages yet')
			]));
			return;
		}

		dom.content(S.threadsEl, list.map(t => {
			const n = this.unread(t), last = t.last;
			return E('div', {
				'class': 'sg-thread' + (S.active == t.key ? ' active' : ''),
				'click': () => this.open(t.key)
			}, [
				sg.avatar(t.peer),
				E('div', { 'class': 'sg-tmeta' }, [
					E('div', { 'class': 'sg-tname' }, [ E('span', {}, t.peer), E('span', {}, sg.fmtShort(last.dir == 'in' ? last.show : last.sort)) ]),
					E('div', { 'class': 'sg-row' }, [
						E('div', { 'class': 'sg-tprev sg-grow' }, (last.dir == 'out' ? _('You: ') : '') + (last.text ?? '')),
						n ? E('span', { 'class': 'sg-badge' }, n) : ''
					])
				])
			]);
		}));
	},

	bubble: function(it) {
		const meta = [];

		if (it.dir == 'in') {
			if (it.partial)
				meta.push(E('span', { 'class': 'sg-tag warn', 'title': _('Waiting for the remaining parts of this message') },
					_('part %d of %d').format(it.parts ?? 1, it.total ?? 2)));
			if (it.server == 'stored')
				meta.push(E('span', { 'title': _('Stored on your server') }, '☁︎'));
			else if (it.server == 'pending')
				meta.push(E('span', { 'title': _('Waiting to be stored on your server') }, '⏳'));
			if (it.onModem)
				meta.push(E('span', { 'title': _('This message is still stored on the SIM card') }, _('on SIM')));
		}
		else {
			if (it.source && it.source != 'ui')
				meta.push(E('span', {}, it.source == 'telegram' ? 'Telegram' : it.source == 'server' || it.source == 'api' ? _('via server') : it.source));
			meta.push(E('span', { 'title': it.error ?? '' }, it.status == 'sent' ? '✓' : it.status == 'sending' ? '…' : '✗ ' + _('failed')));
		}

		meta.push(E('span', {}, sg.fmtTime(it.dir == 'in' ? it.show : it.sort)));
		meta.push(E('button', {
			'class': 'sg-x', 'title': _('Delete'),
			'click': ev => { ev.stopPropagation(); this.remove([ it ], false); }
		}, '✕'));

		return E('div', { 'class': 'sg-b ' + it.dir + (it.status == 'failed' ? ' failed' : '') }, [
			it.text ?? '',
			E('div', { 'class': 'sg-bmeta' }, meta)
		]);
	},

	renderConv: function() {
		const S = this.state;
		const t = S.active && S.active != NEW ? S.threads[S.active] : null;

		S.root.classList.toggle('show-conv', !!S.active);

		if (S.active == NEW) {
			dom.content(S.headEl, [
				E('button', { 'class': 'btn cbi-button sg-back', 'click': () => this.open(null) }, '←'),
				E('div', { 'class': 'sg-title sg-grow' }, _('New message'))
			]);
			dom.content(S.bubblesEl, E('div', { 'class': 'sg-empty' }, [
				E('span', { 'class': 'sg-big' }, '✉️'),
				_('Enter a number and write your message below.')
			]));
			S.toRow.style.display = '';
			S.textEl.disabled = false;
			S.sendBtn.disabled = false;
			S.noReply.style.display = 'none';
			return;
		}

		S.toRow.style.display = 'none';

		if (!t) {
			dom.content(S.headEl, E('div', { 'class': 'sg-title sg-muted' }, _('Select a conversation')));
			dom.content(S.bubblesEl, E('div', { 'class': 'sg-empty' }, [
				E('span', { 'class': 'sg-big' }, '💬'),
				_('Pick a conversation on the left, or start a new one.')
			]));
			S.textEl.disabled = S.sendBtn.disabled = true;
			S.noReply.style.display = 'none';
			return;
		}

		const reply = canReply(t.peer);
		dom.content(S.headEl, [
			E('button', { 'class': 'btn cbi-button sg-back', 'click': () => this.open(null) }, '←'),
			sg.avatar(t.peer),
			E('div', { 'class': 'sg-grow' }, [
				E('div', { 'class': 'sg-title' }, t.peer),
				E('div', { 'class': 'sg-tiny sg-muted' }, _('%d messages').format(t.items.length))
			]),
			reply ? E('button', {
				'class': 'btn cbi-button', 'title': _('Ring this number'),
				'click': ev => this.ring(ev.currentTarget, t.peer)
			}, '📞') : '',
			E('button', {
				'class': 'btn cbi-button cbi-button-remove', 'title': _('Delete conversation'),
				'click': () => this.remove(t.items, true)
			}, '🗑')
		]);

		const nodes = [];
		let lastDay = null;
		for (const it of t.items) {
			const d = sg.toDate(it.dir == 'in' ? it.show : it.sort);
			const day = d ? sg.fmtDay(d) : '';
			if (day != lastDay) {
				nodes.push(E('div', { 'class': 'sg-day' }, day));
				lastDay = day;
			}
			nodes.push(this.bubble(it));
		}
		dom.content(S.bubblesEl, nodes);
		S.bubblesEl.scrollTop = S.bubblesEl.scrollHeight;

		S.textEl.disabled = S.sendBtn.disabled = !reply;
		S.noReply.style.display = reply ? 'none' : '';
		this.markSeen(t);
	},

	open: function(key) {
		const S = this.state;
		if (S.active != key)
			S.textEl.value = S.drafts[key] ?? '';
		S.counter.update();
		S.active = key;
		this.renderConv();
		this.renderThreads();
		if (key == NEW)
			S.toEl.focus();
		else if (key && !S.textEl.disabled)
			S.textEl.focus();
	},

	/* ---------- actions ---------- */

	refresh: function() {
		return L.resolveDefault(sg.api.list(), null).then(list => {
			if (!list)
				return;
			const S = this.state;
			if (list.error && list.error != S.lastError)
				sg.toast(_('Could not read the SIM inbox: %s').format(list.error), 'error');
			S.lastError = list.error;
			S.threads = this.buildItems(list);
			if (S.active && S.active != NEW && !S.threads[S.active])
				S.active = null;
			this.renderThreads();
			if (!S.composing)
				this.renderConv();
		});
	},

	refreshStatus: function() {
		return L.resolveDefault(sg.api.status(), null).then(st => {
			if (st)
				dom.content(this.state.statusEl, sg.statusBar(st));
		});
	},

	send: function() {
		const S = this.state;
		let to;

		if (S.active == NEW) {
			to = sg.normNumber(S.toEl.value);
			if (!sg.validNumber(to)) {
				sg.toast(_('Please enter a valid phone number, e.g. +8801XXXXXXXXX'), 'error');
				S.toEl.focus();
				return;
			}
		}
		else {
			to = S.threads[S.active]?.peer;
		}

		const text = S.textEl.value;
		if (!to || !text.trim()) {
			S.textEl.focus();
			return;
		}

		sg.busy(S.sendBtn, true, _('Sending…'));
		return sg.run(sg.api.send(to, text)).then(r => {
			sg.busy(S.sendBtn, false);
			if (!r)
				return;
			delete S.drafts[S.active];
			S.textEl.value = '';
			S.toEl.value = '';
			S.counter.update();
			if (r.parts > 1)
				sg.toast(_('Sent as %d parts').format(r.parts));
			return this.refresh().then(() => this.open(peerKey(to)));
		});
	},

	ring: function(btn, number) {
		sg.busy(btn, true, '');
		return sg.run(sg.api.dial(number, null)).then(r => {
			sg.busy(btn, false);
			if (r)
				sg.toast(_('Ringing %s for %d seconds').format(number, r.seconds));
		});
	},

	remove: function(items, whole) {
		const uids = items.filter(i => i.uid).map(i => i.uid);
		const ids = items.filter(i => !i.uid && i.id).map(i => i.id);
		const onSim = items.filter(i => i.onModem).length;

		const doit = () => {
			ui.hideModal();
			return sg.run(sg.api.remove(uids, ids, true), whole ? _('Conversation deleted') : _('Message deleted'))
				.then(() => this.refresh());
		};

		ui.showModal(whole ? _('Delete conversation?') : _('Delete message?'), [
			E('p', {}, onSim
				? _('%d message(s) will be removed from the SIM card. This cannot be undone.').format(onSim)
				: _('The message(s) will be removed from this list.')),
			E('div', { 'class': 'right' }, [
				E('button', { 'class': 'btn cbi-button', 'click': ui.hideModal }, _('Cancel')), ' ',
				E('button', { 'class': 'btn cbi-button cbi-button-negative', 'click': doit }, _('Delete'))
			])
		]);
	},

	/* ---------- page ---------- */

	render: function(data) {
		sg.injectCSS();

		const [ list, status ] = data;
		const S = this.state = {
			threads: this.buildItems(list), active: null, filter: '', drafts: {},
			seen: readSeen(), composing: false, lastError: list?.error
		};

		S.statusEl = E('div', {}, status ? sg.statusBar(status) : '');
		S.threadsEl = E('div', { 'class': 'sg-threads' });
		S.headEl = E('div', { 'class': 'sg-conv-head' });
		S.bubblesEl = E('div', { 'class': 'sg-bubbles' });
		S.toEl = E('input', { 'type': 'tel', 'class': 'cbi-input-text sg-grow', 'placeholder': _('To: +8801XXXXXXXXX'), 'autocomplete': 'off' });
		S.toRow = E('div', { 'class': 'sg-to' }, S.toEl);
		S.textEl = E('textarea', { 'class': 'cbi-input-textarea', 'placeholder': _('Write a message…  (Ctrl+Enter to send)'), 'maxlength': 1600 });
		S.counter = sg.counter(S.textEl);
		S.sendBtn = E('button', { 'class': 'btn cbi-button cbi-button-action', 'click': () => this.send() }, _('Send') + ' ➤');
		S.noReply = E('div', { 'class': 'sg-tiny sg-muted', 'style': 'display:none' }, _('This sender has a name instead of a number, so it cannot receive replies.'));

		S.textEl.addEventListener('keydown', ev => {
			if (ev.key == 'Enter' && (ev.ctrlKey || ev.metaKey)) {
				ev.preventDefault();
				this.send();
			}
		});
		S.textEl.addEventListener('input', () => { S.drafts[S.active] = S.textEl.value; });
		S.textEl.addEventListener('focus', () => { S.composing = true; });
		S.textEl.addEventListener('blur', () => { S.composing = false; });

		const search = E('input', {
			'type': 'search', 'class': 'cbi-input-text', 'placeholder': '🔎 ' + _('Search'),
			'input': ev => { S.filter = ev.target.value.trim(); this.renderThreads(); }
		});

		S.root = E('div', { 'class': 'sg-msg' }, [
			E('div', { 'class': 'sg-side' }, [
				E('div', { 'class': 'sg-side-head' }, [
					search,
					E('button', { 'class': 'btn cbi-button cbi-button-add', 'title': _('New message'), 'click': () => this.open(NEW) }, '✎')
				]),
				S.threadsEl
			]),
			E('div', { 'class': 'sg-conv' }, [
				S.headEl,
				S.bubblesEl,
				E('div', { 'class': 'sg-compose' }, [
					S.toRow,
					S.textEl,
					S.noReply,
					E('div', { 'class': 'sg-compose-foot' }, [ S.counter, S.sendBtn ])
				])
			])
		]);

		this.renderThreads();
		this.renderConv();

		/* messages#to=+880... opens that conversation (or a new one) */
		const want = decodeURIComponent((location.hash.match(/^#to=(.+)$/) ?? [])[1] ?? '');
		if (want) {
			const k = peerKey(want);
			if (S.threads[k])
				window.setTimeout(() => this.open(k), 0);
			else if (sg.validNumber(want))
				window.setTimeout(() => { this.open(NEW); S.toEl.value = sg.normNumber(want); S.textEl.focus(); }, 0);
		}

		poll.add(() => this.refresh(), 15);
		poll.add(() => this.refreshStatus(), 60);

		return E('div', { 'class': 'sg-wrap' }, [
			E('div', { 'class': 'sg-row', 'style': 'justify-content:space-between;margin-bottom:6px' }, [
				E('h2', { 'style': 'margin:0' }, _('Messages')),
				E('div', { 'class': 'sg-btn-row' }, [
					E('button', { 'class': 'btn cbi-button cbi-button-add', 'click': () => this.open(NEW) }, '✎ ' + _('New message')),
					E('button', { 'class': 'btn cbi-button', 'click': ev => {
						const b = ev.currentTarget;
						sg.busy(b, true, _('Refreshing…'));
						Promise.all([ this.refresh(), this.refreshStatus() ]).finally(() => sg.busy(b, false));
					} }, '⟳ ' + _('Refresh'))
				])
			]),
			S.statusEl,
			list ? '' : E('div', { 'class': 'alert-message warning' }, _('The SMS gateway service is not answering. Check that it is enabled under Settings.')),
			S.root
		]);
	},

	handleSaveApply: null,
	handleSave: null,
	handleReset: null
});
