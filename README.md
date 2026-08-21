# NoHoldPay for PrestaShop

A payment module that lets a PrestaShop store accept cryptocurrency through
NoHoldPay. NoHoldPay is non-custodial: the customer pays an address derived from
the merchant's own wallet, so the funds land in the merchant's control and never
in the platform's.

## Status

**All six phases are built. The module installs and takes payments.**

It has been verified running on PrestaShop 9.1.4, 8.2.7 and 8.0.5: it installs,
renders at checkout, creates the order, receives signed webhooks, settles
multi-order carts crediting each order its own total, and reconciles payments
whose webhook deliveries were missed entirely.

| Phase | Scope | State |
|---|---|---|
| 0 | Round-trip the platform assumptions | probes in `tests/probes/` |
| 1 | Pure layer (`noholdpay/lib/`) plus suite and gates | done |
| 2 | Install, schema, order states, configuration page | done |
| 3 | Payment option, redirect, webhook, settlement | done |
| 4 | Reconciler, retention, merchant failure channel | done |
| 5 | Coin groups | done |
| 6 | GDPR, translated state names, upgrades, packaging | done |

Read "What is not verified" below before putting this in front of real money.

## Supported versions

| | Range | Verified against |
|---|---|---|
| PrestaShop | 8.0 - 9.x | 8.0.5, 8.2.7, 9.1.4 |
| PHP | 7.2 - 8.5 | 7.2.34, 8.1.34, 8.5.8 |

One artifact serves both PrestaShop majors, so the source holds to a PHP 7.2
syntax floor and avoids every builtin added after it. PHP 7.2 is not a
theoretical floor: the suite is run against a real 7.2 build, because a 7.3-only
function parses cleanly on a modern PHP and fails only on the merchant's host.

`bcmath` and `mbstring` are both optional. Where either is absent the module
takes its own implementation, and both paths are exercised on every run rather
than one being a decorative fallback.

## Dependencies

None. No composer, no vendor directory, no framework. The pure layer runs with
nothing but PHP, and `tests/checks.sh` fails the build if a `composer.json`,
`composer.lock` or `vendor/` ever appears.

## Running the tests

From the repository root:

```sh
php tests/run.php                                       # the suite
php -d disable_functions=bccomp,bcadd tests/run.php     # the same suite, bcmath-free
bash tests/checks.sh                                    # the static gates
```

The suite is meant to be run both ways every time. A money helper that answers
differently depending on whether the merchant's host has bcmath is the failure
mode the second command exists to catch, and it has caught one.

To narrow a run: `php tests/run.php --filter=Money`.

There is no PHPUnit and no autoloader. A case file returns one closure and
nothing else:

```php
<?php

return function ($t) {
    $t->eq('short label describing the case', $actual, $expected);
    $t->true('...', $condition);
    $t->false('...', $condition);
    $t->null('...', $actual);
};
```

Every assertion is strict. `null == 0`, `'' == 0` and `'0.0' == '0'` are all
true in PHP, and a money helper returning `null` where the caller expected `0`
is precisely the bug this suite exists to catch, so `eq()` compares with `===`
and prints the type and byte length of both sides when it fails. Labels must be
unique within a file; a duplicate is reported as a failure rather than a style
note, because two cases reporting under one name hide a regression in the
second.

## Running against a real shop

`tests/docker/` brings up three PrestaShop cells on one database, deliberately
on different PHP versions, so the supported range is exercised rather than
assumed:

```sh
docker compose -f tests/docker/docker-compose.yml up -d db ps91
bash tests/docker/sync.sh
```

The module is copied in with `docker cp` rather than bind-mounted. See the
comments in the compose file for why.

## Layout

```
noholdpay/config.xml the cached module properties PrestaShop reads before it
                     instantiates anything, and what makes upgrade/ scripts run
                     on the first page load after an unzip
noholdpay/.htaccess  denies direct HTTP access to the module's own files, in
                     both the Apache 2.2 and the 2.4 syntax
noholdpay/logo.png   32x32 mark for the payment module list. A placeholder
noholdpay/LICENSE.md Academic Free License 3.0, in full
noholdpay/index.php  the conventional redirect stub, one per directory
noholdpay/noholdpay.php
                     the module class: install and uninstall, the hooks, the
                     configuration page and its AJAX actions
noholdpay/lib/       one class per file. The money, routing and policy classes
                     hold no PrestaShop and no network at all, which is what
                     lets them be exercised without a shop. The rest name it
                     openly, and Store.php is the only file that issues SQL
  Money.php          decimal comparison and addition, string-only, bcmath optional
  Webhook.php        inbound signature verification and the failure vocabulary
  Events.php         event to action routing, and payload scalar reads
  Verify.php         independent re-verification before any money is recorded
  Credit.php         how much may be credited, as a state machine
  Url.php            success and cancel URL policy, and buyer IP selection
  Checkout.php       every decision the redirect path makes
  Groups.php         coin groups, one checkout method per group
  Surfaces.php       the rules behind the four surfaces a person actually sees
  Gdpr.php           what is exported, and what erasure means for a payment row
  Api.php            merchant API client, raw cURL, never throws
  Store.php          every database statement this module issues, and nothing else
  Schema.php         the tables it owns, and the recorded structure version
  Settings.php       configuration storage policy and the page token
  States.php         the four order states, their names per language, and the
                     only two states an abandoned order may be moved into
  Settle.php         the irreversible sequence that records money against orders
  Reconcile.php      the safety net under the platform's delivery ladder
  SelfCheck.php      the configuration page checks
  Probe.php          what the Test-webhook-URL button learned
  Failures.php       the merchant-visible failure banner
  Log.php            logging, with the credentials scrubbed out
noholdpay/controllers/front/
                     redirect.php mints the payment, webhook.php receives the
                     platform's deliveries, confirm.php lands the buyer
noholdpay/views/     back office and front office templates, CSS, JS, and the
                     order state icons
noholdpay/mails/en/  the two order status mails, each as an html and a text
                     pair. Every basename is prefixed, because core resolves a
                     status mail by basename across every module's mails
                     directory and takes the first match
noholdpay/upgrade/   upgrade-x.y.z.php, run by core on the first back office
                     page load after an unzip raises the shipped version
tests/run.php        the runner
tests/bootstrap.php  defines the few PrestaShop constants the pure layer may see
tests/cases/         one file per class
tests/checks.sh      the static gates, which report their own count when run
tests/tools/         stubs.sh, which regenerates the index.php stubs
tests/probes/        Phase 0 findings, kept as evidence
tests/docker/        local PrestaShop cells
```

## Packaging

The index.php stubs are generated, not written by hand:

```sh
bash tests/tools/stubs.sh            # write every stub from one template
bash tests/tools/stubs.sh --check    # report drift, write nothing
```

Every copy is byte-identical, the script is idempotent, and `tests/checks.sh`
runs the check mode as a gate. The failure that guards against is not a wrong
stub. It is a directory added months from now that ships without one, which
nothing else in the build would notice.

`noholdpay/logo.png` is a placeholder. It is a generated 32x32 mark, a plain
letter on a solid background, and it carries no brand design at all. It is here
so the payment module list has a valid image rather than a broken one, and it
should be replaced before any public release.

## Build status

Every run is made with `error_reporting=E_ALL` and `display_errors=1`, and a run
counts only if it emits no diagnostic at all. On this module's webhook path a
single notice sends headers, and once headers are sent `http_response_code()` is
a silent no-op that turns a deliberate 503 into a 200. The platform reads 200 as
delivered, so that one notice discards a confirmed payment with no retry.

The suite runs twice per PHP version, once normally and once with `bccomp`,
`bcadd` and `mb_strcut` disabled, because the pure-string fallbacks those absences
select are live money-path code rather than a decorative safety net.

The 7.2 and 8.1 runs are done in containers. 7.2 is the declared syntax floor and
is executed rather than asserted, since the banned newer builtins parse cleanly on
7.2 and fatal only at runtime.

## What is not verified

Stated plainly, because these are the two things a reader has to be told and no
test can catch a README that quietly omits them.

**The real platform wire contract has never been exercised.** No NoHoldPay
`pk_test_` API key existed in the build environment, so no real payment was ever
completed against the live platform. Everything was driven against a local stub
the module reaches over its own cURL layer: real carts, real orders, real advisory
locks, real stock movement, and webhook deliveries signed by hand with the
configured secret so the signature path is genuinely exercised rather than
bypassed. What remains unobserved is the platform's own behaviour - the exact
header it sends, a genuine multi-secret rotation, `fiat_amount` really being absent
on the events the spec says omit it, and whether our 5xx answers really are retried
while our 401s really do terminalize. Settling it needs a `pk_test_` key and a
public tunnel to a shop.

**Multistore is designed for but only single-shop tested.** Every query is
shop-scoped and the webhook sets the shop context from its own row before reading
any configuration, but no multi-shop installation was ever stood up.

**Third-party module interaction is unbounded by definition.** Any module hooking
the dispatcher, the front-controller init, `actionPresentPaymentOptions` or
`actionValidateOrderBefore` can affect this one. The payment-option hook is wrapped
so a throw cannot take down the checkout step for other payment modules, and the
redirect controller re-resolves the coin group from the database rather than
trusting the posted value, but this cannot be tested in general.

**One-page-checkout modules got a smoke test only**, including the one bundled
with PrestaShop 9.2.

## Licence

Academic Free License 3.0. The full text is in `noholdpay/LICENSE.md`.

AFL-3.0 is what the PrestaShop core uses for its own modules and it is on the
PrestaShop Addons list of accepted licences. The GNU General Public License is
deliberately not used. It is absent from that list, and its copyleft terms are
incompatible with the Open Software License 3.0 that the PrestaShop core is
distributed under. The sibling NoHoldPay modules for other platforms are
separate repositories, so their licence choices do not carry over here.
