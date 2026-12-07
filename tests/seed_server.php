<?php
// seeds the test server DB: one device + one API key (printed)
putenv('SMSGATE_CONFIG=' . __DIR__ . '/server_config.php');
require __DIR__ . '/../server/lib/bootstrap.php';
[$mode, $push] = [$argv[1] ?? 'pull', $argv[2] ?? null];
db()->prepare('DELETE FROM sg_devices WHERE id = ?')->execute(['lt500e-test']);
db()->prepare('INSERT INTO sg_devices (id, name, secret, push_url, mode, created_at) VALUES (?,?,?,?,?,?)')
	->execute(['lt500e-test', 'Test router', 's3cr3t', $push, $mode, now_utc()]);
$key = 'sg_' . bin2hex(random_bytes(20));
db()->prepare('INSERT INTO sg_api_keys (name, key_hash, key_prefix, created_at) VALUES (?,?,?,?)')
	->execute(['test', hash('sha256', $key), substr($key, 0, 10), now_utc()]);
echo $key;
