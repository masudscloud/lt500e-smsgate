<?php
// minimal fake of the Telegram Bot API: logs calls, serves queued updates
$log = '/tmp/smsgate-test/tg.log';
$q = '/tmp/smsgate-test/tg_updates.json';
if (!preg_match('#^/tg/bot([^/]+)/(\w+)#', $_SERVER['REQUEST_URI'], $m)) { http_response_code(404); exit; }
$method = $m[2];
$params = $_POST + $_GET;
file_put_contents($log, json_encode(['method' => $method, 'params' => $params], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
header('Content-Type: application/json');
if ($method === 'getUpdates') {
	$u = is_file($q) ? json_decode(file_get_contents($q), true) : [];
	file_put_contents($q, '[]');
	echo json_encode(['ok' => true, 'result' => $u]); exit;
}
if ($method === 'getMe') { echo json_encode(['ok' => true, 'result' => ['username' => 'lt500e_bot']]); exit; }
echo json_encode(['ok' => true, 'result' => ['message_id' => rand(1, 9999)]]);
