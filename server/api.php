<?php
/*
 * SMS Gateway server - API
 * Copyright (C) 2026 Masud Rana
 * SPDX-License-Identifier: GPL-2.0-only
 *
 * 1) Device API  (HMAC signed: X-Device-Id, X-Timestamp, X-Signature)
 *    actions: ping, inbound, poll, result, event - see docs/device-api.md
 *
 * 2) App API     (Authorization: Bearer <api key>)
 *    actions: send, ussd, job, messages, devices
 */

declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

try {
	if (isset($_SERVER['HTTP_X_DEVICE_ID']))
		router_api();
	else
		app_api();
} catch (Throwable $e) {
	error_log('smsgate: ' . $e->getMessage());
	json_out(500, ['ok' => false, 'error' => 'server error']);
}

/* ================================================================== */
/* Router API                                                          */
/* ================================================================== */

function router_api(): void
{
	if ($_SERVER['REQUEST_METHOD'] !== 'POST')
		json_out(405, ['ok' => false, 'error' => 'POST only']);

	$body = (string)file_get_contents('php://input');
	if (strlen($body) > 1048576)
		json_out(413, ['ok' => false, 'error' => 'body too large']);

	$id = (string)($_SERVER['HTTP_X_DEVICE_ID'] ?? '');
	$ts = (int)($_SERVER['HTTP_X_TIMESTAMP'] ?? 0);
	$sig = strtolower((string)($_SERVER['HTTP_X_SIGNATURE'] ?? ''));

	$dev = device_get($id);
	if (!$dev) {
		log_event($id, 'unknown_device', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
		json_out(401, ['ok' => false, 'error' => 'unknown device - add it in the dashboard']);
	}
	$skew = (int)(sg_config()['max_clock_skew'] ?? 300);
	if (abs(time() - $ts) > $skew)
		json_out(401, ['ok' => false, 'error' => 'timestamp out of range - check the router clock']);
	if (!hash_equals(hash_hmac('sha256', $ts . "\n" . $body, $dev['secret']), $sig))
		json_out(401, ['ok' => false, 'error' => 'bad signature - check the secret']);

	$req = json_decode($body, true);
	if (!is_array($req))
		json_out(400, ['ok' => false, 'error' => 'invalid JSON']);

	db()->prepare('UPDATE sg_devices SET last_seen = ?, last_ip = ?, version = ? WHERE id = ?')
		->execute([now_utc(), $_SERVER['REMOTE_ADDR'] ?? null, $req['device']['version'] ?? null, $id]);

	// any request may carry the device status (signal, operator, storage...)
	if (isset($req['status']) && is_array($req['status']) && ($req['action'] ?? '') !== 'poll')
		db()->prepare('UPDATE sg_devices SET status_json = ? WHERE id = ?')
			->execute([json_encode($req['status'], JSON_UNESCAPED_UNICODE), $id]);

	switch ($req['action'] ?? '') {
	case 'ping':
		json_out(200, ['ok' => true, 'server_time' => time(), 'version' => SG_VERSION]);

	case 'inbound':
		json_out(200, ['ok' => true, 'stored' => router_inbound($dev, $req['messages'] ?? [])]);

	case 'poll':
		// results the router could not deliver earlier ride along with the poll
		router_results($id, $req['results'] ?? []);
		json_out(200, ['ok' => true, 'jobs' => router_poll($dev, $req['status'] ?? null, (int)($req['wait'] ?? 0))]);

	case 'result':
		router_results($id, $req['results'] ?? []);
		json_out(200, ['ok' => true]);

	case 'event':
		foreach (($req['events'] ?? []) as $e)
			log_event($id, (string)($e['type'] ?? 'event'), $e);
		json_out(200, ['ok' => true]);
	}
	json_out(400, ['ok' => false, 'error' => 'unknown action']);
}

function router_inbound(array $dev, array $messages): array
{
	$stored = [];
	$ins = db()->prepare(insert_ignore() . ' INTO sg_messages
		(device_id, uid, sender, body, sms_time, received_at, parts, total, partial)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
	foreach ($messages as $m) {
		$uid = (string)($m['uid'] ?? '');
		if (!preg_match('/^[a-f0-9]{8,32}$/', $uid))
			continue;
		$ins->execute([
			$dev['id'], $uid,
			mb_substr((string)($m['sender'] ?? ''), 0, 64),
			(string)($m['text'] ?? ''),
			isset($m['timestamp']) ? mb_substr((string)$m['timestamp'], 0, 32) : null,
			now_utc(),
			(int)($m['parts'] ?? 1), (int)($m['total'] ?? 1), empty($m['partial']) ? 0 : 1,
		]);
		$new = $ins->rowCount() > 0;
		$stored[] = $uid;   // stored now or already before: either way it is safe to delete
		if ($new) {
			$id = last_id();
			webhook_send([
				'id' => $id, 'device' => $dev['id'], 'uid' => $uid,
				'sender' => $m['sender'] ?? '', 'text' => $m['text'] ?? '',
				'sms_time' => $m['timestamp'] ?? null, 'partial' => !empty($m['partial']),
			]);
		}
	}
	return $stored;
}

/*
 * Hand queued jobs to the router. With $wait > 0 (long polling) the request
 * stays open until a job is queued or the wait runs out, so jobs reach the
 * router within about half a second without it polling every second.
 */
function router_results(string $id, $results): void
{
	foreach ((is_array($results) ? $results : []) as $r) {
		if (!isset($r['id']))
			continue;
		$job = job_get((int)$r['id']);
		if (!$job || $job['device_id'] !== $id || in_array($job['status'], ['done', 'failed'], true))
			continue;
		$result = $job['type'] === 'ussd'
			? ['text' => $r['response'] ?? '', 'session' => (int)($r['session'] ?? 0)] : null;
		job_finish($id, (int)$r['id'], !empty($r['ok']), $r['error'] ?? null, $result);
	}
}

function router_poll(array $dev, $status, int $wait = 0): array
{
	$wait = max(0, min(300, $wait));
	// stay inside PHP's own time limit when it is set
	$limit = (int)ini_get('max_execution_time');
	if ($limit > 0)
		$wait = min($wait, max(0, $limit - 10));
	if ($wait > 0) {
		@set_time_limit($wait + 20);
		ignore_user_abort(false);
	}
	$pdo = db();
	if (is_array($status))
		$pdo->prepare('UPDATE sg_devices SET status_json = ? WHERE id = ?')
			->execute([json_encode($status, JSON_UNESCAPED_UNICODE), $dev['id']]);

	// The router runs the jobs of one poll and reports them (here or via
	// "result") before it polls again, so anything still handed out from an
	// earlier poll was lost - e.g. the router restarted during a long poll.
	$pdo->prepare("UPDATE sg_jobs SET status = 'queued', picked_at = NULL
		WHERE device_id = ? AND status = 'sent_to_device'")
		->execute([$dev['id']]);
	// a push that never finished (server restarted mid-request)
	$retry = gmdate('Y-m-d H:i:s', time() - (int)(sg_config()['job_retry_after'] ?? 300));
	$pdo->prepare("UPDATE sg_jobs SET status = 'queued', picked_at = NULL
		WHERE device_id = ? AND status = 'pushing' AND picked_at < ?")
		->execute([$dev['id'], $retry]);

	// only the newest poll of a device may take jobs; an older one that is
	// still waiting (its router side is gone) gives up
	$token = bin2hex(random_bytes(8));
	setting_set('poll_' . $dev['id'], $token);

	$st = $pdo->prepare("SELECT * FROM sg_jobs WHERE device_id = ? AND status = 'queued' ORDER BY id LIMIT 10");
	$claim = $pdo->prepare("UPDATE sg_jobs SET status = 'sent_to_device', picked_at = ? WHERE id = ? AND status = 'queued'");
	$deadline = microtime(true) + $wait;
	$jobs = [];
	while (true) {
		if (setting('poll_' . $dev['id']) !== $token)
			break;
		$st->execute([$dev['id']]);
		foreach ($st->fetchAll() as $j) {
			$claim->execute([now_utc(), $j['id']]);
			if ($claim->rowCount() === 1)
				$jobs[] = job_wire($j);
		}
		if ($jobs || microtime(true) >= $deadline)
			break;
		usleep(400000);
	}
	return $jobs;
}

/* ================================================================== */
/* App API                                                             */
/* ================================================================== */

function app_key_check(): void
{
	$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
	$key = '';
	if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m))
		$key = $m[1];
	elseif (isset($_GET['key']))
		$key = (string)$_GET['key'];

	if ($key === '')
		json_out(401, ['ok' => false, 'error' => 'missing API key (Authorization: Bearer <key>)']);

	$st = db()->prepare('SELECT id FROM sg_api_keys WHERE key_hash = ?');
	$st->execute([hash('sha256', $key)]);
	$id = $st->fetchColumn();
	if ($id === false)
		json_out(401, ['ok' => false, 'error' => 'invalid API key']);
	db()->prepare('UPDATE sg_api_keys SET last_used = ? WHERE id = ?')->execute([now_utc(), $id]);
}

function param(string $k, $default = null)
{
	static $json = null;
	if ($json === null) {
		$json = [];
		$ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
		if (stripos($ct, 'application/json') !== false) {
			$d = json_decode((string)file_get_contents('php://input'), true);
			if (is_array($d))
				$json = $d;
		}
	}
	return $json[$k] ?? $_POST[$k] ?? $_GET[$k] ?? $default;
}

function app_device(): array
{
	$id = param('device');
	$dev = $id ? device_get((string)$id) : default_device();
	if (!$dev)
		json_out(404, ['ok' => false, 'error' => 'no device configured']);
	return $dev;
}

function app_api(): void
{
	app_key_check();
	$action = (string)param('action', '');

	switch ($action) {
	case 'send': {
		$dev = app_device();
		$r = job_create($dev['id'], 'sms', (string)param('to', ''), (string)param('text', ''), 'api', param('ref'));
		json_out($r['ok'] ? 200 : 400, $r);
	}
	case 'ussd': {
		$dev = app_device();
		$r = job_create($dev['id'], 'ussd', (string)param('code', ''), null, 'api', param('ref'));
		json_out($r['ok'] ? 200 : 400, $r);
	}
	case 'job': {
		$j = job_get((int)param('id', 0));
		if (!$j)
			json_out(404, ['ok' => false, 'error' => 'job not found']);
		if ($j['result'])
			$j['result'] = json_decode($j['result'], true) ?? $j['result'];
		json_out(200, ['ok' => true, 'job' => $j]);
	}
	case 'messages': {
		$since = (int)param('since_id', 0);
		$limit = max(1, min(200, (int)param('limit', 50)));
		// after since_id: oldest first, so a client can keep polling; otherwise the newest
		$st = db()->prepare("SELECT id, device_id, uid, sender, body, sms_time, received_at, partial, is_read
			FROM sg_messages WHERE id > ? ORDER BY id " . ($since > 0 ? 'ASC' : 'DESC') . " LIMIT $limit");
		$st->execute([$since]);
		json_out(200, ['ok' => true, 'messages' => $st->fetchAll()]);
	}
	case 'devices': {
		$out = [];
		foreach (devices_all() as $d)
			$out[] = [
				'id' => $d['id'], 'name' => $d['name'], 'type' => $d['type'] ?? 'router', 'mode' => $d['mode'],
				'last_seen' => $d['last_seen'], 'version' => $d['version'],
				'status' => json_decode((string)$d['status_json'], true),
			];
		json_out(200, ['ok' => true, 'devices' => $out]);
	}
	}
	json_out(400, ['ok' => false, 'error' => 'unknown action (send, ussd, job, messages, devices)']);
}
