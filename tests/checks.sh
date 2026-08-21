#!/usr/bin/env bash
#
# Static gates for the NoHoldPay PrestaShop module.
#
# Every gate here exists because the failure it catches is invisible to the PHP
# parser on the machine we develop on. The module declares a PHP 7.2 syntax
# floor and is tested on 8.5, so a 7.3-only builtin parses cleanly here and
# fatals only on a merchant's 7.2 host; an implicitly-nullable parameter is
# legal here and emits a deprecation on 8.4+ that sends headers before
# PrestaShop opens its output buffer, after which every deliberate 503 in the
# webhook degrades to a 200 and a confirmed payment is discarded with no retry.
#
# Adding a gate: write one function that prints its findings through fail_lines
# or warn_lines, then add its name to GATES.
#
# Usage: bash tests/checks.sh
#
# Author    NoHoldPay
# Copyright NoHoldPay
# License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0

set -eu

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

FAILURES=0
WARNINGS=0
TAB="$(printf '\t')"

# Files exempt from the direct-access guard, by basename.
#
# index.php is the one entry and it is deliberate rather than convenient.
# PrestaShop's conventional directory stub carries a redirect to the parent
# instead of the guard, because it is the one file in the module that is meant
# to be requested directly. Answering it with the guard's empty body would lose
# the redirect and protect nothing that the module .htaccess does not already
# cover. Every copy is generated from one template by tests/tools/stubs.sh and
# gate_index_stubs below re-checks them, so this exemption cannot be used to
# smuggle real logic into a file called index.php.
GUARD_EXEMPT_BASENAMES="index.php"

# ---------------------------------------------------------------------------
# Reporting
# ---------------------------------------------------------------------------

# fail_lines <label> <findings>
fail_lines() {
    local label="$1"
    local findings="$2"
    local count

    if [ -z "$findings" ]; then
        return 0
    fi

    count="$(printf '%s\n' "$findings" | grep -c '' || true)"
    FAILURES=$((FAILURES + count))
    printf 'FAIL  %s (%s)\n' "$label" "$count"
    printf '%s\n' "$findings" | sed 's/^/        /'

    return 0
}

# warn_lines <label> <findings>
warn_lines() {
    local label="$1"
    local findings="$2"
    local count

    if [ -z "$findings" ]; then
        return 0
    fi

    count="$(printf '%s\n' "$findings" | grep -c '' || true)"
    WARNINGS=$((WARNINGS + count))
    printf 'WARN  %s (%s)\n' "$label" "$count"
    printf '%s\n' "$findings" | sed 's/^/        /'

    return 0
}

# ---------------------------------------------------------------------------
# File sets
# ---------------------------------------------------------------------------

module_php_files() {
    find noholdpay -type f -name '*.php' 2>/dev/null | LC_ALL=C sort
}

all_php_files() {
    find noholdpay tests -type f -name '*.php' 2>/dev/null | LC_ALL=C sort
}

# Everything the ASCII gate reads. The packaging files are in the set for the
# same reason the code is: config.xml reaches the back office through two
# different escaping paths across the supported PrestaShop majors, and LICENSE.md
# carries a licence text whose published form contains one non-ASCII character
# that has to be transcribed rather than pasted.
#
# The mail templates are .html and .txt, and they are in the set because they
# are the one thing this module writes that lands in a stranger's inbox. A mail
# client picks the charset out of the transport headers rather than out of the
# body, so a curly quote in a template renders as a mojibake to whichever
# recipients disagree with it, and nobody who could fix it ever sees the result.
all_source_files() {
    find noholdpay tests -type f \
        \( -name '*.php' -o -name '*.sh' -o -name '*.tpl' -o -name '*.js' -o -name '*.css' \
           -o -name '*.json' -o -name '*.xml' -o -name '*.md' -o -name '*.html' -o -name '*.txt' \
           -o -name '.htaccess' \) \
        2>/dev/null | LC_ALL=C sort
}

# Every shipped file a sentence can be written in.
#
# Wider than the PHP set because the rule this serves is about prose, and the
# module's prose is not all in PHP: the templates and the mail bodies carry
# merchant and buyer copy, and a reference to a document nobody outside this
# repository has is exactly as unhelpful there as it is in a docblock.
#
# noholdpay/ only, deliberately. The suite and this script are not shipped, so a
# note in them can name whatever it likes.
module_text_files() {
    find noholdpay -type f \
        \( -name '*.php' -o -name '*.tpl' -o -name '*.js' -o -name '*.css' \
           -o -name '*.html' -o -name '*.txt' -o -name '*.md' -o -name '*.xml' \
           -o -name '.htaccess' \) \
        2>/dev/null | LC_ALL=C sort
}

# scan <regex> <file-list-producer>
#
# -e is not optional: several patterns here start with a dash, and without it
# grep parses the pattern as an option bundle, fails, and the gate reports
# nothing at all while looking like it passed.
#
# /dev/null is passed so grep always has at least two file arguments: it can
# never fall through to reading stdin on an empty file set, and it always
# prints the filename even when only one file matched.
scan() {
    local re="$1"
    local producer="$2"
    local files

    files="$($producer)"
    if [ -z "$files" ]; then
        return 0
    fi

    printf '%s\n' "$files" | tr '\n' '\0' \
        | xargs -0 grep -HnE -e "$re" /dev/null 2>/dev/null || true

    return 0
}

# ---------------------------------------------------------------------------
# Gates
# ---------------------------------------------------------------------------

gate_php_lint() {
    local f out findings=""

    while IFS= read -r f; do
        [ -n "$f" ] || continue
        if ! out="$(php -l "$f" 2>&1)"; then
            findings="${findings}${f}: $(printf '%s' "$out" | tr '\n' ' ')
"
        fi
    done < <(all_php_files)

    fail_lines "php -l reported a parse error" "$(printf '%s' "$findings")"
}

# Banned because they parse cleanly on 7.2 and fatal only at runtime, so the
# syntax gate never sees them. These are exactly the reflexive way to write a
# header parser and a pk_test_ prefix check.
gate_php73_builtins() {
    local re='(^|[^A-Za-z0-9_])(str_contains|str_starts_with|str_ends_with|array_key_first|array_key_last|array_is_list|is_countable|hrtime)[[:space:]]*\('

    fail_lines "PHP 7.3+ builtin used below the 7.2 floor" "$(scan "$re" all_php_files)"
}

# Functions that still WORK on the whole supported range but raise a deprecation
# on the newest PHP in it. The implicit-nullable gate below catches the ones that
# fire at include time; these fire while a request is being served, on the same
# money path, and the consequence is the same: a diagnostic here answers a
# refusal as a success that the platform never retries.
#
# The cURL close call has had no effect since PHP 8.0 and is deprecated from
# 8.5. A function-local handle is freed by returning on every version from 7.2
# up, so the call buys nothing and costs a notice on every single API request.
#
# Shipped files only. A harness that raises one corrupts its own output, which
# is a nuisance rather than a lost payment, and the suite has to stay free to
# reproduce the condition it is asserting about.
#
# Lines that OPEN with a comment marker are dropped, for the same reason the
# raw-field gate matches on position rather than on the bare word. The one place
# in this module that must never call the cURL close function is also the place
# that explains at length why it does not, and a gate that fails on its own
# reasoning teaches everyone to scroll past it. A trailing comment after real
# code is still read, so the narrowing cannot hide a live call.
gate_deprecated_on_ceiling() {
    local re='(^|[^A-Za-z0-9_])(curl_close|utf8_encode|utf8_decode|strftime|gmstrftime)[[:space:]]*\('
    local drop=':[0-9]+:[[:space:]]*(//|#|/\*|\*)'
    local findings

    findings="$(scan "$re" module_php_files | grep -vE "$drop" || true)"

    fail_lines "function deprecated on the newest supported PHP" "$findings"
}

# "string $x = null" instead of "?string $x = null". A deprecation on 8.4+, and
# on this module's webhook path a deprecation is a discarded payment.
gate_implicit_nullable() {
    local re='([(,][[:space:]]*|^[[:space:]]*)[A-Za-z_\\][A-Za-z0-9_\\]*[[:space:]]+\$[A-Za-z0-9_]+[[:space:]]*=[[:space:]]*[Nn][Uu][Ll][Ll][[:space:]]*[,)]'

    fail_lines "implicitly nullable parameter, write ?T instead" "$(scan "$re" all_php_files)"
}

gate_php8_syntax() {
    local findings=""

    findings="${findings}$(scan '(^|[^A-Za-z0-9_])match[[:space:]]*\(' all_php_files)
"
    findings="${findings}$(scan '(^|[^A-Za-z0-9_])fn[[:space:]]*\(' all_php_files)
"
    findings="${findings}$(scan '\?->' all_php_files)
"
    findings="${findings}$(scan '(^|[^A-Za-z0-9_])readonly[[:space:]]' all_php_files)
"
    findings="${findings}$(scan '#\[' all_php_files)
"
    findings="${findings}$(scan '__construct[[:space:]]*\([[:space:]]*(public|private|protected)[[:space:]]' all_php_files)
"
    # Constructor promotion with one parameter per line, typed or not. A line
    # that opens with a visibility keyword and closes with a comma or a paren
    # can only be a promoted parameter - a property declaration closes with a
    # semicolon. Method signatures also close with a paren, so they are dropped
    # by name; the single-line promotion form above already covers them.
    findings="${findings}$(scan '^[[:space:]]*(public|private|protected)[[:space:]]+[^;]*\$[A-Za-z0-9_]+[[:space:]]*[,)][[:space:]]*$' all_php_files | grep -v 'function' || true)
"

    fail_lines "PHP 8 only syntax" "$(printf '%s' "$findings" | grep -v '^$' || true)"
}

# Typed properties are 7.4. Untyped ones are excluded by the second pass, which
# is why the pattern cannot simply require a word before the dollar sign:
# "private static $foo" already has one.
gate_typed_properties() {
    local re='^[[:space:]]*(public|protected|private)([[:space:]]+static)?[[:space:]]+\??[A-Za-z_\\][A-Za-z0-9_\\]*[[:space:]]+\$[A-Za-z0-9_]+[[:space:]]*[;=]'
    local drop=':[0-9]+:[[:space:]]*(public|protected|private)([[:space:]]+static)?[[:space:]]+\$'
    local findings

    findings="$(scan "$re" all_php_files | grep -vE "$drop" || true)"

    fail_lines "typed property, unavailable below PHP 7.4" "$findings"
}

# PCRE's $ matches at the end of the subject AND immediately before a final
# newline, so ^[0-9]+(\.[0-9]+)?$ accepts "49.99\n". That is not a style point
# here: it walked straight past the one gate the money layer depends on, and
# what it walked into differed by host. With bcmath, bccomp() raised a
# ValueError on the operand and the throw escaped the webhook handler as a 500
# the delivery ladder then retried for 35 hours. Without it, the pure fallback
# reported a correct payment as an underpayment, and normalise() handed the
# newline back as a canonical amount that was credited verbatim into an
# append-only ledger column. \z has neither meaning; use it.
gate_regex_dollar_anchor() {
    local re="[$][/#~][a-zA-Z]*['\"]"

    fail_lines "regex anchored with \$ instead of \\z" "$(scan "$re" all_php_files)"
}

# A TypeError is an Error, not an Exception, so catch (\Exception) lets exactly
# the failure mode we care about escape the handler as a 500.
gate_catch_exception() {
    local re='catch[[:space:]]*\([[:space:]]*\\?Exception[[:space:]]'

    fail_lines "catch (Exception), use catch (\\Throwable)" "$(scan "$re" all_php_files)"
}

# Any byte outside printable ASCII, plus tab. Em dashes and curly quotes are the
# usual offenders and they corrupt on a mis-declared charset.
gate_ascii_only() {
    local findings

    findings="$(LC_ALL=C scan "[^ -~${TAB}]" all_source_files)"

    fail_lines "non-ASCII byte in source" "$findings"
}

gate_no_dependencies() {
    local findings=""
    local f

    while IFS= read -r f; do
        [ -n "$f" ] || continue
        findings="${findings}${f}: the module ships zero dependencies
"
    done < <(find . -path ./.git -prune -o \( -name 'composer.json' -o -name 'composer.lock' \) -print 2>/dev/null | LC_ALL=C sort)

    while IFS= read -r f; do
        [ -n "$f" ] || continue
        findings="${findings}${f}: the module ships zero dependencies
"
    done < <(find . -path ./.git -prune -o -type d -name 'vendor' -print 2>/dev/null | LC_ALL=C sort)

    fail_lines "composer or vendor present" "$(printf '%s' "$findings")"
}

gate_direct_access_guard() {
    local f base findings=""

    while IFS= read -r f; do
        [ -n "$f" ] || continue
        base="$(basename "$f")"
        case " $GUARD_EXEMPT_BASENAMES " in
            *" $base "*) continue ;;
        esac
        if ! grep -qF "!defined('_PS_VERSION_')" "$f" 2>/dev/null; then
            findings="${findings}${f}:1: missing the _PS_VERSION_ direct-access guard
"
        fi
    done < <(module_php_files)

    fail_lines "direct-access guard missing" "$(printf '%s' "$findings")"
}

# Present on PS 8, absent on PS 9. One artifact serves both majors, so these
# pass every local test and fatal in production on half the supported range.
gate_forbidden_ps_identifiers() {
    local re='(Order::getOrderByCartId|Tools::generateIndex|_PS_PRICE_DISPLAY_PRECISION_)'

    fail_lines "identifier absent on PrestaShop 9" "$(scan "$re" all_php_files)"
}

# The hosted-checkout host is returned by the API in checkout_url. Rebuilding it
# from a constant sends the buyer to an address we guessed.
gate_no_hardcoded_checkout_host() {
    local re='(checkout|pay)\.noholdpay\.com'

    fail_lines "hardcoded hosted-checkout hostname" "$(scan "$re" all_php_files)"
}

# Configuration::updateValue mangles structured values. JSON survives it, a
# serialize() payload does not, and the corruption is silent.
gate_no_serialize() {
    local re='(^|[^A-Za-z0-9_])(serialize|unserialize)[[:space:]]*\('

    fail_lines "serialize() on a stored value, use JSON" "$(scan "$re" all_php_files)"
}

# A display()-only front controller returns an empty 200. NoHoldPay records that
# as delivered and never retries, so the webhook must run in postProcess().
gate_webhook_no_display() {
    local findings=""

    if [ -f noholdpay/controllers/front/webhook.php ]; then
        findings="$(grep -HnE 'function[[:space:]]+display[[:space:]]*\(' noholdpay/controllers/front/webhook.php /dev/null 2>/dev/null || true)"
    fi

    fail_lines "webhook controller defines display(), use postProcess()" "$findings"
}

# WARNING only. The pure layer has no database access at all, so this gate
# becomes load-bearing in Phase 2 and is here now to fail nothing and catch the
# first offender the day it lands.
gate_warn_cached_db_reads() {
    local re='->(getValue|getRow|executeS)[[:space:]]*\('
    local findings

    findings="$(scan "$re" module_php_files | grep -v 'false' || true)"

    warn_lines "Db read without an explicit \$use_cache = false" "$findings"
}

# Crypto amounts are transmitted in the smallest unit, so amount_received of
# "13300" on BTC is 13,300 satoshi (about eight dollars) and rendering it raw
# reads as 13,300 BTC. Every merchant-visible figure takes the display_
# companion, and when the companion is absent the figure is omitted entirely -
# there is no fallback to the raw field, so the raw names must never appear.
#
# A FAILURE, not a warning: the rule is "a future edit cannot reintroduce them",
# and a gate that only warns is one a rushed edit walks past.
#
# The match is on field POSITION - quote, closing bracket, closing brace or
# semicolon immediately after the name - not on the bare word. "shortfall" is
# also an ordinary English noun and it appears in three merchant-facing
# sentences in Credit.php, and a gate that cries wolf on its own prose on every
# single run is a gate everyone learns to scroll past. The leading [^_A-Za-z0-9]
# is what keeps display_shortfall out of it.
# Verify::explain() writes different sentences for a settle-class DELIVERY and
# for this store asking unprompted, and only the delivery may open by saying
# NoHoldPay reported a confirmation. Two callers ask unprompted: the button on
# the order page and the reconciler. Both must name the origin, and neither
# failure is visible - the call still compiles, still returns a sentence, and
# the sentence still reads plausibly. It just tells a merchant a payment
# arrived on an order nobody has paid for.
#
# The webhook is the third caller and passes nothing on purpose, so this looks
# for the explain( calls in the two asked files rather than counting globally.
# An unpaid invoice is not a failure, and last_failure is a column a merchant
# reads. Both writers that can be handed a re-verification verdict must skip the
# in-flight arm before stamping it, or the order page shows
# "Last problem: unresolved:awaiting_payment ... The NoHoldPay configuration page
# explains what to check" on a perfectly healthy order that nobody has paid yet.
#
# This is invisible to the parser and to the suite: the column is written
# correctly, the value is a real reason string, and every test still passes. The
# only symptom is a warning banner that cries wolf, which is the same banner that
# has to be believed when the webhook secret really is wrong.
gate_inflight_not_a_failure() {
    local findings=""
    local file

    for file in noholdpay/noholdpay.php noholdpay/controllers/front/webhook.php; do
        if ! grep -q "isInFlightReason" "$file" 2>/dev/null; then
            findings="$findings$file: stamps a re-verification reason without skipping the in-flight arm
"
        fi
    done

    fail_lines "an in-flight payment must not be recorded as a failure" "$findings"
}

# The settle tolerance is one minor unit per order, so the unit it counts decides
# how much divergence between the order totals and the quote is admitted. That
# unit belongs to the currency the payment was QUOTED in, which the row carries -
# never the shop's ambient currency, which in the back office is the shop DEFAULT
# and on a machine callback is whatever no session resolved to.
#
# THE RULE EXISTED AND WAS ENFORCED ON ONE FILE. A test in WebhookTest asserted
# the webhook controller never handed the ambient precision to a settle object,
# and it held - while the order-page Re-verify button and the reconciler's sweep
# did exactly that for as long as they existed. On a shop defaulting to a
# 0-decimal currency (JPY, KRW, VND, CLP, ISK) selling in a 2-decimal one, that
# widens the allowance from 0.01 to 1.00 per order and can credit money that was
# never received; on the reverse pairing it refuses carts the other path accepts.
#
# So the rule is checked where it belongs: on every SHIPPED file that constructs
# a settle object. Tests construct one with a literal precision on purpose and
# are not scanned.
gate_settle_precision() {
    local findings=""
    local file

    for file in $(grep -rl "new NoHoldPaySettle(" noholdpay 2>/dev/null); do
        # The 8 lines after the constructor opening carry its arguments.
        if ! grep -A 8 "new NoHoldPaySettle(" "$file" | grep -q "settlePrecisionFor"; then
            findings="$findings$file: builds a settle object without the shared per-row precision resolver
"
        fi
        if grep -A 8 "new NoHoldPaySettle(" "$file" | grep -q "computingPrecision()"; then
            findings="$findings$file: hands an ambient computing precision to a settle object
"
        fi
    done

    fail_lines "settle tolerance must be sized from the payment's own currency" "$findings"
}

gate_explain_origin() {
    local findings=""
    local file

    for file in noholdpay/noholdpay.php noholdpay/lib/Reconcile.php; do
        if ! grep -q "ORIGIN_ASKED" "$file" 2>/dev/null; then
            findings="$findings$file: calls Verify::explain without naming ORIGIN_ASKED
"
        fi
    done

    fail_lines "explain() caller that asks unprompted must pass ORIGIN_ASKED" "$findings"
}

gate_raw_smallest_unit_fields() {
    local re="(^|[^_A-Za-z0-9])(amount_received|overpaid_amount|shortfall)(['\"]|[[:space:]]*\]|\}|;)"
    local findings

    findings="$(scan "$re" module_php_files)"

    fail_lines "raw smallest-unit field, use its display_ companion" "$findings"
}

# The implementation plan does not ship. A merchant reading this module, or
# anyone reviewing it from the archive, has the source and nothing else, so a
# comment whose justification is "what I-42b already requires" or "step 15 of
# the redirect flow" points at a document they cannot open and reads as a rule
# with no reason behind it. The convention is to restate the substance instead,
# and four citations reached shipped code before anything checked for them.
#
# TWO SHAPES, because they fail differently.
#
# The item id is a capital I, a hyphen and a number, optionally with a letter
# after it. The leading [^A-Za-z0-9_] is the whole reason this is safe to run:
# external standards ARE allowed and several of them end in the same letter, so
# a bare I-[0-9] would fire on EIP-3009, BIP-143, TIP-712 and ANSI-anything
# while the real citations sit two lines away. Anchoring the I to a word
# boundary keeps every one of those clean and still catches "(I-25)" and
# "what I-42b already requires", which is the form both live violations take.
#
# The cross-reference is an ordinal pointing into an enumeration that lives
# somewhere else - "step 15 of the redirect flow". Requiring the "of" is not
# decoration, it is the only thing separating a citation from ordinary prose
# about a list the reader can already see. States.php numbers three steps in a
# docblock and then says "Without step 2, a reinstall creates a second set of
# four", which is correct writing and must not be flagged; the LICENSE text
# shipped alongside says "defined in Section 2." and "under section 1(c)" for a
# third reason again. Neither is followed by "of", and both stay clean.
#
# The third pattern names the plan outright, in either word order. It has no
# hits today and is not meant to - it is the shape a future edit reaches for
# when it wants to cite the plan without using an item id.
gate_plan_references() {
    local nouns='([Ss]tep|[Ss]ection|[Ii]tem|[Pp]hase)s?'
    local item='(^|[^A-Za-z0-9_])I-[0-9]'
    local xref="(^|[^A-Za-z0-9_])${nouns}[[:space:]]+[0-9][0-9.]*[[:space:]]+of([[:space:]]|\$)"
    local named="[Pp]lan[[:space:]]+${nouns}[[:space:]]*[0-9]|${nouns}[[:space:]]+[0-9][0-9.]*[[:space:]]+of[[:space:]]+the[[:space:]]+[Pp]lan"

    fail_lines "plan item id or plan cross-reference, restate the substance" \
        "$(scan "${item}|${xref}|${named}" module_text_files)"
}

# Every class file in lib/ has to be loaded by the module entry point.
#
# The suite's bootstrap GLOBS that directory, so a file added to it is exercised
# by every assertion in the suite while being completely invisible to a real
# shop, where the class it declares is simply undefined. And because every hook
# in this module catches Throwable and answers with nothing, the symptom is not
# an error anyone sees: it is a payment method that quietly stops being offered
# and back-office panels that quietly stop rendering.
#
# Measured, not imagined. It happened while the surfaces were being written, and
# a green run of the whole suite did not notice.
gate_lib_required() {
    local f base findings=""

    while IFS= read -r f; do
        [ -n "$f" ] || continue
        base="$(basename "$f")"
        if [ "$base" = "index.php" ]; then
            continue
        fi
        if ! grep -qF "require_once __DIR__ . '/lib/${base}'" noholdpay/noholdpay.php 2>/dev/null; then
            findings="${findings}${f}:1: never required by noholdpay.php, so the shop never loads it
"
        fi
    done < <(find noholdpay/lib -type f -name '*.php' 2>/dev/null | LC_ALL=C sort)

    fail_lines "lib file the module never loads" "$(printf '%s' "$findings")"
}

# Every module directory ships the conventional index.php stub, and every copy
# is byte-identical to the one template. The failure this catches is not a wrong
# stub, it is a directory added later that ships without one, which no other
# gate would notice and which turns into a directory listing on any server that
# has listings enabled and does not read the module .htaccess.
#
# The work is done by the generator in --check mode so that the gate and the
# generator can never disagree about what the canonical text is.
gate_index_stubs() {
    local out

    if [ ! -f tests/tools/stubs.sh ]; then
        fail_lines "index stub generator missing" "tests/tools/stubs.sh:1: not found"
        return 0
    fi

    if out="$(bash tests/tools/stubs.sh --check 2>&1)"; then
        return 0
    fi

    fail_lines "index.php stub missing or edited, run bash tests/tools/stubs.sh" \
        "$(printf '%s\n' "$out" | grep -E '^(MISSING|DRIFT)' || true)"
}

# The packaging files a merchant's shop reads before any of this module's PHP
# runs. Each absence here is silent: no config.xml means the upgrade scripts do
# not run after an unzip, no .htaccess means PrestaShop 8 serves module source
# that PrestaShop 9 would refuse, and no logo.png leaves a broken image in the
# payment module list.
gate_packaging_files() {
    local f findings=""

    for f in noholdpay/config.xml noholdpay/.htaccess noholdpay/logo.png noholdpay/LICENSE.md; do
        if [ ! -f "$f" ]; then
            findings="${findings}${f}:1: required packaging file is missing
"
        fi
    done

    fail_lines "packaging file missing" "$(printf '%s' "$findings")"
}

# config.xml carries a cached copy of the module version, and the module table
# stores it in a VARCHAR(8) column while sql_mode is empty, so anything longer
# is truncated on insert with no error at all. A pre-release suffix is the way
# that happens in practice: "1.0.0-beta" is stored as "1.0.0-be", after which
# the shop believes an upgrade is pending on every request.
gate_config_xml_version() {
    local version findings=""

    if [ ! -f noholdpay/config.xml ]; then
        return 0
    fi

    version="$(sed -n 's/.*<version><!\[CDATA\[\([^]]*\)\]\]><\/version>.*/\1/p' noholdpay/config.xml | head -1)"

    if [ -z "$version" ]; then
        findings="noholdpay/config.xml:1: no version element, or it is not wrapped in CDATA
"
    elif ! printf '%s' "$version" | grep -qE '^[0-9]+\.[0-9]+\.[0-9]+$'; then
        findings="noholdpay/config.xml:1: version '${version}' is not plain three-part semver
"
    elif [ "${#version}" -gt 8 ]; then
        findings="noholdpay/config.xml:1: version '${version}' exceeds the 8 byte column and truncates silently
"
    fi

    fail_lines "config.xml version unusable" "$(printf '%s' "$findings")"
}

# ---------------------------------------------------------------------------
# Run
# ---------------------------------------------------------------------------

GATES="
gate_php_lint
gate_php73_builtins
gate_deprecated_on_ceiling
gate_implicit_nullable
gate_php8_syntax
gate_typed_properties
gate_regex_dollar_anchor
gate_catch_exception
gate_ascii_only
gate_no_dependencies
gate_direct_access_guard
gate_forbidden_ps_identifiers
gate_no_hardcoded_checkout_host
gate_no_serialize
gate_webhook_no_display
gate_raw_smallest_unit_fields
gate_explain_origin
gate_settle_precision
gate_inflight_not_a_failure
gate_plan_references
gate_lib_required
gate_index_stubs
gate_packaging_files
gate_config_xml_version
gate_warn_cached_db_reads
"

GATE_COUNT=0
for gate in $GATES; do
    GATE_COUNT=$((GATE_COUNT + 1))
    "$gate"
done

printf '%s gates run, %s failures, %s warnings\n' "$GATE_COUNT" "$FAILURES" "$WARNINGS"

if [ "$FAILURES" -gt 0 ]; then
    exit 1
fi

exit 0
