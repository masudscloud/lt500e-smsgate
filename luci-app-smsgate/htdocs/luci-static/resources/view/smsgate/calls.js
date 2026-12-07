'use strict';
'require view';
'require dom';
'require poll';
'require uci';
'require smsgate.common as sg';

// SMS Gateway for OpenWrt - calls
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only

const STATE = {
	active: _('in call'), held: _('on hold'), dialing: _('dialling'), alerting: _('ringing'),
	incoming: _('incoming'), waiting: _('waiting')
};

return view.extend({
	load: function() {
		return Promise.all([
			uci.load('smsgate').catch(() => null),
			L.resolveDefault(sg.api.calls(), null),
			L.resolveDefault(sg.api.status(), null)
		]);
	},

	renderCurrent: function(calls) {
		const S = this.state, cur = calls?.current ?? [];

		if (!cur.length) {
			dom.content(S.current, E('div', { 'class': 'sg-muted' }, '📵 ' + _('No call in progress.')));
			return;
		}
		dom.content(S.current, E('div', { 'class': 'sg-list' }, cur.map(c => E('div', { 'class': 'sg-li' }, [
			E('div', { 'class': 'sg-ico' }, c.dir == 'in' ? '📲' : '📞'),
			E('div', { 'class': 'sg-grow' }, [
				E('b', {}, c.number || _('Unknown number')), E('br'),
				E('span', { 'class': 'sg-tag ' + (c.state == 'incoming' ? 'warn' : 'ok') }, STATE[c.state] ?? c.state)
			]),
			E('button', { 'class': 'btn cbi-button cbi-button-negative', 'click': ev => this.hangup(ev.currentTarget) },
				c.dir == 'in' && c.state == 'incoming' ? _('Reject') : _('Hang up'))
		]))));
	},

	renderHistory: function(calls) {
		const S = this.state;
		const h = (calls?.history ?? []).slice().reverse().slice(0, 50);

		if (!h.length) {
			dom.content(S.history, E('div', { 'class': 'sg-empty' }, [ E('span', { 'class': 'sg-big' }, '☎️'), _('No calls yet.') ]));
			return;
		}
		dom.content(S.history, E('div', { 'class': 'sg-list' }, h.map(c => {
			const label = c.dir == 'in'
				? (c.status == 'rejected' ? _('Incoming · rejected') : _('Incoming'))
				: (c.status == 'failed' ? _('Outgoing · failed') : _('Outgoing'));
			return E('div', { 'class': 'sg-li' }, [
				E('div', { 'class': 'sg-ico' }, c.dir == 'in' ? '↙' : '↗'),
				E('div', { 'class': 'sg-grow' }, [
					E('b', {}, c.peer), E('br'),
					E('span', { 'class': 'sg-tiny sg-muted' }, label + ' · ' + sg.fmtDay(c.ts) + ' ' + sg.fmtTime(c.ts) +
						(c.source && c.source != 'ui' ? ' · ' + c.source : ''))
				]),
				sg.validNumber(c.peer) ? E('button', { 'class': 'btn cbi-button', 'title': _('Ring back'),
					'click': ev => { S.number.value = c.peer; this.ring(ev.currentTarget); } }, '📞') : '',
				sg.validNumber(c.peer) ? E('a', { 'class': 'btn cbi-button', 'title': _('Send SMS'),
					'href': L.url('admin/modem/smsgate/messages') + '#to=' + encodeURIComponent(c.peer) }, '✉') : ''
			]);
		})));
	},

	refresh: function() {
		return L.resolveDefault(sg.api.calls(), null).then(c => {
			if (!c)
				return;
			this.renderCurrent(c);
			this.renderHistory(c);
		});
	},

	ring: function(btn) {
		const S = this.state, n = sg.normNumber(S.number.value);
		if (!sg.validNumber(n)) {
			sg.toast(_('Please enter a valid phone number.'), 'error');
			S.number.focus();
			return;
		}
		sg.busy(btn, true, _('Dialling…'));
		return sg.run(sg.api.dial(n, +S.secs.value)).then(r => {
			sg.busy(btn, false);
			if (r)
				sg.toast(_('Ringing %s - it will hang up by itself after %d seconds.').format(n, r.seconds));
			return this.refresh();
		});
	},

	hangup: function(btn) {
		sg.busy(btn, true, '');
		return sg.run(sg.api.hangup(), _('Call ended')).then(() => {
			sg.busy(btn, false);
			return this.refresh();
		});
	},

	render: function(data) {
		sg.injectCSS();
		const [ , calls, status ] = data;
		const S = this.state = {};
		const def = +(uci.get('smsgate', 'calls', 'ring_seconds') || 15);
		const watch = uci.get('smsgate', 'calls', 'watch') != '0';

		S.number = E('input', { 'type': 'tel', 'class': 'cbi-input-text sg-grow', 'placeholder': '+8801XXXXXXXXX',
			'keydown': ev => { if (ev.key == 'Enter') this.ring(S.ringBtn); } });
		S.secsLabel = E('b', {}, def + 's');
		S.secs = E('input', { 'type': 'range', 'min': 3, 'max': 120, 'step': 1, 'value': def, 'style': 'flex:1',
			'input': ev => { S.secsLabel.textContent = ev.target.value + 's'; } });
		S.ringBtn = E('button', { 'class': 'btn cbi-button cbi-button-action', 'click': ev => this.ring(ev.currentTarget) }, '📞 ' + _('Ring'));
		S.current = E('div');
		S.history = E('div');

		this.renderCurrent(calls);
		this.renderHistory(calls);
		poll.add(() => this.refresh(), 5);

		return E('div', { 'class': 'sg-wrap' }, [
			E('h2', {}, _('Calls')),
			status ? sg.statusBar(status) : '',
			E('div', { 'class': 'sg-card' }, [
				E('h4', {}, _('Ring a number')),
				E('div', { 'class': 'sg-row' }, [ S.number, S.ringBtn,
					E('button', { 'class': 'btn cbi-button cbi-button-negative', 'click': ev => this.hangup(ev.currentTarget) }, _('Hang up')) ]),
				E('div', { 'class': 'sg-row', 'style': 'margin-top:10px' }, [ E('span', { 'class': 'sg-muted' }, _('Hang up after')), S.secs, S.secsLabel ]),
				E('p', { 'class': 'sg-tiny sg-muted', 'style': 'margin:10px 0 0' },
					_('The router has no speaker or microphone, so it can ring a number (for example as a missed-call alert) but cannot carry a conversation.'))
			]),
			E('div', { 'class': 'sg-card' }, [ E('h4', {}, _('Now')), S.current ]),
			E('div', { 'class': 'sg-card' }, [
				E('h4', {}, _('Recent calls')),
				watch ? '' : E('p', { 'class': 'sg-tiny sg-muted' }, _('Incoming calls are not being watched. Enable it under Settings → Calls.')),
				S.history
			])
		]);
	},

	handleSaveApply: null,
	handleSave: null,
	handleReset: null
});
