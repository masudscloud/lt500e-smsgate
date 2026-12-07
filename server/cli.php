<?php
/*
 * SMS Gateway server - command line setup
 * Copyright (C) 2026 Masud Rana
 * SPDX-License-Identifier: GPL-2.0-only
 *
 *   php cli.php check                         test the database connection
 *   php cli.php admin <user> <password>       create the admin or change its password
 *   php cli.php device <id> <secret> [name]   add or update a router
 *   php cli.php devices                       list routers
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require __DIR__ . '/lib/bootstrap.php';

function out(string $s): void { fwrite(STDOUT, $s . "\n"); }
function fail(string $s): void { fwrite(STDERR, "error: $s\n"); exit(1); }

$cmd = $argv[1] ?? '';

try {
	switch ($cmd) {
	case 'check':
		db();
		out('OK: database connected, tables ready (server ' . SG_VERSION . ')');
		break;

	case 'admin':
		[$user, $pass] = [$argv[2] ?? '', $argv[3] ?? ''];
		if ($user === '' || strlen($pass) < 8)
			fail('usage: php cli.php admin <user> <password>   (password: at least 8 characters)');
		setting_set('admin_user', $user);
		setting_set('admin_pass', password_hash($pass, PASSWORD_DEFAULT));
		out("OK: admin '$user' saved");
		break;

	case 'device':
		[$id, $secret, $name] = [$argv[2] ?? '', $argv[3] ?? '', $argv[4] ?? 'Router'];
		if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $id) || strlen($secret) < 16)
			fail('usage: php cli.php device <id> <secret> [name]   (secret: at least 16 characters)');
		if (device_get($id))
			db()->prepare('UPDATE sg_devices SET name = ?, secret = ? WHERE id = ?')->execute([$name, $secret, $id]);
		else
			db()->prepare('INSERT INTO sg_devices (id, name, secret, mode, created_at) VALUES (?, ?, ?, ?, ?)')
				->execute([$id, $name, $secret, 'pull', now_utc()]);
		out("OK: device '$id' saved");
		break;

	case 'devices':
		foreach (devices_all() as $d)
			out(sprintf('%-28s %-8s last seen: %s', $d['id'], $d['mode'], $d['last_seen'] ?? 'never'));
		break;

	default:
		out("usage:\n  php cli.php check\n  php cli.php admin <user> <password>\n  php cli.php device <id> <secret> [name]\n  php cli.php devices");
		exit($cmd === '' ? 0 : 1);
	}
} catch (Throwable $e) {
	fail($e->getMessage());
}
