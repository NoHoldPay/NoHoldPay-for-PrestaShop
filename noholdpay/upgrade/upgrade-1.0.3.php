<?php
/**
 * Carry a shop from 1.0.2 to 1.0.3. Like its predecessor it repairs nothing.
 *
 * It exists because core only records a new version when a script for it runs, and
 * build.sh refuses an archive whose config.xml names a version without one.
 *
 * 1.0.3 changes what a merchant reads when they accepted less than the order
 * requires: the order page now says at once that the payment needs a decision,
 * and stops saying it when the order is marked paid. A payment held by an older
 * version gets the same warning the next time it is checked.
 *
 * IT ALWAYS REPORTS SUCCESS: returning false leaves the module table on the old
 * version, and core then offers the same upgrade again on every page load.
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
function upgrade_module_1_0_3($module)
{
    // Named and returning true so core records the version. There is nothing to
    // do, and inventing work for a script that has none is how a no-op upgrade
    // becomes a real one by accident.
    unset($module);

    return true;
}
