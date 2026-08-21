{*
 * The NoHoldPay webhook address and the two connection tests.
 *
 * This panel is where the script lives. Everything it needs is carried on the
 * root element below - the page token, the action names and the two field names
 * it reads at click time - so it finds one element by id and takes the rest off
 * its attributes. That is why the buttons are a panel of their own rather than a
 * section of the settings form, which core renders and which has nowhere to put
 * them.
 *
 * The settings form is rendered ABOVE this panel, which is the order the work
 * happens in: paste the credentials, save, then copy the address out and test
 * both directions. The script reads the form's fields when a button is clicked
 * rather than when it loads, so nothing here depends on being rendered first.
 *
 * ESCAPING. Back-office Smarty does NOT autoescape - only the front office
 * does - so every value here is escaped explicitly at the sink with
 * escape:'html':'UTF-8'. A trans() result must never be wrapped in an escaper,
 * because trans() escapes on PrestaShop 8 and does not on PrestaShop 9, and
 * escaping the PrestaShop 8 output again turns an ampersand into visible markup.
 *
 * The copy in this panel is deliberately untranslated. These are the sentences
 * a merchant pastes into a support conversation, and one language keeps them
 * legible to whoever reads them. The settings form above is translated normally.
 *
 * Author    NoHoldPay
 * Copyright NoHoldPay
 * License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 *}
<div class="panel nhp-panel"
     id="nhp-panel"
     data-nhp-action-field="{$nhp_action_field|escape:'html':'UTF-8'}"
     data-nhp-action="{$nhp_action_test|escape:'html':'UTF-8'}"
     data-nhp-action-webhook="{$nhp_action_webhook|escape:'html':'UTF-8'}"
     data-nhp-token-field="{$nhp_token_field|escape:'html':'UTF-8'}"
     data-nhp-token="{$nhp_token|escape:'html':'UTF-8'}"
     data-nhp-key-field="{$nhp_key_field|escape:'html':'UTF-8'}"
     data-nhp-base-field="{$nhp_base_field|escape:'html':'UTF-8'}"
     data-nhp-logo="{$nhp_logo_url|escape:'html':'UTF-8'}">

    <div class="panel-heading">
        <i class="icon-plug"></i>
        Webhook address and connection tests
    </div>

    <h4 class="nhp-heading">Webhook address</h4>
    <p class="nhp-detail">
        Paste this into your NoHoldPay dashboard. It is how NoHoldPay tells this shop that a payment
        confirmed. It carries a token unique to this shop, so treat it as private.
    </p>

    {if $nhp_webhook_url}
        {*
         * The back office ships Bootstrap 3, so input-group with an
         * input-group-btn is the markup it already draws a field-and-button pair
         * with. That is what joins the two into one control instead of leaving
         * them stacked.
         *
         * The confirmation is a block of its own UNDER the group, and it is on
         * the page before it says anything. A message that appears beside the
         * button pushes the layout sideways at the moment the merchant is
         * reading it, so this one is given its height up front in the stylesheet
         * and only ever fills in.
         *}
        <div class="input-group nhp-copy-row">
            <input type="text" class="form-control nhp-url" id="nhp-webhook-url" readonly
                   value="{$nhp_webhook_url|escape:'html':'UTF-8'}">
            <span class="input-group-btn">
                <button type="button" class="btn btn-default" id="nhp-copy">Copy</button>
            </span>
        </div>
        <p class="nhp-copy-said" id="nhp-copy-said" role="status" aria-live="polite"></p>
    {else}
        <p class="alert alert-danger">
            The webhook address could not be built, because the token this shop signs it with is missing.
            Reinstall the module to mint one. Existing orders and payment history are not touched.
        </p>
    {/if}

    <hr>

    <h4 class="nhp-heading">Connection tests</h4>
    <p class="nhp-detail">
        Two directions, and they fail for unrelated reasons. The first proves this shop can reach NoHoldPay.
        The second proves NoHoldPay can reach this shop, which is the half that goes wrong far more often and
        the half that looks exactly like a wrong secret from in here.
    </p>

    <p class="nhp-detail">
        Test connection sends one read-only request to NoHoldPay using the key currently typed in the form
        above, so you can prove a key before you save it. Leave the key field blank to test the key already
        stored. Nothing is created and no payment is minted.
    </p>

    <p>
        <button type="button" class="btn btn-default" id="nhp-test">Test connection</button>
        <span class="nhp-result" id="nhp-test-result"></span>
    </p>

    <p class="nhp-detail">
        Test webhook URL calls the webhook address above from this shop and reports what answered. It takes
        the same path a real payment notification takes, it carries no secret and it records nothing. Use it
        whenever orders sit waiting for payment that you know was sent.
    </p>

    <p>
        <button type="button" class="btn btn-default" id="nhp-webhook-test">Test webhook URL</button>
        <span class="nhp-result" id="nhp-webhook-result"></span>
    </p>
</div>

<script type="text/javascript"
        src="{$nhp_module_uri|escape:'html':'UTF-8'}views/js/admin.js?v={$nhp_asset_version|escape:'html':'UTF-8'}"></script>
