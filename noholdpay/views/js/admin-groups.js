/*
 * Back-office behaviour for the NoHoldPay coin-group builder.
 *
 * FOUR THINGS HERE ARE DELIBERATE.
 *
 * Every request goes to the page's own address, so it carries the same
 * back-office session and the same employee-bound page token that served the
 * page. The server checks that token again and checks the employee's
 * permissions before it changes anything, exactly as it does for the three
 * buttons on the panel above.
 *
 * Every change that succeeded RELOADS the page rather than redrawing the table.
 * The table is built from merchant text, and redrawing it here would be a second
 * place that text has to be escaped - one that the reload removes entirely. It
 * also means what is on screen is always what the shop actually stored.
 *
 * Every answer is written with textContent, never innerHTML. A refusal can quote
 * what the merchant typed back at them.
 *
 * Reordering sends the WHOLE list as it now reads on screen rather than one
 * group and a direction. Two groups can share a position, and there is no answer
 * to "move this one up" when the one above it is already at the same position.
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

    var panel = document.getElementById('nhp-groups');
    if (!panel) {
        return;
    }

    var editor = document.getElementById('nhp-group-editor');
    var editorTitle = document.getElementById('nhp-group-editor-title');
    var listResult = document.getElementById('nhp-group-list-result');
    var editorResult = document.getElementById('nhp-group-result');

    var fields = {
        id: document.getElementById('nhp-group-id'),
        name: document.getElementById('nhp-group-name'),
        description: document.getElementById('nhp-group-description'),
        logo: document.getElementById('nhp-group-logo'),
        tokens: document.getElementById('nhp-group-tokens'),
        favourite: document.getElementById('nhp-group-default'),
        minimum: document.getElementById('nhp-group-minimum'),
        restrict: document.getElementById('nhp-group-restrict'),
        enabled: document.getElementById('nhp-group-enabled')
    };

    function say(node, message, ok) {
        if (!node) {
            return;
        }
        node.textContent = message;
        node.className = ok ? 'nhp-result nhp-result-ok' : 'nhp-result nhp-result-bad';
    }

    function attr(name) {
        return panel.getAttribute(name) || '';
    }

    function pair(name, value) {
        return encodeURIComponent(name) + '=' + encodeURIComponent(value);
    }

    /**
     * Send one change and act on the answer.
     *
     * The button is re-enabled on EVERY exit path including the ones that
     * failed, or a merchant whose shop answered with a 500 is left with a dead
     * panel and no way to try again.
     */
    function send(button, resultNode, action, values, pendingText) {
        var token = attr('data-nhp-token');
        var actionField = attr('data-nhp-action-field');
        var tokenField = attr('data-nhp-token-field');
        var body;
        var name;
        var request;

        if (!token || !action || !actionField || !tokenField) {
            say(resultNode, 'This page has expired. Reload it and try again.', false);
            return;
        }

        body = pair(actionField, action) + '&' + pair(tokenField, token);
        for (name in values) {
            if (Object.prototype.hasOwnProperty.call(values, name)) {
                body = body + '&' + pair(name, values[name]);
            }
        }

        if (button) {
            button.disabled = true;
        }
        say(resultNode, pendingText, true);

        request = new XMLHttpRequest();
        request.open('POST', window.location.href, true);
        request.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        request.onreadystatechange = function () {
            var answer = null;

            if (request.readyState !== 4) {
                return;
            }
            if (button) {
                button.disabled = false;
            }

            // That re-enable is unconditional, so it hands the ends of the
            // reorder list back their dead controls: a row dragged to the
            // bottom has its Down disabled by the move, and then this line
            // switches it on again the moment the answer lands. Re-deriving
            // after every answer also covers the actions that CHANGE the row
            // set - a delete can make some other row the last one.
            refreshEnds();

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

            if (answer.ok === true && answer.reload === true) {
                // A navigation and not a reload. This page can have been reached
                // by a POST, and reloading one of those asks the merchant to
                // confirm a resubmission they did not ask for.
                window.location.assign(window.location.href);
                return;
            }

            say(resultNode, answer.message, answer.ok === true);
        };

        request.send(body);
    }

    function fieldName(key) {
        return attr('data-nhp-field-' + key);
    }

    function flag(node) {
        return node && node.checked ? '1' : '0';
    }

    function valueOf(node) {
        return node && typeof node.value === 'string' ? node.value : '';
    }

    function rows() {
        var body = document.getElementById('nhp-group-rows');
        return body ? body.getElementsByTagName('tr') : [];
    }

    function rowOf(node) {
        var current = node;
        while (current && current.tagName !== 'TR') {
            current = current.parentNode;
        }
        return current;
    }

    // -----------------------------------------------------------------------
    // The editor
    // -----------------------------------------------------------------------

    function showEditor(title) {
        if (editorTitle) {
            editorTitle.textContent = title;
        }
        if (editor) {
            editor.className = 'nhp-group-editor nhp-group-editor-open';
        }
        say(editorResult, '', true);
        if (fields.name) {
            fields.name.focus();
        }
    }

    function hideEditor() {
        if (editor) {
            editor.className = 'nhp-group-editor';
        }
    }

    function set(node, value) {
        if (node) {
            node.value = value;
        }
    }

    function check(node, on) {
        if (node) {
            node.checked = on;
        }
    }

    var addButton = document.getElementById('nhp-group-add');
    if (addButton) {
        addButton.addEventListener('click', function () {
            set(fields.id, '');
            set(fields.name, '');
            set(fields.description, '');
            set(fields.logo, '');
            set(fields.tokens, '');
            set(fields.favourite, '');
            set(fields.minimum, '');
            // A new group is RESTRICTED and switched on. Restricted is the
            // safe default: a merchant who defines a named set of coins and
            // gets an option selling everything has been surprised in the one
            // direction that cannot be seen from the outside.
            check(fields.restrict, true);
            check(fields.enabled, true);
            showEditor('Add a group');
        });
    }

    var cancelButton = document.getElementById('nhp-group-cancel');
    if (cancelButton) {
        cancelButton.addEventListener('click', function () {
            hideEditor();
        });
    }

    var saveButton = document.getElementById('nhp-group-save');
    if (saveButton) {
        saveButton.addEventListener('click', function () {
            var values = {};

            values[fieldName('id')] = valueOf(fields.id);
            values[fieldName('name')] = valueOf(fields.name);
            values[fieldName('description')] = valueOf(fields.description);
            values[fieldName('logo')] = valueOf(fields.logo);
            values[fieldName('tokens')] = valueOf(fields.tokens);
            values[fieldName('default')] = valueOf(fields.favourite);
            values[fieldName('minimum')] = valueOf(fields.minimum);
            // Both flags are sent whatever they are set to. An unchecked box
            // posts nothing of its own, and a flag that simply did not arrive is
            // not the same thing as a flag the merchant turned off.
            values[fieldName('restrict')] = flag(fields.restrict);
            values[fieldName('enabled')] = flag(fields.enabled);

            send(saveButton, editorResult, attr('data-nhp-action-save'), values, 'Saving...');
        });
    }

    // -----------------------------------------------------------------------
    // The row buttons
    // -----------------------------------------------------------------------

    function bind(className, handler) {
        var nodes = panel.getElementsByClassName(className);
        var i;

        for (i = 0; i < nodes.length; i = i + 1) {
            (function (node) {
                node.addEventListener('click', function () {
                    var row = rowOf(node);
                    if (row) {
                        handler(row, node);
                    }
                });
            }(nodes[i]));
        }
    }

    bind('nhp-group-edit', function (row) {
        set(fields.id, row.getAttribute('data-nhp-g-id') || '');
        set(fields.name, row.getAttribute('data-nhp-g-name') || '');
        set(fields.description, row.getAttribute('data-nhp-g-description') || '');
        set(fields.logo, row.getAttribute('data-nhp-g-logo') || '');
        set(fields.tokens, row.getAttribute('data-nhp-g-tokens') || '');
        set(fields.favourite, row.getAttribute('data-nhp-g-default') || '');
        set(fields.minimum, row.getAttribute('data-nhp-g-minimum') || '');
        check(fields.restrict, row.getAttribute('data-nhp-g-restrict') === '1');
        check(fields.enabled, row.getAttribute('data-nhp-g-enabled') === '1');
        showEditor('Edit this group');
    });

    bind('nhp-group-toggle', function (row, button) {
        var values = {};

        values[fieldName('id')] = row.getAttribute('data-nhp-g-id') || '';
        values[fieldName('enabled')] = row.getAttribute('data-nhp-g-enabled') === '1' ? '0' : '1';

        send(button, listResult, attr('data-nhp-action-toggle'), values, 'Saving...');
    });

    bind('nhp-group-delete', function (row, button) {
        var values = {};
        var name = row.getAttribute('data-nhp-g-name') || row.getAttribute('data-nhp-g-id') || 'this group';

        if (!window.confirm('Delete ' + name + '? Payments already taken under it are not touched.')) {
            return;
        }

        values[fieldName('id')] = row.getAttribute('data-nhp-g-id') || '';

        send(button, listResult, attr('data-nhp-action-delete'), values, 'Deleting...');
    });

    // The handlers below already refuse to move a row off either end, so this
    // changes no behaviour. It changes what the merchant is shown: without it
    // the first row's Up and the last row's Down look exactly like the ones
    // that work, and pressing them does nothing at all with no explanation.
    //
    // Positional rather than rendered server-side, because the rows move in the
    // DOM without the page reloading, so the ends are not the ends they were.
    function refreshEnds() {
        var list = rows();
        var i;
        var row;
        var up;
        var down;

        for (i = 0; i < list.length; i = i + 1) {
            row = list[i];
            up = row.querySelector ? row.querySelector('.nhp-group-up') : null;
            down = row.querySelector ? row.querySelector('.nhp-group-down') : null;
            if (up) {
                up.disabled = !row.previousElementSibling;
            }
            if (down) {
                down.disabled = !row.nextElementSibling;
            }
        }
    }

    function sendOrder(button) {
        var values = {};
        var ids = [];
        var list = rows();
        var i;
        var id;

        for (i = 0; i < list.length; i = i + 1) {
            id = list[i].getAttribute('data-nhp-g-id');
            if (id) {
                ids.push(id);
            }
        }

        values[fieldName('order')] = ids.join(',');

        send(button, listResult, attr('data-nhp-action-order'), values, 'Saving the order...');
    }

    bind('nhp-group-up', function (row, button) {
        var previous = row.previousElementSibling;
        if (!previous) {
            return;
        }
        row.parentNode.insertBefore(row, previous);
        refreshEnds();
        sendOrder(button);
    });

    bind('nhp-group-down', function (row, button) {
        var next = row.nextElementSibling;
        if (!next) {
            return;
        }
        row.parentNode.insertBefore(next, row);
        refreshEnds();
        sendOrder(button);
    });

    refreshEnds();
}());
