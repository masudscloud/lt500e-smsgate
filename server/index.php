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
	$p = [
		'home'     => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20h5v-6h4v6h5V9.5"/>',
		'chat'     => '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9.5h8M8 12.5h5"/>',
		'keypad'   => '<rect x="5" y="2.5" width="14" height="19" rx="3"/><circle cx="9" cy="8" r=".9"/><circle cx="12" cy="8" r=".9"/><circle cx="15" cy="8" r=".9"/><circle cx="9" cy="12" r=".9"/><circle cx="12" cy="12" r=".9"/><circle cx="15" cy="12" r=".9"/><path d="M10 17h4"/>',
		'send'     => '<path d="M21 3 10 14"/><path d="M21 3 14.5 21l-4.5-7-7-4.5z"/>',
		'more'     => '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
		'router'   => '<rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 16.5h.01M11 16.5h.01"/><path d="M17 13V9"/><path d="M14 6.5a4.5 4.5 0 0 1 6 0"/><path d="M12 4a8 8 0 0 1 10 0"/>',
		'key'      => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9"/><path d="m16 7 3 3M18 5l2 2"/>',
		'activity' => '<path d="M3 12h4l3-7 4 14 3-7h4"/>',
		'sliders'  => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
		'logout'   => '<path d="M15 4h4v16h-4"/><path d="M10 8l-4 4 4 4M6 12h10"/>',
		'plus'     => '<path d="M12 5v14M5 12h14"/>',
		'pen'      => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>',
		'trash'    => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
		'back'     => '<path d="M15 5l-7 7 7 7"/>',
		'search'   => '<circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/>',
		'copy'     => '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a1 1 0 0 0-1-1H5a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h3"/>',
		'check'    => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
		'x'        => '<path d="M6 6l12 12M18 6 6 18"/>',
		'sun'      => '<circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.3 5.3l1.4 1.4M17.3 17.3l1.4 1.4M5.3 18.7l1.4-1.4M17.3 6.7l1.4-1.4"/>',
		'moon'     => '<path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>',
		'auto'     => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
		'download' => '<path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 19h16"/>',
		'refresh'  => '<path d="M20 11a8 8 0 0 0-14.5-4.5L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.5 4.5L20 16"/><path d="M20 20v-4h-4"/>',
		'bolt'     => '<path d="M13 3 5 14h6l-1 7 8-11h-6z"/>',
		'inbox'    => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5 5h14l2 8v6H3v-6z"/>',
		'lock'     => '<rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8 10.5V7a4 4 0 0 1 8 0v3.5"/>',
	];
	$out = '<svg width="0" height="0" style="position:absolute" aria-hidden="true">';
	foreach ($p as $k => $d)
		$out .= '<symbol id="i-' . $k . '" viewBox="0 0 24 24">' . $d . '</symbol>';
	return $out . '</svg>';
}

function head_tags(string $title): string
{
	return '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
		. '<title>' . h($title) . '</title>'
		. '<meta name="theme-color" content="#0f7b6c">'
		. '<link rel="manifest" href="manifest.webmanifest">'
		. '<link rel="icon" href="assets/icons/icon.svg" type="image/svg+xml">'
		. '<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">'
		. '<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">'
		. '<link rel="preload" href="assets/fonts/manrope.woff2" as="font" type="font/woff2" crossorigin>'
		. '<link rel="stylesheet" href="assets/app.css?v=' . SG_VERSION . '">';
}

function flash_html(): string
{
	$f = flash();
	return $f ? '<div class="flash" data-kind="' . h($f[0]) . '" hidden>' . h($f[1]) . '</div>' : '';
}

function render_auth(string $mode): void
{
	?><!doctype html><html lang="en" data-theme="<?= theme() ?>"><head><?= head_tags('SMS Gateway') ?></head>
	<body class="auth" data-page="auth"><?= icon_sprite() ?>
	<form method="post" class="auth-card" data-native>
		<div class="logo"><img src="assets/icons/icon.svg" alt="" width="48" height="48"></div>
		<h1><?= $mode === 'setup' ? 'Set up your gateway' : 'Sign in' ?></h1>
		<p class="muted"><?= $mode === 'setup' ? 'Create the account you will use to manage your router.' : 'Manage the SMS and USSD of your router.' ?></p>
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
	'ussd'      => ['keypad', 'USSD'],
	'jobs'      => ['send', 'Outbox'],
];
const NAV_MANAGE = [
	'devices'  => ['router', 'Routers'],
	'api'      => ['key', 'API & webhook'],
	'events'   => ['activity', 'Activity'],
	'settings' => ['sliders', 'Settings'],
];

function nav_link(string $p, array $it, string $cur, string $extra = ''): string
{
	return '<a href="?p=' . $p . '" data-nav="' . $p . '"' . ($p === $cur ? ' class="on" aria-current="page"' : '') . '>'
		. icon($it[0]) . '<span>' . h($it[1]) . '</span>' . $extra . '</a>';
}

/* $back: link shown as a back arrow in the top bar (mobile drill-down) */
function layout_start(string $cur, string $title, string $back = '', string $action = ''): void
{
	$unread = (int)db()->query('SELECT COUNT(*) FROM sg_messages WHERE is_read = 0')->fetchColumn();
	$badge = '<b class="badge" data-unread' . ($unread ? '' : ' hidden') . '>' . $unread . '</b>';
	?><!doctype html><html lang="en" data-theme="<?= theme() ?>"><head><?= head_tags($title . ' – SMS Gateway') ?>
	<meta name="csrf" content="<?= h(csrf()) ?>"></head>
	<body data-page="<?= h($cur) ?>"><?= icon_sprite() ?>
	<div id="progress"></div>
	<aside class="side">
		<a class="brand" href="?p=dashboard"><img src="assets/icons/icon.svg" alt="" width="28" height="28"><span>SMS Gateway</span></a>
		<nav class="side-nav">
			<?php foreach (NAV_MAIN as $p => $it) echo nav_link($p, $it, $cur, $p === 'inbox' ? $badge : ''); ?>
			<div class="group">Manage</div>
			<?php foreach (NAV_MANAGE as $p => $it) echo nav_link($p, $it, $cur); ?>
		</nav>
		<a class="side-out" href="?p=logout" data-native><?= icon('logout') ?><span>Sign out</span></a>
	</aside>
	<div class="shell">
		<header class="bar">
			<?php if ($back): ?><a class="icon-btn back" href="<?= h($back) ?>" aria-label="Back"><?= icon('back') ?></a><?php endif; ?>
			<h1><?= h($title) ?></h1>
			<div class="bar-actions"><?= $action ?></div>
		</header>
		<main id="view"><?= flash_html() ?>
	<?php
}

function layout_end(): void
{
	global $page;
	$cur = (string)$page;
	?>
		</main>
	</div>
	<nav class="tabbar" aria-label="Main">
		<?php foreach (NAV_MAIN as $p => $it) {
			$badge = '';
			if ($p === 'inbox') {
				$n = (int)db()->query('SELECT COUNT(*) FROM sg_messages WHERE is_read = 0')->fetchColumn();
				$badge = '<b class="badge" data-unread' . ($n ? '' : ' hidden') . '>' . $n . '</b>';
			}
			echo nav_link($p, $it, $cur, $badge);
		} ?>
		<button type="button" class="more<?= isset(NAV_MANAGE[$cur]) ? ' on' : '' ?>" data-sheet="more"><?= icon('more') ?><span>More</span></button>
	</nav>
	<div class="sheet" id="sheet-more" hidden>
		<div class="sheet-card" role="dialog" aria-label="More">
			<div class="grip"></div>
			<?php foreach (NAV_MANAGE as $p => $it) echo nav_link($p, $it, $cur); ?>
			<button type="button" class="install" data-install hidden><?= icon('download') ?><span>Install app</span></button>
			<a href="?p=logout" data-native><?= icon('logout') ?><span>Sign out</span></a>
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

/* the big status strip on Home */
function device_hero(array $d): string
{
	$st = json_decode((string)$d['status_json'], true) ?: [];
	$on = device_online($d);
	$used = (int)($st['storage_used'] ?? 0); $total = (int)($st['storage_total'] ?? 0);
	$pct = $total ? min(100, (int)round($used * 100 / $total)) : 0;
	ob_start(); ?>
	<section class="hero <?= $on ? '' : 'off' ?>">
		<div class="hero-signal"><?= signal_bars(isset($st['quality']) ? (int)$st['quality'] : null, 'big') ?>
			<div><div class="dbm"><?= isset($st['dbm']) ? h((string)$st['dbm']) : '–' ?><small> dBm</small></div>
			<div class="op"><?= h($st['operator'] ?? 'No network') ?> <?= h($st['tech'] ?? '') ?></div></div></div>
		<dl class="hero-facts">
			<div><dt>Router</dt><dd><?= h($d['name'] ?: $d['id']) ?></dd></div>
			<div><dt>Status</dt><dd><span class="dot <?= $on ? 'ok' : 'err' ?>"></span><?= $on ? 'Online' : 'Offline' ?>, <?= h(ago($d['last_seen'])) ?></dd></div>
			<div><dt>SIM storage</dt><dd><span class="meter"><span style="width:<?= $pct ?>%"></span></span> <?= $used ?>/<?= $total ?: '?' ?></dd></div>
			<?php if (!empty($st['band'])): ?><div><dt>Band</dt><dd><?= h($st['band']) ?></dd></div><?php endif; ?>
		</dl>
	</section>
	<?php return (string)ob_get_clean();
}

function job_pill(string $s): string
{
	$map = ['queued' => 'wait', 'sent_to_device' => 'wait', 'pushing' => 'wait', 'done' => 'ok', 'failed' => 'err'];
	$label = ['queued' => 'Queued', 'sent_to_device' => 'On router', 'pushing' => 'On router', 'done' => 'Done', 'failed' => 'Failed'];
	return '<span class="pill ' . ($map[$s] ?? '') . '">' . h($label[$s] ?? $s) . '</span>';
}

function device_select(): string
{
	$devs = devices_all();
	if (count($devs) < 2)
		return '';
	$o = '<select name="device" aria-label="Router">';
	foreach ($devs as $d)
		$o .= '<option value="' . h($d['id']) . '">' . h($d['name'] ?: $d['id']) . '</option>';
	return $o . '</select>';
}

function compose_form(string $back, string $to = '', string $peer = ''): string
{
	ob_start(); ?>
	<form method="post" class="compose" data-counter>
		<?= csrf_field() ?><input type="hidden" name="a" value="send"><input type="hidden" name="back" value="<?= h($back) ?>">
		<?php if ($peer !== ''): ?><input type="hidden" name="peer" value="<?= h($peer) ?>"><input type="hidden" name="to" value="<?= h($to) ?>">
		<?php else: ?><input name="to" type="tel" inputmode="tel" placeholder="Number, e.g. +8801XXXXXXXXX" value="<?= h($to) ?>" required pattern="\s*\+?[0-9 ]{3,24}\s*" aria-label="Number"><?php endif; ?>
		<?= device_select() ?>
		<div class="compose-row">
			<textarea name="text" rows="1" placeholder="Message" required maxlength="2000" aria-label="Message"></textarea>
			<button class="send-btn" aria-label="Send"><?= icon('send') ?></button>
		</div>
		<div class="counter">0 characters</div>
	</form>
	<?php return (string)ob_get_clean();
}

/* initial for names, last two digits for numbers */
function avatar(string $sender): string
{
	$t = preg_match('/^\+?[0-9]+$/', $sender) ? substr($sender, -2) : mb_strtoupper(mb_substr($sender, 0, 1));
	return '<span class="avatar">' . h($t) . '</span>';
}

function empty_state(string $ic, string $title, string $text, string $cta = ''): string
{
	return '<div class="empty">' . icon($ic, 'empty-ic') . '<h3>' . h($title) . '</h3><p>' . h($text) . '</p>' . $cta . '</div>';
}

function confirm_form(string $a, array $fields, string $label, string $question, string $cls = 'btn ghost danger'): string
{
	$o = '<form method="post" data-confirm="' . h($question) . '">' . csrf_field() . '<input type="hidden" name="a" value="' . h($a) . '">';
	foreach ($fields as $k => $v)
		$o .= '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">';
	return $o . '<button class="' . $cls . '">' . $label . '</button></form>';
}

$self_url = (empty($_SERVER['HTTPS']) ? 'http' : 'https') . '://' . ($_SERVER['HTTP_HOST'] ?? 'your-server')
	. rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');

/* ---------- pages ---------- */

switch ($page) {

case 'dashboard': {
	$devs = devices_all();
	layout_start('dashboard', 'Home', '', '<a class="icon-btn" href="?p=inbox&amp;peer=__new" aria-label="New message">' . icon('pen') . '</a>');
	if (!$devs) {
		echo empty_state('router', 'Connect your router', 'Add the router once and its SMS will start arriving here.',
			'<a class="btn primary" href="?p=devices">' . icon('plus') . 'Add router</a>');
		layout_end();
		break;
	}
	foreach ($devs as $d) echo device_hero($d);
	$c = db()->query("SELECT
		(SELECT COUNT(*) FROM sg_messages WHERE is_read = 0) AS unread,
		(SELECT COUNT(*) FROM sg_messages WHERE received_at >= " . (is_sqlite() ? "datetime('now','-1 day')" : "UTC_TIMESTAMP() - INTERVAL 1 DAY") . ") AS today,
		(SELECT COUNT(*) FROM sg_jobs WHERE status IN ('queued','sent_to_device','pushing')) AS pending,
		(SELECT COUNT(*) FROM sg_jobs WHERE status = 'failed') AS failed")->fetch();
	?>
	<div class="facts">
		<a href="?p=inbox"><b><?= (int)$c['unread'] ?></b><span>Unread</span></a>
		<a href="?p=inbox"><b><?= (int)$c['today'] ?></b><span>Received in 24 h</span></a>
		<a href="?p=jobs"><b><?= (int)$c['pending'] ?></b><span>Waiting to send</span></a>
		<a href="?p=jobs" class="<?= $c['failed'] ? 'bad' : '' ?>"><b><?= (int)$c['failed'] ?></b><span>Failed</span></a>
	</div>
	<div class="cols">
		<section class="panel">
			<div class="panel-head"><h2>Latest messages</h2><a href="?p=inbox" class="link">All messages</a></div>
			<?php $rows = db()->query('SELECT * FROM sg_messages ORDER BY id DESC LIMIT 6')->fetchAll();
			if (!$rows) echo '<p class="muted pad">Nothing received yet. New SMS show up here within seconds.</p>';
			foreach ($rows as $m): ?>
			<a class="row-link <?= $m['is_read'] ? '' : 'unread' ?>" href="?p=inbox&amp;peer=<?= urlencode($m['sender']) ?>">
				<?= avatar($m['sender']) ?>
				<span class="row-main"><b><?= h($m['sender']) ?></b><span class="snippet"><?= h(mb_strimwidth($m['body'], 0, 90, '…')) ?></span></span>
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
	$title = $peer === '__new' ? 'New message' : ($peer !== '' ? $peer : 'Messages');
	layout_start('inbox', $title, $peer !== '' ? '?p=inbox' : '',
		$peer === '' ? '<a class="icon-btn" href="?p=inbox&amp;peer=__new" aria-label="New message">' . icon('pen') . '</a>' : '');
	$sql = "SELECT sender, MAX(id) AS last_id, SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread, COUNT(*) AS n
		FROM sg_messages " . ($q !== '' ? 'WHERE sender LIKE ? OR body LIKE ?' : '') . " GROUP BY sender ORDER BY last_id DESC LIMIT 200";
	$st = db()->prepare($sql);
	$st->execute($q !== '' ? ["%$q%", "%$q%"] : []);
	$threads = $st->fetchAll();
	$last = db()->prepare('SELECT body, received_at FROM sg_messages WHERE id = ?');
	?>
	<div class="chat <?= $peer !== '' ? 'open' : '' ?>">
	<div class="threads">
		<form class="search" role="search"><input type="hidden" name="p" value="inbox"><?= icon('search') ?><input name="q" type="search" value="<?= h($q) ?>" placeholder="Search number or text" aria-label="Search"></form>
		<?php foreach ($threads as $t): $last->execute([$t['last_id']]); $l = $last->fetch(); ?>
		<a class="row-link <?= $peer === $t['sender'] ? 'sel' : '' ?> <?= $t['unread'] ? 'unread' : '' ?>" href="?p=inbox&amp;peer=<?= urlencode($t['sender']) ?><?= $q !== '' ? '&amp;q=' . urlencode($q) : '' ?>">
			<?= avatar($t['sender']) ?>
			<span class="row-main"><b><?= h($t['sender']) ?></b><span class="snippet"><?= h(mb_strimwidth($l['body'] ?? '', 0, 70, '…')) ?></span></span>
			<span class="row-side"><time><?= h(local_time($l['received_at'] ?? null, 'd M')) ?></time><?php if ($t['unread']): ?><b class="badge"><?= (int)$t['unread'] ?></b><?php endif; ?></span>
		</a>
		<?php endforeach;
		if (!$threads) echo $q !== '' ? '<p class="muted pad">Nothing matches “' . h($q) . '”.</p>' : empty_state('inbox', 'No messages yet', 'SMS your router receives will appear here.'); ?>
	</div>
	<div class="conversation">
	<?php if ($peer === '__new'): ?>
		<div class="conv-new"><?= compose_form('inbox') ?></div>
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
		<div class="conv-head" data-peer="<?= h($peer) ?>"><?= avatar($peer) ?><b><?= h($peer) ?></b><span class="muted"><?= count($all) ?> messages</span></div>
		<div class="bubbles">
		<?php $day = null; foreach ($all as [$dir, $ts, $m]):
			$d = local_time($ts, 'd M Y'); if ($d !== $day) { echo '<div class="day">' . h($d) . '</div>'; $day = $d; } ?>
			<div class="bubble <?= $dir ?>">
				<div class="text"><?= nl2br(h($m['body'])) ?></div>
				<div class="meta"><time><?= h(local_time($ts, 'H:i')) ?></time>
				<?php if ($dir === 'out'): ?><?= job_pill($m['status']) ?><?php if ($m['error']): ?><span class="err-text"><?= h($m['error']) ?></span><?php endif; ?>
				<?php else: ?><?= $m['partial'] ? '<span class="pill wait">Incomplete</span>' : '' ?>
					<?= confirm_form('delete_msg', ['id' => (int)$m['id'], 'peer' => $peer], icon('trash'), 'Delete this message from the server?', 'bubble-del') ?>
				<?php endif; ?></div>
			</div>
		<?php endforeach; ?>
		</div>
		<?php if (valid_number($peer)) echo '<div class="conv-compose">' . compose_form('inbox', $peer, $peer) . '</div>';
		else echo '<p class="muted pad center">This sender uses a name, so it cannot receive replies.</p>'; ?>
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
		<div class="log-row"><div class="log-top"><b class="code"><?= h($j['target']) ?></b><?= job_pill($j['status']) ?><time><?= h(local_time($j['created_at'], 'd M, H:i')) ?></time></div>
		<div class="log-text"><?= h($r['text'] ?? $j['error'] ?? '') ?></div></div>
	<?php endforeach; ?></section>
	</div>
	<?php layout_end();
	break;
}

case 'jobs': {
	layout_start('jobs', 'Outbox');
	$rows = db()->query('SELECT * FROM sg_jobs ORDER BY id DESC LIMIT 200')->fetchAll();
	?>
	<section class="panel">
	<?php foreach ($rows as $j): $r = json_decode((string)$j['result'], true); ?>
		<div class="log-row">
			<div class="log-top"><span class="kind"><?= icon($j['type'] === 'sms' ? 'send' : 'keypad') ?></span><b><?= h($j['target'] ?: $j['type']) ?></b><?= job_pill($j['status']) ?><time><?= h(local_time($j['created_at'], 'd M, H:i')) ?></time></div>
			<div class="log-text"><?= h($j['type'] === 'sms' ? (string)$j['body'] : ($r['text'] ?? '')) ?></div>
			<?php if ($j['error']): ?><div class="err-text"><?= h($j['error']) ?></div><?php endif; ?>
			<div class="log-meta">#<?= (int)$j['id'] ?> from <?= h($j['source']) ?><?= $j['app_ref'] ? ', ref ' . h($j['app_ref']) : '' ?></div>
		</div>
	<?php endforeach;
	if (!$rows) echo empty_state('send', 'Nothing sent yet', 'SMS and USSD you send from here, Telegram or the API are listed with their status.'); ?>
	</section>
	<?php layout_end();
	break;
}

case 'devices': {
	$devs = devices_all();
	$edit = isset($_GET['edit']) ? device_get((string)$_GET['edit']) : null;
	$adding = isset($_GET['add']) || !$devs;
	layout_start('devices', $edit ? 'Edit router' : ($adding && $devs ? 'Add router' : 'Routers'), ($edit || ($adding && $devs)) ? '?p=devices' : '',
		(!$edit && !$adding) ? '<a class="icon-btn" href="?p=devices&amp;add=1" aria-label="Add router">' . icon('plus') . '</a>' : '');
	if ($edit || $adding): ?>
	<section class="panel narrow">
		<ol class="steps">
			<li>On the router open <b>Modem → SMS &amp; USSD → Settings → Server API</b>.</li>
			<li>Set <b>Server API URL</b> to <button type="button" class="copy" data-copy="<?= h($self_url) ?>/api.php"><?= h($self_url) ?>/api.php<?= icon('copy') ?></button></li>
			<li>Copy the router's <b>Device ID</b> and <b>Shared secret</b> here, then press <b>Test server</b> on the router.</li>
		</ol>
		<form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="a" value="device_save">
			<label class="field"><span>Device ID</span><input name="id" value="<?= h($edit['id'] ?? '') ?>" <?= $edit ? 'readonly' : '' ?> required pattern="[A-Za-z0-9._-]{3,64}" placeholder="lt500e-xxxxxxxxxxxx"></label>
			<label class="field"><span>Name</span><input name="name" value="<?= h($edit['name'] ?? '') ?>" placeholder="Home router"></label>
			<label class="field"><span>Shared secret</span><input name="secret" value="<?= h($edit['secret'] ?? '') ?>" required minlength="16" autocomplete="off"></label>
			<label class="field"><span>How jobs reach the router</span><select name="mode">
				<?php foreach (['pull' => 'Router fetches them (works everywhere)', 'push' => 'Server sends them (router needs a public IP)', 'both' => 'Server sends them, router also fetches'] as $k => $v): ?>
				<option value="<?= $k ?>" <?= ($edit['mode'] ?? 'pull') === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
			<label class="field"><span>Router address for push</span><input name="push_url" value="<?= h($edit['push_url'] ?? '') ?>" placeholder="http://PUBLIC-IP:8765/cgi-bin/api"></label>
			<button class="btn primary"><?= $edit ? 'Save changes' : 'Add router' ?></button>
		</form>
	</section>
	<?php else: ?>
	<?php foreach ($devs as $d): $st = json_decode((string)$d['status_json'], true) ?: []; $on = device_online($d); ?>
	<section class="panel device">
		<div class="device-top">
			<span class="dot <?= $on ? 'ok' : 'err' ?>"></span>
			<div class="row-main"><b><?= h($d['name'] ?: $d['id']) ?></b><span class="muted"><?= h($d['id']) ?>, <?= $on ? 'online' : 'offline' ?>, seen <?= h(ago($d['last_seen'])) ?></span></div>
			<?= signal_bars(isset($st['quality']) ? (int)$st['quality'] : null) ?>
		</div>
		<dl class="kv">
			<div><dt>Operator</dt><dd><?= h(($st['operator'] ?? '–') . ' ' . ($st['tech'] ?? '')) ?></dd></div>
			<div><dt>Signal</dt><dd><?= isset($st['dbm']) ? h((string)$st['dbm']) . ' dBm' : '–' ?></dd></div>
			<div><dt>SIM storage</dt><dd><?= h((string)($st['storage_used'] ?? '?')) ?> of <?= h((string)($st['storage_total'] ?? '?')) ?></dd></div>
			<div><dt>Jobs</dt><dd><?= h(['pull' => 'Router fetches', 'push' => 'Server sends', 'both' => 'Both'][$d['mode']] ?? $d['mode']) ?></dd></div>
		</dl>
		<div class="actions">
			<a class="btn ghost" href="?p=devices&amp;edit=<?= urlencode($d['id']) ?>"><?= icon('pen') ?>Edit</a>
			<?php if ($d['push_url']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="device_ping"><input type="hidden" name="id" value="<?= h($d['id']) ?>"><button class="btn ghost"><?= icon('bolt') ?>Test push</button></form><?php endif; ?>
			<?= confirm_form('device_delete', ['id' => $d['id']], icon('trash') . 'Remove', 'Remove this router? Its messages stay.') ?>
		</div>
	</section>
	<?php endforeach; endif;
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
		<p class="muted pad-x">Let your own apps and websites send SMS and USSD through your router.</p>
		<form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="a" value="key_create"><input name="name" placeholder="Name, e.g. Shop website" aria-label="Key name"><button class="btn primary"><?= icon('plus') ?>Create key</button></form>
		<?php foreach ($keys as $k): ?><div class="log-row flat"><div class="log-top"><?= icon('key') ?><b><?= h($k['name']) ?></b><span class="muted"><?= h($k['key_prefix']) ?>…, used <?= h(ago($k['last_used'])) ?></span>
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
		<div class="log-row flat"><div class="log-top"><span class="pill"><?= h($e['type']) ?></span><span class="muted"><?= h((string)$e['device_id']) ?></span><time><?= h(local_time($e['created_at'], 'H:i:s')) ?></time></div>
		<div class="log-text mono"><?= h($e['data']) ?></div></div>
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
