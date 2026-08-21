{*
 * The merchant's view of one NoHoldPay payment, on the order it belongs to.
 *
 * A MERCHANT OPENING AN ORDER ASKS ONE QUESTION. The panel answers it first, in
 * a sentence of its own, and offers the one action that can change the answer.
 * Everything else is reference material and sits inside a disclosure. Nothing
 * has been dropped - the facts table, the delivery log and the linked orders are
 * all one click away - but a screen that leads with ten rows of grey makes the
 * merchant find the answer instead of reading it.
 *
 * THE DISCLOSURE IS THE BROWSER'S OWN. A details element needs no script, so the
 * panel opens and closes on a back office with JavaScript turned off, which is
 * also the state it is in when a script somewhere else on the order page throws.
 *
 * ESCAPING. Back-office Smarty does NOT autoescape - only the front office does
 * - so every value here is escaped explicitly at the sink with
 * escape:'html':'UTF-8'. That includes everything the API sent and everything
 * the merchant typed. The copy in this panel is authored English rather than
 * translated, for the same reason the self-check panel's is: these are the lines
 * a merchant pastes into a support conversation.
 *
 * CRYPTO FIGURES ARE ABSENT HERE ON PURPOSE. Crypto travels in the smallest unit
 * and the decimal count lives on the coin record, so a figure without its
 * display companion can read six orders of magnitude out. Every figure on this
 * panel is FIAT, taken from the quote this module froze before the payment was
 * created, and fiat carries no companion and needs none.
 *
 * ONE CART CAN BE SEVERAL ORDERS. Core creates one order per package under a
 * single shared reference, so a payment that correctly credited two orders looks
 * like a double payment unless the merchant can see both. That list is therefore
 * kept - and shown only when there IS more than one, because on the ordinary
 * single-order case it explains a situation the merchant is not in.
 *
 * Author    NoHoldPay
 * Copyright NoHoldPay
 * License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 *}
<link rel="stylesheet" type="text/css"
      href="{$nhp_module_uri|escape:'html':'UTF-8'}views/css/admin.css?v={$nhp_asset_version|escape:'html':'UTF-8'}">

<div class="panel nhp-order-panel"
     id="nhp-order-panel"
     data-nhp-url="{$nhp_reverify_url|escape:'html':'UTF-8'}"
     data-nhp-action-field="{$nhp_action_field|escape:'html':'UTF-8'}"
     data-nhp-action="{$nhp_action_reverify|escape:'html':'UTF-8'}"
     data-nhp-token-field="{$nhp_token_field|escape:'html':'UTF-8'}"
     data-nhp-token="{$nhp_token|escape:'html':'UTF-8'}"
     data-nhp-order-field="{$nhp_order_field|escape:'html':'UTF-8'}"
     data-nhp-order="{$nhp_id_order|escape:'html':'UTF-8'}">

    <div class="panel-heading">
        <i class="icon-money"></i>
        NoHoldPay payment
    </div>

    <p class="nhp-answer nhp-answer-{$nhp_stage|escape:'html':'UTF-8'}">
        {$nhp_answer|escape:'html':'UTF-8'}
    </p>

    {if $nhp_quote_amount || $nhp_applied || $nhp_expired || $nhp_expires}
        <p class="nhp-answer-line">
            {if $nhp_quote_amount}
                {$nhp_quote_amount|escape:'html':'UTF-8'} {$nhp_quote_currency|escape:'html':'UTF-8'}.
            {/if}
            {if $nhp_applied}
                Recorded {$nhp_applied|escape:'html':'UTF-8'}.
            {elseif $nhp_expired}
                Window closed {$nhp_expired|escape:'html':'UTF-8'}.
            {elseif $nhp_expires}
                {if $nhp_window_past}
                    Payment window closed {$nhp_expires|escape:'html':'UTF-8'}.
                {else}
                    Payment window ends {$nhp_expires|escape:'html':'UTF-8'}.
                {/if}
            {/if}
        </p>
    {/if}

    {if $nhp_failure_banner}
        <p class="alert alert-warning nhp-failure">
            {if $nhp_failure_title}
                {$nhp_failure_title|escape:'html':'UTF-8'}{if $nhp_failure_at}, {$nhp_failure_at|escape:'html':'UTF-8'}{/if}.
                The NoHoldPay configuration page explains what to check.
            {else}
                The last check on this payment did not complete{if $nhp_failure_at} on {$nhp_failure_at|escape:'html':'UTF-8'}{/if}.
                Payment details below has the code for NoHoldPay support.
            {/if}
        </p>
    {/if}

    {if $nhp_reverify_url}
        <p class="nhp-action">
            <button type="button" class="btn btn-default" id="nhp-reverify">Check with NoHoldPay</button>
            <span class="nhp-result" id="nhp-reverify-result"></span>
        </p>
        <p class="nhp-detail">
            {if $nhp_applied}
                Already recorded. Pressing this only asks NoHoldPay again and changes nothing.
            {else}
                Asks NoHoldPay again and records the payment if it confirms one.
            {/if}
        </p>
    {else}
        <p class="alert alert-warning">
            This button needs the address of the NoHoldPay configuration page and it could not be built.
            Open Modules, find NoHoldPay and configure it from there instead.
        </p>
    {/if}

    <details class="nhp-order-details">
        <summary>Payment details</summary>

        <table class="table nhp-facts">
            <tbody>
                <tr>
                    <th>Payment</th>
                    <td class="nhp-mono">
                        {if $nhp_payment_id}{$nhp_payment_id|escape:'html':'UTF-8'}{else}not created{/if}
                    </td>
                </tr>
                <tr>
                    <th>Mode</th>
                    <td>{if $nhp_mode}{$nhp_mode|escape:'html':'UTF-8'}{else}unknown{/if}</td>
                </tr>
                <tr>
                    <th>Quoted</th>
                    <td>
                        {if $nhp_quote_amount}
                            {$nhp_quote_amount|escape:'html':'UTF-8'} {$nhp_quote_currency|escape:'html':'UTF-8'}
                        {else}
                            unreadable
                        {/if}
                    </td>
                </tr>
                <tr>
                    <th>Sent as</th>
                    <td class="nhp-mono">{$nhp_order_id|escape:'html':'UTF-8'}</td>
                </tr>
                <tr>
                    <th>Order reference</th>
                    <td class="nhp-mono">{$nhp_reference|escape:'html':'UTF-8'}</td>
                </tr>
                <tr>
                    <th>Status</th>
                    <td>{if $nhp_status}{$nhp_status|escape:'html':'UTF-8'}{else}not reported yet{/if}</td>
                </tr>
                {if $nhp_failure_code}
                    <tr>
                        <th>Last diagnostic</th>
                        <td class="nhp-mono">{$nhp_failure_code|escape:'html':'UTF-8'}</td>
                    </tr>
                {/if}
                <tr>
                    <th>Created</th>
                    <td>{$nhp_created|escape:'html':'UTF-8'}</td>
                </tr>
                <tr>
                    <th>Payment window ends</th>
                    <td>{if $nhp_expires}{$nhp_expires|escape:'html':'UTF-8'}{else}not reported{/if}</td>
                </tr>
                {if $nhp_expired}
                    <tr>
                        <th>Window closed</th>
                        <td>{$nhp_expired|escape:'html':'UTF-8'}</td>
                    </tr>
                {/if}
                <tr>
                    <th>Recorded</th>
                    <td>{if $nhp_applied}{$nhp_applied|escape:'html':'UTF-8'}{else}not recorded{/if}</td>
                </tr>
                {if $nhp_checkout_url}
                    <tr>
                        <th>Payment page</th>
                        <td>
                            <a href="{$nhp_checkout_url|escape:'html':'UTF-8'}" target="_blank"
                               rel="noopener noreferrer">{$nhp_checkout_url|escape:'html':'UTF-8'}</a>
                        </td>
                    </tr>
                {/if}
            </tbody>
        </table>

        {if $nhp_orders_count > 1}
            <h4 class="nhp-heading">Orders this payment covers</h4>
            <p class="nhp-detail">
                This basket shipped in more than one package, so it produced an order per package. One
                payment covers all of them.
            </p>

            <table class="table nhp-orders">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Recorded</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach from=$nhp_orders item=nhp_order}
                        <tr{if $nhp_order.current} class="nhp-current"{/if}>
                            <td>
                                {$nhp_order.id|escape:'html':'UTF-8'}{if $nhp_order.current} (this one){/if}
                            </td>
                            <td>
                                {if $nhp_order.credited}
                                    {$nhp_order.credited|escape:'html':'UTF-8'}
                                    {$nhp_quote_currency|escape:'html':'UTF-8'}
                                {else}
                                    nothing recorded
                                {/if}
                            </td>
                        </tr>
                    {/foreach}
                </tbody>
            </table>
        {elseif !$nhp_orders_count}
            <p class="nhp-detail">
                The orders this payment covers could not be read from this shop's own records.
            </p>
        {/if}

        <h4 class="nhp-heading">What NoHoldPay has sent</h4>
        {if $nhp_deliveries}
            <table class="table nhp-deliveries">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Event</th>
                        <th>Outcome</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach from=$nhp_deliveries item=nhp_delivery}
                        <tr>
                            <td>{$nhp_delivery.date|escape:'html':'UTF-8'}</td>
                            <td>{$nhp_delivery.event|escape:'html':'UTF-8'}</td>
                            <td>{$nhp_delivery.verdict|escape:'html':'UTF-8'}</td>
                        </tr>
                    {/foreach}
                </tbody>
            </table>
        {else}
            <p class="nhp-detail">
                Nothing has arrived from NoHoldPay for this payment yet. That is normal until the buyer pays.
            </p>
        {/if}
    </details>
</div>

<script type="text/javascript"
        src="{$nhp_module_uri|escape:'html':'UTF-8'}views/js/admin-order.js?v={$nhp_asset_version|escape:'html':'UTF-8'}"></script>
