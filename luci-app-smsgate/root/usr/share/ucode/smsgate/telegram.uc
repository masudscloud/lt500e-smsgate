// SMS Gateway for OpenWrt - Telegram bot
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only

'use strict';

import * as fs from 'fs';
import * as sg from 'smsgate.common';

const CURL = getenv('SMSGATE_CURL') ?? 'curl';
const SESS = () => sg.RUN + '/tg_sessions.json';

const BTN_INBOX = '📥 Inbox', BTN_SEND = '✉️ Send SMS', BTN_USSD = '☎️ USSD',
	BTN_STATUS = '📶 Status', BTN_CALL = '📞 Ring', BTN_HELP = '❓ Help';

/* ------------------------------------------------------------------ */
/* Bot API                                                             */
/* ------------------------------------------------------------------ */

export function api(C, method, params, timeout) {
	let T = C.telegram;
	sg.ensure_dirs();
	let files = [], args = [];
	for (let k, v in (params ?? {})) {
		if (v == null)
			continue;
		let f = sprintf('%s/tg.%s', sg.RUN, sg.random_hex(4));
		fs.writefile(f, (type(v) == 'object' || type(v) == 'array') ? sprintf('%J', v) : `${v}`);
		push(files, f);
		push(args, '--data-urlencode ' + sg.shq(`${k}@${f}`));
	}
	let url = `${T.api_base}/bot${T.token}/${method}`;
	let r = sg.run(sprintf('%s -sS -m %d %s %s', CURL, timeout ?? 30, join(' ', args), sg.shq(url)));
	for (let f in files)
		fs.unlink(f);
	if (r.code != 0)
		return { ok: false, error: r.err || `curl exit ${r.code}` };
	try {
		let d = json(r.out);
		return d?.ok ? { ok: true, result: d.result } : { ok: false, error: d?.description ?? 'telegram error' };
	}
	catch (e) {
		return { ok: false, error: 'bad reply from Telegram' };
	}
}

function chunk(text) {
	text = `${text ?? ''}`;
	return (length(text) > 4000) ? substr(text, 0, 3990) + '\n…' : text;
}

export function send(C, chat, text, markup) {
	return api(C, 'sendMessage', {
		chat_id: chat, text: chunk(text),
		reply_markup: markup, disable_web_page_preview: 'true'
	});
}

export function notify_all(C, text, markup) {
	let ok = false;
	for (let chat in C.telegram.chats) {
		let r = send(C, chat, text, markup);
		ok ||= r.ok;
		if (!r.ok)
			sg.status_set({ telegram_error: r.error, telegram_error_at: time() });
	}
	if (ok)
		sg.status_set({ telegram_ok_at: time(), telegram_error: null });
	return ok;
}

export function notify_sms(C, m) {
	let head = `📩 New SMS${m.partial ? ' (incomplete)' : ''}\nFrom: ${m.sender}\nTime: ${m.ts ?? '-'}`;
	let kb = { inline_keyboard: [[
		...(sg.valid_number(m.sender) ? [ { text: '↩️ Reply', callback_data: `r:${m.sender}` } ] : []),
		{ text: '🗑 Delete', callback_data: `d:${m.uid}` }
	]] };
	return notify_all(C, `${head}\n\n${m.text}`, kb);
}

export function notify_call(C, number) {
	let kb = sg.valid_number(number)
		? { inline_keyboard: [[ { text: '↩️ SMS', callback_data: `r:${number}` } ]] } : null;
	return notify_all(C, `📞 Incoming call from ${number || 'unknown'}`, kb);
}

export function test(C) {
	let me = api(C, 'getMe', {});
	if (!me.ok)
		return me;
	if (!length(C.telegram.chats))
		return { ok: true, bot: me.result?.username, warning: 'no chat id configured yet - send /start to the bot and check Activity for your chat id' };
	let ok = notify_all(C, '✅ SMS Gateway test message. Your router is connected.');
	return { ok, bot: me.result?.username, error: ok ? null : 'could not send to the configured chat id(s)' };
}

export function set_commands(C) {
	return api(C, 'setMyCommands', { commands: [
		{ command: 'inbox', description: 'Latest messages' },
		{ command: 'send', description: 'Send SMS: /send <number> <text>' },
		{ command: 'ussd', description: 'Dial USSD: /ussd <code>' },
		{ command: 'cancel', description: 'Cancel USSD / current action' },
		{ command: 'status', description: 'Signal, operator, storage' },
		{ command: 'call', description: 'Ring a number: /call <number> [sec]' },
		{ command: 'hangup', description: 'Hang up' },
		{ command: 'id', description: 'Show this chat id' },
		{ command: 'help', description: 'Help' }
	] });
}

export function get_updates(C, offset, wait) {
	return api(C, 'getUpdates', {
		offset, timeout: wait ?? 50,
		allowed_updates: [ 'message', 'callback_query' ]
	}, (wait ?? 50) + 15);
}

/* ------------------------------------------------------------------ */
/* Bot logic                                                           */
/* ------------------------------------------------------------------ */

function menu() {
	return {
		keyboard: [
			[ { text: BTN_INBOX }, { text: BTN_SEND } ],
			[ { text: BTN_USSD }, { text: BTN_STATUS } ],
			[ { text: BTN_CALL }, { text: BTN_HELP } ]
		],
		resize_keyboard: true, is_persistent: true
	};
}

function sessions() { return sg.read_json(SESS(), {}); }
function save_sessions(s) { sg.write_json(SESS(), s); }

function set_session(chat, data) {
	let s = sessions();
	if (data == null) delete s[`${chat}`];
	else s[`${chat}`] = { ...data, at: time() };
	save_sessions(s);
}

function get_session(chat) {
	let s = sessions()[`${chat}`];
	return (s && time() - s.at < 600) ? s : null;
}

function bars(q) {
	if (q == null) return '▁▁▁▁ no signal';
	let n = (q >= 75) ? 4 : (q >= 50) ? 3 : (q >= 25) ? 2 : 1;
	return substr('▂▄▆█', 0, n * 3) + substr('▁▁▁▁', 0, (4 - n) * 3);
}

function status_text(C) {
	let m = sg.modem_status(C);
	let d = sg.status_get();
	let lines = [
		'📶 Modem status',
		`Operator: ${m.operator ?? '-'} ${m.tech ?? ''}${m.roaming ? ' (roaming)' : ''}`,
		`Signal: ${bars(m.quality)} ${m.dbm != null ? m.dbm + ' dBm' : ''}`,
		`Band: ${m.band ?? '-'}`,
		`SIM: ${m.sim ?? '-'}`,
		`SMS storage: ${m.storage_used ?? '?'}/${m.storage_total ?? '?'} (${m.storage ?? '-'})`
	];
	if (C.server.enabled)
		push(lines, `Server: ${d.server_error ? '⚠️ ' + d.server_error : '✅ ok'}`);
	return join('\n', lines);
}

function inbox_text(C, n) {
	let L = [];
	try { L = sg.sms_list(C); } catch (e) { return `⚠️ ${e}`; }
	let seen = {};
	for (let m in L) seen[m.uid] = true;
	for (let h in sg.hist_list(C))
		if (h.type == 'in' && !seen[h.uid])
			push(L, { uid: h.uid, sender: h.peer, ts: h.sms_ts, text: h.text, archived: true });
	L = sort(L, (a, b) => (a.ts > b.ts) ? -1 : (a.ts < b.ts) ? 1 : 0);
	if (!length(L))
		return '📭 No messages.';
	let out = [ `📥 Latest ${min(n, length(L))} of ${length(L)}` ];
	for (let i = 0; i < min(n, length(L)); i++) {
		let m = L[i];
		let t = m.text ?? '';
		if (length(t) > 300) t = substr(t, 0, 300) + '…';
		push(out, `\n— ${m.sender} · ${m.ts ?? ''}${m.archived ? ' · archived' : ''}\n${t}\n/del_${m.uid}`);
	}
	return join('\n', out);
}

function ussd_reply(C, chat, code) {
	let in_session = get_session(chat)?.step == 'ussd';
	send(C, chat, in_session ? `⏳ Sending ${code} …` : `⏳ Dialling ${code} …`);
	let r = sg.ussd(C, code, 'telegram');
	if (!r.ok) {
		set_session(chat, null);
		return send(C, chat, `❌ USSD failed: ${r.error}`, menu());
	}
	if (r.status == 1) {
		set_session(chat, { step: 'ussd' });
		return send(C, chat, `${r.text}\n\n↩️ Reply with an option, or /cancel`, { force_reply: true });
	}
	set_session(chat, null);
	return send(C, chat, r.text || '(empty response)', menu());
}

function preset_keyboard(C) {
	let rows = [], row = [];
	for (let p in C.presets) {
		push(row, { text: `${p.name} (${p.code})`, callback_data: `u:${p.code}` });
		if (length(row) == 2) { push(rows, row); row = []; }
	}
	if (length(row)) push(rows, row);
	return { inline_keyboard: rows };
}

function do_send(C, chat, number, text) {
	let r = sg.sms_send(C, number, text, 'telegram');
	set_session(chat, null);
	return send(C, chat, r.ok ? `✅ Sent to ${number}` : `❌ Not sent: ${r.error}`, menu());
}

function help_text() {
	return join('\n', [
		'🤖 SMS Gateway bot',
		'',
		'/inbox [n] – latest messages',
		'/send <number> <text> – send an SMS',
		'/ussd <code> – dial USSD (e.g. /ussd *566#)',
		'/ussd – show USSD shortcuts',
		'/cancel – cancel USSD session or current step',
		'/status – signal, operator, storage',
		'/call <number> [sec] – ring a number (no audio)',
		'/hangup – hang up',
		'/id – show this chat id',
		'',
		'Tip: use the buttons below, or tap ↩️ Reply under a message.'
	]);
}

function handle_command(C, chat, text) {
	let m = match(text, /^\/([A-Za-z_0-9]+)(@[A-Za-z0-9_]+)?[ \t\n]*(.*)$/s);
	let cmd = m ? lc(m[1]) : '', arg = m ? trim(m[3]) : '';

	switch (cmd) {
	case 'start':
	case 'help':
		set_session(chat, null);
		return send(C, chat, help_text(), menu());

	case 'id':
		return send(C, chat, `Chat id: ${chat}`);

	case 'status':
		return send(C, chat, status_text(C), menu());

	case 'inbox': {
		let n = int(arg) || 5;
		return send(C, chat, inbox_text(C, min(max(n, 1), 20)), menu());
	}

	case 'send': {
		let p = match(arg, /^(\+?[0-9]{3,20})[ \t\n]+(.+)$/s);
		if (p)
			return do_send(C, chat, p[1], p[2]);
		if (sg.valid_number(arg)) {
			set_session(chat, { step: 'send_text', number: arg });
			return send(C, chat, `✍️ Text for ${arg}:`, { force_reply: true });
		}
		set_session(chat, { step: 'send_number' });
		return send(C, chat, '📱 Number to send to (e.g. +8801XXXXXXXXX):', { force_reply: true });
	}

	case 'ussd':
		if (arg == '')
			return length(C.presets)
				? send(C, chat, '☎️ Choose a shortcut, or send /ussd <code>', preset_keyboard(C))
				: send(C, chat, 'Send /ussd <code>, e.g. /ussd *566#');
		return ussd_reply(C, chat, arg);

	case 'cancel':
		sg.ussd_cancel(C);
		set_session(chat, null);
		return send(C, chat, '✖️ Cancelled.', menu());

	case 'call': {
		let p = match(arg, /^(\+?[0-9]{3,20})(\s+([0-9]+))?$/);
		if (!p) {
			set_session(chat, { step: 'call_number' });
			return send(C, chat, '📞 Number to ring:', { force_reply: true });
		}
		let r = sg.call_dial(C, p[1], p[3] ?? C.calls.ring_seconds, 'telegram');
		return send(C, chat, r.ok ? `📞 Ringing ${p[1]} for ${r.seconds}s` : `❌ ${r.error}`, menu());
	}

	case 'hangup':
		return send(C, chat, sg.call_hangup(C).ok ? '📴 Hung up' : '❌ Hang-up failed', menu());

	default:
		if (index(cmd, 'del_') == 0)
			return delete_uid(C, chat, substr(cmd, 4));
		return send(C, chat, 'Unknown command. /help', menu());
	}
}

function delete_uid(C, chat, uid) {
	let L = [];
	try { L = sg.sms_list(C); } catch (e) { return send(C, chat, `⚠️ ${e}`); }
	for (let m in L) {
		if (m.uid == uid) {
			let r = sg.sms_delete(C, m.indexes);
			sg.hist_update(C, { uid }, { on_modem: false });
			return send(C, chat, r.ok ? '🗑 Deleted from the router.' : '❌ Delete failed.');
		}
	}
	return send(C, chat, 'Message is no longer on the router.');
}

function handle_text(C, chat, text) {
	switch (text) {
	case BTN_INBOX:  return handle_command(C, chat, '/inbox');
	case BTN_SEND:   return handle_command(C, chat, '/send');
	case BTN_USSD:   return handle_command(C, chat, '/ussd');
	case BTN_STATUS: return handle_command(C, chat, '/status');
	case BTN_CALL:   return handle_command(C, chat, '/call');
	case BTN_HELP:   return handle_command(C, chat, '/help');
	}

	if (index(text, '/') == 0)
		return handle_command(C, chat, text);

	let s = get_session(chat);
	switch (s?.step) {
	case 'ussd':
		return ussd_reply(C, chat, trim(text));
	case 'send_number':
		if (!sg.valid_number(trim(text)))
			return send(C, chat, '⚠️ That is not a valid number. Try again or /cancel', { force_reply: true });
		set_session(chat, { step: 'send_text', number: trim(text) });
		return send(C, chat, `✍️ Text for ${trim(text)}:`, { force_reply: true });
	case 'send_text':
		return do_send(C, chat, s.number, text);
	case 'call_number':
		set_session(chat, null);
		return handle_command(C, chat, `/call ${trim(text)}`);
	}

	if (sg.valid_ussd(trim(text)) && index(text, '#') >= 0)
		return ussd_reply(C, chat, trim(text));

	return send(C, chat, 'Use the buttons below or /help.', menu());
}

function allowed(C, chat) {
	for (let c in C.telegram.chats)
		if (`${c}` == `${chat}`)
			return true;
	return false;
}

export function handle_update(C, u) {
	if (u.callback_query) {
		let q = u.callback_query;
		let chat = q.message?.chat?.id;
		api(C, 'answerCallbackQuery', { callback_query_id: q.id });
		if (!allowed(C, chat))
			return;
		let d = q.data ?? '';
		if (index(d, 'u:') == 0)
			return ussd_reply(C, chat, substr(d, 2));
		if (index(d, 'r:') == 0) {
			set_session(chat, { step: 'send_text', number: substr(d, 2) });
			return send(C, chat, `✍️ Reply to ${substr(d, 2)}:`, { force_reply: true });
		}
		if (index(d, 'd:') == 0)
			return delete_uid(C, chat, substr(d, 2));
		return;
	}

	let msg = u.message;
	if (!msg?.chat?.id || type(msg.text) != 'string')
		return;
	let chat = msg.chat.id;

	if (!allowed(C, chat)) {
		sg.event('telegram', `Message from unauthorised chat ${chat} (${msg.from?.username ?? msg.from?.first_name ?? '?'})`, { chat });
		return send(C, chat, `⛔ This chat is not authorised.\nYour chat id is ${chat} – add it in the router under SMS Gateway → Settings → Telegram.`);
	}

	return handle_text(C, chat, msg.text);
}
