{*
 * The NoHoldPay coin-group builder.
 *
 * A group is a named subset of the coins your API key allows, shown to the
 * buyer as its own payment option. Every group here becomes one radio button on
 * the checkout, in the order this table shows.
 *
 * ESCAPING. Back-office Smarty does NOT autoescape - only the front office does
 * - so every value is escaped explicitly at the sink with escape:'html':'UTF-8'.
 * That matters more here than anywhere else in the module, because every value
 * in this panel is merchant text that was deliberately stored byte for byte,
 * angle brackets and all. It reaches the browser twice, once as visible text and
 * once as a data attribute the editor reads, and both copies go through the same
 * escaper.
 *
 * The copy is deliberately untranslated, matching the other NoHoldPay panels on
 * this page. These are the sentences a merchant pastes into a support conversation.
 *
 * Author    NoHoldPay
 * Copyright NoHoldPay
 * License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 *}
<div class="panel nhp-groups"
     id="nhp-groups"
     data-nhp-action-field="{$nhp_group_action_field|escape:'html':'UTF-8'}"
     data-nhp-token-field="{$nhp_group_token_field|escape:'html':'UTF-8'}"
     data-nhp-token="{$nhp_group_token|escape:'html':'UTF-8'}"
     data-nhp-action-save="{$nhp_group_action_save|escape:'html':'UTF-8'}"
     data-nhp-action-delete="{$nhp_group_action_delete|escape:'html':'UTF-8'}"
     data-nhp-action-toggle="{$nhp_group_action_toggle|escape:'html':'UTF-8'}"
     data-nhp-action-order="{$nhp_group_action_order|escape:'html':'UTF-8'}"
     data-nhp-field-id="{$nhp_group_fields.id|escape:'html':'UTF-8'}"
     data-nhp-field-name="{$nhp_group_fields.name|escape:'html':'UTF-8'}"
     data-nhp-field-description="{$nhp_group_fields.description|escape:'html':'UTF-8'}"
     data-nhp-field-logo="{$nhp_group_fields.logo|escape:'html':'UTF-8'}"
     data-nhp-field-tokens="{$nhp_group_fields.tokens|escape:'html':'UTF-8'}"
     data-nhp-field-default="{$nhp_group_fields.default|escape:'html':'UTF-8'}"
     data-nhp-field-minimum="{$nhp_group_fields.minimum|escape:'html':'UTF-8'}"
     data-nhp-field-restrict="{$nhp_group_fields.restrict|escape:'html':'UTF-8'}"
     data-nhp-field-enabled="{$nhp_group_fields.enabled|escape:'html':'UTF-8'}"
     data-nhp-field-order="{$nhp_group_fields.order|escape:'html':'UTF-8'}">

    <div class="panel-heading">
        <i class="icon-tags"></i>
        NoHoldPay coin groups
    </div>

    <p class="nhp-intro">
        A coin group is a named set of coins shown to the buyer as its own payment option. Without groups
        your buyers see one crypto option offering every coin your API key allows. With groups they see one
        option per group, in the order below, and a group can be restricted so that only its own coins are
        payable.
    </p>

    {if !$nhp_groups_readable}
        <p class="alert alert-danger">
            The coin groups could not be read for this shop, so this panel cannot show them and cannot change
            them. The database structure check in the self-check on this page usually explains why. Nothing has been
            lost.
        </p>
    {else}
        {if !$nhp_catch_all}
            <p class="alert alert-warning">
                The ungrouped option is switched off, so buyers see only the groups below. If none of them can
                be offered, your shop has no crypto payment method at all and the buyer is told nothing. The
                switch is called Ungrouped payment option, in the NoHoldPay account panel above.
            </p>
        {/if}

        {if $nhp_groups}
            <table class="table nhp-group-table" id="nhp-group-table">
                <thead>
                    <tr>
                        <th class="nhp-col-order">Order</th>
                        <th>Group</th>
                        <th>Coins</th>
                        <th>Shown to buyers</th>
                        <th class="nhp-col-actions"></th>
                    </tr>
                </thead>
                <tbody id="nhp-group-rows">
                    {foreach from=$nhp_groups item=nhp_group}
                        <tr class="nhp-group-row nhp-group-{$nhp_group.status|escape:'html':'UTF-8'}"
                            data-nhp-g-id="{$nhp_group.id_group|escape:'html':'UTF-8'}"
                            data-nhp-g-name="{$nhp_group.name|escape:'html':'UTF-8'}"
                            data-nhp-g-description="{$nhp_group.description|escape:'html':'UTF-8'}"
                            data-nhp-g-logo="{$nhp_group.logo_url|escape:'html':'UTF-8'}"
                            data-nhp-g-tokens="{$nhp_group.tokens_csv|escape:'html':'UTF-8'}"
                            data-nhp-g-default="{$nhp_group.default_token|escape:'html':'UTF-8'}"
                            data-nhp-g-minimum="{$nhp_group.minimum|escape:'html':'UTF-8'}"
                            data-nhp-g-restrict="{if $nhp_group.restrict}1{else}0{/if}"
                            data-nhp-g-enabled="{if $nhp_group.enabled}1{else}0{/if}">
                            <td class="nhp-col-order">
                                {if $nhp_group.actionable}
                                    <button type="button" class="btn btn-default nhp-group-up"
                                            title="Move up">Up</button>
                                    <button type="button" class="btn btn-default nhp-group-down"
                                            title="Move down">Down</button>
                                {/if}
                            </td>
                            <td>
                                <strong>{$nhp_group.label|escape:'html':'UTF-8'}</strong>
                                {if $nhp_group.description}
                                    <span class="nhp-group-desc">
                                        {$nhp_group.description|escape:'html':'UTF-8'}
                                    </span>
                                {/if}
                            </td>
                            <td>
                                <code class="nhp-group-tokens">
                                    {$nhp_group.tokens_csv|escape:'html':'UTF-8'}
                                </code>
                                <span class="nhp-group-rule">
                                    {if $nhp_group.restrict}
                                        Only these coins are payable.
                                    {else}
                                        Every coin your key allows is payable.
                                        {if $nhp_group.default_token}
                                            The checkout opens on
                                            {$nhp_group.default_token|escape:'html':'UTF-8'}.
                                        {/if}
                                    {/if}
                                </span>
                            </td>
                            <td>{$nhp_group.status_text|escape:'html':'UTF-8'}</td>
                            <td class="nhp-col-actions">
                                {if $nhp_group.actionable}
                                    <button type="button" class="btn btn-default nhp-group-edit">Edit</button>
                                    <button type="button" class="btn btn-default nhp-group-toggle">
                                        {if $nhp_group.enabled}Switch off{else}Switch on{/if}
                                    </button>
                                    <button type="button" class="btn btn-default nhp-group-delete">Delete</button>
                                {/if}
                            </td>
                        </tr>
                    {/foreach}
                </tbody>
            </table>

            <p class="nhp-detail">
                Deleting a group does not touch payments already taken under it. Buyers who are mid-checkout on
                a group you delete keep the address they were given.
            </p>
        {else}
            <p class="nhp-detail">
                No coin group is defined on this shop yet.
            </p>
        {/if}

        <p>
            <button type="button" class="btn btn-default" id="nhp-group-add">Add a group</button>
            <span class="nhp-result" id="nhp-group-list-result"></span>
        </p>

        <div class="nhp-group-editor" id="nhp-group-editor">
            <h4 class="nhp-heading" id="nhp-group-editor-title">Add a group</h4>

            <div class="form-group">
                <label for="nhp-group-name">Name</label>
                <input type="text" class="form-control" id="nhp-group-name" maxlength="64">
                <p class="help-block">
                    What the buyer sees on the checkout, such as Bitcoin and Litecoin, or Stablecoins.
                </p>
            </div>

            <div class="form-group">
                <label for="nhp-group-description">Description</label>
                <input type="text" class="form-control" id="nhp-group-description" maxlength="255">
                <p class="help-block">
                    Optional. One line shown under the option once the buyer picks it, such as which coins it
                    covers or how long it usually takes to confirm.
                </p>
            </div>

            <div class="form-group">
                <label for="nhp-group-tokens">Coins</label>
                <textarea class="form-control" id="nhp-group-tokens" rows="3"></textarea>
                <p class="help-block">
                    One coin per line, or separated by commas, each written as CHAIN:COIN in capitals.
                    Examples: BTC:BTC, ETH:USDC, TRX:USDT. Use the pairs your NoHoldPay dashboard lists.
                </p>
            </div>

            <div class="form-group">
                <label>
                    <input type="checkbox" id="nhp-group-restrict" checked>
                    Only let buyers pay with these coins
                </label>
                <p class="help-block">
                    On, the hosted checkout refuses every other coin. Off, the coins above only decide which
                    coin the checkout opens on and the buyer may switch to anything your API key allows.
                </p>
            </div>

            <div class="form-group">
                <label for="nhp-group-default">Coin the checkout opens on</label>
                <input type="text" class="form-control fixed-width-lg" id="nhp-group-default" maxlength="65">
                <p class="help-block">
                    Optional, and it has to be one of the coins above. Leave it blank to let NoHoldPay choose.
                </p>
            </div>

            <div class="form-group">
                <label for="nhp-group-minimum">Minimum order total</label>
                <input type="text" class="form-control fixed-width-sm" id="nhp-group-minimum" maxlength="24">
                <p class="help-block">
                    Optional. Carts below this do not see this group, and the buyer is told nothing. It is
                    compared against the cart total in the cart currency with no conversion, so leave it blank
                    on a shop that sells in several currencies.
                </p>
            </div>

            <div class="form-group">
                <label for="nhp-group-logo">Logo address</label>
                <input type="text" class="form-control" id="nhp-group-logo" maxlength="500">
                <p class="help-block">
                    Optional. An http or https address of a small image shown beside the option. Leave it blank
                    to use the NoHoldPay logo.
                </p>
            </div>

            <div class="form-group">
                <label>
                    <input type="checkbox" id="nhp-group-enabled" checked>
                    Offer this group at the checkout
                </label>
            </div>

            <p>
                <button type="button" class="btn btn-primary" id="nhp-group-save">Save group</button>
                <button type="button" class="btn btn-default" id="nhp-group-cancel">Cancel</button>
                <span class="nhp-result" id="nhp-group-result"></span>
            </p>

            <input type="hidden" id="nhp-group-id" value="">
        </div>
    {/if}
</div>

<script type="text/javascript"
        src="{$nhp_group_module_uri|escape:'html':'UTF-8'}views/js/admin-groups.js?v={$nhp_group_asset_version|escape:'html':'UTF-8'}"></script>
