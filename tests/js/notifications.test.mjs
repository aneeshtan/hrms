import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const path = new URL('../../public/assets/js/hr-notifications.js', import.meta.url);

function harness({ muted = false, hidden = false } = {}) {
    class Element {
        constructor() { this.children = []; this.hidden = false; this.dataset = {}; this.attrs = {}; this.events = {}; }
        append(...items) { this.children.push(...items); }
        replaceChildren(...items) { this.children = items; }
        setAttribute(key, value) { this.attrs[key] = value; }
        addEventListener(key, fn) { this.events[key] = fn; }
    }
    const selectors = new Map();
    const element = key => {
        if (!selectors.has(key)) selectors.set(key, new Element());
        return selectors.get(key);
    };
    const center = element('center');
    center.dataset = { userId: '7', alertCount: '2', feedUrl: '/portal/notifications', initialIds: '["old"]' };
    center.querySelector = element;
    const documentEvents = {};
    const timers = [];
    const storage = new Map(muted ? [['hrc_notification_sound_7', 'muted']] : []);
    let tones = 0;
    let feed = { user_id: 7, unread: 1, items: [{ id: 'old', title: 'Old notice', body: '', at: 'Now', open_url: '/portal/notifications/old/open' }] };
    let status = 200;
    class Audio {
        state = 'suspended'; currentTime = 0; destination = {};
        async resume() { this.state = 'running'; }
        createGain() { return { connect() {}, gain: { setValueAtTime() {}, exponentialRampToValueAtTime() {} } }; }
        createOscillator() { return { connect() {}, frequency: { setValueAtTime() {} }, start() { tones++; }, stop() {} }; }
    }
    const context = vm.createContext({
        window: { AudioContext: Audio, location: { origin: 'https://hr.test' } },
        document: { hidden, getElementById: id => id === 'hrc-notif-center' ? center : element('#' + id),
            createElement: () => new Element(), addEventListener: (key, fn) => { documentEvents[key] = fn; } },
        localStorage: { getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value) },
        URL, AbortController, Set, JSON,
        setTimeout: (fn, delay) => { const timer = { fn, delay }; timers.push(timer); return timer; },
        clearTimeout: timer => { const i = timers.indexOf(timer); if (i >= 0) timers.splice(i, 1); },
        fetch: async () => ({ ok: status === 200, status, json: async () => feed }),
    });
    vm.runInContext(readFileSync(path, 'utf8'), context);
    return {
        element, storage, tones: () => tones,
        unlock: async () => { await documentEvents.pointerdown(); },
        mute: async () => { await element('#hrc-notif-sound').events.click(); },
        setFeed: value => { feed = value; }, setStatus: value => { status = value; },
        poll: async () => { const i = timers.findIndex(timer => timer.delay === 60000); assert.ok(i >= 0); await timers.splice(i, 1)[0].fn(); },
        scheduled: () => timers.some(timer => timer.delay === 60000),
        delays: () => timers.map(timer => timer.delay).filter(delay => delay >= 20000),
    };
}
const notice = id => ({ id, title: '<img src=x onerror=alert(1)>', body: 'Review KYB', at: 'Now', open_url: '/portal/notifications/' + id + '/open' });

test('initial and unchanged notifications do not chime; new batches chime once and update the bell', async () => {
    const page = harness();
    await page.unlock();
    await page.poll();
    assert.equal(page.tones(), 0);
    page.setFeed({ user_id: 7, unread: 3, items: [notice('new-a'), notice('new-b'), notice('old')] });
    await page.poll();
    assert.equal(page.tones(), 2);
    assert.equal(page.element('[data-notification-badge]').textContent, '5');
    assert.equal(page.element('[data-personal-items]').children[0].children[1].children[0].textContent, notice('new-a').title);
    await page.poll();
    assert.equal(page.tones(), 2);
});

test('saved mute suppresses sound while notifications continue to refresh', async () => {
    const page = harness({ muted: true });
    await page.unlock();
    page.setFeed({ user_id: 7, unread: 1, items: [notice('new')] });
    await page.poll();
    assert.equal(page.tones(), 0);
    assert.equal(page.element('[data-notification-badge]').textContent, '3');
    await page.mute();
    assert.equal(page.storage.get('hrc_notification_sound_7'), 'on');
    page.setFeed({ user_id: 7, unread: 1, items: [notice('another')] });
    await page.poll();
    assert.equal(page.tones(), 2);
});

test('sound waits for browser interaction and does not repeat on later interaction', async () => {
    const page = harness();
    page.setFeed({ user_id: 7, unread: 1, items: [notice('new')] });
    await page.poll();
    assert.equal(page.tones(), 0);
    await page.unlock();
    assert.equal(page.tones(), 2);
    await page.unlock();
    assert.equal(page.tones(), 2);
});

test('failed refresh preserves the bell and session loss stops polling', async () => {
    const page = harness();
    await page.poll();
    page.setStatus(500);
    await page.poll();
    assert.equal(page.element('[data-notification-badge]').textContent, '3');
    assert.equal(page.scheduled(), true);
    page.setStatus(401);
    await page.poll();
    assert.equal(page.scheduled(), false);
});

test('identity changes stop polling without displaying another users notifications', async () => {
    const page = harness();
    page.setFeed({ user_id: 8, unread: 1, items: [notice('private')] });
    await page.poll();
    assert.equal(page.scheduled(), false);
    assert.equal(page.element('[data-personal-items]').children.length, 0);
});

test('reading every personal notification clears its label and polling can restore it', async () => {
    const page = harness();
    page.setFeed({ user_id: 7, unread: 0, items: [] });
    await page.poll();
    assert.equal(page.element('[data-personal-count]').textContent, '');
    assert.equal(page.element('[data-personal-region]').hidden, true);

    page.setFeed({ user_id: 7, unread: 1, items: [notice('new')] });
    await page.poll();
    assert.equal(page.element('[data-personal-count]').textContent, 'For you (1)');
    assert.equal(page.element('[data-personal-region]').hidden, false);
});

test('notifications are asked for once a minute, whether or not the tab is in view', async () => {
    assert.deepEqual(harness().delays(), [60000]);
    assert.deepEqual(harness({ hidden: true }).delays(), [60000]);
});
