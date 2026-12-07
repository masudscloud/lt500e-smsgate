'use strict';
'require view';
'require dom';
'require uci';
'require ui';
'require smsgate.common as sg';

// SMS Gateway for OpenWrt - USSD console
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only

return view.extend({
	load: function() {
		return Promise.all([
			uci.load('smsgate').catch(() => null),
			L.resolveDefault(sg.api.list(), null),
			L.resolveDefault(sg.api.status(), null)
		]);
	},

	line: function(cls, text) {
		const S = this.state;
		if (S.screen.querySelector('.sg-intro'))
			dom.content(S.screen, '');
		const el = E('div', { 'class': cls }, text);
		S.screen.appendChild(el);
		S.screen.scrollTop = S.screen.scrollHeight;
		return el;
	},

	setSession: function(on) {
		const S = this.state;
		S.session = on;
		S.cancelBtn.style.display = on ? '' : 'none';
		S.hint.style.display = on ? '' : 'none';
		S.input.placeholder = on ? _('Your reply, e.g. 1') : _('USSD code, e.g. *566#');
	},

	dial: function(code) {
		const S = this.state;
		code = String(code ?? S.input.value).trim();

		if (S.running)
			return;
		if (!code) {
			S.input.focus();
			return;
		}
		if (!sg.validUssd(code)) {
			sg.toast(_('A USSD code may only contain digits, * and #.'), 'error');
			return;
		}

		S.running = true;
		S.input.value = '';
		this.line('q', (S.session ? '↳ ' : '› ') + code);
		const wait = this.line('h', '');
		const started = Date.now();
		const tick = () => {
			dom.content(wait, [ E('span', { 'class': 'sg-spin' }), ' ',
				_('Waiting for the network… %ds').format(Math.round((Date.now() - started) / 1000)) ]);
		};
		tick();
		const timer = window.setInterval(tick, 1000);
		sg.busy(S.sendBtn, true, _('Dialling…'));

		return sg.api.ussd(code).then(r => {
			if (r?.ok) {
				this.line('a', r.text || _('(empty response)'));
				this.setSession(r.status == 1);
				if (r.status == 1)
					S.input.focus();
				else if (r.status == 2)
					this.line('h', _('The network ended the session.'));
			}
			else {
				this.line('e', '✗ ' + (r?.error ?? _('USSD failed')));
				this.setSession(false);
			}
		}).catch(e => {
			this.line('e', '✗ ' + sg.errText(e));
			this.setSession(false);
		}).finally(() => {
			window.clearInterval(timer);
			wait.remove();
			S.running = false;
			sg.busy(S.sendBtn, false);
			this.refreshRecent();
		});
	},

	cancel: function() {
		return sg.run(sg.api.ussdCancel()).then(() => {
			this.setSession(false);
			this.line('h', _('Session cancelled.'));
		});
	},

	renderRecent: function(list) {
		const S = this.state;
		const items = (list?.history ?? []).filter(h => h.type == 'ussd' && /[*#]/.test(h.peer)).reverse().slice(0, 12);

		if (!items.length) {
			dom.content(S.recent, E('div', { 'class': 'sg-muted sg-tiny' }, _('Codes you dial will show up here.')));
			return;
		}
		dom.content(S.recent, E('div', { 'class': 'sg-list' }, items.map(h => E('div', { 'class': 'sg-li', 'style': 'cursor:pointer', 'title': _('Dial again'),
			'click': () => this.dial(h.peer) }, [
			E('div', { 'class': 'sg-grow' }, [
				E('div', {}, [ E('b', {}, h.peer), ' ', E('span', { 'class': 'sg-muted sg-tiny' }, sg.fmtShort(h.ts)) ]),
				E('div', { 'class': 'sg-tiny sg-muted', 'style': 'white-space:nowrap;overflow:hidden;text-overflow:ellipsis' },
					h.status == 'failed' ? '✗ ' + (h.error ?? '') : (h.text ?? ''))
			]),
			E('span', { 'class': 'sg-muted' }, '↻')
		]))));
	},

	refreshRecent: function() {
		return L.resolveDefault(sg.api.list(), null).then(l => { if (l) this.renderRecent(l); });
	},

	render: function(data) {
		sg.injectCSS();
		const [ , list, status ] = data;
		const S = this.state = { session: false, running: false };

		const presets = uci.sections('smsgate', 'preset').filter(p => p.code && sg.validUssd(p.code));

		S.screen = E('div', { 'class': 'sg-screen' }, E('div', { 'class': 'sg-intro h' }, [
			_('Dial a USSD code to check balance, buy packs or open operator menus.'), E('br'),
			_('When the network shows a menu, type the option number and press Send.')
		]));
		S.input = E('input', {
			'type': 'text', 'class': 'cbi-input-text sg-grow', 'inputmode': 'tel', 'autocomplete': 'off',
			'keydown': ev => { if (ev.key == 'Enter') { ev.preventDefault(); this.dial(); } }
		});
		S.sendBtn = E('button', { 'class': 'btn cbi-button cbi-button-action', 'click': () => this.dial() }, _('Send') + ' ➤');
		S.cancelBtn = E('button', { 'class': 'btn cbi-button cbi-button-negative', 'click': () => this.cancel() }, _('End session'));
		S.hint = E('div', { 'class': 'sg-tiny', 'style': 'color:var(--sg-warn)' }, '↩ ' + _('The network is waiting for your reply.'));
		S.recent = E('div');

		const keypad = E('div', { 'class': 'sg-keypad', 'style': 'display:none' },
			[ '1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#' ].map(k =>
				E('button', { 'class': 'btn cbi-button', 'click': () => { S.input.value += k; S.input.focus(); } }, k)));

		this.setSession(false);
		this.renderRecent(list);

		return E('div', { 'class': 'sg-wrap' }, [
			E('h2', {}, _('USSD')),
			status ? sg.statusBar(status) : '',
			E('div', { 'class': 'sg-ussd' }, [
				E('div', {}, [
					S.screen,
					E('div', { 'class': 'sg-row', 'style': 'margin-top:10px' }, [
						S.input, S.sendBtn,
						E('button', { 'class': 'btn cbi-button', 'title': _('Keypad'),
							'click': () => { keypad.style.display = keypad.style.display ? '' : 'none'; } }, '⌨'),
						S.cancelBtn
					]),
					S.hint,
					keypad,
					E('div', { 'class': 'sg-row', 'style': 'margin-top:8px;justify-content:flex-end' }, [
						E('button', { 'class': 'btn cbi-button', 'click': () => {
							dom.content(S.screen, '');
							this.line('h', _('Cleared.'));
						} }, _('Clear screen'))
					])
				]),
				E('div', {}, [
					E('div', { 'class': 'sg-card' }, [
						E('h4', {}, _('Shortcuts')),
						presets.length
							? E('div', { 'class': 'sg-chips' }, presets.map(p =>
								E('button', { 'class': 'btn cbi-button', 'title': p.code, 'click': () => this.dial(p.code) },
									(p.name || p.code) + ' · ' + p.code)))
							: E('div', { 'class': 'sg-muted sg-tiny' }, _('No shortcuts yet.')),
						E('div', { 'class': 'sg-tiny', 'style': 'margin-top:8px' },
							E('a', { 'href': L.url('admin/modem/smsgate/settings') }, _('Edit shortcuts…')))
					]),
					E('div', { 'class': 'sg-card' }, [ E('h4', {}, _('Recent')), S.recent ])
				])
			])
		]);
	},

	handleSaveApply: null,
	handleSave: null,
	handleReset: null
});
