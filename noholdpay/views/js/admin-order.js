/*
 * The Check with NoHoldPay button on the back-office order page.
 *
 * FOUR THINGS HERE ARE DELIBERATE.
 *
 * The request is a POST, never a link. This action can record a payment against
 * an order, and a browser is allowed to follow a link on its own - prefetching
 * one would credit an order nobody clicked.
 *
 * It posts to this module's configuration page rather than to the order page,
 * because that is the one back-office address that reaches this module's own
 * code on both PrestaShop majors. TWO different tokens are involved and they
 * are not interchangeable: PrestaShop's own token is already in the address, and
 * the shop checks it before any module code runs, while the token in the body is
 * this module's own and is what the module compares. PrestaShop 9 randomizes its
 * token on every call, so a comparison against that one could never pass.
 *
 * The button disables itself while the request is in flight. Two clicks would
 * not double-credit - the payment lock and the credit ledger both refuse that -
 * but the second answer would arrive as a confusing "already recorded" for an
 * action the merchant thinks they only took once.
 *
 * Every answer is written with textContent, never innerHTML. The message can
 * quote what NoHoldPay said, and that is not ours to trust as markup.
 *
 * Written without arrow functions, template literals or fetch, so it runs in
 * whatever browser the merchant's back office is open in.
 *
 * Author    NoHoldPay
 * Copyright NoHoldPay
 * License   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */
(function () {
    'use strict';

    var panel = document.getElementById('nhp-order-panel');
    if (!panel) {
        return;
    }

    var button = document.getElementById('nhp-reverify');
    var result = document.getElementById('nhp-reverify-result');
    if (!button) {
        return;
    }

    function say(message, ok) {
        if (!result) {
            return;
        }
        result.textContent = message;
        result.className = ok ? 'nhp-result nhp-result-ok' : 'nhp-result nhp-result-bad';
    }

    function field(name, value) {
        return encodeURIComponent(name) + '=' + encodeURIComponent(value);
    }

    button.addEventListener('click', function () {
        var url = panel.getAttribute('data-nhp-url');
        var token = panel.getAttribute('data-nhp-token');

        if (!url || !token) {
            say('This page has expired. Reload it and try again.', false);
            return;
        }

        var body = field(panel.getAttribute('data-nhp-action-field'), panel.getAttribute('data-nhp-action'))
            + '&' + field(panel.getAttribute('data-nhp-token-field'), token)
            + '&' + field(panel.getAttribute('data-nhp-order-field'), panel.getAttribute('data-nhp-order'));

        button.disabled = true;
        say('Asking NoHoldPay...', true);

        var request = new XMLHttpRequest();
        request.open('POST', url, true);
        request.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        request.onreadystatechange = function () {
            if (request.readyState !== 4) {
                return;
            }
            button.disabled = false;

            var answer = null;
            try {
                answer = JSON.parse(request.responseText);
            } catch (error) {
                answer = null;
            }

            if (!answer || typeof answer.message !== 'string') {
                say(
                    'The shop answered with something this page could not read. Nothing about the payment '
                        + 'has changed by itself. Check the browser console and your server error log.',
                    false
                );
                return;
            }

            say(answer.message, answer.ok === true);
        };

        request.send(body);
    });
}());
