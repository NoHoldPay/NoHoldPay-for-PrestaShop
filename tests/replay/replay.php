<?php
/**
 * The adversarial replayer: re-sign a webhook body and fire N copies at a shop
 * AT THE SAME TIME.
 *
 * This tool exists because of something the platform cannot do. NoHoldPay
 * delivers webhooks sequentially, one delivery in flight per envelope, and
 * offers no control that forces two attempts to overlap. So every race on the
 * settle path - two copies of one envelope, a confirmed and an overpaid event
 * for one payment, two redirects for one cart - is unreachable from a real
 * integration test and would go untested unless something local produces the
 * concurrency. That is this file. It is the only coverage those races have.
 *
 * Dependency-free on purpose, exactly like the module it attacks: curl_multi is
 * in core PHP, needs no extension beyond curl itself, and is the one primitive
 * that gets several requests genuinely in flight at once from a single process.
 * A shell loop with an ampersand does not - process startup dominates, the
 * requests arrive tens of milliseconds apart, and a lock race that is decided in
 * under a millisecond is never reached.
 *
 * CONCURRENCY IS MEASURED, NOT ASSUMED. Every handle is added to the multi
 * before the first exec, so they all start together, and the report prints the
 * start and finish offset of each request plus whether the whole batch was in
 * flight simultaneously. A run that reported PASS while the requests were
 * actually serialised would be worse than no run at all, because it would look
 * like evidence.
 *
 * The signature is computed exactly the way the receiver checks it: HMAC-SHA256
 * over the byte string "<t>." . <raw body>, keyed with the shared secret, sent
 * as "X-Webhook-Signature: t=<unix>,v1=<hex>". The body is signed as BYTES, so
 * a captured body is replayed untouched and a synthesised one is encoded once
 * and never re-encoded.
 *
 * Usage:
 *   php tests/replay/replay.php --url=URL --secret=SECRET --event=payment.confirmed \
 *       --payment-id=pay_x --delivery-id=dlv_x --copies=20
 *   php tests/replay/replay.php --url=URL --secret=SECRET --body=a.json --body=b.json
 *   php tests/replay/replay.php --url=URL --secret=SECRET --body=a.json --dry-run
 *
 * Options:
 *   --url=URL             the webhook endpoint, URL token included. Required.
 *   --secret=S            the shared webhook secret used to sign. Required
 *                         unless --unsigned or --header= is given.
 *   --body=PATH           a captured body file. Repeatable. Each one is fired
 *                         --copies times, and all of them go in one batch.
 *   --event=NAME          synthesise a body for this event instead.
 *   --payment-id=ID       payment id inside a synthesised body.
 *   --delivery-id=ID      envelope id inside a synthesised body. Defaults to a
 *                         fixed value, because a fixed id is the interesting
 *                         case: it is what delivery dedup has to catch.
 *   --data=JSON           extra keys merged into the synthesised data object.
 *   --copies=N            copies of EACH body. Default 1.
 *   --skew=N              seconds added to the signature timestamp, for the
 *                         replay-window check. Negative is allowed.
 *   --rotate-with=S       append a second v1 candidate signed with this secret,
 *                         which is the shape a real secret rotation produces.
 *   --unsigned            send no signature header at all.
 *   --header=VALUE        send this exact signature header, unmodified.
 *   --extra-header=H      an additional request header. Repeatable. The
 *                         redirect race needs it to carry a session cookie.
 *   --method=M            HTTP method. Default POST.
 *   --content-type=T      Default application/json.
 *   --timeout=N           total seconds per request. Default 30.
 *   --connect-timeout=N   Default 5.
 *   --json                machine-readable output.
 *   --dry-run             print what would be sent and fire nothing.
 *
 * Exit status is 0 when every request got an HTTP response, and 1 when any
 * request failed at the transport level. It is deliberately NOT keyed on the
 * status codes: a 503 is a correct answer in several of the scenarios, so a
 * runner that treated it as failure would invert the test.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (!function_exists('curl_multi_init')) {
    fwrite(STDERR, "replay: the curl extension is not loaded\n");
    exit(2);
}

/**
 * Read the arguments into a map, keeping repeated --body values in order.
 *
 * @param array $argv
 *
 * @return array
 */
function nhpReplayOptions(array $argv)
{
    $options = array('body' => array(), 'extra-header' => array());

    foreach (array_slice($argv, 1) as $argument) {
        if (strpos($argument, '--') !== 0) {
            continue;
        }
        $argument = substr($argument, 2);
        $equals = strpos($argument, '=');

        if ($equals === false) {
            $options[$argument] = true;
            continue;
        }

        $key = substr($argument, 0, $equals);
        $value = substr($argument, $equals + 1);

        if ($key === 'body') {
            $options['body'][] = $value;
            continue;
        }
        if ($key === 'extra-header') {
            $options['extra-header'][] = $value;
            continue;
        }

        $options[$key] = $value;
    }

    return $options;
}

/**
 * @param array  $options
 * @param string $key
 * @param mixed  $fallback
 *
 * @return mixed
 */
function nhpReplayOption(array $options, $key, $fallback = null)
{
    return array_key_exists($key, $options) ? $options[$key] : $fallback;
}

/**
 * Build the request list: one entry per copy, flattened, so the whole batch is
 * one array the multi handle consumes in order.
 *
 * The bodies are read ONCE here and never touched again. The signature covers
 * these exact bytes, so decoding and re-encoding a captured body would produce
 * a different string and a mismatch that has nothing to do with what is being
 * measured.
 *
 * @param array $options
 *
 * @return array
 */
function nhpReplayRequests(array $options)
{
    $copies = (int) nhpReplayOption($options, 'copies', 1);
    if ($copies < 1) {
        $copies = 1;
    }

    $bodies = array();
    $paths = nhpReplayOption($options, 'body', array());

    foreach ($paths as $path) {
        $raw = @file_get_contents($path);
        if (!is_string($raw)) {
            fwrite(STDERR, 'replay: could not read body file ' . $path . "\n");
            exit(2);
        }
        $bodies[] = array('label' => basename($path), 'raw' => $raw);
    }

    if (count($bodies) === 0) {
        $bodies[] = nhpReplaySynthesise($options);
    }

    $requests = array();
    foreach ($bodies as $body) {
        for ($copy = 1; $copy <= $copies; ++$copy) {
            $requests[] = array(
                'label' => $body['label'],
                'copy' => $copy,
                'raw' => $body['raw'],
            );
        }
    }

    return $requests;
}

/**
 * A synthesised envelope.
 *
 * Encoded exactly once. The bytes produced here are what gets signed and what
 * gets sent, so a copy is never re-encoded between the two.
 *
 * @param array $options
 *
 * @return array
 */
function nhpReplaySynthesise(array $options)
{
    $event = (string) nhpReplayOption($options, 'event', 'payment.confirmed');
    $paymentId = (string) nhpReplayOption($options, 'payment-id', 'pay_replay_0001');
    $deliveryId = (string) nhpReplayOption($options, 'delivery-id', 'dlv_replay_0001');

    $data = array('payment_id' => $paymentId);

    $extra = nhpReplayOption($options, 'data', null);
    if (is_string($extra) && $extra !== '') {
        $decoded = json_decode($extra, true);
        if (!is_array($decoded)) {
            fwrite(STDERR, "replay: --data is not a JSON object\n");
            exit(2);
        }
        $data = array_merge($data, $decoded);
    }

    $envelope = array(
        'id' => $deliveryId,
        'event' => $event,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'data' => $data,
    );

    $raw = json_encode($envelope);
    if (!is_string($raw)) {
        fwrite(STDERR, "replay: the envelope could not be encoded\n");
        exit(2);
    }

    return array('label' => $event . '/' . $deliveryId, 'raw' => $raw);
}

/**
 * The signature header for one body.
 *
 * @param string $raw
 * @param array  $options
 *
 * @return string|null null means send no header at all
 */
function nhpReplaySignature($raw, array $options)
{
    if (nhpReplayOption($options, 'unsigned', false) === true) {
        return null;
    }

    $exact = nhpReplayOption($options, 'header', null);
    if (is_string($exact)) {
        return $exact;
    }

    $secret = nhpReplayOption($options, 'secret', null);
    if (!is_string($secret) || $secret === '') {
        fwrite(STDERR, "replay: --secret is required unless --unsigned or --header is given\n");
        exit(2);
    }

    $timestamp = time() + (int) nhpReplayOption($options, 'skew', 0);
    $signed = $timestamp . '.' . $raw;
    $header = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $signed, $secret);

    // The shape a real rotation produces. The receiver has to accept a delivery
    // whose FIRST candidate was signed with the secret the merchant already
    // replaced, so a parser that stops at the first one rejects every delivery
    // for the whole rotation window.
    $rotate = nhpReplayOption($options, 'rotate-with', null);
    if (is_string($rotate) && $rotate !== '') {
        $header .= ',v1=' . hash_hmac('sha256', $signed, $rotate);
    }

    return $header;
}

/**
 * Fire the whole batch at once and collect what came back.
 *
 * Every handle is added to the multi BEFORE the first exec, which is what makes
 * this a race rather than a sequence. The finish offset of each request is
 * recorded as the multi reports it, and the start offset is derived from curl's
 * own total time, so the report can state whether the batch really overlapped
 * instead of asserting that it must have.
 *
 * @param array $requests
 * @param array $options
 *
 * @return array
 */
function nhpReplayFire(array $requests, array $options)
{
    $url = (string) nhpReplayOption($options, 'url', '');
    $method = strtoupper((string) nhpReplayOption($options, 'method', 'POST'));
    $contentType = (string) nhpReplayOption($options, 'content-type', 'application/json');
    $timeout = (int) nhpReplayOption($options, 'timeout', 30);
    $connectTimeout = (int) nhpReplayOption($options, 'connect-timeout', 5);

    $multi = curl_multi_init();
    $results = array();

    foreach ($requests as $index => $request) {
        $headers = array('Expect:', 'Content-Type: ' . $contentType);
        $signature = nhpReplaySignature($request['raw'], $options);
        if ($signature !== null) {
            $headers[] = 'X-Webhook-Signature: ' . $signature;
        }
        // Everything else the request has to carry. The redirect race needs a
        // session cookie, because the controller resolves the cart from the
        // buyer's session and there is no other way to arrive owning one.
        foreach (nhpReplayOption($options, 'extra-header', array()) as $extra) {
            $headers[] = $extra;
        }

        $handle = curl_init();
        curl_setopt($handle, CURLOPT_URL, $url);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($handle, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        if ($method !== 'GET' && $method !== 'HEAD') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request['raw']);
        }

        // The index rides on the handle itself rather than in a map keyed on
        // the handle. A curl handle is a RESOURCE on the 7.2 floor and an OBJECT
        // from PHP 8, so any cast that keys a map by it is right on one supported
        // version and wrong on the other - and wrong here means every response
        // being attributed to request one, which would look like a clean sweep.
        curl_setopt($handle, CURLOPT_PRIVATE, (string) $index);
        curl_multi_add_handle($multi, $handle);
        $results[$index] = array(
            'label' => $request['label'],
            'copy' => $request['copy'],
            'bytes' => strlen($request['raw']),
            'signature' => $signature === null ? '' : $signature,
            'status' => 0,
            'error' => '',
            'connect' => 0.0,
            'ttfb' => 0.0,
            'total' => 0.0,
            'started_at' => 0.0,
            'finished_at' => 0.0,
            'redirect' => '',
            'body' => '',
        );
    }

    $t0 = microtime(true);
    $running = null;

    do {
        $status = curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 1.0);
        }

        while (($info = curl_multi_info_read($multi)) !== false) {
            if ($info['msg'] !== CURLMSG_DONE) {
                continue;
            }
            $handle = $info['handle'];
            $index = curl_getinfo($handle, CURLINFO_PRIVATE);
            if (!is_string($index) || !isset($results[(int) $index])) {
                continue;
            }
            $index = (int) $index;
            $finished = microtime(true) - $t0;
            $total = (float) curl_getinfo($handle, CURLINFO_TOTAL_TIME);

            $results[$index]['status'] = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $results[$index]['connect'] = (float) curl_getinfo($handle, CURLINFO_CONNECT_TIME);
            $results[$index]['ttfb'] = (float) curl_getinfo($handle, CURLINFO_STARTTRANSFER_TIME);
            $results[$index]['total'] = $total;
            $results[$index]['finished_at'] = $finished;
            $results[$index]['started_at'] = $finished - $total;
            $results[$index]['error'] = (string) curl_error($handle);
            // Redirects are deliberately NOT followed, so this is the only place
            // the destination appears. The redirect race is decided by whether
            // both requests were sent to the SAME hosted checkout, and following
            // the redirect would fetch a third-party address instead of
            // reporting it.
            $target = curl_getinfo($handle, CURLINFO_REDIRECT_URL);
            $results[$index]['redirect'] = is_string($target) ? $target : '';
            $body = curl_multi_getcontent($handle);
            $results[$index]['body'] = is_string($body) ? $body : '';

            // Removed from the multi and then left alone. Closing it explicitly
            // buys nothing on any supported version - the handle is a local that
            // goes out of scope - and on the newest one the call is deprecated,
            // which would print a notice into the middle of the report this tool
            // exists to produce.
            curl_multi_remove_handle($multi, $handle);
        }
    } while ($running > 0 && $status === CURLM_OK);

    curl_multi_close($multi);

    return $results;
}

/**
 * Did the batch actually overlap?
 *
 * The latest start being earlier than the earliest finish is the only thing
 * that proves every request was in flight at the same moment. Anything weaker
 * would let a serialised run report itself as a race.
 *
 * @param array $results
 *
 * @return array
 */
function nhpReplayOverlap(array $results)
{
    if (count($results) < 2) {
        return array('overlapped' => false, 'latest_start' => 0.0, 'earliest_finish' => 0.0);
    }

    $latestStart = null;
    $earliestFinish = null;

    foreach ($results as $result) {
        if ($latestStart === null || $result['started_at'] > $latestStart) {
            $latestStart = $result['started_at'];
        }
        if ($earliestFinish === null || $result['finished_at'] < $earliestFinish) {
            $earliestFinish = $result['finished_at'];
        }
    }

    return array(
        'overlapped' => $latestStart < $earliestFinish,
        'latest_start' => (float) $latestStart,
        'earliest_finish' => (float) $earliestFinish,
    );
}

/**
 * @param array $results
 *
 * @return array status code to count
 */
function nhpReplayStatusCounts(array $results)
{
    $counts = array();

    foreach ($results as $result) {
        $key = (string) $result['status'];
        if (!isset($counts[$key])) {
            $counts[$key] = 0;
        }
        ++$counts[$key];
    }
    ksort($counts);

    return $counts;
}

/**
 * What this request actually got back, in one line.
 *
 * A redirect answers with an empty body, so a report that only printed bodies
 * would show the redirect race as two blank rows - and the whole question there
 * is whether the two answers name the SAME destination.
 *
 * @param array $result
 *
 * @return string
 */
function nhpReplayOutcome(array $result)
{
    if ($result['error'] !== '') {
        return 'TRANSPORT ERROR: ' . $result['error'];
    }
    if ($result['body'] === '' && $result['redirect'] !== '') {
        return '-> ' . nhpReplayOneLine($result['redirect']);
    }

    return nhpReplayOneLine($result['body']);
}

/**
 * Collapse a response body onto one readable line.
 *
 * @param string $body
 * @param int    $max
 *
 * @return string
 */
function nhpReplayOneLine($body, $max = 90)
{
    $text = preg_replace('/\s+/', ' ', (string) $body);
    $text = is_string($text) ? trim($text) : '';

    if (strlen($text) <= $max) {
        return $text;
    }

    return substr($text, 0, $max - 3) . '...';
}

// ---------------------------------------------------------------------------
// Run
// ---------------------------------------------------------------------------

$nhpOptions = nhpReplayOptions(isset($argv) && is_array($argv) ? $argv : array());

if (nhpReplayOption($nhpOptions, 'help', false) === true) {
    $nhpSelf = @file_get_contents(__FILE__);
    $nhpEnd = is_string($nhpSelf) ? strpos($nhpSelf, ' */') : false;
    echo is_string($nhpSelf) && $nhpEnd !== false ? substr($nhpSelf, 0, $nhpEnd + 3) . "\n" : "see the file header\n";
    exit(0);
}

if (!is_string(nhpReplayOption($nhpOptions, 'url', null)) || nhpReplayOption($nhpOptions, 'url') === '') {
    fwrite(STDERR, "replay: --url is required. Run with --help.\n");
    exit(2);
}

$nhpRequests = nhpReplayRequests($nhpOptions);
$nhpJson = nhpReplayOption($nhpOptions, 'json', false) === true;

if (nhpReplayOption($nhpOptions, 'dry-run', false) === true) {
    foreach ($nhpRequests as $nhpIndex => $nhpRequest) {
        echo 'request ', ($nhpIndex + 1), ' label=', $nhpRequest['label'],
            ' bytes=', strlen($nhpRequest['raw']), "\n";
        $nhpHeader = nhpReplaySignature($nhpRequest['raw'], $nhpOptions);
        echo '  X-Webhook-Signature: ', ($nhpHeader === null ? '(none)' : $nhpHeader), "\n";
        echo '  ', nhpReplayOneLine($nhpRequest['raw'], 400), "\n";
    }
    exit(0);
}

$nhpResults = nhpReplayFire($nhpRequests, $nhpOptions);
$nhpOverlap = nhpReplayOverlap($nhpResults);
$nhpCounts = nhpReplayStatusCounts($nhpResults);

$nhpTransportFailures = 0;
foreach ($nhpResults as $nhpResult) {
    if ($nhpResult['status'] === 0) {
        ++$nhpTransportFailures;
    }
}

if ($nhpJson) {
    echo json_encode(array(
        'url' => nhpReplayOption($nhpOptions, 'url'),
        'requests' => count($nhpResults),
        'status_counts' => $nhpCounts,
        'overlapped' => $nhpOverlap['overlapped'],
        'latest_start' => $nhpOverlap['latest_start'],
        'earliest_finish' => $nhpOverlap['earliest_finish'],
        'transport_failures' => $nhpTransportFailures,
        'results' => $nhpResults,
    )), "\n";
    exit($nhpTransportFailures > 0 ? 1 : 0);
}

echo 'target   ', nhpReplayOption($nhpOptions, 'url'), "\n";
echo 'fired    ', count($nhpResults), " requests in one batch\n";
if (isset($nhpResults[0]) && $nhpResults[0]['signature'] !== '') {
    echo 'signed   ', $nhpResults[0]['signature'], "\n";
}
echo "\n";
printf("  %-3s %-34s %6s %8s %8s %8s  %s\n", '#', 'label', 'status', 'start', 'finish', 'total', 'body');

foreach ($nhpResults as $nhpIndex => $nhpResult) {
    printf(
        "  %-3d %-34s %6d %7.3fs %7.3fs %7.3fs  %s\n",
        $nhpIndex + 1,
        substr($nhpResult['label'] . ' #' . $nhpResult['copy'], 0, 34),
        $nhpResult['status'],
        $nhpResult['started_at'],
        $nhpResult['finished_at'],
        $nhpResult['total'],
        nhpReplayOutcome($nhpResult)
    );
}

echo "\n";
$nhpParts = array();
foreach ($nhpCounts as $nhpStatus => $nhpCount) {
    $nhpParts[] = ($nhpStatus === '0' ? 'transport-failure' : $nhpStatus) . ' x ' . $nhpCount;
}
echo 'statuses ', implode(', ', $nhpParts), "\n";
printf(
    "overlap  latest start %.3fs, earliest finish %.3fs -> all in flight together: %s\n",
    $nhpOverlap['latest_start'],
    $nhpOverlap['earliest_finish'],
    $nhpOverlap['overlapped'] ? 'YES' : 'NO'
);

exit($nhpTransportFailures > 0 ? 1 : 0);
