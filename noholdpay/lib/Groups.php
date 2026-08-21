<?php
/**
 * Coin groups for the NoHoldPay PrestaShop module.
 *
 * A group is a named subset of the coins the merchant's API key allows, shown
 * to the buyer as its own payment option. This file owns four decisions and
 * nothing else owns any of them.
 *
 * THE SLUG SELECTS, THE DATABASE AUTHORIZES. The buyer posts a slug in a hidden
 * input. PrestaShop hands every installed module a by-reference handle on our
 * option array before it renders, so any other module can rewrite that input,
 * and a themed checkout can carry a slug that was valid when the page was
 * built and is not any more. So the slug is only ever a selector: resolve()
 * shape-checks it and then re-reads the row, and an unresolved slug fails the
 * checkout CLOSED. Falling through to an unrestricted checkout would offer
 * every coin the key allows, which turns a stale form into a policy bypass.
 *
 * THE CATCH-ALL IS DEFAULT ON. PrestaShop's payment-option collector drops any
 * module whose returned value is not an array or is empty, with no error
 * anywhere. A fresh install has no groups, so without a catch-all the merchant's
 * first experience is a checkout with no crypto method and nothing explaining
 * why. catchAllEnabled() therefore reads an ABSENT setting as ON, and only an
 * explicitly stored falsy value as OFF - which matters because PrestaShop's
 * configuration reader answers false for a key that was never written, and
 * reading that false as "the merchant turned it off" removes the only payment
 * method on every fresh install.
 *
 * RESTRICTED AND UNRESTRICTED SEND DIFFERENT THINGS, and the difference is the
 * subtlest thing in this file. requestTokens() has the whole rule.
 *
 * STORAGE IS A MODULE TABLE, NOT THE CONFIGURATION STORE. PrestaShop's
 * configuration writer escapes with strip_tags(), and a group named
 * "Fast <30 min" was measured destroying every group sharing that value on a
 * live shop - and lying about it in the same request, because the writer seeds
 * its own static cache with the pristine input, so the admin page re-renders
 * correctly and the loss appears only on the NEXT page load. A restricted group
 * silently becoming unrestricted is the one direction that must never happen.
 * Nothing here strips or escapes merchant text: validate() refuses what it
 * cannot store and passes everything else through byte for byte, the store
 * escapes at the statement, and the caller escapes at the HTML sink.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayGroupsException extends \Exception
{
}

class NoHoldPayGroups
{
    /** Nothing was refused. */
    const REFUSE_NONE = '';

    /** The slug is missing, too long, or carries a byte outside its alphabet. */
    const REFUSE_SLUG = 'slug';

    /** The name is empty, longer than its column, or carries a control byte. */
    const REFUSE_NAME = 'name';

    /** The description is longer than its column, or carries a control byte. */
    const REFUSE_DESCRIPTION = 'description';

    /** The logo is not an http(s) URL, or is longer than its column. */
    const REFUSE_LOGO_URL = 'logo_url';

    /** The token list is not a list, or one element is not a coin pair. */
    const REFUSE_TOKENS = 'tokens';

    /** The token list resolved to nothing at all. */
    const REFUSE_TOKENS_EMPTY = 'tokens_empty';

    /** More coin pairs than one create call may carry. */
    const REFUSE_TOKENS_TOO_MANY = 'tokens_too_many';

    /** The joined list is longer than its column, which truncates silently. */
    const REFUSE_TOKENS_TOO_LONG = 'tokens_too_long';

    /** The default coin is not a coin pair. */
    const REFUSE_DEFAULT_TOKEN = 'default_token';

    /** The default coin is well formed but is not one of this group's coins. */
    const REFUSE_DEFAULT_NOT_IN_LIST = 'default_not_in_list';

    /** The per-group minimum is not an amount, or does not fit its column. */
    const REFUSE_MINIMUM = 'minimum';

    /** The sort order is not a whole number in range. */
    const REFUSE_SORT_ORDER = 'sort_order';

    /**
     * Recorded when a posted slug does not name a usable row for this shop.
     *
     * A distinct value on purpose. It is the one failure that means the buyer
     * chose something the database will not authorize, and it must never be
     * confused with the shop simply having no groups.
     */
    const UNRESOLVED = 'NHP_GROUP_UNRESOLVED';

    /** offerable() entry kinds. */
    const KIND_GROUP = 'group';
    const KIND_CATCH_ALL = 'catch_all';

    /**
     * The slug alphabet.
     *
     * Anchored \A..\z and never ^..$: PCRE's $ also matches immediately before a
     * final newline, so a slug with a trailing newline would satisfy a $-anchored
     * pattern here and then compare unequal against the stored row, which is a
     * refusal that reads like a database fault.
     */
    const SLUG_PATTERN = '/\A[a-zA-Z0-9_-]{1,32}\z/';

    /**
     * One coin pair.
     *
     * The alphabet is inert under every sanitizer in the path - no angle
     * bracket, no quote, no newline, not numeric - so a pair that passes here is
     * one that survives storage, escaping and transmission unchanged.
     */
    const TOKEN_PATTERN = '/\A[A-Z0-9_]{1,32}:[A-Z0-9_]{1,32}\z/';

    /** The signed INT column the sort order is stored in. */
    const SORT_MIN = -2147483648;
    const SORT_MAX = 2147483647;

    // -----------------------------------------------------------------------
    // Validation
    // -----------------------------------------------------------------------

    /**
     * Validate one group as the merchant submitted it.
     *
     * Returns a four-key result in both directions, so a caller cannot read a
     * refusal as a success by forgetting to check:
     *
     *   ok       bool
     *   refusal  one of the REFUSE_ constants, empty when ok
     *   field    the input key to point the merchant at, empty when ok
     *   group    the normalised group, null when refused
     *
     * The group it hands back is exactly the shape the store writes and exactly
     * the shape resolve() returns, so there is one group shape in the module.
     *
     * STRICT, unlike the readers below. This is merchant input, and a coin pair
     * with a typo in it must be reported rather than quietly dropped - a group
     * that silently lost half its coins is a group the merchant believes is
     * still selling them.
     *
     * BOTH FLAGS MUST BE PASSED EXPLICITLY by a form handler. An unchecked HTML
     * checkbox posts nothing at all, and absent means restricted and absent
     * means enabled here, so a handler that simply forwards the POST can never
     * turn either one off. Read them off the submitted form and pass the answer.
     *
     * Recognised keys: id_group, name, description, logo_url, default_token,
     * tokens (or tokens_csv), min_amount, restrict, enabled, sort_order.
     *
     * @param array $input
     *
     * @return array
     */
    public static function validate(array $input)
    {
        $slug = self::readString($input, 'id_group');
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            return self::refuse(self::REFUSE_SLUG, 'id_group');
        }

        // Byte length, not character length. The column counts characters, so a
        // byte budget is conservative in the safe direction, and counting
        // characters would need an extension that is not guaranteed on a
        // merchant's host. The database session runs with an empty sql_mode, so
        // an over-length value is TRUNCATED with no error at all.
        $name = trim(self::readString($input, 'name'));
        if ($name === ''
            || strlen($name) > NoHoldPayStore::LEN_GROUP_NAME
            || self::hasControlBytes($name)) {
            return self::refuse(self::REFUSE_NAME, 'name');
        }

        $description = trim(self::readString($input, 'description'));
        if (strlen($description) > NoHoldPayStore::LEN_GROUP_DESCRIPTION
            || self::hasControlBytes($description)) {
            return self::refuse(self::REFUSE_DESCRIPTION, 'description');
        }

        // The buyer's own browser fetches this one, from the same network the
        // shop is on, so a private host is perfectly usable here and the public
        // host test that guards the platform-fetched URLs would wrongly refuse
        // a merchant testing locally. The scheme test is what matters: it is
        // what keeps a javascript: URL out of an image source.
        $logo = trim(self::readString($input, 'logo_url'));
        if ($logo !== ''
            && (strlen($logo) > NoHoldPayStore::LEN_GROUP_LOGO_URL || !NoHoldPayUrl::isHttpUrl($logo))) {
            return self::refuse(self::REFUSE_LOGO_URL, 'logo_url');
        }

        $read = self::readTokens(self::rawTokens($input));
        if ($read['bad'] === true) {
            return self::refuse(self::REFUSE_TOKENS, 'tokens');
        }

        $tokens = $read['tokens'];
        if ($tokens === array()) {
            return self::refuse(self::REFUSE_TOKENS_EMPTY, 'tokens');
        }
        if (count($tokens) > NoHoldPayCheckout::MAX_TOKENS) {
            return self::refuse(self::REFUSE_TOKENS_TOO_MANY, 'tokens');
        }

        $csv = implode(',', $tokens);
        if (strlen($csv) > NoHoldPayStore::LEN_GROUP_TOKENS_CSV) {
            return self::refuse(self::REFUSE_TOKENS_TOO_LONG, 'tokens');
        }

        // Optional. A group without one still authorizes its coin set; what it
        // gives up is naming which coin an unrestricted checkout opens on.
        $default = strtoupper(trim(self::readString($input, 'default_token')));
        if ($default !== '') {
            if (preg_match(self::TOKEN_PATTERN, $default) !== 1) {
                return self::refuse(self::REFUSE_DEFAULT_TOKEN, 'default_token');
            }
            if (!in_array($default, $tokens, true)) {
                return self::refuse(self::REFUSE_DEFAULT_NOT_IN_LIST, 'default_token');
            }
        }

        $rawMin = self::field($input, 'min_amount');
        $min = null;
        if ($rawMin !== null && $rawMin !== '') {
            $min = NoHoldPayMoney::normalise($rawMin);
            if ($min === null || !self::fitsAmountColumn($min)) {
                return self::refuse(self::REFUSE_MINIMUM, 'min_amount');
            }
        }

        $rawSort = self::field($input, 'sort_order');
        $sort = 0;
        if ($rawSort !== null && $rawSort !== '') {
            if (!self::isWholeNumber($rawSort)) {
                return self::refuse(self::REFUSE_SORT_ORDER, 'sort_order');
            }
            $sort = (int) $rawSort;
            if ($sort < self::SORT_MIN || $sort > self::SORT_MAX) {
                return self::refuse(self::REFUSE_SORT_ORDER, 'sort_order');
            }
        }

        return array(
            'ok' => true,
            'refusal' => self::REFUSE_NONE,
            'field' => '',
            'group' => array(
                'id_group' => $slug,
                'name' => $name,
                'description' => $description,
                'logo_url' => $logo,
                'default_token' => $default,
                'tokens' => $tokens,
                'tokens_csv' => $csv,
                'min_amount' => $min,
                'restrict' => self::restrictOf($input),
                'enabled' => self::truthy(self::field($input, 'enabled'), true),
                'sort_order' => $sort,
            ),
        );
    }

    // -----------------------------------------------------------------------
    // What goes on the wire
    // -----------------------------------------------------------------------

    /**
     * Is this group restricted to its own coins?
     *
     * ONE definition, because two call sites that answered this differently
     * would differ exactly on the rows nobody looks at. A group stored WITHOUT
     * a restrict key is RESTRICTED. Defaulting the other way would silently
     * widen every existing merchant's coin restriction the moment they upgrade
     * to a build that added the key, and widening is the one direction that
     * cannot be noticed from the outside: the checkout still works, it just
     * offers coins the merchant excluded.
     *
     * @param array $group a normalised group, or a row as stored
     *
     * @return bool
     */
    public static function restrictOf(array $group)
    {
        return !isset($group['restrict']) || !empty($group['restrict']);
    }

    /**
     * Exactly what this group contributes to the create-payment call.
     *
     *   accepted_tokens       list of coin pairs
     *   restrict_to_accepted  bool
     *
     * RESTRICTED sends the WHOLE list plus the flag. That is the flag's only
     * job: with it the platform refuses every coin outside the set.
     *
     * UNRESTRICTED sends the DEFAULT COIN ALONE, and no flag. This is the part
     * that reads wrong and is right. Without the restriction flag the token
     * list stops being a filter and only decides which coin the checkout OPENS
     * on, and the platform resolves that against its own catalogue order rather
     * than the order of our array - so sending the full list with the intended
     * coin first does NOT make the checkout open on it. Sending the one coin is
     * the only way to say it. A sibling integration's comment still claims the
     * opposite; it is stale and must not be copied back in.
     *
     * THE FLAG IS NEVER SENT WITH AN EMPTY LIST. The platform rejects that
     * combination, and the rejection fails the whole create call rather than
     * dropping the flag, so an empty list means no method at all rather than a
     * wider one.
     *
     * LENIENT on purpose, unlike validate(): this reads a row that is already
     * stored, and dropping an unreadable coin pair narrows the set, which is
     * the safe direction.
     *
     * PRECONDITION: only ever called with a group resolve() returned. That is
     * what guarantees the list is non-empty. Handed a raw row whose coins are
     * all unreadable this answers with an empty list and no flag, which the
     * payload builder turns into an UNRESTRICTED checkout - so do not reach
     * around resolve() to get here.
     *
     * @param array $group
     *
     * @return array
     */
    public static function requestTokens(array $group)
    {
        $none = array('accepted_tokens' => array(), 'restrict_to_accepted' => false);

        $read = self::readTokens(self::rawTokens($group));
        $tokens = $read['tokens'];

        if ($tokens === array()) {
            return $none;
        }

        if (self::restrictOf($group)) {
            return array('accepted_tokens' => $tokens, 'restrict_to_accepted' => true);
        }

        // A default outside the group's own coins is not sent. It would open the
        // checkout on a coin this group does not contain, and saying nothing
        // instead simply lets the platform open on its own default.
        $default = strtoupper(trim(self::readString($group, 'default_token')));
        if ($default === '' || !in_array($default, $tokens, true)) {
            return $none;
        }

        return array('accepted_tokens' => array($default), 'restrict_to_accepted' => false);
    }

    // -----------------------------------------------------------------------
    // Selection
    // -----------------------------------------------------------------------

    /**
     * Turn a posted slug into the group it names, or into nothing.
     *
     * FAILS CLOSED at every step. Unknown slug, disabled group, a row missing a
     * field it cannot be read without, or a group whose coin list resolves to
     * nothing: all of them answer null, and null must reach the buyer as "this
     * option is not available" and never as "no restriction applies".
     *
     * Never a partially populated group. A row missing its enabled flag, its
     * name or its coins is refused outright rather than filled in with
     * defaults, because a default here is a guess about which coins a merchant
     * meant to sell.
     *
     * The slug is compared BYTE FOR BYTE. The database column's collation is
     * case insensitive, so a lookup by slug can hand back a row whose id
     * differs from the posted one in case; that row is refused here. The slug
     * we put in the form is copied from the row itself, so a genuine selection
     * always round trips exactly, and the only thing this refuses is a slug
     * that came from somewhere else.
     *
     * $groups is expected to be shop-scoped already - the store's own reads are
     * the only supported source.
     *
     * @param mixed $slug
     * @param array $groups rows for ONE shop
     *
     * @return array|null
     */
    public static function resolve($slug, array $groups)
    {
        if (!is_string($slug) || preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            return null;
        }

        foreach ($groups as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (self::readString($row, 'id_group') !== $slug) {
                continue;
            }

            // The first match decides. The slug is unique per shop, so a second
            // row with this id cannot exist, and falling through to one would
            // mean authorizing against a row the merchant did not name.
            return self::normaliseRow($row);
        }

        return null;
    }

    /**
     * The options to offer this cart, in order.
     *
     * Each entry is uniform so one render loop serves both kinds:
     *
     *   kind         KIND_GROUP or KIND_CATCH_ALL
     *   slug         the value to post back, empty for the catch-all
     *   name         merchant text, empty for the catch-all
     *   description  merchant text, empty for the catch-all
     *   logo_url     merchant text, empty for the catch-all
     *   group        the normalised group, null for the catch-all
     *
     * The catch-all comes LAST, after the merchant's curated groups, and
     * carries no name of its own: it is the caller that owns its label, because
     * that label is translated and this layer holds no translations.
     *
     * INPUT ORDER IS PRESERVED, deliberately, and this is not laziness. The
     * store already orders by sort order and then by row id. Re-sorting here
     * would have to use a comparison sort, and PHP's sort was not stable until
     * 8.0 - so on the oldest PHP this module supports two groups sharing a sort
     * order would swap places between requests, and a payment option that moves
     * under the buyer's cursor is worse than one in a merchant-chosen order.
     *
     * Each group's own minimum is applied against the cart total, in the cart's
     * own currency with no conversion, matching what the shop-wide floor does
     * and what the configuration page says it does. An unreadable minimum is
     * treated as no minimum: the figure is a merchant preference about which
     * carts see a method and not a safety gate, and hiding every option because
     * one number could not be parsed would leave nothing anywhere saying why.
     *
     * A rejected group is skipped, never substituted. Turning an unreadable
     * group into the catch-all would be exactly the widening this file exists
     * to prevent.
     *
     * @param array $groups          rows for ONE shop
     * @param mixed $catchAllEnabled the stored setting, as stored
     * @param mixed $cartTotal       the cart total as a decimal string
     *
     * @return array
     */
    public static function offerable(array $groups, $catchAllEnabled, $cartTotal)
    {
        $out = array();

        foreach ($groups as $row) {
            if (!is_array($row)) {
                continue;
            }

            $group = self::normaliseRow($row);
            if ($group === null) {
                continue;
            }
            if (NoHoldPayCheckout::belowMinimum($cartTotal, $group['min_amount'])) {
                continue;
            }

            $out[] = array(
                'kind' => self::KIND_GROUP,
                'slug' => $group['id_group'],
                'name' => $group['name'],
                'description' => $group['description'],
                'logo_url' => $group['logo_url'],
                'group' => $group,
            );
        }

        if (self::catchAllEnabled($catchAllEnabled)) {
            $out[] = array(
                'kind' => self::KIND_CATCH_ALL,
                'slug' => '',
                'name' => '',
                'description' => '',
                'logo_url' => '',
                'group' => null,
            );
        }

        return $out;
    }

    /**
     * Is the ungrouped catch-all option switched on?
     *
     * ABSENT MEANS ON, and this is the load-bearing half. PrestaShop's
     * configuration reader answers false for a key that was never written, so a
     * fresh install - the case with no groups at all, where the catch-all is
     * the only thing standing between the merchant and a checkout with no
     * crypto method - reads exactly like a merchant who turned it off. Only a
     * value that was actually stored falsy counts as off, and a stored off is
     * the string zero, never the boolean.
     *
     * @param mixed $value as stored
     *
     * @return bool
     */
    public static function catchAllEnabled($value)
    {
        if ($value === null || $value === false || $value === '') {
            return true;
        }

        return !empty($value);
    }

    /**
     * Does this look like a slug at all?
     *
     * Exposed so a controller can refuse a malformed selector before it costs a
     * database read. It is a shape test and NOT an authorization: only resolve()
     * against real rows can say a slug names a usable group.
     *
     * @param mixed $value
     *
     * @return bool
     */
    public static function isSlug($value)
    {
        return is_string($value) && preg_match(self::SLUG_PATTERN, $value) === 1;
    }

    // -----------------------------------------------------------------------
    // Persistence
    //
    // Every store method throws on a database fault and never answers null for
    // one, so nothing here catches: a read that failed must not be handed on as
    // an empty group list. The caller that catches must not fall back to
    // offering the catch-all either - that would turn one failed read into an
    // unrestricted checkout for every restricted group on the shop.
    // -----------------------------------------------------------------------

    /**
     * Every group row for a shop, exactly as stored.
     *
     * Raw and unfiltered on purpose. The builder screen has to show a group
     * that is disabled or misconfigured, because that is the screen the
     * merchant fixes it on.
     *
     * @param mixed $store       exposing groupsForShop()
     * @param mixed $idShop
     * @param mixed $enabledOnly
     *
     * @return array
     *
     * @throws NoHoldPayGroupsException when the store cannot be driven
     */
    public static function loadRows($store, $idShop, $enabledOnly)
    {
        self::assertStore($store, array('groupsForShop'));

        $rows = $store->groupsForShop($idShop, $enabledOnly === true);

        return is_array($rows) ? $rows : array();
    }

    /**
     * The options to offer this cart, read from the store.
     *
     * Enabled rows only, so a disabled group costs nothing to skip.
     *
     * @param mixed $store           exposing groupsForShop()
     * @param mixed $idShop
     * @param mixed $catchAllEnabled the stored setting, as stored
     * @param mixed $cartTotal
     *
     * @return array
     *
     * @throws NoHoldPayGroupsException when the store cannot be driven
     */
    public static function loadOfferable($store, $idShop, $catchAllEnabled, $cartTotal)
    {
        return self::offerable(self::loadRows($store, $idShop, true), $catchAllEnabled, $cartTotal);
    }

    /**
     * Resolve a posted slug against the store, shop-scoped.
     *
     * The shape test runs FIRST so a junk selector never reaches a statement.
     *
     * @param mixed $store  exposing findGroup()
     * @param mixed $idShop
     * @param mixed $slug
     *
     * @return array|null
     *
     * @throws NoHoldPayGroupsException when the store cannot be driven
     */
    public static function find($store, $idShop, $slug)
    {
        self::assertStore($store, array('findGroup'));

        if (!self::isSlug($slug)) {
            return null;
        }

        $row = $store->findGroup($idShop, $slug);
        if (!is_array($row)) {
            return null;
        }

        return self::resolve($slug, array($row));
    }

    /**
     * Validate and store one group.
     *
     * Answers validate()'s result untouched, so the caller reports the same
     * refusal whether the group was rejected or never reached the store. The
     * write only happens on ok.
     *
     * @param mixed $store  exposing saveGroup()
     * @param mixed $idShop
     * @param array $input
     *
     * @return array the validate() result
     *
     * @throws NoHoldPayGroupsException when the store cannot be driven
     */
    public static function save($store, $idShop, array $input)
    {
        self::assertStore($store, array('saveGroup'));

        $result = self::validate($input);
        if ($result['ok'] !== true) {
            return $result;
        }

        $store->saveGroup($idShop, $result['group']);

        return $result;
    }

    /**
     * Delete one group by slug.
     *
     * @param mixed $store  exposing deleteGroup()
     * @param mixed $idShop
     * @param mixed $slug
     *
     * @return bool false when the slug was not a slug, so nothing was deleted
     *
     * @throws NoHoldPayGroupsException when the store cannot be driven
     */
    public static function remove($store, $idShop, $slug)
    {
        self::assertStore($store, array('deleteGroup'));

        if (!self::isSlug($slug)) {
            return false;
        }

        $store->deleteGroup($idShop, $slug);

        return true;
    }

    // -----------------------------------------------------------------------
    // Reading a stored row
    // -----------------------------------------------------------------------

    /**
     * One stored row as a normalised group, or null when it cannot be one.
     *
     * The split between what is refused and what is repaired is deliberate. The
     * fields that decide WHICH COINS ARE SOLD - the slug, the enabled flag, the
     * coin list - are refused outright when unreadable, because a repair there
     * is a guess about the merchant's policy. The fields that only decide how
     * the option LOOKS are repaired quietly, because a missing logo must not
     * take a payment method off the checkout.
     *
     * @param array $row
     *
     * @return array|null
     */
    private static function normaliseRow(array $row)
    {
        $slug = self::readString($row, 'id_group');
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            return null;
        }

        // Present AND on. Absent is refused rather than assumed on: a row
        // without this column is a row this code did not write, and inferring a
        // merchant's intent from a field that is not there is the guess this
        // whole function refuses to make.
        if (!array_key_exists('enabled', $row) || !self::truthy($row['enabled'], false)) {
            return null;
        }

        $name = trim(self::readString($row, 'name'));
        if ($name === '') {
            return null;
        }

        $read = self::readTokens(self::rawTokens($row));
        $tokens = $read['tokens'];
        if ($tokens === array()) {
            return null;
        }

        // Repaired, not refused. A default that is unreadable or names a coin
        // outside the group leaves the group perfectly sellable, and blanking it
        // just lets the platform open on its own default.
        $default = strtoupper(trim(self::readString($row, 'default_token')));
        if (preg_match(self::TOKEN_PATTERN, $default) !== 1 || !in_array($default, $tokens, true)) {
            $default = '';
        }

        // Re-checked on the way out as well as on the way in. This value reaches
        // an image source in the buyer's browser, and a row can be edited by
        // something that never went through validate().
        $logo = trim(self::readString($row, 'logo_url'));
        if ($logo !== '' && !NoHoldPayUrl::isHttpUrl($logo)) {
            $logo = '';
        }

        return array(
            'id_group' => $slug,
            'name' => $name,
            'description' => trim(self::readString($row, 'description')),
            'logo_url' => $logo,
            'default_token' => $default,
            'tokens' => $tokens,
            'tokens_csv' => implode(',', $tokens),
            'min_amount' => NoHoldPayMoney::normalise(self::field($row, 'min_amount')),
            'restrict' => self::restrictOf($row),
            'enabled' => true,
            'sort_order' => self::readSort($row),
        );
    }

    // -----------------------------------------------------------------------
    // Small readers
    // -----------------------------------------------------------------------

    /**
     * The coin list as submitted or as stored, whichever key carries it.
     *
     * The column is named for its comma-separated form and a form field is
     * naturally named for the list, so both spellings are accepted and neither
     * caller has to know which one this layer prefers.
     *
     * @param array $source
     *
     * @return mixed
     */
    private static function rawTokens(array $source)
    {
        if (array_key_exists('tokens', $source)) {
            return $source['tokens'];
        }

        return self::field($source, 'tokens_csv');
    }

    /**
     * Coin pairs, element by element.
     *
     * Answers the pairs it could read AND whether anything was unreadable, so
     * one reader serves both the strict caller that must refuse a typo and the
     * lenient callers that must keep selling the coins that are fine.
     *
     * An EMPTY element is skipped rather than counted as unreadable: a trailing
     * comma in a textarea is a typing habit, not a mistake about which coins to
     * sell, and an empty element authorizes nothing either way.
     *
     * @param mixed $value a list, or a comma-separated string
     *
     * @return array tokens and bad
     */
    private static function readTokens($value)
    {
        if (is_string($value)) {
            $value = trim($value) === '' ? array() : explode(',', $value);
        }
        if (!is_array($value)) {
            return array('tokens' => array(), 'bad' => true);
        }

        $tokens = array();
        $bad = false;

        foreach ($value as $token) {
            if (!is_string($token)) {
                $bad = true;
                continue;
            }

            $token = strtoupper(trim($token));
            if ($token === '') {
                continue;
            }
            if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
                $bad = true;
                continue;
            }
            if (!in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }

        return array('tokens' => $tokens, 'bad' => $bad);
    }

    /**
     * Read the sort order off a stored row.
     *
     * Clamped rather than refused. This one only decides the order options are
     * drawn in, and a nonsense value must not cost the merchant a sale.
     *
     * @param array $row
     *
     * @return int
     */
    private static function readSort(array $row)
    {
        $value = self::field($row, 'sort_order');

        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/\A-?[0-9]{1,10}\z/', $value) !== 1) {
                return 0;
            }
            $value = (int) $value;
        }

        if (!is_int($value)) {
            return 0;
        }

        if ($value < self::SORT_MIN) {
            return self::SORT_MIN;
        }
        if ($value > self::SORT_MAX) {
            return self::SORT_MAX;
        }

        return $value;
    }

    /**
     * Does this normalised amount fit the column that stores it?
     *
     * The column rounds a value with too many decimal places instead of
     * refusing it, so a minimum the merchant typed would read back as a
     * different number and quietly change which carts see the method.
     *
     * @param string $amount already through the money normaliser
     *
     * @return bool
     */
    private static function fitsAmountColumn($amount)
    {
        if (strpos($amount, '.') === false) {
            $int = $amount;
            $frac = '';
        } else {
            list($int, $frac) = explode('.', $amount, 2);
        }

        $int = ltrim($int, '0');
        $frac = rtrim($frac, '0');

        return strlen($int) <= NoHoldPayStore::AMOUNT_INT_DIGITS
            && strlen($frac) <= NoHoldPayStore::AMOUNT_SCALE;
    }

    /**
     * Is this a whole number written the way a form writes one?
     *
     * Ten digits at most, so the cast that follows cannot overflow into a value
     * the range test would then wave through.
     *
     * @param mixed $value
     *
     * @return bool
     */
    private static function isWholeNumber($value)
    {
        if (is_int($value)) {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }

        return preg_match('/\A-?[0-9]{1,10}\z/', trim($value)) === 1;
    }

    /**
     * A byte no merchant typed on purpose.
     *
     * Refused in the names and descriptions because they are rendered into
     * markup and read back on a configuration screen, where an invisible byte
     * is a difference nobody can see and nobody can fix. Bytes at and above 128
     * are LEFT ALONE: a shop selling in French or Greek names its groups in its
     * own language, and this module's ASCII rule governs its own source, not a
     * merchant's text.
     *
     * @param string $value
     *
     * @return bool
     */
    private static function hasControlBytes($value)
    {
        for ($i = 0, $len = strlen($value); $i < $len; ++$i) {
            $ord = ord($value[$i]);
            if ($ord < 32 || $ord === 127) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read a value that has to be text.
     *
     * Floats and booleans are refused rather than cast, matching every other
     * reader in this module: a float's string form is governed by an ini
     * setting, and casting true gives '1', which reads as a plausible slug.
     *
     * @param array $source
     * @param mixed $key
     *
     * @return string
     */
    private static function readString(array $source, $key)
    {
        if (!array_key_exists($key, $source)) {
            return '';
        }

        $value = $source[$key];
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * @param array $source
     * @param mixed $key
     *
     * @return mixed null when absent
     */
    private static function field(array $source, $key)
    {
        return array_key_exists($key, $source) ? $source[$key] : null;
    }

    /**
     * A stored flag, read the way the store writes one.
     *
     * Deliberately the same test the store applies on the way in, so a value
     * that was written as on can never read back as off. The column holds the
     * string zero for off, which is falsy in PHP, which is why this is an
     * emptiness test and not a comparison against true.
     *
     * @param mixed $value
     * @param mixed $whenMissing what an absent value means
     *
     * @return bool
     */
    private static function truthy($value, $whenMissing)
    {
        if ($value === null) {
            return $whenMissing === true;
        }

        return !empty($value);
    }

    /**
     * @param string $refusal
     * @param string $field
     *
     * @return array
     */
    private static function refuse($refusal, $field)
    {
        return array('ok' => false, 'refusal' => $refusal, 'field' => $field, 'group' => null);
    }

    /**
     * Turn a wiring mistake into a clear refusal instead of a fatal mid-write.
     *
     * @param mixed $store
     * @param array $methods
     *
     * @return void
     *
     * @throws NoHoldPayGroupsException
     */
    private static function assertStore($store, array $methods)
    {
        if (!is_object($store)) {
            throw new NoHoldPayGroupsException('noholdpay groups: the store must be an object');
        }

        foreach ($methods as $method) {
            if (!method_exists($store, $method)) {
                throw new NoHoldPayGroupsException(
                    'noholdpay groups: the store is missing ' . $method . '()'
                );
            }
        }
    }
}
