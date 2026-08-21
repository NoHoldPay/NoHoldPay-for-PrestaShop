{*
 * The "waiting for confirmations" panel on the order-confirmation page.
 *
 * The buyer has just come back from paying and needs three things: that the
 * order is real, what is happening now, and a way back to the payment page if
 * they left without paying. Nothing else belongs here.
 *
 * ESCAPING. Every value is escaped at the sink with escape:'html':'UTF-8'. On
 * the front office that modifier is a deliberate no-op - PrestaShop turns the
 * template autoescape on and overrides the modifier to return the value
 * unchanged, so escaping twice is not possible - and the same line does the real
 * work in the back office, where autoescape is off. Writing it everywhere means
 * one habit rather than two rules that differ by office.
 *
 * NO CRYPTO FIGURES. Crypto amounts travel in the smallest unit and their
 * decimal count lives on the coin record, so a figure rendered without its
 * display companion can read six orders of magnitude out. The buyer already saw
 * the real figure on the payment page, so this panel carries none at all.
 *
 * Author    NoHoldPay
 * Copyright NoHoldPay
 * License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 *}
<link rel="stylesheet" type="text/css"
      href="{$nhp_module_uri|escape:'html':'UTF-8'}views/css/front.css?v={$nhp_asset_version|escape:'html':'UTF-8'}">

<div class="nhp-return nhp-stage-{$nhp_stage|escape:'html':'UTF-8'}">
    <h4 class="nhp-return-title">{$nhp_stage_title|escape:'html':'UTF-8'}</h4>

    <p class="nhp-return-guidance">{$nhp_guidance|escape:'html':'UTF-8'}</p>

    {if $nhp_reference}
        <p class="nhp-return-reference">
            Order reference: <strong>{$nhp_reference|escape:'html':'UTF-8'}</strong>
        </p>
    {/if}

    {if $nhp_resume_url}
        <p class="nhp-return-resume">
            <a class="btn btn-primary" rel="noopener noreferrer"
               href="{$nhp_resume_url|escape:'html':'UTF-8'}">{$nhp_resume_label|escape:'html':'UTF-8'}</a>
        </p>
    {/if}
</div>
