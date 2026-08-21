/*
 * Back-office behaviour for the NoHoldPay configuration panel.
 *
 * Three buttons, and nothing else. Copying the webhook address, one read-only
 * connection test against NoHoldPay, and one call to this shop's own webhook
 * address to prove that anything at all can reach it.
 *
 * THREE THINGS HERE ARE DELIBERATE.
 *
 * Every element outside this panel is looked up when a button is clicked, never
 * when the script loads. The value that matters is whatever the merchant has
 * typed at the moment they press the button, and a lookup at load time would
 * send whatever was in the field when the page arrived.
 *
 * The request goes to the page's own address, so it carries the same
 * back-office session and page token that served the page. The server checks
 * that token again and checks the employee's permissions before it does
 * anything.
 *
 * Every answer is written with textContent, never innerHTML. The message can
 * name a host or quote what the API said, and neither is ours to trust as
 * markup.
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

    var panel = document.getElementById('nhp-panel');
    if (!panel) {
        return;
    }

    // Refresh the Module Manager tile's cached logo, once, on the way past.
    //
    // Core builds that tile's image address as a bare modules/<name>/logo.png
    // with no version on it, on every supported major, so a merchant who updates
    // this module keeps seeing the previous logo until their browser's copy
    // expires. The module's own .htaccess makes Apache revalidate it; this is
    // the half that covers a server which ignores .htaccess, and the half that
    // repairs a copy already sitting in the merchant's browser, which no server
    // header can reach.
    //
    // cache: 'reload' is what does the work. It skips the cached copy, goes to
    // the network and REPLACES the stored entry, so the next Module Manager page
    // draws the new file from the same unchanged address. A query parameter
    // would only fill a second cache entry nothing ever asks for.
    //
    // Cosmetic and entirely optional, so it is feature-detected and its failures
    // are swallowed. A browser without fetch, or a request that does not
    // complete, leaves a merchant looking at an old picture until the header
    // above expires it. Nothing else on this page depends on it.
    if (window.fetch && panel.getAttribute('data-nhp-logo')) {
        try {
            window.fetch(panel.getAttribute('data-nhp-logo'), {
                cache: 'reload',
                credentials: 'same-origin'
            })['catch'](function () {});
        } catch (e) {
            // A browser that has fetch but refuses this call is not a problem
            // worth reporting on a settings page.
        }
    }

    function valueOfField(name) {
        if (!name) {
            return '';
        }
        var nodes = document.getElementsByName(name);
        if (!nodes || !nodes.length) {
            return '';
        }
        return nodes[0].value || '';
    }

    function say(node, message, ok) {
        if (!node) {
            return;
        }
        node.textContent = message;
        node.className = ok ? 'nhp-result nhp-result-ok' : 'nhp-result nhp-result-bad';
    }

    var copyButton = document.getElementById('nhp-copy');
    var copySaid = document.getElementById('nhp-copy-said');

    // Its own writer rather than say() above, because this message lives in a
    // block that already holds its height under the address field. say() swaps
    // the class for the result classes, which carry no height of their own, and
    // the block would collapse the moment it spoke.
    function saidCopy(message, ok) {
        if (!copySaid) {
            return;
        }
        copySaid.textContent = message;
        copySaid.className = ok ? 'nhp-copy-said' : 'nhp-copy-said nhp-copy-said-bad';
    }

    if (copyButton) {
        copyButton.addEventListener('click', function () {
            var field = document.getElementById('nhp-webhook-url');
            if (!field) {
                return;
            }

            var copied = false;
            field.focus();
            field.select();
            try {
                copied = document.execCommand('copy');
            } catch (error) {
                copied = false;
            }

            if (!copied && navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(field.value).then(function () {
                    saidCopy('Copied.', true);
                }, function () {
                    saidCopy('Could not copy. Select the address and copy it by hand.', false);
                });
                return;
            }

            saidCopy(
                copied ? 'Copied.' : 'Could not copy. Select the address and copy it by hand.',
                copied
            );
        });
    }

    /**
     * Send one of this panel's buttons and write its answer.
     *
     * Shared by both buttons rather than copied, because the part that is easy
     * to get wrong is the same in both: the page token has to be read at click
     * time from the panel, an unreadable answer has to be distinguishable from a
     * refusal, and the button has to be re-enabled on EVERY exit path including
     * the ones that failed.
     *
     * extra is a list of field names to send along with their current values,
     * read when the button is clicked and never when the script loads. The value
     * that matters is whatever the merchant has typed at the moment they press
     * the button, and a lookup at load time would send whatever was in the field
     * when the page arrived.
     */
    function ask(button, resultNode, actionName, extra, pendingText) {
        var actionField = panel.getAttribute('data-nhp-action-field');
        var tokenField = panel.getAttribute('data-nhp-token-field');
        var token = panel.getAttribute('data-nhp-token');
        var action = panel.getAttribute(actionName);
        var body;
        var i;
        var name;

        if (!token || !action) {
            say(resultNode, 'This page has expired. Reload it and try again.', false);
            return;
        }

        body = encodeURIComponent(actionField) + '=' + encodeURIComponent(action)
            + '&' + encodeURIComponent(tokenField) + '=' + encodeURIComponent(token);

        for (i = 0; i < extra.length; i = i + 1) {
            name = panel.getAttribute(extra[i]);
            if (!name) {
                continue;
            }
            body = body + '&' + encodeURIComponent(name) + '=' + encodeURIComponent(valueOfField(name));
        }

        button.disabled = true;
        say(resultNode, pendingText, true);

        var request = new XMLHttpRequest();
        request.open('POST', window.location.href, true);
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
                    resultNode,
                    'The shop answered with something this page could not read. Check the browser console and '
                        + 'your server error log.',
                    false
                );
                return;
            }

            say(resultNode, answer.message, answer.ok === true);
        };

        request.send(body);
    }

    var testButton = document.getElementById('nhp-test');
    var testResult = document.getElementById('nhp-test-result');
    if (testButton) {
        testButton.addEventListener('click', function () {
            ask(
                testButton,
                testResult,
                'data-nhp-action',
                ['data-nhp-key-field', 'data-nhp-base-field'],
                'Asking NoHoldPay...'
            );
        });
    }

    // The webhook test sends no field from the form. It calls the address this
    // shop already built and stored, because the address a merchant needs proven
    // is the one they pasted into their NoHoldPay dashboard, not one assembled
    // out of whatever is typed in the form at this moment.
    var webhookButton = document.getElementById('nhp-webhook-test');
    var webhookResult = document.getElementById('nhp-webhook-result');
    if (webhookButton) {
        webhookButton.addEventListener('click', function () {
            ask(
                webhookButton,
                webhookResult,
                'data-nhp-action-webhook',
                [],
                'Calling this shop webhook address...'
            );
        });
    }
}());
