<?php
/*
 * SMS Gateway server - dashboard
 * Copyright (C) 2026 Masud Rana
 * SPDX-License-Identifier: GPL-2.0-only
 */

declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/icons.php';

/* the app script asks for pages with X-SPA (only the top bar and the content
 * are sent) and X-Prefetch (loaded ahead of a tap: must not use up a flash) */
$SPA = isset($_SERVER['HTTP_X_SPA']);
$PREFETCH = isset($_SERVER['HTTP_X_PREFETCH']);

session_name('smsgate');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
if (!empty($_SERVER['HTTPS']))
	header('Strict-Transport-Security: max-age=31536000');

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
			flash('Account created. Now add your router.');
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
		$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
		usleep(300000);
		if (login_blocked($ip)) {
			flash('Too many failed sign-ins. Try again in 15 minutes.', 'err');
		} elseif (hash_equals($admin_user, (string)($_POST['user'] ?? '')) &&
		    password_verify((string)($_POST['pass'] ?? ''), (string)setting('admin_pass'))) {
			session_regenerate_id(true);
			$_SESSION['user'] = $admin_user;
			go('dashboard');
		} else {
			login_failed($ip);
			flash('Wrong user name or password.', 'err');
		}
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
		go((string)($_POST['back'] ?? 'inbox'), isset($_POST['peer']) ? array_filter(['peer' => (string)$_POST['peer'], 'd' => (string)($_POST['d'] ?? '')], 'strlen') : []);

	case 'ussd':
		$type = ($_POST['code'] ?? '') === '__cancel' ? 'ussd_cancel' : 'ussd';
		$r = job_create($dev_id, $type, $type === 'ussd' ? trim((string)$_POST['code']) : null, null, 'dashboard');
		json_out($r['ok'] ? 200 : 400, $r);

	case 'read_peer':
		if (($_POST['d'] ?? '') !== '')
			db()->prepare('UPDATE sg_messages SET is_read = 1 WHERE sender = ? AND device_id = ?')->execute([(string)$_POST['peer'], (string)$_POST['d']]);
		else
			db()->prepare('UPDATE sg_messages SET is_read = 1 WHERE sender = ?')->execute([(string)$_POST['peer']]);
		json_out(200, ['ok' => true]);

	case 'delete_msg':
		db()->prepare('DELETE FROM sg_messages WHERE id = ?')->execute([(int)$_POST['id']]);
		if (!empty($_POST['ajax']))
			json_out(200, ['ok' => true]);
		flash('Message deleted.');
		go('inbox', array_filter(['peer' => (string)($_POST['peer'] ?? ''), 'd' => (string)($_POST['d'] ?? '')], 'strlen'));

	case 'device_save':
		$id = trim((string)$_POST['id']);
		$secret = trim((string)$_POST['secret']);
		$mode = in_array($_POST['mode'] ?? '', ['pull', 'push', 'both'], true) ? $_POST['mode'] : 'pull';
		$push = trim((string)($_POST['push_url'] ?? '')) ?: null;
		if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $id) || strlen($secret) < 16) {
			flash('Device id (3-64 letters/digits/._-) and a secret of at least 16 characters are required.', 'err');
			go('devices');
		}
		$notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 4000);
		if (device_get($id)) {
			db()->prepare('UPDATE sg_devices SET name = ?, secret = ?, mode = ?, push_url = ?, notes = ? WHERE id = ?')
				->execute([trim((string)$_POST['name']), $secret, $mode, $push, $notes, $id]);
		} else {
			db()->prepare('INSERT INTO sg_devices (id, name, secret, mode, push_url, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
				->execute([$id, trim((string)$_POST['name']), $secret, $mode, $push, $notes, now_utc()]);
		}
		flash('Device saved.');
		go('devices');

	case 'device_notes':
		db()->prepare('UPDATE sg_devices SET notes = ? WHERE id = ?')
			->execute([mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 4000), (string)$_POST['id']]);
		if (!empty($_POST['ajax']))
			json_out(200, ['ok' => true]);
		flash('Notes saved.');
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

/* light (default), dark or auto - remembered in a cookie so the page renders in the right theme */
function theme(): string
{
	$t = $_COOKIE['sg_theme'] ?? 'light';
	return in_array($t, ['light', 'dark', 'auto'], true) ? $t : 'light';
}

function icon(string $name, string $cls = ''): string
{
	return '<svg class="ic' . ($cls ? ' ' . $cls : '') . '" aria-hidden="true"><use href="#i-' . $name . '"/></svg>';
}

/* one inline sprite, so icons work offline and need no extra request */
function icon_sprite(): string
{
	$out = '<svg class="sprite" width="0" height="0" aria-hidden="true">';
	foreach (SG_ICONS as $k => $d)
		$out .= '<symbol id="i-' . $k . '" viewBox="0 0 24 24">' . $d . '</symbol>';
	return $out . '</svg>';
}

function head_tags(string $title): string
{
	return '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
		. '<title>' . h($title) . '</title>'
		. '<meta name="theme-color" content="#f5f7f6">'
		. '<link rel="manifest" href="manifest.webmanifest">'
		. '<link rel="icon" href="assets/icons/icon.svg" type="image/svg+xml">'
		. '<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">'
		. '<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">'
		. '<link rel="preload" href="assets/fonts/inter.woff2" as="font" type="font/woff2" crossorigin>'
		. '<link rel="stylesheet" href="assets/app.css?v=' . SG_VERSION . '">';
}

function flash_html(): string
{
	global $PREFETCH;
	if ($PREFETCH)
		return '';
	$f = flash();
	return $f ? '<div class="flash" data-kind="' . h($f[0]) . '" hidden>' . h($f[1]) . '</div>' : '';
}

function render_auth(string $mode): void
{
	?><!doctype html><html lang="en" data-theme="<?= theme() ?>"><head><?= head_tags('SMS Gateway') ?></head>
	<body class="auth" data-page="auth"><?= icon_sprite() ?>
	<form method="post" class="auth-card" data-native>
		<div class="logo"><img src="assets/icons/icon.svg" alt="" width="52" height="52"></div>
		<h1><?= $mode === 'setup' ? 'Set up your gateway' : 'Welcome back' ?></h1>
		<p class="muted"><?= $mode === 'setup' ? 'Create the account you will use to manage your routers.' : 'Sign in to manage the SMS and USSD of your routers.' ?></p>
		<?= flash_html() ?>
		<?= csrf_field() ?>
		<label class="field"><span>User name</span><input name="user" autocomplete="username" required autofocus></label>
		<label class="field"><span>Password</span><input name="pass" type="password" autocomplete="<?= $mode === 'setup' ? 'new-password' : 'current-password' ?>" required minlength="<?= $mode === 'setup' ? 8 : 1 ?>"></label>
		<button class="btn primary wide"><?= $mode === 'setup' ? 'Create account' : 'Sign in' ?></button>
	</form>
	<div id="toasts"></div><script src="assets/app.js?v=<?= SG_VERSION ?>"></script></body></html><?php
}

const NAV_MAIN = [
	'dashboard' => ['home', 'Home'],
	'inbox'     => ['chat', 'Messages'],
	'ussd'      => ['ussd', 'USSD'],
	'jobs'      => ['outbox', 'Outbox'],
];
const NAV_MANAGE = [
	'devices'  => ['router', 'Routers'],
	'api'      => ['key', 'API & webhook'],
	'events'   => ['activity', 'Activity'],
	'settings' => ['sliders', 'Settings'],
];

function unread_count(): int
{
	static $n = null;
	if ($n === null)
		$n = (int)db()->query('SELECT COUNT(*) FROM sg_messages WHERE is_read = 0')->fetchColumn();
	return $n;
}

/* router id => display name */
function dev_names(): array
{
	static $m = null;
	if ($m === null) {
		$m = [];
		foreach (devices_all() as $d)
			$m[$d['id']] = $d['name'] ?: $d['id'];
	}
	return $m;
}

function multi_dev(): bool
{
	return count(dev_names()) > 1;
}

/* small router label, only shown when there is more than one router */
function dev_tag(?string $id): string
{
	if (!multi_dev() || $id === null || $id === '')
		return '';
	return '<span class="tag">' . icon('router') . h(dev_names()[$id] ?? $id) . '</span>';
}

/* "All routers / Router A / Router B" chips */
function dev_filter(string $page, string $cur, array $keep = []): string
{
	if (!multi_dev())
		return '';
	$o = '<nav class="filter" aria-label="Router">';
	$all = ['' => 'All routers'] + dev_names();
	foreach ($all as $id => $name) {
		$q = ['p' => $page] + array_filter($keep, 'strlen') + ($id !== '' ? ['dev' => $id] : []);
		$o .= '<a href="?' . h(http_build_query($q)) . '" class="' . ($cur === (string)$id ? 'on' : '') . '" data-title="' . h(NAV_MAIN[$page][1] ?? '') . '">'
			. ($id === '' ? '' : icon('router')) . h($name) . '</a>';
	}
	return $o . '</nav>';
}

function nav_link(string $p, array $it, string $cur, string $extra = ''): string
{
	return '<a href="?p=' . $p . '" data-nav="' . $p . '" data-title="' . h($it[1]) . '"' . ($p === $cur ? ' class="on" aria-current="page"' : '') . '>'
		. '<span class="nav-ic">' . icon($it[0]) . '</span><span class="nav-label">' . h($it[1]) . '</span>' . $extra . '</a>';
}

function unread_badge(): string
{
	$n = unread_count();
	return '<b class="badge" data-unread' . ($n ? '' : ' hidden') . '>' . $n . '</b>';
}

/* $back: link shown as a back arrow in the top bar (mobile drill-down) */
function layout_start(string $cur, string $title, string $back = '', string $action = ''): void
{
	global $SPA;
	$bar = '<header class="bar">'
		. ($back ? '<a class="icon-btn back" href="' . h($back) . '" aria-label="Back">' . icon('back') . '</a>' : '')
		. '<h1>' . h($title) . '</h1><div class="bar-actions">' . $action . '</div></header>';

	if ($SPA) {
		echo '<!doctype html><html><head><title>' . h($title . ' – SMS Gateway') . '</title>'
			. '<meta name="csrf" content="' . h(csrf()) . '"></head><body data-page="' . h($cur) . '">'
			. $bar . '<main id="view">' . flash_html();
		return;
	}
	?><!doctype html><html lang="en" data-theme="<?= theme() ?>"><head><?= head_tags($title . ' – SMS Gateway') ?>
	<meta name="csrf" content="<?= h(csrf()) ?>"></head>
	<body data-page="<?= h($cur) ?>"><?= icon_sprite() ?>
	<div id="progress"></div>
	<aside class="side">
		<a class="brand" href="?p=dashboard" data-title="Home"><img src="assets/icons/icon.svg" alt="" width="30" height="30"><span>SMS Gateway</span></a>
		<nav class="side-nav">
			<?php foreach (NAV_MAIN as $p => $it) echo nav_link($p, $it, $cur, $p === 'inbox' ? unread_badge() : ''); ?>
			<div class="group">Manage</div>
			<?php foreach (NAV_MANAGE as $p => $it) echo nav_link($p, $it, $cur); ?>
		</nav>
		<a class="side-out" href="?p=logout" data-native><span class="nav-ic"><?= icon('logout') ?></span><span>Sign out</span></a>
	</aside>
	<div class="shell">
		<?= $bar ?>
		<main id="view"><?= flash_html() ?>
	<?php
}

function layout_end(): void
{
	global $page, $SPA;
	if ($SPA) {
		echo '</main>' . unread_badge() . '</body></html>';
		return;
	}
	$cur = (string)$page;
	?>
		</main>
	</div>
	<nav class="tabbar" aria-label="Main">
		<?php foreach (NAV_MAIN as $p => $it) echo nav_link($p, $it, $cur, $p === 'inbox' ? unread_badge() : ''); ?>
		<button type="button" class="more<?= isset(NAV_MANAGE[$cur]) ? ' on' : '' ?>" data-sheet="more"><span class="nav-ic"><?= icon('more') ?></span><span class="nav-label">More</span></button>
	</nav>
	<div class="sheet" id="sheet-more" hidden>
		<div class="sheet-card" role="dialog" aria-label="More">
			<div class="grip"></div>
			<?php foreach (NAV_MANAGE as $p => $it) echo nav_link($p, $it, $cur); ?>
			<button type="button" class="install" data-install hidden><span class="nav-ic"><?= icon('download') ?></span><span>Install app</span></button>
			<a href="?p=logout" data-native><span class="nav-ic"><?= icon('logout') ?></span><span>Sign out</span></a>
		</div>
	</div>
	<div id="toasts" aria-live="polite"></div>
	<script src="assets/app.js?v=<?= SG_VERSION ?>"></script></body></html><?php
}

function signal_bars(?int $q, string $cls = ''): string
{
	$n = $q === null ? 0 : ($q >= 75 ? 4 : ($q >= 50 ? 3 : ($q >= 25 ? 2 : 1)));
	$s = '<span class="bars ' . $cls . '" title="' . ($q === null ? 'no signal' : $q . '%') . '">';
	for ($i = 1; $i <= 4; $i++)
		$s .= '<i' . ($i <= $n ? ' class="on"' : '') . '></i>';
	return $s . '</span>';
}

function device_online(array $d): bool
{
	return $d['last_seen'] && (time() - strtotime($d['last_seen'] . ' UTC')) < 180;
}

/* router status card on Home */
function device_hero(array $d): string
{
	$st = json_decode((string)$d['status_json'], true) ?: [];
	$on = device_online($d);
	$used = (int)($st['storage_used'] ?? 0); $total = (int)($st['storage_total'] ?? 0);
	$pct = $total ? min(100, (int)round($used * 100 / $total)) : 0;
	ob_start(); ?>
	<section class="hero <?= $on ? '' : 'off' ?>">
		<div class="hero-head">
			<span class="hero-name"><?= icon('router') ?><?= h($d['name'] ?: $d['id']) ?></span>
			<span class="state"><span class="dot"></span><?= $on ? 'Online' : 'Offline' ?></span>
		</div>
		<div class="hero-signal"><?= signal_bars(isset($st['quality']) ? (int)$st['quality'] : null, 'big') ?>
			<div><div class="dbm"><?= isset($st['dbm']) ? h((string)$st['dbm']) : '–' ?><small>dBm</small></div>
			<div class="op"><?= h($st['operator'] ?? 'No network') ?> <?= h($st['tech'] ?? '') ?><?= !empty($st['band']) ? ', ' . h($st['band']) : '' ?></div></div></div>
		<dl class="hero-facts">
			<div><dt>Last check-in</dt><dd><?= h(ago($d['last_seen'])) ?></dd></div>
			<div><dt>SIM storage</dt><dd><span class="meter"><span style="width:<?= $pct ?>%"></span></span><?= $used ?>/<?= $total ?: '?' ?></dd></div>
		</dl>
	</section>
	<?php return (string)ob_get_clean();
}

function job_pill(string $s, string $type = 'sms'): string
{
	$map = ['queued' => 'wait', 'sent_to_device' => 'wait', 'pushing' => 'wait', 'done' => 'ok', 'failed' => 'err'];
	$label = ['queued' => 'Queued', 'sent_to_device' => 'On router', 'pushing' => 'On router', 'done' => $type === 'sms' ? 'Sent' : 'Answered', 'failed' => 'Failed'];
	return '<span class="pill ' . ($map[$s] ?? '') . '">' . h($label[$s] ?? $s) . '</span>';
}

function device_select(string $sel = ''): string
{
	if (!multi_dev())
		return '';
	$o = '<label class="select"><span class="sr">Router</span>' . icon('router') . '<select name="device">';
	foreach (dev_names() as $id => $name)
		$o .= '<option value="' . h($id) . '"' . ($sel === $id ? ' selected' : '') . '>' . h($name) . '</option>';
	return $o . '</select></label>';
}

/* $device: fixed router (a reply goes out through the router the conversation came in on) */
function compose_form(string $back, string $to = '', string $peer = '', string $device = ''): string
{
	ob_start(); ?>
	<form method="post" class="compose" data-counter<?= $peer !== '' ? ' data-optimistic' : '' ?>>
		<?= csrf_field() ?><input type="hidden" name="a" value="send"><input type="hidden" name="back" value="<?= h($back) ?>">
		<?php if ($peer !== ''): ?><input type="hidden" name="peer" value="<?= h($peer) ?>"><input type="hidden" name="to" value="<?= h($to) ?>">
		<?php else: ?><input name="to" type="tel" inputmode="tel" placeholder="Number, e.g. +8801XXXXXXXXX" value="<?= h($to) ?>" required pattern="\s*\+?[0-9 ]{3,24}\s*" aria-label="Number"><?php endif; ?>
		<?php if ($device !== ''): ?><input type="hidden" name="device" value="<?= h($device) ?>"><input type="hidden" name="d" value="<?= h($device) ?>">
		<?php else: echo device_select(); endif; ?>
		<div class="compose-row">
			<textarea name="text" rows="1" placeholder="Message" required maxlength="2000" aria-label="Message"></textarea>
			<button class="send-btn" aria-label="Send"><?= icon('send') ?></button>
		</div>
		<div class="counter">0 characters</div>
	</form>
	<?php return (string)ob_get_clean();
}

/* initial for names, last two digits for numbers; the colour follows the sender */
function avatar(string $sender): string
{
	$t = preg_match('/^\+?[0-9]+$/', $sender) ? substr($sender, -2) : mb_strtoupper(mb_substr($sender, 0, 1));
	return '<span class="avatar c' . (crc32($sender) % 6) . '">' . h($t) . '</span>';
}

function empty_state(string $ic, string $title, string $text, string $cta = ''): string
{
	return '<div class="empty"><span class="empty-ic">' . icon($ic) . '</span><h3>' . h($title) . '</h3><p>' . h($text) . '</p>' . $cta . '</div>';
}

function confirm_form(string $a, array $fields, string $label, string $question, string $cls = 'btn ghost danger', string $remove = ''): string
{
	$o = '<form method="post" data-confirm="' . h($question) . '"' . ($remove ? ' data-remove="' . h($remove) . '"' : '') . '>'
		. csrf_field() . '<input type="hidden" name="a" value="' . h($a) . '">';
	foreach ($fields as $k => $v)
		$o .= '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">';
	return $o . '<button class="' . $cls . '" aria-label="' . h(strip_tags($label) ?: $question) . '">' . $label . '</button></form>';
}

$self_url = (empty($_SERVER['HTTPS']) ? 'http' : 'https') . '://' . ($_SERVER['HTTP_HOST'] ?? 'your-server')
	. rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');

/* ---------- pages ---------- */

switch ($page) {

case 'dashboard': {
	$devs = devices_all();
	layout_start('dashboard', 'Home', '', '<a class="icon-btn" href="?p=inbox&amp;peer=__new" data-title="New message" aria-label="New message">' . icon('pen') . '</a>');
	if (!$devs) {
		echo empty_state('router', 'Connect your router', 'Add the router once and its SMS will start arriving here.',
			'<a class="btn primary" href="?p=devices" data-title="Routers">' . icon('plus') . 'Add router</a>');
		layout_end();
		break;
	}
	echo '<div class="heroes' . (count($devs) > 1 ? ' many' : '') . '">';
	foreach ($devs as $d) echo device_hero($d);
	echo '</div>';
	$c = db()->query("SELECT
		(SELECT COUNT(*) FROM sg_messages WHERE is_read = 0) AS unread,
		(SELECT COUNT(*) FROM sg_messages WHERE received_at >= " . (is_sqlite() ? "datetime('now','-1 day')" : "UTC_TIMESTAMP() - INTERVAL 1 DAY") . ") AS today,
		(SELECT COUNT(*) FROM sg_jobs WHERE status IN ('queued','sent_to_device','pushing')) AS pending,
		(SELECT COUNT(*) FROM sg_jobs WHERE status = 'failed') AS failed")->fetch();
	?>
	<div class="facts">
		<a href="?p=inbox" data-title="Messages"><span class="fact-ic"><?= icon('mail') ?></span><b><?= (int)$c['unread'] ?></b><span>Unread</span></a>
		<a href="?p=inbox" data-title="Messages"><span class="fact-ic"><?= icon('in') ?></span><b><?= (int)$c['today'] ?></b><span>Last 24 hours</span></a>
		<a href="?p=jobs" data-title="Outbox"><span class="fact-ic"><?= icon('clock') ?></span><b><?= (int)$c['pending'] ?></b><span>Waiting to send</span></a>
		<a href="?p=jobs" data-title="Outbox" class="<?= $c['failed'] ? 'bad' : '' ?>"><span class="fact-ic"><?= icon('alert') ?></span><b><?= (int)$c['failed'] ?></b><span>Failed</span></a>
	</div>
	<div class="cols">
		<section class="panel">
			<div class="panel-head"><h2>Latest messages</h2><a href="?p=inbox" class="link" data-title="Messages">See all</a></div>
			<?php $rows = db()->query('SELECT * FROM sg_messages ORDER BY id DESC LIMIT 6')->fetchAll();
			if (!$rows) echo '<p class="muted pad">Nothing received yet. New SMS show up here within seconds.</p>';
			foreach ($rows as $m): ?>
			<a class="row-link <?= $m['is_read'] ? '' : 'unread' ?>" href="?<?= h(http_build_query(['p' => 'inbox', 'peer' => $m['sender'], 'd' => $m['device_id']])) ?>" data-title="<?= h($m['sender']) ?>">
				<?= avatar($m['sender']) ?>
				<span class="row-main"><span class="row-title"><b><?= h($m['sender']) ?></b><?= dev_tag($m['device_id']) ?></span><span class="snippet"><?= h(mb_strimwidth($m['body'], 0, 90, '…')) ?></span></span>
				<time><?= h(local_time($m['received_at'], 'H:i')) ?></time>
			</a>
			<?php endforeach; ?>
		</section>
		<section class="panel">
			<div class="panel-head"><h2>Send an SMS</h2></div>
			<div class="pad"><?= compose_form('dashboard') ?></div>
		</section>
	</div>
	<?php layout_end();
	break;
}

case 'inbox': {
	$q = trim((string)($_GET['q'] ?? ''));
	$peer = (string)($_GET['peer'] ?? '');
	$dev = (string)($_GET['dev'] ?? '');            // list filter
	$cd = (string)($_GET['d'] ?? '');               // router of the open conversation
	if (!isset(dev_names()[$dev])) $dev = '';
	if (!isset(dev_names()[$cd])) $cd = '';
	$keep = ['dev' => $dev, 'q' => $q];
	$title = $peer === '__new' ? 'New message' : ($peer !== '' ? $peer : 'Messages');
	layout_start('inbox', $title, $peer !== '' ? '?' . http_build_query(['p' => 'inbox'] + array_filter($keep, 'strlen')) : '',
		$peer === '' ? '<a class="icon-btn" href="?p=inbox&amp;peer=__new" data-title="New message" aria-label="New message">' . icon('pen') . '</a>' : '');

	$where = []; $args = [];
	if ($dev !== '') { $where[] = 'device_id = ?'; $args[] = $dev; }
	if ($q !== '') { $where[] = '(sender LIKE ? OR body LIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; }
	$st = db()->prepare('SELECT device_id, sender, MAX(id) AS last_id, SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread
		FROM sg_messages' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' GROUP BY device_id, sender ORDER BY last_id DESC LIMIT 200');
	$st->execute($args);
	$threads = $st->fetchAll();
	$last = db()->prepare('SELECT body, received_at FROM sg_messages WHERE id = ?');
	?>
	<div class="chat <?= $peer !== '' ? 'open' : '' ?>">
	<div class="threads">
		<div class="threads-top">
			<form class="search" role="search"><input type="hidden" name="p" value="inbox"><?php if ($dev !== ''): ?><input type="hidden" name="dev" value="<?= h($dev) ?>"><?php endif; ?><?= icon('search') ?><input name="q" type="search" value="<?= h($q) ?>" placeholder="Search number or text" aria-label="Search"></form>
			<?= dev_filter('inbox', $dev, ['q' => $q]) ?>
		</div>
		<?php foreach ($threads as $t): $last->execute([$t['last_id']]); $l = $last->fetch();
			$href = '?' . http_build_query(['p' => 'inbox', 'peer' => $t['sender'], 'd' => $t['device_id']] + array_filter($keep, 'strlen')); ?>
		<a class="row-link <?= ($peer === $t['sender'] && ($cd === '' || $cd === $t['device_id'])) ? 'sel' : '' ?> <?= $t['unread'] ? 'unread' : '' ?>" href="<?= h($href) ?>" data-title="<?= h($t['sender']) ?>">
			<?= avatar($t['sender']) ?>
			<span class="row-main"><span class="row-title"><b><?= h($t['sender']) ?></b><?= $dev === '' ? dev_tag($t['device_id']) : '' ?></span><span class="snippet"><?= h(mb_strimwidth($l['body'] ?? '', 0, 70, '…')) ?></span></span>
			<span class="row-side"><time><?= h(local_time($l['received_at'] ?? null, 'd M')) ?></time><?php if ($t['unread']): ?><b class="badge"><?= (int)$t['unread'] ?></b><?php endif; ?></span>
		</a>
		<?php endforeach;
		if (!$threads) echo $q !== '' ? '<p class="muted pad">Nothing matches “' . h($q) . '”.</p>' : empty_state('inbox', 'No messages yet', 'SMS your routers receive will appear here.'); ?>
	</div>
	<div class="conversation">
	<?php if ($peer === '__new'): ?>
		<div class="conv-new"><h2>New message</h2><?= compose_form('inbox') ?></div>
	<?php elseif ($peer !== ''):
		$st = db()->prepare('SELECT * FROM sg_messages WHERE sender = ?' . ($cd !== '' ? ' AND device_id = ?' : '') . ' ORDER BY id');
		$st->execute($cd !== '' ? [$peer, $cd] : [$peer]);
		$msgs = $st->fetchAll();
		$st = db()->prepare("SELECT * FROM sg_jobs WHERE type = 'sms' AND target = ?" . ($cd !== '' ? ' AND device_id = ?' : '') . ' ORDER BY id');
		$st->execute($cd !== '' ? [$peer, $cd] : [$peer]);
		$sent = $st->fetchAll();
		$all = [];
		foreach ($msgs as $m) $all[] = ['in', $m['received_at'], $m];
		foreach ($sent as $j) $all[] = ['out', $j['created_at'], $j];
		usort($all, function ($a, $b) { return strcmp($a[1], $b[1]); });
		$reply_dev = $cd ?: (string)($msgs ? $msgs[count($msgs) - 1]['device_id'] : (default_device()['id'] ?? ''));
		?>
		<div class="conv-head" data-peer="<?= h($peer) ?>" data-dev="<?= h($cd) ?>"><?= avatar($peer) ?><span class="row-main"><b><?= h($peer) ?></b><span class="muted"><?= count($all) ?> messages<?= multi_dev() && $reply_dev !== '' ? ', via ' . h(dev_names()[$reply_dev] ?? $reply_dev) : '' ?></span></span></div>
		<div class="bubbles">
		<?php $day = null; foreach ($all as [$dir, $ts, $m]):
			$d = local_time($ts, 'd M Y'); if ($d !== $day) { echo '<div class="day">' . h($d) . '</div>'; $day = $d; } ?>
			<div class="bubble <?= $dir ?>">
				<div class="text"><?= nl2br(h($m['body'])) ?></div>
				<div class="meta"><?= $cd === '' ? dev_tag($m['device_id']) : '' ?><time><?= h(local_time($ts, 'H:i')) ?></time>
				<?php if ($dir === 'out'): ?><?= job_pill($m['status']) ?><?php if ($m['error']): ?><span class="err-text"><?= h($m['error']) ?></span><?php endif; ?>
				<?php else: ?><?= $m['partial'] ? '<span class="pill wait">Incomplete</span>' : '' ?>
					<?= confirm_form('delete_msg', ['id' => (int)$m['id'], 'peer' => $peer, 'd' => $cd], icon('trash'), 'Delete this message from the server?', 'bubble-del', '.bubble') ?>
				<?php endif; ?></div>
			</div>
		<?php endforeach; ?>
		</div>
		<?php if (valid_number($peer)) echo '<div class="conv-compose">' . compose_form('inbox', $peer, $peer, $reply_dev) . '</div>';
		else echo '<p class="muted pad center small">This sender uses a name, so it cannot receive replies.</p>'; ?>
	<?php else: ?>
		<?= empty_state('chat', 'Pick a conversation', 'Or start a new message with the pen button.') ?>
	<?php endif; ?>
	</div></div>
	<?php layout_end();
	break;
}

case 'ussd': {
	layout_start('ussd', 'USSD');
	$presets = array_filter(array_map('trim', explode(',', (string)setting('ussd_presets', '*566#,*121#,*2#'))));
	?>
	<div class="cols">
	<section class="panel ussd-panel" id="ussd">
		<div class="screen" id="ussd-log"><p class="hint">Dial a code to check your balance or open the operator menu. When the network asks a question, type the option number and send it.</p></div>
		<form class="dial" id="ussd-form"><?= csrf_field() ?><?= device_select() ?>
			<input name="code" id="ussd-code" inputmode="tel" placeholder="*566#" required pattern="[0-9*#+]{1,64}" autocomplete="off" aria-label="USSD code">
			<button class="btn primary">Dial</button>
		</form>
		<div class="chips"><?php foreach ($presets as $p): ?><button type="button" class="chip" data-code="<?= h($p) ?>"><?= h($p) ?></button><?php endforeach; ?>
			<button type="button" class="chip ghost" id="ussd-cancel"><?= icon('x') ?>End session</button></div>
	</section>
	<section class="panel"><div class="panel-head"><h2>Recent codes</h2></div>
	<?php $rows = db()->query("SELECT * FROM sg_jobs WHERE type = 'ussd' ORDER BY id DESC LIMIT 15")->fetchAll();
	if (!$rows) echo '<p class="muted pad">Codes you dial appear here with their answers.</p>';
	foreach ($rows as $j): $r = json_decode((string)$j['result'], true); ?>
		<div class="log-row"><div class="log-top"><b class="code"><?= h($j['target']) ?></b><?= dev_tag($j['device_id']) ?><?= job_pill($j['status'], 'ussd') ?><time><?= h(local_time($j['created_at'], 'd M, H:i')) ?></time></div>
		<div class="log-text"><?= h($r['text'] ?? $j['error'] ?? '') ?></div></div>
	<?php endforeach; ?></section>
	</div>
	<?php layout_end();
	break;
}

case 'jobs': {
	$dev = (string)($_GET['dev'] ?? '');
	if (!isset(dev_names()[$dev])) $dev = '';
	layout_start('jobs', 'Outbox');
	$st = db()->prepare('SELECT * FROM sg_jobs' . ($dev !== '' ? ' WHERE device_id = ?' : '') . ' ORDER BY id DESC LIMIT 200');
	$st->execute($dev !== '' ? [$dev] : []);
	$rows = $st->fetchAll();
	echo dev_filter('jobs', $dev);
	?>
	<section class="panel">
	<?php foreach ($rows as $j): $r = json_decode((string)$j['result'], true); ?>
		<div class="log-row">
			<div class="log-top"><span class="kind"><?= icon($j['type'] === 'sms' ? 'send' : 'ussd') ?></span><b><?= h($j['target'] ?: $j['type']) ?></b><?= $dev === '' ? dev_tag($j['device_id']) : '' ?><?= job_pill($j['status'], $j['type']) ?><time><?= h(local_time($j['created_at'], 'd M, H:i')) ?></time></div>
			<div class="log-text"><?= h($j['type'] === 'sms' ? (string)$j['body'] : ($r['text'] ?? '')) ?></div>
			<?php if ($j['error']): ?><div class="err-text"><?= h($j['error']) ?></div><?php endif; ?>
			<div class="log-meta">#<?= (int)$j['id'] ?> from <?= h($j['source']) ?><?= $j['app_ref'] ? ', ref ' . h($j['app_ref']) : '' ?></div>
		</div>
	<?php endforeach;
	if (!$rows) echo empty_state('outbox', 'Nothing sent yet', 'SMS and USSD you send from here, Telegram or the API are listed with their status.'); ?>
	</section>
	<?php layout_end();
	break;
}

case 'devices': {
	$devs = devices_all();
	$edit = isset($_GET['edit']) ? device_get((string)$_GET['edit']) : null;
	$adding = isset($_GET['add']) || !$devs;
	layout_start('devices', $edit ? 'Edit router' : ($adding && $devs ? 'Add router' : 'Routers'), ($edit || ($adding && $devs)) ? '?p=devices' : '',
		(!$edit && !$adding) ? '<a class="icon-btn" href="?p=devices&amp;add=1" data-title="Add router" aria-label="Add router">' . icon('plus') . '</a>' : '');
	if ($edit || $adding): ?>
	<section class="panel narrow">
		<ol class="steps">
			<li>On the router open <b>Modem → SMS &amp; USSD → Settings → Server API</b>.</li>
			<li>Set <b>Server API URL</b> to <button type="button" class="copy" data-copy="<?= h($self_url) ?>/api.php"><?= h($self_url) ?>/api.php<?= icon('copy') ?></button></li>
			<li>Copy the router's <b>Device ID</b> and <b>Shared secret</b> here, then press <b>Test server</b> on the router.</li>
		</ol>
		<form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="a" value="device_save">
			<label class="field"><span>Device ID</span><input name="id" value="<?= h($edit['id'] ?? '') ?>" <?= $edit ? 'readonly' : '' ?> required pattern="[A-Za-z0-9._-]{3,64}" placeholder="lt500e-xxxxxxxxxxxx"></label>
			<label class="field"><span>Name</span><input name="name" value="<?= h($edit['name'] ?? '') ?>" placeholder="Office router"></label>
			<label class="field"><span>Shared secret</span><input name="secret" value="<?= h($edit['secret'] ?? '') ?>" required minlength="16" autocomplete="off"></label>
			<label class="field"><span>Notes</span><textarea name="notes" rows="4" maxlength="4000" placeholder="SIM number, what this router is used for, recharge date…"><?= h($edit['notes'] ?? '') ?></textarea></label>
			<label class="field"><span>How jobs reach the router</span><select name="mode">
				<?php foreach (['pull' => 'Router fetches them (works everywhere)', 'push' => 'Server sends them (router needs a public IP)', 'both' => 'Server sends them, router also fetches'] as $k => $v): ?>
				<option value="<?= $k ?>" <?= ($edit['mode'] ?? 'pull') === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
			<label class="field"><span>Router address for push</span><input name="push_url" value="<?= h($edit['push_url'] ?? '') ?>" placeholder="http://PUBLIC-IP:8765/cgi-bin/api"></label>
			<button class="btn primary"><?= $edit ? 'Save changes' : 'Add router' ?></button>
		</form>
	</section>
	<?php else: ?>
	<div class="grid-cards">
	<?php foreach ($devs as $d): $st = json_decode((string)$d['status_json'], true) ?: []; $on = device_online($d); ?>
	<article class="card device <?= $on ? 'is-on' : 'is-off' ?>">
		<header class="device-top">
			<span class="dev-ic"><?= icon('router') ?></span>
			<span class="row-main"><b><?= h($d['name'] ?: $d['id']) ?></b><span class="muted small"><?= h($d['id']) ?></span></span>
			<span class="state"><span class="dot"></span><?= $on ? 'Online' : 'Offline' ?></span>
		</header>
		<div class="device-signal"><?= signal_bars(isset($st['quality']) ? (int)$st['quality'] : null) ?>
			<span><b><?= isset($st['dbm']) ? h((string)$st['dbm']) . ' dBm' : 'No signal data' ?></b><span class="muted"><?= h(trim(($st['operator'] ?? '') . ' ' . ($st['tech'] ?? ''))) ?></span></span></div>
		<dl class="kv">
			<div><dt>Last check-in</dt><dd><?= h(ago($d['last_seen'])) ?></dd></div>
			<div><dt>SIM storage</dt><dd><?= h((string)($st['storage_used'] ?? '?')) ?> of <?= h((string)($st['storage_total'] ?? '?')) ?></dd></div>
			<div><dt>Jobs</dt><dd><?= h(['pull' => 'Router fetches', 'push' => 'Server sends', 'both' => 'Both'][$d['mode']] ?? $d['mode']) ?></dd></div>
			<div><dt>Version</dt><dd><?= h($d['version'] ?: '–') ?></dd></div>
		</dl>
		<form method="post" class="notes" data-autosave>
			<?= csrf_field() ?><input type="hidden" name="a" value="device_notes"><input type="hidden" name="id" value="<?= h($d['id']) ?>">
			<label><span class="notes-label"><?= icon('note') ?>Notes<em data-save-state></em></span>
			<textarea name="notes" rows="3" maxlength="4000" placeholder="SIM number, what this router is used for, recharge date…"><?= h((string)($d['notes'] ?? '')) ?></textarea></label>
		</form>
		<div class="actions">
			<a class="btn small ghost" href="?p=devices&amp;edit=<?= urlencode($d['id']) ?>" data-title="Edit router"><?= icon('edit') ?>Edit</a>
			<?php if ($d['push_url']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="device_ping"><input type="hidden" name="id" value="<?= h($d['id']) ?>"><button class="btn small ghost"><?= icon('bolt') ?>Test push</button></form><?php endif; ?>
			<?= confirm_form('device_delete', ['id' => $d['id']], icon('trash') . 'Remove', 'Remove this router? Its messages stay.', 'btn small ghost danger') ?>
		</div>
	</article>
	<?php endforeach; ?>
	<a class="card add-card" href="?p=devices&amp;add=1" data-title="Add router"><span class="dev-ic"><?= icon('plus') ?></span><b>Add router</b><span class="muted small">Connect another LT500E</span></a>
	</div>
	<?php endif;
	layout_end();
	break;
}

case 'api': {
	layout_start('api', 'API & webhook');
	$new = $_SESSION['new_key'] ?? null; unset($_SESSION['new_key']);
	$keys = db()->query('SELECT * FROM sg_api_keys ORDER BY id DESC')->fetchAll();
	$base = $self_url . '/api.php';
	?>
	<?php if ($new): ?><div class="notice ok"><b>Copy your new key now.</b> It is shown only once.<button type="button" class="copy" data-copy="<?= h($new) ?>"><?= h($new) ?><?= icon('copy') ?></button></div><?php endif; ?>
	<div class="cols">
	<section class="panel"><div class="panel-head"><h2>API keys</h2></div>
		<p class="muted pad-x">Let your own apps and websites send SMS and USSD through your routers.</p>
		<form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="a" value="key_create"><input name="name" placeholder="Name, e.g. Shop website" aria-label="Key name"><button class="btn primary"><?= icon('plus') ?>Create key</button></form>
		<?php foreach ($keys as $k): ?><div class="log-row flat"><div class="log-top"><span class="kind"><?= icon('key') ?></span><b><?= h($k['name']) ?></b><span class="muted small"><?= h($k['key_prefix']) ?>…, used <?= h(ago($k['last_used'])) ?></span>
			<?= confirm_form('key_delete', ['id' => (int)$k['id']], 'Revoke', 'Revoke this key? Apps using it stop working.', 'btn small ghost danger') ?></div></div>
		<?php endforeach; if (!$keys) echo '<p class="muted pad">No keys yet.</p>'; ?>
	</section>
	<section class="panel"><div class="panel-head"><h2>Webhook</h2></div>
		<p class="muted pad-x">Each new SMS is sent as JSON to this address the moment it arrives.</p>
		<form method="post" class="form pad"><?= csrf_field() ?><input type="hidden" name="a" value="webhook_save">
			<label class="field"><span>Address</span><input name="webhook_url" type="url" value="<?= h(setting('webhook_url', '')) ?>" placeholder="https://example.com/sms-hook"></label>
			<div class="field"><span>Signing secret</span><button type="button" class="copy" data-copy="<?= h(setting('webhook_secret', '')) ?>"><?= h(setting('webhook_secret', '')) ?><?= icon('copy') ?></button></div>
			<p class="muted small">Check <code>X-SMSGate-Signature</code> = HMAC-SHA256(secret, timestamp + "\n" + body).</p>
			<button class="btn primary">Save webhook</button></form>
	</section>
	</div>
	<section class="panel"><div class="panel-head"><h2>Examples</h2></div><div class="pad">
	<p class="muted small">Send the key as <code>Authorization: Bearer KEY</code>. Add <code>device=ID</code> when you have more than one router.</p>
<pre><code># send an SMS
curl -H "Authorization: Bearer KEY" -d action=send --data-urlencode "to=+8801XXXXXXXXX" --data-urlencode "text=Hello" <?= h($base) ?>

# dial USSD, then read the job for the answer
curl -H "Authorization: Bearer KEY" -d action=ussd --data-urlencode "code=*566#" <?= h($base) ?>

curl -H "Authorization: Bearer KEY" "<?= h($base) ?>?action=job&amp;id=JOB_ID"

# messages received after a given id
curl -H "Authorization: Bearer KEY" "<?= h($base) ?>?action=messages&amp;since_id=0&amp;limit=50"</code></pre>
	<p class="muted small">A job goes <code>queued</code> → <code>sent_to_device</code> (or <code>pushing</code>) → <code>done</code> or <code>failed</code>. A USSD answer is in <code>job.result.text</code>; <code>job.result.session = 1</code> means the network expects a reply.</p>
	</div></section>
	<?php layout_end();
	break;
}

case 'events': {
	layout_start('events', 'Activity', '', confirm_form('events_clear', [], icon('trash'), 'Clear the activity log?', 'icon-btn'));
	$rows = db()->query('SELECT * FROM sg_events ORDER BY id DESC LIMIT 300')->fetchAll();
	?>
	<section class="panel">
	<?php $day = null; foreach ($rows as $e):
		$d = local_time($e['created_at'], 'd M Y'); if ($d !== $day) { echo '<div class="day">' . h($d) . '</div>'; $day = $d; } ?>
		<div class="log-row flat"><div class="log-top"><span class="pill"><?= h($e['type']) ?></span><?= $e['device_id'] ? (multi_dev() ? dev_tag($e['device_id']) : '<span class="muted small">' . h((string)$e['device_id']) . '</span>') : '' ?><time><?= h(local_time($e['created_at'], 'H:i:s')) ?></time></div>
		<div class="log-text small muted"><?= h($e['data']) ?></div></div>
	<?php endforeach; if (!$rows) echo empty_state('activity', 'Nothing logged yet', 'Router check-ins, forwarded messages and errors are listed here.'); ?>
	</section>
	<?php layout_end();
	break;
}

case 'settings': {
	layout_start('settings', 'Settings');
	?>
	<section class="panel"><div class="panel-head"><h2>Appearance</h2></div>
		<div class="pad"><div class="segmented" role="group" aria-label="Theme">
		<?php foreach (['light' => ['sun', 'Light'], 'dark' => ['moon', 'Dark'], 'auto' => ['auto', 'Auto']] as $k => [$ic, $l]): ?>
			<button type="button" data-theme-set="<?= $k ?>" class="<?= theme() === $k ? 'on' : '' ?>"><?= icon($ic) ?><?= h($l) ?></button>
		<?php endforeach; ?></div></div>
	</section>
	<section class="panel" data-install-panel hidden><div class="panel-head"><h2>App</h2></div>
		<div class="pad"><p class="muted">Install SMS Gateway on this device to open it from the home screen, full screen.</p>
		<button type="button" class="btn primary" data-install><?= icon('download') ?>Install app</button></div>
	</section>
	<div class="cols">
	<section class="panel"><div class="panel-head"><h2>USSD shortcuts</h2></div>
		<form method="post" class="form pad"><?= csrf_field() ?><input type="hidden" name="a" value="presets">
		<label class="field"><span>Codes, separated by commas</span><input name="presets" value="<?= h(setting('ussd_presets', '*566#,*121#,*2#')) ?>" placeholder="*566#, *121#"></label>
		<button class="btn primary">Save shortcuts</button></form>
	</section>
	<section class="panel"><div class="panel-head"><h2>Password</h2></div>
		<form method="post" class="form pad"><?= csrf_field() ?><input type="hidden" name="a" value="password">
		<label class="field"><span>Current password</span><input name="old" type="password" required autocomplete="current-password"></label>
		<label class="field"><span>New password, 8 characters or more</span><input name="new" type="password" required minlength="8" autocomplete="new-password"></label>
		<button class="btn primary">Change password</button></form>
	</section>
	</div>
	<p class="about">SMS Gateway <?= SG_VERSION ?>, PHP <?= h(PHP_VERSION) ?>, <?= h(db_driver()) ?>. <a href="?p=logout" data-native>Sign out</a></p>
	<?php layout_end();
	break;
}

default:
	go('dashboard');
}
