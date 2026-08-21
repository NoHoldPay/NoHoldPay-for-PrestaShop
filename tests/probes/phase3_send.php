<?php
/**
 * Fire a webhook delivery at a running cell and report the REAL HTTP status.
 *
 * Runs on the host, not in the container. The signature is computed here with
 * the configured secret, so the module's signature path is exercised for real
 * rather than bypassed.
 *
 * Usage:
 *   php phase3_send.php <url> <secret> <arm> <body-json-or-@file>
 *
 * Arms:
 *   ok           correctly signed, current timestamp
 *   nosig        no X-Webhook-Signature header at all
 *   malformed    a header that is not t=..,v1=..
 *   skew         correctly signed, timestamp 4000 seconds in the past
 *   wrongsecret  well-formed header signed with a different secret
 *   rotation     two v1 candidates, the wrong one first
 *   get          plain GET health probe, no body
 *
 * Not part of the shipped module and not run by the suite.
 */

$url = isset($argv[1]) ? $argv[1] : '';
$secret = isset($argv[2]) ? $argv[2] : '';
$arm = isset($argv[3]) ? $argv[3] : 'ok';
$body = isset($argv[4]) ? $argv[4] : '{}';

if (strncmp($body, '@', 1) === 0) {
    $body = (string) file_get_contents(substr($body, 1));
}

$headers = array('Content-Type: application/json');
$now = time();

if ($arm === 'ok' || $arm === 'skew' || $arm === 'wrongsecret' || $arm === 'rotation') {
    $t = $arm === 'skew' ? ($now - 4000) : $now;
    $key = $arm === 'wrongsecret' ? ($secret . '_not_the_secret') : $secret;
    $v1 = hash_hmac('sha256', $t . '.' . $body, $key);

    if ($arm === 'rotation') {
        $stale = hash_hmac('sha256', $t . '.' . $body, 'a_previous_secret');
        $headers[] = 'X-Webhook-Signature: t=' . $t . ',v1=' . $stale . ',v1=' . $v1;
    } else {
        $headers[] = 'X-Webhook-Signature: t=' . $t . ',v1=' . $v1;
    }
} elseif ($arm === 'malformed') {
    $headers[] = 'X-Webhook-Signature: this-is-not-a-signature-header';
}

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 60);
if ($arm !== 'get') {
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
}
curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

$response = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);

echo json_encode(array(
    'arm' => $arm,
    'status' => $status,
    'curl_error' => $error,
    'body' => is_string($response) ? substr($response, 0, 400) : null,
), JSON_UNESCAPED_SLASHES), "\n";
