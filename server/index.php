<?php
/*
 * SMS Gateway server - dashboard
 * Copyright (C) 2026 Masud Rana
 * SPDX-License-Identifier: GPL-2.0-only
 */

declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

session_name('smsgate');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

/* ------------------------------------------------------------------ */
/* auth                                                                */
/* ------------------------------------------------------------------ */

function csrf(): string
{
	if (empty($_SESSION['csrf']))
		$_SESSION['csrf'] = random_token(16);
	return $_SESSION['csrf'];
}

function csrf_field(): string
{
	return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">';
}

function require_csrf(): void
{
	if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? '')))
	{
		http_response_code(400);
		exit('Invalid form token - reload the page and try again.');
	}
}

function flash(?string $msg = null, string $kind = 'ok')
{
	if ($msg !== null) { $_SESSION['flash'] = [$kind, $msg]; return null; }
	$f = $_SESSION['flash'] ?? null;
	unset($_SESSION['flash']);
	return $f;
}

function go(string $page, array $q = []): void
{
	header('Location: ?' . http_build_query(['p' => $page] + $q));
	exit;
}

$admin_user = setting('admin_user');
$page = (string)($_GET['p'] ?? 'dashboard');

/* first run: create the admin account */
if ($admin_user === null) {
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		require_csrf();
		$u = trim((string)($_POST['user'] ?? ''));
		$p = (string)($_POST['pass'] ?? '');
		if ($u === '' || strlen($p) < 8) {
			flash('Choose a user name and a password of at least 8 characters.', 'err');
		} else {
			setting_set('admin_user', $u);
			setting_set('admin_pass', password_hash($p, PASSWORD_DEFAULT));
			setting_set('webhook_secret', random_token(16));
			session_regenerate_id(true);
			$_SESSION['user'] = $u;
			flash('Welcome! Next, add your router under Devices.');
			go('devices');
		}
	}
	render_auth('setup');
	exit;
}

if ($page === 'logout') {
	$_SESSION = [];
	session_destroy();
	header('Location: ?');
	exit;
}

if (empty($_SESSION['user'])) {
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		require_csrf();
		usleep(300000);
		if (hash_equals($admin_user, (string)($_POST['user'] ?? '')) &&
		    password_verify((string)($_POST['pass'] ?? ''), (string)setting('admin_pass'))) {
			session_regenerate_id(true);
			$_SESSION['user'] = $admin_user;
			go('dashboard');
		}
		flash('Wrong user name or password.', 'err');
	}
	render_auth('login');
	exit;
}

/* ------------------------------------------------------------------ */
/* ajax                                                                */
/* ------------------------------------------------------------------ */

if (isset($_GET['ajax'])) {
	switch ($_GET['ajax']) {
	case 'job':
		$j = job_get((int)($_GET['id'] ?? 0));
		if ($j && $j['result'])
			$j['result'] = json_decode($j['result'], true) ?? $j['result'];
		json_out($j ? 200 : 404, ['ok' => (bool)$j, 'job' => $j]);
	case 'unread':
		$n = (int)db()->query('SELECT COUNT(*) FROM sg_messages WHERE is_read = 0')->fetchColumn();
		$last = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM sg_messages')->fetchColumn();
		json_out(200, ['ok' => true, 'unread' => $n, 'last_id' => $last]);
	}
	json_out(400, ['ok' => false]);
}

/* ------------------------------------------------------------------ */
/* actions                                                             */
/* ------------------------------------------------------------------ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	require_csrf();
	$a = (string)($_POST['a'] ?? '');
	$dev_id = (string)($_POST['device'] ?? (default_device()['id'] ?? ''));

	switch ($a) {
	case 'send':
		$r = job_create($dev_id, 'sms', trim((string)$_POST['to']), (string)$_POST['text'], 'dashboard');
		if (!empty($_POST['ajax']))
			json_out($r['ok'] ? 200 : 400, $r);
		flash($r['ok'] ? 'Message queued for sending.' : 'Not queued: ' . $r['error'], $r['ok'] ? 'ok' : 'err');
		go((string)($_POST['back'] ?? 'inbox'), isset($_POST['peer']) ? ['peer' => $_POST['peer']] : []);

	case 'ussd':
		$type = ($_POST['code'] ?? '') === '__cancel' ? 'ussd_cancel' : 'ussd';
		$r = job_create($dev_id, $type, $type === 'ussd' ? trim((string)$_POST['code']) : null, null, 'dashboard');
		json_out($r['ok'] ? 200 : 400, $r);

	case 'call':
		$r = job_create($dev_id, 'call', trim((string)$_POST['to']), (string)(int)($_POST['seconds'] ?? 15), 'dashboard');
		flash($r['ok'] ? 'Ring request queued.' : 'Not queued: ' . $r['error'], $r['ok'] ? 'ok' : 'err');
		go('calls');

	case 'read_peer':
		db()->prepare('UPDATE sg_messages SET is_read = 1 WHERE sender = ?')->execute([(string)$_POST['peer']]);
		json_out(200, ['ok' => true]);

	case 'delete_msg':
		db()->prepare('DELETE FROM sg_messages WHERE id = ?')->execute([(int)$_POST['id']]);
		flash('Message deleted.');
		go('inbox', ['peer' => $_POST['peer'] ?? '']);

	case 'device_save':
		$id = trim((string)$_POST['id']);
		$secret = trim((string)$_POST['secret']);
		$mode = in_array($_POST['mode'] ?? '', ['pull', 'push', 'both'], true) ? $_POST['mode'] : 'pull';
		$push = trim((string)($_POST['push_url'] ?? '')) ?: null;
		if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $id) || strlen($secret) < 16) {
			flash('Device id (3-64 letters/digits/._-) and a secret of at least 16 characters are required.', 'err');
			go('devices');
		}
		if (device_get($id)) {
			db()->prepare('UPDATE sg_devices SET name = ?, secret = ?, mode = ?, push_url = ? WHERE id = ?')
				->execute([trim((string)$_POST['name']), $secret, $mode, $push, $id]);
		} else {
			db()->prepare('INSERT INTO sg_devices (id, name, secret, mode, push_url, created_at) VALUES (?, ?, ?, ?, ?, ?)')
				->execute([$id, trim((string)$_POST['name']), $secret, $mode, $push, now_utc()]);
		}
		flash('Device saved.');
		go('devices');

	case 'device_delete':
		db()->prepare('DELETE FROM sg_devices WHERE id = ?')->execute([(string)$_POST['id']]);
		flash('Device removed.');
		go('devices');

	case 'device_ping':
		$d = device_get((string)$_POST['id']);
		$r = ($d && $d['push_url']) ? router_call($d, ['action' => 'ping'], 15) : ['ok' => false, 'error' => 'no push URL'];
		flash($r['ok'] ?? false ? 'Router answered: version ' . ($r['version'] ?? '?') : 'Push test failed: ' . ($r['error'] ?? 'unknown'), ($r['ok'] ?? false) ? 'ok' : 'err');
		go('devices');

	case 'key_create':
		$key = 'sgk_' . random_token(20);
		db()->prepare('INSERT INTO sg_api_keys (name, key_hash, key_prefix, created_at) VALUES (?, ?, ?, ?)')
			->execute([trim((string)$_POST['name']) ?: 'API key', hash('sha256', $key), substr($key, 0, 10), now_utc()]);
		$_SESSION['new_key'] = $key;
		go('api');

	case 'key_delete':
		db()->prepare('DELETE FROM sg_api_keys WHERE id = ?')->execute([(int)$_POST['id']]);
		flash('API key revoked.');
		go('api');

	case 'webhook_save':
		setting_set('webhook_url', trim((string)$_POST['webhook_url']) ?: null);
		flash('Webhook saved.');
		go('api');

	case 'password':
		if (!password_verify((string)$_POST['old'], (string)setting('admin_pass')) || strlen((string)$_POST['new']) < 8) {
			flash('Current password wrong or new password shorter than 8 characters.', 'err');
		} else {
			setting_set('admin_pass', password_hash((string)$_POST['new'], PASSWORD_DEFAULT));
			flash('Password changed.');
		}
		go('settings');

	case 'presets':
		$list = array_filter(array_map('trim', explode(',', (string)$_POST['presets'])), 'valid_ussd');
		setting_set('ussd_presets', implode(',', $list));
		flash('Shortcuts saved.');
		go('settings');

	case 'events_clear':
		db()->exec('DELETE FROM sg_events');
		flash('Event log cleared.');
		go('events');
	}
	go('dashboard');
}

/* ------------------------------------------------------------------ */
/* views                                                               */
/* ------------------------------------------------------------------ */

function render_auth(string $mode): void
{
	$f = flash();
	?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
	<title>SMS Gateway</title><link rel="stylesheet" href="assets/app.css"></head>
	<body class="auth"><form method="post" class="card auth-card">
	<div class="brand big">✉️ SMS Gateway</div>
	<p class="muted"><?= $mode === 'setup' ? 'First start - create your admin account.' : 'Sign in to continue.' ?></p>
	<?php if ($f): ?><div class="alert <?= h($f[0]) ?>"><?= h($f[1]) ?></div><?php endif; ?>
	<?= csrf_field() ?>
	<label>User name<input name="user" autocomplete="username" required autofocus></label>
	<label>Password<input name="pass" type="password" autocomplete="<?= $mode === 'setup' ? 'new-password' : 'current-password' ?>" required minlength="<?= $mode === 'setup' ? 8 : 1 ?>"></label>
	<button class="btn primary wide"><?= $mode === 'setup' ? 'Create account' : 'Sign in' ?></button>
	</form></body></html><?php
}

function nav_item(string $p, string $icon, string $label, string $cur, string $badge = ''): string
{
	return '<a href="?p=' . $p . '" class="' . ($p === $cur ? 'active' : '') . '"><span>' . $icon . '</span>' . h($label) . $badge . '</a>';
}

function layout_start(string $cur, string $title): void
{
	$unread = (int)db()->query('SELECT COUNT(*) FROM sg_messages WHERE is_read = 0')->fetchColumn();
	$badge = $unread ? ' <b class="badge" id="unread">' . $unread . '</b>' : ' <b class="badge hide" id="unread"></b>';
	$f = flash();
	?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
	<title><?= h($title) ?> · SMS Gateway</title><link rel="stylesheet" href="assets/app.css">
	<meta name="csrf" content="<?= h(csrf()) ?>"></head><body>
	<aside class="side"><div class="brand">✉️ SMS Gateway</div><nav>
	<?= nav_item('dashboard', '🏠', 'Overview', $cur) ?>
	<?= nav_item('inbox', '📥', 'Messages', $cur, $badge) ?>
	<?= nav_item('ussd', '☎️', 'USSD', $cur) ?>
	<?= nav_item('calls', '📞', 'Calls', $cur) ?>
	<?= nav_item('jobs', '📤', 'Outbox', $cur) ?>
	<?= nav_item('devices', '📶', 'Devices', $cur) ?>
	<?= nav_item('api', '🔑', 'API & Webhook', $cur) ?>
	<?= nav_item('events', '🧾', 'Events', $cur) ?>
	<?= nav_item('settings', '⚙️', 'Settings', $cur) ?>
	</nav><a class="logout" href="?p=logout">Sign out</a></aside>
	<main><header class="top"><h1><?= h($title) ?></h1></header>
	<?php if ($f): ?><div class="alert <?= h($f[0]) ?>"><?= h($f[1]) ?></div><?php endif;
}

function layout_end(): void
{
	echo '</main><script src="assets/app.js"></script></body></html>';
}

function signal_bars(?int $q): string
{
	$n = $q === null ? 0 : ($q >= 75 ? 4 : ($q >= 50 ? 3 : ($q >= 25 ? 2 : 1)));
	$s = '<span class="bars" title="' . ($q === null ? 'no signal' : $q . '%') . '">';
	for ($i = 1; $i <= 4; $i++)
		$s .= '<i class="' . ($i <= $n ? 'on' : '') . '" style="height:' . (4 + $i * 3) . 'px"></i>';
	return $s . '</span>';
}

function device_card(array $d): string
{
	$st = json_decode((string)$d['status_json'], true) ?: [];
	$online = $d['last_seen'] && (time() - strtotime($d['last_seen'] . ' UTC')) < 180;
	ob_start(); ?>
	<div class="card device">
		<div class="row between"><div><b><?= h($d['name'] ?: $d['id']) ?></b><div class="muted small"><?= h($d['id']) ?></div></div>
		<span class="pill <?= $online ? 'ok' : 'off' ?>"><?= $online ? 'online' : 'offline' ?></span></div>
		<div class="stats">
			<div><span class="muted small">Operator</span><b><?= h($st['operator'] ?? '-') ?> <?= h($st['tech'] ?? '') ?></b></div>
			<div><span class="muted small">Signal</span><b><?= signal_bars(isset($st['quality']) ? (int)$st['quality'] : null) ?> <?= isset($st['dbm']) ? h((string)$st['dbm']) . ' dBm' : '' ?></b></div>
			<div><span class="muted small">SIM storage</span><b><?= h((string)($st['storage_used'] ?? '?')) ?>/<?= h((string)($st['storage_total'] ?? '?')) ?></b></div>
			<div><span class="muted small">Last seen</span><b><?= h(ago($d['last_seen'])) ?></b></div>
		</div>
	</div>
	<?php return (string)ob_get_clean();
}

function job_pill(string $s): string
{
	$map = ['queued' => 'wait', 'sent_to_device' => 'wait', 'done' => 'ok', 'failed' => 'err'];
	$label = ['queued' => 'queued', 'sent_to_device' => 'on router', 'done' => 'done', 'failed' => 'failed'];
	return '<span class="pill ' . ($map[$s] ?? '') . '">' . h($label[$s] ?? $s) . '</span>';
}

function compose_form(string $back, string $to = '', string $peer = ''): string
{
	$devs = devices_all();
	ob_start(); ?>
	<form method="post" class="compose" data-counter>
		<?= csrf_field() ?><input type="hidden" name="a" value="send"><input type="hidden" name="back" value="<?= h($back) ?>">
		<?php if ($peer !== ''): ?><input type="hidden" name="peer" value="<?= h($peer) ?>"><input type="hidden" name="to" value="<?= h($to) ?>">
		<?php else: ?><input name="to" placeholder="Number, e.g. +8801XXXXXXXXX" value="<?= h($to) ?>" required pattern="\+?[0-9]{3,20}"><?php endif; ?>
		<?php if (count($devs) > 1): ?><select name="device"><?php foreach ($devs as $d): ?><option value="<?= h($d['id']) ?>"><?= h($d['name'] ?: $d['id']) ?></option><?php endforeach; ?></select><?php endif; ?>
		<textarea name="text" rows="3" placeholder="Write a message… (Bangla supported)" required maxlength="2000"></textarea>
		<div class="row between"><span class="muted small counter">0 chars · 1 SMS</span><button class="btn primary">Send ➤</button></div>
	</form>
	<?php return (string)ob_get_clean();
}

/* ---------- pages ---------- */

switch ($page) {

case 'dashboard': {
	layout_start('dashboard', 'Overview');
	$devs = devices_all();
	if (!$devs)
		echo '<div class="card empty">No router added yet. <a class="btn primary" href="?p=devices">Add your router</a></div>';
	echo '<div class="grid">';
	foreach ($devs as $d) echo device_card($d);
	echo '</div>';
	$counts = db()->query("SELECT
		(SELECT COUNT(*) FROM sg_messages) AS total,
		(SELECT COUNT(*) FROM sg_messages WHERE is_read = 0) AS unread,
		(SELECT COUNT(*) FROM sg_jobs WHERE status IN ('queued','sent_to_device')) AS pending,
		(SELECT COUNT(*) FROM sg_jobs WHERE status = 'failed') AS failed")->fetch();
	?>
	<div class="grid kpis">
		<div class="card kpi"><span>Messages</span><b><?= (int)$counts['total'] ?></b></div>
		<div class="card kpi"><span>Unread</span><b><?= (int)$counts['unread'] ?></b></div>
		<div class="card kpi"><span>Pending jobs</span><b><?= (int)$counts['pending'] ?></b></div>
		<div class="card kpi"><span>Failed jobs</span><b class="<?= $counts['failed'] ? 'red' : '' ?>"><?= (int)$counts['failed'] ?></b></div>
	</div>
	<div class="grid two">
		<div class="card"><h2>Quick send</h2><?= $devs ? compose_form('dashboard') : '<p class="muted">Add a device first.</p>' ?></div>
		<div class="card"><h2>Latest messages</h2>
		<?php $rows = db()->query('SELECT * FROM sg_messages ORDER BY id DESC LIMIT 6')->fetchAll();
		if (!$rows) echo '<p class="muted">Nothing received yet.</p>';
		foreach ($rows as $m): ?>
			<a class="mini-msg <?= $m['is_read'] ? '' : 'unread' ?>" href="?p=inbox&peer=<?= urlencode($m['sender']) ?>">
				<b><?= h($m['sender']) ?></b><span class="muted small"><?= h(local_time($m['received_at'])) ?></span>
				<div><?= h(mb_strimwidth($m['body'], 0, 120, '…')) ?></div></a>
		<?php endforeach; ?></div>
	</div>
	<?php layout_end();
	break;
}

case 'inbox': {
	layout_start('inbox', 'Messages');
	$q = trim((string)($_GET['q'] ?? ''));
	$peer = (string)($_GET['peer'] ?? '');
	$sql = "SELECT sender, MAX(id) AS last_id, SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread, COUNT(*) AS n
		FROM sg_messages " . ($q !== '' ? 'WHERE sender LIKE ? OR body LIKE ?' : '') . " GROUP BY sender ORDER BY last_id DESC LIMIT 200";
	$st = db()->prepare($sql);
	$st->execute($q !== '' ? ["%$q%", "%$q%"] : []);
	$threads = $st->fetchAll();
	$last = db()->prepare('SELECT body, received_at FROM sg_messages WHERE id = ?');
	?>
	<div class="chat">
	<div class="threads card">
		<form class="search"><input type="hidden" name="p" value="inbox"><input name="q" value="<?= h($q) ?>" placeholder="🔍 Search number or text"></form>
		<a class="thread new" href="?p=inbox&peer=__new">✏️ New message</a>
		<?php foreach ($threads as $t): $last->execute([$t['last_id']]); $l = $last->fetch(); ?>
		<a class="thread <?= $peer === $t['sender'] ? 'sel' : '' ?>" href="?p=inbox&peer=<?= urlencode($t['sender']) ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
			<div class="row between"><b><?= h($t['sender']) ?></b><?php if ($t['unread']): ?><span class="badge"><?= (int)$t['unread'] ?></span><?php endif; ?></div>
			<div class="muted small ellipsis"><?= h(mb_strimwidth($l['body'] ?? '', 0, 60, '…')) ?></div>
			<div class="muted tiny"><?= h(local_time($l['received_at'] ?? null)) ?></div>
		</a>
		<?php endforeach; if (!$threads) echo '<p class="muted pad">No messages.</p>'; ?>
	</div>
	<div class="thread-view card">
	<?php if ($peer === '__new'): ?>
		<h2>New message</h2><?= compose_form('inbox') ?>
	<?php elseif ($peer !== ''):
		$st = db()->prepare('SELECT * FROM sg_messages WHERE sender = ? ORDER BY id');
		$st->execute([$peer]);
		$msgs = $st->fetchAll();
		$st = db()->prepare("SELECT * FROM sg_jobs WHERE type = 'sms' AND target = ? ORDER BY id");
		$st->execute([$peer]);
		$sent = $st->fetchAll();
		$all = [];
		foreach ($msgs as $m) $all[] = ['in', $m['received_at'], $m];
		foreach ($sent as $j) $all[] = ['out', $j['created_at'], $j];
		usort($all, function ($a, $b) { return strcmp($a[1], $b[1]); });
		?>
		<div class="row between thread-head" data-peer="<?= h($peer) ?>"><h2><?= h($peer) ?></h2>
			<?php if (valid_number($peer)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="call"><input type="hidden" name="to" value="<?= h($peer) ?>"><button class="btn ghost" title="Ring this number">📞 Ring</button></form><?php endif; ?>
		</div>
		<div class="bubbles">
		<?php foreach ($all as [$dir, $ts, $m]): ?>
			<div class="bubble <?= $dir ?>">
				<div class="text"><?= nl2br(h($dir === 'in' ? $m['body'] : $m['body'])) ?></div>
				<div class="meta"><?= h(local_time($ts)) ?>
				<?php if ($dir === 'out'): ?> · <?= job_pill($m['status']) ?><?php if ($m['error']): ?> <span class="red small"><?= h($m['error']) ?></span><?php endif; ?>
				<?php else: ?><?= $m['partial'] ? ' · <span class="pill wait">incomplete</span>' : '' ?>
					<form method="post" class="inline" onsubmit="return confirm('Delete this message from the server?')"><?= csrf_field() ?><input type="hidden" name="a" value="delete_msg"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><input type="hidden" name="peer" value="<?= h($peer) ?>"><button class="link">delete</button></form>
				<?php endif; ?></div>
			</div>
		<?php endforeach; ?>
		</div>
		<?php if (valid_number($peer)) echo compose_form('inbox', $peer, $peer); else echo '<p class="muted small">This sender cannot receive replies.</p>'; ?>
	<?php else: ?>
		<div class="empty">Choose a conversation or start a new message.</div>
	<?php endif; ?>
	</div></div>
	<?php layout_end();
	break;
}

case 'ussd': {
	layout_start('ussd', 'USSD');
	$devs = devices_all();
	$presets = array_filter(array_map('trim', explode(',', (string)setting('ussd_presets', '*566#,*121#,*2#'))));
	?>
	<div class="grid two">
	<div class="card ussd" id="ussd">
		<h2>Dial</h2>
		<form class="row" id="ussd-form"><?= csrf_field() ?>
			<?php if (count($devs) > 1): ?><select name="device"><?php foreach ($devs as $d): ?><option value="<?= h($d['id']) ?>"><?= h($d['name'] ?: $d['id']) ?></option><?php endforeach; ?></select><?php endif; ?>
			<input name="code" id="ussd-code" placeholder="*566#" required pattern="[0-9*#+]{1,64}" autocomplete="off">
			<button class="btn primary">Dial</button>
		</form>
		<div class="chips"><?php foreach ($presets as $p): ?><button type="button" class="chip" data-code="<?= h($p) ?>"><?= h($p) ?></button><?php endforeach; ?></div>
		<div class="console" id="ussd-log"><div class="muted">Responses appear here. When the network asks a question, type your answer above and press Dial.</div></div>
		<button type="button" class="btn ghost" id="ussd-cancel">✖ End session</button>
	</div>
	<div class="card"><h2>Recent USSD</h2>
	<?php $rows = db()->query("SELECT * FROM sg_jobs WHERE type = 'ussd' ORDER BY id DESC LIMIT 15")->fetchAll();
	if (!$rows) echo '<p class="muted">None yet.</p>';
	foreach ($rows as $j): $r = json_decode((string)$j['result'], true); ?>
		<div class="mini-msg"><b><?= h($j['target']) ?></b> <?= job_pill($j['status']) ?><span class="muted small"> <?= h(local_time($j['created_at'])) ?></span>
		<div class="pre"><?= h($r['text'] ?? $j['error'] ?? '') ?></div></div>
	<?php endforeach; ?></div>
	</div>
	<?php layout_end();
	break;
}

case 'calls': {
	layout_start('calls', 'Calls');
	?>
	<div class="grid two">
	<div class="card"><h2>Ring a number</h2>
		<p class="muted small">The router can dial and hang up, but it has no microphone or speaker - use this for missed-call alerts.</p>
		<form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="a" value="call">
			<input name="to" placeholder="+8801XXXXXXXXX" required pattern="\+?[0-9]{3,20}">
			<label class="row">Ring for <input name="seconds" type="number" value="15" min="3" max="120" class="narrow"> seconds</label>
			<button class="btn primary">📞 Ring</button></form></div>
	<div class="card"><h2>Incoming calls</h2>
	<?php $rows = db()->query("SELECT * FROM sg_events WHERE type = 'call' ORDER BY id DESC LIMIT 30")->fetchAll();
	if (!$rows) echo '<p class="muted">No incoming calls reported yet.</p>';
	foreach ($rows as $e): $d = json_decode((string)$e['data'], true); ?>
		<div class="mini-msg"><b><?= h($d['from'] ?? 'unknown') ?></b> <span class="muted small"><?= h(local_time($e['created_at'])) ?></span>
		<?php if (valid_number((string)($d['from'] ?? ''))): ?> · <a href="?p=inbox&peer=<?= urlencode($d['from']) ?>">message</a><?php endif; ?></div>
	<?php endforeach; ?></div></div>
	<?php layout_end();
	break;
}

case 'jobs': {
	layout_start('jobs', 'Outbox');
	$rows = db()->query('SELECT * FROM sg_jobs ORDER BY id DESC LIMIT 200')->fetchAll();
	?>
	<div class="card"><table class="table"><thead><tr><th>#</th><th>Type</th><th>To / code</th><th>Text / result</th><th>Status</th><th>Source</th><th>Created</th></tr></thead><tbody>
	<?php foreach ($rows as $j): $r = json_decode((string)$j['result'], true); ?>
		<tr><td><?= (int)$j['id'] ?></td><td><?= h($j['type']) ?></td><td><?= h($j['target']) ?></td>
		<td class="ellipsis-cell"><?= h($j['type'] === 'ussd' ? ($r['text'] ?? '') : $j['body']) ?><?= $j['error'] ? '<div class="red small">' . h($j['error']) . '</div>' : '' ?></td>
		<td><?= job_pill($j['status']) ?></td><td><?= h($j['source']) ?><?= $j['app_ref'] ? '<div class="muted tiny">' . h($j['app_ref']) . '</div>' : '' ?></td><td class="small"><?= h(local_time($j['created_at'])) ?></td></tr>
	<?php endforeach; if (!$rows) echo '<tr><td colspan="7" class="muted">No jobs yet.</td></tr>'; ?>
	</tbody></table></div>
	<?php layout_end();
	break;
}

case 'devices': {
	layout_start('devices', 'Devices');
	$devs = devices_all();
	$edit = isset($_GET['edit']) ? device_get((string)$_GET['edit']) : null;
	$url = (empty($_SERVER['HTTPS']) ? 'http' : 'https') . '://' . ($_SERVER['HTTP_HOST'] ?? 'your-server') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/api.php';
	?>
	<div class="grid two">
	<div class="card"><h2><?= $edit ? 'Edit device' : 'Add your router' ?></h2>
		<ol class="steps small">
			<li>On the router open <b>Modem → SMS &amp; USSD → Settings → Server API</b>.</li>
			<li>Set <b>Server API URL</b> to <code class="copy"><?= h($url) ?></code></li>
			<li>Copy the router's <b>Device ID</b> and <b>Shared secret</b> into this form (press ✱ next to the secret to show it).</li>
		</ol>
		<form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="a" value="device_save">
			<label>Device ID<input name="id" value="<?= h($edit['id'] ?? '') ?>" <?= $edit ? 'readonly' : '' ?> required pattern="[A-Za-z0-9._-]{3,64}"></label>
			<label>Name<input name="name" value="<?= h($edit['name'] ?? '') ?>" placeholder="Home LT500E"></label>
			<label>Secret<input name="secret" value="<?= h($edit['secret'] ?? '') ?>" required minlength="16" autocomplete="off"></label>
			<label>Delivery mode<select name="mode">
				<?php foreach (['pull' => 'Pull - router checks for jobs (works behind CGNAT)', 'push' => 'Push - server calls the router (needs public IP)', 'both' => 'Both - push, fall back to pull'] as $k => $v): ?>
				<option value="<?= $k ?>" <?= ($edit['mode'] ?? 'pull') === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
			<label>Router push URL <span class="muted small">(push/both only)</span><input name="push_url" value="<?= h($edit['push_url'] ?? '') ?>" placeholder="http://ROUTER-PUBLIC-IP:8765/cgi-bin/api"></label>
			<button class="btn primary">Save device</button>
		</form></div>
	<div><?php foreach ($devs as $d): ?>
		<?= device_card($d) ?>
		<div class="row gap card-actions">
			<a class="btn ghost" href="?p=devices&edit=<?= urlencode($d['id']) ?>">Edit</a>
			<?php if ($d['push_url']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="device_ping"><input type="hidden" name="id" value="<?= h($d['id']) ?>"><button class="btn ghost">Test push</button></form><?php endif; ?>
			<form method="post" onsubmit="return confirm('Remove this device?')"><?= csrf_field() ?><input type="hidden" name="a" value="device_delete"><input type="hidden" name="id" value="<?= h($d['id']) ?>"><button class="btn ghost red">Remove</button></form>
		</div>
	<?php endforeach; if (!$devs) echo '<div class="card muted">No devices yet.</div>'; ?></div>
	</div>
	<?php layout_end();
	break;
}

case 'api': {
	layout_start('api', 'API & Webhook');
	$base = (empty($_SERVER['HTTPS']) ? 'http' : 'https') . '://' . ($_SERVER['HTTP_HOST'] ?? 'your-server') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/api.php';
	$new = $_SESSION['new_key'] ?? null; unset($_SESSION['new_key']);
	$keys = db()->query('SELECT * FROM sg_api_keys ORDER BY id DESC')->fetchAll();
	?>
	<?php if ($new): ?><div class="alert ok">New API key (shown only once): <code class="copy"><?= h($new) ?></code></div><?php endif; ?>
	<div class="grid two">
	<div class="card"><h2>API keys</h2>
		<form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="a" value="key_create"><input name="name" placeholder="Key name, e.g. My website"><button class="btn primary">Create key</button></form>
		<table class="table"><tbody>
		<?php foreach ($keys as $k): ?><tr><td><b><?= h($k['name']) ?></b><div class="muted tiny"><?= h($k['key_prefix']) ?>… · used <?= h(ago($k['last_used'])) ?></div></td>
		<td class="right"><form method="post" onsubmit="return confirm('Revoke this key?')"><?= csrf_field() ?><input type="hidden" name="a" value="key_delete"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn ghost red">Revoke</button></form></td></tr>
		<?php endforeach; if (!$keys) echo '<tr><td class="muted">No keys yet.</td></tr>'; ?>
		</tbody></table></div>
	<div class="card"><h2>Webhook</h2>
		<p class="muted small">Every new SMS is POSTed as JSON to this URL. Verify it with the header <code>X-SMSGate-Signature</code> = HMAC-SHA256(secret, timestamp + "\n" + body).</p>
		<form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="a" value="webhook_save">
			<input name="webhook_url" value="<?= h(setting('webhook_url', '')) ?>" placeholder="https://example.com/sms-hook">
			<div class="small">Signing secret: <code class="copy"><?= h(setting('webhook_secret', '')) ?></code></div>
			<button class="btn primary">Save</button></form></div>
	</div>
	<div class="card docs"><h2>Using the API</h2>
	<p class="muted small">Send the key as <code>Authorization: Bearer &lt;key&gt;</code>. Parameters can be JSON, form fields or query string. Add <code>device=&lt;id&gt;</code> when you have more than one router.</p>
<pre><code># send an SMS
curl -H "Authorization: Bearer KEY" -d action=send --data-urlencode "to=+8801XXXXXXXXX" --data-urlencode "text=Hello from the API" <?= h($base) ?>

# dial USSD, then poll the job for the answer
curl -H "Authorization: Bearer KEY" -d action=ussd --data-urlencode "code=*566#" <?= h($base) ?>

curl -H "Authorization: Bearer KEY" "<?= h($base) ?>?action=job&id=JOB_ID"

# new messages since a given id
curl -H "Authorization: Bearer KEY" "<?= h($base) ?>?action=messages&since_id=0&limit=50"

# ring a number for 10 seconds
curl -H "Authorization: Bearer KEY" -d action=call --data-urlencode "to=+8801XXXXXXXXX" -d seconds=10 <?= h($base) ?>

# router status
curl -H "Authorization: Bearer KEY" "<?= h($base) ?>?action=devices"</code></pre>
	<p class="muted small">Job status: <code>queued</code> → <code>sent_to_device</code> → <code>done</code> / <code>failed</code>. USSD answers are in <code>job.result.text</code>; <code>job.result.session = 1</code> means the network expects a reply (send another ussd job with the answer).</p>
	</div>
	<?php layout_end();
	break;
}

case 'events': {
	layout_start('events', 'Events');
	$rows = db()->query('SELECT * FROM sg_events ORDER BY id DESC LIMIT 300')->fetchAll();
	?>
	<div class="card"><form method="post" class="right" onsubmit="return confirm('Clear the event log?')"><?= csrf_field() ?><input type="hidden" name="a" value="events_clear"><button class="btn ghost">Clear</button></form>
	<table class="table"><thead><tr><th>Time</th><th>Device</th><th>Type</th><th>Details</th></tr></thead><tbody>
	<?php foreach ($rows as $e): ?><tr><td class="small"><?= h(local_time($e['created_at'], 'd M H:i:s')) ?></td><td class="small"><?= h($e['device_id']) ?></td><td><span class="pill"><?= h($e['type']) ?></span></td><td class="small mono"><?= h($e['data']) ?></td></tr>
	<?php endforeach; if (!$rows) echo '<tr><td colspan="4" class="muted">Nothing logged.</td></tr>'; ?>
	</tbody></table></div>
	<?php layout_end();
	break;
}

case 'settings': {
	layout_start('settings', 'Settings');
	?>
	<div class="grid two">
	<div class="card"><h2>Change password</h2>
		<form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="a" value="password">
		<input name="old" type="password" placeholder="Current password" required autocomplete="current-password">
		<input name="new" type="password" placeholder="New password (8+ characters)" required minlength="8" autocomplete="new-password">
		<button class="btn primary">Change</button></form></div>
	<div class="card"><h2>USSD shortcuts</h2>
		<form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="a" value="presets">
		<input name="presets" value="<?= h(setting('ussd_presets', '*566#,*121#,*2#')) ?>" placeholder="*566#,*121#">
		<span class="muted small">Comma separated. Shown as buttons on the USSD page.</span>
		<button class="btn primary">Save</button></form></div>
	<div class="card"><h2>About</h2><p class="small">SMS Gateway server <?= SG_VERSION ?> · PHP <?= h(PHP_VERSION) ?> · <?= h(db_driver()) ?></p></div>
	</div>
	<?php layout_end();
	break;
}

default:
	go('dashboard');
}
