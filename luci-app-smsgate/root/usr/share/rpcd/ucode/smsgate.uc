// SMS Gateway for OpenWrt - rpcd plugin (ubus object "smsgate")
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only
//
// Anything that talks to the modem can take seconds, so it runs in a separate
// process via the asynchronous file.exec call and never blocks rpcd.

'use strict';

import * as sg from 'smsgate.common';

const ubus = require('ubus').connect();
const HELPER = '/usr/sbin/smsgated';

function async_call(request, method, args) {
	return ubus.defer('file', 'exec', {
		command: HELPER,
		params: [ 'rpc', method, sprintf('%J', args ?? {}) ],
		env: { PATH: '/usr/sbin:/usr/bin:/sbin:/bin' }
	}, function(code, reply) {
		let res;
		if (code != 0)
			res = { ok: false, error: `helper failed (ubus ${code})` };
		else {
			try { res = json(reply?.stdout ?? ''); }
			catch (e) { res = { ok: false, error: 'helper output: ' + substr(reply?.stdout ?? '', 0, 200) + ' ' + (reply?.stderr ?? '') }; }
		}
		request.reply(type(res) == 'object' ? res : { result: res }, 0);
	});
}

function deferred(method, args) {
	return {
		args: args ?? {},
		call: function(request) {
			return async_call(request, method, request.args);
		}
	};
}

return {
	smsgate: {
		status:        deferred('status'),
		list:          deferred('list'),
		send:          deferred('send', { to: '', text: '' }),
		delete:        deferred('delete', { uids: [], ids: [], forget: true }),
		ussd:          deferred('ussd', { code: '' }),
		ussd_cancel:   deferred('ussd_cancel'),
		dial:          deferred('dial', { number: '', seconds: 15 }),
		hangup:        deferred('hangup'),
		calls:         deferred('calls'),
		at:            deferred('at', { cmd: '' }),
		test_server:   deferred('test_server'),
		test_telegram: deferred('test_telegram'),

		events: {
			call: function() {
				return { events: sg.events(), daemon: sg.status_get() };
			}
		},

		history_clear: {
			call: function() {
				sg.hist_clear(sg.config());
				return { ok: true };
			}
		},

		events_clear: {
			call: function() {
				sg.write_json(sg.RUN + '/events.json', []);
				return { ok: true };
			}
		}
	}
};
