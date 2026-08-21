# Layer 4: the adversarial replayer

The only coverage the fund-critical races have.

NoHoldPay delivers webhooks sequentially, one delivery in flight per envelope,
and offers no control that forces two attempts to overlap. So the races that
matter most on the settle path cannot be reached from a real integration test at
all. They are unreachable in Layer 3 by construction, not by omission. This
directory produces the concurrency locally instead, against a real PrestaShop
cell with the module installed.

Saying that out loud matters. Without it, the highest-value tests get quietly
filed as unimplementable and the settle path ships with its hardest cases
untested.

## What is here

| File | What it does |
|---|---|
| `replay.php` | Re-signs a captured or synthesised webhook body and fires N copies at a URL, all in one `curl_multi` batch. Reports every status code and timing. Dependency-free. |
| `stage.php` | Runs INSIDE a cell. Builds the carts, orders and payment rows a scenario needs, and reads the whole database picture back afterwards. |
| `apistub.php` | Runs INSIDE a cell. Stands in for the NoHoldPay API, so the mandatory re-verification call has something to answer it. |

Nothing here has a dependency. The module ships zero, so the harness that
attacks it ships zero, otherwise the only environment any of this has run in is
one a merchant never sees.

## Concurrency is measured, not assumed

Every handle is added to the multi before the first `curl_multi_exec`, so the
requests start together. The report then prints the start and finish offset of
each one and states whether the whole batch was in flight at the same moment:

```
overlap  latest start 0.001s, earliest finish 0.337s -> all in flight together: YES
```

A run that reported a clean sweep while the requests were actually serialised
would be worse than no run at all, because it would look like evidence. A shell
loop with an ampersand does not produce this: process startup dominates, the
requests land tens of milliseconds apart, and a lock race decided in under a
millisecond is never reached.

## Preparing a cell

Two settings on the container are prerequisites, and both are reversible. They
are deliberately not left in place, so a cell is handed on the way it was found.

```bash
CELL=docker-ps91-1

# 1. Enough PHP workers for the requests to be concurrent AT THE SERVER.
#    The stock pool is pm.max_children = 5, so a 20-way batch would queue in
#    fours and the lock race would mostly be decided by the queue.
docker exec -u root $CELL sh -c "
  cp /usr/local/etc/php-fpm.conf /usr/local/etc/php-fpm.conf.nhpbak
  sed -i 's/^pm.max_children = 5/pm.max_children = 40/; s/^pm.start_servers = 2/pm.start_servers = 24/;
          s/^pm.max_spare_servers = 3/pm.max_spare_servers = 40/; s/^pm.min_spare_servers = 1/pm.min_spare_servers = 12/' \
      /usr/local/etc/php-fpm.conf
  kill -USR2 \$(pgrep -o php-fpm)"

# 2. The harness itself.
bash tests/docker/sync.sh $CELL
docker exec -u root $CELL sh -c "mkdir -p /tmp/nhp_replay/payments && chmod -R 777 /tmp/nhp_replay"
docker cp tests/replay/apistub.php $CELL:/tmp/nhp_replay/apistub.php
docker cp tests/replay/stage.php   $CELL:/tmp/nhp_replay/stage.php
docker cp tests/replay/stage.php   $CELL:/var/www/html/nhp_replay_stage.php   # only for the redirect race
docker exec -u root $CELL chown www-data:www-data /var/www/html/nhp_replay_stage.php /tmp/nhp_replay/stage.php

# The API stub. Workers matter: a single-threaded stub would serialise the
# re-verification calls and decide the lock race before the lock ever saw it.
docker exec -d -u www-data $CELL sh -c \
  "PHP_CLI_SERVER_WORKERS=16 php -S 127.0.0.1:9098 /tmp/nhp_replay/apistub.php > /tmp/nhp_replay/stub.out 2>&1"

docker exec $CELL php /tmp/nhp_replay/stage.php prepare http://127.0.0.1:9098
```

`prepare` restricts two catalogue products to disjoint carriers, which is what
makes one cart produce SEVERAL orders under one reference. Every scenario runs
on that shape on purpose. A single-order cart would leave the per-order credit
loop, the reconciliation tolerance and the paired ledger key untested, and those
are the parts a mistake in costs money.

Run `stage.php config` before every scenario. It reads the credentials back
through a CLEARED cache, because a value read in the request that wrote it is
the value that was offered rather than the value that was stored. A scenario
fired against a secret the shop no longer holds answers `signature_mismatch`
and reads exactly like a finding.

Undo with `stage.php cleanup`, then restore `php-fpm.conf.nhpbak` and remove
`/var/www/html/nhp_replay_stage.php`.

## The scenarios, and what each one proves

### 1. One envelope id fired 20 times concurrently

```bash
php tests/replay/replay.php --url="$WEBHOOK" --secret="$SECRET" \
  --event=payment.confirmed --payment-id="$PAYMENT" \
  --delivery-id=dlv_same_envelope --copies=20
```

**Proves:** exactly one credit lands. Twenty requests pass the pre-lock
duplicate READ together, because none of them has written a delivery row yet,
and all twenty then queue on the payment-scoped advisory lock. The winner
credits and writes the delivery row. The other nineteen acquire the lock in
turn, re-read inside it, and answer `duplicate`.

**Watch:** the credit ledger must hold exactly one row per order and the
`order_payment` table exactly one row per order, each carrying THAT order's own
total rather than the cart quote. The delivery table must hold exactly one row.

**Would fail if:** the duplicate check ran only before the lock, or the lock
were scoped per order rather than per payment - two deliveries would then take
different siblings' locks, each believe it was alone, and both walk the whole
set.

### 2. `payment.confirmed` and `payment.overpaid` for one payment, concurrently

```bash
php tests/replay/replay.php --url="$WEBHOOK" --secret="$SECRET" \
  --body=confirmed.json --body=overpaid.json --copies=5
```

The one worth the most attention. Both events are settle-class, they carry
DIFFERENT envelope ids, so delivery deduplication does not stop the second, and
`payment.overpaid` reports `data.status` as `confirmed`.

**Proves:** exactly one credit. Only the in-lock re-read of the applied stamp
stops the second event, and the winner is whichever event reaches the lock first
- which is the point, because both are legitimate.

**Watch:** two delivery rows, both events recorded, but one credit. The overpaid
arm must credit the QUOTE and not the amount that arrived. The surplus stays in
the merchant's own wallet and never becomes store credit.

**Would fail if:** the handler routed on `data.status` instead of on the
envelope `event`, which fires the credit path twice for one overpaid order.
Three of the eleven surveyed PrestaShop crypto modules ship exactly that.

### 3. A delivery replayed after rotating the secret

```bash
# stale secret only
php tests/replay/replay.php --url="$WEBHOOK" --secret="$OLD" ...
# the rotation window: old candidate FIRST, new one second
php tests/replay/replay.php --url="$WEBHOOK" --secret="$OLD" --rotate-with="$NEW" ...
```

**Proves two things.** A signature made with a superseded secret is refused with
**500**, which our dispatcher RETRIES, and not with 401, which it terminalizes
on the first attempt. A mistyped or half-rotated secret is overwhelmingly more
likely than a forgery, a forger granted nine pointless retries costs nothing,
and a merchant losing a confirmed payment during setup costs real money. And a
header carrying several `v1` candidates is accepted when ANY of them matches,
including when the stale one comes first - a parser that stops at the first
candidate rejects every delivery for the whole rotation window.

**Watch:** the refusal must record NOTHING. No delivery row, no ledger row, no
state change. A delivery row written here would have the retry dismissed as a
duplicate and the payment discarded.

### 4. Two concurrent redirect requests for one cart

```bash
curl -s -c jar.txt "http://localhost:8091/nhp_replay_stage.php?mode=cart"
COOKIE=$(awk 'NF==7 {print $6"="$7}' jar.txt | tail -1)
php tests/replay/replay.php --url="$REDIRECT" --unsigned --method=POST \
  --content-type='application/x-www-form-urlencoded' \
  --extra-header="Cookie: $COOKIE" --copies=4
```

The redirect controller resolves the cart from the buyer's session, so the
scenario needs a real one. `stage.php?mode=cart` served over HTTP builds a cart
and writes the front-office cookie through core's own login path, because
writing that cookie IS sending a `Set-Cookie` header and only a request can do
that.

**Proves:** exactly one payment minted and one order set created. The loser
waits on the CART-scoped lock and then takes the reuse path, so it is handed the
same hosted checkout rather than minting a second one. It never proceeds
unlocked.

**Watch:** all responses are 302 to the SAME address, the stub logs exactly one
`MINTED` line, our payment table holds one row for the cart with
`mint_attempts = 1`, and the orders all share one reference.

**Would fail if:** the lock were skipped on a `NULL` result, or the mint counter
were derived from stored rows rather than from attempts. One cart with two
payable addresses is a buyer who can send real money twice.

### 5. A settle whose lock cannot be acquired

```bash
# hold the lock from a second connection
docker exec -d docker-db-1 sh -c "mariadb -uroot -pnhproot ps91 \
  -e \"SELECT GET_LOCK('nhp.ps91.pay.$PAYMENT', 5); SELECT SLEEP(40);\""
php tests/replay/replay.php --url="$WEBHOOK" --secret="$SECRET" ... --timeout=40
```

**Proves:** the handler waits its full ten seconds, then answers **503** with
`lock_unavailable` and records NOTHING - and the SAME envelope id delivered
again after the lock frees still settles.

That second half is the whole point. A 503 is only a correct answer if the
delivery it refused can still succeed, so the scenario is not finished until the
redelivery has been shown to credit.

**Watch:** while the lock is held, `applied_at` stays null, both orders stay in
the awaiting state with `total_paid_real` at zero, and the delivery, ledger and
payment tables are all untouched.

### 6. A settle that throws AFTER `addOrderPayment` commits

Injected through configuration rather than through a code edit: the paid state
id the settle object is built with is set to zero, so the ledger row is written,
the money is recorded, and the state move that follows it refuses. That is a
genuine failure BETWEEN the two irreversible calls, which is the shape this
scenario needs.

```bash
docker exec docker-db-1 mariadb -uroot -pnhproot ps91 \
  -e "UPDATE ps_configuration SET value='0' WHERE name='PS_OS_PAYMENT' AND id_shop IS NULL;"
```

**Proves:** the response is **200** with a loud message naming what happened,
never 503. A 503 would have the platform redeliver, and the next attempt would
re-run the credit path. A payment that was never credited leaves an order
visibly unpaid, which a merchant can recover from. A payment credited twice
ships goods, which nobody can.

The outer handler branches on the settle object's armed FLAG, not on a list of
wrapped statements. Three consecutive fix passes on the sibling WHMCS plugin
each guarded the statements after the credit one at a time, and each time one
was missed.

**Watch:** the merchant alert is raised (`post_credit_failure` on the shop row
and a severity-3 log entry), the credited order carries its payment row, the
sibling is untouched, and NO delivery row is written.

**Then deliver the next settle-class event**, which is what a real payment does
anyway. It must credit the sibling that was missed, must NOT credit the first
order again, and must finish moving the first order into the paid state. This
second half is what makes the 200 safe rather than merely quiet, and it is where
this scenario found a real defect - see below.

### 7. A delivery arriving while the query cache is warm

Needs the cache genuinely enabled, not simulated. PrestaShop 9.1.4 ships no
filesystem cache backend, so the cell needs APCu:

```bash
docker exec -u root $CELL sh -c "apk add --no-cache autoconf gcc make libc-dev && pecl install apcu"
docker exec -u root $CELL sh -c "printf 'apc.enabled=1\napc.enable_cli=1\napc.shm_size=64M\n' \
  > /usr/local/etc/php/conf.d/zz-apcu-nhp.ini && kill -USR2 \$(pgrep -o php-fpm)"
docker exec -u root $CELL sh -c "
  cp /var/www/html/app/config/parameters.php /var/www/html/app/config/parameters.php.nhpbak
  sed -i \"s/'ps_caching' => 'CacheMemcache'/'ps_caching' => 'CacheApc'/;
          s/'ps_cache_enable' => false/'ps_cache_enable' => true/\" /var/www/html/app/config/parameters.php
  rm -rf /var/www/html/var/cache/*"
```

Three measurements, in order.

**`stage.php cachedemo`** shows that an ordinary cached read of a TABLE is
evicted by the write that changes it. PrestaShop parses the table names out of a
statement and deletes the cached entries touching them. So a stale payment row
is not the hazard.

**`stage.php lockcache warm` then `lockcache probe`** shows the hazard that IS
real. An advisory-lock statement names no table, so nothing can ever evict it.
Warm the cache with a granted lock in one request, release the lock, let a
foreign session take it, then ask again from another request:

```
read_with_cache: 1        <- the cache says the lock is ours
read_without_cache: 0     <- the server says another session holds it
cache_would_have_granted_a_held_lock: true
```

That is two processes both believing they hold one lock, across requests,
through shared memory. It is the entire reason the lock helper passes
`$use_cache = false`, and it is the one cached read in this module that could
never be repaired by an eviction.

**Then re-run scenarios 1 and 2 with the cache on.** Both must behave exactly as
they did with it off: one credit, one ledger row per order, fresh in-lock
re-reads.

## What this found

Scenario 6 found a real defect, in the recovery half rather than in the 200.

An attempt that died between recording the money and moving the order left that
order carrying a full payment while still sitting in the awaiting state. The
retry then skipped the whole order on the credit-ledger key alone - correctly
refusing to pay twice, but also skipping the state move that had never happened.
The applied stamp was taken at the end of the same method, so no later event
revisited it, and the order stayed half done permanently: the paid-state hook
never fired, so every accounting and fulfilment integration on the shop missed
it, and the buyer was never told.

The fix decides the credit and the state move separately. The ledger key still
refuses the second credit, and the state move is skipped only when the order is
already in the paid state. The in-flight flag is armed once per order, from
whether ANY irreversible call is about to run, so a third one added between them
stays covered.

Reproduced and re-verified on both majors: PrestaShop 9.1.4 on PHP 8.5 and
PrestaShop 8.2.7 on PHP 8.1.

## What this still does not cover

Multistore. Every scenario runs in a single-shop cell, so the shop-context
switch the webhook performs before any configuration read is exercised only for
shop one.

Third-party modules. Anything hooked on `actionValidateOrderBefore`,
`actionPresentPaymentOptions` or the order-status hooks can affect these paths,
and that surface is unbounded by definition.

The real wire contract. Every body here is one we wrote, so it reproduces our
own understanding faithfully, including anywhere that understanding is wrong.
Only Layer 3 against a real test key can settle that.
