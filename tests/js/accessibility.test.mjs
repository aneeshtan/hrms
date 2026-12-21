import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/assets/js/hr-accessibility.js', import.meta.url), 'utf8');

test('closing the external 360 dialog after KYB navigation restores page interaction', () => {
    let document;
    function element(className = '', parentElement = null) {
        const node = {
            tagName: 'DIV', classList: { contains: value => value === className },
            parentElement, children: [], style: {}, inert: false, isConnected: true,
            offsetWidth: 100, offsetHeight: 100, offsetParent: parentElement,
            contains(other) { return other === this || this.children.some(child => child.contains(other)); },
            closest(selector) {
                return selector === '.hrc-modal-backdrop'
                    ? (className === 'hrc-modal-backdrop' ? this : parentElement?.closest(selector)) : null;
            },
            querySelectorAll() { return []; },
            hasAttribute() { return true; },
            focus() { document.activeElement = this; },
        };
        parentElement?.children.push(node);
        return node;
    }
    const html = element();
    const body = element('', html);
    const shell = element('', body);
    const main = element('hrc-main', shell);
    const view = element('', main);
    view.id = 'view-kyc';
    const alreadyInert = element('', body);
    alreadyInert.inert = true;
    const backdrop = element('hrc-modal-backdrop', body);
    backdrop.style.display = 'none';
    const dialog = element('hrc-modal', backdrop);
    backdrop.querySelectorAll = () => [dialog];
    const opener = element('', main);
    document = {
        body, documentElement: html, activeElement: opener, readyState: 'complete',
        addEventListener() {},
        getElementById() {
            // No mobile drawer chrome in this dialog-isolation fixture.
            return null;
        },
        querySelector(selector) {
            if (selector === '.hrc-main') return main;
            if (selector.startsWith('.hrc-modal-backdrop:')) return backdrop.style.display === 'none' ? null : backdrop;
            return null;
        },
    };
    let observer;
    vm.runInNewContext(source, {
        document, window: {}, setTimeout: callback => callback(),
        requestAnimationFrame: callback => callback(),
        MutationObserver: class {
            constructor(callback) { this.callback = callback; observer = this; }
            observe(target) { this.target = target; }
        },
    });
    function mutate(target) {
        if (observer.target.contains(target)) observer.callback([{ target }]);
    }

    backdrop.style.display = 'flex';
    mutate(backdrop);
    // Navigation occurs while the jQuery closing animation still displays the dialog.
    mutate(view);
    assert.equal(shell.inert, true);
    backdrop.style.display = 'none';
    mutate(backdrop);

    assert.equal(shell.inert, false, 'KYB and navigation must stop being inert after the dialog closes');
    assert.equal(document.activeElement, opener, 'focus should leave the closed dialog');
    assert.equal(alreadyInert.inert, true, 'unrelated inert state must be preserved');
});

function sidebarFixture({ saved = null, storageBlocked = false, mobile = false } = {}) {
    const classes = new Set();
    const attrs = new Map();
    const listeners = new Map();
    const storage = new Map(saved === null ? [] : [['hrms.sidebar.collapsed', saved]]);
    const button = {
        setAttribute: (key, value) => attrs.set(key, value),
        addEventListener: (key, callback) => listeners.set(key, callback),
    };
    const root = { classList: {
        toggle(key, on) { if (on) classes.add(key); else classes.delete(key); },
        contains: key => classes.has(key),
    } };
    const documentListeners = new Map();
    const document = {
        readyState: 'complete', documentElement: root, body: {},
        addEventListener: (key, callback) => documentListeners.set(key, callback),
        getElementById: () => null,
        querySelector: selector => selector === '.hrc-sidebar-toggle' ? button : null,
    };
    vm.runInNewContext(source, {
        document, window: { matchMedia: () => ({ matches: mobile }) },
        localStorage: {
            getItem(key) { if (storageBlocked) throw new Error('Storage blocked'); return storage.get(key) ?? null; },
            setItem(key, value) { if (storageBlocked) throw new Error('Storage blocked'); storage.set(key, value); },
        },
        setTimeout: callback => callback(), requestAnimationFrame: callback => callback(),
        MutationObserver: class { observe() {} },
    });
    return { classes, attrs, storage, documentListeners, click: () => listeners.get('click')() };
}

test('desktop sidebar collapses, persists through navigation and refresh, and expands again', () => {
    const ui = sidebarFixture();
    assert.equal(ui.attrs.get('aria-expanded'), 'true');
    ui.click();
    assert.equal(ui.classes.has('hrc-sidebar-collapsed'), true);
    assert.equal(ui.attrs.get('aria-label'), 'Expand sidebar');
    assert.equal(ui.attrs.get('aria-expanded'), 'false');
    assert.equal(ui.storage.get('hrms.sidebar.collapsed'), 'true');
    ui.documentListeners.get('hrc:viewchange')?.();
    assert.equal(ui.classes.has('hrc-sidebar-collapsed'), true);
    const refreshed = sidebarFixture({ saved: ui.storage.get('hrms.sidebar.collapsed') });
    assert.equal(refreshed.attrs.get('aria-expanded'), 'false');
    refreshed.click();
    assert.equal(refreshed.classes.has('hrc-sidebar-collapsed'), false);
    assert.equal(refreshed.storage.get('hrms.sidebar.collapsed'), 'false');
});

test('sidebar remains usable when browser storage is blocked', () => {
    const ui = sidebarFixture({ storageBlocked: true });
    ui.click();
    assert.equal(ui.classes.has('hrc-sidebar-collapsed'), true);
    ui.click();
    assert.equal(ui.classes.has('hrc-sidebar-collapsed'), false);
});

test('mobile does not change the saved desktop sidebar preference', () => {
    const ui = sidebarFixture({ saved: 'true', mobile: true });
    ui.click();
    assert.equal(ui.storage.get('hrms.sidebar.collapsed'), 'true');
});

function drawerFixture({ narrow = true } = {}) {
    let document;
    function node(name) {
        const attrs = new Map();
        const listeners = new Map();
        const classes = new Set();
        return {
            name, attrs, listeners, hidden: false, isConnected: true,
            classList: { toggle(key, on) { if (on) classes.add(key); else classes.delete(key); }, contains: key => classes.has(key) },
            getAttribute: key => attrs.has(key) ? attrs.get(key) : null,
            setAttribute: (key, value) => attrs.set(key, String(value)),
            removeAttribute: key => attrs.delete(key),
            addEventListener: (key, callback) => listeners.set(key, callback),
            querySelector() { return null; },
            querySelectorAll() { return []; },
            contains(other) { return other === this; },
            focus() { document.activeElement = this; },
            blur() {},
        };
    }
    const menu = node('menu');
    menu.setAttribute('aria-expanded', 'false');
    const sidebar = node('sidebar');
    const drawer = node('drawer');
    const backdrop = node('backdrop');
    backdrop.hidden = true;
    const heading = node('heading');
    const documentListeners = new Map();
    const body = node('body');
    const query = {
        matches: narrow, listener: null,
        addEventListener(key, callback) { if (key === 'change') this.listener = callback; },
    };
    document = {
        readyState: 'complete', documentElement: node('html'), body, activeElement: heading,
        addEventListener: (key, callback) => documentListeners.set(key, callback),
        getElementById: id => ({ 'hrc-nav-drawer': drawer, 'hrc-nav-backdrop': backdrop })[id] ?? null,
        querySelector: selector => ({ '.hrc-mobile-menu': menu, '.hrc-sidebar': sidebar })[selector] ?? null,
    };
    vm.runInNewContext(source, {
        document, window: { matchMedia: () => query },
        localStorage: { getItem: () => null, setItem() {} },
        getComputedStyle: () => ({ display: 'block' }),
        setTimeout: callback => callback(), requestAnimationFrame: callback => callback(),
        MutationObserver: class { observe() {} },
    });
    return {
        menu, drawer, body, document, documentListeners, heading,
        click: () => menu.listeners.get('click')({ preventDefault() {}, stopPropagation() {} }),
        resize(matches) { query.matches = matches; query.listener(); },
    };
}

test('the closed nav drawer is hidden from screen readers only in the narrow layout', () => {
    assert.equal(drawerFixture({ narrow: true }).drawer.getAttribute('aria-hidden'), 'true');
    assert.equal(drawerFixture({ narrow: false }).drawer.getAttribute('aria-hidden'), null, 'the desktop sidebar stays readable');
});

test('rotating past 900px with the menu open closes it and leaves the sidebar readable', () => {
    const ui = drawerFixture({ narrow: true });
    ui.click();
    assert.equal(ui.menu.getAttribute('aria-expanded'), 'true');
    assert.equal(ui.body.classList.contains('hrc-nav-open'), true);
    assert.equal(ui.drawer.getAttribute('aria-hidden'), null);

    ui.resize(false);
    assert.equal(ui.menu.getAttribute('aria-expanded'), 'false');
    assert.equal(ui.body.classList.contains('hrc-nav-open'), false, 'page scroll must not stay locked');
    assert.equal(ui.drawer.getAttribute('aria-hidden'), null);
    assert.equal(ui.drawer.getAttribute('role'), null);

    ui.resize(true);
    assert.equal(ui.drawer.getAttribute('aria-hidden'), 'true', 'back in the narrow layout the closed drawer is hidden again');
});

test('closing the open drawer returns focus to the menu button, a page change with it closed does not', () => {
    const ui = drawerFixture({ narrow: true });
    ui.menu.focus();
    ui.click();
    ui.drawer.focus();
    ui.documentListeners.get('keydown')({ key: 'Escape', preventDefault() {} });
    assert.equal(ui.document.activeElement, ui.menu);

    ui.heading.focus();
    ui.documentListeners.get('hrc:viewchange')();
    assert.equal(ui.document.activeElement, ui.heading, 'the page heading keeps focus after navigation');
    assert.equal(ui.drawer.getAttribute('aria-hidden'), 'true');
});
