/*
 * Person picker (resources/views/hr/partials/person-picker.blade.php): a text box that asks the server for matching
 * staff as you type and writes the chosen person's id into a hidden field. Keyboard: arrows move, Enter chooses,
 * Escape closes. No framework; each picker on the page is set up once, and window.hrPersonPicker.init(root) sets up
 * pickers added later.
 */
(function () {
    'use strict';

    var DELAY = 180;

    function setup(box) {
        if (box.dataset.ready) { return; }
        box.dataset.ready = '1';

        var input = box.querySelector('[data-person-picker-input]');
        var hidden = box.querySelector('[data-person-picker-value]');
        var list = box.querySelector('[data-person-picker-list]');
        var status = box.querySelector('[data-person-picker-status]');
        if (!input || !hidden || !list) { return; }

        var exclude = box.dataset.exclude || '';
        var allowEmpty = box.hasAttribute('data-allow-empty');
        var chosenName = input.value;
        var results = [];
        var active = -1;
        var timer = null;
        var asked = 0;

        function close() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        }

        function describe(person) {
            return [person.employee_no, person.company].filter(Boolean).join(' · ');
        }

        function render() {
            list.innerHTML = '';
            results.forEach(function (person, i) {
                var item = document.createElement('li');
                item.id = list.id + '-' + i;
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', i === active ? 'true' : 'false');
                item.className = 'hr-picker-option';
                var name = document.createElement('span');
                name.textContent = person.name;
                item.appendChild(name);
                var extra = describe(person);
                if (extra) {
                    var meta = document.createElement('span');
                    meta.className = 'meta';
                    meta.textContent = extra;
                    item.appendChild(meta);
                }
                item.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    choose(person);
                });
                list.appendChild(item);
            });
            list.hidden = results.length === 0;
            input.setAttribute('aria-expanded', results.length ? 'true' : 'false');
            if (active >= 0) {
                input.setAttribute('aria-activedescendant', list.id + '-' + active);
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        }

        function choose(person) {
            hidden.value = String(person.id);
            input.value = person.name;
            chosenName = person.name;
            input.setCustomValidity('');
            close();
            if (status) { status.textContent = person.name + ' chosen.'; }
            hidden.dispatchEvent(new Event('change', { bubbles: true }));
        }

        function ask(text) {
            var ticket = ++asked;
            var url = box.dataset.url + '?q=' + encodeURIComponent(text) + '&scope=' + encodeURIComponent(box.dataset.scope || 'managed');
            fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (response) { return response.ok ? response.json() : { people: [] }; })
                .then(function (data) {
                    if (ticket !== asked) { return; }
                    results = (data.people || []).filter(function (person) { return String(person.id) !== exclude; });
                    active = results.length ? 0 : -1;
                    render();
                    if (status) { status.textContent = results.length ? results.length + (results.length === 1 ? ' person found.' : ' people found.') : 'Nobody matches.'; }
                })
                .catch(function () { results = []; render(); });
        }

        input.addEventListener('input', function () {
            var text = input.value.trim();
            if (input.value !== chosenName) {
                hidden.value = '';
                hidden.dispatchEvent(new Event('change', { bubbles: true }));
            }
            clearTimeout(timer);
            if (text === '') {
                chosenName = '';
                results = [];
                close();
                return;
            }
            timer = setTimeout(function () { ask(text); }, DELAY);
        });

        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (!results.length) { return; }
                event.preventDefault();
                active = (active + (event.key === 'ArrowDown' ? 1 : -1) + results.length) % results.length;
                render();
            } else if (event.key === 'Enter') {
                if (!list.hidden && active >= 0 && results[active]) {
                    event.preventDefault();
                    choose(results[active]);
                }
            } else if (event.key === 'Escape') {
                if (!list.hidden) {
                    event.preventDefault();
                    close();
                }
            }
        });

        input.addEventListener('blur', function () {
            setTimeout(function () {
                close();
                if (hidden.value === '' && input.value.trim() !== '' && !allowEmpty) { return; }
                if (hidden.value !== '' && input.value !== chosenName) { input.value = chosenName; }
            }, 120);
        });

        var form = box.closest('form');
        if (form && box.hasAttribute('data-required')) {
            form.addEventListener('submit', function (event) {
                if (hidden.value !== '') { return; }
                event.preventDefault();
                input.setCustomValidity('Choose a person from the list.');
                input.reportValidity();
            });
            input.addEventListener('input', function () { input.setCustomValidity(''); });
        }
    }

    function init(root) {
        Array.prototype.forEach.call((root || document).querySelectorAll('[data-person-picker]'), setup);
    }

    window.hrPersonPicker = { init: init };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { init(document); });
    } else {
        init(document);
    }
})();
