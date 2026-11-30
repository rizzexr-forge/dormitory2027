<?php
declare(strict_types=1);
$botToken = '123456:test_token';
$params = ['auth_date' => (string)time(), 'user' => json_encode(['id' => 1, 'first_name' => 'Иван'], JSON_UNESCAPED_UNICODE)];
ksort($params);
$pairs = [];
foreach ($params as $k => $v) {
    $pairs[] = $k . '=' . $v;
}
$secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
$hash = hash_hmac('sha256', implode("\n", $pairs), $secret);
$initData = http_build_query($params, '', '&', PHP_QUERY_RFC3986) . '&hash=' . $hash;
echo base64_encode($initData);
