{*
 * The half of the NoHoldPay self-check that is evidence.
 *
 * The summary counts the WHOLE list rather than the rows shown here, because it
 * answers "what did this module check". Anything that is not a pass is reported
 * in the attention panel above the settings form and is deliberately not
 * repeated here.
 *
 * DISCLOSURE. The passing rows sit inside a details element, which is valid
 * markup in this template because it is ours to control, and the summary carries
 * the count so nothing is hidden without being announced. The same treatment was
 * deliberately NOT applied to the field help in the settings form: core renders
 * that inside a paragraph, which the HTML parser closes at a details element, and
 * a collapsed details element is not reliably found by browser find-in-page.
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
<div class="panel nhp-evidence">

    <div class="panel-heading">
        <i class="icon-list-ul"></i>
        What was checked
    </div>

    <p class="nhp-summary {if $nhp_summary.ok}nhp-summary-ok{else}nhp-summary-bad{/if}">
        {$nhp_summary.total|escape:'html':'UTF-8'} checks run.
        {$nhp_summary.passed|escape:'html':'UTF-8'} passed,
        {$nhp_summary.warned|escape:'html':'UTF-8'} worth reviewing,
        {$nhp_summary.failed|escape:'html':'UTF-8'} stopping payments.
    </p>

    <p class="nhp-intro">
        A payment method can be installed, enabled and correctly configured and still not appear at your
        checkout, for several independent reasons that all look identical to a buyer. Every reason this
        module can detect is listed here.
    </p>

    {if $nhp_passing}
        <details class="nhp-evidence-details">
            <summary>Show the {$nhp_passing_count|escape:'html':'UTF-8'} checks that passed</summary>
            <ul class="nhp-checks">
                {foreach from=$nhp_passing item=nhp_check}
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
        </details>
    {/if}

    <p class="nhp-detail nhp-support-line">
        NoHoldPay {$nhp_version|escape:'html':'UTF-8'},
        PrestaShop {$nhp_ps_version|escape:'html':'UTF-8'},
        PHP {$nhp_php_version|escape:'html':'UTF-8'}.
        Include this line if you contact support.
    </p>
</div>
