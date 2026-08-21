<?php
/**
 * Layer-1 cases for what leaves this repository.
 *
 * None of this is logic, and all of it is invisible until it is wrong on
 * somebody else's shop. PrestaShop works out the module's name by looking
 * inside the archive for a directory holding a PHP file of the same name, so an
 * archive whose top level is the repository folder installs a module whose
 * class is never found and whose failure names nothing. The build script is not
 * run here - the suite runs inside PHP images that ship no zip binary, and the
 * workflow runs it for real on every push - so what is checked is that the
 * script still says what it is for, that the release path exists, and that the
 * README does not claim more than has been proved.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

return function ($t) {
    $root = dirname(dirname(__DIR__));

    // --- the build script ----------------------------------------------------

    $buildFile = $root . '/build.sh';
    $build = is_file($buildFile) ? (string) file_get_contents($buildFile) : '';

    $t->true('the build script ships', $build !== '');

    // The one rule core actually enforces. Everything else in the archive can be
    // right and the module still installs under the wrong name.
    $t->true(
        'the archive is built from the module directory by name',
        strpos($build, 'MODULE="noholdpay"') !== false
            && strpos($build, 'zip -rq "$OUT" "$MODULE"') !== false
    );
    $t->true(
        'the build refuses an archive with anything outside that directory',
        strpos($build, 'the archive has entries outside') !== false
    );
    $t->true(
        'the build proves the entry point core looks for is in the archive',
        strpos($build, '$MODULE/$MODULE.php is not in the archive') !== false
    );

    // The module table stores the version in a VARCHAR(8) with sql_mode empty,
    // so a longer one is truncated in silence and the shop then believes an
    // upgrade is pending on every request.
    $t->true(
        'the build refuses a version that would not fit its column',
        strpos($build, 'MAX_VERSION_BYTES=8') !== false
    );
    $t->true(
        'the build refuses anything but plain three-part semver',
        strpos($build, 'is not plain three-part semver') !== false
    );
    // Two places declare the version and core reads a different one of them for
    // each half of its upgrade decision.
    $t->true(
        'the build refuses a version the two declarations disagree on',
        strpos($build, 'and the module class says') !== false
    );

    // The zip runs from inside the staging directory, because that is what makes
    // the archive's top level the module directory rather than the path it was
    // copied from. So a relative destination is resolved there, against files
    // that are deleted a moment later, while the removal ahead of it and the
    // check behind it both run in the repository. Left unresolved, the header's
    // own second usage line cannot write an archive at all, and naming the
    // artifact that is already there deletes it and writes no replacement.
    //
    // Asserted as an ordering rather than as a line of text, because what makes
    // it correct is that the resolution happens after the destination is read
    // from the argument and before anything acts on it.
    $outFromArgument = strpos($build, 'OUT="${1:-');
    $outResolved = strpos($build, 'OUT="$ROOT/$OUT"');
    $outRemoved = strpos($build, 'rm -f "$OUT"');
    $t->true(
        'the build resolves a relative destination against the repository before it acts on it',
        $outFromArgument !== false
            && $outResolved !== false
            && $outRemoved !== false
            && $outFromArgument < $outResolved
            && $outResolved < $outRemoved
    );

    // The suite globs the library directory and would run inside a merchant's
    // shop if it were ever packaged with it.
    $t->true(
        'the build refuses an archive carrying the suite or a dependency tree',
        strpos($build, "grep -E '(^|/)(tests|vendor|node_modules)/") !== false
    );

    // A mail template shipped without its text half fails to send in exactly
    // the same place as one that was never shipped, and on the awaiting status
    // that place is a 500 in the buyer's browser on a request that has already
    // created their order. The rule is derived from the archive rather than from
    // the list of names above it, so it holds for a template nobody has written
    // yet, and the suite checks the same pairing against the working tree.
    $t->true(
        'the build refuses a mail template that is missing a half or its prefix',
        strpos($build, 'the mail templates in the archive are not sendable') !== false
    );

    // --- the workflow --------------------------------------------------------

    $workflowFile = $root . '/.github/workflows/ci.yml';
    $workflow = is_file($workflowFile) ? (string) file_get_contents($workflowFile) : '';

    $t->true('the workflow ships', $workflow !== '');
    $t->true('the workflow runs the suite', strpos($workflow, 'tests/run.php') !== false);
    $t->true('the workflow runs the gates', strpos($workflow, 'bash tests/checks.sh') !== false);
    $t->true('the workflow builds the archive', strpos($workflow, 'bash build.sh') !== false);

    // The floor is exercised rather than asserted. A builtin added after 7.2
    // parses cleanly on a modern PHP and fatals only on the merchant's host.
    $t->true('the workflow runs the suite on the 7.2 floor', strpos($workflow, "'7.2'") !== false);
    // And on the version whose deprecations send headers before PrestaShop opens
    // its output buffer, after which a deliberate 503 in the webhook is a 200.
    $t->true('the workflow runs the suite on the newest supported PHP', strpos($workflow, "'8.5'") !== false);
    // Both money paths, on every version. A helper that answers differently
    // depending on whether the host has bcmath is the bug this catches.
    $t->true(
        'the workflow runs the suite without bcmath and without mbstring',
        strpos($workflow, 'disable_functions=bccomp') !== false
    );

    $t->true(
        'the workflow attaches the archive to a release tag',
        strpos($workflow, 'gh release upload') !== false
            && strpos($workflow, "startsWith(github.ref, 'refs/tags/v')") !== false
    );
    // A tag naming a version the archive does not carry publishes a zip nobody
    // can match to a release.
    $t->true(
        'the release refuses a tag that disagrees with the packaged version',
        strpos($workflow, 'does not match the packaged version') !== false
    );

    // --- the gates -----------------------------------------------------------
    //
    // A gate is a function plus a name in the GATES list, and the list is what
    // the runner actually walks. So a gate written and not listed is not a weak
    // gate, it is no gate at all: it never runs, it can never fail, and the run
    // still reports success. Nothing about the file looks wrong, which is the
    // same silent-no-op shape the library-loading gate exists to catch.
    //
    // Checked as an invariant over every gate rather than by naming them, so it
    // holds for gates nobody has written yet.

    $checksFile = $root . '/tests/checks.sh';
    $checks = is_file($checksFile) ? (string) file_get_contents($checksFile) : '';

    $t->true('the gate script ships', $checks !== '');

    $defined = array();
    if (preg_match_all('/^(gate_[A-Za-z0-9_]+)\(\)/m', $checks, $m)) {
        $defined = $m[1];
    }
    $t->true('the gate script defines gates', count($defined) > 0);

    $listed = array();
    if (preg_match('/\nGATES="\n(.*?)"\n/s', $checks, $m)) {
        $listed = preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);
    }
    $t->true('the gate script lists the gates it runs', count($listed) > 0);

    $unlisted = array_values(array_diff($defined, $listed));
    $t->true(
        'every gate that is defined is in the list the runner walks: ' . implode(', ', $unlisted),
        $unlisted === array()
    );

    $undefined = array_values(array_diff($listed, $defined));
    $t->true(
        'every gate in the list is defined: ' . implode(', ', $undefined),
        $undefined === array()
    );

    // --- the README ----------------------------------------------------------
    //
    // The one deliverable that can lie without any test noticing. These are the
    // two things a reader has to be told, and both were true when this was
    // written: no test key for the real platform existed in the build
    // environment, and multistore is designed for but exercised on one shop.

    $readme = is_file($root . '/README.md') ? (string) file_get_contents($root . '/README.md') : '';

    $t->true('the README ships', $readme !== '');
    $t->true(
        'the README says the real platform wire contract has never been exercised',
        strpos($readme, 'pk_test_') !== false
    );
    $t->true(
        'the README says multistore is designed for and not tested',
        stripos($readme, 'multistore') !== false
    );
    $t->true(
        'the README names the PrestaShop versions the module is verified against',
        strpos($readme, '8.0.5') !== false
            && strpos($readme, '8.2.7') !== false
            && strpos($readme, '9.1.4') !== false
    );
    $t->true(
        'the README says how to run the suite and the gates',
        strpos($readme, 'php tests/run.php') !== false
            && strpos($readme, 'bash tests/checks.sh') !== false
    );
};
