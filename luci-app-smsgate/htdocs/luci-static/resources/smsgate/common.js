'use strict';
'require baseclass';
'require rpc';
'require ui';
'require dom';

// SMS Gateway for OpenWrt - shared LuCI helpers
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only

/* modem operations (USSD in particular) can take up to ~35 s */
if ((L.env.rpctimeout ?? 20) < 60)
	L.env.rpctimeout = 60;

const api = {
	status:        rpc.declare({ object: 'smsgate', method: 'status' }),
	list:          rpc.declare({ object: 'smsgate', method: 'list' }),
	send:          rpc.declare({ object: 'smsgate', method: 'send', params: [ 'to', 'text' ] }),
	remove:        rpc.declare({ object: 'smsgate', method: 'delete', params: [ 'uids', 'ids', 'forget' ] }),
	ussd:          rpc.declare({ object: 'smsgate', method: 'ussd', params: [ 'code' ] }),
	ussdCancel:    rpc.declare({ object: 'smsgate', method: 'ussd_cancel' }),
	dial:          rpc.declare({ object: 'smsgate', method: 'dial', params: [ 'number', 'seconds' ] }),
	hangup:        rpc.declare({ object: 'smsgate', method: 'hangup' }),
	calls:         rpc.declare({ object: 'smsgate', method: 'calls' }),
	at:            rpc.declare({ object: 'smsgate', method: 'at', params: [ 'cmd' ] }),
	testServer:    rpc.declare({ object: 'smsgate', method: 'test_server' }),
	testTelegram:  rpc.declare({ object: 'smsgate', method: 'test_telegram' }),
	events:        rpc.declare({ object: 'smsgate', method: 'events' }),
	historyClear:  rpc.declare({ object: 'smsgate', method: 'history_clear' }),
	eventsClear:   rpc.declare({ object: 'smsgate', method: 'events_clear' })
};

const CSS = `
.sg-wrap{--sg-accent:#2f7de1;--sg-ok:#1f9d55;--sg-warn:#d97706;--sg-err:#d64545;--sg-line:rgba(127,127,127,.25);--sg-soft:rgba(127,127,127,.08);--sg-in:rgba(127,127,127,.13);--sg-out:#2f7de1;--sg-radius:12px}
.sg-wrap *{box-sizing:border-box}
.sg-bar{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px}
.sg-chip{display:inline-flex;align-items:center;gap:6px;padding:6px 11px;border:1px solid var(--sg-line);border-radius:999px;font-size:13px;line-height:1.2;background:var(--sg-soft);white-space:nowrap}
.sg-chip b{font-weight:600}
.sg-dot{width:8px;height:8px;border-radius:50%;background:#999;flex:none}
.sg-dot.ok{background:var(--sg-ok)}.sg-dot.warn{background:var(--sg-warn)}.sg-dot.err{background:var(--sg-err)}
.sg-bars{display:inline-flex;align-items:flex-end;gap:2px;height:13px}
.sg-bars i{display:block;width:4px;background:var(--sg-line);border-radius:1px}
.sg-bars i.on{background:currentColor}
.sg-gauge{display:inline-block;width:46px;height:6px;border-radius:3px;background:var(--sg-line);overflow:hidden;vertical-align:middle}
.sg-gauge>span{display:block;height:100%;background:var(--sg-ok)}
.sg-gauge.full>span{background:var(--sg-err)}.sg-gauge.high>span{background:var(--sg-warn)}
.sg-card{border:1px solid var(--sg-line);border-radius:var(--sg-radius);padding:14px;margin-bottom:14px}
.sg-card h4{margin:0 0 10px;font-size:15px}
.sg-muted{opacity:.65}.sg-tiny{font-size:12px}
.sg-row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.sg-grow{flex:1 1 auto;min-width:0}
.sg-btn-row{display:flex;gap:6px;flex-wrap:wrap}
.sg-empty{padding:40px 10px;text-align:center;opacity:.6}
.sg-empty .sg-big{font-size:34px;line-height:1.3;display:block;margin-bottom:8px}
.sg-badge{display:inline-block;min-width:18px;padding:1px 6px;border-radius:9px;font-size:11px;font-weight:600;text-align:center;background:var(--sg-accent);color:#fff}
.sg-tag{display:inline-block;padding:1px 7px;border-radius:6px;font-size:11px;background:var(--sg-soft);border:1px solid var(--sg-line);margin-right:4px}
.sg-tag.ok{color:var(--sg-ok);border-color:var(--sg-ok)}.sg-tag.err{color:var(--sg-err);border-color:var(--sg-err)}.sg-tag.warn{color:var(--sg-warn);border-color:var(--sg-warn)}
/* messages */
.sg-msg{display:grid;grid-template-columns:300px 1fr;border:1px solid var(--sg-line);border-radius:var(--sg-radius);overflow:hidden;min-height:520px}
.sg-side{border-right:1px solid var(--sg-line);display:flex;flex-direction:column;min-width:0}
.sg-side-head{padding:10px;border-bottom:1px solid var(--sg-line);display:flex;gap:6px}
.sg-side-head input{flex:1;min-width:0}
.sg-threads{overflow-y:auto;flex:1;max-height:640px}
.sg-thread{display:flex;gap:10px;padding:10px 12px;cursor:pointer;border-bottom:1px solid var(--sg-line);align-items:center}
.sg-thread:hover{background:var(--sg-soft)}
.sg-thread.active{background:var(--sg-in)}
.sg-avatar{width:38px;height:38px;border-radius:50%;flex:none;display:flex;align-items:center;justify-content:center;font-weight:700;color:#fff;font-size:15px}
.sg-tmeta{min-width:0;flex:1}
.sg-tname{display:flex;justify-content:space-between;gap:6px;font-weight:600}
.sg-tname span:last-child{font-weight:400;font-size:11px;opacity:.6;white-space:nowrap}
.sg-tprev{font-size:12px;opacity:.7;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sg-conv{display:flex;flex-direction:column;min-width:0}
.sg-conv-head{padding:10px 14px;border-bottom:1px solid var(--sg-line);display:flex;align-items:center;gap:10px}
.sg-conv-head .sg-title{font-weight:600;font-size:15px}
.sg-bubbles{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:6px;max-height:520px;min-height:300px}
.sg-day{align-self:center;font-size:11px;opacity:.6;margin:8px 0 2px}
.sg-b{max-width:78%;padding:8px 12px;border-radius:16px;white-space:pre-wrap;word-wrap:break-word;position:relative;font-size:14px;line-height:1.4}
.sg-b.in{align-self:flex-start;background:var(--sg-in);border-bottom-left-radius:4px}
.sg-b.out{align-self:flex-end;background:var(--sg-out);color:#fff;border-bottom-right-radius:4px}
.sg-b.failed{background:var(--sg-err)}
.sg-b .sg-bmeta{display:flex;gap:6px;justify-content:flex-end;align-items:center;font-size:10.5px;opacity:.75;margin-top:3px}
.sg-b .sg-x{cursor:pointer;opacity:0;transition:opacity .15s;border:0;background:none;color:inherit;padding:0 2px;font-size:12px}
.sg-b:hover .sg-x{opacity:.9}
.sg-compose{border-top:1px solid var(--sg-line);padding:10px;display:flex;flex-direction:column;gap:6px}
.sg-compose .sg-to{display:flex;gap:6px}
.sg-compose textarea{width:100%;min-height:58px;resize:vertical;border-radius:10px;padding:8px 10px;font:inherit;font-size:14px}
.sg-compose-foot{display:flex;justify-content:space-between;align-items:center;gap:8px}
.sg-counter{font-size:12px;opacity:.7}
.sg-counter.warn{color:var(--sg-warn);opacity:1}
.sg-back{display:none}
@media (max-width:760px){.sg-msg{grid-template-columns:1fr}.sg-msg.show-conv .sg-side{display:none}.sg-msg:not(.show-conv) .sg-conv{display:none}.sg-back{display:inline-block}.sg-side{border-right:0}}
/* ussd */
.sg-ussd{display:grid;grid-template-columns:1fr 280px;gap:14px}
@media (max-width:860px){.sg-ussd{grid-template-columns:1fr}}
.sg-screen{border-radius:var(--sg-radius);background:#0f1720;color:#d7e3ee;padding:14px;min-height:260px;max-height:460px;overflow-y:auto;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13.5px;line-height:1.5}
.sg-screen .q{color:#7cc4ff}.sg-screen .a{white-space:pre-wrap;color:#e8f1f8;margin:2px 0 12px}.sg-screen .e{color:#ff8d8d;margin:2px 0 12px}
.sg-screen .h{opacity:.55;font-size:12px}
.sg-keypad{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-top:8px}
.sg-keypad button{padding:10px 0;font-size:16px}
.sg-chips{display:flex;flex-wrap:wrap;gap:6px}
.sg-chips button{border-radius:999px!important}
.sg-spin{display:inline-block;width:12px;height:12px;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;animation:sg-spin .8s linear infinite;vertical-align:-1px}
@keyframes sg-spin{to{transform:rotate(360deg)}}
/* tables / lists */
.sg-list{border:1px solid var(--sg-line);border-radius:var(--sg-radius);overflow:hidden}
.sg-li{display:flex;gap:10px;align-items:center;padding:9px 12px;border-bottom:1px solid var(--sg-line)}
.sg-li:last-child{border-bottom:0}
.sg-ico{width:30px;height:30px;border-radius:50%;display:flex;align-items:center;justify-content:center;flex:none;background:var(--sg-soft);font-size:15px}
.sg-term{width:100%;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12.5px;min-height:120px;white-space:pre-wrap;background:#0f1720;color:#d7e3ee;border-radius:8px;padding:10px;max-height:300px;overflow:auto}
`;

let cssDone = false;

function injectCSS() {
	if (cssDone)
		return;
	cssDone = true;
	document.head.appendChild(E('style', { 'id': 'smsgate-css' }, CSS));
}

/* ---------- formatting ---------- */

function pad(n) { return (n < 10 ? '0' : '') + n; }

/* modem timestamps come without a real time zone: show them as written */
function parseSmsTs(s) {
	const m = String(s ?? '').match(/^(\d{4})-(\d\d)-(\d\d)[T ](\d\d):(\d\d)(?::(\d\d))?/);
	if (!m)
		return null;
	return new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] ?? 0));
}

function toDate(v) {
	if (v instanceof Date)
		return v;
	if (typeof v == 'number')
		return new Date(v * 1000);
	return parseSmsTs(v);
}

function sameDay(a, b) {
	return a.getFullYear() == b.getFullYear() && a.getMonth() == b.getMonth() && a.getDate() == b.getDate();
}

function fmtTime(v) {
	const d = toDate(v);
	if (!d || isNaN(d))
		return '';
	return pad(d.getHours()) + ':' + pad(d.getMinutes());
}

function fmtDay(v) {
	const d = toDate(v);
	if (!d || isNaN(d))
		return '';
	const now = new Date(), y = new Date(now.getTime() - 86400000);
	if (sameDay(d, now))
		return _('Today');
	if (sameDay(d, y))
		return _('Yesterday');
	return d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: d.getFullYear() == now.getFullYear() ? undefined : 'numeric' });
}

function fmtShort(v) {
	const d = toDate(v);
	if (!d || isNaN(d))
		return '';
	return sameDay(d, new Date()) ? fmtTime(d) : fmtDay(d);
}

function ago(epoch) {
	if (!epoch)
		return _('never');
	const s = Math.max(0, Math.floor(Date.now() / 1000) - epoch);
	if (s < 60) return _('just now');
	if (s < 3600) return _('%d min ago').format(Math.floor(s / 60));
	if (s < 86400) return _('%d h ago').format(Math.floor(s / 3600));
	return _('%d days ago').format(Math.floor(s / 86400));
}

const COLORS = [ '#2f7de1', '#16a085', '#8e44ad', '#d35400', '#c0392b', '#2c3e50', '#27ae60', '#e67e22', '#7f8c8d', '#1abc9c' ];

function avatar(name) {
	let h = 0;
	for (const c of String(name))
		h = (h * 31 + c.codePointAt(0)) >>> 0;
	const label = /^[+0-9]/.test(name) ? '#' : String(name).trim().charAt(0).toUpperCase() || '?';
	return E('div', { 'class': 'sg-avatar', 'style': 'background:' + COLORS[h % COLORS.length] }, label);
}

/* ---------- SMS length ---------- */

const GSM = '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
const GSM_EXT = '^{}\\[~]|€\f';

function smsInfo(text) {
	let gsm = true, septets = 0, chars = 0;
	for (const ch of text) {
		chars++;
		if (GSM.indexOf(ch) >= 0)
			septets++;
		else if (GSM_EXT.indexOf(ch) >= 0)
			septets += 2;
		else
			gsm = false;
	}
	if (gsm) {
		const parts = septets <= 160 ? 1 : Math.ceil(septets / 153);
		const per = parts == 1 ? 160 : 153;
		return { enc: 'GSM-7', parts: Math.max(parts, 1), left: parts * per - septets, used: septets };
	}
	let units = 0;
	for (const ch of text)
		units += ch.codePointAt(0) > 0xffff ? 2 : 1;
	const parts = units <= 70 ? 1 : Math.ceil(units / 67);
	const per = parts == 1 ? 70 : 67;
	return { enc: 'Unicode', parts: Math.max(parts, 1), left: parts * per - units, used: units };
}

function counter(textarea) {
	const el = E('span', { 'class': 'sg-counter' });
	const upd = () => {
		const v = textarea.value;
		if (!v.length) {
			el.textContent = _('Empty');
			el.classList.remove('warn');
			return;
		}
		const i = smsInfo(v);
		el.textContent = _('%d left · %d SMS · %s').format(i.left, i.parts, i.enc);
		el.classList.toggle('warn', i.parts > 3);
		if (i.parts > 10)
			el.textContent = _('Too long: %d SMS (maximum 10)').format(i.parts);
	};
	textarea.addEventListener('input', upd);
	upd();
	el.update = upd;
	return el;
}

/* ---------- numbers / codes ---------- */

function normNumber(s) {
	return String(s ?? '').replace(/[\s\-().]/g, '');
}

function validNumber(s) {
	return /^\+?[0-9]{3,20}$/.test(normNumber(s));
}

function validUssd(s) {
	return /^[0-9*#+]{1,64}$/.test(String(s ?? '').trim());
}

/* ---------- feedback ---------- */

function errText(e) {
	const s = String(e?.message ?? e ?? '');
	if (/Object not found/i.test(s) || /Method not found/i.test(s))
		return _('The SMS gateway backend is not loaded. Run "service rpcd restart" or reboot the router.');
	if (/timeout/i.test(s))
		return _('The modem did not answer in time.');
	if (/Permission denied|Access denied/i.test(s))
		return _('Access denied - log in again.');
	return s || _('Unknown error');
}

function toast(msg, kind) {
	const n = ui.addTimeLimitedNotification ?
		ui.addTimeLimitedNotification(null, E('p', {}, msg), kind == 'error' ? 8000 : 4000, kind == 'error' ? 'error' : 'info') :
		ui.addNotification(null, E('p', {}, msg), kind == 'error' ? 'error' : 'info');
	return n;
}

function busy(btn, on, label) {
	if (!btn)
		return;
	if (on) {
		btn.dataset.label = btn.dataset.label ?? btn.innerHTML;
		btn.disabled = true;
		dom.content(btn, [ E('span', { 'class': 'sg-spin' }), ' ', label ?? btn.textContent ]);
	}
	else {
		btn.disabled = false;
		if (btn.dataset.label != null) {
			btn.innerHTML = btn.dataset.label;
			delete btn.dataset.label;
		}
	}
}

/* ---------- status header ---------- */

function bars(q) {
	const n = q == null ? 0 : q >= 75 ? 4 : q >= 50 ? 3 : q >= 25 ? 2 : q > 0 ? 1 : 0;
	return E('span', { 'class': 'sg-bars' }, [ 4, 7, 10, 13 ].map((h, i) =>
		E('i', { 'class': i < n ? 'on' : '', 'style': 'height:' + h + 'px' })));
}

function chip(dot, label, value, title) {
	return E('span', { 'class': 'sg-chip', 'title': title ?? '' }, [
		dot ? E('span', { 'class': 'sg-dot ' + dot }) : '',
		label ? E('span', { 'class': 'sg-muted' }, label) : '',
		value
	]);
}

function statusBar(st) {
	const m = st?.modem ?? {}, d = st?.daemon ?? {};
	const out = [];

	if (!m.ok) {
		out.push(chip('err', _('Modem'), E('b', {}, _('not responding')), d.modem_error ?? ''));
	}
	else {
		const simOk = m.sim == 'READY';
		out.push(chip(simOk ? 'ok' : 'err', _('SIM'), E('b', {}, simOk ? _('ready') : (m.sim ?? '?'))));
		out.push(chip(m.registered ? 'ok' : 'warn', null, E('b', {},
			(m.operator || _('No network')) + (m.tech ? ' · ' + m.tech : '') + (m.roaming ? ' · ' + _('roaming') : '')),
			m.band ?? ''));
		out.push(chip(null, bars(m.quality), E('b', {}, m.dbm != null ? m.dbm + ' dBm' : _('no signal')), m.band ?? ''));
	}

	if (m.storage_total) {
		const pct = Math.round(100 * m.storage_used / m.storage_total);
		out.push(chip(null, _('SIM storage'), E('span', {}, [
			E('span', { 'class': 'sg-gauge' + (pct >= 95 ? ' full' : pct >= 75 ? ' high' : '') }, E('span', { 'style': 'width:' + pct + '%' })),
			' ', E('b', {}, m.storage_used + '/' + m.storage_total)
		])));
	}

	if (st?.server?.enabled) {
		const bad = d.server_error && (d.server_error_at ?? 0) >= (d.server_ok_at ?? 0);
		out.push(chip(bad ? 'err' : (d.server_ok_at ? 'ok' : 'warn'), _('Server'),
			E('b', {}, bad ? _('error') : (d.server_ok_at ? ago(d.server_ok_at) : _('waiting'))), bad ? d.server_error : ''));
	}
	if (st?.telegram?.enabled) {
		const bad = d.telegram_error && (d.telegram_error_at ?? 0) >= (d.telegram_ok_at ?? 0);
		out.push(chip(bad ? 'err' : (d.telegram_ok_at ? 'ok' : 'warn'), 'Telegram',
			E('b', {}, bad ? _('error') : (d.telegram_ok_at ? _('online') : _('waiting'))), bad ? d.telegram_error : ''));
	}

	return E('div', { 'class': 'sg-bar' }, out);
}

return baseclass.extend({
	api: api,
	injectCSS: injectCSS,
	parseSmsTs: parseSmsTs,
	toDate: toDate,
	fmtTime: fmtTime,
	fmtDay: fmtDay,
	fmtShort: fmtShort,
	sameDay: sameDay,
	ago: ago,
	avatar: avatar,
	smsInfo: smsInfo,
	counter: counter,
	normNumber: normNumber,
	validNumber: validNumber,
	validUssd: validUssd,
	errText: errText,
	toast: toast,
	busy: busy,
	statusBar: statusBar,

	/* wraps an rpc promise: shows errors, returns null on failure */
	run: function(promise, okMsg) {
		return Promise.resolve(promise).then(function(r) {
			if (r && r.ok === false) {
				toast(r.error || _('Operation failed'), 'error');
				return null;
			}
			if (okMsg)
				toast(okMsg);
			return r ?? {};
		}).catch(function(e) {
			toast(errText(e), 'error');
			return null;
		});
	}
});
