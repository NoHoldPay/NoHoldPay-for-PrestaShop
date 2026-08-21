# Phase 2 integration: install, schema, states, config page

Cells:
  prestashop/prestashop-flashlight:9.1.4-8.5-nginx  (PrestaShop 9.1.4, PHP 8.5.0)
  prestashop/prestashop-flashlight:8.2.7-8.1-nginx  (PrestaShop 8.2.7, PHP 8.1.33)
  prestashop/prestashop-flashlight:8.0.5-7.2-nginx  (PrestaShop 8.0.5, PHP 7.2.34)
Database: MariaDB 11.4.12, prefix ps_, innodb_default_row_format=dynamic
Recorded: 2026-08-13

Everything below was executed against a running shop. Nothing here is reasoned.

## Install, uninstall, reinstall

| Cell | virgin install | uninstall | reinstall | reinstall over ORPHANED states |
|---|---|---|---|---|
| 9.1.4 | ok, 4 states, 6 tables | ok, states and tables KEPT | ok, 4 states | ok, 4 states, same ids re-adopted |
| 8.2.7 | ok, 4 states, 6 tables | ok, states and tables KEPT | ok, 4 states | ok, 4 states, same ids re-adopted |
| 8.0.5 | ok, 4 states, 6 tables | ok, states and tables KEPT | ok, 4 states | ok, 4 states, same ids re-adopted |

"Orphaned" means the four `NOHOLDPAY_OS_*` Configuration rows were deleted while
the four `order_state` rows survived. That is the case the guarded creation path
exists for, and it is the one a naive `Configuration`-only guard fails: it finds
no stored id, creates a second set, and the shop ends up with eight states
sharing four names. The name lookup scoped to `module_name` re-adopts instead,
which is why the ids after the repair are the ORIGINAL ids and not four new ones.

Five consecutive uninstall/reinstall cycles on 9.1.4 produced 4 states every time.

## The authorization-role trap (core behaviour, not ours)

`Module::install()` seeds four RBAC rows with a bare
`INSERT INTO ps_authorization_role (slug) VALUES (...)` and no duplicate
handling. If those rows survive without the `module` row - a module directory
deleted instead of uninstalled, or a half-finished install - the next install
throws:

```
PrestaShopException | SQLSTATE[23000]: Integrity constraint violation:
1062 Duplicate entry 'ROLE_MOD_MODULE_NOHOLDPAY_CREATE' for key 'slug'
  classes/module/Module.php:468  (ModuleCore->install)
  classes/PaymentModule.php:44   (PaymentModuleCore->install)
```

Measured, 4/4 trials on 8.2.7: install with orphaned roles FAILS, and the
module's own rollback then removes the roles, so the immediately following
install SUCCEEDS. The module fails safely. What it did NOT do before this probe
was say why: the catch discarded the exception while the merchant message sent
them to a log nothing had been written to. Recovering the message above needed
container instrumentation, which a merchant cannot do. Fixed by logging the
exception class, message and location before swallowing it.

A normal uninstall removes the role rows, so the ordinary cycle never hits this.

## Schema::isCurrent() against information_schema

Manifest: 14 indexes across 6 tables. Baseline on all three cells: `ok=true`,
everything empty. Each failure below was INDUCED and then repaired.

| Induced fault | Reported |
|---|---|
| `DROP INDEX uniq_nhp_payment_id` | `missing_indexes: ps_noholdpay_payment.uniq_nhp_payment_id` and a repair statement |
| same index recreated NON-unique | `wrong_uniqueness: ... expected unique got non-unique`, no repair offered |
| same index recreated with columns swapped | `wrong_columns: ... expected id_shop,order_id got order_id,id_shop`, no repair offered |
| `DROP TABLE ps_noholdpay_state` | `missing_tables: ps_noholdpay_state`, index lines for it suppressed |

Withholding a repair statement for the last three is correct: a wrong or widened
unique index may be the only thing standing between two rows that would now
collide, and adding one needs a drop first. The emitted repair statement for the
missing-index case was executed verbatim and restored `ok=true`.

## The credit ledger key

```
CREATE TABLE `ps_noholdpay_credit` (
  `transaction_id` varchar(185) NOT NULL,
  `id_order` int(10) unsigned NOT NULL,
  ...
  PRIMARY KEY (`transaction_id`,`id_order`),
```

Behaviour, executed:

```
INSERT (tx, order 101)  -> 1 row
INSERT (tx, order 102)  -> 1 row          same transaction id, different order
INSERT (tx, order 101)  -> ERROR 1062 Duplicate entry '...-101' for key 'PRIMARY'
rows after the refusal  -> 2, amounts unchanged (no silent overwrite)
```

That is the multi-order settle case. A single-column key would admit one of the
N rows and kill the second order's insert with the credit flag already armed.

## The 767-byte index rule, measured

An earlier revision of the plan, and the module and test comments derived from
it, claimed the composite key at `VARCHAR(191)` would total 768 bytes and fail.
That is FALSE. Measured here under an explicit `ROW_FORMAT=COMPACT`:

| Index | Bytes | Result |
|---|---|---|
| `(VARCHAR(191), INT UNSIGNED)` | 764 + 4 | created |
| `(VARCHAR(191), VARCHAR(191))` | 764 + 764 | created |
| `VARCHAR(192)` alone | 768 in one column | refused, `ERROR 1709 Index column size too large. The maximum column size is 767 bytes` |
| `VARCHAR(191)` alone | 764 in one column | created |

The cap is PER INDEXED COLUMN. The error message says so. `transaction_id` stays
at 185 for headroom over the 40-character id the platform issues, not because an
index limit forces it. Comments and test assertions carrying the false rule were
corrected.

## Silent truncation

`sql_mode` as the application connects: `''` (empty), confirmed by querying
`@@SESSION.sql_mode` through `Db::getInstance()`. A 186-character value written
into `VARCHAR(185)` stored 185 characters with no error. Length must be checked
before the insert, which `NoHoldPayStore` does.

## Configuration page

Fetched over HTTP with a real authenticated admin session on 9.1.4 with
`_PS_MODE_DEV_` on and `display_errors` on.

- render: HTTP 200, 14 self-check rows, settings form present, no error banner
- save: HTTP 200, "Settings updated.", values persisted, page re-renders whole
- notices: zero raw `Notice`/`Warning`/`Deprecated`/`Undefined *` markers
- logs: zero NoHoldPay rows in `ps_log`, zero `noholdpay` lines in the app log
  beyond one routine Symfony route match

### The detector had to be fixed before this claim meant anything

Grepping the HTML for the word `Warning` is a BLIND detector on this stack, and
a negative control proved it. A deliberate undefined-variable read was injected
into `renderSelfCheckPanel()`; the grep found nothing and would have reported
"zero notices" on a page that was visibly broken.

What actually happens: PrestaShop 9 runs the framework error handler, which
promotes a PHP warning to an `ErrorException`. `ErrorException` is a
`\Throwable`, so it is caught by the module's own render guard, the panel is
replaced by a short banner, and no warning text ever reaches the response.

The honest detector is therefore structural, and is what the numbers above use:
the self-check row count, the presence of the settings form, the absence of a
module error banner, and an empty `ps_log`. With the fault injected: 0 rows,
banner present. With it removed: 14 rows, no banner.

### Both render fallbacks pointed at an empty log

Exposed by the same negative control. The self-check and settings-form guards
each told the merchant "Check the shop error log" and neither wrote anything, so
the log named in the message was empty - the same defect the install path had.
Fixed. With the fault injected, `ps_log` now carries:

```
The NoHoldPay self-check panel could not be built
  exception=ErrorException
  reason="Warning: Undefined variable $undefinedOnPurpose"
  where=noholdpay.php:1350
```

Severity is recorded as 2 rather than 3 on purpose: the logger downgrades
severity 3 and above unless an escalation gate allows it, because core mails the
merchant on 3 and above and an unbounded mail flood is the failure that policy
exists to prevent.

## Self-check panel, each cause induced

Nine causes induced one at a time, each restored before the next.

| Induced | Named |
|---|---|
| API key removed | API key, FAIL, names the consequence and where to paste one |
| webhook secret removed | Webhook secret, FAIL, explains the method is withheld rather than take uncreditable money |
| `hook_module` row deleted | Checkout hook, FAIL, names `paymentOptions` |
| `ps_hook.active = 0` | Checkout hook, FAIL, same row, and mentions the cache |
| minimum total above the cart | Minimum order total, WARN, quotes the threshold |
| `module_shop` row removed | Module enabled AND Enabled for this shop, both FAIL |
| every `module_currency` row removed | Currencies in Payment Preferences, FAIL |
| unique index dropped | Database structure, FAIL, names the exact index |
| one state id unresolvable | NoHoldPay order states, FAIL, names the exact key |
| cancelled status set to a stock-stranding one | Cancelled and failed statuses, FAIL, names the chosen status |

None of these produced a generic failure.

Note on the lever: setting `ps_module.active = 0` does NOT disable a module.
Core derives "active" from the presence of a `module_shop` row
(`Module.php:333`), and `Module::disable()` deletes that row first and only then
sets `active = 0` as bookkeeping. The self-check reads the same sources core
does, so it correctly ignored the bookkeeping column and correctly reported the
real thing once the association was removed.

## Sanitizer regression

Group named exactly `A<B & "C"` saved through `NoHoldPayStore::saveGroup()` and
read back in a SEPARATE PHP process, on all three cells:

```
module table  : 'A<B & "C"'  9 bytes  hex 413c42202620224322  BYTE-IDENTICAL
description   : 'desc A<B & "C"'                              BYTE-IDENTICAL
```

Control, same value through `Configuration::updateValue` in the same request:

```
same-request read     : 'A<B & "C"'   <- the lie, the write seeds the read cache
separate-process read : 'A'           1 byte, severed exactly at the '<'
```

Identical on 9.1.4, 8.2.7 and 8.0.5. This is why structured data lives in
module-owned tables written with `pSQL($v, true)` and `Configuration::` holds
only scalars whose alphabet is a proven fixed point.

## Suite

2306 assertions, all passing, in six configurations: PHP 7.2.34, 8.1.33 and
8.5.0, each plain and each with `bccomp`, `bcadd`, `mb_strcut`, `mb_substr` and
`mb_strlen` disabled. 19 static gates, zero failures, zero warnings. Every
module file lints clean under `error_reporting=E_ALL` on all three PHP versions.
