/*
 * People area: makes its pages quicker to read and to fill in. Everything here is an enhancement: without the script
 * every section is shown, every select is a plain select and the forms send as they always did.
 *
 *  - Section bar: keeps the current page's link in view when the bar scrolls sideways.
 *  - Tabs within a page ([data-hr-tabs]): one section at a time; links and notifications to an anchor open its tab.
 *  - Searchable pickers: a long select (or one marked data-search) becomes a type-to-search box.
 *  - Leave form ([data-leave-form]): counts the days as they are picked, the way the request will count them, and
 *    says what is left, which rules apply and whether a document is needed.
 *  - Dates that follow from another ([data-fill-target]): probation end from the joining date, last day from notice.
 *  - Tables: on a phone each row reads as a small card with its column names; short tables and tables that hold a form
 *    carry no download buttons.
 *  - People list ([data-people-filter]): find a person as you type and open their file under the list.
 */
(function () {
    'use strict';

    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var DAY = 86400000;
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    function parseDay(value) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value || '');
        return m ? Date.UTC(+m[1], +m[2] - 1, +m[3]) : null;
    }
    function dayKey(time) {
        return new Date(time).toISOString().slice(0, 10);
    }
    function addMonths(value, months) {
        var time = parseDay(value);
        if (time === null) { return ''; }
        var d = new Date(time);
        var day = d.getUTCDate();
        d.setUTCDate(1);
        d.setUTCMonth(d.getUTCMonth() + months);
        var last = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 0)).getUTCDate();
        d.setUTCDate(Math.min(day, last));
        return dayKey(d.getTime());
    }
    function niceDay(time, withYear) {
        var d = new Date(time);
        return WEEKDAYS[d.getUTCDay()] + ' ' + d.getUTCDate() + ' ' + MONTHS[d.getUTCMonth()] + (withYear ? ' ' + d.getUTCFullYear() : '');
    }
    function number(n) {
        return String(Math.round(n * 10) / 10);
    }
    function days(n, unit) {
        return number(n) + ' ' + (unit ? unit + ' ' : '') + (n === 1 || n === 0.5 ? 'day' : 'days');
    }
    function fold(text) {
        return String(text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    }
    function words(text) {
        return fold(text).split(/\s+/).filter(Boolean);
    }
    function scrollTo(el) {
        if (el && el.scrollIntoView) { el.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' }); }
    }

    /* ---------- Section bar ---------- */
    function sectionBar() {
        var nav = document.querySelector('.hr-nav');
        var here = nav && nav.querySelector('[aria-current="page"]');
        if (here && nav.scrollWidth > nav.clientWidth) {
            nav.scrollLeft = Math.max(0, here.offsetLeft - nav.clientWidth / 3);
        }
    }

    /* ---------- Tabs within a page ---------- */
    var showAnchor = function () { return false; };

    function tabs() {
        var root = document.querySelector('[data-hr-tabs]');
        if (!root) { return; }
        var list = root.querySelector('.hr-tablist');
        var buttons = Array.prototype.slice.call(list.querySelectorAll('.hr-tab'));
        var panels = buttons.map(function (b) { return document.getElementById(b.dataset.tab); });
        if (panels.some(function (p) { return !p; })) { return; }

        list.setAttribute('role', 'tablist');
        buttons.forEach(function (button, i) {
            button.setAttribute('role', 'tab');
            button.id = 'hr-tabbtn-' + panels[i].id;
            button.setAttribute('aria-controls', panels[i].id);
            panels[i].setAttribute('role', 'tabpanel');
            panels[i].removeAttribute('aria-label');
            panels[i].setAttribute('aria-labelledby', button.id);
            panels[i].tabIndex = -1;
        });

        function activate(index, focusTab) {
            buttons.forEach(function (button, i) {
                var on = i === index;
                button.setAttribute('aria-selected', on ? 'true' : 'false');
                button.tabIndex = on ? 0 : -1;
                panels[i].hidden = !on;
            });
            if (focusTab) { buttons[index].focus(); }
            try { sessionStorage.setItem('hr-tab:' + location.pathname, panels[index].id); } catch (e) { /* private mode */ }
        }

        buttons.forEach(function (button, i) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                activate(i, false);
                history.replaceState(null, '', '#' + panels[i].id);
            });
            button.addEventListener('keydown', function (event) {
                var next = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: buttons.length - 1 }[event.key];
                if (next === undefined) { return; }
                event.preventDefault();
                next = (next + buttons.length) % buttons.length;
                activate(next, true);
                history.replaceState(null, '', '#' + panels[next].id);
            });
        });

        // An anchor anywhere on the page (from a notification, a redirect after saving, or a link) opens its tab.
        showAnchor = function (id, scroll) {
            var target = id && document.getElementById(id);
            var panel = target && target.closest('.hr-panel');
            var index = panels.indexOf(panel);
            if (index < 0) { return false; }
            activate(index, false);
            if (target.tagName === 'DETAILS') { target.open = true; }
            document.dispatchEvent(new CustomEvent('hr:anchor', { detail: { id: id } }));
            if (scroll && target !== panel) { setTimeout(function () { scrollTo(target); }, 30); }
            return true;
        };

        var start = location.hash.slice(1);
        if (!showAnchor(start, true)) {
            var remembered = null;
            // A page whose first tab is its overview opens on it; the others reopen where the person left off.
            try { remembered = root.dataset.hrTabs === 'first' ? null : sessionStorage.getItem('hr-tab:' + location.pathname); } catch (e) { /* private mode */ }
            // A page opened for one of its tabs (data-hr-start) shows that one, whatever was open before.
            var wanted = root.dataset.hrStart || remembered;
            var wantedIndex = panels.map(function (p) { return p.id; }).indexOf(wanted);
            activate(wantedIndex >= 0 ? wantedIndex : 0, false);
        }
        window.addEventListener('hashchange', function () { showAnchor(location.hash.slice(1), true); });
        document.addEventListener('click', function (event) {
            var link = event.target.closest('a[href^="#"]');
            if (!link || link.classList.contains('hr-tab')) { return; }
            var id = link.getAttribute('href').slice(1);
            if (id && showAnchor(id, true)) {
                event.preventDefault();
                history.replaceState(null, '', '#' + id);
            }
        });
    }

    /* ---------- Searchable pickers ---------- */
    var comboCount = 0;
    var openCombo = null;

    function enhanceSelect(select) {
        if (select.dataset.enhanced || select.multiple) { return; }
        select.dataset.enhanced = '1';
        comboCount += 1;

        var options = Array.prototype.map.call(select.options, function (o) {
            return { value: o.value, label: o.text.trim(), folded: fold(o.text) };
        });
        var empty = options.filter(function (o) { return o.value === ''; })[0] || null;

        var wrap = document.createElement('div');
        wrap.className = 'hr-combo';
        var input = document.createElement('input');
        var list = document.createElement('ul');
        var listId = 'hr-combo-list-' + comboCount;

        input.type = 'text';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', listId);
        input.placeholder = select.dataset.placeholder || (empty ? empty.label : 'Type to search');
        input.required = select.required;
        if (select.id) {
            input.id = select.id;
            select.id = select.id + '-value';
        }
        if (select.getAttribute('aria-label')) { input.setAttribute('aria-label', select.getAttribute('aria-label')); }

        list.id = listId;
        list.className = 'hr-combo-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        document.body.appendChild(list);

        select.required = false;
        select.hidden = true;
        select.tabIndex = -1;
        select.setAttribute('aria-hidden', 'true');
        select.parentNode.insertBefore(wrap, select);
        wrap.appendChild(input);
        wrap.appendChild(select);

        var shown = [];
        var active = -1;

        function current() {
            return options.filter(function (o) { return o.value === select.value; })[0] || null;
        }
        function showCurrent() {
            var c = current();
            input.value = c && c.value !== '' ? c.label : '';
        }
        function mark(label, query) {
            var safe = label.replace(/[&<>"]/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]; });
            query.forEach(function (word) {
                var at = fold(safe).indexOf(word);
                if (at >= 0 && safe.slice(at, at + word.length).indexOf('&') < 0) {
                    safe = safe.slice(0, at) + '<mark>' + safe.slice(at, at + word.length) + '</mark>' + safe.slice(at + word.length);
                }
            });
            return safe;
        }
        function place() {
            var rect = input.getBoundingClientRect();
            var below = window.innerHeight - rect.bottom;
            list.style.left = Math.max(8, rect.left) + 'px';
            list.style.minWidth = Math.max(rect.width, 220) + 'px';
            list.style.maxWidth = Math.max(rect.width, 360) + 'px';
            if (below < 220 && rect.top > below) {
                list.style.top = '';
                list.style.bottom = (window.innerHeight - rect.top + 2) + 'px';
            } else {
                list.style.bottom = '';
                list.style.top = (rect.bottom + 2) + 'px';
            }
        }
        function render(text) {
            var query = words(text);
            var chosen = current();
            shown = query.length
                ? options.filter(function (o) { return o.value !== '' && query.every(function (w) { return o.folded.indexOf(w) >= 0; }); })
                : options.slice();
            shown = shown.slice(0, 80);
            active = query.length && shown.length ? 0 : shown.indexOf(chosen);
            list.innerHTML = '';
            if (!shown.length) {
                var none = document.createElement('li');
                none.className = 'hr-combo-empty';
                none.textContent = 'No match for "' + text.trim() + '"';
                list.appendChild(none);
            }
            shown.forEach(function (o, i) {
                var li = document.createElement('li');
                li.id = listId + '-' + i;
                li.setAttribute('role', 'option');
                li.innerHTML = mark(o.label, query);
                if (o === chosen) { li.dataset.current = '1'; }
                li.addEventListener('mousedown', function (event) { event.preventDefault(); choose(o); });
                list.appendChild(li);
            });
            highlight();
        }
        function highlight() {
            Array.prototype.forEach.call(list.children, function (li, i) {
                li.setAttribute('aria-selected', i === active ? 'true' : 'false');
            });
            var on = list.children[active];
            if (on && on.id) {
                input.setAttribute('aria-activedescendant', on.id);
                if (on.scrollIntoView) { on.scrollIntoView({ block: 'nearest' }); }
            } else {
                input.removeAttribute('aria-activedescendant');
            }
        }
        function open(text) {
            if (openCombo && openCombo !== close) { openCombo(); }
            openCombo = close;
            render(text);
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            place();
        }
        function close() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            if (openCombo === close) { openCombo = null; }
        }
        function choose(o) {
            var changed = select.value !== o.value;
            select.value = o.value;
            showCurrent();
            close();
            if (changed) { select.dispatchEvent(new Event('change', { bubbles: true })); }
        }
        function commit() {
            var typed = fold(input.value.trim());
            if (!typed) {
                if (empty) { choose(empty); } else { showCurrent(); close(); }
                return;
            }
            var exact = options.filter(function (o) { return o.folded.trim() === typed; })[0];
            if (exact) { choose(exact); } else { showCurrent(); close(); }
        }

        showCurrent();
        input.addEventListener('focus', function () { input.select(); open(''); });
        input.addEventListener('click', function () { if (list.hidden) { open(''); } });
        input.addEventListener('input', function () { open(input.value); });
        input.addEventListener('blur', function () { setTimeout(commit, 120); });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) { open(''); return; }
                var step = event.key === 'ArrowDown' ? 1 : -1;
                active = Math.max(0, Math.min(shown.length - 1, active + step));
                highlight();
            } else if (event.key === 'Enter') {
                if (!list.hidden && shown[active]) {
                    event.preventDefault();
                    choose(shown[active]);
                }
            } else if (event.key === 'Escape') {
                if (!list.hidden) {
                    event.preventDefault();
                    showCurrent();
                    close();
                }
            } else if (event.key === 'Tab' && !list.hidden && input.value.trim() && shown[active]) {
                choose(shown[active]);
            }
        });
        window.addEventListener('scroll', function () { if (!list.hidden) { place(); } }, true);
        window.addEventListener('resize', function () { if (!list.hidden) { place(); } });
        select.addEventListener('change', showCurrent);
    }

    /* A list repeated for many people is written once on the page, in a template, and copied in here. */
    function fillFromTemplate(select) {
        var source = document.querySelector(select.dataset.optionsFrom);
        if (!source || select.dataset.enhanced) { return; }
        var chosen = select.value;
        var copy = source.content.cloneNode(true);
        Array.prototype.forEach.call(select.options, function (option) {
            if (option.value && !Array.prototype.some.call(copy.querySelectorAll('option'), function (o) { return o.value === option.value; })) { copy.appendChild(option.cloneNode(true)); }
        });
        while (select.options.length > 1) { select.remove(1); }
        select.appendChild(copy);
        select.value = chosen;
    }

    function maybeSearchable(select) {
        if (select.dataset.optionsFrom) { fillFromTemplate(select); }
        if (select.hasAttribute('data-no-search') || select.multiple) { return; }
        var long = select.options.length >= 12 && !select.querySelector('optgroup');
        if (select.hasAttribute('data-search') || long) { enhanceSelect(select); }
    }

    function pickers(scope) {
        Array.prototype.forEach.call(scope.querySelectorAll('select'), maybeSearchable);
    }

    /* ---------- Expense forms: what the amount comes to in the company's currency, at the official rate ---------- */
    function expenseConversion() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-fx]'), function (fields) {
            var fx;
            try { fx = JSON.parse(fields.dataset.fx); } catch (e) { return; }
            var form = fields.closest('form');
            var note = form.querySelector('[data-fx-note]');
            var amount = form.querySelector('[name="amount"]');
            var currency = form.querySelector('[name="currency"]');
            var plain = note.textContent;

            function update() {
                var from = currency.value;
                var rate = fx.rates[from];
                var sum = parseFloat(String(amount.value).replace(/,/g, ''));
                note.removeAttribute('data-tone');
                if (from === fx.local) { note.textContent = plain; return; }
                if (!rate) {
                    note.textContent = 'There is no official rate from ' + from + ' to ' + fx.local + ', so HR enters it.';
                    return;
                }
                var shown = '1 ' + from + ' = ' + parseFloat(rate.toFixed(6)) + ' ' + fx.local + ' (' + fx.source + ')';
                if (sum > 0) {
                    note.dataset.tone = 'ok';
                    note.textContent = 'Comes to ' + fx.local + ' ' + (Math.round(sum * rate * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '. ' + shown + '.';
                } else {
                    note.textContent = shown + '.';
                }
            }

            amount.addEventListener('input', update);
            currency.addEventListener('change', update);
            update();
        });
    }

    /* ---------- Leave HR asks for on someone's behalf: only the kinds open to that person, and who it goes to ---------- */
    function behalfForm() {
        var form = document.querySelector('[data-behalf-form]');
        if (!form) { return; }
        var person = form.querySelector('[name="behalf[user_id]"]');
        var type = form.querySelector('[name="behalf[type]"]');
        var goesTo = form.querySelector('[data-behalf-goes-to]');
        var start = form.querySelector('[name="behalf[starts_on]"]');
        var end = form.querySelector('[name="behalf[ends_on]"]');

        function update() {
            var chosen = person.options[person.selectedIndex];
            var open = chosen && chosen.value ? (chosen.dataset.types || '').split(' ') : null;
            Array.prototype.forEach.call(type.options, function (option) {
                option.hidden = option.disabled = open !== null && open.indexOf(option.value) < 0;
            });
            if (type.selectedIndex < 0 || type.options[type.selectedIndex].disabled) {
                type.selectedIndex = Array.prototype.findIndex.call(type.options, function (option) { return !option.disabled; });
            }
            goesTo.textContent = open === null ? 'Goes to the employee\'s manager.'
                : (chosen.dataset.goesTo ? 'Goes to ' + chosen.dataset.goesTo + '.' : 'No manager on file, so it goes to someone else in HR or an administrator.');
        }

        person.addEventListener('change', update);
        start.addEventListener('change', function () {
            end.min = start.value;
            if (!end.value) { end.value = start.value; }
        });
        update();
    }

    /* ---------- Leave form ---------- */
    function leaveForm() {
        var form = document.querySelector('[data-leave-form]');
        var source = document.getElementById('hr-leave-data');
        if (!form || !source) { return; }
        var config;
        try { config = JSON.parse(source.textContent); } catch (e) { return; }

        var start = form.querySelector('[name="starts_on"]');
        var end = form.querySelector('[name="ends_on"]');
        var half = form.querySelector('[data-half-day]');
        var halfNote = form.querySelector('[data-half-note]');
        var attachment = form.querySelector('[name="attachment"]');
        var attachmentNeed = form.querySelector('[data-attachment-need]');
        var staticNotes = form.querySelector('[data-leave-notes]');
        var summary = form.querySelector('[data-leave-summary]');
        var sumDays = summary.querySelector('[data-sum-days]');
        var sumUnit = summary.querySelector('[data-sum-unit]');
        var sumDates = summary.querySelector('[data-sum-dates]');
        var sumNotes = summary.querySelector('[data-sum-notes]');
        var today = parseDay(config.today);

        summary.hidden = false;
        if (staticNotes) { staticNotes.hidden = true; }

        function chosenType() {
            var radio = form.querySelector('[name="type"]:checked');
            return radio ? { key: radio.value, rule: config.types[radio.value] || {} } : { key: null, rule: {} };
        }

        function note(list, text, tone) {
            var li = document.createElement('li');
            li.textContent = text;
            if (tone) { li.dataset.tone = tone; }
            list.appendChild(li);
            return tone;
        }

        function update() {
            var type = chosenType();
            var rule = type.rule;
            var from = parseDay(start.value);
            var to = parseDay(end.value);
            var single = from !== null && (to === null || to === from);
            var halfAllowed = rule.halfDay !== false;

            if (from !== null) { end.min = start.value; } else { end.removeAttribute('min'); }
            half.disabled = !halfAllowed || !single;
            if (half.disabled) { half.checked = false; }
            halfNote.textContent = !halfAllowed ? 'Not for this kind of leave' : (single ? 'Morning or afternoon' : 'One date only');
            if (half.checked && from !== null) { end.value = start.value; to = from; }

            sumNotes.innerHTML = '';
            summary.removeAttribute('data-tone');
            var tones = [];
            var unit = rule.calendar ? 'calendar' : 'working';

            if (from === null) {
                sumDays.textContent = '—';
                sumUnit.textContent = 'days';
                sumDates.textContent = 'Pick your first and last day: the days are counted here as you go.';
                setAttachment(rule, 0);
                if (rule.note) { note(sumNotes, rule.label + ': ' + rule.note + '.'); }
                return;
            }
            if (to === null) { to = from; }
            if (to < from) {
                sumDays.textContent = '—';
                sumUnit.textContent = 'days';
                sumDates.textContent = niceDay(from, true) + ' to ' + niceDay(to, true);
                tones.push(note(sumNotes, 'The last day is before the first day.', 'bad'));
                summary.dataset.tone = 'bad';
                return;
            }

            var count = 0;
            var weekend = 0;
            var holidays = [];
            for (var t = from; t <= to; t += DAY) {
                var key = dayKey(t);
                if (rule.calendar || !Object.prototype.hasOwnProperty.call(config.off, key)) {
                    count += 1;
                } else if (config.off[key]) {
                    holidays.push(config.off[key] + ' (' + niceDay(t) + ')');
                } else {
                    weekend += 1;
                }
            }
            if (half.checked && count === 1) { count = 0.5; }

            sumDays.textContent = number(count);
            sumUnit.textContent = unit + ' ' + (count === 1 || count === 0.5 ? 'day' : 'days');
            var sameYear = new Date(from).getUTCFullYear() === new Date(to).getUTCFullYear();
            sumDates.textContent = from === to
                ? niceDay(from, true) + (half.checked ? ', half day' : '')
                : niceDay(from, !sameYear) + ' to ' + niceDay(to, true);

            var skipped = [];
            if (weekend) { skipped.push(weekend + ' weekend ' + (weekend === 1 ? 'day' : 'days')); }
            if (holidays.length) { skipped.push(holidays.join(', ')); }
            if (skipped.length) { note(sumNotes, 'Not counted: ' + skipped.join(' and ') + '.'); }

            if (count === 0) {
                tones.push(note(sumNotes, 'Every day picked is a day off, so there is nothing to take.', 'bad'));
            }
            if (rule.maxDays && count > rule.maxDays) {
                tones.push(note(sumNotes, 'At most ' + days(rule.maxDays) + ' in one request for ' + rule.label.toLowerCase() + '.', 'bad'));
            }
            var left = config.accrual && rule.available !== null && rule.available !== undefined ? rule.available : rule.left;
            if (left !== null && left !== undefined && count > 0) {
                var after = left - count;
                if (after < 0) {
                    tones.push(note(sumNotes, 'That is ' + days(-after) + ' more than you have left (' + days(left) + ').', 'warn'));
                } else {
                    note(sumNotes, days(after) + ' left after this.', 'ok');
                }
            }
            if (from < today) {
                note(sumNotes, 'This starts in the past: fine for recording leave already taken.');
            }
            if (setAttachment(rule, count)) {
                tones.push(note(sumNotes, 'Attach a supporting document: it is needed for this request.', 'warn'));
            }
            if (rule.note) { note(sumNotes, rule.label + ': ' + rule.note + '.'); }

            if (tones.indexOf('bad') >= 0) { summary.dataset.tone = 'bad'; } else if (tones.indexOf('warn') >= 0) { summary.dataset.tone = 'warn'; }
        }

        function setAttachment(rule, count) {
            var needed = !!rule.attachment && count > (rule.attachmentOver || 0);
            if (attachment) { attachment.required = needed && !attachment.value; }
            if (attachmentNeed) { attachmentNeed.textContent = needed ? '· needed' : ''; }
            return needed && attachment && !attachment.value;
        }

        start.addEventListener('change', function () {
            var from = parseDay(start.value);
            var to = parseDay(end.value);
            if (from !== null && (to === null || to < from)) { end.value = start.value; }
            update();
        });
        [end, half, attachment].forEach(function (el) { if (el) { el.addEventListener('change', update); } });
        start.addEventListener('input', update);
        end.addEventListener('input', update);
        Array.prototype.forEach.call(form.querySelectorAll('[name="type"]'), function (radio) {
            radio.addEventListener('change', update);
        });
        update();
    }

    /* ---------- Dates that follow from another ---------- */
    function followingDates() {
        document.addEventListener('change', function (event) {
            var source = event.target.closest && event.target.closest('[data-fill-target]');
            if (!source || !source.value) { return; }
            var target = document.querySelector(source.dataset.fillTarget);
            if (!target || target.value) { return; }
            target.value = addMonths(source.value, parseInt(source.dataset.fillMonths, 10) || 0);
            var hint = target.parentNode.querySelector('.hr-fill-note');
            if (!hint) {
                hint = document.createElement('span');
                hint.className = 'hr-fill-note';
                hint.setAttribute('aria-live', 'polite');
                target.parentNode.appendChild(hint);
            }
            hint.textContent = source.dataset.fillNote || '';
            target.addEventListener('input', function clear() { hint.textContent = ''; target.removeEventListener('input', clear); });
        });
        // Choosing how someone leaves opens the rest of the leaving section.
        document.addEventListener('change', function (event) {
            if (event.target.name === 'exit_type' && event.target.value) {
                var section = event.target.closest('[data-leaving]');
                if (section) { section.open = true; }
            }
        });
    }

    /* ---------- "Saving replaces …" under a document form ---------- */
    function replacingDocuments() {
        Array.prototype.forEach.call(document.querySelectorAll('select[data-replaces]'), function (select) {
            var map = {};
            try { map = JSON.parse(select.dataset.replaces) || {}; } catch (e) { return; }
            var out = document.querySelector(select.dataset.replacesNote);
            function show() {
                var text = map[select.value];
                if (out) { out.textContent = text ? 'Saving replaces the ' + text.charAt(0).toLowerCase() + text.slice(1) + '.' : ''; }
            }
            select.addEventListener('change', show);
            show();
        });
    }

    /* ---------- My documents: "Send a new copy" opens the form on that kind of document ---------- */
    function sendingDocuments() {
        var form = document.getElementById('send-document');
        if (!form) { return; }
        var kind = form.querySelector('select[name="kind"]');
        function fromHash() { if (location.hash === '#send-document') { form.open = true; } }
        fromHash();
        window.addEventListener('hashchange', fromHash);
        Array.prototype.forEach.call(document.querySelectorAll('[data-send-kind]'), function (link) {
            link.addEventListener('click', function (event) {
                event.preventDefault();
                form.open = true;
                kind.value = link.dataset.sendKind;
                kind.dispatchEvent(new Event('change', { bubbles: true }));
                if (form.scrollIntoView) { form.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'nearest' }); }
                var date = form.querySelector('input[name="expires_on"]');
                if (date) { date.focus({ preventScroll: true }); }
            });
        });
    }

    /* ---------- People list: find and open a person's file ---------- */
    function peopleList() {
        var filter = document.querySelector('[data-people-filter]');
        if (!filter) { return; }
        var card = filter.closest('.card');
        var input = filter.querySelector('input');
        var count = filter.querySelector('[data-people-count]');
        var none = card.querySelector('[data-people-none]');
        var rows = Array.prototype.slice.call(card.querySelectorAll('[data-person-row]'));
        var files = Array.prototype.slice.call(card.querySelectorAll('details.hr-person'));
        var hint = document.createElement('p');

        filter.hidden = false;
        hint.className = 'muted';
        hint.textContent = 'Pick a person in the list to open their employee file, leave balance, checklists and documents here.';
        if (files[0]) { files[0].parentNode.insertBefore(hint, files[0]); }
        files.forEach(function (file) { file.hidden = true; });

        function openFile(id, scroll) {
            var chosen = null;
            files.forEach(function (file) {
                var on = file.id === id;
                file.hidden = !on;
                if (on) {
                    file.open = true;
                    file.dataset.chosen = '1';
                    chosen = file;
                } else {
                    file.removeAttribute('data-chosen');
                }
            });
            rows.forEach(function (row) {
                if (row.dataset.personRow === id) { row.dataset.open = '1'; } else { row.removeAttribute('data-open'); }
            });
            hint.hidden = !!chosen;
            if (chosen) {
                pickers(chosen);
                if (scroll) { setTimeout(function () { scrollTo(chosen); }, 30); }
            }
        }

        files.forEach(function (file) {
            file.querySelector('summary').addEventListener('click', function (event) {
                if (file.dataset.chosen) { event.preventDefault(); }
            });
        });
        card.addEventListener('click', function (event) {
            var link = event.target.closest('[data-open-person]');
            if (!link) { return; }
            event.preventDefault();
            event.stopPropagation();
            var id = link.getAttribute('href').slice(1);
            openFile(id, true);
            history.replaceState(null, '', '#' + id);
        });
        document.addEventListener('hr:anchor', function (event) {
            if (/^person-\d+$/.test(event.detail.id)) { openFile(event.detail.id, false); }
        });

        function apply() {
            var query = words(input.value);
            var visible = 0;
            rows.forEach(function (row) {
                var match = query.every(function (w) { return row.dataset.search.indexOf(w) >= 0; });
                row.hidden = !match;
                if (match) { visible += 1; }
            });
            count.textContent = query.length ? visible + ' of ' + rows.length + ' people' : rows.length + ' people';
            none.hidden = visible > 0;
            return visible;
        }
        input.addEventListener('input', apply);
        input.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter') { return; }
            event.preventDefault();
            var shown = rows.filter(function (row) { return !row.hidden; });
            if (shown.length === 1) {
                openFile(shown[0].dataset.personRow, true);
                history.replaceState(null, '', '#' + shown[0].dataset.personRow);
            }
        });
        apply();

        var start = location.hash.slice(1);
        if (/^person-\d+$/.test(start)) { openFile(start, false); }
    }

    /* ---------- Tables ---------- */
    var DOWNLOAD_FROM_ROWS = 8;
    var FIND_FROM_ROWS = 10;
    // A figure: an amount, a count or a number of days, with or without its unit ("4 days", "AED 1,250.00", "21 of 25 days").
    var FIGURE = /^[\s(]*(?:[A-Z]{3}\s)?[-+−]?\d[\d,.]*\s*(?:%|[A-Z]{3}|days?|hours?|h)?(?:\s?of\s\d[\d,.]*(?:\s(?:days?|hours?))?)?(?:\sleft)?[\s)]*$/;
    var BLANK = /^[\s—–-]*$/;

    /** Figures line up on the right; a column is a figure column when most of its filled cells are figures. */
    function alignFigures(table, rows) {
        if (!table.tHead || table.tHead.rows.length !== 1 || table.querySelector('[colspan], [rowspan]')) { return; }
        var heads = table.tHead.rows[0].cells;
        for (var col = 1; col < heads.length; col++) {
            var filled = 0, figures = 0;
            rows.forEach(function (row) {
                var cell = row.cells[col];
                if (!cell || cell.querySelector('form, input, select, textarea, button, details')) { return; }
                var text = cell.textContent.trim();
                if (BLANK.test(text)) { return; }
                filled++;
                if (FIGURE.test(text)) { figures++; }
            });
            if (filled > 0 && figures / filled >= 0.8) {
                heads[col].classList.add('hr-num');
                rows.forEach(function (row) { if (row.cells[col]) { row.cells[col].classList.add('hr-num'); } });
            }
        }
    }

    /** A long table gets a search box: type part of a name, date or status to keep only the rows that have it. */
    function findInTable(table, rows) {
        if (rows.length < FIND_FROM_ROWS || /\/hr\/reports/.test(location.pathname) || table.closest('[data-no-find]') || table.classList.contains('hr-people-table')) { return; }
        var box = document.createElement('div');
        box.className = 'hr-table-find';
        var input = document.createElement('input');
        input.type = 'search';
        input.placeholder = 'Find in this list';
        input.setAttribute('aria-label', 'Find in this list');
        var count = document.createElement('span');
        count.setAttribute('aria-live', 'polite');
        box.appendChild(input);
        box.appendChild(count);
        var holder = table.closest('.scroll') || table;
        // Beside the download buttons when the table has them, so the search costs no extra line.
        var joinBar = function () {
            var before = [table.previousElementSibling, holder.previousElementSibling].filter(function (node) { return node && node.classList.contains('hrc-table-export-bar'); })[0];
            if (before && box.parentNode !== before) { box.classList.add('is-in-bar'); before.insertBefore(box, before.firstChild); }
        };
        holder.parentNode.insertBefore(box, holder);
        joinBar();
        // The download bar is drawn by the shared table script, which may run after this one.
        window.addEventListener('load', joinBar);
        setTimeout(joinBar, 400);
        var words = rows.map(function (row) { return row.textContent.replace(/\s+/g, ' ').toLowerCase(); });
        var show = function () {
            var wanted = input.value.trim().toLowerCase(), shown = 0;
            rows.forEach(function (row, i) { var keep = !wanted || words[i].indexOf(wanted) !== -1; row.hidden = !keep; if (keep) { shown++; } });
            count.textContent = wanted ? shown + ' of ' + rows.length : rows.length + ' rows';
        };
        input.addEventListener('input', show);
        show();
    }


    function tables() {
        var figures = /\/hr\/(reports|payroll)/.test(location.pathname);
        Array.prototype.forEach.call(document.querySelectorAll('.hrc-record-page table'), function (table) {
            var body = table.tBodies[0];
            var rows = body ? Array.prototype.slice.call(body.rows) : [];
            var holdsForm = !!table.querySelector('form, input, select, textarea');
            if (!table.tHead || holdsForm || (!figures && rows.length < DOWNLOAD_FROM_ROWS)) {
                table.classList.add('hrc-no-export');
                var bar = table.previousElementSibling;
                if (bar && bar.classList.contains('hrc-table-export-bar')) { bar.remove(); }
            }
            if (!table.classList.contains('hr-cal')) {
                rows.forEach(function (row) {
                    Array.prototype.forEach.call(row.cells, function (cell, i) {
                        if (i > 0 && BLANK.test(cell.textContent) && cell.textContent.trim() !== '' && !cell.querySelector('input, select, textarea, button, img, svg')) { cell.dataset.blank = '1'; }
                    });
                });
                alignFigures(table, rows);
                // Two or three columns read better kept together than stretched across the card.
                if (table.tHead && table.tHead.rows.length === 1 && table.tHead.rows[0].cells.length <= 3 && !table.querySelector('form, input, select, textarea')) { table.classList.add('hr-narrow'); }
                findInTable(table, rows);
            }
            if (!table.tHead || table.classList.contains('hr-cal') || table.tHead.rows.length !== 1 || table.tHead.rows[0].cells.length > 18 || table.querySelector('[rowspan]')) { return; }

            var heads = Array.prototype.map.call(table.tHead.rows[0].cells, function (th) { return th.textContent.trim(); });
            var all = rows.concat(table.tFoot ? Array.prototype.slice.call(table.tFoot.rows) : []);
            var title = heads[0] === '#' && heads.length > 1 ? 1 : 0;
            table.classList.add('hr-stack');
            table.setAttribute('role', 'table');
            all.forEach(function (row) {
                row.setAttribute('role', 'row');
                var column = 0;
                Array.prototype.forEach.call(row.cells, function (cell, i) {
                    cell.setAttribute('role', cell.tagName === 'TH' ? 'rowheader' : 'cell');
                    if (i === title) { cell.classList.add('hr-stack-title'); }
                    if (i < title) { cell.dataset.empty = '1'; }
                    if (i > title && cell.colSpan === 1 && heads[column]) { cell.dataset.label = heads[column]; }
                    if (i > title && /^[\s—-]*$/.test(cell.textContent) && !cell.querySelector('input, select, textarea, button, img, svg')) { cell.dataset.empty = '1'; }
                    column += cell.colSpan;
                });
            });
        });
    }

    /**
     * Money fields (x-hr.money-input): thousands separators while typing, two decimals on leaving the field,
     * plain numbers when the form is sent. The caret stays after the same digit as the commas move.
     */
    function moneyInputs() {
        function tidy(text, negative) {
            var minus = negative && /^\s*-/.test(text) ? '-' : '';
            var cleaned = text.replace(/[^\d.]/g, '');
            var dot = cleaned.indexOf('.');
            var whole = dot === -1 ? cleaned : cleaned.slice(0, dot);
            var cents = dot === -1 ? null : cleaned.slice(dot + 1).replace(/\./g, '').slice(0, 2);
            whole = whole.replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            if (cents !== null && whole === '') { whole = '0'; }

            return minus + (cents === null ? whole : whole + '.' + cents);
        }
        function typed(input) {
            var caret = input.selectionStart === null ? input.value.length : input.selectionStart;
            var before = input.value.slice(0, caret).replace(/[^\d.]/g, '').length;
            var next = tidy(input.value, input.hasAttribute('data-money-negative'));
            if (next === input.value) { return; }
            input.value = next;
            var at = 0;
            for (var seen = 0; at < next.length && seen < before; at++) {
                if (/[\d.]/.test(next.charAt(at))) { seen++; }
            }
            try { input.setSelectionRange(at, at); } catch (e) { /* not focused */ }
        }
        function settled(input) {
            var plain = input.value.replace(/,/g, '');
            if (plain === '' || plain === '-' || isNaN(Number(plain))) { return; }
            input.value = Number(plain).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        }

        document.addEventListener('input', function (event) {
            if (event.target.matches && event.target.matches('input[data-money-input]')) { typed(event.target); }
        });
        document.addEventListener('focusout', function (event) {
            if (event.target.matches && event.target.matches('input[data-money-input]')) { settled(event.target); }
        });
        document.addEventListener('submit', function (event) {
            Array.prototype.forEach.call(event.target.querySelectorAll('input[data-money-input]'), function (input) {
                input.value = input.value.replace(/,/g, '');
            });
        }, true);
        Array.prototype.forEach.call(document.querySelectorAll('[data-money-currency-from]'), function (code) {
            var source = document.querySelector(code.getAttribute('data-money-currency-from'));
            if (!source) { return; }
            function follow() {
                var value = String(source.value || '').trim().toUpperCase();
                code.textContent = value === 'USD' ? '$' : (/^[A-Z]{3}$/.test(value) ? value : '');
            }
            follow();
            source.addEventListener('change', follow);
            source.addEventListener('input', follow);
        });
    }

    function boot() {
        sectionBar();
        tables();
        peopleList();
        tabs();
        leaveForm();
        behalfForm();
        expenseConversion();
        followingDates();
        replacingDocuments();
        sendingDocuments();
        moneyInputs();
        // A person's file hidden under the list gets its pickers when it is opened; the rest of the page now.
        Array.prototype.forEach.call(document.querySelectorAll('.hrc-record-page select'), function (select) {
            if (!select.closest('details.hr-person[hidden]')) { maybeSearchable(select); }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
