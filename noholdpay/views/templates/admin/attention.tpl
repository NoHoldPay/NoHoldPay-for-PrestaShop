{*
 * The half of the NoHoldPay self-check that is about attention.
 *
 * Every verdict that is not a pass, above the settings form, and nothing at all
 * when there is nothing to say. The passing rows and the sentence explaining why
 * the list exists live in the evidence panel at the foot of the page, because
 * they are a support artefact rather than a live fault.
 *
 * There is no introduction here on purpose. A merchant looking at a fault does
 * not need the essay first.
 *
 * ESCAPING. Back-office Smarty does NOT autoescape - only the front office does
 * - so every value here is escaped explicitly at the sink with
 * escape:'html':'UTF-8'. These sentences come from the module's own pure layer
 * as plain literals rather than through trans(), which is why they can be
 * escaped uniformly: a trans() result must never be wrapped in an escaper,
 * because trans() escapes on PrestaShop 8 and does not on PrestaShop 9.
 *
 * Author    NoHoldPay
 * Copyright NoHoldPay
 * License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 *}
<div class="panel nhp-attention">

    <div class="panel-heading">
        <i class="icon-warning-sign"></i>
        Needs your attention
    </div>

    <ul class="nhp-checks">
        {foreach from=$nhp_attention item=nhp_check}
            <li class="nhp-check nhp-check-{$nhp_check.status|escape:'html':'UTF-8'}">
                <span class="nhp-flag">
                    {if $nhp_check.status == 'pass'}OK{elseif $nhp_check.status == 'warn'}REVIEW{else}FIX{/if}
                </span>
                <span class="nhp-body">
                    <strong class="nhp-title">{$nhp_check.title|escape:'html':'UTF-8'}</strong>
                    <span class="nhp-detail">{$nhp_check.detail|escape:'html':'UTF-8'}</span>
                </span>
            </li>
        {/foreach}
    </ul>
</div>
