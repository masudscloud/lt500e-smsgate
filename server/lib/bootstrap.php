<?php
/*
 * SMS Gateway server - shared code
 * Copyright (C) 2026 Masud Rana
 * SPDX-License-Identifier: GPL-2.0-only
 * Requires PHP 7.4+ with PDO (MySQL), json, curl (for push mode / webhooks)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
	http_response_code(403);
	exit;
}

const SG_VERSION = '1.3.0';

function sg_config(): array
{
	static $cfg = null;
	if ($cfg === null) {
		$file = getenv('SMSGATE_CONFIG') ?: __DIR__ . '/../config.php';
		if (!is_file($file)) {
			http_response_code(500);
			exit('config.php is missing - copy config.sample.php to config.php and edit it.');
		}
		$cfg = require $file;
		date_default_timezone_set($cfg['timezone'] ?? 'UTC');
	}
	return $cfg;
}

function db(): PDO
{
	static $pdo = null;
	if ($pdo === null) {
		$c = sg_config();
		$pdo = new PDO($c['db_dsn'], $c['db_user'] ?? null, $c['db_pass'] ?? null, [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES => false,
		]);
		migrate($pdo);
	}
	return $pdo;
}

function is_sqlite(): bool
{
	return db_driver() === 'sqlite';
}

function db_driver(): string
{
	static $d = null;
	if ($d === null)
		$d = explode(':', sg_config()['db_dsn'], 2)[0];
	return $d;
}

function now_utc(): string
{
	return gmdate('Y-m-d H:i:s');
}

const SG_SCHEMA = 3;

/* creates/updates the tables; skipped (one cheap query) when already current */
function migrate(PDO $pdo): void
{
	try {
		$cur = (int)$pdo->query("SELECT v FROM sg_settings WHERE k = 'schema'")->fetchColumn();
	} catch (PDOException $e) {
		$cur = 0;
	}
	if ($cur >= SG_SCHEMA)
		return;

	$sqlite = explode(':', sg_config()['db_dsn'], 2)[0] === 'sqlite';
	$ai = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
	$tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

	$tables = [
		"CREATE TABLE IF NOT EXISTS sg_settings (
			k VARCHAR(64) NOT NULL PRIMARY KEY,
			v TEXT NULL
		)$tail",
		"CREATE TABLE IF NOT EXISTS sg_devices (
			id VARCHAR(64) NOT NULL PRIMARY KEY,
			name VARCHAR(100) NOT NULL DEFAULT '',
			secret VARCHAR(128) NOT NULL,
			push_url VARCHAR(255) NULL,
			mode VARCHAR(10) NOT NULL DEFAULT 'pull',
			last_seen DATETIME NULL,
			last_ip VARCHAR(64) NULL,
			version VARCHAR(20) NULL,
			status_json TEXT NULL,
			created_at DATETIME NOT NULL
		)$tail",
		"CREATE TABLE IF NOT EXISTS sg_messages (
			id $ai,
			device_id VARCHAR(64) NOT NULL,
			uid VARCHAR(32) NOT NULL,
			sender VARCHAR(64) NOT NULL,
			body TEXT NOT NULL,
			sms_time VARCHAR(32) NULL,
			received_at DATETIME NOT NULL,
			parts INT NOT NULL DEFAULT 1,
			total INT NOT NULL DEFAULT 1,
			partial TINYINT NOT NULL DEFAULT 0,
			is_read TINYINT NOT NULL DEFAULT 0,
			webhook_status VARCHAR(16) NULL,
			UNIQUE (device_id, uid)
		)$tail",
		"CREATE TABLE IF NOT EXISTS sg_jobs (
			id $ai,
			device_id VARCHAR(64) NOT NULL,
			type VARCHAR(16) NOT NULL,
			target VARCHAR(64) NULL,
			body TEXT NULL,
			status VARCHAR(16) NOT NULL DEFAULT 'queued',
			result TEXT NULL,
			error TEXT NULL,
			source VARCHAR(32) NOT NULL DEFAULT 'dashboard',
			app_ref VARCHAR(64) NULL,
			created_at DATETIME NOT NULL,
			picked_at DATETIME NULL,
			done_at DATETIME NULL
		)$tail",
		"CREATE TABLE IF NOT EXISTS sg_events (
			id $ai,
			device_id VARCHAR(64) NULL,
			type VARCHAR(32) NOT NULL,
			data TEXT NULL,
			created_at DATETIME NOT NULL
		)$tail",
		"CREATE TABLE IF NOT EXISTS sg_api_keys (
			id $ai,
			name VARCHAR(100) NOT NULL,
			key_hash CHAR(64) NOT NULL,
			key_prefix VARCHAR(12) NOT NULL,
			created_at DATETIME NOT NULL,
			last_used DATETIME NULL
		)$tail",
	];
	foreach ($tables as $sql)
		$pdo->exec($sql);

	// helpful indexes (ignore "already exists" errors)
	foreach ([
		'CREATE INDEX sg_jobs_poll ON sg_jobs (device_id, status)',
		'CREATE INDEX sg_msg_time ON sg_messages (received_at)',
		'CREATE INDEX sg_evt_time ON sg_events (created_at)',
		'CREATE INDEX sg_msg_dev ON sg_messages (device_id, sender)',
		'ALTER TABLE sg_devices ADD COLUMN notes TEXT NULL',
		'CREATE TABLE IF NOT EXISTS sg_login_fail (ip VARCHAR(64) NOT NULL, at DATETIME NOT NULL)',
		"ALTER TABLE sg_devices ADD COLUMN type VARCHAR(16) NOT NULL DEFAULT 'router'",
	] as $sql) {
		try { $pdo->exec($sql); } catch (PDOException $e) { /* exists */ }
	}
	$pdo->prepare('DELETE FROM sg_settings WHERE k = ?')->execute(['schema']);
	$pdo->prepare('INSERT INTO sg_settings (k, v) VALUES (?, ?)')->execute(['schema', (string)SG_SCHEMA]);
}

/* sign-in throttling: 8 failures per address in 15 minutes locks it for that window */
function login_blocked(string $ip): bool
{
	$since = gmdate('Y-m-d H:i:s', time() - 900);
	db()->prepare('DELETE FROM sg_login_fail WHERE at < ?')->execute([$since]);
	$st = db()->prepare('SELECT COUNT(*) FROM sg_login_fail WHERE ip = ?');
	$st->execute([$ip]);
	return (int)$st->fetchColumn() >= 8;
}

function login_failed(string $ip): void
{
	db()->prepare('INSERT INTO sg_login_fail (ip, at) VALUES (?, ?)')->execute([$ip, now_utc()]);
}

function setting(string $k, ?string $default = null): ?string
{
	$st = db()->prepare('SELECT v FROM sg_settings WHERE k = ?');
	$st->execute([$k]);
	$v = $st->fetchColumn();
	return $v === false ? $default : $v;
}

function setting_set(string $k, ?string $v): void
{
	$pdo = db();
	$pdo->prepare('DELETE FROM sg_settings WHERE k = ?')->execute([$k]);
	if ($v !== null)
		$pdo->prepare('INSERT INTO sg_settings (k, v) VALUES (?, ?)')->execute([$k, $v]);
}

function insert_ignore(): string
{
	return is_sqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
}

function last_id(): int
{
	return (int)db()->lastInsertId();
}

function log_event(?string $device, string $type, $data = null): void
{
	db()->prepare('INSERT INTO sg_events (device_id, type, data, created_at) VALUES (?, ?, ?, ?)')
		->execute([$device, $type, $data === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE), now_utc()]);
}

function json_out(int $code, array $data): void
{
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

/* "+880..." sent as an unencoded form field arrives as " 880..." - restore the plus */
function normalize_number(?string $n): string
{
	$n = (string)$n;
	if (preg_match('/^ [0-9]{3,20}$/', $n))
		return '+' . substr($n, 1);
	return preg_replace('/[\s\-()]/', '', $n);
}

function valid_number(string $n): bool
{
	return (bool)preg_match('/^\+?[0-9]{3,20}$/', $n);
}

function valid_ussd(string $c): bool
{
	return (bool)preg_match('/^[0-9*#+]{1,64}$/', $c);
}

function random_token(int $bytes = 24): string
{
	return bin2hex(random_bytes($bytes));
}

/* ------------------------------------------------------------------ */
/* devices and jobs                                                    */
/* ------------------------------------------------------------------ */

function device_get(string $id): ?array
{
	$st = db()->prepare('SELECT * FROM sg_devices WHERE id = ?');
	$st->execute([$id]);
	$d = $st->fetch();
	return $d ?: null;
}

function devices_all(): array
{
	return db()->query('SELECT * FROM sg_devices ORDER BY created_at')->fetchAll();
}

function default_device(): ?array
{
	$all = devices_all();
	return $all[0] ?? null;
}

/**
 * Queue a job for a device. Jobs are delivered immediately when the device is
 * in push/both mode and reachable; otherwise the router picks them up on its
 * next poll.
 */
function job_create(string $device_id, string $type, ?string $target, ?string $body, string $source, ?string $app_ref = null): array
{
	$dev = device_get($device_id);
	if (!$dev)
		return ['ok' => false, 'error' => 'unknown device'];

	if ($type === 'sms')
		$target = normalize_number($target);
	if ($type === 'sms' && !valid_number((string)$target))
		return ['ok' => false, 'error' => 'invalid phone number'];
	if ($type === 'sms' && trim((string)$body) === '')
		return ['ok' => false, 'error' => 'empty message'];
	if ($type === 'sms' && mb_strlen((string)$body) > 2000)
		return ['ok' => false, 'error' => 'message too long'];
	if ($type === 'ussd' && !valid_ussd((string)$target))
		return ['ok' => false, 'error' => 'invalid USSD code'];
	if (!in_array($type, ['sms', 'ussd', 'ussd_cancel'], true))
		return ['ok' => false, 'error' => 'unknown job type'];

	db()->prepare('INSERT INTO sg_jobs (device_id, type, target, body, status, source, app_ref, created_at)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
		->execute([$device_id, $type, $target, $body, 'queued', $source, $app_ref, now_utc()]);
	$id = last_id();

	$job = job_get($id);
	if (in_array($dev['mode'], ['push', 'both'], true) && $dev['push_url'])
		job_push($dev, $job);

	return ['ok' => true, 'job' => job_get($id)];
}

function job_get(int $id): ?array
{
	$st = db()->prepare('SELECT * FROM sg_jobs WHERE id = ?');
	$st->execute([$id]);
	$j = $st->fetch();
	if (!$j)
		return null;
	$j['id'] = (int)$j['id'];
	return $j;
}

function job_wire(array $j): array
{
	$w = ['id' => (int)$j['id'], 'type' => $j['type']];
	if ($j['type'] === 'sms') { $w['to'] = $j['target']; $w['text'] = $j['body']; }
	if ($j['type'] === 'ussd') { $w['code'] = $j['target']; }
	return $w;
}

function job_finish(string $device_id, int $id, bool $ok, ?string $error, $result): void
{
	db()->prepare('UPDATE sg_jobs SET status = ?, error = ?, result = ?, done_at = ? WHERE id = ? AND device_id = ?')
		->execute([$ok ? 'done' : 'failed', $error, $result === null ? null : (is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE)), now_utc(), $id, $device_id]);
}

/* sign and POST to the router's push API */
function router_call(array $dev, array $payload, int $timeout = 40): array
{
	if (!function_exists('curl_init'))
		return ['ok' => false, 'error' => 'PHP curl extension missing'];
	$body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$ts = (string)time();
	$sig = hash_hmac('sha256', $ts . "\n" . $body, $dev['secret']);
	$ch = curl_init($dev['push_url']);
	curl_setopt_array($ch, [
		CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => $body,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CONNECTTIMEOUT => 8,
		CURLOPT_TIMEOUT => $timeout,
		CURLOPT_HTTPHEADER => [
			'Content-Type: application/json',
			'X-Device-Id: ' . $dev['id'],
			'X-Timestamp: ' . $ts,
			'X-Signature: ' . $sig,
		],
	]);
	$out = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err = curl_error($ch);
	curl_close($ch);
	if ($out === false)
		return ['ok' => false, 'error' => $err ?: 'connection failed'];
	$data = json_decode((string)$out, true);
	if (!is_array($data))
		return ['ok' => false, 'error' => "HTTP $code: bad reply"];
	if ($code !== 200)
		return ['ok' => false, 'error' => $data['error'] ?? "HTTP $code"] + $data;
	return $data;
}

function job_push(array $dev, array $job): void
{
	// "pushing" (not "sent_to_device") so a concurrent poll does not take it back
	db()->prepare("UPDATE sg_jobs SET status = 'pushing', picked_at = ? WHERE id = ?")
		->execute([now_utc(), $job['id']]);
	$r = router_call($dev, ['action' => 'job', 'job' => job_wire($job)]);

	if (array_key_exists('ok', $r) && isset($r['id'])) {
		job_finish($dev['id'], (int)$job['id'], (bool)$r['ok'], $r['error'] ?? null,
			$job['type'] === 'ussd' ? ['text' => $r['response'] ?? '', 'session' => $r['session'] ?? 0] : null);
		return;
	}
	// could not reach the router
	log_event($dev['id'], 'push_failed', ['job' => $job['id'], 'error' => $r['error'] ?? 'unknown']);
	if ($dev['mode'] === 'both') {
		db()->prepare("UPDATE sg_jobs SET status = 'queued', picked_at = NULL WHERE id = ?")->execute([$job['id']]);
	} else {
		job_finish($dev['id'], (int)$job['id'], false, 'router not reachable: ' . ($r['error'] ?? ''), null);
	}
}

/* forward a newly received SMS to the user's own application */
function webhook_send(array $msg): void
{
	$url = setting('webhook_url');
	if (!$url || !function_exists('curl_init'))
		return;
	$body = json_encode(['event' => 'sms.received', 'message' => $msg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$ts = (string)time();
	$ch = curl_init($url);
	curl_setopt_array($ch, [
		CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
		CURLOPT_HTTPHEADER => [
			'Content-Type: application/json',
			'X-SMSGate-Timestamp: ' . $ts,
			'X-SMSGate-Signature: ' . hash_hmac('sha256', $ts . "\n" . $body, (string)setting('webhook_secret', '')),
		],
	]);
	curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	db()->prepare('UPDATE sg_messages SET webhook_status = ? WHERE id = ?')
		->execute([$code >= 200 && $code < 300 ? 'ok' : "http $code", $msg['id']]);
}

/* ------------------------------------------------------------------ */
/* formatting                                                          */
/* ------------------------------------------------------------------ */

function h(?string $s): string
{
	return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function local_time(?string $utc, string $fmt = 'd M Y, H:i'): string
{
	if (!$utc)
		return '-';
	try {
		$d = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
		return $d->setTimezone(new DateTimeZone(date_default_timezone_get()))->format($fmt);
	} catch (Exception $e) {
		return h($utc);
	}
}

function ago(?string $utc): string
{
	if (!$utc)
		return 'never';
	$t = strtotime($utc . ' UTC');
	$s = time() - $t;
	if ($s < 60) return $s . 's ago';
	if ($s < 3600) return intdiv($s, 60) . 'm ago';
	if ($s < 86400) return intdiv($s, 3600) . 'h ago';
	return intdiv($s, 86400) . 'd ago';
}
