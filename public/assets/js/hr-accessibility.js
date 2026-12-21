/* Keyboard and dialog support for server-rendered and dynamically added UI. */
(function () {
 'use strict';
 const focusSelector = 'a[href],button:not([disabled]),input:not([disabled]):not([type="hidden"]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
 let active = null;
 let previousFocus = null;
 let serial = 0;
 const isolated = new Map();
 function restoreBackground() { isolated.forEach((previous,node) => { node.inert = previous; }); isolated.clear(); }
 function isolateBackground(dialog) {
  let branch = dialog;
  while (branch && branch.parentElement && branch.parentElement !== document.documentElement) {
   Array.from(branch.parentElement.children).forEach(sibling => {
    if (sibling !== branch && !['SCRIPT','STYLE','LINK'].includes(sibling.tagName)) {
     if (!isolated.has(sibling)) isolated.set(sibling, sibling.inert);
     sibling.inert = true;
    }
   });
   branch = branch.parentElement;
  }
 }
  function visible(node) {
   if (!node || node.hidden || (node.style && node.style.display === 'none')) return false;
   const parent = node.closest('.hrc-modal-backdrop');
   if (parent && (parent.hidden || (parent.style && parent.style.display === 'none'))) return false;
   if (node.offsetParent === null && (!node.style || node.style.position !== 'fixed')) {
    if (getComputedStyle(node).position !== 'fixed') return false;
   }
   return node.offsetWidth > 0 || node.offsetHeight > 0 || (node.getClientRects && node.getClientRects().length > 0);
  }
  function focusable(dialog) { return Array.from(dialog.querySelectorAll(focusSelector)).filter(visible); }
  function refresh() {
   // The customer profile (c360-page) is a page beside the menu, not a dialog: it never locks the rest of the app.
   const openBackdrop = document.querySelector('.hrc-modal-backdrop:not(.c360-page):not([style*="display:none"]):not([style*="display: none"])');
   const dialogs = openBackdrop ? Array.from(openBackdrop.querySelectorAll('.hrc-modal')).filter(visible) : [];
   const next = dialogs[dialogs.length - 1] || null;
   if (next === active) return;
   restoreBackground();
   if (next) {
    if (!next.hasAttribute('aria-modal')) next.setAttribute('aria-modal', 'true');
    if (!active) previousFocus = document.activeElement;
    active = next;
    (focusable(active)[0] || active).focus();
    isolateBackground(active);
   } else {
    active = null;
    if (previousFocus && previousFocus.isConnected) previousFocus.focus();
    previousFocus = null;
   }
  }
 document.addEventListener('keydown', function (event) {
  if (!active) return;
  if (event.key === 'Escape') {
   const close = active.querySelector('.hrc-modal-close');
   if (close) { event.preventDefault(); close.click(); }
  }
  if (event.key === 'Tab') {
   const items = focusable(active);
   if (!items.length) { event.preventDefault(); active.focus(); return; }
   const first = items[0], last = items[items.length - 1];
   if (event.shiftKey && (document.activeElement === first || !active.contains(document.activeElement) || document.activeElement === active)) {
    event.preventDefault(); last.focus();
   } else if (!event.shiftKey && (document.activeElement === last || !active.contains(document.activeElement))) {
    event.preventDefault(); first.focus();
   }
  }
 });
 document.addEventListener('focusin', function (event) {
  if (active && !active.contains(event.target)) (focusable(active)[0] || active).focus();
 });
 function start() {
  const sidebarToggle = document.querySelector('.hrc-sidebar-toggle');
  if (sidebarToggle) {
   const root = document.documentElement;
   function setCollapsed(collapsed) {
    root.classList.toggle('hrc-sidebar-collapsed', collapsed);
    sidebarToggle.setAttribute('aria-expanded', String(!collapsed));
    sidebarToggle.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
    sidebarToggle.setAttribute('title', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
   }
   let collapsed = root.classList.contains('hrc-sidebar-collapsed');
   try { collapsed = localStorage.getItem('hrms.sidebar.collapsed') === 'true'; } catch (_) {}
   setCollapsed(collapsed);
   sidebarToggle.addEventListener('click', function () {
    if (window.matchMedia('(max-width: 900px)').matches) return;
    const next = !root.classList.contains('hrc-sidebar-collapsed');
    setCollapsed(next);
    try { localStorage.setItem('hrms.sidebar.collapsed', String(next)); } catch (_) {}
   });
  }
  document.addEventListener('keydown', function(event) {
   if (event.key === 'Enter' || event.key === ' ') {
    const control = event.target && event.target.closest && event.target.closest('.js-nav-switch:not(button):not(a), .js-view-360:not(button):not(a)');
    if (control) { event.preventDefault(); control.click(); }
   }
  });
  const menu = document.querySelector('.hrc-mobile-menu');
  const sidebar = document.querySelector('.hrc-sidebar');
  const drawer = document.getElementById('hrc-nav-drawer');
  const backdrop = document.getElementById('hrc-nav-backdrop');
  const closeBtn = drawer && drawer.querySelector('.hrc-nav-drawer-close');
  if (menu && sidebar && drawer) {
   let menuReturnFocus = null;
   // At 900px and below the sidebar is a drawer behind the Menu button; above it, the same element is the visible
   // sidebar, so it is hidden from screen readers only while it is a closed drawer.
   const narrowLayout = typeof window.matchMedia === 'function' ? window.matchMedia('(max-width: 900px)') : null;
   function isNarrowLayout() { return !narrowLayout || narrowLayout.matches; }
   function hideClosedDrawer() {
    if (isNarrowLayout() && menu.getAttribute('aria-expanded') !== 'true') drawer.setAttribute('aria-hidden', 'true');
    else drawer.removeAttribute('aria-hidden');
   }
   function drawerFocusable() {
    return Array.from(drawer.querySelectorAll(focusSelector)).filter(function (node) {
     return !node.disabled && node.getAttribute('aria-hidden') !== 'true' && getComputedStyle(node).display !== 'none';
    });
   }
   function setMenu(open, restoreFocus) {
    const wasOpen = menu.getAttribute('aria-expanded') === 'true';
    sidebar.classList.toggle('is-menu-open', open);
    menu.setAttribute('aria-expanded', String(open));
    document.body.classList.toggle('hrc-nav-open', open);
    hideClosedDrawer();
    if (open) {
     drawer.setAttribute('role', 'dialog');
     drawer.setAttribute('aria-modal', 'true');
     drawer.setAttribute('aria-labelledby', 'hrc-nav-drawer-title');
     if (backdrop) backdrop.hidden = false;
     if (!wasOpen) menuReturnFocus = document.activeElement;
     // Wait a paint so visibility:visible applies; focusing inside visibility:hidden is ignored.
     if (typeof menu.blur === 'function') menu.blur();
     requestAnimationFrame(function () {
      requestAnimationFrame(function () {
       const first = closeBtn || drawerFocusable()[0] || drawer.querySelector('.hrc-nav-item');
       if (first) {
        try { first.focus({preventScroll: true}); } catch (e) { first.focus(); }
       }
      });
     });
    } else {
     drawer.removeAttribute('role');
     drawer.removeAttribute('aria-modal');
     if (backdrop) backdrop.hidden = true;
     // Only a drawer that was open hands focus back; a page change with the menu closed keeps focus where it went.
     if (!wasOpen || restoreFocus === false) { menuReturnFocus = null; return; }
     const restore = menuReturnFocus && menuReturnFocus.isConnected ? menuReturnFocus : menu;
     menuReturnFocus = null;
     restore.focus({preventScroll: true});
    }
   }
   hideClosedDrawer();
   if (narrowLayout) {
    // Rotating a tablet past 900px with the menu open closes it, so the page is not left scroll-locked; focus stays
    // where it is, since the drawer becomes the visible sidebar. Coming back below 900px hides the closed drawer again.
    const onLayoutChange = function () {
     if (!narrowLayout.matches && menu.getAttribute('aria-expanded') === 'true') setMenu(false, false);
     hideClosedDrawer();
    };
    if (typeof narrowLayout.addEventListener === 'function') narrowLayout.addEventListener('change', onLayoutChange);
    else if (typeof narrowLayout.addListener === 'function') narrowLayout.addListener(onLayoutChange);
   }
   menu.addEventListener('click', function (event) {
    event.preventDefault();
    event.stopPropagation();
    setMenu(menu.getAttribute('aria-expanded') !== 'true');
   });
   if (closeBtn) closeBtn.addEventListener('click', function () { setMenu(false); });
   if (backdrop) backdrop.addEventListener('click', function () { setMenu(false); });
   document.addEventListener('hrc:viewchange', function () { setMenu(false); });
   document.addEventListener('keydown', function (event) {
    if (menu.getAttribute('aria-expanded') !== 'true') return;
    if (event.key === 'Escape') {
     event.preventDefault();
     setMenu(false);
     return;
    }
    if (event.key !== 'Tab') return;
    const items = drawerFocusable();
    if (!items.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    if (event.shiftKey && (document.activeElement === first || !drawer.contains(document.activeElement))) {
     event.preventDefault();
     last.focus();
    } else if (!event.shiftKey && (document.activeElement === last || !drawer.contains(document.activeElement))) {
     event.preventDefault();
     first.focus();
    }
   });
   drawer.querySelectorAll('.hrc-nav-item').forEach(function (link) {
    link.addEventListener('click', function () { setMenu(false); });
   });
  }
   // Portal dialogs are siblings of the app shell, outside .hrc-main.
   // Observe their closing animations too so background inert/focus state is restored.
   const targetObs = document.body;
   let queued = false;
   new MutationObserver(function (mutations) {
    const relevant = mutations.some(function (m) {
     const t = m.target;
     return t && (t.classList?.contains('hrc-modal') || t.classList?.contains('hrc-modal-backdrop') || (t.id && t.id.startsWith('view-')));
    });
    if (!relevant) return;
    if (queued) return;
    queued = true;
    requestAnimationFrame(function () { queued = false; refresh(); });
   }).observe(targetObs, {childList: true, subtree: true, attributes: true, attributeFilter: ['style', 'class', 'hidden']});
   if (window.requestIdleCallback) {
    requestIdleCallback(refresh);
   } else {
    setTimeout(refresh, 0);
   }
 }
 if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
 else start();
}());

/* Page tabs on phones are one row that scrolls sideways (hr-responsive.css): keep the selected tab in view, and
   mark a row that has tabs still to its right so its right edge fades. */
(function () {
 'use strict';
 const stripSelector = '.hrc-page-tabs:not(.kyc-kind-tabs),.hrc-settings-tabs,.hrc-rb-tabs';
 const main = document.getElementById('main-content');
 if (!main) return;
 function mark(strip) {
  strip.classList.toggle('has-more-end', strip.scrollWidth - strip.clientWidth - strip.scrollLeft > 4);
 }
 function selectedTab(strip) {
  return strip.querySelector(':scope > [aria-selected="true"],:scope > [aria-pressed="true"],:scope > .active');
 }
 function reveal(strip, smooth) {
  mark(strip);
  if (strip.scrollWidth <= strip.clientWidth + 1) return;
  const tab = selectedTab(strip);
  if (!tab) return;
  const stripBox = strip.getBoundingClientRect();
  const tabBox = tab.getBoundingClientRect();
  if (tabBox.width === 0) return;
  if (tabBox.left >= stripBox.left && tabBox.right <= stripBox.right - 36) return;
  const left = strip.scrollLeft + tabBox.left - stripBox.left - (stripBox.width - tabBox.width) / 2;
  const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  strip.scrollTo({ left: Math.max(0, left), behavior: smooth && !reduced ? 'smooth' : 'auto' });
 }
 function revealAll() { main.querySelectorAll(stripSelector).forEach(strip => reveal(strip, false)); }
 new MutationObserver(records => {
  const strips = new Set();
  records.forEach(record => {
   const strip = record.type === 'childList' ? record.target : record.target.parentElement;
   if (strip instanceof Element && strip.matches(stripSelector)) strips.add(strip);
  });
  strips.forEach(strip => reveal(strip, true));
 }).observe(main, { subtree: true, childList: true, attributes: true, attributeFilter: ['aria-selected', 'aria-pressed'] });
 main.addEventListener('scroll', event => {
  if (event.target instanceof Element && event.target.matches(stripSelector)) mark(event.target);
 }, { capture: true, passive: true });
 window.addEventListener('hashchange', () => setTimeout(revealAll, 120));
 window.addEventListener('resize', revealAll);
 if (document.readyState === 'complete') setTimeout(revealAll, 120); else window.addEventListener('load', () => setTimeout(revealAll, 120));
})();

/* The phone bottom bar (hr-responsive.css): it marks the open page, and More opens the menu. */
(function () {
 'use strict';
 const bar = document.getElementById('hrc-bottom-nav');
 const menu = document.querySelector('.hrc-mobile-menu');
 if (!bar) return;
 const more = bar.querySelector('.hrc-bottom-nav-more');
 const links = Array.from(bar.querySelectorAll('a[data-view]'));
 function markCurrent(view) {
  let listed = false;
  links.forEach(link => {
   const selected = link.dataset.view === view;
   listed = listed || selected;
   if (selected) link.setAttribute('aria-current', 'page');
   else link.removeAttribute('aria-current');
  });
  if (more) more.classList.toggle('is-current', !listed);
 }
 document.addEventListener('hrc:viewchange', event => markCurrent(event.detail && event.detail.view));
 const active = document.querySelector('.hrc-nav-item.active[data-view]');
 if (active) markCurrent(active.dataset.view);
 if (!more || !menu) return;
 more.addEventListener('click', () => menu.click());
 new MutationObserver(() => more.setAttribute('aria-expanded', menu.getAttribute('aria-expanded') === 'true' ? 'true' : 'false'))
  .observe(menu, { attributes: true, attributeFilter: ['aria-expanded'] });
})();
