{*
 * What to do first, on a shop that has not been connected to NoHoldPay yet.
 *
 * Rendered only while one of the two credentials is missing, so a shop that is
 * past these steps never sees them again. There is no blank-slate illustration
 * and no marketing here: the instructions ARE the empty state.
 *
 * The order is stated rather than implied, because two of the four steps fail
 * quietly when they are done early. Copying the webhook address before saving
 * hands NoHoldPay an address this shop has not minted a token for, and testing
 * before saving tests a key that was not kept.
 *
 * ESCAPING. Back-office Smarty does NOT autoescape - only the front office does
 * - so any value rendered here would have to be escaped explicitly at the sink
 * with escape:'html':'UTF-8'. This template renders no values at all.
 *
 * The copy is deliberately untranslated, matching the other NoHoldPay panels on
 * this page. These are the sentences a merchant pastes into a support
 * conversation.
 *
 * Author    NoHoldPay
 * Copyright NoHoldPay
 * License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 *}
<div class="panel nhp-start">

    <div class="panel-heading">
        <i class="icon-flag-checkered"></i>
        Getting started
    </div>

    <p class="nhp-intro">
        Four steps, in this order. Nothing on this page takes a payment until all four are done.
    </p>

    <ol class="nhp-steps">
        <li>Create an API key in your NoHoldPay dashboard and copy the webhook secret it gives you.</li>
        <li>Paste both into the NoHoldPay account panel below, then press Save.</li>
        <li>
            Copy the webhook address further down this page into your NoHoldPay dashboard. It is how NoHoldPay
            tells this shop that a payment confirmed.
        </li>
        <li>
            Press Test connection and Test webhook URL. They prove opposite directions and fail for unrelated
            reasons, so run both.
        </li>
    </ol>
</div>
