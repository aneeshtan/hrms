/* Personal notifications refresh independently of the page; audio needs a browser gesture. */
(function () {
    'use strict';
    const center = document.getElementById('hrc-notif-center');
    if (!center || !center.dataset.feedUrl) return;
    const find = selector => center.querySelector(selector);
    const soundButton = document.getElementById('hrc-notif-sound');
    const storageKey = 'hrc_notification_sound_' + center.dataset.userId;
    const seen = new Set(JSON.parse(center.dataset.initialIds || '[]'));
    const alertCount = Number(center.dataset.alertCount) || 0;
    let soundOn = true, audio = null, pendingSound = false, stopped = false;
    try { soundOn = localStorage.getItem(storageKey) !== 'muted'; } catch (_) {}

    function soundLabel() {
        soundButton.textContent = soundOn ? 'Sound on' : 'Sound muted';
        soundButton.setAttribute('aria-pressed', String(soundOn));
        soundButton.title = soundOn ? 'Mute notification sounds' : 'Enable notification sounds';
    }

    function chime() {
        if (!soundOn || !audio || audio.state !== 'running') return;
        try {
            const start = audio.currentTime;
            [660, 880].forEach((frequency, index) => {
                const oscillator = audio.createOscillator(), gain = audio.createGain();
                const at = start + index * 0.13;
                oscillator.type = 'sine';
                oscillator.frequency.setValueAtTime(frequency, at);
                gain.gain.setValueAtTime(0.0001, at);
                gain.gain.exponentialRampToValueAtTime(0.07, at + 0.015);
                gain.gain.exponentialRampToValueAtTime(0.0001, at + 0.22);
                oscillator.connect(gain);
                gain.connect(audio.destination);
                oscillator.start(at);
                oscillator.stop(at + 0.23);
            });
            pendingSound = false;
        } catch (_) { pendingSound = false; }
    }

    async function unlockSound() {
        if (!soundOn) return;
        const AudioContext = window.AudioContext || window.webkitAudioContext;
        if (!AudioContext) return;
        try {
            if (!audio) audio = new AudioContext();
            if (audio.state === 'suspended') await audio.resume();
            if (pendingSound) chime();
        } catch (_) { /* Audio restrictions do not interrupt notifications. */ }
    }

    soundLabel();
    soundButton.addEventListener('click', async () => {
        soundOn = !soundOn;
        pendingSound = false;
        try { localStorage.setItem(storageKey, soundOn ? 'on' : 'muted'); } catch (_) {}
        soundLabel();
        if (soundOn) await unlockSound();
    });
    document.addEventListener('pointerdown', unlockSound, { passive: true });
    document.addEventListener('keydown', unlockSound);

    /* Desktop alerts: shown by the browser for a new notice once the person has allowed them. */
    const desktop = 'Notification' in window ? window.Notification : null;
    const desktopButton = document.getElementById('hrc-notif-desktop');
    function desktopLabel() {
        if (desktopButton) desktopButton.hidden = !desktop || desktop.permission !== 'default';
    }
    desktopLabel();
    if (desktopButton) desktopButton.addEventListener('click', async () => {
        try { await desktop.requestPermission(); } catch (_) { /* The browser refused to ask. */ }
        desktopLabel();
    });
    function desktopAlert(items) {
        if (!desktop || desktop.permission !== 'granted') return;
        // My Desk shows its own alert for a reminder that falls due while that page is open.
        const deskAlerts = !!document.querySelector('#dk-rem-desktop');
        items.filter(item => !(deskAlerts && String(item.title).startsWith('Reminder: '))).slice(0, 3).forEach(item => {
            try {
                const alert = new desktop(item.title, { body: item.body || '', tag: 'hrc-notice-' + item.id });
                alert.onclick = () => { window.focus(); window.location.assign(item.open_url); alert.close(); };
            } catch (_) { /* Some browsers only show alerts from a service worker. */ }
        });
    }

    function node(tag, className, text) {
        const element = document.createElement(tag);
        element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    }

    function render(feed) {
        const unread = Number(feed.unread) || 0, total = unread + alertCount;
        const badge = find('[data-notification-badge]');
        badge.textContent = String(total);
        badge.hidden = total === 0;
        document.getElementById('hrc-notif-toggle').setAttribute('aria-label', total + ' notifications');
        const summary = find('[data-notification-total]');
        summary.textContent = total ? total + ' Active' : 'All clear';
        summary.className = 'hrc-pill hrc-pill-sm ' + (total ? 'hrc-pill-red' : 'hrc-pill-green');
        find('[data-personal-count]').textContent = unread ? 'For you (' + unread + ')' : '';
        find('[data-personal-region]').hidden = unread === 0;
        find('[data-notification-empty]').hidden = total > 0;
        const items = [];
        for (const item of feed.items) {
            const url = new URL(item.open_url, window.location.origin);
            if (url.origin !== window.location.origin || !url.pathname.startsWith('/portal/notifications/')) continue;
            const link = node('a', 'hrc-notif-item hrc-notif-link');
            link.href = url.href;
            const copy = node('div', 'hrc-notif-copy');
            copy.append(node('div', 'hrc-notif-copy-title', item.title),
                node('div', 'hrc-notif-copy-body', item.body), node('div', 'hrc-notif-copy-time', item.at));
            link.append(node('div', 'hrc-notif-dot hrc-notif-dot-high'), copy);
            items.push(link);
        }
        find('[data-personal-items]').replaceChildren(...items);
    }

    // Asked once a minute: the 20 s check was most of the site's requests. A new notice chimes at most a minute late.
    const POLL_MS = 60000;

    async function refresh() {
        if (stopped) return;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(center.dataset.feedUrl, {
                credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                headers: { Accept: 'application/json' },
            });
            if ([401, 403, 419].includes(response.status)) { stopped = true; return; }
            if (!response.ok) return;
            const feed = await response.json();
            if (String(feed.user_id) !== center.dataset.userId) { stopped = true; return; }
            if (!Array.isArray(feed.items) || !Number.isInteger(feed.unread) || feed.unread < 0) return;
            render(feed);
            const fresh = feed.items.filter(item => !seen.has(item.id));
            feed.items.forEach(item => seen.add(item.id));
            if (fresh.length && soundOn) { pendingSound = true; chime(); }
            if (fresh.length) desktopAlert(fresh);
        } catch (_) { /* Keep the last successful bell on transient service failures. */ }
        finally {
            clearTimeout(timeout);
            if (!stopped) setTimeout(refresh, POLL_MS);
        }
    }
    setTimeout(refresh, POLL_MS);
})();
