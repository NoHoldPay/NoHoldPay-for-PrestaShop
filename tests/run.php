<?php
/**
 * Dependency-free Layer-1 test runner for the NoHoldPay PrestaShop module.
 *
 * No PHPUnit, no composer, no autoloader. The module ships zero dependencies,
 * so the suite that guards it ships zero dependencies too - otherwise the only
 * environment the tests have ever run in is one the module never sees.
 *
 * Every assertion is STRICT. A money helper that returns null where the caller
 * expected 0 is the exact bug class this suite exists to catch, and PHP's loose
 * comparison rules hide it: null == 0, '' == 0 and '0.0' == '0' are all true.
 * So eq() compares with === and prints the type and the byte length of both
 * sides on failure, because "expected 0, got 0" is not a usable failure report.
 *
 * Usage:
 *   php tests/run.php
 *   php tests/run.php --filter=Money
 *   php -d disable_functions=bccomp,bcadd tests/run.php
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

require_once __DIR__ . '/bootstrap.php';

class NoHoldPayTestRunner
{
    /** @var string basename of the case file currently executing */
    private $file = '';

    /** @var int assertions across the whole run */
    private $total = 0;

    /** @var int failed assertions across the whole run */
    private $failed = 0;

    /** @var int assertions in the current file */
    private $fileTotal = 0;

    /** @var int failed assertions in the current file */
    private $fileFailed = 0;

    /** @var array labels already used in the current file, as a set */
    private $labels = [];

    /**
     * @param string $file
     *
     * @return void
     */
    public function beginFile($file)
    {
        $this->file = (string) $file;
        $this->fileTotal = 0;
        $this->fileFailed = 0;
        $this->labels = [];
    }

    /**
     * @return void
     */
    public function endFile()
    {
        printf(
            "  %-34s %d/%d\n",
            $this->file,
            $this->fileTotal - $this->fileFailed,
            $this->fileTotal
        );
    }

    /**
     * Strict equality. The only comparison this suite is allowed to make.
     *
     * @param string $label
     * @param mixed  $actual
     * @param mixed  $expected
     *
     * @return void
     */
    public function eq($label, $actual, $expected)
    {
        $this->record(
            $label,
            $actual === $expected,
            self::render($expected),
            self::render($actual)
        );
    }

    /**
     * @param string $label
     * @param mixed  $condition
     *
     * @return void
     */
    public function true($label, $condition)
    {
        $this->record($label, $condition === true, 'BOOL(true)', self::render($condition));
    }

    /**
     * @param string $label
     * @param mixed  $condition
     *
     * @return void
     */
    public function false($label, $condition)
    {
        $this->record($label, $condition === false, 'BOOL(false)', self::render($condition));
    }

    /**
     * @param string $label
     * @param mixed  $actual
     *
     * @return void
     */
    public function null($label, $actual)
    {
        $this->record($label, $actual === null, 'NULL', self::render($actual));
    }

    /**
     * A case file that threw, or returned something uncallable. Counted as a
     * failure so one fatal cannot quietly reduce the suite to the cases that
     * happened to run before it.
     *
     * @param string $message
     *
     * @return void
     */
    public function fatal($message)
    {
        $this->record('(case file aborted)', false, 'the file to run to completion', (string) $message);
    }

    /**
     * @return int
     */
    public function total()
    {
        return $this->total;
    }

    /**
     * @return int
     */
    public function failed()
    {
        return $this->failed;
    }

    /**
     * @param string $label
     * @param bool   $ok
     * @param string $expected
     * @param string $actual
     *
     * @return void
     */
    private function record($label, $ok, $expected, $actual)
    {
        $label = (string) $label;
        ++$this->total;
        ++$this->fileTotal;

        // A duplicated label means two different cases report under one name, so
        // a regression in the second is indistinguishable from the first. Treat
        // it as a failure of the suite rather than a style note.
        if (isset($this->labels[$label])) {
            $ok = false;
            $expected = 'a label unique within the file';
            $actual = 'a label already used in this file';
        }
        $this->labels[$label] = true;

        if ($ok === true) {
            return;
        }

        ++$this->failed;
        ++$this->fileFailed;
        printf("FAIL  %s :: %s\n", $this->file, $label);
        printf("        expected  %s\n", $expected);
        printf("        actual    %s\n", $actual);
    }

    /**
     * Render a value so that '0', 0, 0.0, null, false and '' are all visibly
     * different from each other. This is the whole point of the runner.
     *
     * @param mixed $value
     * @param int   $depth
     *
     * @return string
     */
    private static function render($value, $depth = 0)
    {
        if ($value === null) {
            return 'NULL';
        }
        if ($value === true) {
            return 'BOOL(true)';
        }
        if ($value === false) {
            return 'BOOL(false)';
        }
        if (is_int($value)) {
            return 'INT(' . $value . ')';
        }
        if (is_float($value)) {
            if (is_nan($value)) {
                return 'FLOAT(NAN)';
            }
            if (!is_finite($value)) {
                return 'FLOAT(' . ($value > 0 ? 'INF' : '-INF') . ')';
            }

            return 'FLOAT(' . sprintf('%.17G', $value) . ')';
        }
        if (is_string($value)) {
            return 'STRING(' . strlen($value) . ')"' . self::printable($value) . '"';
        }
        if (is_array($value)) {
            if ($depth > 2) {
                return 'ARRAY(' . count($value) . ')[...]';
            }
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = self::render($key, $depth + 1) . ' => ' . self::render($item, $depth + 1);
            }

            return 'ARRAY(' . count($value) . ')[' . implode(', ', $parts) . ']';
        }
        if (is_object($value)) {
            return 'OBJECT(' . get_class($value) . ')';
        }

        return 'OTHER(' . gettype($value) . ')';
    }

    /**
     * Make control bytes visible so a stray newline or NUL in an expected string
     * is readable in the failure report instead of reformatting it.
     *
     * @param string $value
     *
     * @return string
     */
    private static function printable($value)
    {
        $out = '';
        for ($i = 0, $len = strlen($value); $i < $len; ++$i) {
            $byte = $value[$i];
            $ord = ord($byte);
            if ($ord < 32 || $ord > 126) {
                $out .= '\x' . strtoupper(str_pad(dechex($ord), 2, '0', STR_PAD_LEFT));
            } else {
                $out .= $byte;
            }
        }

        return $out;
    }
}

/**
 * Run one case file in its own variable scope.
 *
 * @param NoHoldPayTestRunner $t
 * @param string              $path
 *
 * @return void
 */
function nhpRunCaseFile($t, $path)
{
    try {
        $case = include $path;
        if (!is_callable($case)) {
            $t->fatal('the case file returned ' . gettype($case) . ', expected a closure');

            return;
        }
        $case($t);
    } catch (\Throwable $e) {
        // \Throwable, not \Exception: a TypeError from a helper called with the
        // wrong shape is an Error, and catching only Exception would let it kill
        // the whole run instead of failing one file.
        $t->fatal(get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    }
}

$nhpFilter = null;
$nhpArgs = isset($argv) && is_array($argv) ? array_slice($argv, 1) : [];
foreach ($nhpArgs as $nhpArg) {
    if (strpos($nhpArg, '--filter=') === 0) {
        $nhpCandidate = substr($nhpArg, strlen('--filter='));
        $nhpFilter = $nhpCandidate === '' ? null : $nhpCandidate;
    }
}

// Print the bcmath posture up front. The suite is meant to be run twice, once
// with bcmath and once without, and a run whose output does not say which one it
// was is not evidence of anything.
printf(
    "bcmath: bccomp=%s bcadd=%s  php=%s\n",
    function_exists('bccomp') ? 'yes' : 'no',
    function_exists('bcadd') ? 'yes' : 'no',
    PHP_VERSION
);

$nhpFiles = glob(__DIR__ . '/cases/*.php');
if (!is_array($nhpFiles)) {
    $nhpFiles = [];
}
sort($nhpFiles);

$nhpRunner = new NoHoldPayTestRunner();
$nhpRan = 0;

foreach ($nhpFiles as $nhpFile) {
    $nhpBase = basename($nhpFile);
    if ($nhpFilter !== null && strpos($nhpBase, $nhpFilter) === false) {
        continue;
    }
    ++$nhpRan;
    $nhpRunner->beginFile($nhpBase);
    nhpRunCaseFile($nhpRunner, $nhpFile);
    $nhpRunner->endFile();
}

if ($nhpRan === 0) {
    printf("no case files matched%s\n", $nhpFilter === null ? '' : ' --filter=' . $nhpFilter);
    exit(1);
}

// A run that asserted nothing is a failure, not a pass. It has happened: adding
// the conventional index.php stub to noholdpay/lib/ made the bootstrap require a
// file that calls exit, so the process ended before the first case and before
// this line, and the suite reported nothing at all while exiting 0. A green run
// with no output is the one result that must never be mistaken for success, so
// the count is checked rather than assumed.
if ($nhpRunner->total() === 0) {
    printf("%d case files ran and asserted nothing at all\n", $nhpRan);
    exit(1);
}

printf(
    "%d/%d passed\n",
    $nhpRunner->total() - $nhpRunner->failed(),
    $nhpRunner->total()
);

exit($nhpRunner->failed() > 0 ? 1 : 0);
