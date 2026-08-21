#!/usr/bin/env bash
#
# Package the module for a merchant, and then check that what came out is
# installable.
#
# THE FOLDER NAME IS THE MODULE NAME. PrestaShop does not read the archive's
# file name at all: it looks inside for a directory holding a PHP file of the
# same name, and that directory name becomes the module. So an archive whose
# top level is "noholdpay-for-prestashop-main", which is exactly what GitHub's
# own source download produces, installs a module called
# noholdpay-for-prestashop-main whose class is never found. Everything below
# exists to make sure the top level is the single directory "noholdpay" and
# that noholdpay/noholdpay.php is in it.
#
# The staging copy is not ceremony either. It is what lets the file modes be
# set to something a web server can read regardless of the umask of whoever ran
# this, and what keeps the exclusions from depending on a long -x list that is
# silently wrong the day a new kind of junk file appears.
#
# Usage: bash build.sh            write noholdpay.zip in the repository root
#        bash build.sh out.zip    write it somewhere else
#
# Author    NoHoldPay
# Copyright NoHoldPay
# License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0

set -eu

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT"

MODULE="noholdpay"
OUT="${1:-$ROOT/noholdpay.zip}"

# The zip runs from inside the staging directory, because that is what makes the
# archive's top level the module directory rather than the path it was copied
# from. A relative destination is therefore resolved against the staging copy and
# not against the repository, so it is written next to the files that are about
# to be deleted, and the check below then looks for it here and refuses. Worse,
# the removal a few lines down happens from here, so "bash build.sh
# noholdpay.zip" deletes the archive already sitting in the repository and then
# writes no replacement. Resolve it once, now, before anything reads it.
case "$OUT" in
    /*) ;;
    *) OUT="$ROOT/$OUT" ;;
esac

# The module table stores the version in a VARCHAR(8) and a default MySQL
# install runs with an empty sql_mode, so anything longer is truncated with no
# error at all. "1.0.0-beta" is stored as "1.0.0-be", after which the shop
# believes an upgrade is pending on every single request.
MAX_VERSION_BYTES=8

fail() {
    printf 'build.sh: %s\n' "$1" >&2
    exit 1
}

for tool in zip unzip; do
    command -v "$tool" >/dev/null 2>&1 || fail "$tool is not installed"
done

[ -d "$MODULE" ] || fail "$MODULE is not a directory, run this from the repository"
[ -f "$MODULE/$MODULE.php" ] || fail "$MODULE/$MODULE.php is missing, core would not find the module"

# ---------------------------------------------------------------------------
# The version, from both places that declare it
# ---------------------------------------------------------------------------

CONFIG_VERSION="$(sed -n 's/.*<version><!\[CDATA\[\([^]]*\)\]\]><\/version>.*/\1/p' "$MODULE/config.xml" | head -1)"
CLASS_VERSION="$(sed -n "s/.*\\\$this->version = '\([^']*\)';.*/\1/p" "$MODULE/$MODULE.php" | head -1)"

[ -n "$CONFIG_VERSION" ] || fail 'config.xml declares no version'
[ -n "$CLASS_VERSION" ] || fail 'the module class declares no version'

# A disagreement here is not cosmetic. Core reads config.xml to decide what the
# module SHIPS and the module table to decide what is INSTALLED, so shipping two
# different numbers means every shop runs the upgrade scripts against a database
# that never changed.
if [ "$CONFIG_VERSION" != "$CLASS_VERSION" ]; then
    fail "config.xml says $CONFIG_VERSION and the module class says $CLASS_VERSION"
fi

printf '%s' "$CONFIG_VERSION" | grep -qE '^[0-9]+\.[0-9]+\.[0-9]+$' \
    || fail "version '$CONFIG_VERSION' is not plain three-part semver"

if [ "${#CONFIG_VERSION}" -gt "$MAX_VERSION_BYTES" ]; then
    fail "version '$CONFIG_VERSION' is longer than the $MAX_VERSION_BYTES byte column and would truncate in silence"
fi

# ---------------------------------------------------------------------------
# Stage
# ---------------------------------------------------------------------------

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

cp -R "$MODULE" "$STAGE/$MODULE"

# Nothing outside the module directory is ever copied, so the suite, the probes,
# the replay harness, the containers and this script are excluded by
# construction rather than by a list somebody has to maintain. What is left to
# remove is the debris a working copy accumulates.
find "$STAGE/$MODULE" \( \
        -name '.DS_Store' -o -name '._*' -o -name '*.swp' -o -name '*.orig' -o -name '*.rej' \
        -o -name '.git*' -o -name 'composer.json' -o -name 'composer.lock' \
    \) -exec rm -rf {} + 2>/dev/null || true
find "$STAGE/$MODULE" -type d -name 'vendor' -exec rm -rf {} + 2>/dev/null || true
find "$STAGE/$MODULE" -type d -name 'tests' -exec rm -rf {} + 2>/dev/null || true

# A module whose files the web server user cannot read is a module that 403s on
# every asset, and the mode a file ships with is whatever the umask of the
# machine that built it happened to be.
find "$STAGE/$MODULE" -type d -exec chmod 755 {} +
find "$STAGE/$MODULE" -type f -exec chmod 644 {} +

rm -f "$OUT"
(cd "$STAGE" && zip -rq "$OUT" "$MODULE")

[ -f "$OUT" ] || fail 'the archive was not written'

# ---------------------------------------------------------------------------
# Check what actually came out
# ---------------------------------------------------------------------------

ENTRIES="$(unzip -Z1 "$OUT")"

# Every path starts with the module directory, so there is exactly one top level
# and it is the name core will install the module under.
STRAYS="$(printf '%s\n' "$ENTRIES" | grep -v "^$MODULE/" || true)"
[ -z "$STRAYS" ] && [ -n "$ENTRIES" ] || fail "the archive has entries outside $MODULE/: $STRAYS"

# The file core looks for when it works out what this archive is.
printf '%s\n' "$ENTRIES" | grep -qx "$MODULE/$MODULE.php" \
    || fail "$MODULE/$MODULE.php is not in the archive"

for required in \
    "$MODULE/config.xml" \
    "$MODULE/.htaccess" \
    "$MODULE/logo.png" \
    "$MODULE/LICENSE.md" \
    "$MODULE/index.php" \
    "$MODULE/lib/Store.php" \
    "$MODULE/controllers/front/webhook.php" \
    "$MODULE/mails/en/noholdpay_awaiting.html" \
    "$MODULE/mails/en/noholdpay_reversed.html" \
    "$MODULE/upgrade/upgrade-$CONFIG_VERSION.php"
do
    printf '%s\n' "$ENTRIES" | grep -qx "$required" || fail "$required is not in the archive"
done

# Every mail template ships as an html and a text pair, whatever it is called.
#
# The list above names the two templates this build knows about, and a list is
# exactly what goes stale the day a third one is added. This rule is derived
# from the archive instead, so it holds for templates nobody has written yet.
#
# BOTH HALVES, because the shop's default mail type is the pair and a send whose
# text half is missing fails in the same place as one whose template was never
# shipped at all. On the awaiting status that place is a 500 in the buyer's
# browser, on a request that has already created their order.
#
# The prefix is re-checked here on the files themselves. Core resolves a status
# mail by basename across every module's mails directory and takes the first
# match, so an unprefixed file shipped from here can be served to a different
# module's buyer.
MAIL_PROBLEMS=""
while IFS= read -r mail; do
    [ -n "$mail" ] || continue

    stem="${mail%.*}"
    case "${stem##*/}" in
        noholdpay_*) ;;
        *) MAIL_PROBLEMS="${MAIL_PROBLEMS}${mail} does not carry the noholdpay_ prefix. " ;;
    esac

    for half in html txt; do
        # -F, so the dot before the extension is a dot and not the any-character
        # metacharacter it is to grep.
        printf '%s\n' "$ENTRIES" | grep -qxF "$stem.$half" \
            || MAIL_PROBLEMS="${MAIL_PROBLEMS}$stem.$half is missing. "
    done
done < <(printf '%s\n' "$ENTRIES" | grep -E "^$MODULE/mails/[^/]+/[^/]+\.(html|txt)$" | sort -u || true)
[ -z "$MAIL_PROBLEMS" ] || fail "the mail templates in the archive are not sendable: $MAIL_PROBLEMS"

# The things that must never ship. The suite is the loud one, because it globs
# the library directory and would run inside a merchant's shop if it were ever
# packaged with it.
FORBIDDEN="$(printf '%s\n' "$ENTRIES" | grep -E '(^|/)(tests|vendor|node_modules)/|\.DS_Store|composer\.(json|lock)' || true)"
[ -z "$FORBIDDEN" ] || fail "the archive carries files that are not shipped: $FORBIDDEN"

# The one directory rule PrestaShop cares about beyond the entry point: every
# directory carries the redirect stub, so a server with listings enabled cannot
# index the module.
MISSING_STUBS=""
while IFS= read -r dir; do
    [ -n "$dir" ] || continue
    if ! printf '%s\n' "$ENTRIES" | grep -qx "${dir}index.php"; then
        MISSING_STUBS="${MISSING_STUBS}${dir} "
    fi
done < <(printf '%s\n' "$ENTRIES" | grep '/$' || true)
[ -z "$MISSING_STUBS" ] || fail "these directories ship without an index.php stub: $MISSING_STUBS"

printf '\n%s\n' "$ENTRIES"

printf '\nnoholdpay %s packaged\n' "$CONFIG_VERSION"
printf '  archive %s\n' "$OUT"
printf '  entries %s\n' "$(printf '%s\n' "$ENTRIES" | grep -c '')"
printf '  bytes   %s\n' "$(wc -c <"$OUT" | tr -d ' ')"

exit 0
