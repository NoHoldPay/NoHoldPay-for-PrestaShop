<?php
/**
 * Layer-1 test bootstrap for the NoHoldPay PrestaShop module.
 *
 * Defines the handful of PrestaShop constants the pure layer is allowed to see,
 * then loads every file in noholdpay/lib/. The pure layer must run with nothing
 * but PHP, so this file deliberately loads no PrestaShop code at all - if a lib
 * file ever needs more than the constants below, that is the bug, not this file.
 *
 * _PS_VERSION_ is defined here rather than stubbed out of the lib files, so the
 * direct-access guard in every shipped file stays honest and still executes.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '9.1.4');
}

// Harmless placeholders. Nothing in the pure layer may touch a database, but a
// later phase's schema helper builds DDL strings from these, and a string
// builder is testable without a server.
if (!defined('_DB_PREFIX_')) {
    define('_DB_PREFIX_', 'ps_');
}
if (!defined('_MYSQL_ENGINE_')) {
    define('_MYSQL_ENGINE_', 'InnoDB');
}

// The deprecation trap this module guards against only fires with display_errors
// on, which is what dev mode does. Keeping it true here means a stray notice in
// a lib file shows up in the suite output rather than being swallowed.
if (!defined('_PS_MODE_DEV_')) {
    define('_PS_MODE_DEV_', true);
}

$nhpLibDir = dirname(__DIR__) . '/noholdpay/lib';
$nhpLibFiles = glob($nhpLibDir . '/*.php');
if (!is_array($nhpLibFiles)) {
    $nhpLibFiles = [];
}
sort($nhpLibFiles);

foreach ($nhpLibFiles as $nhpLibFile) {
    // Skip the conventional directory stub. It is not a class file: it sends a
    // redirect and then calls exit, so requiring it here ends the process
    // before a single case runs, and the runner never reaches the line that
    // reports a result. The suite then prints nothing and exits 0, which reads
    // as a pass. PrestaShop's own dispatcher skips index.php for the same
    // reason when it scans a module's controllers.
    if (basename($nhpLibFile) === 'index.php') {
        continue;
    }
    require_once $nhpLibFile;
}

unset($nhpLibDir, $nhpLibFiles, $nhpLibFile);
