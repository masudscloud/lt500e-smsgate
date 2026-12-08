// SMS Gateway for OpenWrt - shared library
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only

'use strict';

import * as fs from 'fs';
import { cursor } from 'uci';
import { sha256 } from 'digest';

export const VERSION = '1.1.0';

/* paths can be overridden from the environment for testing */
const RUN_DIR = getenv('SMSGATE_RUN') ?? '/tmp/smsgate';
const PERSIST_DIR = getenv('SMSGATE_PERSIST') ?? '/etc/smsgate';
const MODEM_LOCK = getenv('SMSGATE_LOCK') ?? '/var/lock/smsgate.modem';
const SMS_TOOL = getenv('SMSGATE_SMS_TOOL') ?? '/usr/bin/sms_tool';

/* ------------------------------------------------------------------ */
/* small helpers                                                       */
/* ------------------------------------------------------------------ */

export function shq(s) {
	return "'" + replace(`${s ?? ''}`, "'", "'\\''") + "'";
}

export function now() {
	return time();
}

export function iso(ts) {
	let t = gmtime(ts ?? time());
	return sprintf('%04d-%02d-%02dT%02d:%02d:%02dZ',
		t.year, t.mon, t.mday, t.hour, t.min, t.sec);
}

function int_or(v, def) {
	if (v == null || v == '')
		return def;
	let n = int(v);
	return (type(n) == 'int' && n == n) ? n : def;
}

function bool(v, def) {
	if (v == null || v == '')
		return def;
	return (v == '1' || v == 'true' || v == 'on' || v == 'yes' || v == true);
}

export function ensure_dirs() {
	for (let d in [ RUN_DIR, PERSIST_DIR ])
		if (!fs.stat(d))
			fs.mkdir(d, 0o700);
}

export function read_json(path, def) {
	let s = fs.readfile(path);
	if (s == null || s == '')
		return def;
	try { return json(s); } catch (e) { return def; }
}

export function write_json(path, data) {
	let tmp = path + '.tmp';
	if (fs.writefile(tmp, sprintf('%J', data)) == null)
		return false;
	return fs.rename(tmp, path);
}

function with_lock(path, fn) {
	let fh = fs.open(path, 'a');
	if (!fh)
		return fn();
	fh.lock('x');
	let rv;
	try { rv = fn(); }
	catch (e) { fh.lock('u'); fh.close(); die(e); }
	fh.lock('u');
	fh.close();
	return rv;
}

export function random_hex(bytes) {
	let s = fs.readfile('/dev/urandom', bytes);
	let out = '';
	for (let i = 0; i < length(s); i++)
		out += sprintf('%02x', ord(s, i));
	return out;
}

function hex2bin(h) {
	let s = '';
	for (let i = 0; i < length(h); i += 2)
		s += chr(hex(substr(h, i, 2)));
	return s;
}

export function hmac_sha256(key, msg) {
	if (length(key) > 64)
		key = hex2bin(sha256(key));
	while (length(key) < 64)
		key += chr(0);
	let ik = '', ok = '';
	for (let i = 0; i < 64; i++) {
		let b = ord(key, i);
		ik += chr(b ^ 0x36);
		ok += chr(b ^ 0x5c);
	}
	return sha256(ok + hex2bin(sha256(ik + msg)));
}

export function uid_for(sender, ts, text) {
	return substr(sha256(`${sender}|${ts}|${text}`), 0, 16);
}

/* constant time string compare for signatures */
export function safe_equal(a, b) {
	if (type(a) != 'string' || type(b) != 'string' || length(a) != length(b))
		return false;
	let r = 0;
	for (let i = 0; i < length(a); i++)
		r |= ord(a, i) ^ ord(b, i);
	return r == 0;
}

function random_int() {
	let s = fs.readfile('/dev/urandom', 4);
	return (ord(s, 0) << 24 | ord(s, 1) << 16 | ord(s, 2) << 8 | ord(s, 3)) & 0x7fffffff;
}

/* run a shell command, return { code, out, err } */
export function run(cmd) {
	ensure_dirs();
	let errf = sprintf('%s/err.%d', RUN_DIR, random_int());
	let p = fs.popen(`${cmd} 2>${errf}`, 'r');
	if (!p)
		return { code: -1, out: '', err: 'popen failed' };
	let out = p.read('all') ?? '';
	let code = p.close();
	let err = fs.readfile(errf) ?? '';
	fs.unlink(errf);
	return { code, out, err: trim(err) };
}

/* ------------------------------------------------------------------ */
/* configuration                                                       */
/* ------------------------------------------------------------------ */

function one_of(v, allowed, def) {
	return (v != null && index(allowed, v) >= 0) ? v : def;
}

/* "16247, bKash ,Nagad" -> [ '16247', 'bkash', 'nagad' ] */
function sender_list(v) {
	let out = [];
	for (let x in (type(v) == 'array' ? v : split(`${v ?? ''}`, /[,\n]/))) {
		x = lc(trim(x));
		if (x != '')
			push(out, x);
	}
	return out;
}

export function config() {
	let c = cursor();
	let m = c.get_all('smsgate', 'main') ?? {};
	let s = c.get_all('smsgate', 'server') ?? {};
	let t = c.get_all('smsgate', 'telegram') ?? {};
	let f = c.get_all('smsgate', 'forward') ?? {};

	let rules = [], presets = [];
	c.foreach('smsgate', 'rule', (r) => {
		if (!bool(r.enabled, true))
			return;
		push(rules, {
			name: r.name ?? '',
			sender: r.sender ?? '',
			contains: r.contains ?? '',
			action: r.action ?? 'telegram_only',
			reply: r.reply ?? ''
		});
	});
	c.foreach('smsgate', 'preset', (p) => {
		if (p.code)
			push(presets, { name: p.name ?? p.code, code: p.code });
	});

	let chats = t.chat_id ?? [];
	if (type(chats) != 'array')
		chats = [ chats ];

	return {
		enabled: bool(m.enabled, true),
		device: m.device ?? '/dev/ttyUSB1',
		storage: m.storage ?? '',
		/* new SMS: "instant" (modem notice, +CMTI) or "interval" (check every poll_interval s) */
		instant_sms: one_of(m.detect, [ 'instant', 'interval' ], bool(m.instant_sms, true) ? 'instant' : 'interval') == 'instant',
		poll_interval: max(1, int_or(m.poll_interval, 5)),
		/* instant mode: extra check every N seconds in case a notice is missed; 0 = off */
		safety_interval: max(0, int_or(m.safety_interval, 30)),
		urc_device: m.urc_device || '/dev/ttyUSB2',
		ussd_raw: bool(m.ussd_raw, true),
		partial_wait: int_or(m.partial_wait, 300),
		history_size: int_or(m.history_size, 500),
		history_persist: bool(m.history_persist, false),
		server: {
			enabled: bool(s.enabled, false) && !!s.url,
			url: s.url ?? '',
			device_id: s.device_id ?? '',
			secret: s.secret ?? '',
			mode: s.mode ?? 'pull',
			jobs: bool(s.jobs, true),
			instant: bool(s.instant, true),
			pull_interval: max(1, int_or(s.pull_interval, 20)),
			/* long poll: how long the server may hold a check open */
			poll_wait: min(300, max(10, int_or(s.poll_wait, 50))),
			push_port: int_or(s.push_port, 8765),
			insecure: bool(s.insecure, false)
		},
		telegram: {
			enabled: bool(t.enabled, false) && !!t.token,
			token: t.token ?? '',
			chats: filter(chats, (x) => x != null && x != ''),
			notify_errors: bool(t.notify_errors, true),
			/* off: the bot only sends you new SMS and never polls Telegram */
			commands: bool(t.commands, true),
			poll_wait: min(300, max(10, int_or(t.poll_wait, 50))),
			api_base: t.api_base || 'https://api.telegram.org'
		},
		forward: {
			server: one_of(f.server, [ 'all', 'list', 'except', 'none' ], 'all'),
			server_senders: sender_list(f.server_senders),
			/* "others" = messages that are not sent to the server */
			telegram: one_of(f.telegram, [ 'all', 'list', 'except', 'others', 'none' ],
				bool(t.notify_sms, true) ? 'all' : 'none'),
			telegram_senders: sender_list(f.telegram_senders),
			after: one_of(f.after, [ 'delete', 'keep' ], bool(s.delete_on_ok, true) ? 'delete' : 'keep'),
			unmatched: one_of(f.unmatched, [ 'keep', 'delete' ], 'keep')
		},
		rules,
		presets
	};
}

export function set_option(section, option, value) {
	let c = cursor();
	c.set('smsgate', section, option, value);
	c.commit('smsgate');
}

/* ------------------------------------------------------------------ */
/* event log + daemon state                                            */
/* ------------------------------------------------------------------ */

export function event(kind, text, extra) {
	ensure_dirs();
	let path = RUN_DIR + '/events.json';
	with_lock(path + '.lock', () => {
		let list = read_json(path, []);
		push(list, { ts: time(), kind, text, ...(extra ?? {}) });
		if (length(list) > 300)
			list = slice(list, length(list) - 300);
		write_json(path, list);
	});
	system(sprintf('logger -t smsgate %s', shq(`[${kind}] ${text}`)));
}

export function events() {
	return read_json(RUN_DIR + '/events.json', []);
}

export function status_set(fields) {
	ensure_dirs();
	let path = RUN_DIR + '/daemon.json';
	with_lock(path + '.lock', () => {
		let st = read_json(path, {});
		for (let k, v in fields)
			st[k] = v;
		write_json(path, st);
	});
}

export function status_get() {
	return read_json(RUN_DIR + '/daemon.json', {});
}

/* ------------------------------------------------------------------ */
/* history (sent / received / ussd)                            */
/* ------------------------------------------------------------------ */

function hist_path(C) {
	return (C?.history_persist ? PERSIST_DIR : RUN_DIR) + '/history.json';
}

export function hist_add(C, entry) {
	ensure_dirs();
	let path = hist_path(C);
	entry.id ??= random_hex(6);
	entry.ts ??= time();
	with_lock(RUN_DIR + '/history.lock', () => {
		let list = read_json(path, []);
		push(list, entry);
		let maxn = C?.history_size ?? 500;
		if (length(list) > maxn)
			list = slice(list, length(list) - maxn);
		write_json(path, list);
	});
	return entry;
}

export function hist_update(C, match, fields) {
	let path = hist_path(C);
	with_lock(RUN_DIR + '/history.lock', () => {
		let list = read_json(path, []);
		let changed = false;
		for (let e in list) {
			let ok = true;
			for (let k, v in match)
				if (e[k] != v) { ok = false; break; }
			if (ok) {
				for (let k, v in fields)
					e[k] = v;
				changed = true;
			}
		}
		if (changed)
			write_json(path, list);
	});
}

export function hist_list(C) {
	return read_json(hist_path(C), []);
}

export function hist_clear(C) {
	with_lock(RUN_DIR + '/history.lock', () => write_json(hist_path(C), []));
}

/* ------------------------------------------------------------------ */
/* modem access (all serialised through one lock)                      */
/* ------------------------------------------------------------------ */

export function modem(C, args, timeout) {
	let cmd = sprintf('flock %s timeout %d %s -d %s %s',
		MODEM_LOCK, timeout ?? 30, SMS_TOOL, shq(C.device), args);
	return run(cmd);
}

export function valid_number(n) {
	return type(n) == 'string' && match(n, /^\+?[0-9]{3,20}$/) != null;
}

export function valid_ussd(code) {
	return type(code) == 'string' && match(code, /^[0-9*#+]{1,64}$/) != null;
}

function storage_arg(C) {
	return C.storage ? sprintf('-s %s', shq(C.storage)) : '';
}

/* AT passthrough: returns { ok, lines } with the command echo removed */
export function at(C, cmd, timeout) {
	let r = modem(C, sprintf('at %s', shq(cmd)), timeout ?? 10);
	let lines = [];
	for (let l in split(r.out, /\r?\n/)) {
		l = trim(l);
		if (l == '' || l == cmd || l == 'OK')
			continue;
		push(lines, l);
	}
	return { ok: r.code == 0, lines, err: r.err };
}

/*
 * Read all SMS from the modem and merge multipart messages.
 * Returns a list of { uid, sender, ts, text, indexes, parts, total, partial }.
 */
export function sms_list(C) {
	let r = modem(C, sprintf('-j %s -f %s recv', storage_arg(C), shq('%Y-%m-%dT%H:%M:%SZ')), 30);
	if (r.code != 0)
		die(`reading SMS failed: ${r.err || r.out}`);

	let data;
	try { data = json(r.out); }
	catch (e) { die(`cannot parse modem output: ${substr(r.out, 0, 200)}`); }

	let singles = [], groups = {};
	for (let m in (data?.msg ?? [])) {
		if (m.error)
			continue;
		if (m.total > 1) {
			let key = `${m.sender}|${m.reference}|${m.total}`;
			groups[key] ??= { sender: m.sender, total: m.total, parts: {} };
			groups[key].parts[m.part] = m;
		}
		else {
			push(singles, {
				sender: m.sender, ts: m.timestamp, text: m.content,
				indexes: [ m.index ], parts: 1, total: 1, partial: false
			});
		}
	}

	for (let key, g in groups) {
		let text = '', idx = [], ts = null, have = 0;
		for (let i = 1; i <= g.total; i++) {
			let p = g.parts[i];
			if (p) {
				text += p.content;
				push(idx, p.index);
				ts ??= p.timestamp;
				have++;
			}
			else
				text += ' [...] ';
		}
		push(singles, {
			sender: g.sender, ts, text, indexes: idx,
			parts: have, total: g.total, partial: have < g.total
		});
	}

	for (let m in singles)
		m.uid = uid_for(m.sender, m.ts, m.text);

	return sort(singles, (a, b) => (a.ts < b.ts) ? -1 : (a.ts > b.ts) ? 1 : 0);
}

export function sms_delete(C, indexes) {
	let failed = [];
	if (C.storage)
		at(C, sprintf('AT+CPMS="%s"', C.storage));
	for (let i in indexes) {
		let n = int(i);
		if (type(n) != 'int' || n < 0)
			continue;
		let r = modem(C, sprintf('delete %d', n), 15);
		if (r.code != 0 || index(r.out, 'Error') >= 0)
			push(failed, n);
	}
	return { ok: length(failed) == 0, failed };
}

/* count characters the way the modem will encode them */
const GSM_BASIC = '@$\n\r !"#%&\'()*+,-./0123456789:;<=>?ABCDEFGHIJKLMNOPQRSTUVWXYZ_abcdefghijklmnopqrstuvwxyz';
const GSM_EXT = '^{}\\[~]|';

export function sms_parts(text) {
	let ucs2 = false, units = 0, septets = 0;
	for (let i = 0; i < length(text); ) {
		let b = ord(text, i);
		let len = (b < 0x80) ? 1 : (b >= 0xf0) ? 4 : (b >= 0xe0) ? 3 : 2;
		let ch = substr(text, i, len);
		let is_ext = (len == 1 && index(GSM_EXT, ch) >= 0);
		let is_basic = (len == 1 && index(GSM_BASIC, ch) >= 0);
		units += (len == 4) ? 2 : 1;
		if (!is_ext && !is_basic)
			ucs2 = true;
		septets += is_ext ? 2 : 1;
		i += len;
	}
	let n = ucs2 ? units : septets;
	let single = ucs2 ? 70 : 160, multi = ucs2 ? 67 : 153;
	return { ucs2, chars: n, parts: (n <= single) ? 1 : int((n + multi - 1) / multi) };
}

export function sms_send(C, to, text, source) {
	if (!valid_number(to))
		return { ok: false, error: 'invalid phone number' };
	if (type(text) != 'string' || trim(text) == '')
		return { ok: false, error: 'empty message' };
	let info = sms_parts(text);
	if (info.parts > 10)
		return { ok: false, error: 'message too long (more than 10 SMS)' };

	let r = modem(C, sprintf('send %s %s', shq(to), shq(text)), 120);
	let ok = (r.code == 0);
	let entry = hist_add(C, {
		type: 'out', peer: to, text, status: ok ? 'sent' : 'failed',
		error: ok ? null : (r.err || trim(r.out)), source: source ?? 'ui'
	});
	event(ok ? 'sms_out' : 'error',
		ok ? `SMS sent to ${to}` : `SMS to ${to} failed: ${entry.error}`);
	return { ok, id: entry.id, parts: info.parts, error: entry.error, output: trim(r.out) };
}

/* USSD: returns { ok, text, status } where status 1 = reply expected */
function ussd_error(r) {
	let raw = trim(r.err || '');
	if (r.code == 124 || match(raw, /timeout|timed out/i))
		return 'no answer from the network (timed out)';
	if (raw == '' || match(raw, /^error: *[0-9]+$/))
		return `the network rejected the request${raw != '' ? ' (' + raw + ')' : ''}`;
	return raw;
}

/*
 * Instant mode: the modem sends its unsolicited messages (+CMTI for new SMS,
 * +CUSD for USSD replies) to a second port where "smsgated urc" listens.
 */
export function urc_active() {
	let pid = trim(fs.readfile(RUN_DIR + '/urc.pid') ?? '');
	return pid != '' && fs.stat(`/proc/${pid}`) != null;
}

/* "+CUSD: 1,\"text\",15" (text may span lines) -> { status, text, dcs } */
export function parse_cusd(s) {
	let m = match(s, /^\+CUSD: *([0-9]+)(,"(.*)"(, *([0-9]+))?)?/s);
	if (!m)
		return null;
	let text = m[3] ?? '', dcs = (m[5] != null) ? int(m[5]) : 15;
	/* UCS2 replies arrive as hex: decode UTF-16BE to UTF-8 */
	if ((dcs == 72 || (dcs & 0x0c) == 0x08) && match(text, /^([0-9A-Fa-f]{4})+$/)) {
		let out = '';
		for (let i = 0; i < length(text); i += 4) {
			let cp = hex(substr(text, i, 4));
			if (cp >= 0xd800 && cp <= 0xdbff && i + 8 <= length(text)) {
				let lo = hex(substr(text, i + 4, 4));
				if (lo >= 0xdc00 && lo <= 0xdfff) {
					cp = 0x10000 + ((cp - 0xd800) << 10) + (lo - 0xdc00);
					i += 4;
				}
			}
			out += uchr(cp);
		}
		text = out;
	}
	return { status: int(m[1]), text: replace(text, /\r/g, ''), dcs };
}

function ussd_via_urc(C, code) {
	let f = RUN_DIR + '/cusd.json';
	fs.unlink(f);
	let r = at(C, sprintf('AT+CUSD=1,"%s",15', code), 10);
	let err = filter(r.lines, (l) => match(l, /ERROR/));
	if (!r.ok || length(err))
		return { ok: false, status: 0, text: '', error: `the modem rejected the request (${join(' ', err) || r.err || 'no reply'})` };
	for (let t0 = time(); time() - t0 < 30; ) {
		let got = read_json(f, null);
		if (got) {
			fs.unlink(f);
			let ok = got.text != '';
			return {
				ok, status: got.status, text: got.text,
				error: ok ? null : (got.status == 2
					? 'the network ended the session without a reply (USSD may not be available on this network over 4G)'
					: `the network answered with status ${got.status} and no text`)
			};
		}
		sleep(200);
	}
	return { ok: false, status: 0, text: '', error: 'no answer from the network (timed out)' };
}

export function ussd(C, code, source) {
	if (!valid_ussd(code))
		return { ok: false, error: 'invalid USSD code' };

	if (urc_active()) {
		let res = ussd_via_urc(C, code);
		hist_add(C, {
			type: 'ussd', peer: code, text: res.text, status: res.ok ? `cusd${res.status}` : 'failed',
			error: res.error, source: source ?? 'ui'
		});
		return res;
	}

	let r = modem(C, sprintf('-D %s -t 25 ussd %s', C.ussd_raw ? '-R' : '', shq(code)), 35);
	let st = 0, text = [];
	for (let l in split(r.out, /\r?\n/)) {
		let m = match(l, /^debug: \+CUSD: *([0-9])/);
		if (m) {
			st = int(m[1]);
			continue;
		}
		if (index(l, 'debug:') == 0 || trim(l) == '')
			continue;
		push(text, l);
	}
	/* "+CUSD: 2" without text: the network closed the session without answering */
	let ok = (length(text) > 0) && (r.code == 0 || st == 2);
	let res = {
		ok,
		status: st,
		text: join('\n', text),
		error: ok ? null : (st == 2 && !length(text))
			? 'the network ended the session without a reply (USSD may not be available on this network over 4G)'
			: ussd_error(r)
	};
	hist_add(C, {
		type: 'ussd', peer: code, text: res.text, status: ok ? `cusd${st}` : 'failed',
		error: res.error, source: source ?? 'ui'
	});
	return res;
}

export function ussd_cancel(C) {
	let r = at(C, 'AT+CUSD=2');
	return { ok: r.ok };
}

/* ------------------------------------------------------------------ */
/* modem status                                                        */
/* ------------------------------------------------------------------ */

export function modem_status(C) {
	let res = {
		ok: false, sim: null, operator: null, tech: null, band: null,
		rssi: null, dbm: null, quality: null, registered: null,
		storage: null, storage_used: null, storage_total: null
	};

	let r = at(C, 'AT+CPIN?;+CSQ;+COPS?;+CREG?;+QNWINFO', 10);
	res.ok = r.ok;
	for (let l in r.lines) {
		let m;
		if ((m = match(l, /^\+CPIN: *(.+)$/)))
			res.sim = trim(m[1]);
		else if ((m = match(l, /^\+CSQ: *([0-9]+),/))) {
			let v = int(m[1]);
			if (v != 99) {
				res.rssi = v;
				res.dbm = -113 + 2 * v;
				res.quality = min(100, int(v * 100 / 31));
			}
		}
		else if ((m = match(l, /^\+COPS: *[0-9],[0-9],"([^"]*)"(,([0-9]+))?/))) {
			res.operator = m[1];
			let act = { '0': '2G', '2': '3G', '3': '2G', '4': '3G', '5': '3G', '6': '3G', '7': '4G', '13': '5G' };
			if (m[3] != null) res.tech = act[m[3]] ?? null;
		}
		else if ((m = match(l, /^\+CREG: *[0-9],([0-9])/))) {
			let s = int(m[1]);
			res.registered = (s == 1 || s == 5);
			res.roaming = (s == 5);
		}
		else if ((m = match(l, /^\+QNWINFO: *"([^"]*)","([^"]*)","([^"]*)"/))) {
			if (m[1] != 'No Service')
				res.tech_detail = m[1];
			res.band = m[3];
		}
	}

	let s = modem(C, sprintf('%s status', storage_arg(C)), 10);
	let m = match(s.out, /Storage type: *([A-Z]+), *used: *([0-9]+), *total: *([0-9]+)/);
	if (m) {
		res.storage = m[1];
		res.storage_used = int(m[2]);
		res.storage_total = int(m[3]);
	}
	return res;
}

/* ------------------------------------------------------------------ */
/* rules                                                               */
/* ------------------------------------------------------------------ */

function glob_match(pattern, value) {
	if (pattern == '' || pattern == null)
		return true;
	let re = '^' + replace(replace(pattern, /[.+?^${}()|[\]\\]/g, (m) => '\\' + m), '*', '.*') + '$';
	try { return match(lc(value ?? ''), regexp(lc(re))) != null; }
	catch (e) { return false; }
}

/* digits only, last 10 kept, so +8801711000001, 8801711000001 and 01711000001 match */
function num_key(v) {
	let d = replace(`${v}`, /[^0-9]/g, '');
	return length(d) >= 10 ? substr(d, length(d) - 10) : null;
}

export function sender_matches(list, sender) {
	let s = lc(trim(`${sender ?? ''}`)), sk = num_key(s);
	for (let p in list) {
		if (index(p, '*') >= 0) {
			if (glob_match(p, s))
				return true;
		}
		else if (p == s || (sk != null && match(p, /^\+?[0-9 -]+$/) && num_key(p) == sk))
			return true;
	}
	return false;
}

function pick(mode, list, sender) {
	switch (mode) {
	case 'all':    return true;
	case 'list':   return sender_matches(list, sender);
	case 'except': return !sender_matches(list, sender);
	default:       return false;
	}
}

/*
 * Decide what to do with an incoming message.
 * First the Forwarding settings choose the destinations, then the rules can
 * change that:
 *   ignore        - do nothing (keep on modem, no forwarding)
 *   delete        - delete from the modem without forwarding
 *   server_only   - forward to the server only
 *   telegram_only - send to Telegram only
 *   keep          - forward as usual but never delete from the modem
 *   autoreply     - forward as usual and answer with rule.reply
 */
export function apply_rules(C, msg) {
	let F = C.forward;
	let server = pick(F.server, F.server_senders, msg.sender);
	let telegram = (F.telegram == 'others') ? !server : pick(F.telegram, F.telegram_senders, msg.sender);
	let d = { server, telegram, delete: false, keep: false, replies: [], matched: [] };
	for (let r in C.rules) {
		if (!glob_match(r.sender, msg.sender))
			continue;
		if (r.contains != '' && index(lc(msg.text ?? ''), lc(r.contains)) < 0)
			continue;
		push(d.matched, r.name || r.action);
		switch (r.action) {
		case 'ignore':        d.server = false; d.telegram = false; d.keep = true; break;
		case 'delete':        d.server = false; d.telegram = false; d.delete = true; break;
		case 'server_only':   d.server = true; d.telegram = false; break;
		case 'telegram_only': d.server = false; d.telegram = true; break;
		case 'keep':          d.keep = true; break;
		case 'autoreply':     if (r.reply) push(d.replies, r.reply); break;
		}
	}
	return d;
}

export const RUN = RUN_DIR;
export const PERSIST = PERSIST_DIR;
