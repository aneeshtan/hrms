/* The shell (components/layouts/hr-shell): opens and closes the bell, and closes the person's menu when
   the page is clicked elsewhere, and asks before a form marked data-confirm is sent. The sidebar and its phone drawer are hr-accessibility.js's; the bell's feed is
   hr-notifications.js's. No other script is needed. */
(function () {
    'use strict';
    function start() {
        const toggle = document.getElementById('hrc-notif-toggle');
        const dropdown = document.getElementById('hrc-notif-dropdown');
        const close = document.getElementById('btn-close-notifs');
        const center = document.getElementById('hrc-notif-center');
        const userMenu = document.querySelector('.hr-shell-user');

        function setBell(open, restoreFocus) {
            if (!toggle || !dropdown) return;
            dropdown.style.display = open ? 'block' : 'none';
            toggle.setAttribute('aria-expanded', String(open));
            if (open && close) close.focus();
            else if (restoreFocus) toggle.focus();
        }

        if (toggle && dropdown) {
            toggle.addEventListener('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                if (userMenu) userMenu.open = false;
                setBell(dropdown.style.display !== 'block', false);
            });
            if (close) close.addEventListener('click', function () { setBell(false, true); });
        }

        document.querySelectorAll('form[data-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (!window.confirm(form.getAttribute('data-confirm'))) event.preventDefault();
            });
        });

        document.addEventListener('click', function (event) {
            if (center && dropdown && dropdown.style.display === 'block' && !center.contains(event.target)) setBell(false, false);
            if (userMenu && userMenu.open && !userMenu.contains(event.target)) userMenu.open = false;
        });
        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') return;
            if (dropdown && dropdown.style.display === 'block') setBell(false, true);
            if (userMenu && userMenu.open) {
                userMenu.open = false;
                const summary = userMenu.querySelector('summary');
                if (summary) summary.focus();
            }
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
}());
