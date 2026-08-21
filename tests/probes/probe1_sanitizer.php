<?php
/**
 * Phase 0, probe 1: what does PrestaShop actually do to a structured value on
 * its way through Configuration::updateValue?
 *
 * This decides how coin groups are stored. The equivalent probe was never run
 * for the OpenCart sibling, and the result was that every merchant who typed a
 * "<" into a group name silently lost all of their groups on save.
 *
 * The read-back MUST happen in a separate process. Configuration::updateValue
 * ends by seeding the static cache with the PRISTINE input, so within the same
 * request the value always reads back perfect no matter what reached the
 * database. That is exactly why the OpenCart bug survived review: the admin
 * page re-rendered correctly and the loss only appeared on the next page load.
 *
 * Run:  docker exec <cell> php /tmp/probe1_sanitizer.php write
 *       docker exec <cell> php /tmp/probe1_sanitizer.php read
 */

require_once '/var/www/html/config/config.inc.php';

// A realistic coin-group blob. Every character here is one a merchant can
// legitimately type into a group name.
$groups = array(
    array('id' => 'g1', 'name' => 'Fast <30 min', 'tokens' => array('BTC:BTC', 'ETH:USDC')),
    array('id' => 'g2', 'name' => 'Stables & more', 'tokens' => array('BASE:USDC')),
    array('id' => 'g3', 'name' => "Line\nbreak", 'tokens' => array('TRX:USDT')),
    array('id' => 'g4', 'name' => 'Quote "double" and \'single\'', 'tokens' => array('SOL:SOL')),
);
$json = json_encode($groups);

$candidates = array(
    'NHP_PROBE_PLAIN' => $json,
    'NHP_PROBE_B64' => base64_encode($json),
);

$mode = isset($argv[1]) ? $argv[1] : 'write';

if ($mode === 'write') {
    // html=false is the default and the dangerous one.
    Configuration::updateValue('NHP_PROBE_PLAIN', $candidates['NHP_PROBE_PLAIN']);
    Configuration::updateValue('NHP_PROBE_B64', $candidates['NHP_PROBE_B64']);
    // html=true is the documented escape hatch.
    Configuration::updateValue('NHP_PROBE_HTML', $json, true);

    echo "input_bytes=" . strlen($json) . "\n";
    echo "input_groups=" . count($groups) . "\n";

    // Does it lie inside the same request?
    $sameRequest = Configuration::get('NHP_PROBE_PLAIN');
    $decoded = json_decode($sameRequest, true);
    echo "same_request_readback_bytes=" . strlen((string) $sameRequest) . "\n";
    echo "same_request_json_decode=" . (is_array($decoded) ? 'OK groups=' . count($decoded) : 'FAILED') . "\n";
    echo "\nNow run the same script with 'read' in a SEPARATE process.\n";
    exit(0);
}

echo "input_bytes=" . strlen($json) . "\n\n";

foreach (array('NHP_PROBE_PLAIN', 'NHP_PROBE_B64', 'NHP_PROBE_HTML') as $key) {
    $raw = Configuration::get($key);
    $out = $raw;
    if ($key === 'NHP_PROBE_B64') {
        $out = base64_decode((string) $raw, true);
        $out = $out === false ? '' : $out;
    }
    if ($key === 'NHP_PROBE_HTML') {
        // html=true stores entities, so a faithful reader must decode them.
        $out = html_entity_decode((string) $raw, ENT_QUOTES, 'UTF-8');
    }

    $decoded = json_decode((string) $out, true);
    printf(
        "%-18s stored_bytes=%-5d decodes=%-6s groups_out=%d\n",
        $key,
        strlen((string) $raw),
        is_array($decoded) ? 'YES' : 'NO',
        is_array($decoded) ? count($decoded) : 0
    );
    if (!is_array($decoded)) {
        printf("%-18s first 120 stored bytes: %s\n", '', substr((string) $raw, 0, 120));
    }
}

// The direct question the plan asks: is pSQL($v, true) a fixed point for our
// own table writes, and is the tokens_csv alphabet inert under the sanitizer?
echo "\npSQL fixed-point checks (what we would write into our own tables):\n";
$samples = array(
    'tokens_csv' => 'BTC:BTC,ETH:USDC,BASE:USDC',
    'group_name' => 'Fast <30 min',
    'amp_name' => 'Stables & more',
    'json_blob' => $json,
);
foreach ($samples as $label => $sample) {
    $escaped = pSQL($sample, true);
    $stripped = pSQL($sample);
    printf(
        "  %-11s html_ok=true fixed_point=%-3s | html_ok=false fixed_point=%-3s\n",
        $label,
        $escaped === $sample ? 'YES' : 'NO',
        $stripped === $sample ? 'YES' : 'NO'
    );
}

echo "\nsql_mode (empty means silent truncation on over-length values):\n";
echo '  ' . var_export(Db::getInstance()->getValue('SELECT @@SESSION.sql_mode'), true) . "\n";
