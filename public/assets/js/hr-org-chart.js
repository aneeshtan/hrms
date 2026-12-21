/*
 * Org chart (resources/views/hr/org-chart/index.blade.php): opens one level of reporting lines at a time, reading it
 * from the server when it is first opened, and finds a person by name, then opens every level down to them. Changing
 * the company reloads the page with that company. No framework.
 */
(function () {
    'use strict';

    function text(tag, className, value) {
        var element = document.createElement(tag);
        if (className) { element.className = className; }
        element.textContent = value;
        return element;
    }

    function build(node) {
        var item = document.createElement('li');
        item.className = 'hr-org-node';
        item.setAttribute('role', 'treeitem');
        item.dataset.orgNode = String(node.id);

        var card = document.createElement('div');
        card.className = 'hr-org-card';

        if (node.opens) {
            item.setAttribute('aria-expanded', 'false');
            var toggle = text('button', 'hr-org-toggle', '+');
            toggle.type = 'button';
            toggle.dataset.orgToggle = '';
            toggle.setAttribute('aria-label', 'Show the people who report to ' + node.name);
            card.appendChild(toggle);
        } else {
            var spacer = text('span', 'hr-org-toggle', '');
            spacer.setAttribute('aria-hidden', 'true');
            card.appendChild(spacer);
        }

        var who = document.createElement('span');
        who.className = 'hr-org-who';
        var name;
        if (node.file) {
            name = text('a', 'hr-org-name', node.name);
            name.href = node.file;
        } else {
            name = text('span', 'hr-org-name', node.name);
        }
        who.appendChild(name);
        who.appendChild(text('span', 'meta', [node.title, node.company].filter(Boolean).join(' · ') || '—'));
        card.appendChild(who);

        if (node.direct > 0) {
            var count = text('span', 'hr-org-count', node.direct + ' direct · ' + node.total + ' in all');
            count.title = 'Direct reports, and everyone below';
            card.appendChild(count);
        }

        item.appendChild(card);
        return item;
    }

    function setup(root) {
        var nodesUrl = root.dataset.nodesUrl;
        var findUrl = root.dataset.findUrl;
        var company = root.dataset.company || '';
        var status = root.querySelector('[data-org-status]');
        var found = root.querySelector('[data-org-found]');
        var form = root.querySelector('[data-org-find]');
        var input = root.querySelector('[data-org-find-input]');
        var select = root.querySelector('[data-org-company]');

        function say(message) { if (status) { status.textContent = message; } }

        function url(base, params) {
            var query = new URLSearchParams(params);
            if (company) { query.set('company', company); }
            return base + '?' + query.toString();
        }

        function load(item) {
            if (item.dataset.loaded) { return Promise.resolve(); }
            item.dataset.loaded = '1';
            say('Loading…');

            return fetch(url(nodesUrl, { parent: item.dataset.orgNode }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (response) {
                    if (!response.ok) { throw new Error('status ' + response.status); }
                    return response.json();
                })
                .then(function (data) {
                    var list = document.createElement('ul');
                    list.setAttribute('role', 'group');
                    (data.nodes || []).forEach(function (node) { list.appendChild(build(node)); });
                    if (data.more > 0) {
                        list.appendChild(text('li', 'meta', data.more + ' more. Find them by name.'));
                    }
                    item.appendChild(list);
                    say('');
                })
                .catch(function () {
                    delete item.dataset.loaded;
                    say('That level could not be read. Try again.');
                });
        }

        function open(item, wanted) {
            var toggle = item.querySelector(':scope > .hr-org-card > [data-org-toggle]');
            if (!toggle) { return Promise.resolve(); }
            var expanded = item.getAttribute('aria-expanded') === 'true';
            var next = wanted === undefined ? !expanded : wanted;

            return (next ? load(item) : Promise.resolve()).then(function () {
                item.setAttribute('aria-expanded', next ? 'true' : 'false');
                toggle.textContent = next ? '−' : '+';
                toggle.setAttribute('aria-label', (next ? 'Hide' : 'Show') + toggle.getAttribute('aria-label').replace(/^(Show|Hide)/, ''));
            });
        }

        function itemFor(id) {
            return root.querySelector('[data-org-node="' + String(Number(id)) + '"]');
        }

        function reveal(match) {
            var steps = match.path.slice();

            function step() {
                if (steps.length === 0) {
                    var target = itemFor(match.id);
                    if (target) {
                        target.classList.add('hr-org-found-here');
                        target.scrollIntoView({ block: 'center' });
                        var link = target.querySelector('.hr-org-name');
                        if (link && link.focus) { link.setAttribute('tabindex', '-1'); link.focus(); }
                    }
                    return Promise.resolve();
                }
                var item = itemFor(steps.shift());
                return item ? open(item, true).then(step) : Promise.resolve();
            }

            root.querySelectorAll('.hr-org-found-here').forEach(function (old) { old.classList.remove('hr-org-found-here'); });
            return step();
        }

        root.addEventListener('click', function (event) {
            var toggle = event.target.closest('[data-org-toggle]');
            if (toggle) {
                open(toggle.closest('[data-org-node]'));
                return;
            }
            var choice = event.target.closest('[data-org-match]');
            if (choice) {
                event.preventDefault();
                found.hidden = true;
                reveal(JSON.parse(choice.dataset.orgMatch));
            }
        });

        if (select) {
            select.addEventListener('change', function () { form.submit(); });
        }

        if (form && input) {
            form.addEventListener('submit', function (event) {
                if (input.value.trim().length < 2) { return; }
                event.preventDefault();
                say('Searching…');
                fetch(url(findUrl, { q: input.value.trim() }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                    .then(function (response) { return response.json(); })
                    .then(function (data) {
                        var matches = data.matches || [];
                        found.textContent = '';
                        if (matches.length === 0) {
                            found.hidden = true;
                            say('Nobody by that name in the chart you can see.');
                            return;
                        }
                        if (matches.length === 1) {
                            found.hidden = true;
                            say('');
                            reveal(matches[0]);
                            return;
                        }
                        matches.forEach(function (match) {
                            var item = document.createElement('li');
                            var button = text('button', 'hr-org-match', match.name + (match.title ? ' · ' + match.title : '') + (match.company ? ' · ' + match.company : ''));
                            button.type = 'button';
                            button.dataset.orgMatch = JSON.stringify({ id: match.id, path: match.path });
                            item.appendChild(button);
                            found.appendChild(item);
                        });
                        found.hidden = false;
                        say(matches.length + ' people found. Choose one to open their place in the chart.');
                    })
                    .catch(function () { say('The search could not be run. Try again.'); });
            });
        }
    }

    function start() {
        document.querySelectorAll('[data-org-chart]').forEach(setup);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
