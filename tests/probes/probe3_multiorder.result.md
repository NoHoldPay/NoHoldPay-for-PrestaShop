# Phase 0, probe 3: one cart, several orders, one reference

Cells:
  prestashop/prestashop-flashlight:9.1.4-8.5-nginx  (PrestaShop 9.1.4, PHP 8.5.0)  database ps91
  prestashop/prestashop-flashlight:8.2.7-8.1-nginx  (PrestaShop 8.2.7, PHP 8.1.33) database ps82
Database: MariaDB 11.4, prefix ps_, demo catalogue as shipped
Script: tests/probes/probe3_multiorder.php
Recorded: 2026-08-17

Everything below was executed against a running shop. Nothing here is reasoned.

## Verdict

Confirmed, and identical on both majors. One cart with two carriers produces
TWO orders sharing ONE reference. Each carries its own `total_paid`, which is a
per-package figure and is not the cart total. `ps_order_payment` has no
`id_order` column at all, so a payment is keyed on the reference and every
sibling reports it.

Two things the probe found that change how the settle loop has to be written
are in "What this settles" at the bottom.

## How the split was forced

Not multishipping, and not warehouses. `Cart::getPackageList()` groups products
by the SET of carriers each one can travel with, and merges any two groups that
share a carrier. Two products with no carrier in common therefore cannot end up
in the same package, and that is the cheapest lever the demo data offers.

The demo catalogue supports it directly. Both mugs reach both active carriers
out of the box:

```
baseline_carriers_a=1,2      product 6, Mug The best is yet to come, 11.90
baseline_carriers_b=1,2      product 7, Mug The adventure begins,    11.90
baseline_packages=1 address_groups, 1 packages in the first group
carrier=1 reference=1 name="Click and collect"    free
carrier=2 reference=2 name="My carrier"           7.00
```

Restricting product 6 to carrier reference 1 and product 7 to carrier reference
2 through `ps_product_carrier` makes the lists disjoint, and the same cart then
splits:

```
carriers_a=1
carriers_b=2
package address=2 index=0 carriers=1 products=6
package address=2 index=1 carriers=2 products=7
package_count=2
```

`ps_product_carrier` keys on the carrier REFERENCE, not the carrier id. A
carrier edited in the back office is soft-deleted and re-inserted with a new id
and the same reference, which is why the restriction survives an edit.

## The order set, PrestaShop 9.1.4

`validateOrder(cart, 19, 0, ...)` where 19 is the module's awaiting state,
`logable=0 paid=0`, with `amount_paid = 0`.

```
cart_total_raw=30.8000000000
cart_total_quoted=30.800000 precision=2
awaiting_state=19 logable=0 paid=0
currentOrder=26
currentOrderReference='DNDIDHXSS'

-- ps_orders for reference DNDIDHXSS
id_order=25 id_cart=21 reference=DNDIDHXSS total_paid=11.900000 total_paid_real=0.000000 current_state=19 id_currency=1 id_carrier=1 valid=0
id_order=26 id_cart=21 reference=DNDIDHXSS total_paid=18.900000 total_paid_real=0.000000 current_state=19 id_currency=1 id_carrier=2 valid=0
order_row_count=2

-- ps_order_payment for reference DNDIDHXSS
order_payment_row_count=0
order_payment_has_id_order_column=NO
```

`order_payment_has_id_order_column=NO` is a `SHOW COLUMNS ... LIKE 'id_order'`
against the live table. The column does not exist. There is no per-order key to
scope a payment by, which is the whole reason the module's credit ledger has to
carry its own.

## The order set, PrestaShop 8.2.7

Same shape, same counts, different ids.

```
awaiting_state=14 logable=0 paid=0
currentOrder=14
currentOrderReference='YAXYGOLSN'

id_order=13 id_cart=13 reference=YAXYGOLSN total_paid=11.900000 total_paid_real=0.000000 current_state=14 id_currency=1 id_carrier=1 valid=0
id_order=14 id_cart=13 reference=YAXYGOLSN total_paid=18.900000 total_paid_real=0.000000 current_state=14 id_currency=1 id_carrier=2 valid=0
order_row_count=2
order_payment_has_id_order_column=NO
```

`valid=0` on every row on both majors, which is the non-logable awaiting state
doing what it is there for.

## currentOrder and currentOrderReference

```
currentOrder            = 26      the LAST order of the set, on its own
currentOrderReference   = the reference shared by all of them
```

`PaymentModule` assigns the reference once before the package loop and assigns
`currentOrder` once after it, from whichever order the loop left in scope. Any
code that reads `currentOrder` and stops has silently dropped order 25. The
reference is the only handle that names the whole set.

## Order::getByReference() versus filtering on id_cart

With one cart in play the two agree:

```
getByReference=25,26 count=2
filtered_on_id_cart=25,26 count=2
```

They stop agreeing the moment two carts share a reference. `validateOrder`
takes the reference to use as its last argument, so a second cart was pushed
onto the first cart's reference deliberately:

```
stranger_cart=22 stranger_order=27
getByReference=25,26,27 count=3
filtered_on_id_cart=25,26 count=2
```

Identical on 8.2.7 (`13,14,15` versus `13,14`).

So the filter is load-bearing and not tidiness. Without it the settle set picks
up an order belonging to a different cart, and the non-settle arms would move
that order's state and restore its stock. Core generates references with a
uniqueness loop, but core's own sibling helper scopes to `id_cart` while
`getByReference` does not, and the module is not the only writer of that column.

## sum(total_paid) over the siblings versus one rounding of the cart

On the plain demo cart the two agree exactly, on both majors:

```
  total_paid=11.900000 (order 25)
  total_paid=18.900000 (order 26)
sum_total_paid=30.8
cart_getOrderTotal_BOTH=30.8
cmp=0
within_tolerance(count=2,precision=2)=YES
getOrdersTotalPaid=30.800000
```

That is not the interesting case, and reporting only it would have made the
tolerance look decorative. A percentage cart rule splits unevenly across
packages and the sum goes short by one minor unit:

| Cell | PS_ROUND_TYPE | discount | sum(total_paid) | cart quote | cmp |
|---|---|---|---|---|---|
| 9.1.4 | 2 ROUND_LINE, the default | 33 pct | 22.94 | 22.95 | -1 |
| 9.1.4 | 3 ROUND_TOTAL | 33 pct | 22.94 | 22.95 | -1 |
| 8.2.7 | 2 ROUND_LINE, the default | 33 pct | 22.94 | 22.95 | -1 |
| 8.2.7 | 3 ROUND_TOTAL | 33 pct | 22.94 | 22.95 | -1 |

Per order, in every one of those four cells:

```
id_order=28 total_paid=7.970000  total_discounts_tax_incl=3.930000
id_order=29 total_paid=14.970000 total_discounts_tax_incl=3.930000
```

Each package receives the FULL 3.93 discount figure and each order rounds its
own subtotal, so the parts do not reassemble into the whole. The rounding type
made no difference. The drift is reachable on a stock install with nothing more
exotic than a percentage voucher, so `NoHoldPayMoney::withinTolerance` is doing
real work and exact `cmp === 0` would refuse a legitimate order.

Direction and magnitude, swept across discount percentages on 9.1.4 under the
default ROUND_LINE:

```
 7 pct  sum=29.14  quote=29.13  cmp=+1
13 pct  sum=27.70  quote=27.71  cmp=-1
17 pct  sum=26.76  quote=26.75  cmp=+1
33 pct  sum=22.94  quote=22.95  cmp=-1
37 pct  sum=22.00  quote=21.99  cmp=+1
41 pct  sum=21.04  quote=21.04  cmp= 0
79 pct  sum=12.00  quote=12.00  cmp= 0
```

The drift goes BOTH ways. A one-sided gate that only tolerates a shortfall
would refuse the overshoot cases. Largest magnitude observed on a two-order set
was one minor unit against an allowance of two, so the "one unit per sibling"
rule held with a unit of headroom in every cell measured.

`getOrdersTotalPaid()` is an INSTANCE method that sums `total_paid_tax_incl`
over the same reference AND the same id_cart. It returned 30.800000, the same
quantity the cart total already gives, so reconciling against it adds nothing.
It also reads through `Db::getValue()` with the cache on and cannot be
parameterised from outside.

## The settle question: does crediting one sibling show up on the others?

One `addOrderPayment` on order 25 only:

```
crediting order=25 amount=11.900000 transaction_id=nhp_probe3
addOrderPayment=true

id_order=25 getOrderPayments=1 [4] total_paid=11.900000 total_paid_real=11.900000 getTotalPaid=11.9
id_order=26 getOrderPayments=1 [4] total_paid=18.900000 total_paid_real=0.000000  getTotalPaid=11.9

id_order_payment=4 order_reference=DNDIDHXSS amount=11.900000 transaction_id="nhp_probe3"
```

Split answer, and the split is the finding:

- `getOrderPayments()` on the UNCREDITED order 26 returns 1. It sees order 25's
  payment, because the query is `OrderPayment::getByOrderReference()`.
- `getTotalPaid()` on the uncredited order 26 returns 11.9, the same figure as
  the credited one. It sums the reference's payments, not the order's.
- `total_paid_real` on order 26 is still 0.000000. The money accounting is the
  only thing that stayed per-order.

Then crediting the remaining sibling, which is what the settle loop does, with
the same transaction id on purpose:

```
credited order=26 amount=18.900000 result=true

id_order_payment=4 amount=11.900000 transaction_id="nhp_probe3"
id_order_payment=5 amount=18.900000 transaction_id="nhp_probe3"

id_order=25 total_paid=11.900000 total_paid_real=11.900000 getOrderPayments=2 getTotalPaid=30.8 getOrdersTotalPaid=30.8
id_order=26 total_paid=18.900000 total_paid_real=18.900000 getOrderPayments=2 getTotalPaid=30.8 getOrdersTotalPaid=30.8
```

Byte-identical behaviour on 8.2.7 (`id_order_payment=3,4`).

So the per-order credit loop is CORRECT and REQUIRED, not redundant. Each order
needs its own `addOrderPayment` to get its own `total_paid_real`, and two rows
under one reference with one shared transaction id is the intended end state.

### The sharp case, measured rather than argued

The run above credits the cheaper sibling first, which flatters
`getTotalPaid()`. Crediting the EXPENSIVE sibling first is the case that breaks
it. Same cart, order 9 at 11.90 and order 10 at 18.90, crediting order 10 only:

```
crediting order=10 amount=18.900000
id_order=9  total_paid=11.900000 total_paid_real=0.000000  getTotalPaid=18.9
id_order=10 total_paid=18.900000 total_paid_real=18.900000 getTotalPaid=18.9
```

Order 9 has never been credited, its `total_paid_real` is zero, and
`getTotalPaid() >= total_paid` is TRUE for it. Any "has this order been paid"
test built on `getOrderPayments()` or `getTotalPaid()` answers yes for an order
holding no money. That is a second, independent reason the dedup key has to be
the pair of the transaction id and the order id, on top of the known problem
that core's own reader routes through a cached `executeS` the module cannot
pass `false` into.

### And a reference collision poisons both readers

With the stranger order in play, order 27 belongs to cart 22 and was never
credited, yet:

```
stranger getOrderPayments=2 total_paid=11.900000 total_paid_real=0.000000
  sees id_order_payment=4 amount=11.900000 transaction_id="nhp_probe3"
  sees id_order_payment=5 amount=18.900000 transaction_id="nhp_probe3"
```

It reports both of our payments, 30.80 against a `total_paid` of 11.90.
Identical on 8.2.7.

## What this settles

1. The multi-order case is real, reproducible on both majors, and reachable
   from stock demo data with one row per product in `ps_product_carrier`.
2. `currentOrder` names one order out of N. Persisting the whole set from the
   reference, filtered on `id_cart`, is required.
3. The `id_cart` filter is load-bearing, not defensive padding. Measured, not
   inferred.
4. The sum gate must be a tolerance. Exact equality refuses a stock install
   with a percentage voucher, and the drift is signed, so the tolerance has to
   be two-sided.
5. The credit loop runs per order. Crediting one sibling leaves the others'
   `total_paid_real` at zero.
6. Neither `getOrderPayments()` nor `getTotalPaid()` can serve as the per-order
   "already credited" oracle. Both are reference-wide, both answer yes for an
   uncredited sibling, and under a reference collision both answer yes for an
   order belonging to a stranger's cart. The module's own ledger keyed on the
   pair of transaction id and order id is the only reader that can tell them
   apart.

Nothing measured here contradicts the plan. Points 5, 6 and the two-sided
tolerance are sharper than the plan states them, and the plan's expectation
that ROUND_TOTAL is where the drift lives is too narrow: the default
ROUND_LINE produced the same drift.

## Cell notes that cost time

- PrestaShop 9.1.4 gates the package loop on the `improved_shipment` feature
  flag. It is `0` in `ps_feature_flag` on a stock install, so the multi-package
  branch runs. With the flag on, PS 9 folds every package into ONE order and
  the whole case disappears. PrestaShop 8.2.7 has no such gate and always takes
  the multi-package branch. Any future test of this must assert the flag state
  or it is measuring the wrong branch.
- Installing the module from a bare `config.inc.php` CLI bootstrap FAILS on
  PS 9 with `Call to a member function get() on null` at `Language.php:1542`.
  `Language::updateMultilangTables()` reaches for the Symfony container, which
  only the HTTP front controller and `bin/console` set up. The module's own
  error path caught it and reported honestly. Use
  `php bin/console prestashop:module install noholdpay`, which succeeded on
  both cells.
- `Cart::getOrderTotal()` fatals the same way once a carrier has to be priced
  (`ContainerNotFoundException` from `ContainerFinder`). The probe boots a
  kernel by hand and assigns the `$kernel` global, because that global is what
  `SymfonyContainer::getInstance()` reads. PS 9 has `FrontKernel`, PS 8 has
  `AppKernel`.
- `_PS_MODE_DEV_` is `true` in both images and the shipped `PS_MAIL_METHOD` is
  `1`, PHP `mail()`. A container has no mail transport, and a total mail
  failure routes to `Tools::dieOrLog()`, which dies outright while dev mode is
  on. The probe sets `PS_MAIL_METHOD` to 3 and restores it, so the measurement
  is not ended mid-request by something it is not measuring.
- On PHP 8.5 the cells emit implicit-nullable and `E_STRICT` deprecations from
  bundled third-party modules (`ps_mbo` via guzzle, `psshipping` via an old
  sentry client) on a plain CLI run. They are not ours and the probe filters
  them, but they are a live demonstration of why the module refuses implicitly
  nullable parameters: on the webhook path that output is what makes a
  deliberate 503 arrive as a 200.

## Reproduction

```bash
cd tests/docker
bash up.sh ps91                    # and: bash up.sh ps82
cd ../..
bash tests/docker/sync.sh docker-ps91-1
docker exec docker-ps91-1 sh -c 'cd /var/www/html && php bin/console prestashop:module install noholdpay'
docker cp tests/probes/probe3_multiorder.php docker-ps91-1:/tmp/probe3_multiorder.php

docker exec docker-ps91-1 php /tmp/probe3_multiorder.php prepare
docker exec docker-ps91-1 php /tmp/probe3_multiorder.php run
docker exec docker-ps91-1 php /tmp/probe3_multiorder.php pay          # or: pay last
docker exec docker-ps91-1 php /tmp/probe3_multiorder.php payrest
docker exec docker-ps91-1 php /tmp/probe3_multiorder.php collide
docker exec docker-ps91-1 php /tmp/probe3_multiorder.php tolerance 2 33
docker exec docker-ps91-1 php /tmp/probe3_multiorder.php tolerance 3 33
docker exec docker-ps91-1 php /tmp/probe3_multiorder.php cleanup
```

Each phase is a SEPARATE process on purpose. Carrier availability is memoised
per request under a per-product cache key and the package list is memoised on a
static keyed by cart and address, so measuring a split in the process that
created the restrictions measures the cache and not the shop.

`up.sh` prints two `healthcheck connect failed` lines while MariaDB initialises
on a fresh volume. That is the wait loop working.

## Cleanup

The probe's own `cleanup` mode removes everything it created and restores what
it changed. Verified after the final run on both cells:

```
                orders  order_payment  NHPPROBE3 rules  product_carrier  PS_ROUND_TYPE  PS_MAIL_METHOD
ps91              5           0              0                0                2               1
ps82              5           0              0                0                2               1
stock id_product 6 and 7: 300 and 300 in both cells, the demo values
```

Five orders is the demo data the images ship. No probe row survives.

Orders created and removed during the whole session, for anyone reading the ids
out of a log:

```
ps91  orders 6,7,8,9,10,11..24,25,26,27,28,29,30,31   carts 8,9,11,13..19,21,22,23,24
ps82  orders 6,7,8,9,10,11,12,13,14,15,16,17,18,19    carts 7,8,11,13,14,16,17
```

Two cart rules named NHPPROBE3 per tolerance run were created and deleted with
them. `PS_ROUND_TYPE`, `PS_MAIL_METHOD` and the two stock counters were saved
before the change and written back.

Both cells were rebuilt from the published images at the start of this session,
because the Docker VM had lost every container, image and volume since the
Phase 2 work. Nothing carried over.
