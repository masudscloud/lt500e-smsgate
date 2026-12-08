'use strict';
'require view';
'require form';
'require dom';
'require uci';
'require ui';
'require smsgate.common as sg';

// SMS Gateway for OpenWrt - settings
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only

function randomSecret() {
	const b = new Uint8Array(24);
	window.crypto.getRandomValues(b);
	return Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
}

/* saved-but-not-applied changes; the backend only sees applied settings */
function pendingChanges() {
	return L.resolveDefault(uci.changes(), {}).then(c => !!(c?.smsgate?.length));
}

return view.extend({
	load: function() {
		return Promise.all([
			uci.load('smsgate'),
			L.resolveDefault(sg.api.status(), null)
		]);
	},

	testButton: function(label, fn, describe) {
		return function(section_id) {
			const out = E('span', { 'class': 'sg-tiny', 'style': 'margin-left:8px' });
			const btn = E('button', { 'class': 'btn cbi-button cbi-button-action', 'click': ui.createHandlerFn(this, function() {
				dom.content(out, [ E('span', { 'class': 'sg-spin' }), ' ', _('Testing…') ]);
				return pendingChanges().then(p => {
					if (p) {
						dom.content(out, E('span', { 'style': 'color:var(--sg-warn)' }, _('Apply your saved changes first, then test.')));
						return;
					}
					return fn().then(r => {
					dom.content(out, r?.ok
						? E('span', { 'style': 'color:var(--sg-ok)' }, '✔ ' + describe(r))
						: E('span', { 'style': 'color:var(--sg-err)' }, '✘ ' + (r?.error ?? _('failed'))));
					});
				}).catch(e => dom.content(out, E('span', { 'style': 'color:var(--sg-err)' }, '✘ ' + sg.errText(e))));
			}) }, label);
			return E('div', {}, [ btn, out ]);
		};
	},

	renderAtConsole: function() {
		const input = E('input', { 'type': 'text', 'class': 'cbi-input-text sg-grow', 'placeholder': 'AT+CSQ', 'autocomplete': 'off', 'spellcheck': 'false' });
		const term = E('div', { 'class': 'sg-term' }, _('Send an AT command to the modem. Example: AT+CSQ (signal), AT+COPS? (operator), ATI (modem info).'));
		const go = () => {
			const cmd = input.value.trim();
			if (!/^AT/i.test(cmd)) {
				sg.toast(_('Commands must start with AT.'), 'error');
				return;
			}
			term.textContent += '\n> ' + cmd + '\n';
			input.value = '';
			return sg.api.at(cmd).then(r => {
				const lines = (r?.lines ?? []).filter(l => l.trim() != '' && l.trim() != cmd);
				term.textContent += (lines.length ? lines.join('\n') + '\n' : '') + (r?.ok ? 'OK\n' : (r?.error ?? 'ERROR') + '\n');
				term.scrollTop = term.scrollHeight;
			}).catch(e => { term.textContent += sg.errText(e) + '\n'; });
		};
		input.addEventListener('keydown', ev => { if (ev.key == 'Enter') { ev.preventDefault(); go(); } });

		return E('div', { 'class': 'cbi-value', 'style': 'display:block' }, [
			E('div', { 'class': 'cbi-section-descr' }, _('For troubleshooting. Wrong commands can change modem settings - only use commands you know.')),
			term,
			E('div', { 'class': 'sg-row', 'style': 'margin-top:8px' }, [
				input,
				E('button', { 'class': 'btn cbi-button cbi-button-action', 'click': go }, _('Send')),
				E('button', { 'class': 'btn cbi-button', 'click': () => { term.textContent = ''; } }, _('Clear'))
			])
		]);
	},

	render: function(data) {
		sg.injectCSS();
		const status = data[1];
		let m, s, o;

		m = new form.Map('smsgate', _('SMS Gateway settings'),
			_('Read and send SMS and run USSD codes with the built-in LTE modem. Incoming messages can be forwarded to your own server and to Telegram.'));

		s = m.section(form.NamedSection, 'main', 'smsgate');
		s.addremove = false;
		s.tab('general', _('General'));
		s.tab('forward', _('Forwarding'));
		s.tab('server', _('Server API'));
		s.tab('telegram', _('Telegram bot'));
		s.tab('rules', _('Message rules'));
		s.tab('shortcuts', _('USSD shortcuts'));
		s.tab('advanced', _('Advanced'));
		s.tab('console', _('Modem console'));
		const main = s;

		/* ---- general ---- */
		o = s.taboption('general', form.DummyValue, '_how');
		o.rawhtml = true;
		o.cfgvalue = () => '<div class="cbi-section-descr" style="margin:0">' +
			'<b>' + _('How it works') + '</b><br>' +
			_('1. A new SMS arrives on the SIM. The router notices it (see <i>New SMS detection</i> below).') + '<br>' +
			_('2. The <b>Forwarding</b> tab decides where it goes: your server, Telegram, both or nowhere, and whether it is then deleted from the SIM.') + '<br>' +
			_('3. Your server can also send SMS and dial USSD through the router (<b>Server API</b> tab), and so can Telegram (<b>Telegram bot</b> tab).') + '<br>' +
			_('Watching the SIM happens inside the router and costs nothing. Forwarding messages, fetching jobs from the server and the Telegram bot use the router\'s internet connection - whichever is active: the Wi-Fi uplink, the WAN port or the SIM\'s mobile data.') +
			'</div>';

		o = s.taboption('general', form.Flag, 'enabled', _('Enable SMS gateway'),
			_('Watches the SIM inbox, forwards messages and runs jobs from your server or Telegram.'));
		o.default = '1';
		o.rmempty = false;

		o = s.taboption('general', form.Value, 'device', _('Modem AT port'),
			_('On the Cudy LT500E (Quectel EC200A) this is /dev/ttyUSB1.'));
		[ '/dev/ttyUSB0', '/dev/ttyUSB1', '/dev/ttyUSB2', '/dev/ttyUSB3' ].forEach(d => o.value(d));
		o.default = '/dev/ttyUSB1';
		o.rmempty = false;

		o = s.taboption('general', form.ListValue, 'detect', _('New SMS detection'),
			_('<b>Instantly</b>: the modem tells the router the moment an SMS arrives (the "+CMTI" notice) and it is forwarded within about a second. The router does nothing in between. Recommended.') + '<br>' +
			_('<b>Check at a fixed interval</b>: the router reads the SIM every few seconds whether or not anything arrived. New SMS wait up to one interval. Use this only if instant detection does not work with your modem.'));
		o.value('instant', _('Instantly (modem notifies the router)'));
		o.value('interval', _('Check at a fixed interval'));
		o.default = 'instant';
		o.rmempty = false;

		o = s.taboption('general', form.Value, 'safety_interval', _('Safety check every'),
			_('seconds, 0 = off. An extra SIM check in case a notice is ever missed, for example right after the modem restarts. 30–60 seconds is plenty.'));
		o.datatype = 'range(0,3600)';
		o.placeholder = '30';
		o.depends('detect', 'instant');

		o = s.taboption('general', form.Value, 'poll_interval', _('Check the SIM every'),
			_('seconds (1 or more). A new SMS is found at the next check, so this is the longest it waits. Lower values keep the router a little busier but use no internet data.'));
		o.datatype = 'range(1,3600)';
		o.placeholder = '5';
		o.depends('detect', 'interval');

		o = s.taboption('general', form.Flag, 'history_persist', _('Keep history after reboot'),
			_('Stores sent messages and USSD history in flash. Leave off to protect the flash chip; the SIM inbox is never affected.'));
		o.default = '0';

		/* ---- forwarding ---- */
		o = s.taboption('forward', form.DummyValue, '_fw_help');
		o.rawhtml = true;
		o.cfgvalue = () => '<div class="cbi-section-descr" style="margin:0">' +
			_('Choose which incoming SMS go to your server and to Telegram, and what happens to them on the SIM afterwards. Sender lists are separated by commas, e.g. <code>16247, bKash, Nagad</code>. Names are not case-sensitive, numbers match with or without +88, and <code>*</code> matches anything (<code>*bank*</code>). The <b>Message rules</b> below are applied on top of this.') +
			'</div>';

		const senderHelp = _('Comma separated, e.g. 16247, bKash, Nagad');

		o = s.taboption('forward', form.ListValue, 'fwd_server', _('Send to server'),
			_('Only used when server sync is enabled.'));
		o.ucisection = 'forward';
		o.ucioption = 'server';
		o.value('all', _('All messages'));
		o.value('list', _('Only from these senders'));
		o.value('except', _('All except these senders'));
		o.value('none', _('Nothing'));
		o.default = 'all';
		o.rmempty = false;

		o = s.taboption('forward', form.Value, 'server_senders', _('Senders (server)'), senderHelp);
		o.ucisection = 'forward';
		o.placeholder = '16247, bKash, Nagad';
		o.depends({ fwd_server: 'list' });
		o.depends({ fwd_server: 'except' });

		o = s.taboption('forward', form.ListValue, 'fwd_telegram', _('Send to Telegram'),
			_('Only used when the Telegram bot is enabled.'));
		o.ucisection = 'forward';
		o.ucioption = 'telegram';
		o.value('all', _('All messages'));
		o.value('list', _('Only from these senders'));
		o.value('except', _('All except these senders'));
		o.value('others', _('Everything not sent to the server'));
		o.value('none', _('Nothing'));
		o.default = 'all';
		o.rmempty = false;

		o = s.taboption('forward', form.Value, 'telegram_senders', _('Senders (Telegram)'), senderHelp);
		o.ucisection = 'forward';
		o.placeholder = '16247, bKash, Nagad';
		o.depends({ fwd_telegram: 'list' });
		o.depends({ fwd_telegram: 'except' });

		o = s.taboption('forward', form.ListValue, 'after', _('After delivery'),
			_('A message counts as delivered when every destination chosen for it has it: the server confirmed it is stored and/or Telegram received it.'));
		o.ucisection = 'forward';
		o.value('delete', _('Delete from SIM'));
		o.value('keep', _('Keep on SIM'));
		o.default = 'delete';
		o.rmempty = false;

		o = s.taboption('forward', form.ListValue, 'unmatched', _('Messages that go nowhere'),
			_('Messages that are sent neither to the server nor to Telegram.'));
		o.ucisection = 'forward';
		o.value('keep', _('Keep on SIM'));
		o.value('delete', _('Delete from SIM'));
		o.default = 'keep';
		o.rmempty = false;

		/* ---- server ---- */
		o = s.taboption('server', form.DummyValue, '_server_help');
		o.rawhtml = true;
		o.cfgvalue = () => '<div class="cbi-section-descr" style="margin:0">' +
			_('Every received SMS is sent to your server. When the server confirms it is stored, the message is deleted from the SIM to free space. Your server can also send SMS and USSD jobs to the router.') +
			'</div>';

		o = s.taboption('server', form.Flag, 'srv_enabled', _('Enable server sync'));
		o.ucisection = 'server';
		o.ucioption = 'enabled';
		o.rmempty = false;

		o = s.taboption('server', form.Value, 'url', _('Server API URL'),
			_('The <code>api.php</code> address of your SMS Gateway server.'));
		o.ucisection = 'server';
		o.placeholder = 'https://example.com/smsgate/api.php';
		o.validate = function(sid, v) {
			if (!v) return true;
			return /^https?:\/\/[^\s/]+/.test(v) ? true : _('Must start with http:// or https://');
		};

		o = s.taboption('server', form.Value, 'device_id', _('Device ID'),
			_('Add a device with this ID on the server.'));
		o.ucisection = 'server';
		o.datatype = 'and(minlength(3),maxlength(64))';
		o.validate = function(sid, v) {
			return !v || /^[A-Za-z0-9._-]+$/.test(v) ? true : _('Use letters, digits, dot, dash or underscore');
		};

		const secret = s.taboption('server', form.Value, 'secret', _('Shared secret'),
			_('Used to sign every request in both directions. Copy the same value into the device on the server.'));
		secret.ucisection = 'server';
		secret.password = true;
		secret.datatype = 'minlength(16)';

		o = s.taboption('server', form.Button, '_gen', ' ');
		o.inputtitle = _('Generate new secret');
		o.inputstyle = 'neutral';
		o.onclick = function(ev, sid) {
			const el = secret.getUIElement(sid);
			el.setValue(randomSecret());
			el.triggerValidation?.();
			const input = el.node?.querySelector('input');
			if (input) {
				input.type = 'text';
				input.dispatchEvent(new Event('input', { bubbles: true }));
			}
			sg.toast(_('New secret generated - copy it to your server, then Save & Apply.'));
		};

		o = s.taboption('server', form.Flag, 'jobs', _('Allow sending through the server'),
			_('Lets your server (dashboard and API) send SMS and run USSD codes through this router. Incoming SMS are forwarded either way. When this is off, the router still reports in once a minute with its signal, so the dashboard shows it online.'));
		o.ucisection = 'server';
		o.default = '1';
		o.rmempty = false;

		o = s.taboption('server', form.ListValue, 'mode', _('How jobs reach the router'),
			_('<b>Pull</b>: the router fetches jobs from the server - works everywhere, also behind carrier NAT. <b>Push</b>: the server connects to the router directly - needs a public IP. <b>Both</b>: push, with pull as a fallback.'));
		o.ucisection = 'server';
		o.value('pull', _('Pull (router checks the server)'));
		o.value('push', _('Push (server calls the router)'));
		o.value('both', _('Both'));
		o.default = 'pull';
		o.depends({ jobs: '1' });

		o = s.taboption('server', form.ListValue, 'instant', _('Check for jobs'),
			_('<b>Instantly</b>: the router keeps one request open and the server answers the moment a job is queued, so jobs start within about a second. When idle this is one request every 50 seconds - about 1,700 a day, roughly 5-10 MB. <b>Every few seconds</b>: one request each interval; 1 second means about 86,000 requests (roughly 500 MB) a day.'));
		o.ucisection = 'server';
		o.value('1', _('Instantly (recommended)'));
		o.value('0', _('Every few seconds'));
		o.default = '1';
		o.rmempty = false;
		o.depends({ jobs: '1', mode: 'pull' });
		o.depends({ jobs: '1', mode: 'both' });

		o = s.taboption('server', form.Value, 'srv_poll_wait', _('Keep each check open up to'),
			_('seconds (10-300). Jobs still arrive instantly; a longer wait only means fewer requests while nothing happens: 50 s is about 1,700 requests a day, 300 s about 290. Your web server must allow requests this long (aaPanel allows 300 s; plain nginx 60 s unless fastcgi_read_timeout is raised).'));
		o.ucisection = 'server';
		o.ucioption = 'poll_wait';
		o.datatype = 'range(10,300)';
		o.placeholder = '50';
		o.depends({ jobs: '1', mode: 'pull', instant: '1' });
		o.depends({ jobs: '1', mode: 'both', instant: '1' });

		o = s.taboption('server', form.Value, 'pull_interval', _('Check every'), _('seconds'));
		o.ucisection = 'server';
		o.datatype = 'range(1,3600)';
		o.placeholder = '20';
		o.depends({ jobs: '1', mode: 'pull', instant: '0' });
		o.depends({ jobs: '1', mode: 'both', instant: '0' });

		o = s.taboption('server', form.Value, 'push_port', _('Push API port'),
			_('Opened on the WAN firewall automatically. Your server calls <code>http://PUBLIC-IP:PORT/cgi-bin/api</code>.'));
		o.ucisection = 'server';
		o.datatype = 'port';
		o.placeholder = '8765';
		o.depends({ jobs: '1', mode: 'push' });
		o.depends({ jobs: '1', mode: 'both' });

		o = s.taboption('server', form.DummyValue, '_test_server', _('Connection test'),
			_('Sends a signed ping using the applied settings - Save & Apply first.'));
		o.ucisection = 'server';
		o.renderWidget = this.testButton(_('Test server'), () => sg.api.testServer(),
			r => _('Server answered%s').format(r.data?.server_time ? ' (' + _('server time %s').format(r.data.server_time) + ')' : ''));

		/* ---- telegram ---- */
		o = s.taboption('telegram', form.DummyValue, '_tg_help');
		o.rawhtml = true;
		o.cfgvalue = () => '<div class="cbi-section-descr" style="margin:0">' +
			_('How it works without a public IP: the router itself opens the connection to Telegram. New SMS are sent out right away. For commands and buttons the router keeps one request open and Telegram answers it the moment you press something.') + '<br><br>' + _('Create a bot with <b>@BotFather</b> in Telegram (/newbot) and paste its token here. Then open your bot and send <code>/start</code>: it replies with your chat id. Add that id below and Save & Apply. The bot then forwards new SMS and lets you read, send and dial USSD from your phone.') +
			'</div>';

		o = s.taboption('telegram', form.Flag, 'tg_enabled', _('Enable Telegram bot'));
		o.ucisection = 'telegram';
		o.ucioption = 'enabled';
		o.rmempty = false;

		o = s.taboption('telegram', form.Flag, 'commands', _('Accept commands and buttons'),
			_('On: you can read, send and dial USSD from Telegram, and new-SMS messages get Reply/Delete buttons. The router keeps one request open to Telegram for this.') + '<br>' +
			_('Off: the bot only sends you new SMS. The router contacts Telegram only when a message arrives - no requests at all while idle.'));
		o.ucisection = 'telegram';
		o.default = '1';
		o.rmempty = false;

		o = s.taboption('telegram', form.Value, 'tg_poll_wait', _('Keep the connection open up to'),
			_('seconds (10-300). Commands still arrive instantly; a longer wait only means fewer requests while idle: 50 s is about 1,700 a day, 300 s about 290.'));
		o.ucisection = 'telegram';
		o.ucioption = 'poll_wait';
		o.datatype = 'range(10,300)';
		o.placeholder = '50';
		o.depends('commands', '1');

		o = s.taboption('telegram', form.Value, 'token', _('Bot token'));
		o.ucisection = 'telegram';
		o.password = true;
		o.placeholder = '123456789:AA…';
		o.validate = function(sid, v) {
			return !v || /^[0-9]{5,15}:[A-Za-z0-9_-]{30,}$/.test(v) ? true : _('This does not look like a bot token');
		};

		o = s.taboption('telegram', form.DynamicList, 'chat_id', _('Allowed chat ids'),
			_('Only these chats can use the bot and receive messages. Group chat ids start with a minus sign.'));
		o.ucisection = 'telegram';
		o.datatype = 'and(minlength(1),maxlength(20))';
		o.validate = function(sid, v) {
			return !v || /^-?[0-9]{3,20}$/.test(v) ? true : _('A chat id is a number');
		};

		o = s.taboption('telegram', form.Flag, 'notify_errors', _('Tell me about problems'),
			_('For example when the server cannot be reached.'));
		o.ucisection = 'telegram';
		o.default = '1';
		o.rmempty = false;

		o = s.taboption('telegram', form.DummyValue, '_test_tg', _('Connection test'),
			_('Checks the token and sends a test message to every allowed chat (uses the applied settings).'));
		o.ucisection = 'telegram';
		o.renderWidget = this.testButton(_('Send test message'), () => sg.api.testTelegram(),
			r => (r.bot ? '@' + r.bot + ' - ' : '') + (r.warning ?? _('test message sent')));

		/* ---- advanced ---- */
		o = s.taboption('advanced', form.ListValue, 'storage', _('SMS storage'),
			_('Where the modem keeps messages. "Automatic" uses the modem default.'));
		o.value('', _('Automatic'));
		o.value('SM', _('SIM card (SM)'));
		o.value('ME', _('Modem memory (ME)'));
		o.value('MT', _('Both (MT)'));

		o = s.taboption('advanced', form.Value, 'urc_device', _('Notice port'),
			_('Port where the modem reports new SMS and USSD replies when instant detection is on. On the EC200A this is /dev/ttyUSB2.'));
		[ '/dev/ttyUSB0', '/dev/ttyUSB2', '/dev/ttyUSB3' ].forEach(d => o.value(d));
		o.placeholder = '/dev/ttyUSB2';
		o.depends('detect', 'instant');

		o = s.taboption('advanced', form.Value, 'partial_wait', _('Wait for missing parts'),
			_('seconds. Long messages arrive in parts; incomplete ones are forwarded anyway after this time.'));
		o.datatype = 'range(30,86400)';
		o.placeholder = '300';

		o = s.taboption('advanced', form.Value, 'history_size', _('History size'), _('entries kept for sent messages and USSD'));
		o.datatype = 'range(50,5000)';
		o.placeholder = '500';

		o = s.taboption('advanced', form.Flag, 'ussd_raw', _('Send USSD codes unencoded'),
			_('Works with most operators. Turn off if USSD codes are rejected.'));
		o.default = '1';
		o.rmempty = false;

		o = s.taboption('advanced', form.Flag, 'insecure', _('Skip TLS certificate check'),
			_('Only for testing with a self-signed certificate on your server.'));
		o.ucisection = 'server';
		o.default = '0';

		o = s.taboption('advanced', form.Value, 'api_base', _('Telegram API address'),
			_('Change only if you use a Telegram Bot API proxy.'));
		o.ucisection = 'telegram';
		o.placeholder = 'https://api.telegram.org';

		/* ---- rules ---- */
		o = main.taboption('rules', form.SectionValue, '_rules', form.GridSection, 'rule', null,
			_('Exceptions on top of the Forwarding tab, e.g. keep bank OTPs on the SIM or auto-reply to a sender. Rules are checked top to bottom and all matching rules apply. Sender patterns can use * (e.g. <code>+8801*</code> or <code>*bKash*</code>).'));
		s = o.subsection;
		s.anonymous = true;
		s.addremove = true;
		s.sortable = true;
		s.nodescriptions = true;
		s.addbtntitle = _('Add rule');

		o = s.option(form.Flag, 'enabled', _('On'));
		o.default = '1';
		o.rmempty = false;
		o.editable = true;

		o = s.option(form.Value, 'name', _('Name'));
		o.placeholder = _('e.g. Bank OTP');

		o = s.option(form.Value, 'sender', _('Sender'));
		o.placeholder = '*';

		o = s.option(form.Value, 'contains', _('Text contains'));
		o.placeholder = _('(anything)');

		o = s.option(form.ListValue, 'action', _('Action'));
		o.value('keep', _('Forward, but keep on SIM'));
		o.value('server_only', _('Server only (no Telegram)'));
		o.value('telegram_only', _('Telegram only (no server)'));
		o.value('autoreply', _('Forward and auto-reply'));
		o.value('ignore', _('Ignore (leave on SIM)'));
		o.value('delete', _('Delete without forwarding'));
		o.default = 'keep';
		o.textvalue = function(sid) {
			const v = this.cfgvalue(sid) ?? this.default;
			const i = this.keylist.indexOf(v);
			return i >= 0 ? this.vallist[i] : v;
		};

		o = s.option(form.Value, 'reply', _('Auto-reply text'),
			_('Sent once per hour at most to the same number.'));
		o.depends('action', 'autoreply');
		o.placeholder = _('Thanks, we got your message.');
		o.modalonly = true;

		/* ---- USSD shortcuts ---- */
		o = main.taboption('shortcuts', form.SectionValue, '_shortcuts', form.GridSection, 'preset', null,
			_('One-tap codes on the USSD page and in the Telegram bot.'));
		s = o.subsection;
		s.anonymous = true;
		s.addremove = true;
		s.sortable = true;
		s.nodescriptions = true;
		s.addbtntitle = _('Add shortcut');

		o = s.option(form.Value, 'name', _('Name'));
		o.placeholder = _('Balance');
		o.rmempty = false;

		o = s.option(form.Value, 'code', _('Code'));
		o.placeholder = '*566#';
		o.rmempty = false;
		o.validate = function(sid, v) {
			return sg.validUssd(v) ? true : _('Digits, * and # only');
		};

		/* ---- modem console ---- */
		o = main.taboption('console', form.DummyValue, '_console');
		o.render = () => this.renderAtConsole();

		return m.render().then(node => E('div', { 'class': 'sg-wrap' }, [
			status ? sg.statusBar(status) : '',
			node
		]));
	}
});
