<?php
/**
 * The endpoint that receives money events.
 *
 * FIVE PROPERTIES OF THIS FILE ARE LOAD-BEARING.
 *
 * 1. Everything happens in postProcess(). A handler that lives in display() is
 *    never reached when the caller sends Accept: application/json, because
 *    PrestaShop then takes its ajax branch and skips display() entirely. The
 *    request answers an empty 200, NoHoldPay records that as delivered, and a
 *    confirmed payment is discarded with no retry. A static gate rejects a
 *    display() method in this file.
 *
 * 2. The method gate and the URL-token gate run FIRST, before any log write and
 *    any database write. PrestaShop's logger mails the merchant BEFORE it
 *    decides whether to store the row, so an unauthenticated caller reaching a
 *    log call is an unauthenticated caller mailing the merchant once per
 *    request.
 *
 * 3. Nothing here exits except emit(). Every branch computes an answer and
 *    returns it, because exit does not run a finally block and the settle lock
 *    is released in one.
 *
 * 4. The status is chosen by RETRYABILITY, never by fault. The question is only
 *    whether this same delivery could succeed if it arrived again. That is why
 *    a mistyped webhook secret is a retryable 500 rather than the 401 the
 *    WooCommerce and OpenCart siblings answer: a forger granted nine pointless
 *    retries costs nothing, and a merchant losing a confirmed payment during
 *    setup costs real money. The whole table lives in NoHoldPaySettle.
 *
 * 5. Once money has moved, no path may answer non-2xx. The outermost handler
 *    branches on the settle object's armed FLAG, not on a list of wrapped
 *    statements, and answers 200 with a message naming exactly what failed.
 *    A payment that was never credited leaves the order visibly unpaid, which a
 *    merchant can recover. A payment credited twice ships goods, which nobody
 *    can.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayWebhookModuleFrontController extends ModuleFrontController
{
    /** No customer session is involved in a machine callback. */
    public $auth = false;

    /**
     * The address handed to the merchant is built for the shop's own scheme.
     * PrestaShop skips its own protocol redirect on a POST, so this cannot cost
     * a delivery its body.
     */
    public $ssl = true;

    public $display_header = false;

    public $display_footer = false;

    /** Keeps setMedia() from running before postProcess(). */
    protected $content_only = true;

    /** The bytes of the request body, read exactly once. @var string|null */
    private $body = null;

    /** @var NoHoldPayStore|null */
    private $storeInstance = null;

    /** @var NoHoldPayOrderGateway|null */
    private $gatewayInstance = null;

    /** @var NoHoldPaySettle|null */
    private $settleInstance = null;

    /**
     * The shop the PAYMENT belongs to, once one has been identified.
     *
     * 0 until then, which is not the same as shop 1. Read through shopId(),
     * never directly: the failures the merchant banner exists for - a missing
     * secret, a wrong one, a drifted clock - all happen BEFORE a payment has
     * been identified, and writing them against shop 0 means the configuration
     * page, which reads shop 1, never shows one of them.
     *
     * @var int
     */
    private $shopId = 0;

    // -----------------------------------------------------------------------
    // Entry
    // -----------------------------------------------------------------------

    /**
     * @return void it never returns - emit() ends the request
     */
    public function postProcess()
    {
        $answer = null;

        try {
            $answer = $this->respond();
        } catch (\Throwable $e) {
            // \Throwable and not \Exception. A TypeError from a call site
            // handing a helper the wrong shape is an Error, and letting it
            // escape means PrestaShop answers a 500 page with no reason
            // recorded anywhere and, if money had already moved, a delivery
            // ladder that re-runs the credit path eight more times.
            $answer = $this->answerForThrowable($e);
        }

        $this->emit($answer);
    }

    /**
     * A shop in maintenance mode still has to be able to receive money.
     *
     * PrestaShop answers the maintenance page from inside init(), prints it and
     * exits, long before this controller runs - so a merchant who closes their
     * shop for an afternoon loses every payment confirmed while it was shut,
     * with no record on either side. A payment notification is not a page view.
     *
     * @return void
     */
    protected function displayMaintenancePage()
    {
    }

    /**
     * The same argument for the geolocation gate, which is worse: it forbids
     * not only unlisted countries but every address that cannot be geolocated
     * at all, and that is the normal condition for the datacenter address a
     * payment platform calls from.
     *
     * @return void
     */
    protected function displayRestrictedCountryPage()
    {
    }

    // -----------------------------------------------------------------------
    // The gates, in order
    // -----------------------------------------------------------------------

    /**
     * @return array
     */
    private function respond()
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
        if ($method !== 'POST' && $method !== 'GET') {
            return $this->answer(NoHoldPaySettle::COND_METHOD_NOT_ALLOWED, 'method_not_allowed');
        }

        $token = $this->configuredUrlToken();
        if ($token === null) {
            // The token could not be READ. Answering the mismatch status to
            // that would discard every delivery for as long as the
            // configuration table is unreachable.
            return $this->answer(NoHoldPaySettle::COND_TOKEN_UNREADABLE, 'url_token_unreadable');
        }

        // Read straight off the query string rather than through PrestaShop's
        // reader, which merges POST over GET and strips a backslash followed by
        // zeros. A secret compared after a rewrite is not the secret that was
        // sent.
        $supplied = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : '';
        if (!hash_equals($token, $supplied)) {
            return $this->answer(NoHoldPaySettle::COND_TOKEN_MISMATCH, 'url_token_mismatch');
        }

        // Authenticated. Logging and database writes are allowed from here.
        $this->arm();
        $this->reportHeadersSent();

        if ($method === 'GET') {
            return $this->probeAnswer();
        }

        return $this->respondDelivery();
    }

    /**
     * The stored URL token, or null when it could not be established.
     *
     * @return string|null
     */
    private function configuredUrlToken()
    {
        try {
            $token = Configuration::getGlobalValue(NoHoldPaySettings::KEY_URL_TOKEN);
        } catch (\Throwable $e) {
            return null;
        }

        return NoHoldPaySettings::isUrlToken($token) ? (string) $token : null;
    }

    /**
     * Say so when the response headers have already gone out, and CARRY ON.
     *
     * Once a byte has been written the status code is fixed at 200 whatever
     * this handler asks for, and on this endpoint a 200 means delivered. So
     * refusing to work buys no retry and guarantees the loss it was meant to
     * prevent, while a double credit is independently blocked by the ledger key
     * and by the in-lock re-read of the applied stamp. Measured: on the request
     * that recompiles a file carrying an include-time diagnostic, the handler
     * asked for 503 and the client received 200 - and on one supported PHP
     * version the handler was even told its 503 had been accepted. There is no
     * check that can rescue the response, so this one exists to name the file
     * and line that did it.
     *
     * Raised on EVERY request where the condition is seen, not only on the ones
     * that would have refused. A healthy 200 request that sent its headers
     * early is the only window in which this is still actionable.
     *
     * @return void
     */
    private function reportHeadersSent()
    {
        $file = '';
        $line = 0;
        if (!headers_sent($file, $line)) {
            return;
        }

        $this->alert(
            'headers_already_sent',
            'NoHoldPay could not set the response status on a webhook delivery, because something had'
                . ' already written output. Every refusal on this endpoint now answers as a success, so'
                . ' NoHoldPay stops retrying a delivery that failed. Fix whatever writes early output'
                . ' before PrestaShop starts its page, then re-send the payment from your NoHoldPay'
                . ' dashboard.',
            array('origin' => basename((string) $file) . ':' . (int) $line)
        );
    }

    /**
     * A plain GET is a health probe.
     *
     * It matters more here than on the sibling plugins, because this URL has
     * four version-dependent ways to be unreachable that a merchant cannot tell
     * apart from a wrong secret. It never carries the secret itself, and it is
     * behind the URL-token gate.
     *
     * @return array
     */
    private function probeAnswer()
    {
        $probe = array(
            'module' => 'noholdpay',
            'version' => (string) $this->module->version,
            'ps_version' => (string) _PS_VERSION_,
            'php_version' => PHP_VERSION,
            'secret_configured' => $this->webhookSecret() !== '',
            'url_token_ok' => true,
        );

        $body = json_encode($probe);

        return array(
            'status' => 200,
            'body' => is_string($body) ? $body : '{"module":"noholdpay","url_token_ok":true}',
            'json' => true,
        );
    }

    // -----------------------------------------------------------------------
    // The delivery
    // -----------------------------------------------------------------------

    /**
     * @return array
     */
    private function respondDelivery()
    {
        $raw = $this->rawBody();

        // Measured on the body we actually received. The declared length is
        // caller-supplied, so gating on it lets one byte be declared and a
        // megabyte sent, or a real delivery be refused by a wrong header.
        if (NoHoldPayWebhook::bodyTooLarge($raw)) {
            return $this->answer(NoHoldPaySettle::COND_BODY_TOO_LARGE, 'body_too_large');
        }

        $reason = NoHoldPayWebhook::failureReason(
            $raw,
            $this->signatureHeader(),
            $this->webhookSecret(),
            Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_TOLERANCE)
        );
        if ($reason !== null) {
            return $this->refuseSignature($reason, $raw);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            // The signature verified, so these bytes are what was meant and the
            // parse failure repeats identically on every redelivery.
            return $this->answer(NoHoldPaySettle::COND_INVALID_JSON, 'invalid_json');
        }

        $deliveryId = $this->deliveryId($payload);
        if ($deliveryId === null) {
            $this->alert(
                'webhook_no_delivery_id',
                'NoHoldPay received a webhook delivery carrying no usable delivery id, so it could not be'
                    . ' told apart from a repeat of itself and was refused. Nothing was recorded. Contact'
                    . ' NoHoldPay support if this keeps happening.',
                array()
            );

            return $this->answer(NoHoldPaySettle::COND_NO_DELIVERY_ID, 'no_delivery_id');
        }

        $event = isset($payload['event']) && is_string($payload['event']) ? $payload['event'] : '';
        $data = isset($payload['data']) && is_array($payload['data']) ? $payload['data'] : array();
        $paymentId = NoHoldPayEvents::payloadString($data, 'payment_id', NoHoldPayStore::LEN_PAYMENT_ID);

        $store = $this->store();

        // A READ, and only a read. The write happens after the credit commits,
        // because recording first and then answering a retryable status has the
        // platform's redelivery dismissed as a duplicate.
        if ($store->eventSeen($deliveryId)) {
            return $this->answer(NoHoldPaySettle::COND_DUPLICATE, 'duplicate');
        }

        // The ownership oracle. A miss is genuinely not ours and is answered
        // 200 - a lookup that could not answer THROWS and is answered 503, and
        // collapsing the two discards a confirmed payment the first time the
        // database hiccups.
        $row = $store->findByPaymentId($paymentId);
        if ($row === null) {
            return $this->answer(NoHoldPaySettle::COND_NOT_OUR_PAYMENT, 'not our payment');
        }

        // BEFORE any Configuration read. Order-state ids, the credentials and
        // the status choices are all shop-scoped, and this request has no
        // session to have set the shop from.
        if (!$this->enterShop((int) $row['id_shop'])) {
            return $this->answer(NoHoldPaySettle::COND_LOOKUP_FAILED, 'shop_context_unavailable');
        }

        // Proven, not assumed. Against a table created by an earlier version of
        // this module the create is skipped and an index added later never
        // exists, which silently removes the duplicate-credit guard on exactly
        // the installs that have been running longest.
        $schema = NoHoldPaySchema::isCurrent(null, false);
        if (empty($schema['ok'])) {
            $this->alert(
                'schema_unverified',
                'NoHoldPay could not prove that its own database tables carry the keys that stop one payment'
                    . ' being recorded twice, so it refused to record this one. Reinstall the module from the'
                    . ' Modules page to rebuild them. NoHoldPay keeps retrying in the meantime.',
                array('error' => isset($schema['error']) ? (string) $schema['error'] : '')
            );

            return $this->answer(NoHoldPaySettle::COND_SCHEMA_UNVERIFIED, 'schema_unverified');
        }

        if (!NoHoldPayEvents::isKnown($event)) {
            // Recorded rather than ignored. An event this module has not caught
            // up with is a platform that moved, and the delivery row is the only
            // evidence of it.
            $this->recordDelivery($deliveryId, $event, $paymentId, 'unknown');

            return $this->answer(NoHoldPaySettle::COND_UNKNOWN_EVENT, 'unknown event');
        }

        // Routed on the ENVELOPE EVENT and never on a status field. An overpaid
        // payment reports its status as confirmed, so a status-keyed switch
        // fires the credit path twice for one order.
        if (NoHoldPayEvents::isSettleClass($event)) {
            return $this->respondSettle($row, $event, $data, $deliveryId);
        }

        return $this->respondRouted($row, $event, $data, $deliveryId);
    }

    /**
     * @param string $reason
     * @param string $raw
     *
     * @return array
     */
    private function refuseSignature($reason, $raw)
    {
        $status = NoHoldPaySettle::statusForSignatureReason($reason);

        // The shop row and not a payment row. On a missing secret or a wrong
        // one there is no payment identified yet, and those are precisely the
        // failures the merchant has to be told about.
        $this->alert(
            'webhook_' . $this->reasonClass($reason),
            $this->signatureAdvice($reason),
            array(
                'reason' => $reason,
                'bodylen' => strlen($raw),
                'headers' => $reason === 'no_signature_header' ? $this->headerNames() : '',
            )
        );

        // The reason leads the body so that it is readable in the NoHoldPay
        // delivery view without the merchant hunting for a log file.
        return array(
            'status' => $status === null ? 500 : $status,
            'body' => $reason . ' (delivery rejected)',
            'json' => false,
        );
    }

    // -----------------------------------------------------------------------
    // Settle
    // -----------------------------------------------------------------------

    /**
     * @param array  $row
     * @param string $event
     * @param array  $data
     * @param string $deliveryId
     *
     * @return array
     */
    private function respondSettle(array $row, $event, array $data, $deliveryId)
    {
        // OUTSIDE the lock. Never hold a settle lock across network input and
        // output. An HMAC-authentic webhook is not sufficient on its own: the
        // amount is absent from eight of the thirteen event payloads including
        // the overpaid one, which is the exact event where it is guaranteed to
        // differ, so a check that reads the amount off the webhook fails OPEN.
        $api = $this->api();
        $result = $api->getPayment(isset($row['payment_id']) ? $row['payment_id'] : '');
        $verdict = NoHoldPayVerify::verdict($result, $row, $api->mode());

        if ($verdict['verdict'] !== NoHoldPayVerify::OK) {
            return $this->refuseVerdict($row, $event, $deliveryId, $verdict);
        }

        $payment = isset($result['data']) && is_array($result['data']) ? $result['data'] : array();

        $decision = NoHoldPayCredit::resolve(array(
            'event' => $event,
            'quoted_amount' => isset($row['quoted_amount']) ? $row['quoted_amount'] : null,
            'confirmation_type' => isset($payment['confirmation_type']) ? $payment['confirmation_type'] : null,
            'display_amount_received' => isset($data['display_amount_received'])
                ? $data['display_amount_received']
                : null,
            'display_overpaid_amount' => isset($data['display_overpaid_amount'])
                ? $data['display_overpaid_amount']
                : null,
            'display_shortfall' => isset($data['display_shortfall']) ? $data['display_shortfall'] : null,
        ));

        if ($decision['credit'] !== true) {
            return $this->holdForHuman($row, $event, $deliveryId, $decision['note']);
        }

        $status = NoHoldPayEvents::terminalStatusFor($event);
        $vars = $this->templateVars($row, $payment);
        $note = $decision['note'];

        return $this->withLock($row, function () use ($row, $event, $deliveryId, $status, $vars, $note) {
            return $this->settleLocked($row, $event, $deliveryId, $status, $vars, $note);
        });
    }

    /**
     * @param array  $row
     * @param string $event
     * @param string $deliveryId
     * @param mixed  $status
     * @param array  $vars
     * @param string $note
     *
     * @return array
     */
    private function settleLocked(array $row, $event, $deliveryId, $status, array $vars, $note)
    {
        $store = $this->store();
        $paymentId = isset($row['payment_id']) ? (string) $row['payment_id'] : '';

        // Re-read under the lock. A concurrent delivery may have settled this
        // payment between the ownership check and the lock being granted.
        if ($store->eventSeen($deliveryId)) {
            return $this->answer(NoHoldPaySettle::COND_DUPLICATE, 'duplicate');
        }

        $fresh = $store->findById((int) $row['id_nhp_payment']);
        if ($fresh === null) {
            return $this->answer(NoHoldPaySettle::COND_NOT_OUR_PAYMENT, 'not our payment');
        }

        // One payment produces MORE THAN ONE settle-class event, and they carry
        // different envelope ids, so delivery dedup does not stop the second.
        if ($this->alreadyApplied($fresh)) {
            $this->recordDelivery($deliveryId, $event, $paymentId, 'applied');

            return $this->answer(NoHoldPaySettle::COND_ALREADY_APPLIED, 'already applied');
        }

        // Built from the row re-read under the lock, so the tolerance it will
        // size is the one belonging to the currency THIS payment was quoted in.
        $settle = $this->settle($fresh);
        $result = $settle->apply(
            $fresh,
            $store->ordersForPayment((int) $fresh['id_nhp_payment']),
            $status,
            $vars
        );

        if ($result['applied'] !== true) {
            return $this->refuseSettlement($fresh, $event, $deliveryId, $result);
        }

        // Money has moved, or was already recorded by an earlier attempt.
        // Nothing below this line may answer non-2xx.
        $this->quietly('settle_note', function () use ($result, $note) {
            $this->noteOrders(array_merge($result['credited'], $result['skipped']), $note);
        });
        $this->tryTwice('settle_record', function () use ($deliveryId, $event, $paymentId, $result) {
            $this->recordDelivery($deliveryId, $event, $paymentId, $this->creditVerdict($result));
        });

        // The answer is decided HERE, before any maintenance runs, so that
        // nothing below can reach it.
        $answer = array(
            'status' => NoHoldPaySettle::statusForCondition(NoHoldPaySettle::COND_CREDITED),
            'body' => 'credited ' . count($result['credited']) . ' order(s), '
                . count($result['skipped']) . ' already recorded',
            'json' => false,
        );

        // Opportunistic maintenance, riding a request that just did something.
        // This is the only place besides the configuration page where a payment
        // module can be certain it is alive, and the pass throttles itself to at
        // most once an hour per shop.
        //
        // It prunes the delivery history AND sweeps payments the platform never
        // managed to deliver. Both, from one pass, because both are gated on the
        // same stamp: a second gate on the same column would mean whichever ran
        // more often kept refreshing the stamp and the slower one would never
        // come due again.
        //
        // The settle object handed over is THIS request's, already built above
        // and returned unchanged here, so a credit the pass makes arms the same
        // flag the outermost handler reads. Handing the pass a second object
        // would move money the caller's flag knows nothing about.
        $this->quietly('settle_maintenance', function () use ($fresh) {
            $this->module->runOpportunisticMaintenance(
                $this->shopId(),
                $this->store(),
                $this->settle($fresh),
                $this->gateway(),
                $this->api()
            );
        });

        return $answer;
    }

    /**
     * The order set did not reconcile, or could not be acted on.
     *
     * Records nothing about money, tells every order why, alerts the merchant,
     * and answers 200 - none of these repeat differently on a redelivery.
     *
     * @param array  $row
     * @param string $event
     * @param string $deliveryId
     * @param array  $result
     *
     * @return array
     */
    private function refuseSettlement(array $row, $event, $deliveryId, array $result)
    {
        $reason = (string) $result['refusal'];

        $this->quietly('settle_refused_stamp', function () use ($row, $reason) {
            $this->store()->recordFailure((int) $row['id_nhp_payment'], $reason);
        });

        $this->alert('settle_' . $this->reasonClass($reason), $result['note'], array('reason' => $reason));

        $this->recordDelivery(
            $deliveryId,
            $event,
            isset($row['payment_id']) ? (string) $row['payment_id'] : '',
            'refused'
        );

        return array(
            'status' => NoHoldPaySettle::statusForCondition(NoHoldPaySettle::COND_REFUSED),
            'body' => 'refused: ' . $reason,
            'json' => false,
        );
    }

    /**
     * The re-verification did not agree.
     *
     * Every non-ok verdict fails CLOSED. There is deliberately no "if the
     * re-check fails, trust the webhook" fallback, which would restore the exact
     * hole the step exists to close.
     *
     * @param array  $row
     * @param string $event
     * @param string $deliveryId
     * @param array  $verdict
     *
     * @return array
     */
    private function refuseVerdict(array $row, $event, $deliveryId, array $verdict)
    {
        $status = NoHoldPaySettle::statusForVerdict($verdict['verdict']);

        // A diagnostic column, not a record of the delivery. It does not stop a
        // redelivery settling.
        //
        // NOT STAMPED FOR AN IN-FLIGHT PAYMENT. An earlier revision stamped
        // every transient verdict here, reasoning that the column was the
        // merchant's only sight of a payment that keeps not resolving. It is
        // not: the order sits in the awaiting state, and the panel on it says
        // in words that no payment has arrived. What the stamp actually bought
        // was a warning banner reading "Last problem: unresolved:awaiting_payment"
        // on healthy unpaid orders, pointing the merchant at a configuration
        // page with nothing wrong on it.
        if (!NoHoldPayVerify::isInFlightReason($verdict['reason'])) {
            $this->quietly('reverify_stamp', function () use ($row, $verdict) {
                $this->store()->recordFailure((int) $row['id_nhp_payment'], $verdict['reason']);
            });
        }

        if ($status !== 200) {
            NoHoldPayLog::warning(
                'NoHoldPay could not re-verify a confirmed payment yet and asked for a redelivery.',
                array('verdict' => $verdict['verdict'], 'reason' => $verdict['reason'])
            );

            // The banner, and ONLY the banner. This arm is the retryable one -
            // the API did not answer - so it is deliberately not escalated and
            // not logged as an error: it clears on its own most of the time, and
            // an escalated entry per blip is how a merchant learns to ignore the
            // channel. But it still leaves an order unpaid with money already in
            // the merchant's wallet, so it is not something they should have to
            // find in a log. record() writes the banner without touching the
            // one-shot rule, which is what makes the pair separable at all.
            NoHoldPayFailures::record($this->store(), $this->shopId(), 'reverify_' . $verdict['verdict']);

            // No delivery row, no note. The redelivery has to be able to settle.
            return array(
                'status' => $status,
                'body' => 'reverify_' . $verdict['verdict'] . ': ' . $verdict['reason'],
                'json' => false,
            );
        }

        $note = NoHoldPayVerify::explain($verdict['verdict'], $verdict['reason']);
        $this->quietly('reverify_note', function () use ($row, $note) {
            $this->noteOrders($this->store()->ordersForPayment((int) $row['id_nhp_payment']), $note);
        });
        $this->alert('reverify_' . $this->reasonClass($verdict['verdict']), $note, array(
            'reason' => $verdict['reason'],
        ));
        $this->recordDelivery(
            $deliveryId,
            $event,
            isset($row['payment_id']) ? (string) $row['payment_id'] : '',
            $verdict['verdict']
        );

        return array(
            'status' => $status,
            'body' => 'reverify_' . $verdict['verdict'] . ': ' . $verdict['reason'],
            'json' => false,
        );
    }

    /**
     * The payment settled in a shape this module will not record on its own.
     *
     * @param array  $row
     * @param string $event
     * @param string $deliveryId
     * @param string $note
     *
     * @return array
     */
    private function holdForHuman(array $row, $event, $deliveryId, $note)
    {
        $this->quietly('manual_review_note', function () use ($row, $note) {
            $this->noteOrders($this->store()->ordersForPayment((int) $row['id_nhp_payment']), $note);
        });
        $this->alert('settle_manual_review', $note, array());
        $this->recordDelivery(
            $deliveryId,
            $event,
            isset($row['payment_id']) ? (string) $row['payment_id'] : '',
            'manual'
        );

        return array(
            'status' => NoHoldPaySettle::statusForCondition(NoHoldPaySettle::COND_REFUSED),
            'body' => 'held for manual review',
            'json' => false,
        );
    }

    // -----------------------------------------------------------------------
    // The arms that move no money
    // -----------------------------------------------------------------------

    /**
     * @param array  $row
     * @param string $event
     * @param array  $data
     * @param string $deliveryId
     *
     * @return array
     */
    private function respondRouted(array $row, $event, array $data, $deliveryId)
    {
        return $this->withLock($row, function () use ($row, $event, $data, $deliveryId) {
            return $this->routedLocked($row, $event, $data, $deliveryId);
        });
    }

    /**
     * @param array  $row
     * @param string $event
     * @param array  $data
     * @param string $deliveryId
     *
     * @return array
     */
    private function routedLocked(array $row, $event, array $data, $deliveryId)
    {
        $store = $this->store();
        $paymentId = isset($row['payment_id']) ? (string) $row['payment_id'] : '';

        if ($store->eventSeen($deliveryId)) {
            return $this->answer(NoHoldPaySettle::COND_DUPLICATE, 'duplicate');
        }

        $fresh = $store->findById((int) $row['id_nhp_payment']);
        if ($fresh === null) {
            return $this->answer(NoHoldPaySettle::COND_NOT_OUR_PAYMENT, 'not our payment');
        }

        $action = NoHoldPayEvents::routeFor($event);
        $idPayment = (int) $fresh['id_nhp_payment'];

        // Recognised and deliberately silent. It restates the state this module
        // set at the redirect, so a note for it would say nothing.
        if ($action === NoHoldPayEvents::ACTION_IGNORE) {
            $this->recordDelivery($deliveryId, $event, $paymentId, 'ignored');

            return $this->answer(NoHoldPaySettle::COND_HANDLED, 'acknowledged');
        }

        $snapshots = $this->loadOrders($store->ordersForPayment($idPayment));

        // Read ONCE, before any write, and only for the arms that would change
        // something about the order. Without it an expired event that hit a
        // transient failure can land inside the retry ladder ten minutes after
        // a confirmed one settled, and cancel a paid order.
        if ($action !== NoHoldPayEvents::ACTION_NOTE
            && NoHoldPaySettle::blockedBySettledOrder($event, $snapshots)
        ) {
            $this->noteOrders($this->idsOf($snapshots), $this->settledGuardNote($event));
            $this->recordDelivery($deliveryId, $event, $paymentId, 'settled');

            return $this->answer(NoHoldPaySettle::COND_HANDLED, 'order already settled');
        }

        if ($action === NoHoldPayEvents::ACTION_REVERSAL) {
            return $this->applyReversal($fresh, $event, $data, $deliveryId, $snapshots);
        }

        $this->applyRouted($fresh, $event, $data, $action, $snapshots);
        $this->recordDelivery($deliveryId, $event, $paymentId, 'noted');

        return $this->answer(NoHoldPaySettle::COND_HANDLED, 'handled ' . $action);
    }

    /**
     * @param array  $row
     * @param string $event
     * @param array  $data
     * @param string $action
     * @param array  $snapshots
     *
     * @return void
     */
    private function applyRouted(array $row, $event, array $data, $action, array $snapshots)
    {
        $idPayment = (int) $row['id_nhp_payment'];
        $states = new NoHoldPayStates($this->module->name);
        $note = '';
        $stateId = 0;

        if ($action === NoHoldPayEvents::ACTION_PROGRESS) {
            $note = 'NoHoldPay: the payment for this order has been seen on the blockchain and is waiting'
                . ' for confirmations. Nothing has been recorded against the order yet.'
                . NoHoldPaySettle::displayFigures($data);
            $stateId = $states->resolve(NoHoldPayStates::CONFIRMING);
        } elseif ($action === NoHoldPayEvents::ACTION_UNDERPAID) {
            // NOTHING is recorded. Entering a paid state for a part payment
            // makes PrestaShop fabricate a second payment for the difference
            // and settle the invoice for money nobody sent.
            $note = 'NoHoldPay: less arrived than this order requires, so nothing was recorded and the'
                . ' order was left unpaid. The funds are in your own wallet. Accept the difference in'
                . ' your NoHoldPay dashboard, or wait for the customer to send the rest.'
                . NoHoldPaySettle::displayFigures($data);
            $stateId = $states->resolve(NoHoldPayStates::UNDERPAID);
        } elseif ($action === NoHoldPayEvents::ACTION_EXPIRED) {
            // Recorded, never acted on. A transaction inside the chain's late
            // grace window revives an expired payment, so cancelling here would
            // strand one that is about to confirm.
            $note = 'NoHoldPay: the payment window for this order has closed. The order has NOT been'
                . ' cancelled, because a late transaction can still confirm it.';
            $this->store()->stampExpired($idPayment, isset($row['status']) ? $row['status'] : null);
        } elseif ($action === NoHoldPayEvents::ACTION_TERMINAL) {
            $note = $event === 'payment.cancelled'
                ? 'NoHoldPay: this payment was cancelled and no money was received.'
                : 'NoHoldPay: this payment failed and no money was received.';
            // Through the shared allowlist, which is the same predicate the
            // reconciler's cancel arm asks and the same list the settings
            // self-check measures the merchant's choice against. Only the
            // cancelled and error states run the core branch that puts stock
            // back, so an order moved into anything else looks closed in the
            // back office while holding the merchant's inventory forever,
            // silently. A stored id outside the pair therefore moves nothing
            // and leaves the note, which the merchant can see and act on.
            $stateId = $this->abandonmentStateId($states, $event === 'payment.cancelled'
                ? NoHoldPaySettings::KEY_STATE_CANCELLED
                : NoHoldPaySettings::KEY_STATE_FAILED);
            $this->store()->markStatus($idPayment, NoHoldPayEvents::terminalStatusFor($event));
        } elseif ($action === NoHoldPayEvents::ACTION_REFUND) {
            // The recorded payment is left in place and no credit slip is
            // created. The goods may already have shipped, and nothing in
            // PrestaShop can undo either one.
            $note = 'NoHoldPay: this payment was refunded from your NoHoldPay dashboard. The recorded'
                . ' payment was left in place and no credit slip was created, so check the order before'
                . ' you treat it as settled.';
            // NOT the abandonment allowlist, deliberately. A refunded state is
            // validated against every order state the shop has rather than
            // against the cancelled-or-error pair, because core's own refunded
            // state is by design not in that pair. Asking the allowlist here
            // would refuse every refund move. What IS refused is named below.
            $stateId = $this->refundStateId($states, NoHoldPaySettings::KEY_STATE_REFUNDED);
            $this->store()->markStatus($idPayment, NoHoldPayEvents::terminalStatusFor($event));
        } else {
            $note = 'NoHoldPay: the customer asked for a refund of this payment through NoHoldPay. Nothing'
                . ' about the order was changed.';
        }

        $this->moveOrders($snapshots, $stateId, $note);
    }

    /**
     * A payment this module already credited was undone on the blockchain.
     *
     * Escalated to a human and never auto-adjusted: the recorded payment is
     * left alone, because the goods may have shipped and reversing a ledger
     * PrestaShop cannot reverse would only make the books disagree with reality
     * in a second place. Answers 200 whatever happens, because a redelivery
     * would repeat the alert and change nothing.
     *
     * @param array  $row
     * @param string $event
     * @param array  $data
     * @param string $deliveryId
     * @param array  $snapshots
     *
     * @return array
     */
    private function applyReversal(array $row, $event, array $data, $deliveryId, array $snapshots)
    {
        $hash = NoHoldPayEvents::transactionHash($data);
        $note = 'NoHoldPay: the blockchain transaction that paid this order was reversed, so the money is'
            . ' no longer there. The recorded payment was NOT removed, because the goods may already have'
            . ' shipped. Decide what to do about this order yourself.'
            . ($hash === null ? '' : ' Transaction: ' . $hash . '.');

        $states = new NoHoldPayStates($this->module->name);
        $stateId = $states->resolve(NoHoldPayStates::REORGED);

        $this->quietly('reversal_apply', function () use ($row, $event, $snapshots, $stateId, $note) {
            $this->store()->markStatus(
                (int) $row['id_nhp_payment'],
                NoHoldPayEvents::terminalStatusFor($event)
            );
            $this->moveOrders($snapshots, $stateId, $note);
        });

        $this->alert('payment_reversed', $note, array('tx' => $hash === null ? '' : $hash));

        $this->quietly('reversal_record', function () use ($row, $event, $deliveryId) {
            $this->recordDelivery(
                $deliveryId,
                $event,
                isset($row['payment_id']) ? (string) $row['payment_id'] : '',
                'reversed'
            );
        });

        return $this->answer(NoHoldPaySettle::COND_HANDLED, 'reversal recorded');
    }

    // -----------------------------------------------------------------------
    // Orders
    // -----------------------------------------------------------------------

    /**
     * @param array $idOrders
     *
     * @return array snapshots, skipping any order that could not be read
     */
    private function loadOrders(array $idOrders)
    {
        $out = array();
        $gateway = $this->gateway();

        foreach ($idOrders as $idOrder) {
            $snapshot = $gateway->load($idOrder);
            if ($snapshot !== null) {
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
    private function idsOf(array $snapshots)
    {
        $ids = array();
        foreach ($snapshots as $snapshot) {
            $ids[] = (int) $snapshot['id'];
        }

        return $ids;
    }

    /**
     * Note every order, and move the ones that are not already there.
     *
     * The note is written even when the state does not change, because a repeat
     * delivery that changed nothing is still the merchant's only view of the
     * pre-confirmation trail. The state move is skipped when the order is
     * already in it, so a repeated delivery does not pile up history rows.
     *
     * @param array $snapshots
     * @param mixed $stateId 0 when this arm moves no state
     * @param mixed $note
     *
     * @return void
     */
    private function moveOrders(array $snapshots, $stateId, $note)
    {
        $gateway = $this->gateway();
        $stateId = (int) $stateId;

        foreach ($snapshots as $snapshot) {
            $idOrder = (int) $snapshot['id'];

            $gateway->note($idOrder, $note);

            if ($stateId > 0 && (int) $snapshot['current_state'] !== $stateId) {
                $gateway->advance($idOrder, $stateId, array());
            }
        }
    }

    /**
     * @param array $idOrders
     * @param mixed $note
     *
     * @return void
     */
    private function noteOrders(array $idOrders, $note)
    {
        $gateway = $this->gateway();

        foreach ($idOrders as $idOrder) {
            $gateway->note((int) $idOrder, $note);
        }
    }

    /**
     * @param string $event
     *
     * @return string
     */
    private function settledGuardNote($event)
    {
        return 'NoHoldPay: this order is already paid, so a later ' . NoHoldPayEvents::wireString($event, 64)
            . ' event from NoHoldPay was recorded here and nothing about the order was changed.';
    }

    // -----------------------------------------------------------------------
    // Locking
    // -----------------------------------------------------------------------

    /**
     * Run the work under the payment-scoped advisory lock.
     *
     * Named on the PAYMENT and not on an order, because one settlement spans
     * every sibling order of a multi-order cart. A per-order lock would let two
     * concurrent deliveries each take a different sibling's lock, each believe
     * it was alone, and both walk the whole set.
     *
     * Released in a finally. Nothing inside may exit, because exit does not run
     * one.
     *
     * @param array $row
     * @param mixed $work
     *
     * @return array
     */
    private function withLock(array $row, $work)
    {
        $name = NoHoldPaySchema::lockName(
            NoHoldPaySchema::LOCK_SCOPE_PAY,
            isset($row['payment_id']) ? $row['payment_id'] : ''
        );

        // Never proceed unlocked. Racing two credits is not an acceptable
        // degraded mode, and the wait expiring and the server erroring are both
        // answered the same way.
        if ($name === null || !NoHoldPaySchema::acquireLock($name)) {
            return $this->answer(NoHoldPaySettle::COND_LOCK_UNAVAILABLE, 'lock_unavailable');
        }

        try {
            return call_user_func($work);
        } finally {
            NoHoldPaySchema::releaseLock($name);
        }
    }

    // -----------------------------------------------------------------------
    // Reading the request
    // -----------------------------------------------------------------------

    /**
     * The raw bytes, read exactly ONCE and never past the cap.
     *
     * The signature covers these bytes. Decoding the body and re-encoding it
     * produces a different string, so nothing between here and the verification
     * may touch them.
     *
     * BOUNDED, one byte past the cap. post_max_size does not truncate
     * php://input - measured on 7.2, 8.1 and 8.5, where a 5 MB body arrived
     * whole under a 1 MB setting with only a startup warning - so an unbounded
     * read materialises whatever the web server let through, which on a stock
     * Apache is a gigabyte. The one byte past is what keeps the cap measured on
     * the real received length: it is all bodyTooLarge() needs to answer true,
     * and gating on the declared length instead would let a caller declare one
     * byte and send a megabyte, or have a real delivery refused by a wrong
     * header.
     *
     * @return string
     */
    private function rawBody()
    {
        if ($this->body !== null) {
            return $this->body;
        }

        $handle = fopen('php://input', 'rb');
        if ($handle === false) {
            $this->body = '';

            return $this->body;
        }

        $raw = stream_get_contents($handle, NoHoldPayWebhook::MAX_BODY_BYTES + 1);
        fclose($handle);

        $this->body = is_string($raw) ? $raw : '';

        return $this->body;
    }

    /**
     * @return string
     */
    private function signatureHeader()
    {
        if (isset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']) && is_string($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'])) {
            return $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'];
        }

        // Only as a fallback. It arrived in PHP 7.3 under FPM and this module
        // supports 7.2, and PrestaShop ships no polyfill on this path.
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strtolower((string) $name) === 'x-webhook-signature' && is_string($value)) {
                        return $value;
                    }
                }
            }
        }

        return '';
    }

    /**
     * The header names this request carried.
     *
     * A real diagnostic for a proxy that strips custom headers, which is the
     * commonest cause of a missing signature. Names only, never values.
     *
     * @return string
     */
    private function headerNames()
    {
        $names = array();

        foreach ($_SERVER as $key => $unused) {
            if (is_string($key) && strpos($key, 'HTTP_') === 0) {
                $names[] = strtolower(substr($key, 5));
            }
        }
        sort($names);

        return implode(',', $names);
    }

    /**
     * The envelope id, or null when this delivery cannot be deduplicated.
     *
     * Refused rather than repaired. An over-length id would be TRUNCATED
     * silently on write, so two ids sharing a long prefix would collapse to one
     * key and a real event would be discarded as a duplicate with nothing said
     * anywhere. The scrubber is used as the test rather than as a fixer: an id
     * it would alter is one that no longer identifies the delivery.
     *
     * @param array $payload
     *
     * @return string|null
     */
    private function deliveryId(array $payload)
    {
        if (!isset($payload['id']) || !is_string($payload['id']) || $payload['id'] === '') {
            return null;
        }

        $id = $payload['id'];
        if (NoHoldPayEvents::wireString($id, NoHoldPayStore::LEN_DELIVERY_ID) !== $id) {
            return null;
        }

        return $id;
    }

    /**
     * Has this payment already been settled?
     *
     * @param array $row
     *
     * @return bool
     */
    private function alreadyApplied(array $row)
    {
        if (!isset($row['applied_at'])) {
            return false;
        }

        $stamp = trim((string) $row['applied_at']);

        return $stamp !== '' && strpos($stamp, '0000-00-00') !== 0;
    }

    /**
     * @param array $result
     *
     * @return string
     */
    private function creditVerdict(array $result)
    {
        return count($result['credited']) === 0 ? 'recredit' : 'credited';
    }

    /**
     * Variables for the state-change mail.
     *
     * The amount is pre-formatted here rather than left to the platform's own
     * placeholder, which formats with whatever locale the request happens to
     * carry - and a sessionless callback carries the shop default rather than
     * the buyer's.
     *
     * @param array $row
     * @param array $payment
     *
     * @return array
     */
    private function templateVars(array $row, array $payment)
    {
        // Padded to the decimal places of the currency the quote was taken in.
        // normalise() is the comparison form and strips trailing zeros, which
        // would put "18.9 EUR" in a mail for an 18.90 EUR order.
        $amount = NoHoldPayMoney::display(
            isset($row['quoted_amount']) ? $row['quoted_amount'] : null,
            NoHoldPay::quoteDecimals(isset($row['quoted_id_currency']) ? $row['quoted_id_currency'] : null)
        );
        $currency = NoHoldPayEvents::wireString(
            isset($row['quoted_currency']) ? $row['quoted_currency'] : '',
            8
        );

        return array(
            '{nhp_payment_id}' => NoHoldPayEvents::payloadString($payment, 'id', NoHoldPayStore::LEN_PAYMENT_ID),
            '{nhp_amount}' => $amount === null ? '' : trim($amount . ' ' . $currency),
        );
    }

    // -----------------------------------------------------------------------
    // Context, collaborators, bookkeeping
    // -----------------------------------------------------------------------

    /**
     * Move this request into the shop the payment belongs to.
     *
     * @param int $idShop
     *
     * @return bool false when the context could not be established, which is a
     *              refusal - every configuration read after this point would
     *              otherwise answer for the wrong shop
     */
    private function enterShop($idShop)
    {
        $idShop = (int) $idShop;
        if ($idShop < 1) {
            return false;
        }

        try {
            Shop::setContext(Shop::CONTEXT_SHOP, $idShop);
            $this->context->shop = new Shop($idShop);
            ShopUrl::resetMainDomainCache();

            // Anything read before the switch was answered for the ambient
            // shop, and the credentials and status choices are per-shop.
            if (method_exists('Configuration', 'resetStaticCache')) {
                Configuration::resetStaticCache();
            }
        } catch (\Throwable $e) {
            return false;
        }

        $this->shopId = $idShop;
        $this->arm();

        return true;
    }

    /**
     * The shop this request writes its own rows against.
     *
     * The payment's shop once one is known, and the ambient shop before that -
     * which is the shop whose URL the delivery arrived on, and therefore the
     * shop whose secret was just checked against it. Never 0: the store refuses
     * a row identifier below one, and the alert path swallows that refusal, so
     * a zero here is a merchant banner that silently never appears.
     *
     * @return int
     */
    private function shopId()
    {
        if ($this->shopId > 0) {
            return $this->shopId;
        }

        try {
            if (isset($this->context->shop) && is_object($this->context->shop)) {
                return (int) $this->context->shop->id;
            }
        } catch (\Throwable $e) {
            return 0;
        }

        return 0;
    }

    /**
     * @return NoHoldPayStore
     */
    private function store()
    {
        if ($this->storeInstance === null) {
            $this->storeInstance = new NoHoldPayStore(new NoHoldPayStoreDb());
        }

        return $this->storeInstance;
    }

    /**
     * @return NoHoldPayOrderGateway
     */
    private function gateway()
    {
        if ($this->gatewayInstance === null) {
            $this->gatewayInstance = new NoHoldPaySettleOrders();
        }

        return $this->gatewayInstance;
    }

    /**
     * @param array $row the stored payment row this request is acting on
     *
     * @return NoHoldPaySettle
     */
    private function settle(array $row)
    {
        if ($this->settleInstance === null) {
            $states = new NoHoldPayStates($this->module->name);
            $this->settleInstance = new NoHoldPaySettle(
                $this->store(),
                $this->gateway(),
                $this->module->displayName,
                $this->settlePrecision($row),
                $states->confirmedStateId()
            );
        }

        return $this->settleInstance;
    }

    /**
     * @return NoHoldPayApi
     */
    private function api()
    {
        $base = NoHoldPaySettings::normaliseApiBase(Configuration::get(NoHoldPaySettings::KEY_API_BASE));

        return new NoHoldPayApi(
            $base,
            (string) Configuration::get(NoHoldPaySettings::KEY_API_KEY),
            'noholdpay-prestashop/' . $this->module->version . ' PrestaShop/' . _PS_VERSION_
        );
    }

    /**
     * The precision the settle tolerance for THIS payment must be sized in.
     *
     * The tolerance the settle path allows is one minor unit per order, so the
     * unit it counts decides how much divergence between the order totals and
     * the quote is admitted. That unit belongs to the currency the payment was
     * QUOTED in, which the row carries and which the settle path already proves
     * every order of the set shares. It is not the ambient one: PrestaShop
     * answers its computing precision for the currency on the context, a
     * machine callback has no session to have set one, and it therefore
     * resolves to whatever this shop's default currency happens to be. On a
     * shop whose default carries no decimals that would widen the allowance a
     * hundredfold against an order set quoted in one that carries two, and on
     * the reverse pairing it would refuse legitimate multi-package carts.
     *
     * Core rounded each order's total when the order was CREATED, in the
     * currency the front office forces to equal the cart's, so the quoted
     * currency is the same unit those totals were rounded to.
     *
     * @param array $row the stored payment row
     *
     * @return int -1 when it could not be read, which the settle object refuses
     */
    private function settlePrecision(array $row)
    {
        $idCurrency = isset($row['quoted_id_currency']) ? (int) $row['quoted_id_currency'] : 0;

        // A row carrying no currency at all is one the settle path refuses on
        // its own quote check, and that refusal names the fault far better than
        // an unusable-precision one would, so it is left to get there.
        if ($idCurrency < 1) {
            return $this->computingPrecision();
        }

        return $this->currencyPrecision($idCurrency);
    }

    /**
     * The computing precision of one currency, resolved the way core does it.
     *
     * Through PrestaShop's own converter rather than by reading the stored
     * digit count directly, so that a shop whose core computes at some multiple
     * of the display precision keeps agreeing with the totals it wrote.
     *
     * @param int $idCurrency
     *
     * @return int -1 when it could not be read, which the settle object refuses
     */
    private function currencyPrecision($idCurrency)
    {
        try {
            $currency = new Currency((int) $idCurrency);
            if (!Validate::isLoadedObject($currency) || !is_numeric($currency->precision)) {
                return -1;
            }

            $converter = new \PrestaShop\PrestaShop\Core\Localization\CLDR\ComputingPrecision();

            return (int) $converter->getPrecision((int) $currency->precision);
        } catch (\Throwable $e) {
            return -1;
        }
    }

    /**
     * The shop's own computing precision.
     *
     * The FALLBACK only, for a payment row that names no currency to size
     * against. Handed to the settle object, which refuses rather than guesses
     * when it is not a usable integer. It is memoised inside PrestaShop and
     * reset nowhere, so whatever asked for it first in this request has already
     * pinned it.
     *
     * @return int -1 when it could not be read, which the settle object refuses
     */
    private function computingPrecision()
    {
        try {
            return (int) $this->context->getComputingPrecision();
        } catch (\Throwable $e) {
            return -1;
        }
    }

    /**
     * @param mixed $key
     *
     * @return int 0 when the merchant's choice does not resolve
     */
    private function configuredStateId($key)
    {
        try {
            $id = (int) Configuration::get($key);
        } catch (\Throwable $e) {
            return 0;
        }

        return $id > 0 ? $id : 0;
    }

    /**
     * The merchant's choice, admitted only if it can hold an abandoned order.
     *
     * Positive membership through the shared predicate, never "not one of the
     * bad ones" and never a second copy of the rule. Anything the allowlist
     * does not admit answers 0, which this controller reads as move no state.
     *
     * @param NoHoldPayStates $states
     * @param mixed           $key
     *
     * @return int 0 when the merchant's choice may not hold an abandoned order
     */
    private function abandonmentStateId($states, $key)
    {
        $id = $this->configuredStateId($key);

        try {
            return $states->isAbandonmentStateId($id) ? $id : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The merchant's refunded choice, admitted only if it is not one of ours.
     *
     * NOT the abandonment allowlist, for the reason given at the call site:
     * core's own refunded status is by design not in that pair, so asking the
     * allowlist here would refuse every refund move, and a merchant who created
     * their own refunded status is the common case rather than the exception.
     *
     * What IS refused is this module's own four crypto statuses. They are
     * lifecycle statuses this module sets while a payment is in progress, so
     * moving a refunded order into one of them would have the module reporting a
     * payment it is no longer waiting for. A shop that stored one before the
     * settings list stopped offering them reaches this line, which is why the
     * refusal is here and not only on the form.
     *
     * Answers 0, which this controller reads as move no state, so the note is
     * still written and the merchant can see what happened.
     *
     * @param NoHoldPayStates $states
     * @param mixed           $key
     *
     * @return int 0 when the merchant's choice is one this module drives itself
     */
    private function refundStateId($states, $key)
    {
        $id = $this->configuredStateId($key);

        try {
            return $states->isOurStateId($id) ? 0 : $id;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Record that this delivery envelope has been fully processed.
     *
     * ALWAYS after the work, never before. Recording first and then answering a
     * retryable status has the platform redeliver the same envelope id, which
     * this module would then dismiss as a duplicate - discarding a confirmed
     * payment with no alert and no retry left.
     *
     * @param string $deliveryId
     * @param mixed  $event
     * @param mixed  $paymentId
     * @param mixed  $verdict
     *
     * @return void
     */
    private function recordDelivery($deliveryId, $event, $paymentId, $verdict)
    {
        $this->store()->recordEvent($deliveryId, $event, $paymentId, null, $verdict);
    }

    /**
     * Register the shop's credentials with the logger and install the
     * escalation gate.
     *
     * @return void
     */
    private function arm()
    {
        try {
            $this->module->armLogScrubbing();

            // Re-installed after the module's own, and deliberately. The module
            // binds the gate to the ambient shop, which on this endpoint is
            // whichever shop's URL the delivery arrived on; once the payment has
            // been identified the throttle has to be the PAYMENT's shop, because
            // that is the row the configuration page will read. arm() is called
            // again from enterShop() for exactly that reason.
            //
            // ONE escalated entry per failure class per hour, and the decision
            // is the failure channel's rather than one written here. This
            // endpoint is public: without the throttle a caller sending garbage
            // mails the merchant once per request, because PrestaShop's logger
            // sends the mail BEFORE it decides whether to store the row. Routing
            // it through the shared gate is what stops a later call site from
            // becoming the one that bypasses the rule.
            $store = $this->store();
            $idShop = $this->shopId();
            NoHoldPayLog::setEscalationGate(function ($class, $window, $now) use ($store, $idShop) {
                return NoHoldPayFailures::escalate($store, $idShop, $class, $window, $now);
            });
        } catch (\Throwable $e) {
            // Logging is never allowed to be the thing that breaks a delivery.
            return;
        }
    }

    /**
     * Tell the merchant, in their own terms, and leave a banner they will see.
     *
     * The shop-scoped row is the sink because the failures that matter most -
     * a wrong secret, a drifted clock - happen before any payment has been
     * identified, so there is no payment row to stamp. Verdict-level failures,
     * which DO have a payment, stamp their own row as well and reach here for
     * the banner half.
     *
     * The failure class is classified on the way in rather than stored as it
     * arrived, so a reason carrying a variable tail cannot reach the shop row
     * and the banner has a closed vocabulary to render from.
     *
     * @param string $failureClass
     * @param string $message
     * @param array  $context
     *
     * @return void
     */
    private function alert($failureClass, $message, array $context)
    {
        try {
            NoHoldPayLog::error($failureClass, $message, $context);
        } catch (\Throwable $e) {
            $message = (string) $message;
        }

        // record() itself never throws. The try covers resolving the store,
        // because on this path an escaping Throwable is a 500 the platform
        // retries for a day and a half, and a banner that could not be written
        // is not a reason to fail the delivery it was describing.
        try {
            NoHoldPayFailures::record($this->store(), $this->shopId(), $failureClass);
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * Advice a merchant can act on, per signature refusal.
     *
     * @param string $reason
     *
     * @return string
     */
    private function signatureAdvice($reason)
    {
        if ($reason === 'no_secret') {
            return 'NoHoldPay received a payment notification but no webhook secret is stored on this shop,'
                . ' so it could not be checked. Paste the secret from your NoHoldPay dashboard into the'
                . ' NoHoldPay settings page. NoHoldPay keeps retrying for about a day and a half.';
        }
        if (strpos($reason, 'timestamp_skew:') === 0) {
            return 'NoHoldPay received a payment notification whose timestamp is too far from this server'
                . ' clock, so it was refused. Ask your host to check the server time. Widening the replay'
                . ' window on the settings page hides the problem rather than fixing it.';
        }
        if (strpos($reason, 'signature_mismatch:') === 0) {
            return 'NoHoldPay received a payment notification that did not match the webhook secret stored'
                . ' on this shop. Copy the secret again from your NoHoldPay dashboard. Until it matches, no'
                . ' payment can be recorded.';
        }
        if ($reason === 'empty_body') {
            return 'NoHoldPay received an empty payment notification, which usually means a proxy in front'
                . ' of this shop is stripping the request body.';
        }

        return 'NoHoldPay refused a payment notification it could not authenticate (' . $reason . ').'
            . ' If your orders are stuck waiting for payment, check the webhook secret on the NoHoldPay'
            . ' settings page.';
    }

    /**
     * A failure class from a reason that may carry a variable tail.
     *
     * @param mixed $reason
     *
     * @return string
     */
    private function reasonClass($reason)
    {
        $reason = is_string($reason) ? $reason : '';
        $colon = strpos($reason, ':');
        if ($colon !== false) {
            $reason = substr($reason, 0, $colon);
        }

        $clean = preg_replace('/[^a-z0-9_]/', '', strtolower($reason));

        return is_string($clean) && $clean !== '' ? $clean : 'unknown';
    }

    // -----------------------------------------------------------------------
    // Answering
    // -----------------------------------------------------------------------

    /**
     * @param string $condition
     * @param string $body
     *
     * @return array
     */
    private function answer($condition, $body)
    {
        return array(
            'status' => NoHoldPaySettle::statusForCondition($condition),
            'body' => (string) $body,
            'json' => false,
        );
    }

    /**
     * The one place this request ends.
     *
     * Every output buffer is destroyed first. PrestaShop opens one during init
     * and a theme or another module may have written into it, and appending a
     * one-word answer to half a page gives the platform nothing it can read.
     * PrestaShop's own ajax helper is deliberately not used: it fires a
     * by-reference hook that lets any installed module rewrite the body, and it
     * sets no status code at all.
     *
     * @param array $answer
     *
     * @return void it never returns
     */
    private function emit(array $answer)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $status = isset($answer['status']) ? (int) $answer['status'] : 503;
        $body = isset($answer['body']) && is_string($answer['body']) && $answer['body'] !== ''
            ? $answer['body']
            : 'no answer';

        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: ' . (empty($answer['json']) ? 'text/plain' : 'application/json')
                . '; charset=utf-8');
            header('Cache-Control: no-store');
        }

        // Never empty. An empty body is indistinguishable from a handler that
        // did not run at all.
        echo $body;

        exit;
    }

    /**
     * The answer for anything that escaped.
     *
     * Branches on the ARMED FLAG and not on which statement threw. Three
     * consecutive fix passes on the sibling WHMCS plugin each guarded the
     * statements after the credit one at a time, and each time one was missed.
     *
     * @param \Throwable $e
     *
     * @return array
     */
    private function answerForThrowable($e)
    {
        if ($this->settleInstance !== null && $this->settleInstance->creditInFlight()) {
            $this->quietly('post_credit_alert', function () use ($e) {
                $this->alert(
                    'post_credit_failure',
                    'NoHoldPay recorded a payment against an order and then hit an error before it could'
                        . ' finish writing its own records. The payment MAY OR MAY NOT have been fully'
                        . ' applied to every order of this cart. Open the order and check what it shows as'
                        . ' paid before you ship. NoHoldPay was told the delivery succeeded, so it will not'
                        . ' send it again.',
                    array('exception' => get_class($e), 'reason' => $e->getMessage())
                );
            });

            // UNCONDITIONAL. A payment that was never credited leaves an order
            // visibly unpaid, which a merchant can recover from. A payment
            // credited twice ships goods, which nobody can.
            return array(
                'status' => NoHoldPaySettle::statusForCondition(NoHoldPaySettle::COND_CREDITED),
                'body' => 'credited, bookkeeping incomplete',
                'json' => false,
            );
        }

        if ($e instanceof NoHoldPayStoreException) {
            $this->quietly('store_failure_log', function () use ($e) {
                NoHoldPayLog::warning('NoHoldPay could not complete a database operation for a webhook.', array(
                    'kind' => $e->kind(),
                    'reason' => $e->getMessage(),
                ));
            });

            return array(
                'status' => NoHoldPaySettle::statusForStoreException($e),
                'body' => 'store_' . $e->kind(),
                'json' => false,
            );
        }

        $this->quietly('unexpected_log', function () use ($e) {
            NoHoldPayLog::warning('NoHoldPay could not process a webhook delivery.', array(
                'exception' => get_class($e),
                'reason' => $e->getMessage(),
                'where' => basename($e->getFile()) . ':' . $e->getLine(),
            ));
        });

        // Retryable. Nothing irreversible happened, and a delivery kept alive
        // costs nothing while a delivery discarded costs a payment.
        return array(
            'status' => NoHoldPaySettle::statusForCondition(NoHoldPaySettle::COND_LOOKUP_FAILED),
            'body' => 'unexpected_error',
            'json' => false,
        );
    }

    /**
     * Run something whose failure must not change the answer.
     *
     * @param string $failureClass
     * @param mixed  $work
     *
     * @return void
     */
    private function quietly($failureClass, $work)
    {
        try {
            call_user_func($work);
        } catch (\Throwable $e) {
            $this->swallowed($failureClass, $e);
        }
    }

    /**
     * Run something once more before giving up on it.
     *
     * Used only below the credit, where the answer is already fixed at 200 and
     * a second attempt is the last chance the record has.
     *
     * @param string $failureClass
     * @param mixed  $work
     *
     * @return void
     */
    private function tryTwice($failureClass, $work)
    {
        try {
            call_user_func($work);

            return;
        } catch (\Throwable $first) {
            $this->swallowed($failureClass, $first);
        }

        try {
            call_user_func($work);
        } catch (\Throwable $second) {
            $this->swallowed($failureClass, $second);
        }
    }

    /**
     * @param string     $failureClass
     * @param \Throwable $e
     *
     * @return void
     */
    private function swallowed($failureClass, $e)
    {
        try {
            NoHoldPayLog::warning('NoHoldPay swallowed a failure on the webhook path.', array(
                'step' => $failureClass,
                'exception' => get_class($e),
                'reason' => $e->getMessage(),
            ));
        } catch (\Throwable $ignored) {
            return;
        }
    }

    /**
     * @return string
     */
    private function webhookSecret()
    {
        $secret = Configuration::get(NoHoldPaySettings::KEY_WEBHOOK_SECRET);

        return is_string($secret) ? trim($secret) : '';
    }
}
