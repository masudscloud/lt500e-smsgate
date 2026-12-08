// SMS Gateway for OpenWrt - communication with the user's server
// Copyright (C) 2026 Masud Rana
// SPDX-License-Identifier: GPL-2.0-only
//
// Every request is a JSON POST signed with HMAC-SHA256:
//   X-Device-Id: <device id>
//   X-Timestamp: <unix time>
//   X-Signature: hex(hmac_sha256(secret, timestamp + "\n" + body))

'use strict';

import * as fs from 'fs';
import * as sg from 'smsgate.common';

const CURL = getenv('SMSGATE_CURL') ?? 'curl';

export function sign(secret, ts, body) {
	return sg.hmac_sha256(secret, `${ts}\n${body}`);
}

export function post(C, payload, timeout) {
	let S = C.server;
	if (!S.url)
		return { ok: false, error: 'server URL not set' };
	if (!S.secret || !S.device_id)
		return { ok: false, error: 'device id / secret not set' };

	sg.ensure_dirs();
	payload.device = { id: S.device_id, version: sg.VERSION };
	let body = sprintf('%J', payload);
	let ts = time();
	let sig = sign(S.secret, ts, body);
	let file = sprintf('%s/req.%s.json', sg.RUN, sg.random_hex(4));
	fs.writefile(file, body);

	let cmd = sprintf("%s -sS -m %d %s -X POST " +
		"-H 'Content-Type: application/json' -H %s -H %s -H %s " +
		"--data-binary @%s -w '\\n%%{http_code}' %s",
		CURL, timeout ?? 30, S.insecure ? '-k' : '',
		sg.shq('X-Device-Id: ' + S.device_id),
		sg.shq('X-Timestamp: ' + ts),
		sg.shq('X-Signature: ' + sig),
		sg.shq(file), sg.shq(S.url));
	let r = sg.run(cmd);
	fs.unlink(file);

	let out = rtrim(r.out);
	let nl = rindex(out, '\n');
	let code = int(nl >= 0 ? substr(out, nl + 1) : out);
	let text = nl >= 0 ? substr(out, 0, nl) : '';

	if (r.code != 0)
		return { ok: false, http: code, error: r.err || `curl exit ${r.code}` };

	let data;
	try { data = json(text); }
	catch (e) { return { ok: false, http: code, error: `bad server reply (HTTP ${code}): ${substr(text, 0, 120)}` }; }

	if (code != 200 || !data?.ok)
		return { ok: false, http: code, data, error: data?.error ?? `HTTP ${code}` };

	return { ok: true, http: code, data };
}

function note(ok, error) {
	if (ok)
		sg.status_set({ server_ok_at: time(), server_error: null });
	else
		sg.status_set({ server_error: error, server_error_at: time() });
}

/* send received messages; returns the list of uids the server stored */
export function inbound(C, msgs) {
	let list = [];
	for (let m in msgs)
		push(list, {
			uid: m.uid, sender: m.sender, text: m.text, timestamp: m.ts,
			parts: m.parts, total: m.total, partial: m.partial
		});
	let r = post(C, { action: 'inbound', messages: list });
	note(r.ok, r.error);
	return { ok: r.ok, error: r.error, stored: r.data?.stored ?? [] };
}

/* wait > 0: the server holds the request open until a job arrives (long polling) */
export function poll(C, status, wait, results) {
	let r = post(C, { action: 'poll', status, wait: wait ?? 0, results: results ?? [] }, (wait ?? 0) + 20);
	note(r.ok, r.error);
	return { ok: r.ok, error: r.error, jobs: r.data?.jobs ?? [] };
}

export function results(C, list) {
	let r = post(C, { action: 'result', results: list });
	note(r.ok, r.error);
	return r;
}

export function send_events(C, list) {
	let r = post(C, { action: 'event', events: list });
	note(r.ok, r.error);
	return r;
}

export function test(C) {
	return post(C, { action: 'ping' });
}

/* "still here" message with the modem status, for when no job polling runs */
export function heartbeat(C, status) {
	let r = post(C, { action: 'ping', status }, 20);
	note(r.ok, r.error);
	return r;
}

/* run one job from the server; returns a result record */
export function run_job(C, job) {
	let res;
	switch (job?.type) {
	case 'sms':
		res = sg.sms_send(C, job.to, job.text, 'server');
		return { id: job.id, ok: res.ok, error: res.error };
	case 'ussd':
		res = sg.ussd(C, job.code, 'server');
		return { id: job.id, ok: res.ok, error: res.error, response: res.text, session: res.status };
	case 'ussd_cancel':
		res = sg.ussd_cancel(C);
		return { id: job.id, ok: res.ok };
	case 'delete':
		res = sg.sms_delete(C, job.indexes ?? []);
		return { id: job.id, ok: res.ok };
	default:
		return { id: job?.id, ok: false, error: `unknown job type ${job?.type}` };
	}
}
