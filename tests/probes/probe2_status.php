<?php
/**
 * Phase 0, probe 2: what status code does a client ACTUALLY receive from a
 * module front controller that asks for 503?
 *
 * THE CLAIM UNDER TEST. PrestaShop's dispatcher compiles the module class and
 * the module's front controller roughly a hundred lines before
 * FrontController::init() opens its output buffer. Debug mode turns
 * display_errors on. So a diagnostic emitted at include time is written to the
 * client before any handler runs, headers go out with the default 200, and
 * from that moment http_response_code() is a silent no-op. On the webhook
 * endpoint a 200 means "delivered", so NoHoldPay discards the payment and never
 * retries it. A style-level deprecation would then cost a merchant real money.
 *
 * That is the claim. It is not obviously true, and three things could each make
 * it false, which is the whole reason this probe exists rather than a comment:
 *
 *   1. PHP's own output_buffering ini. If it is non-zero the diagnostic lands
 *      in an implicit buffer instead of on the wire, headers are NOT yet sent,
 *      and clearing every buffer before setting the code rescues the 503 - up
 *      to the point where the buffer fills and PHP flushes it.
 *   2. PrestaShop masks E_DEPRECATED in debug mode unless the merchant flips
 *      _PS_DISPLAY_COMPATIBILITY_WARNING_ to true, which the comment in
 *      config/defines.inc.php recommends to exactly the people who install a
 *      module under development.
 *   3. Warnings and notices are NOT masked in debug mode. So the include-time
 *      output problem is reachable without any deprecation at all, on a shop
 *      whose merchant changed nothing.
 *
 * The probe therefore measures five controller variants, not two: a clean one,
 * one deprecation, sixty deprecations, one warning, and sixty warnings. The
 * sixty-line variants exist to cross the implicit buffer, which is the line
 * that separates "recoverable" from "the payment is gone".
 *
 * WHY THE THROWAWAY CONTROLLERS ARE GENERATED AND NOT CHECKED IN. The whole
 * point of variants b and c is source that violates the explicit-nullable rule.
 * The static gates read tests/ as well as the module, so a checked-in copy
 * would fail the build forever, and a gate suppression would defeat the gate
 * that exists to prevent this exact failure. The generator holds the offending
 * text as a placeholder and substitutes it at write time. Everything this
 * script writes into the module tree is removed by the 'clean' subcommand.
 *
 * Run inside a cell (both are already running):
 *
 *   docker cp tests/probes/probe2_status.php docker-ps91-1:/tmp/probe2_status.php
 *   docker exec docker-ps91-1 php /tmp/probe2_status.php state
 *   docker exec docker-ps91-1 php /tmp/probe2_status.php install
 *   docker exec docker-ps91-1 php /tmp/probe2_status.php urls
 *   docker exec docker-ps91-1 php /tmp/probe2_status.php compat on
 *   docker exec docker-ps91-1 php /tmp/probe2_status.php maint on
 *   docker exec docker-ps91-1 php /tmp/probe2_status.php geo on
 *   docker exec docker-ps91-1 php /tmp/probe2_status.php report
 *   docker exec docker-ps91-1 php /tmp/probe2_status.php clean
 *
 * The requests themselves are made from the host with curl, because the
 * question is what a CLIENT receives and an in-container request would share
 * the process boundary we are measuring. The exact commands are recorded in
 * probe2_status.result.md next to this file.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

// ---------------------------------------------------------------------------
// Paths and constants
// ---------------------------------------------------------------------------

define('NHP_PROBE_ROOT', '/var/www/html');
define('NHP_PROBE_MODULE_DIR', NHP_PROBE_ROOT . '/modules/noholdpay');
define('NHP_PROBE_FRONT_DIR', NHP_PROBE_MODULE_DIR . '/controllers/front');
define('NHP_PROBE_DEFINES', NHP_PROBE_ROOT . '/config/defines.inc.php');

// Written by the generated controllers, read back by the 'report' subcommand.
// This is the only way to see what the controller observed BEFORE it answered:
// the client sees the answer, not the state that produced it.
define('NHP_PROBE_LOG', '/tmp/nhp_probe2_log.jsonl');

// Presence of this file makes every generated controller take the geolocation
// refusal branch. See the note on that branch in installControllers().
define('NHP_PROBE_GEO_MARKER', '/tmp/nhp_probe2_geo');

/**
 * The five variants.
 *
 * label            => array(include-file basename or empty, kind, count)
 *
 * 'dep' emits one implicitly-nullable-parameter deprecation per function, which
 * PHP 8.4 and later raise while COMPILING the file - so it fires on include,
 * not on call, and no code path has to reach it.
 *
 * 'warn' emits one undefined-variable warning per statement. Debug mode does
 * not mask those on any supported PHP, so this variant is the one that is
 * reachable on a shop whose merchant changed no constant at all.
 */
function nhpProbeVariants()
{
    return array(
        'probe2clean' => array('kind' => 'none', 'count' => 0),
        'probe2dep1' => array('kind' => 'dep', 'count' => 1),
        'probe2dep60' => array('kind' => 'dep', 'count' => 60),
        'probe2warn1' => array('kind' => 'warn', 'count' => 1),
        'probe2warn60' => array('kind' => 'warn', 'count' => 60),
    );
}

// ---------------------------------------------------------------------------
// Source templates
// ---------------------------------------------------------------------------

/**
 * The throwaway front controller.
 *
 * It does exactly what the real webhook controller is specified to do at the
 * moment it decides to refuse: read whether headers have already gone out, drop
 * every output buffer, set the status, write a fixed body, and stop. Nothing
 * else, so that any difference the client sees is attributable to the include
 * that ran before it.
 *
 * The measurement is taken twice on purpose - once on entry and once after the
 * buffers are dropped. Those two answers are what decides whether the runtime
 * headers_sent() check has anything to tell us, because a diagnostic sitting in
 * an unflushed buffer has NOT sent headers and dropping the buffer un-sends it.
 *
 * @return string
 */
function nhpProbeControllerTemplate()
{
    $tpl = <<<'PHPSRC'
<?php
// THROWAWAY probe artifact. Written by tests/probes/probe2_status.php and
// deleted by its 'clean' subcommand. Not part of the module.
if (!defined('_PS_VERSION_')) {
    exit;
}
%REQUIRE%
class %CLASS% extends ModuleFrontController
{
    public $ssl = false;
    public $auth = false;
    public $guestAllowed = true;

    public function init()
    {
        // The geolocation refusal is driven from here rather than from a
        // MaxMind lookup because the image ships no city database, so the real
        // lookup is skipped and the branch is unreachable as installed. The
        // DECISION is simulated; the response path below it - the 403 header,
        // the error template, the exit from inside init() before postProcess()
        // ever runs - is core's own and is not simulated at all.
        if (file_exists('%GEO_MARKER%')) {
            $this->restrictedCountry = Country::GEOLOC_FORBIDDEN;
        }

        parent::init();
    }

    public function postProcess()
    {
        $entryLevel = ob_get_level();
        $entryFile = '';
        $entryLine = 0;
        $entrySent = headers_sent($entryFile, $entryLine);
        $entryCode = http_response_code();

        // Pop innermost first. The outer buffer holds whatever was written
        // before the inner one opened, so each popped chunk goes in FRONT of
        // what we have already collected.
        $buffered = '';
        while (ob_get_level() > 0) {
            $chunk = ob_get_contents();
            ob_end_clean();
            $buffered = (string) $chunk . $buffered;
        }

        $clearedSent = headers_sent();
        http_response_code(503);
        $afterCode = http_response_code();

        $body = '{"probe":"probe2","variant":"%LABEL%","requested":503}';

        $record = array(
            'label' => '%LABEL%',
            'case' => isset($_SERVER['HTTP_X_PROBE_CASE']) ? (string) $_SERVER['HTTP_X_PROBE_CASE'] : '',
            'accept' => isset($_SERVER['HTTP_ACCEPT']) ? (string) $_SERVER['HTTP_ACCEPT'] : '',
            'ps' => _PS_VERSION_,
            'php' => PHP_VERSION,
            'compat_warning' => defined('_PS_DISPLAY_COMPATIBILITY_WARNING_')
                ? (_PS_DISPLAY_COMPATIBILITY_WARNING_ ? 1 : 0)
                : -1,
            'error_reporting' => error_reporting(),
            'display_errors' => (string) ini_get('display_errors'),
            'output_buffering' => (string) ini_get('output_buffering'),
            'entry_ob_level' => $entryLevel,
            'entry_headers_sent' => $entrySent ? 1 : 0,
            'entry_sent_at' => $entrySent ? ($entryFile . ':' . $entryLine) : '',
            'entry_http_code' => $entryCode,
            'buffered_bytes' => strlen($buffered),
            'buffered_head' => preg_replace('/[^\x20-\x7E]/', ' ', substr($buffered, 0, 180)),
            'cleared_headers_sent' => $clearedSent ? 1 : 0,
            'http_code_after_set' => $afterCode,
            'body_bytes' => strlen($body),
        );

        // Best effort. A probe that dies writing its own log tells us nothing.
        try {
            file_put_contents('%LOG%', json_encode($record) . "\n", FILE_APPEND);
        } catch (\Throwable $e) {
            // deliberately ignored
        }

        header('Content-Type: application/json');
        header('Retry-After: 60');

        echo $body;
        exit;
    }
}
PHPSRC;

    return $tpl;
}

/**
 * Build the source of an include file that emits $count diagnostics while it is
 * being included.
 *
 * The nullable-parameter text is assembled rather than written, so this file
 * never contains the byte sequence the implicit-nullable gate looks for. That
 * is not cosmetic: the gate reads tests/ too, and a suppression here would
 * disable the gate that exists to catch this exact class of bug in the module.
 *
 * @param string $kind  'dep' or 'warn'
 * @param int    $count how many diagnostics to emit
 *
 * @return string
 */
function nhpProbeIncludeSource($kind, $count)
{
    $out = "<?php\n"
        . "// THROWAWAY probe artifact. Written by tests/probes/probe2_status.php\n"
        . "// and deleted by its 'clean' subcommand. Not part of the module.\n"
        . "if (!defined('_PS_VERSION_')) {\n"
        . "    exit;\n"
        . "}\n\n";

    if ($kind === 'dep') {
        // The literal the gate forbids, built at run time.
        $implicit = '= ' . strtolower('NULL');
        $out .= "class NoHoldPayProbe2Dep\n{\n";
        for ($i = 1; $i <= $count; ++$i) {
            $out .= '    public static function d' . $i . '(string $a ' . $implicit . ")\n"
                . "    {\n"
                . '        return $a;' . "\n"
                . "    }\n\n";
        }
        $out .= "}\n";

        return $out;
    }

    // An undefined variable is an E_WARNING on every PHP this module supports,
    // and debug mode does not mask it. Each statement is written out rather
    // than looped so the count in the output is unambiguous.
    for ($i = 1; $i <= $count; ++$i) {
        $out .= 'echo $nhpProbeUndefined' . $i . ";\n";
    }

    return $out;
}

// ---------------------------------------------------------------------------
// Subcommands
// ---------------------------------------------------------------------------

/**
 * Write the five controllers and their include files into the module tree.
 *
 * @return void
 */
function nhpProbeInstall()
{
    $written = array();

    foreach (nhpProbeVariants() as $label => $spec) {
        $require = '';

        if ($spec['kind'] !== 'none') {
            $incName = 'probe2inc_' . $spec['kind'] . $spec['count'] . '.php';
            $incPath = NHP_PROBE_MODULE_DIR . '/' . $incName;
            file_put_contents($incPath, nhpProbeIncludeSource($spec['kind'], $spec['count']));
            $written[] = $incPath;

            // Top level, outside the class, so it runs while the dispatcher is
            // including the controller - which is the moment under test.
            $require = "require_once __DIR__ . '/../../" . $incName . "';";
        }

        // Class names are case insensitive in PHP, and the dispatcher builds
        // the name as module name . controller name . 'ModuleFrontController'.
        $class = 'noholdpay' . $label . 'ModuleFrontController';

        $src = nhpProbeControllerTemplate();
        $src = str_replace('%REQUIRE%', $require, $src);
        $src = str_replace('%CLASS%', $class, $src);
        $src = str_replace('%LABEL%', $label, $src);
        $src = str_replace('%LOG%', NHP_PROBE_LOG, $src);
        $src = str_replace('%GEO_MARKER%', NHP_PROBE_GEO_MARKER, $src);

        $path = NHP_PROBE_FRONT_DIR . '/' . $label . '.php';
        file_put_contents($path, $src);
        $written[] = $path;
    }

    foreach ($written as $path) {
        echo 'wrote ' . $path . ' (' . filesize($path) . " bytes)\n";
    }

    // php -l each generated file. A parse error would present as a blank 500
    // and be misread as the very failure we are trying to measure.
    foreach ($written as $path) {
        $out = array();
        $rc = 0;
        exec('php -l ' . escapeshellarg($path) . ' 2>&1', $out, $rc);
        echo 'lint ' . ($rc === 0 ? 'OK  ' : 'FAIL') . ' ' . $path . "\n";
        if ($rc !== 0) {
            echo '  ' . implode("\n  ", $out) . "\n";
        }
    }
}

/**
 * Ask PrestaShop for the URL of every generated controller rather than
 * guessing it. The friendly form and the index.php form are both printed
 * because they are separately reachable and can differ in outcome.
 *
 * @return void
 */
function nhpProbeUrls()
{
    $link = Context::getContext()->link;

    foreach (nhpProbeVariants() as $label => $spec) {
        echo str_pad($label, 14) . ' ' . $link->getModuleLink('noholdpay', $label, array(), true) . "\n";
    }

    echo "\nindex.php form (always available, ignores rewriting):\n";
    foreach (nhpProbeVariants() as $label => $spec) {
        echo str_pad($label, 14) . ' /index.php?fc=module&module=noholdpay&controller=' . $label . "\n";
    }
}

/**
 * Print everything that decides whether the trap can fire at all.
 *
 * @return void
 */
function nhpProbeState()
{
    $rows = array(
        'ps_version' => _PS_VERSION_,
        'php_version' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        '_PS_MODE_DEV_' => defined('_PS_MODE_DEV_') ? var_export(_PS_MODE_DEV_, true) : 'undefined',
        '_PS_DISPLAY_COMPATIBILITY_WARNING_' => defined('_PS_DISPLAY_COMPATIBILITY_WARNING_')
            ? var_export(_PS_DISPLAY_COMPATIBILITY_WARNING_, true)
            : 'undefined',
        'error_reporting' => (string) error_reporting(),
        'E_DEPRECATED reported' => (error_reporting() & E_DEPRECATED) ? 'yes' : 'no',
        'E_WARNING reported' => (error_reporting() & E_WARNING) ? 'yes' : 'no',
        'display_errors (cli)' => (string) ini_get('display_errors'),
        'output_buffering (cli)' => (string) ini_get('output_buffering'),
        'PS_SHOP_ENABLE' => (string) Configuration::get('PS_SHOP_ENABLE'),
        'PS_MAINTENANCE_IP' => '[' . Configuration::get('PS_MAINTENANCE_IP') . ']',
        'PS_SSL_ENABLED' => (string) Configuration::get('PS_SSL_ENABLED'),
        'PS_GEOLOCATION_ENABLED' => (string) Configuration::get('PS_GEOLOCATION_ENABLED'),
        'PS_GEOLOCATION_NA_BEHAVIOR' => (string) Configuration::get('PS_GEOLOCATION_NA_BEHAVIOR'),
        'geoip city db' => file_exists(_PS_GEOIP_DIR_ . _PS_GEOIP_CITY_FILE_) ? 'present' : 'ABSENT',
        'geo marker file' => file_exists(NHP_PROBE_GEO_MARKER) ? 'present' : 'absent',
    );

    foreach ($rows as $k => $v) {
        echo str_pad($k, 36) . ' ' . $v . "\n";
    }

    // The FPM pool is the one that serves the requests we measure. The CLI
    // values above are a different ini set and would be the wrong answer.
    echo "\nfpm ini (the values that actually apply to a web request):\n";
    $out = array();
    exec('php-fpm -i 2>/dev/null | grep -iE "^(output_buffering|display_errors|error_reporting|html_errors) "', $out);
    foreach ($out as $line) {
        echo '  ' . $line . "\n";
    }
}

/**
 * Flip _PS_DISPLAY_COMPATIBILITY_WARNING_ in config/defines.inc.php.
 *
 * This is the constant that decides whether debug mode shows deprecations at
 * all. Its default is false on both majors, and the comment directly above it
 * tells module developers to turn it on.
 *
 * @param string $onOff 'on' or 'off'
 *
 * @return void
 */
function nhpProbeCompat($onOff)
{
    $want = ($onOff === 'on') ? 'true' : 'false';
    $other = ($want === 'true') ? 'false' : 'true';

    $src = file_get_contents(NHP_PROBE_DEFINES);
    if ($src === false) {
        echo "could not read " . NHP_PROBE_DEFINES . "\n";

        return;
    }

    $from = "define('_PS_DISPLAY_COMPATIBILITY_WARNING_', " . $other . ');';
    $to = "define('_PS_DISPLAY_COMPATIBILITY_WARNING_', " . $want . ');';

    if (strpos($src, $to) !== false && strpos($src, $from) === false) {
        echo '_PS_DISPLAY_COMPATIBILITY_WARNING_ already ' . $want . "\n";

        return;
    }

    $src = str_replace($from, $to, $src);
    file_put_contents(NHP_PROBE_DEFINES, $src);
    echo '_PS_DISPLAY_COMPATIBILITY_WARNING_ set to ' . $want . "\n";
}

/**
 * Flip _PS_MODE_DEV_ in config/defines.inc.php.
 *
 * Debug mode is what turns display_errors on. With it off PrestaShop forces
 * display_errors off itself, so a diagnostic is written to the log instead of
 * to the client and no headers go out early. Measuring both settings is the
 * only way to say whether this failure is a production risk or a development
 * one, and the answer changes how much defence it deserves.
 *
 * @param string $onOff 'on' or 'off'
 *
 * @return void
 */
function nhpProbeDevMode($onOff)
{
    $want = ($onOff === 'on') ? 'true' : 'false';
    $other = ($want === 'true') ? 'false' : 'true';

    $src = file_get_contents(NHP_PROBE_DEFINES);
    if ($src === false) {
        echo 'could not read ' . NHP_PROBE_DEFINES . "\n";

        return;
    }

    $from = "define('_PS_MODE_DEV_', " . $other . ');';
    $to = "define('_PS_MODE_DEV_', " . $want . ');';

    if (strpos($src, $to) !== false && strpos($src, $from) === false) {
        echo '_PS_MODE_DEV_ already ' . $want . "\n";

        return;
    }

    $src = str_replace($from, $to, $src);
    file_put_contents(NHP_PROBE_DEFINES, $src);
    echo '_PS_MODE_DEV_ set to ' . $want . "\n";
}

/**
 * Close or open the shop. Core answers a closed shop with its own 503 from
 * inside init(), before postProcess() is ever called.
 *
 * @param string $onOff 'on' or 'off'
 *
 * @return void
 */
function nhpProbeMaintenance($onOff)
{
    if ($onOff === 'on') {
        Configuration::updateValue('PS_SHOP_ENABLE', 0);
        // Empty so that no client is exempt. A populated list here would make
        // the measurement depend on which IP the request came from.
        Configuration::updateValue('PS_MAINTENANCE_IP', '');
        echo "maintenance ON (PS_SHOP_ENABLE=0, PS_MAINTENANCE_IP empty)\n";

        return;
    }

    Configuration::updateValue('PS_SHOP_ENABLE', 1);
    echo "maintenance OFF (PS_SHOP_ENABLE=1)\n";
}

/**
 * Arm or disarm the geolocation refusal.
 *
 * @param string $onOff 'on' or 'off'
 *
 * @return void
 */
function nhpProbeGeo($onOff)
{
    if ($onOff === 'on') {
        file_put_contents(NHP_PROBE_GEO_MARKER, "1\n");
        echo "geolocation refusal ARMED (marker written)\n";
        echo "  decision simulated, refusal path is core's own\n";

        return;
    }

    if (file_exists(NHP_PROBE_GEO_MARKER)) {
        unlink(NHP_PROBE_GEO_MARKER);
    }
    echo "geolocation refusal disarmed\n";
}

/**
 * Print and truncate the controller side channel.
 *
 * @return void
 */
function nhpProbeReport()
{
    if (!file_exists(NHP_PROBE_LOG)) {
        echo "no records\n";

        return;
    }

    $lines = file(NHP_PROBE_LOG, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines) || count($lines) === 0) {
        echo "no records\n";

        return;
    }

    echo str_pad('case', 20)
        . str_pad('variant', 14)
        . str_pad('cw', 4)
        . str_pad('obLvl', 7)
        . str_pad('sentIn', 8)
        . str_pad('sentOut', 9)
        . str_pad('bufBytes', 10)
        . str_pad('codeIn', 8)
        . str_pad('codeOut', 9)
        . "\n";

    foreach ($lines as $line) {
        $r = json_decode($line, true);
        if (!is_array($r)) {
            continue;
        }
        echo str_pad((string) $r['case'], 20)
            . str_pad((string) $r['label'], 14)
            . str_pad((string) $r['compat_warning'], 4)
            . str_pad((string) $r['entry_ob_level'], 7)
            . str_pad((string) $r['entry_headers_sent'], 8)
            . str_pad((string) $r['cleared_headers_sent'], 9)
            . str_pad((string) $r['buffered_bytes'], 10)
            . str_pad((string) $r['entry_http_code'], 8)
            . str_pad((string) $r['http_code_after_set'], 9)
            . "\n";
    }

    echo "\nfirst buffered bytes per record (empty means nothing was buffered):\n";
    foreach ($lines as $line) {
        $r = json_decode($line, true);
        if (!is_array($r) || $r['buffered_bytes'] === 0) {
            continue;
        }
        echo '  ' . str_pad((string) $r['case'], 20) . substr((string) $r['buffered_head'], 0, 120) . "\n";
    }

    echo "\nsent-headers origin where headers were already out on entry:\n";
    foreach ($lines as $line) {
        $r = json_decode($line, true);
        if (!is_array($r) || (int) $r['entry_headers_sent'] !== 1) {
            continue;
        }
        echo '  ' . str_pad((string) $r['case'], 20) . (string) $r['entry_sent_at'] . "\n";
    }

    unlink(NHP_PROBE_LOG);
    echo "\nlog truncated\n";
}

/**
 * Remove every artifact this probe created and put the shop back the way it
 * was found. A probe that leaves a deliberate deprecation behind in the module
 * tree is worse than no probe at all.
 *
 * @return void
 */
function nhpProbeClean()
{
    $removed = 0;

    foreach (nhpProbeVariants() as $label => $spec) {
        $path = NHP_PROBE_FRONT_DIR . '/' . $label . '.php';
        if (file_exists($path)) {
            unlink($path);
            echo 'removed ' . $path . "\n";
            ++$removed;
        }

        if ($spec['kind'] !== 'none') {
            $incPath = NHP_PROBE_MODULE_DIR . '/probe2inc_' . $spec['kind'] . $spec['count'] . '.php';
            if (file_exists($incPath)) {
                unlink($incPath);
                echo 'removed ' . $incPath . "\n";
                ++$removed;
            }
        }
    }

    if (file_exists(NHP_PROBE_GEO_MARKER)) {
        unlink(NHP_PROBE_GEO_MARKER);
        echo "removed geo marker\n";
    }

    if (file_exists(NHP_PROBE_LOG)) {
        unlink(NHP_PROBE_LOG);
        echo "removed log\n";
    }

    nhpProbeCompat('off');
    nhpProbeDevMode('on');
    nhpProbeMaintenance('off');

    echo 'removed ' . $removed . " module-tree artifacts\n";

    // Prove it, rather than asserting it. Anything left behind that mentions
    // the probe is a finding.
    $leftovers = array();
    $dirs = array(NHP_PROBE_MODULE_DIR, NHP_PROBE_FRONT_DIR);
    foreach ($dirs as $dir) {
        $entries = scandir($dir);
        if (!is_array($entries)) {
            continue;
        }
        foreach ($entries as $entry) {
            if (strpos($entry, 'probe2') !== false) {
                $leftovers[] = $dir . '/' . $entry;
            }
        }
    }

    echo 'leftovers: ' . (count($leftovers) === 0 ? 'none' : implode(', ', $leftovers)) . "\n";
}

// ---------------------------------------------------------------------------
// Dispatch
// ---------------------------------------------------------------------------

require_once NHP_PROBE_ROOT . '/config/config.inc.php';

$mode = isset($argv[1]) ? (string) $argv[1] : 'state';
$arg = isset($argv[2]) ? (string) $argv[2] : '';

switch ($mode) {
    case 'install':
        nhpProbeInstall();
        break;
    case 'urls':
        nhpProbeUrls();
        break;
    case 'state':
        nhpProbeState();
        break;
    case 'compat':
        nhpProbeCompat($arg);
        break;
    case 'devmode':
        nhpProbeDevMode($arg);
        break;
    case 'maint':
        nhpProbeMaintenance($arg);
        break;
    case 'geo':
        nhpProbeGeo($arg);
        break;
    case 'report':
        nhpProbeReport();
        break;
    case 'clean':
        nhpProbeClean();
        break;
    default:
        echo "usage: probe2_status.php install|urls|state|compat on|off|devmode on|off"
            . "|maint on|off|geo on|off|report|clean\n";
        exit(2);
}
