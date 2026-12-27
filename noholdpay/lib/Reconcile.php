<?php
/**
 * The safety net under the platform's delivery ladder.
 *
 * NoHoldPay retries a webhook nine times over roughly thirty-five hours and
 * then marks the delivery exhausted forever. A shop that is down, firewalled,
 * behind an expired certificate or simply misconfigured for a day and a half
 * therefore ends up holding confirmed payments that will never be delivered
 * again: the crypto is in the merchant's own wallet, the order sits unpaid, and
 * nothing anywhere tells anyone. This class is the only thing in the module
 * that can close that gap, and none of the surveyed PrestaShop crypto modules
 * ships an equivalent.
 *
 * THE RULE THAT GOVERNS EVERY BRANCH BELOW: NEVER CANCEL ON A TIMER ALONE.
 * Age selects a CANDIDATE and decides nothing else. Only the platform, asked
 * directly and answering, may close an order out. A reconciler that cancelled
 * because a clock ran out would cancel the orders that were paid while the shop
 * was unreachable, restore stock that was legitimately sold, and do all of it
 * silently - which is a strictly worse outcome than the abandoned orders it was
 * written to clear. Age in, evidence out.
 *
 * The corollary is that the age window is a COST control and not the safety
 * control. A window set too short costs an extra HTTP request; it cannot cause
 * a wrong cancellation, because the cancellation is gated on what the platform
 * says and not on what the clock says. The safety control is the API.
 *
 * Everything here is either a pure static or runs against an injected
 * collaborator, so the whole decision surface is reachable from a table with no
 * database, no network and no PrestaShop.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The reconciler was handed a collaborator it cannot drive.
 *
 * Raised from the constructor and never from a pass, so a wiring mistake shows
 * up before anything has been fetched or written rather than as a fatal halfway
 * through a settle.
 */
class NoHoldPayReconcileException extends \Exception
{
}

/**
 * The clock, injected so a test can place a row exactly on a boundary.
 *
 * Whole seconds, deliberately. Every timestamp this module compares against is
 * a MySQL DATETIME with one-second resolution, and the pass budget exists to
 * keep a page load short rather than to measure anything, so a sub-second clock
 * would add precision that nothing downstream can use and that no test could
 * assert against.
 */
interface NoHoldPayReconcileClock
{
    /**
     * @return int unix timestamp, whole seconds
     */
    public function now();
}

/**
 * The shipped clock.
 */
class NoHoldPaySystemClock implements NoHoldPayReconcileClock
{
    /**
     * @return int
     */
    public function now()
    {
        return time();
    }
}

/**
 * The two advisory locks a reconciler pass needs.
 *
 * Two named operations rather than one generic acquire(name), so that no caller
 * can invent a lock namespace. The payment lock MUST be the same one the
 * webhook settle path takes, because the whole point of it is that a reconciler
 * pass and a late delivery cannot both walk one payment's order set.
 */
interface NoHoldPayReconcileLocks
{
    /**
     * @param mixed $paymentId
     *
     * @return bool false means do not proceed, never "proceed unlocked"
     */
    public function acquirePayment($paymentId);

    /**
     * @param mixed $paymentId
     *
     * @return bool
     */
    public function releasePayment($paymentId);

    /**
     * @param mixed $idShop
     *
     * @return bool
     */
    public function acquirePass($idShop);

    /**
     * @param mixed $idShop
     *
     * @return bool
     */
    public function releasePass($idShop);
}

/**
 * The shipped locks, built on the module's one lock-naming implementation.
 *
 * The payment lock is named exactly the way the webhook names it, through the
 * same call, because two spellings of one lock name is two locks.
 *
 * The pass lock reuses the payment scope with a key no platform payment id can
 * carry. Even if one somehow did, the worst reachable consequence is that a
 * maintenance pass and one payment's settle serialise against each other, which
 * is a thing both of them want anyway. A collision here costs waiting, never
 * lost exclusion.
 */
class NoHoldPaySchemaLocks implements NoHoldPayReconcileLocks
{
    /** Prefix on the pass lock's key. Payment ids are platform uuids. */
    const PASS_KEY_PREFIX = 'reconcile-pass.';

    /**
     * @param mixed $paymentId
     *
     * @return bool
     */
    public function acquirePayment($paymentId)
    {
        return $this->acquire($this->paymentName($paymentId));
    }

    /**
     * @param mixed $paymentId
     *
     * @return bool
     */
    public function releasePayment($paymentId)
    {
        return NoHoldPaySchema::releaseLock($this->paymentName($paymentId));
    }

    /**
     * @param mixed $idShop
     *
     * @return bool
     */
    public function acquirePass($idShop)
    {
        return $this->acquire($this->passName($idShop));
    }

    /**
     * @param mixed $idShop
     *
     * @return bool
     */
    public function releasePass($idShop)
    {
        return NoHoldPaySchema::releaseLock($this->passName($idShop));
    }

    /**
     * @param mixed $name
     *
     * @return bool
     */
    private function acquire($name)
    {
        if ($name === null) {
            return false;
        }

        return NoHoldPaySchema::acquireLock($name);
    }

    /**
     * @param mixed $paymentId
     *
     * @return string|null
     */
    private function paymentName($paymentId)
    {
        return NoHoldPaySchema::lockName(NoHoldPaySchema::LOCK_SCOPE_PAY, $paymentId);
    }

    /**
     * @param mixed $idShop
     *
     * @return string|null
     */
    private function passName($idShop)
    {
        return NoHoldPaySchema::lockName(
            NoHoldPaySchema::LOCK_SCOPE_PAY,
            self::PASS_KEY_PREFIX . (int) $idShop
        );
    }
}

class NoHoldPayReconcile
{
    /**
     * The platform's delivery ladder, in seconds.
     *
     * Nine attempts separated by eight waits of 10s, 30s, 2m, 10m, 30m, 2h, 8h
     * and 24h. Their sum is what "about thirty-five hours" means, and it is
     * written out here as the sum rather than as a rounded number of hours so
     * that a future change to one rung can be applied to the arithmetic it
     * actually affects.
     */
    const LADDER_SECONDS = 124960;

    /**
     * How far past the ladder a row must age before it becomes a candidate.
     *
     * GENEROUS ON PURPOSE. Every rung carries up to a quarter more delay than
     * its nominal value, so a ladder that jitters high on all eight runs for
     * about eight and three quarter hours longer than the nominal figure above.
     * A margin sized to the nominal ladder would therefore start acting while
     * the platform was still legitimately trying, and the case that costs
     * something is the one where our reconciler reads a payment as expired,
     * cancels the order and restores its stock, and the platform's last attempt
     * then delivers the confirmation for a late-grace transaction that revived
     * it. The remaining margin above the jitter absorbs the difference between
     * the shop's clock, which stamps our rows, and the platform's, which drives
     * the ladder.
     */
    const DEFAULT_MARGIN_SECONDS = 43200;

    /** The jitter alone, for callers that want to reason about the floor. */
    const JITTER_SECONDS = 31240;

    /**
     * How many payments one pass may examine.
     *
     * Small, because this runs inside somebody's page load. A backlog is meant
     * to drain across passes and not in one request.
     */
    const DEFAULT_BATCH = 10;

    /** Nothing may raise the batch past this. */
    const MAX_BATCH = 50;

    /**
     * Wall-clock seconds one pass may spend.
     *
     * This CANNOT pre-empt a request already in flight - the bound on a single
     * call is the API client's own connect and read timeout, and the two work
     * together: the budget bounds how many further attempts are started, the
     * client bounds how long any one of them lasts. So the honest ceiling on a
     * pass is this budget plus one client timeout, and that is the number to
     * quote when someone asks how long a page load can grow by.
     */
    const DEFAULT_BUDGET_SECONDS = 10;

    /** Clamp for the budget, lower end. A pass that cannot start is not a pass. */
    const MIN_BUDGET_SECONDS = 1;

    /** Clamp for the budget, upper end. */
    const MAX_BUDGET_SECONDS = 60;

    /** How often a pass may run, when the caller does not say. */
    const DEFAULT_INTERVAL_SECONDS = 3600;

    /** Settled through the same settle object the webhook uses. */
    const OUTCOME_SETTLED = 'settled';

    /** The platform reported a terminal state, so the order was closed out. */
    const OUTCOME_CANCELLED = 'cancelled';

    /** Noted and left alone. A human decides. */
    const OUTCOME_HELD = 'held';

    /** Unresolved, not wrong. NOTHING was recorded, deliberately. */
    const OUTCOME_WAITING = 'waiting';

    /** The settle path refused. Nothing about money was recorded. */
    const OUTCOME_REFUSED = 'refused';

    /** The payment lock was not granted. The row was not touched at all. */
    const OUTCOME_LOCKED = 'lock_unavailable';

    /** The row is not one this pass may act on. */
    const OUTCOME_SKIPPED = 'skipped';

    /** A collaborator threw. The pass stops and reports. */
    const OUTCOME_ERROR = 'error';

    /** Why a pass stopped, for the caller's log. */
    const STOPPED_EXHAUSTED = 'exhausted';
    const STOPPED_BUDGET = 'budget';
    const STOPPED_ERROR = 'error';

    /** Longest failure reason written to the payment row. Matches the column. */
    const MAX_REASON = 64;

    /** Longest platform status quoted back in a merchant-facing note. */
    const MAX_STATUS_LABEL = 32;

    /**
     * The event name the reconciler settles under.
     *
     * A reconciled settle has no envelope, so there is no event to route on and
     * this is the one the routing table is asked about. The plain confirmed arm
     * is the correct choice even for a payment the platform overpaid: both
     * settle-class arms credit the quote and neither credits a surplus, so the
     * only thing a reconciled overpayment loses is the word "overpaid" in our
     * own status column, on a rescue path that only exists because the events
     * never arrived.
     */
    const SETTLE_EVENT = 'payment.confirmed';

    /**
     * Platform statuses a reconciler may close an order out on.
     *
     * EXACTLY the three where no money ever arrived. Every other terminal-
     * looking status is excluded because funds DID reach the merchant's wallet
     * under it, and deciding what happens next is then a refund or an
     * acceptance question that belongs to the merchant:
     *
     *   underpaid, expired_underpaid  part of the money arrived and the
     *                                 merchant can still accept the shortfall,
     *                                 which flips the payment to confirmed
     *   refunded                      the money arrived and was sent back
     *   expired_reorged               the money arrived and the chain undid it,
     *                                 which this module escalates to a human
     *                                 everywhere else and must not quietly
     *                                 close out here
     *
     * `expired` IS in the list, and that is a deliberate difference from the
     * expiry event arm, which refuses to cancel. That arm fires the instant the
     * payment window closes, while the chain's late-grace window is still open
     * and a transaction inside it can still revive the payment. This class
     * reads the platform's answer at least a full ladder window later, by which
     * time any revival has already happened and would be reported as confirmed.
     * The difference is the freshness of the evidence, not a difference of
     * appetite.
     *
     * @var string[]
     */
    private static $cancellable = array('cancelled', 'failed', 'expired');

    /**
     * Methods each injected collaborator must expose.
     *
     * Checked at construction rather than type-hinted, because three of these
     * are existing shipped classes that this file may not modify to declare an
     * interface, and one of them - the settle object - has to be replaceable by
     * a test double that is not a NoHoldPaySettle. Checking the shape here
     * turns a wiring mistake into a clear refusal at construction instead of a
     * fatal in the middle of a settle.
     *
     * @var array
     */
    private static $required = array(
        'client' => array('getPayment', 'mode'),
        'store' => array(
            'findById',
            'getState',
            'putState',
            'ordersForPayment',
            'markStatus',
            'stampExpired',
            'recordFailure',
        ),
        'settle' => array('apply', 'creditInFlight'),
        'orders' => array('load', 'advance', 'note'),
        'states' => array('isAbandonmentStateId'),
        'locks' => array('acquirePayment', 'releasePayment', 'acquirePass', 'releasePass'),
        'clock' => array('now'),
    );

    // -----------------------------------------------------------------------
    // Pure selection
    // -----------------------------------------------------------------------

    /**
     * The statuses our own row carries when a payment is closed out.
     *
     * Derived from the event routing table rather than restated, so a status
     * added there cannot start being reconciled here by omission. Note that
     * `expired` is deliberately absent from it: a late-grace transaction can
     * revive an expired payment, so our bookkeeping does not treat it as final
     * and neither does this selector.
     *
     * @return string[]
     */
    public static function terminalStatuses()
    {
        $out = array();

        foreach (NoHoldPayEvents::known() as $event) {
            $status = NoHoldPayEvents::terminalStatusFor($event);
            if (is_string($status) && $status !== '' && !in_array($status, $out, true)) {
                $out[] = $status;
            }
        }

        return $out;
    }

    /**
     * @param mixed $status
     *
     * @return bool
     */
    public static function isTerminalStatus($status)
    {
        if (!is_string($status)) {
            return false;
        }

        return in_array($status, self::terminalStatuses(), true);
    }

    /**
     * @return string[]
     */
    public static function cancellableStatuses()
    {
        return self::$cancellable;
    }

    /**
     * @param mixed $status
     *
     * @return bool
     */
    public static function isCancellableStatus($status)
    {
        if (!is_string($status)) {
            return false;
        }

        return in_array($status, self::$cancellable, true);
    }

    /**
     * The moment from which this row's age is measured.
     *
     * The LATEST readable timestamp on the row, not its creation time. The
     * question a candidate has to answer is "can the platform still be
     * retrying?", and the ladder for the last event it sent started no earlier
     * than the last thing we know happened to this payment. Anchoring on
     * creation alone would call a payment stale while its confirmation was
     * still legitimately in flight, on any shop whose payment window is longer
     * than a few minutes.
     *
     * Anchoring LATE is the safe direction. It delays a safety net; anchoring
     * early starts one racing the platform.
     *
     * The stamps are compared through the local clock, matching every DATETIME
     * this module writes. Mixing local and UTC here would shift every
     * comparison by the shop's offset.
     *
     * @param array $row
     *
     * @return int|null null when nothing on the row can be aged, which is a
     *                  refusal: a row we cannot date is a row we must not act
     *                  on by date
     */
    public static function ladderAnchor(array $row)
    {
        $latest = null;

        foreach (self::anchorColumns() as $column) {
            $stamp = self::timestamp(array_key_exists($column, $row) ? $row[$column] : null);
            if ($stamp === null) {
                continue;
            }
            if ($latest === null || $stamp > $latest) {
                $latest = $stamp;
            }
        }

        return $latest;
    }

    /**
     * The columns an age anchor may be read from, newest wins.
     *
     * Public because the query that fetches a pass its pool has to ORDER by the
     * same quantity this class ages rows on. A pool ordered by anything else
     * fills up with rows this class then discards, and the payment that has
     * genuinely been waiting is never reached - which is the one failure the
     * whole class exists to prevent. The store builds its expression from this
     * list, and the suite asserts the two agree.
     *
     * @return string[]
     */
    public static function anchorColumns()
    {
        return array('date_add', 'expires_at', 'expired_at', 'last_failure_at');
    }

    /**
     * The ladder plus the margin, as one number.
     *
     * Both halves are parameters so the arithmetic can be exercised at and
     * around its boundary without waiting two days, and negatives are folded to
     * zero rather than refused. A caller that sets this small does not get an
     * early cancellation - it gets an early API call, because the cancellation
     * is gated on the platform's answer. The shipped wiring passes nothing and
     * takes the defaults.
     *
     * @param mixed $ladderSeconds null takes the shipped ladder
     * @param mixed $marginSeconds null takes the shipped margin
     *
     * @return int
     */
    public static function windowSeconds($ladderSeconds = null, $marginSeconds = null)
    {
        $ladder = self::seconds($ladderSeconds, self::LADDER_SECONDS);
        $margin = self::seconds($marginSeconds, self::DEFAULT_MARGIN_SECONDS);

        return $ladder + $margin;
    }

    /**
     * @return int the window the shipped wiring uses
     */
    public static function defaultWindowSeconds()
    {
        return self::LADDER_SECONDS + self::DEFAULT_MARGIN_SECONDS;
    }

    /**
     * May this pass act on this row at all?
     *
     * Four independent conditions, each of which is on its own sufficient to
     * refuse:
     *
     *   - it has to be one of ours, with a usable row id and a payment id the
     *     platform can be asked about
     *   - `applied_at` has to be empty, because a stamped row has already had
     *     money recorded against its orders and re-entering that path is how a
     *     cart gets paid twice
     *   - the status has to be non-terminal, so a payment the platform already
     *     closed out is not re-examined forever
     *   - the row has to be older than the window
     *
     * @param array $row
     * @param mixed $nowTs
     * @param mixed $ladderSeconds
     * @param mixed $marginSeconds
     *
     * @return bool
     */
    public static function isCandidate(array $row, $nowTs, $ladderSeconds = null, $marginSeconds = null)
    {
        if (self::rowId($row) < 1) {
            return false;
        }
        if (self::rowPaymentId($row) === '') {
            return false;
        }
        if (!self::isEmptyStamp(array_key_exists('applied_at', $row) ? $row['applied_at'] : null)) {
            return false;
        }
        if (self::isTerminalStatus(array_key_exists('status', $row) ? $row['status'] : null)) {
            return false;
        }

        $anchor = self::ladderAnchor($row);
        if ($anchor === null) {
            return false;
        }

        $nowTs = (int) $nowTs;
        $window = self::windowSeconds($ladderSeconds, $marginSeconds);

        // Inclusive at the boundary. A row that reaches the window exactly is
        // one the ladder can no longer be running for, and excluding it would
        // push every row a whole extra pass interval into the future for no
        // reason anyone could state.
        return ($anchor + $window) <= $nowTs;
    }

    /**
     * Select and order the rows a pass may examine.
     *
     * PURE. It takes whatever pool the caller fetched and re-applies every
     * condition itself, so a query written later cannot widen what this class
     * will act on. Oldest first, because the payment that has been unpaid
     * longest is the one whose merchant has been waiting longest, and ties are
     * broken on the row id so that the order is the same on every PHP version
     * this module supports - sorting was not stable before PHP 8.
     *
     * @param array $rows
     * @param mixed $nowTs
     * @param mixed $ladderSeconds
     * @param mixed $marginSeconds
     * @param mixed $limit         the batch bound
     *
     * @return array
     */
    public static function candidates(
        array $rows,
        $nowTs,
        $ladderSeconds = null,
        $marginSeconds = null,
        $limit = self::DEFAULT_BATCH
    ) {
        $picked = array();

        foreach ($rows as $row) {
            if (!is_array($row) || !self::isCandidate($row, $nowTs, $ladderSeconds, $marginSeconds)) {
                continue;
            }
            $picked[] = $row;
        }

        usort($picked, array(__CLASS__, 'compareByAge'));

        return array_slice($picked, 0, self::clampBatch($limit));
    }

    /**
     * @param mixed $limit
     *
     * @return int
     */
    public static function clampBatch($limit)
    {
        $limit = (int) $limit;
        if ($limit < 0) {
            return 0;
        }
        if ($limit > self::MAX_BATCH) {
            return self::MAX_BATCH;
        }

        return $limit;
    }

    /**
     * @param mixed $seconds
     *
     * @return int
     */
    public static function clampBudget($seconds)
    {
        $seconds = (int) $seconds;
        if ($seconds < self::MIN_BUDGET_SECONDS) {
            return self::MIN_BUDGET_SECONDS;
        }
        if ($seconds > self::MAX_BUDGET_SECONDS) {
            return self::MAX_BUDGET_SECONDS;
        }

        return $seconds;
    }

    // -----------------------------------------------------------------------
    // Construction
    // -----------------------------------------------------------------------

    /** @var mixed the API client, exposing getPayment() and mode() */
    private $client;

    /** @var mixed the store */
    private $store;

    /** @var mixed the SAME settle object the webhook drives */
    private $settle;

    /** @var mixed the order gateway */
    private $orders;

    /** @var mixed the order-state helper, exposing isAbandonmentStateId() */
    private $states;

    /** @var NoHoldPayReconcileLocks */
    private $locks;

    /** @var NoHoldPayReconcileClock */
    private $clock;

    /** @var int the state an abandoned order is closed into */
    private $cancelStateId;

    /**
     * @param mixed $client        getPayment($paymentId), mode()
     * @param mixed $store         the payment store
     * @param mixed $settle        apply(), creditInFlight(). The webhook's own object.
     * @param mixed $orders        load(), advance(), note()
     * @param mixed $states        isAbandonmentStateId()
     * @param mixed $locks         NoHoldPayReconcileLocks
     * @param mixed $clock         NoHoldPayReconcileClock
     * @param mixed $cancelStateId the merchant's configured cancelled state
     *
     * @throws NoHoldPayReconcileException when a collaborator cannot be driven
     */
    public function __construct($client, $store, $settle, $orders, $states, $locks, $clock, $cancelStateId)
    {
        $given = array(
            'client' => $client,
            'store' => $store,
            'settle' => $settle,
            'orders' => $orders,
            'states' => $states,
            'locks' => $locks,
            'clock' => $clock,
        );

        foreach (self::$required as $name => $methods) {
            self::assertDrivable($name, $given[$name], $methods);
        }

        $this->client = $client;
        $this->store = $store;
        $this->settle = $settle;
        $this->orders = $orders;
        $this->states = $states;
        $this->locks = $locks;
        $this->clock = $clock;
        $this->cancelStateId = (int) $cancelStateId;
    }

    // -----------------------------------------------------------------------
    // The throttle
    // -----------------------------------------------------------------------

    /**
     * May a pass run for this shop right now?
     *
     * A payment module gets no cron hook from PrestaShop, so this runs
     * opportunistically off requests that were happening anyway - a delivery
     * arriving, a merchant opening the configuration page. That makes the
     * throttle load-bearing rather than cosmetic: without it a busy shop starts
     * a reconciler pass on every single request.
     *
     * TWO CONCURRENT CALLERS CANNOT BOTH GET YES. A plain read of the stamp
     * followed by a write is a race that two requests arriving in the same
     * second both win. So the decision is made under an advisory lock, the
     * stamp is RE-READ after the lock is granted, and the request that lost the
     * race sees the winner's stamp and stands down.
     *
     * The lock is released before returning, and is never held across the pass
     * itself. Two reasons, and each on its own is sufficient. Holding it across
     * the pass would hold a database session open across every HTTP request the
     * pass makes, which is the thing the settle path already refuses to do. And
     * on MySQL before 5.7 a session could hold only one advisory lock at a
     * time, so taking the per-payment lock inside a held pass lock would
     * silently release the pass lock and let a second request in - the exact
     * failure the lock was taken to prevent. Nothing here nests locks.
     *
     * The stamp is written BEFORE the work, so a pass that dies waits for the
     * next interval instead of being retried by every request that arrives,
     * which is what turns a slow table into a slow shop.
     *
     * Swallows everything. This is maintenance riding on somebody else's page
     * load, and a reconciler that can break that page is one the merchant turns
     * off, after which the rescue path does not exist at all.
     *
     * @param mixed $idShop
     * @param mixed $intervalSeconds
     *
     * @return bool
     */
    public function shouldRun($idShop, $intervalSeconds = self::DEFAULT_INTERVAL_SECONDS)
    {
        $idShop = (int) $idShop;
        $interval = self::seconds($intervalSeconds, self::DEFAULT_INTERVAL_SECONDS);
        if ($interval < 1) {
            $interval = self::DEFAULT_INTERVAL_SECONDS;
        }

        try {
            $nowTs = (int) $this->clock->now();

            // Cheap refusal first. The overwhelmingly common answer is no, and
            // paying for a lock to say it would put a lock acquisition on every
            // request the shop serves.
            if (!$this->isDue($idShop, $nowTs, $interval)) {
                return false;
            }

            if (!$this->locks->acquirePass($idShop)) {
                return false;
            }

            try {
                // Re-read under the lock. Between the read above and the grant
                // here, another request may have run the whole pass.
                if (!$this->isDue($idShop, (int) $this->clock->now(), $interval)) {
                    return false;
                }

                $this->store->putState($idShop, array(
                    'pruned_at' => date('Y-m-d H:i:s', (int) $this->clock->now()),
                ));
            } finally {
                $this->locks->releasePass($idShop);
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // -----------------------------------------------------------------------
    // Retention
    // -----------------------------------------------------------------------

    /**
     * Delete delivery rows past the retention window.
     *
     * The arithmetic is not restated here. The retention window, its clamps and
     * the cutoff it produces already live in the schema helper, and a second
     * copy of them is a second thing to get wrong.
     *
     * WHY PRUNING CANNOT RE-ARM A DUPLICATE CREDIT. A delivery row is what
     * makes the platform's redelivery of an envelope we already handled read as
     * a duplicate rather than as new money. Deleting one therefore re-arms that
     * envelope - but only if the envelope can still arrive, and it cannot: the
     * platform stops retrying after nine attempts spanning about thirty-five
     * hours, while the shortest retention window this module will accept is
     * thirty days. That is a gap of three orders of magnitude, so a
     * mis-configured retention value degrades to keeping more rows than needed
     * and can never degrade to crediting a cart twice. The clamp in the schema
     * helper is what holds that floor, which is the second reason the
     * arithmetic is not restated here.
     *
     * The ledger key that stops a repeat credit is a separate row in a separate
     * table, and nothing here touches it.
     *
     * @param mixed $configuredDays the merchant's setting, unvalidated
     * @param mixed $nowTs          null means ask the injected clock
     * @param mixed $db             handle exposing execute(); null resolves the master
     *
     * @return array ran bool, days int, cutoff string, error string
     */
    public function prune($configuredDays = null, $nowTs = null, $db = null)
    {
        $days = NoHoldPaySchema::retentionDays($configuredDays);

        try {
            $nowTs = $nowTs === null ? (int) $this->clock->now() : (int) $nowTs;
            $cutoff = NoHoldPaySchema::pruneCutoff($nowTs, $days);
            $ran = (bool) NoHoldPaySchema::prune($db, $days, $nowTs);

            return array('ran' => $ran, 'days' => $days, 'cutoff' => $cutoff, 'error' => '');
        } catch (\Throwable $e) {
            // Retention is not fund-critical and this runs on somebody else's
            // page load, so a failure is reported and never raised.
            return array(
                'ran' => false,
                'days' => $days,
                'cutoff' => '',
                'error' => self::reason(get_class($e)),
            );
        }
    }

    // -----------------------------------------------------------------------
    // The pass
    // -----------------------------------------------------------------------

    /**
     * Examine a pool of rows, bounded by a batch size and a wall clock.
     *
     * The caller supplies the pool. This method re-selects from it rather than
     * trusting it, so the guarantee that a terminal or already-applied row is
     * never touched belongs to this class and not to whichever query fetched
     * the rows.
     *
     * @param array $rows
     * @param mixed $batch
     * @param mixed $budgetSeconds
     * @param mixed $ladderSeconds
     * @param mixed $marginSeconds
     *
     * @return array counts by outcome, plus outcomes keyed by row id, plus why
     *               the pass stopped and whether anything irreversible was
     *               attempted
     */
    public function run(
        array $rows,
        $batch = self::DEFAULT_BATCH,
        $budgetSeconds = self::DEFAULT_BUDGET_SECONDS,
        $ladderSeconds = null,
        $marginSeconds = null
    ) {
        $startedAt = (int) $this->clock->now();
        $budget = self::clampBudget($budgetSeconds);

        $selected = self::candidates($rows, $startedAt, $ladderSeconds, $marginSeconds, $batch);

        $report = array(
            'examined' => 0,
            'selected' => count($selected),
            'stopped' => self::STOPPED_EXHAUSTED,
            'outcomes' => array(),
            'counts' => array(),
            'error' => '',
            'credit_in_flight' => false,
        );

        foreach ($selected as $row) {
            // Checked BEFORE each payment, including the first. A pass entered
            // with no budget left does nothing, which is the answer a caller
            // that already spent its request elsewhere is asking for.
            if (((int) $this->clock->now() - $startedAt) >= $budget) {
                $report['stopped'] = self::STOPPED_BUDGET;
                break;
            }

            $idPayment = self::rowId($row);

            try {
                $result = $this->reconcileOne($row);
                $outcome = $result['outcome'];
            } catch (\Throwable $e) {
                // A collaborator threw. Stop the pass rather than spending the
                // rest of the batch on the same fault, and report it instead of
                // letting it reach the page this is riding on.
                $report['outcomes'][$idPayment] = self::OUTCOME_ERROR;
                $report['counts'] = self::tally($report['counts'], self::OUTCOME_ERROR);
                ++$report['examined'];
                $report['stopped'] = self::STOPPED_ERROR;
                $report['error'] = self::reason(get_class($e) . ': ' . $e->getMessage());
                $this->reportCreditIncomplete($row);
                break;
            }

            $report['outcomes'][$idPayment] = $outcome;
            $report['counts'] = self::tally($report['counts'], $outcome);
            ++$report['examined'];
        }

        // Reported for the CALLER'S outermost handler, which is where this flag
        // is acted on: the webhook answers 2xx on it rather than a retryable
        // status, so a credit this pass made is never sent again. It is armed
        // by every successful credit and never cleared, so a healthy pass
        // reports it true - which is why nothing here treats it on its own as
        // evidence that something went wrong.
        $report['credit_in_flight'] = (bool) $this->settle->creditInFlight();

        return $report;
    }

    /**
     * Money moved in this request, and then the pass threw.
     *
     * The same class the webhook raises when a Throwable escapes it with the
     * flag armed, written through the same shared channel, because it is the
     * same condition and the merchant needs the same instruction: an order may
     * have been credited without its bookkeeping finishing, so check it before
     * shipping. Without this the sweep's half of that condition reaches nothing
     * but a log line the merchant never opens.
     *
     * Deliberately NOT armed-flag-alone. A healthy pass leaves the flag armed
     * too, and a banner raised on every shop that ever settles through the
     * sweep would occupy the one slot the real failures need. It takes both:
     * the flag AND a Throwable that escaped the row.
     *
     * It is equally deliberately not narrowed past that. The flag says money
     * moved somewhere in this REQUEST, which on the delivery path includes the
     * credit that started it, so a throw here can raise this on a pass that
     * moved nothing itself. That is the same trade the webhook's own outermost
     * handler makes and for the same reason: a merchant warned about an order
     * that turns out to be fine has checked one order, and every attempt to
     * narrow this by naming the statements that come after a credit has missed
     * one.
     *
     * The shop comes from the row that threw, which is the shop whose banner a
     * merchant would be looking at. Swallows everything: this rides somebody
     * else's page load, and record() answers false rather than raising for a
     * store it cannot drive.
     *
     * @param array $row the row the pass threw on
     *
     * @return void
     */
    private function reportCreditIncomplete(array $row)
    {
        try {
            if (!$this->settle->creditInFlight()) {
                return;
            }

            $idShop = array_key_exists('id_shop', $row) ? (int) $row['id_shop'] : 0;
            if ($idShop < 1) {
                return;
            }

            NoHoldPayFailures::record($this->store, $idShop, NoHoldPayFailures::CLASS_CREDIT_INCOMPLETE);
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * Ask the platform about one payment and act on the answer.
     *
     * The API call is made OUTSIDE the lock, exactly as the webhook does it.
     * Never hold an advisory lock across network input and output: the request
     * can take as long as the client's timeout allows, and a lock held that
     * long blocks the delivery that would have settled the payment for free.
     *
     * The routing, in order:
     *
     *   ok        settle, through the SAME settle object the webhook uses. One
     *             settle path and never a second implementation, so the
     *             multi-order loop, the per-order ledger key and the armed
     *             credit-in-flight flag all apply unchanged.
     *   transient do nothing and record nothing at all. An unreachable API is
     *             not evidence about a payment, and treating it as evidence is
     *             the same defect as cancelling on a timer wearing a different
     *             hat.
     *   terminal  and only now, close the order out - into a state the
     *             abandonment allowlist admits, checked here rather than
     *             assumed, because only the cancelled and error states restore
     *             stock and every other pick strands the merchant's inventory
     *             permanently and silently.
     *   anything  note it and leave it. A human decides.
     *   else
     *
     * @param array $row
     *
     * @return array outcome string, verdict string, reason string, status string
     */
    public function reconcileOne(array $row)
    {
        $idPayment = self::rowId($row);
        $paymentId = self::rowPaymentId($row);

        if ($idPayment < 1 || $paymentId === '') {
            return self::outcome(self::OUTCOME_SKIPPED, '', 'unusable_row', '');
        }

        $result = $this->client->getPayment($paymentId);
        if (!is_array($result)) {
            // The client contract is that it never throws and always answers an
            // envelope. Anything else is unreadable, and unreadable is not
            // evidence, so it is held exactly like a transient failure.
            return self::outcome(self::OUTCOME_WAITING, '', 'client_answer_unreadable', '');
        }

        $verdict = NoHoldPayVerify::verdict($result, $row, $this->client->mode());
        $payment = self::paymentObject($result);
        $status = self::paymentStatus($payment);

        if ($verdict['verdict'] === NoHoldPayVerify::OK) {
            return $this->settleOne($row, $payment, $verdict, $status);
        }

        // NOTHING is written here. Not a failure stamp, not a note. A stamp
        // would move this row's own age anchor and push the next attempt a
        // whole window into the future, which is precisely the wrong response
        // to "we could not reach the platform".
        if (NoHoldPayVerify::isRetryable($verdict['verdict'])) {
            return self::outcome(self::OUTCOME_WAITING, $verdict['verdict'], $verdict['reason'], $status);
        }

        // Evidence, positively established: the call succeeded, it carried a
        // payment object we could identify, and that object reports one of the
        // three statuses under which no money ever arrived. A failed call has
        // no status to read and cannot reach this branch.
        if (!empty($result['ok']) && self::isCancellableStatus($status)) {
            return $this->cancelOne($row, $verdict, $status);
        }

        return $this->holdOne($row, $verdict, $status);
    }

    // -----------------------------------------------------------------------
    // The three actions
    // -----------------------------------------------------------------------

    /**
     * @param array  $row
     * @param array  $payment the payment object off the client answer
     * @param array  $verdict
     * @param string $status
     *
     * @return array
     */
    private function settleOne(array $row, array $payment, array $verdict, $status)
    {
        $idPayment = self::rowId($row);
        $paymentId = self::rowPaymentId($row);

        // The confirmation SHAPE, not just the amount. A merchant who accepted
        // an arbitrary shortfall in their dashboard produces a payment the
        // platform reports as confirmed and quotes at the full figure, so the
        // amount comparison passes and only this decides that the full quote
        // must not be recorded against the order.
        //
        // No crypto figures are passed. They live on the delivery envelope, and
        // on this path no envelope ever arrived, so the note omits them rather
        // than falling back to a raw smallest-unit field.
        $decision = NoHoldPayCredit::resolve(array(
            'event' => self::SETTLE_EVENT,
            'quoted_amount' => array_key_exists('quoted_amount', $row) ? $row['quoted_amount'] : null,
            'confirmation_type' => self::wireField($payment, 'confirmation_type'),
        ));

        if ($decision['credit'] !== true) {
            return $this->holdOne($row, $verdict, $status, $decision['note']);
        }

        if (!$this->locks->acquirePayment($paymentId)) {
            // Fail closed and touch nothing. The lock is almost certainly held
            // by the delivery that is about to settle this payment properly.
            return self::outcome(self::OUTCOME_LOCKED, $verdict['verdict'], 'lock_unavailable', $status);
        }

        try {
            $fresh = $this->store->findById($idPayment);
            if (!is_array($fresh)) {
                return self::outcome(self::OUTCOME_SKIPPED, $verdict['verdict'], 'row_vanished', $status);
            }
            // Re-read under the lock. A delivery may have settled this payment
            // between the selection and the grant.
            if (!self::isEmptyStamp(array_key_exists('applied_at', $fresh) ? $fresh['applied_at'] : null)) {
                return self::outcome(self::OUTCOME_SKIPPED, $verdict['verdict'], 'already_applied', $status);
            }

            // The state-change mail goes out with no payment-specific
            // variables. The ones the webhook fills come from the delivery
            // envelope, and on this path no envelope ever arrived.
            $applied = $this->settle->apply(
                $fresh,
                $this->store->ordersForPayment($idPayment),
                NoHoldPayEvents::terminalStatusFor(self::SETTLE_EVENT),
                array()
            );

            if (empty($applied['applied'])) {
                $refusal = isset($applied['refusal']) ? $applied['refusal'] : 'refused';
                $this->store->recordFailure($idPayment, self::reason($refusal));

                return self::outcome(self::OUTCOME_REFUSED, $verdict['verdict'], self::reason($refusal), $status);
            }

            $this->noteOrders(
                array_merge(
                    isset($applied['credited']) ? $applied['credited'] : array(),
                    isset($applied['skipped']) ? $applied['skipped'] : array()
                ),
                $this->settledNote($decision)
            );

            return self::outcome(self::OUTCOME_SETTLED, $verdict['verdict'], 'settled', $status);
        } finally {
            $this->locks->releasePayment($paymentId);
        }
    }

    /**
     * Close an abandoned order out, on evidence.
     *
     * @param array  $row
     * @param array  $verdict
     * @param string $status
     *
     * @return array
     */
    private function cancelOne(array $row, array $verdict, $status)
    {
        $idPayment = self::rowId($row);
        $paymentId = self::rowPaymentId($row);

        // Checked BEFORE the lock and before any write. Only the cancelled and
        // error states run the branch that puts stock back, so closing an order
        // into anything else looks correct in the back office and quietly holds
        // the merchant's inventory forever. Refusing costs a note; guessing
        // costs stock nobody notices for weeks.
        if ($this->cancelStateId < 1 || !$this->states->isAbandonmentStateId($this->cancelStateId)) {
            $this->noteOrders($this->orderIdsFor($idPayment), $this->stateUnusableNote());
            $this->store->recordFailure($idPayment, 'reconcile_cancel_state_unusable');

            return self::outcome(self::OUTCOME_HELD, $verdict['verdict'], 'cancel_state_unusable', $status);
        }

        if (!$this->locks->acquirePayment($paymentId)) {
            return self::outcome(self::OUTCOME_LOCKED, $verdict['verdict'], 'lock_unavailable', $status);
        }

        try {
            $fresh = $this->store->findById($idPayment);
            if (!is_array($fresh)) {
                return self::outcome(self::OUTCOME_SKIPPED, $verdict['verdict'], 'row_vanished', $status);
            }
            if (!self::isEmptyStamp(array_key_exists('applied_at', $fresh) ? $fresh['applied_at'] : null)) {
                return self::outcome(self::OUTCOME_SKIPPED, $verdict['verdict'], 'already_applied', $status);
            }

            $idOrders = $this->orderIdsFor($idPayment);
            $snapshots = $this->loadOrders($idOrders);

            // Fail closed on a set we could not read. The settled-order guard
            // below answers false for an empty set, so a payment whose orders
            // all failed to load would sail past it and be stamped closed
            // without anyone having established that those orders are not paid.
            // Holding costs one more pass. Guessing writes a terminal status
            // over an order set nobody looked at.
            if (count($idOrders) > 0 && count($snapshots) === 0) {
                $this->store->recordFailure($idPayment, 'reconcile_orders_unreadable');

                return self::outcome(self::OUTCOME_HELD, $verdict['verdict'], 'orders_unreadable', $status);
            }

            // An order that has already been paid is never closed out, whatever
            // the platform now says about the payment. The reachable case is a
            // second payment attempt on the same cart: the first one settled the
            // order, the abandoned one reports cancelled, and cancelling here
            // would restore the stock of goods that were sold and paid for.
            //
            // Asked in the settle vocabulary because that is the arm the shared
            // predicate refuses on. Neither the settle arm nor a cancellation
            // may supersede a paid order, so the answer is the same either way,
            // and asking through the shared predicate is what keeps this rule
            // from existing in two differently worded copies.
            if (NoHoldPaySettle::blockedBySettledOrder(self::SETTLE_EVENT, $snapshots)) {
                $this->noteOrders(self::idsOf($snapshots), $this->settledGuardNote($status));
                $this->store->recordFailure($idPayment, 'reconcile_order_already_paid');

                return self::outcome(self::OUTCOME_HELD, $verdict['verdict'], 'order_already_paid', $status);
            }

            $note = $this->cancelledNote($status);

            foreach ($snapshots as $snapshot) {
                $idOrder = (int) $snapshot['id'];
                $this->orders->note($idOrder, $note);

                // Skipped when the order is already there, so a later pass does
                // not pile up history rows on an order it already closed.
                if ((int) $snapshot['current_state'] !== $this->cancelStateId) {
                    $this->orders->advance($idOrder, $this->cancelStateId, array());
                }
            }

            $this->stampClosed($idPayment, $fresh, $status);

            return self::outcome(self::OUTCOME_CANCELLED, $verdict['verdict'], 'closed:' . $status, $status);
        } finally {
            $this->locks->releasePayment($paymentId);
        }
    }

    /**
     * Note it, stamp it, change nothing.
     *
     * The failure stamp is the throttle as well as the diagnostic: it moves
     * this row's own age anchor, so a payment that cannot be resolved is
     * re-examined about once per window rather than on every pass. Deliberately
     * NOT an exclusion - a row is never marked permanently invisible to the
     * reconciler, because the whole reason this class exists is that a payment
     * everyone had given up on turned out to be paid.
     *
     * @param array  $row
     * @param array  $verdict
     * @param string $status
     * @param mixed  $note   an already-written note, or null to build one
     *
     * @return array
     */
    private function holdOne(array $row, array $verdict, $status, $note = null)
    {
        $idPayment = self::rowId($row);
        $reason = isset($verdict['reason']) ? $verdict['reason'] : '';

        $given = is_string($note) && $note !== '';
        $text = $given ? $note : $this->heldNote($verdict, $status);

        // A note is only given for a confirmed payment this module must not record
        // on its own. It takes the stamp the webhook uses for the same decision, so
        // a later pass keeps the warning on the order page instead of blurring it.
        $this->noteOrders($this->orderIdsFor($idPayment), $text);
        $this->store->recordFailure(
            $idPayment,
            $given ? 'settle_manual_review' : self::reason('reconcile:' . $reason)
        );

        return self::outcome(self::OUTCOME_HELD, $verdict['verdict'], self::reason($reason), $status);
    }

    // -----------------------------------------------------------------------
    // Bookkeeping
    // -----------------------------------------------------------------------

    /**
     * Record on our own row that this payment is closed.
     *
     * An expiry takes the expiry stamp and keeps whatever status the row
     * already carried, matching the expiry event arm exactly, because a
     * late-grace transaction can still revive an expired payment and our
     * bookkeeping does not call it final. The consequence is that the row stays
     * selectable - but its expiry stamp is also its age anchor, so it is
     * re-examined about once per window, finds its orders already in the closed
     * state, advances nothing and costs one request. Convergent and cheap,
     * which is the right trade against marking a revivable payment final.
     *
     * @param int    $idPayment
     * @param array  $fresh
     * @param string $status
     *
     * @return void
     */
    private function stampClosed($idPayment, array $fresh, $status)
    {
        if ($status === 'expired') {
            $this->store->stampExpired(
                $idPayment,
                array_key_exists('status', $fresh) ? $fresh['status'] : null
            );

            return;
        }

        // Through the routing table, never from the wire status directly, so
        // what we persist stays the vocabulary the rest of the module reads.
        $terminal = NoHoldPayEvents::terminalStatusFor('payment.' . $status);
        if ($terminal === null) {
            $this->store->recordFailure($idPayment, self::reason('reconcile_unmapped:' . $status));

            return;
        }

        $this->store->markStatus($idPayment, $terminal);
    }

    /**
     * @param int $idPayment
     *
     * @return int[]
     */
    private function orderIdsFor($idPayment)
    {
        $ids = $this->store->ordersForPayment($idPayment);

        return is_array($ids) ? $ids : array();
    }

    /**
     * @param array $idOrders
     *
     * @return array snapshots, skipping any order that could not be read
     */
    private function loadOrders(array $idOrders)
    {
        $out = array();

        foreach ($idOrders as $idOrder) {
            $snapshot = $this->orders->load((int) $idOrder);
            if (is_array($snapshot) && isset($snapshot['id'])) {
                $out[] = $snapshot;
            }
        }

        return $out;
    }

    /**
     * @param array $snapshots
     *
     * @return int[]
     */
    private static function idsOf(array $snapshots)
    {
        $ids = array();

        foreach ($snapshots as $snapshot) {
            if (is_array($snapshot) && isset($snapshot['id'])) {
                $ids[] = (int) $snapshot['id'];
            }
        }

        return $ids;
    }

    /**
     * @param array $idOrders
     * @param mixed $text
     *
     * @return void
     */
    private function noteOrders(array $idOrders, $text)
    {
        foreach ($idOrders as $idOrder) {
            $this->orders->note((int) $idOrder, $text);
        }
    }

    // -----------------------------------------------------------------------
    // Merchant-facing copy
    // -----------------------------------------------------------------------

    /**
     * @param array $decision
     *
     * @return string
     */
    private function settledNote(array $decision)
    {
        $text = 'NoHoldPay: this payment was confirmed but its notification never reached this store, so'
            . ' the order was settled by a later check against NoHoldPay instead. The funds are in your own'
            . ' wallet. If this keeps happening, check that the webhook URL on your NoHoldPay dashboard can'
            . ' be reached from the internet.';

        $note = isset($decision['note']) && is_string($decision['note']) ? trim($decision['note']) : '';

        return $note === '' ? $text : $text . ' ' . $note;
    }

    /**
     * @param string $status
     *
     * @return string
     */
    private function cancelledNote($status)
    {
        return 'NoHoldPay: no payment arrived for this order. NoHoldPay was asked directly and reports this'
            . ' payment as ' . self::statusLabel($status) . ', so the order has been cancelled and its stock'
            . ' released. This was decided by checking with NoHoldPay and not by a time limit.';
    }

    /**
     * @param array  $verdict
     * @param string $status
     *
     * @return string
     */
    private function heldNote(array $verdict, $status)
    {
        // Asked, not told. This note already opens by saying NoHoldPay was
        // asked directly, so the delivery wording would contradict its own
        // first sentence two sentences later.
        $explained = NoHoldPayVerify::explain(
            isset($verdict['verdict']) ? $verdict['verdict'] : '',
            isset($verdict['reason']) ? $verdict['reason'] : '',
            NoHoldPayVerify::ORIGIN_ASKED
        );

        $text = 'NoHoldPay: this order has been waiting longer than a payment normally takes, so NoHoldPay'
            . ' was asked about it directly. It could not be settled or cancelled automatically. Nothing was'
            . ' recorded and the order was left exactly as it was.';

        if ($status !== '') {
            $text .= ' NoHoldPay reports this payment as ' . self::statusLabel($status) . '.';
        }

        return $explained === '' ? $text : $text . ' ' . $explained;
    }

    /**
     * @return string
     */
    private function stateUnusableNote()
    {
        return 'NoHoldPay: this payment did not complete, but the order status chosen for cancelled orders'
            . ' cannot release the stock this order is holding, so the order was left alone. Open the'
            . ' NoHoldPay settings page and choose the cancelled or the error status.';
    }

    /**
     * @param string $status
     *
     * @return string
     */
    private function settledGuardNote($status)
    {
        return 'NoHoldPay: this order is already paid, so it was not cancelled even though NoHoldPay reports'
            . ' the payment behind it as ' . self::statusLabel($status) . '. Nothing about the order was'
            . ' changed. Check whether it was paid a second way.';
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * @param string $name
     * @param mixed  $given
     * @param array  $methods
     *
     * @return void
     *
     * @throws NoHoldPayReconcileException
     */
    private static function assertDrivable($name, $given, array $methods)
    {
        if (!is_object($given)) {
            throw new NoHoldPayReconcileException(
                'noholdpay reconcile: ' . $name . ' must be an object'
            );
        }

        foreach ($methods as $method) {
            if (!method_exists($given, $method)) {
                throw new NoHoldPayReconcileException(
                    'noholdpay reconcile: ' . $name . ' is missing ' . $method . '()'
                );
            }
        }
    }

    /**
     * Is a pass due, from the shop's own state row?
     *
     * The interval arithmetic is the schema helper's, not a second copy of it:
     * an absent or unreadable stamp is due and heals, and a stamp in the future
     * is not due, which is the right answer under a clock that jumped.
     *
     * @param int $idShop
     * @param int $nowTs
     * @param int $interval
     *
     * @return bool
     */
    private function isDue($idShop, $nowTs, $interval)
    {
        $state = $this->store->getState($idShop);
        $stamp = null;

        if (is_array($state) && array_key_exists('pruned_at', $state) && is_string($state['pruned_at'])) {
            $stamp = $state['pruned_at'];
        }

        return NoHoldPaySchema::shouldPrune($stamp, $nowTs, $interval);
    }

    /**
     * The payment object carried by a client answer.
     *
     * @param array $result
     *
     * @return array
     */
    private static function paymentObject(array $result)
    {
        return isset($result['data']) && is_array($result['data']) ? $result['data'] : array();
    }

    /**
     * The platform's status for a payment object.
     *
     * An object carrying no id is not a statement about a payment, whatever
     * else the body contained, so it reports no status at all. Everything that
     * acts on a status here first requires it to be non-empty, so an
     * unidentified body can only ever be held.
     *
     * @param array $payment
     *
     * @return string
     */
    private static function paymentStatus(array $payment)
    {
        if (self::wireField($payment, 'id') === '') {
            return '';
        }

        return self::wireField($payment, 'status');
    }

    /**
     * Read a wire field as a string, rejecting rather than casting.
     *
     * The same policy the verdict layer applies, and for the same reason: a
     * float is rendered by the host's precision setting and a bool renders as
     * '1', both of which read as plausible values, and this module runs on a
     * path where a conversion notice sends headers.
     *
     * @param array  $data
     * @param string $key
     *
     * @return string
     */
    private static function wireField(array $data, $key)
    {
        if (!isset($data[$key])) {
            return '';
        }
        if (is_string($data[$key])) {
            return $data[$key];
        }
        if (is_int($data[$key])) {
            return (string) $data[$key];
        }

        return '';
    }

    /**
     * @param array $row
     *
     * @return int
     */
    private static function rowId(array $row)
    {
        if (!array_key_exists('id_nhp_payment', $row)) {
            return 0;
        }
        $value = $row['id_nhp_payment'];
        if (!is_int($value) && !is_string($value)) {
            return 0;
        }

        return (int) $value;
    }

    /**
     * @param array $row
     *
     * @return string
     */
    private static function rowPaymentId(array $row)
    {
        if (!array_key_exists('payment_id', $row) || !is_string($row['payment_id'])) {
            return '';
        }

        return trim($row['payment_id']);
    }

    /**
     * Is this column empty, in the sense the database means?
     *
     * A DATETIME column reads back as null when it was never written, and as an
     * empty string through some driver configurations. Both mean unstamped.
     * Anything else is a stamp, whether or not it parses.
     *
     * @param mixed $value
     *
     * @return bool
     */
    private static function isEmptyStamp($value)
    {
        if ($value === null) {
            return true;
        }

        return is_string($value) && trim($value) === '';
    }

    /**
     * Read a stored DATETIME as a unix timestamp.
     *
     * The shape is checked before the parse. MySQL running without a strict
     * sql_mode stores '0000-00-00 00:00:00' happily, and that parses to a
     * timestamp in the year zero rather than failing - which would make every
     * row carrying one look infinitely old and select it immediately.
     *
     * @param mixed $value
     *
     * @return int|null
     */
    private static function timestamp($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $value) !== 1) {
            return null;
        }

        $stamp = strtotime(str_replace('T', ' ', $value));
        if (!is_int($stamp) || $stamp <= 0) {
            return null;
        }

        return $stamp;
    }

    /**
     * Oldest anchor first, ties broken on the row id.
     *
     * Public because it is handed to usort() as a callable, and a private one
     * resolved through a callable array has been a portability trap across the
     * PHP range this module supports.
     *
     * @param array $a
     * @param array $b
     *
     * @return int
     */
    public static function compareByAge($a, $b)
    {
        $left = self::ladderAnchor(is_array($a) ? $a : array());
        $right = self::ladderAnchor(is_array($b) ? $b : array());
        $left = $left === null ? 0 : $left;
        $right = $right === null ? 0 : $right;

        if ($left !== $right) {
            return $left < $right ? -1 : 1;
        }

        $leftId = self::rowId(is_array($a) ? $a : array());
        $rightId = self::rowId(is_array($b) ? $b : array());
        if ($leftId === $rightId) {
            return 0;
        }

        return $leftId < $rightId ? -1 : 1;
    }

    /**
     * @param mixed $value
     * @param int   $fallback
     *
     * @return int
     */
    private static function seconds($value, $fallback)
    {
        if ($value === null || $value === '' || is_bool($value) || is_array($value)) {
            return $fallback;
        }
        if (!is_int($value) && !is_string($value)) {
            return $fallback;
        }
        if (is_string($value) && preg_match('/\A-?[0-9]{1,10}\z/', trim($value)) !== 1) {
            return $fallback;
        }

        $seconds = (int) $value;

        return $seconds < 0 ? 0 : $seconds;
    }

    /**
     * @param string $outcome
     * @param mixed  $verdict
     * @param mixed  $reason
     * @param mixed  $status
     *
     * @return array
     */
    private static function outcome($outcome, $verdict, $reason, $status)
    {
        return array(
            'outcome' => $outcome,
            'verdict' => is_string($verdict) ? $verdict : '',
            'reason' => self::reason($reason),
            'status' => is_string($status) ? $status : '',
        );
    }

    /**
     * Cap a reason to the column that stores it.
     *
     * The column is VARCHAR(64) and MySQL runs without a strict sql_mode on a
     * default merchant host, so an over-length value is truncated silently
     * rather than refused. Cutting it here means the stored value is one we
     * chose.
     *
     * @param mixed $value
     *
     * @return string
     */
    private static function reason($value)
    {
        if (!is_string($value) && !is_int($value)) {
            return '';
        }

        return substr((string) $value, 0, self::MAX_REASON);
    }

    /**
     * A platform status, safe to put in a merchant-facing note.
     *
     * @param mixed $status
     *
     * @return string
     */
    private static function statusLabel($status)
    {
        $label = NoHoldPayEvents::wireString($status, self::MAX_STATUS_LABEL);

        return $label === '' ? 'unknown' : $label;
    }

    /**
     * @param array  $counts
     * @param string $outcome
     *
     * @return array
     */
    private static function tally(array $counts, $outcome)
    {
        if (!isset($counts[$outcome])) {
            $counts[$outcome] = 0;
        }
        ++$counts[$outcome];

        return $counts;
    }
}
