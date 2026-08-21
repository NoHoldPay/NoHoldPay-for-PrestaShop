{*
 * The way back to a payment the buyer left.
 *
 * PrestaShop has no pay-for-an-existing-order flow: its order controller works
 * from carts, and creating the order is what froze this buyer's cart. So this
 * anchor is the only route back to the address they were meant to pay, and the
 * module renders it ONLY while that payment is live, unsettled and not past its
 * expiry - a link to a dead checkout is how a buyer pays into nothing.
 *
 * The address is the one the API returned, stored verbatim, with its scheme
 * proven http or https before it reached this template. Escaping alone would
 * leave a javascript: address harmless in the markup and perfectly functional
 * when clicked.
 *
 * Author    NoHoldPay
 * Copyright NoHoldPay
 * License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 *}
<link rel="stylesheet" type="text/css"
      href="{$nhp_module_uri|escape:'html':'UTF-8'}views/css/front.css?v={$nhp_asset_version|escape:'html':'UTF-8'}">

<div class="nhp-resume">
    <h4 class="nhp-resume-title">{$nhp_stage_title|escape:'html':'UTF-8'}</h4>

    <p class="nhp-resume-guidance">{$nhp_guidance|escape:'html':'UTF-8'}</p>

    <p class="nhp-resume-action">
        <a class="btn btn-primary" rel="noopener noreferrer"
           href="{$nhp_resume_url|escape:'html':'UTF-8'}">{$nhp_resume_label|escape:'html':'UTF-8'}</a>
    </p>
</div>
