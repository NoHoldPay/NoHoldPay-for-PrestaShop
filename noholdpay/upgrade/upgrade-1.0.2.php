<?php
/**
 * Carry a shop from 1.0.1 to 1.0.2. This one repairs nothing, and says so.
 *
 * WHY IT EXISTS AT ALL. PrestaShop reads the version a module SHIPS from
 * config.xml and compares it with the version it believes is installed. Every
 * upgrade-x.y.z.php above the installed one runs, in version order, and the new
 * version is then written to the module table. This module ships one script per
 * version deliberately, and build.sh refuses an archive whose config.xml names a
 * version with no script behind it, so that a plain unzip over the old folder
 * always upgrades the shop rather than leaving a merchant to uninstall and
 * reinstall.
 *
 * WHAT 1.0.2 CHANGED, and why none of it needs a migration.
 *
 * The settle tolerance is now sized from the currency each payment was QUOTED
 * in rather than from the shop's ambient currency. That is a code path, not a
 * stored value: nothing on disk was written in the wrong unit, and nothing that
 * was already settled is re-examined. A shop that never sold in a currency other
 * than its default was never affected in the first place.
 *
 * The one piece of stale DATA this version knows about is last_failure rows
 * holding a still-in-flight reason - an earlier build recorded "your buyer has
 * not paid yet" as a fault, so the order page showed a warning naming an
 * internal token on perfectly healthy orders. That is NOT cleaned up here, and
 * the omission is deliberate: the panel already refuses to treat an in-flight
 * reason as a failure when it renders, which covers every such row on every
 * shop with no migration, including rows an older build writes after this one
 * has run. Clearing the column as well would be a second fix for a problem that
 * already has one, and a write against merchant data buys nothing over a read.
 *
 * IT ALWAYS REPORTS SUCCESS, for the same reason its predecessor does: returning
 * false leaves the module table on the old version, so core offers the same
 * upgrade again on every page load and the merchant is stuck on a build that has
 * already been replaced on disk.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param mixed $module the module instance core hands over
 *
 * @return bool always true, see the file header
 */
function upgrade_module_1_0_2($module)
{
    // Named and returning true so core records the version. There is nothing to
    // do, and inventing work for a script that has none is how a no-op upgrade
    // becomes a real one by accident.
    unset($module);

    return true;
}
