<?php
/**
 * Repair the buyer-visible order status names on a shop that installed an
 * earlier build.
 *
 * WHAT RUNS THESE AND WHEN. PrestaShop keeps the version it believes is
 * installed in the module table, and it reads the version a module SHIPS from
 * config.xml, which it parses instead of instantiating the module. Those two
 * disagreeing is the entire upgrade trigger: on the next back office page load
 * core runs every upgrade-x.y.z.php in this directory whose version is above
 * the installed one, in version order, and then writes the new version to the
 * table. Shipping config.xml is therefore what makes a plain unzip over the old
 * folder upgrade the shop. A module without it is upgraded by nobody, and the
 * merchant has to uninstall and reinstall, which is the one thing an upgrade
 * script exists to avoid.
 *
 * The function name is the file name with the dots turned into underscores.
 * Core builds it that way and calls it with the module instance. A mismatch is
 * silent: core reports the upgrade as applied and the body never runs.
 *
 * WHAT THIS ONE DOES. The name of an order status, and the mail template it
 * names, are written ONCE, when the status is created, for the languages the
 * shop had at that moment. Nothing in a running module ever revisits them. So a
 * shop that installed while this module only knew the English name shows
 * "Awaiting crypto payment" to a French buyer in the middle of a French order
 * history page, forever, and a shop that has since added a language shows that
 * buyer a blank status. Both are buyer-visible and neither can fix itself.
 *
 * It never overwrites a name the merchant wrote. See the backfill itself for
 * the rule and for what it counts.
 *
 * IT ALWAYS REPORTS SUCCESS. Returning false leaves the module table on the old
 * version, so core offers the same upgrade again on every page load and the
 * merchant is stuck. What this script repairs is a wording, and a wording that
 * could not be repaired is not a reason to hold a shop on an old build. The
 * reasons are written to the shop log instead.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

// Core loads the module class before it runs an upgrade, and loading that file
// is what pulls in the library. The guard is here because require_once is free
// when the class is already present, and because a script that fatals on a
// missing class takes the whole back office page with it.
if (!class_exists('NoHoldPayStates')) {
    require_once dirname(__DIR__) . '/lib/States.php';
}
if (!class_exists('NoHoldPayLog')) {
    require_once dirname(__DIR__) . '/lib/Log.php';
}

/**
 * @param mixed $module the module instance core hands over
 *
 * @return bool always true, see the file header
 */
function upgrade_module_1_0_1($module)
{
    try {
        // Arms the log redaction before anything can write an entry. The module
        // does this at every other entry point for the same reason.
        if (is_object($module) && method_exists($module, 'armLogScrubbing')) {
            $module->armLogScrubbing();
        }

        $name = 'noholdpay';
        if (is_object($module) && isset($module->name) && is_string($module->name) && $module->name !== '') {
            $name = $module->name;
        }

        $states = new NoHoldPayStates($name);
        $report = $states->backfillNames();

        $written = 0;
        $skipped = 0;
        foreach ($report as $one) {
            if (!is_array($one)) {
                continue;
            }
            $written += (int) $one['inserted'] + (int) $one['updated'];
            $skipped += (int) $one['skipped'];
        }

        NoHoldPayLog::info(
            'NoHoldPay order status names were brought up to date',
            array('rows_written' => $written, 'rows_skipped' => $skipped)
        );
    } catch (\Throwable $e) {
        // \Throwable and not \Exception. A TypeError out of a language row that
        // came back in a shape nobody expected is an Error, and letting it
        // escape would turn a cosmetic repair into a fatal on the merchant's
        // module page.
        try {
            NoHoldPayLog::error(
                'upgrade_state_names_failed',
                'The NoHoldPay order status names could not be brought up to date',
                array(
                    'exception' => get_class($e),
                    'reason' => $e->getMessage(),
                )
            );
        } catch (\Throwable $ignored) {
            // Logging is never allowed to be the thing that breaks a page.
            return true;
        }
    }

    return true;
}
