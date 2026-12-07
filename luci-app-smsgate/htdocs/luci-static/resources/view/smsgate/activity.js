'use strict';
'require view';
'require dom';
'require poll';
'require ui';
'require smsgate.common as sg';

// SMS Gateway for OpenWrt - activity log
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only

const KINDS = {
	sms_in:   [ '📩', _('SMS received') ],
	sms_out:  [ '📤', _('SMS sent') ],
	server:   [ '☁︎', _('Server') ],
	telegram: [ '✈', 'Telegram' ],
	service:  [ '⚙', _('Service') ],
	error:    [ '⚠', _('Errors') ]
};

return view.extend({
	load: function() {
		return L.resolveDefault(sg.api.events(), null);
	},

	renderDaemon: function(d) {
		const rows = [
			[ _('Service'), d?.started ? _('running since %s').format(sg.fmtDay(d.started) + ' ' + sg.fmtTime(d.started)) : _('not running'), d?.started ? 'ok' : 'err' ],
			[ _('Version'), d?.version ?? '-' ],
			[ _('Last inbox check'), sg.ago(d?.last_poll) ],
			[ _('Instant SMS detection'), d?.urc_device ? _('listening on %s').format(d.urc_device) : _('off'), d?.urc_device ? 'ok' : null ],
			[ _('Messages on the SIM'), d?.on_modem ?? '-' ]
		];
		if (d?.modem_error && (d.modem_error_at ?? 0) > (d.modem_ok_at ?? 0))
			rows.push([ _('Modem'), d.modem_error, 'err' ]);
		if (d?.server_ok_at || d?.server_error)
			rows.push([ _('Server'), d.server_error && (d.server_error_at ?? 0) >= (d.server_ok_at ?? 0)
				? d.server_error : _('OK, %s').format(sg.ago(d.server_ok_at)),
				d.server_error && (d.server_error_at ?? 0) >= (d.server_ok_at ?? 0) ? 'err' : 'ok' ]);
		if (d?.telegram_ok_at || d?.telegram_error)
			rows.push([ 'Telegram', d.telegram_error && (d.telegram_error_at ?? 0) >= (d.telegram_ok_at ?? 0)
				? d.telegram_error : _('OK, %s').format(sg.ago(d.telegram_ok_at)),
				d.telegram_error && (d.telegram_error_at ?? 0) >= (d.telegram_ok_at ?? 0) ? 'err' : 'ok' ]);

		dom.content(this.state.daemon, E('div', { 'class': 'sg-list' }, rows.map(r => E('div', { 'class': 'sg-li' }, [
			E('span', { 'class': 'sg-muted', 'style': 'width:170px;flex:none' }, r[0]),
			E('span', { 'class': 'sg-grow' }, [ r[2] ? E('span', { 'class': 'sg-dot ' + r[2], 'style': 'display:inline-block;margin-right:6px' }) : '', String(r[1]) ])
		]))));
	},

	renderEvents: function() {
		const S = this.state;
		let ev = (S.data?.events ?? []).slice().reverse();
		if (S.kind)
			ev = ev.filter(e => e.kind == S.kind);

		dom.content(S.chips, [ null ].concat(Object.keys(KINDS)).map(k => E('button', {
			'class': 'btn cbi-button' + (S.kind == k ? ' cbi-button-action' : ''),
			'click': () => { S.kind = k; this.renderEvents(); }
		}, k ? KINDS[k][0] + ' ' + KINDS[k][1] : _('All'))));

		if (!ev.length) {
			dom.content(S.list, E('div', { 'class': 'sg-empty' }, [ E('span', { 'class': 'sg-big' }, '🗒'), _('Nothing here yet.') ]));
			return;
		}

		let lastDay = null;
		const nodes = [];
		for (const e of ev.slice(0, 300)) {
			const day = sg.fmtDay(e.ts);
			if (day != lastDay) {
				nodes.push(E('div', { 'class': 'sg-li sg-tiny sg-muted', 'style': 'background:var(--sg-soft)' }, day));
				lastDay = day;
			}
			nodes.push(E('div', { 'class': 'sg-li' }, [
				E('div', { 'class': 'sg-ico', 'style': e.kind == 'error' ? 'color:var(--sg-err)' : '' }, (KINDS[e.kind] ?? [ '•' ])[0]),
				E('div', { 'class': 'sg-grow', 'style': 'word-break:break-word' }, e.text),
				E('span', { 'class': 'sg-tiny sg-muted' }, sg.fmtTime(e.ts))
			]));
		}
		dom.content(S.list, E('div', { 'class': 'sg-list' }, nodes));
	},

	refresh: function() {
		return L.resolveDefault(sg.api.events(), null).then(d => {
			if (!d)
				return;
			this.state.data = d;
			this.renderDaemon(d.daemon);
			this.renderEvents();
		});
	},

	confirm: function(title, text, fn) {
		ui.showModal(title, [
			E('p', {}, text),
			E('div', { 'class': 'right' }, [
				E('button', { 'class': 'btn cbi-button', 'click': ui.hideModal }, _('Cancel')), ' ',
				E('button', { 'class': 'btn cbi-button cbi-button-negative', 'click': () => { ui.hideModal(); fn(); } }, _('Clear'))
			])
		]);
	},

	render: function(data) {
		sg.injectCSS();
		const S = this.state = { data, kind: null, daemon: E('div'), chips: E('div', { 'class': 'sg-chips', 'style': 'margin-bottom:10px' }), list: E('div') };

		this.renderDaemon(data?.daemon);
		this.renderEvents();
		poll.add(() => this.refresh(), 10);

		return E('div', { 'class': 'sg-wrap' }, [
			E('div', { 'class': 'sg-row', 'style': 'justify-content:space-between;margin-bottom:6px' }, [
				E('h2', { 'style': 'margin:0' }, _('Activity')),
				E('div', { 'class': 'sg-btn-row' }, [
					E('button', { 'class': 'btn cbi-button', 'click': () => this.confirm(_('Clear activity log?'),
						_('All entries below will be removed.'),
						() => sg.run(sg.api.eventsClear(), _('Activity log cleared')).then(() => this.refresh())) }, _('Clear log')),
					E('button', { 'class': 'btn cbi-button', 'click': () => this.confirm(_('Clear message history?'),
						_('Sent messages and USSD history kept by the router will be removed. Messages still on the SIM stay there.'),
						() => sg.run(sg.api.historyClear(), _('History cleared'))) }, _('Clear history'))
				])
			]),
			E('div', { 'class': 'sg-card' }, [ E('h4', {}, _('Service')), S.daemon ]),
			E('div', { 'class': 'sg-card' }, [ E('h4', {}, _('Log')), S.chips, S.list ])
		]);
	},

	handleSaveApply: null,
	handleSave: null,
	handleReset: null
});
