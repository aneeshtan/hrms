/**
 * Team page, Office layout tab: draws the floor plan from App\Team\OfficeFloor and, for people who manage the team,
 * lets them drag people onto seats ("Seat people") or move, resize, add and remove seats, rooms and furniture
 * ("Arrange layout"). Each change is saved as it is made (TeamOfficeLayoutController) and the plan is read again every
 * few seconds, so what one person changes moves on everyone's open page.
 *
 * Plan units: 1 unit is 2 cm, so a 60-unit seat is a 1.2 m desk with its chair.
 */
(function () {
    'use strict';
    const root = document.getElementById('office-layout');
    const dataEl = document.getElementById('ol-data');
    if (!root || !dataEl) return;
    const D = JSON.parse(dataEl.textContent);

    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const canEdit = root.dataset.canEdit === '1';
    const W = D.size.width, H = D.size.height, GRID = D.size.grid, SEAT = D.size.seat;
    const METRES = 0.02;
    const POLL_MS = 4000;
    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const floor = $('ol-floor'), sizer = $('ol-sizer'), stage = $('ol-stage');
    const inspector = $('ol-inspector'), rosterList = $('ol-roster-list'), roster = $('ol-roster'), palette = $('ol-palette');
    const legend = $('ol-legend'), statusEl = $('ol-status'), summary = $('ol-summary'), undoBtn = $('ol-undo'), find = $('ol-find');

    /* Department colours: identity only, never green, amber or red, which the portal keeps for status. */
    const HUES = ['#5429FF', '#0051FF', '#007A78', '#B4188F', '#7A3FB8', '#1670AB', '#4F4778', '#96502F'];
    const ROOM_KINDS = { office: 'Office', meeting: 'Meeting room', service: 'Pantry, toilets or server', zone: 'Open area' };
    const FIXTURE_KINDS = { table: 'Table', sofa: 'Sofa or chairs', storage: 'Storage', plant: 'Plants', counter: 'Counter', tv: root.dataset.tvLabel || 'Leaderboard TV' };

    const items = new Map(), els = new Map(), people = new Map(), departments = new Map();
    const selected = new Set();
    let version = D.version, mode = root.dataset.mode, zoom = 1, autoFit = true, filter = null;
    let pending = [], sending = false, dragging = false, undoStack = [];

    /* ---------- People, departments and what a seat shows ---------- */
    function adoptLists(data) {
        people.clear();
        departments.clear();
        (data.departments || []).forEach((d, i) => departments.set(d.id, { ...d, index: i }));
        (data.people || []).forEach(p => people.set(p.id, p));
        const firsts = {};
        people.forEach(p => { const f = p.name.trim().split(/\s+/)[0].toLowerCase(); firsts[f] = (firsts[f] || 0) + 1; });
        people.forEach(p => {
            const parts = p.name.trim().split(/\s+/);
            p.initials = ((parts[0] || '?')[0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
            p.short = firsts[parts[0].toLowerCase()] > 1 && parts.length > 1 ? `${parts[0]} ${parts[parts.length - 1][0]}.` : parts[0];
        });
        $('ol-people-list').innerHTML = [...people.values()].map(p => `<option value="${esc(p.name)}">`).join('');
        $('ol-departments-list').innerHTML = [...departments.values()].map(d => `<option value="${esc(d.name)}">`).join('');
    }
    function hash(text) { let h = 0; for (const ch of text) h = (h * 31 + ch.codePointAt(0)) >>> 0; return h; }
    function department(id, text) {
        if (id && departments.has(id)) { const d = departments.get(id); return { key: 'd' + id, name: d.name, color: HUES[d.index % HUES.length] }; }
        if (text) return { key: 't' + text.toLowerCase(), name: text, color: HUES[hash(text.toLowerCase()) % HUES.length] };
        return null;
    }
    function who(seat) {
        if (seat.user_id && people.has(seat.user_id)) { const p = people.get(seat.user_id); return { name: p.name, short: p.short, initials: p.initials, title: p.title, userId: p.id }; }
        if (seat.person) { const parts = seat.person.split(/\s+/); return { name: seat.person, short: parts[0], initials: (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase(), title: '', text: seat.person }; }
        return null;
    }
    /* The seat's own department wins; otherwise the department of whoever sits there. */
    function seatDepartment(seat) {
        return department(seat.department_id, seat.department) || (seat.user_id && people.has(seat.user_id) ? department(people.get(seat.user_id).department_id, null) : null);
    }
    const seats = () => [...items.values()].filter(i => i.type === 'seat');
    const seatOf = userId => seats().find(s => s.user_id === userId);

    /* ---------- Drawing ---------- */
    function build(item) {
        const el = document.createElement('div');
        el.className = `ol-item ol-${item.type}`;
        el.dataset.id = item.id;
        if (item.type === 'seat') {
            el.tabIndex = 0;
            el.setAttribute('role', 'button');
            el.innerHTML = '<span class="ol-desk"></span><span class="ol-chair"><span class="ol-initials"></span></span><span class="ol-name"></span>';
        } else {
            el.innerHTML = '<span class="ol-label"></span>' + (canEdit ? '<span class="ol-resize" aria-hidden="true"></span>' : '');
        }
        stage.appendChild(el);
        els.set(item.id, el);
        return el;
    }
    function place(el, item) {
        el.style.transform = `translate(${item.x}px,${item.y}px)`;
        el.style.width = item.w + 'px';
        el.style.height = item.h + 'px';
    }
    function paint(item) {
        const el = els.get(item.id) || build(item);
        place(el, item);
        el.classList.toggle('is-selected', selected.has(item.id));
        if (item.type !== 'seat') {
            el.dataset.kind = item.kind;
            el.querySelector('.ol-label').textContent = item.label || '';
            el.classList.toggle('is-small', item.w < 90 || item.h < 50);
            el.tabIndex = mode === 'arrange' ? 0 : -1;
            el.setAttribute('aria-label', `${item.label || (item.type === 'room' ? ROOM_KINDS[item.kind] : FIXTURE_KINDS[item.kind])}, ${item.type === 'room' ? 'room' : 'furniture'}`);
            return el;
        }
        const person = who(item), dept = seatDepartment(item);
        el.dataset.r = item.r;
        el.classList.toggle('is-taken', !!person);
        el.classList.toggle('is-held', !person && !!dept);
        el.classList.toggle('is-dim', filter !== null && (filter === 'free' ? !!person : dept?.key !== filter));
        el.style.setProperty('--ol-dept', dept ? dept.color : '#0D0141');
        el.querySelector('.ol-initials').textContent = person ? person.initials : '';
        el.querySelector('.ol-name').textContent = person ? person.short : (dept ? dept.name : '');
        const said = [person ? person.name : (dept ? `Kept for ${dept.name}` : 'Free seat'), person && dept ? dept.name : '', item.label || ''].filter(Boolean).join(', ');
        el.title = said;
        el.setAttribute('aria-label', said);
        el.setAttribute('aria-pressed', String(selected.has(item.id)));
        return el;
    }
    function animate(el, name) {
        if (reduceMotion.matches) return;
        el.classList.remove(name);
        void el.offsetWidth;
        el.classList.add(name);
        el.addEventListener('animationend', () => el.classList.remove(name), { once: true });
    }
    function drop(id) {
        const el = els.get(id);
        els.delete(id);
        items.delete(id);
        selected.delete(id);
        if (!el) return;
        if (reduceMotion.matches) { el.remove(); return; }
        el.classList.add('is-leaving');
        el.addEventListener('animationend', () => el.remove(), { once: true });
    }

    /* The plan as the server has it. With `remote`, what someone else changed is pointed out as it arrives. */
    function reconcile(list, remote) {
        const next = new Map(list.map(i => [i.id, i]));
        let changed = false;
        [...items.keys()].forEach(id => { if (!next.has(id)) { drop(id); changed = true; } });
        next.forEach((item, id) => {
            const before = items.get(id);
            items.set(id, item);
            if (before && JSON.stringify(before) === JSON.stringify(item)) return;
            changed = true;
            const el = paint(item);
            if (!before) { if (remote) animate(el, 'is-new'); return; }
            if (remote && item.type === 'seat' && (before.user_id !== item.user_id || before.person !== item.person)) animate(el, 'is-landed');
        });
        if (!changed) return false;
        seats().forEach(paint);
        refreshPanels();
        return true;
    }
    function refreshPanels() {
        renderSummary();
        renderLegend();
        renderRoster();
        if (!inspector.contains(document.activeElement)) renderInspector();
    }

    function renderSummary() {
        const all = seats(), taken = all.filter(s => who(s)).length;
        const waiting = [...people.values()].filter(p => !seatOf(p.id)).length;
        const count = (n, one, many) => `${n} ${n === 1 ? one : many}`;
        summary.textContent = `${count(all.length, 'seat', 'seats')}: ${taken} taken, ${all.length - taken} free.`
            + (canEdit && waiting ? ` ${count(waiting, 'person has', 'people have')} no seat yet.` : '');
    }
    function renderLegend() {
        const groups = new Map();
        let free = 0;
        seats().forEach(s => {
            if (!who(s)) free++;
            const d = seatDepartment(s);
            if (d) groups.set(d.key, { ...d, n: (groups.get(d.key)?.n || 0) + 1 });
        });
        if (filter && filter !== 'free' && !groups.has(filter)) filter = null;
        const chip = (key, label, n, color) => `<button type="button" data-ol-filter="${esc(key)}" aria-pressed="${filter === key}">`
            + `<i style="background:${color || 'transparent'}"${color ? '' : ' class="free"'}></i>${esc(label)}<b>${n}</b></button>`;
        legend.innerHTML = [...groups.values()].sort((a, b) => a.name.localeCompare(b.name)).map(g => chip(g.key, g.name, g.n, g.color)).join('')
            + chip('free', 'Free seats', free, null);
    }
    function renderRoster() {
        if (!rosterList) return;
        const waiting = [...people.values()].filter(p => !seatOf(p.id));
        $('ol-roster-title').textContent = waiting.length ? `Not seated (${waiting.length})` : 'Everyone has a seat';
        const groups = new Map();
        waiting.forEach(p => {
            const d = department(p.department_id, null) || { key: 'none', name: 'No department', color: '#0D0141' };
            if (!groups.has(d.key)) groups.set(d.key, { ...d, list: [] });
            groups.get(d.key).list.push(p);
        });
        rosterList.innerHTML = [...groups.values()].map(g => `<div class="ol-roster-group"><h4><i style="background:${g.color}"></i>${esc(g.name)}</h4>`
            + g.list.map(p => `<button type="button" class="ol-person" data-ol-person="${p.id}" style="--ol-dept:${g.color}">`
                + `<span class="ol-avatar">${esc(p.initials)}</span><span><b>${esc(p.name)}</b><small>${esc(p.title)}</small></span></button>`).join('') + '</div>').join('')
            || '<p class="ol-hint">Drag someone from their seat back here to free it.</p>';
    }

    /* ---------- The panel for what is selected ---------- */
    function renderInspector() {
        const chosen = [...selected].map(id => items.get(id)).filter(Boolean);
        if (!chosen.length) {
            inspector.innerHTML = `<p class="ol-hint">${mode === 'arrange' ? 'Select something on the plan to rename, resize or remove it.'
                : mode === 'seat' ? 'Drag a person onto a seat, or select a seat and type who sits there.'
                    : 'Select a seat to see who sits there.'}</p>`;
            return;
        }
        const tools = mode === 'arrange' ? `<div class="ol-row">${chosen.some(i => i.type === 'seat') ? '<button type="button" class="ol-btn" data-ol-act="turn">Turn</button>' : ''}`
            + '<button type="button" class="ol-btn" data-ol-act="duplicate">Duplicate</button><button type="button" class="ol-btn danger" data-ol-act="remove">Remove</button></div>' : '';
        if (chosen.length > 1) {
            inspector.innerHTML = `<h3>${chosen.length} items selected</h3>${tools}`;
            return;
        }
        const item = chosen[0];
        const field = (name, label, value, attrs = '') => `<div class="ol-field"><label for="ol-f-${name}">${label}</label><input id="ol-f-${name}" data-ol-field="${name}" value="${esc(value ?? '')}" ${attrs}></div>`;
        if (item.type !== 'seat') {
            const kinds = item.type === 'room' ? ROOM_KINDS : FIXTURE_KINDS;
            inspector.innerHTML = `<h3>${item.type === 'room' ? 'Room' : 'Furniture'}</h3>` + field('label', 'Name', item.label, 'maxlength="60"')
                + `<div class="ol-field"><label for="ol-f-kind">Kind</label><select id="ol-f-kind" data-ol-field="kind">${Object.entries(kinds).map(([k, v]) => `<option value="${k}"${k === item.kind ? ' selected' : ''}>${v}</option>`).join('')}</select></div>`
                + `<div class="ol-row">${field('w', 'Width, m', (item.w * METRES).toFixed(1), 'type="number" min="0.4" step="0.2" inputmode="decimal"')}${field('h', 'Depth, m', (item.h * METRES).toFixed(1), 'type="number" min="0.4" step="0.2" inputmode="decimal"')}</div>${tools}`;
            return;
        }
        const person = who(item), dept = seatDepartment(item), own = department(item.department_id, item.department);
        if (!canEdit) {
            inspector.innerHTML = `<h3>${esc(person ? person.name : 'Free seat')}</h3><dl class="ol-facts">`
                + (person?.title ? `<div><dt>Role</dt><dd>${esc(person.title)}</dd></div>` : '')
                + (dept ? `<div><dt>Department</dt><dd><i style="background:${dept.color}"></i>${esc(dept.name)}</dd></div>` : '')
                + (item.label ? `<div><dt>Seat</dt><dd>${esc(item.label)}</dd></div>` : '') + '</dl>';
            return;
        }
        inspector.innerHTML = `<h3>${esc(person ? person.name : (item.label || 'Seat'))}</h3>`
            + (person?.title ? `<p class="ol-sub">${esc(person.title)}</p>` : '')
            + field('person', 'Who sits here', person ? person.name : '', 'list="ol-people-list" maxlength="80" autocomplete="off" placeholder="Nobody yet"')
            + field('department', 'Department', own ? own.name : '', `list="ol-departments-list" maxlength="80" autocomplete="off" placeholder="${esc(dept && !own ? dept.name + ', from the person' : 'None')}"`)
            + field('label', 'Seat name', item.label, 'maxlength="60" placeholder="Workstation"')
            + (person || own ? '<div class="ol-row"><button type="button" class="ol-btn" data-ol-act="clear">Free this seat</button></div>' : '') + tools;
    }
    inspector.addEventListener('change', event => {
        const name = event.target.dataset.olField, item = items.get([...selected][0]);
        if (!name || !item) return;
        const value = event.target.value.trim(), next = { ...item };
        if (name === 'label') next.label = value || null;
        else if (name === 'kind') next.kind = value;
        else if (name === 'w' || name === 'h') {
            const units = Math.round((parseFloat(value) || 0) / METRES / GRID) * GRID;
            next[name] = Math.max(2 * GRID, Math.min(name === 'w' ? W - item.x : H - item.y, units));
        } else if (name === 'department') {
            const match = [...departments.values()].find(d => d.name.toLowerCase() === value.toLowerCase());
            next.department_id = match ? match.id : null;
            next.department = match ? null : (value || null);
        } else if (name === 'person') {
            const match = [...people.values()].find(p => p.name.toLowerCase() === value.toLowerCase());
            return seatPerson(item.id, match ? { userId: match.id } : (value ? { text: value } : null));
        }
        commit([{ op: 'upsert', id: item.id, item: next }]);
    });
    inspector.addEventListener('click', event => {
        const act = event.target.closest('[data-ol-act]')?.dataset.olAct;
        if (act === 'turn') turnSelected();
        else if (act === 'duplicate') duplicateSelected();
        else if (act === 'remove') removeSelected();
        else if (act === 'clear') {
            const item = items.get([...selected][0]);
            if (item) commit([{ op: 'upsert', id: item.id, item: { ...item, user_id: null, person: null, department_id: null, department: null } }]);
        }
    });

    /* ---------- Changing the plan ---------- */
    function setStatus(text, isError) {
        statusEl.textContent = text;
        statusEl.classList.toggle('is-error', !!isError);
    }
    /* Applies operations here at once, remembers how to undo them, and queues them for the server. */
    function commit(ops, { undoable = true } = {}) {
        if (!canEdit || !ops.length) return;
        const inverse = [];
        ops.forEach(op => {
            const before = items.get(op.id);
            inverse.unshift(before ? { op: 'upsert', id: op.id, item: before } : { op: 'remove', id: op.id });
            if (op.op === 'remove') { drop(op.id); return; }
            items.set(op.id, op.item);
        });
        if (undoable) { undoStack.push(inverse); if (undoStack.length > 40) undoStack.shift(); }
        if (undoBtn) undoBtn.disabled = !undoStack.length;
        items.forEach(paint);
        refreshPanels();
        renderInspector();
        pending.push(...ops);
        flush();
    }
    function undo() {
        const inverse = undoStack.pop();
        if (inverse) commit(inverse.filter(op => op.op === 'upsert' || items.has(op.id)), { undoable: false });
        if (undoBtn) undoBtn.disabled = !undoStack.length;
    }
    async function send(method, url, body) {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': root.dataset.csrf },
            body: body ? JSON.stringify(body) : undefined,
        });
        let json = {};
        try { json = await response.json(); } catch (e) {}
        if (!response.ok) {
            throw new Error(json.errors ? [...new Set(Object.values(json.errors).flat())].join(' ') : (json.message || 'The change could not be saved. Check your connection and try again.'));
        }
        return json;
    }
    async function flush() {
        if (sending || !pending.length) return;
        sending = true;
        const ops = pending;
        pending = [];
        setStatus('Saving…');
        try {
            const json = await send('PATCH', root.dataset.url, { ops });
            version = json.version;
            adoptLists(json);
            if (!pending.length && !dragging) reconcile(json.items, false);
            setStatus('All changes saved.');
        } catch (error) {
            pending = [];
            undoStack = [];
            if (undoBtn) undoBtn.disabled = true;
            setStatus(`${error.message} The plan below is the last saved one.`, true);
            try { const json = await send('GET', root.dataset.url); version = json.version; adoptLists(json); reconcile(json.items, false); } catch (e) {}
        }
        sending = false;
        if (pending.length) flush();
    }
    async function poll() {
        if (document.hidden || !root.offsetParent || sending || pending.length || dragging) return;
        try {
            const json = await send('GET', `${root.dataset.url}?version=${version}`);
            if (!json.items || sending || pending.length || dragging) return;
            version = json.version;
            adoptLists(json);
            if (reconcile(json.items, true)) setStatus('Updated with a change someone else made.');
        } catch (e) {}
    }

    function seatPerson(seatId, person) {
        const seat = items.get(seatId);
        if (!seat) return;
        const ops = [];
        if (person?.userId) {
            const old = seatOf(person.userId);
            if (old && old.id !== seatId) ops.push({ op: 'upsert', id: old.id, item: { ...old, user_id: null } });
        }
        ops.push({ op: 'upsert', id: seatId, item: { ...seat, user_id: person?.userId || null, person: person?.text || null } });
        commit(ops);
        if (els.get(seatId) && person) animate(els.get(seatId), 'is-landed');
    }
    /* Whoever sits at `fromId` moves to `toId`; if that seat was taken, the two swap. */
    function moveOccupant(fromId, toId) {
        const from = items.get(fromId), to = items.get(toId);
        if (!from || !to || fromId === toId) return;
        commit([
            { op: 'upsert', id: toId, item: { ...to, user_id: from.user_id, person: from.person } },
            { op: 'upsert', id: fromId, item: { ...from, user_id: to.user_id, person: to.person } },
        ]);
        animate(els.get(toId), 'is-landed');
        if (who(items.get(fromId))) animate(els.get(fromId), 'is-landed');
    }

    const newId = prefix => prefix + '-' + Math.random().toString(36).slice(2, 10).padEnd(8, '0');
    const snap = n => Math.round(n / GRID) * GRID;
    function visibleCentre() {
        const box = floor.getBoundingClientRect(), stageBox = stage.getBoundingClientRect();
        return { x: (box.left + box.width / 2 - stageBox.left) / zoom, y: (box.top + Math.min(box.height, window.innerHeight - box.top) / 2 - stageBox.top) / zoom };
    }
    function add(kind) {
        const centre = visibleCentre();
        const seat = (x, y, r) => ({ id: newId('seat'), type: 'seat', x, y, w: SEAT, h: SEAT, r, label: 'Workstation', user_id: null, person: null, department_id: null, department: null });
        let fresh;
        if (kind === 'seat') fresh = [seat(-SEAT / 2, -SEAT / 2, 0)];
        else if (kind === 'pod') fresh = [seat(-SEAT, -SEAT, 180), seat(0, -SEAT, 180), seat(-SEAT, 0, 0), seat(0, 0, 0)];
        else if (kind === 'room') fresh = [{ id: newId('room'), type: 'room', x: -100, y: -70, w: 200, h: 140, label: 'New room', kind: 'office' }];
        else fresh = [{ id: newId('fix'), type: 'fixture', x: -40, y: -20, w: 80, h: 40, label: null, kind: 'table' }];
        const minX = Math.min(...fresh.map(i => i.x)), minY = Math.min(...fresh.map(i => i.y));
        const maxX = Math.max(...fresh.map(i => i.x + i.w)), maxY = Math.max(...fresh.map(i => i.y + i.h));
        /* The nearest clear spot to the middle of what is on screen: new things never land on top of a seat or furniture. */
        const solid = [...items.values()].filter(i => i.type !== 'room');
        const clear = (ox, oy) => minX + ox >= 0 && minY + oy >= 0 && maxX + ox <= W && maxY + oy <= H
            && !solid.some(i => i.x < maxX + ox && i.x + i.w > minX + ox && i.y < maxY + oy && i.y + i.h > minY + oy);
        const cx = snap(centre.x), cy = snap(centre.y);
        let ox = Math.max(-minX, Math.min(W - maxX, cx)), oy = Math.max(-minY, Math.min(H - maxY, cy));
        search: for (let ring = 0; ring <= 30; ring++) {
            for (let a = -ring; a <= ring; a++) {
                for (const [dx, dy] of [[a, -ring], [a, ring], [-ring, a], [ring, a]]) {
                    if (clear(cx + dx * 2 * GRID, cy + dy * 2 * GRID)) { ox = cx + dx * 2 * GRID; oy = cy + dy * 2 * GRID; break search; }
                }
            }
        }
        fresh.forEach(i => { i.x += ox; i.y += oy; });
        selected.clear();
        fresh.forEach(i => selected.add(i.id));
        commit(fresh.map(i => ({ op: 'upsert', id: i.id, item: i })));
        fresh.forEach(i => animate(els.get(i.id), 'is-new'));
    }
    function duplicateSelected() {
        const copies = [...selected].map(id => items.get(id)).filter(Boolean).map(i => ({
            ...i, id: newId(i.type === 'seat' ? 'seat' : i.type === 'room' ? 'room' : 'fix'),
            x: Math.min(W - i.w, i.x + 2 * GRID), y: Math.min(H - i.h, i.y + 2 * GRID),
            ...(i.type === 'seat' ? { user_id: null, person: null } : {}),
        }));
        if (!copies.length) return;
        selected.clear();
        copies.forEach(i => selected.add(i.id));
        commit(copies.map(i => ({ op: 'upsert', id: i.id, item: i })));
        copies.forEach(i => animate(els.get(i.id), 'is-new'));
    }
    function removeSelected() {
        const ids = [...selected];
        selected.clear();
        commit(ids.map(id => ({ op: 'remove', id })));
    }
    function turnSelected() {
        commit([...selected].map(id => items.get(id)).filter(i => i?.type === 'seat').map(i => ({ op: 'upsert', id: i.id, item: { ...i, r: (i.r + 90) % 360 } })));
    }
    function nudge(dx, dy) {
        const chosen = [...selected].map(id => items.get(id)).filter(Boolean);
        if (!chosen.length) return;
        dx = Math.max(-Math.min(...chosen.map(i => i.x)), Math.min(W - Math.max(...chosen.map(i => i.x + i.w)), dx));
        dy = Math.max(-Math.min(...chosen.map(i => i.y)), Math.min(H - Math.max(...chosen.map(i => i.y + i.h)), dy));
        if (dx || dy) commit(chosen.map(i => ({ op: 'upsert', id: i.id, item: { ...i, x: i.x + dx, y: i.y + dy } })));
    }

    /* ---------- Selecting ---------- */
    function select(ids, { add: keep = false } = {}) {
        if (!keep) selected.clear();
        ids.forEach(id => selected.add(id));
        items.forEach(paint);
        renderInspector();
    }
    function locate(seatId) {
        const el = els.get(seatId);
        if (!el) return;
        select([seatId]);
        el.scrollIntoView({ block: 'center', inline: 'center', behavior: reduceMotion.matches ? 'auto' : 'smooth' });
        animate(el, 'is-found');
    }

    /* ---------- Dragging on the floor ---------- */
    const toPlan = event => { const box = stage.getBoundingClientRect(); return { x: (event.clientX - box.left) / zoom, y: (event.clientY - box.top) / zoom }; };
    function track(el, event, onMove, onEnd) {
        el.setPointerCapture?.(event.pointerId);
        const move = e => { if (e.pointerId === event.pointerId) onMove(e); };
        const end = e => {
            if (e.pointerId !== event.pointerId) return;
            el.removeEventListener('pointermove', move);
            el.removeEventListener('pointerup', end);
            el.removeEventListener('pointercancel', end);
            onEnd(e, e.type === 'pointercancel');
        };
        el.addEventListener('pointermove', move);
        el.addEventListener('pointerup', end);
        el.addEventListener('pointercancel', end);
    }
    function guides(lines) {
        stage.querySelectorAll('.ol-guide').forEach(g => g.remove());
        lines.forEach(line => {
            const g = document.createElement('i');
            g.className = `ol-guide ${line.axis}`;
            g.style[line.axis === 'v' ? 'left' : 'top'] = line.at + 'px';
            stage.appendChild(g);
        });
    }
    /* Edges and centres of everything that is not being moved, for lining things up. */
    function alignment(box, others) {
        const out = { dx: 0, dy: 0, lines: [] };
        [['x', 'w', 'v', 'dx'], ['y', 'h', 'h', 'dy']].forEach(([pos, size, axis, key]) => {
            let best = null;
            const mine = [box[pos], box[pos] + box[size] / 2, box[pos] + box[size]];
            others.forEach(o => [o[pos], o[pos] + o[size] / 2, o[pos] + o[size]].forEach(theirs => mine.forEach(m => {
                const gap = theirs - m;
                if (Math.abs(gap) <= 6 && (!best || Math.abs(gap) < Math.abs(best.gap))) best = { gap, at: theirs };
            })));
            if (best) { out[key] = best.gap; out.lines.push({ axis, at: best.at }); }
        });
        return out;
    }
    function startMove(event, el) {
        const id = el.dataset.id;
        if (event.shiftKey) { selected.has(id) ? selected.delete(id) : selected.add(id); select([], { add: true }); el.focus({ preventScroll: true }); return; }
        if (!selected.has(id)) select([id]);
        el.focus({ preventScroll: true });
        const moving = [...selected].map(i => items.get(i)).filter(Boolean);
        const start = moving.map(i => ({ id: i.id, x: i.x, y: i.y }));
        const others = [...items.values()].filter(i => !selected.has(i.id));
        const bounds = { x: Math.min(...moving.map(i => i.x)), y: Math.min(...moving.map(i => i.y)) };
        bounds.w = Math.max(...moving.map(i => i.x + i.w)) - bounds.x;
        bounds.h = Math.max(...moving.map(i => i.y + i.h)) - bounds.y;
        const origin = { x: event.clientX, y: event.clientY };
        let moved = false, last = { dx: 0, dy: 0 };
        track(el, event, e => {
            if (!moved && Math.hypot(e.clientX - origin.x, e.clientY - origin.y) < 4) return;
            if (!moved) { moved = dragging = true; moving.forEach(i => els.get(i.id).classList.add('is-dragging')); }
            let dx = snap((e.clientX - origin.x) / zoom), dy = snap((e.clientY - origin.y) / zoom);
            const line = e.altKey ? { dx: 0, dy: 0, lines: [] } : alignment({ ...bounds, x: bounds.x + dx, y: bounds.y + dy }, others);
            dx = Math.max(-bounds.x, Math.min(W - bounds.x - bounds.w, dx + line.dx));
            dy = Math.max(-bounds.y, Math.min(H - bounds.y - bounds.h, dy + line.dy));
            guides(line.lines);
            last = { dx, dy };
            moving.forEach((i, n) => place(els.get(i.id), { ...i, x: start[n].x + dx, y: start[n].y + dy }));
            const box = floor.getBoundingClientRect();
            if (e.clientX > box.right - 28) floor.scrollLeft += 14; else if (e.clientX < box.left + 28) floor.scrollLeft -= 14;
        }, (e, cancelled) => {
            guides([]);
            dragging = false;
            if (!moved) return;
            moving.forEach(i => { const node = els.get(i.id); node.classList.remove('is-dragging'); animate(node, 'is-settled'); });
            if (cancelled || (!last.dx && !last.dy)) { moving.forEach(paint); return; }
            commit(moving.map((i, n) => ({ op: 'upsert', id: i.id, item: { ...i, x: start[n].x + last.dx, y: start[n].y + last.dy } })));
        });
    }
    function startResize(event, el) {
        const item = items.get(el.dataset.id), origin = { x: event.clientX, y: event.clientY };
        let size = { w: item.w, h: item.h };
        select([item.id]);
        dragging = true;
        el.classList.add('is-dragging');
        track(el, event, e => {
            size = {
                w: Math.max(2 * GRID, Math.min(W - item.x, snap(item.w + (e.clientX - origin.x) / zoom))),
                h: Math.max(2 * GRID, Math.min(H - item.y, snap(item.h + (e.clientY - origin.y) / zoom))),
            };
            place(el, { ...item, ...size });
        }, (e, cancelled) => {
            dragging = false;
            el.classList.remove('is-dragging');
            if (cancelled || (size.w === item.w && size.h === item.h)) { paint(item); return; }
            commit([{ op: 'upsert', id: item.id, item: { ...item, ...size } }]);
        });
    }
    function startMarquee(event) {
        const from = toPlan(event);
        let box = null, band = null;
        track(stage, event, e => {
            const to = toPlan(e);
            box = { x: Math.min(from.x, to.x), y: Math.min(from.y, to.y), w: Math.abs(to.x - from.x), h: Math.abs(to.y - from.y) };
            if (!band && box.w + box.h < 6) return;
            if (!band) { band = document.createElement('i'); band.className = 'ol-marquee'; stage.appendChild(band); }
            place(band, box);
        }, () => {
            band?.remove();
            if (!band) { select([]); return; }
            select([...items.values()].filter(i => i.x < box.x + box.w && i.x + i.w > box.x && i.y < box.y + box.h && i.y + i.h > box.y).map(i => i.id));
        });
    }

    /* A person picked up from the list or from a seat: a chip follows the pointer and lands on the seat it is let go over. */
    function startPersonDrag(event, source) {
        const el = source.el, origin = { x: event.clientX, y: event.clientY };
        let ghost = null, target = null, overRoster = false;
        const clearTarget = () => { target?.classList.remove('is-target'); target = null; roster?.classList.remove('is-target'); overRoster = false; };
        const fly = (to, then) => {
            if (!ghost) return then?.();
            const node = ghost;
            ghost = null;
            if (reduceMotion.matches || !to) { node.remove(); return then?.(); }
            const box = node.getBoundingClientRect();
            node.classList.add('is-flying');
            node.style.transform = `translate(${to.left + to.width / 2 - box.width / 2}px,${to.top + to.height / 2 - box.height / 2}px) scale(.6)`;
            node.style.opacity = '0';
            node.addEventListener('transitionend', () => node.remove(), { once: true });
            setTimeout(() => node.remove(), 400);
            then?.();
        };
        track(el, event, e => {
            if (!ghost && Math.hypot(e.clientX - origin.x, e.clientY - origin.y) < 5) return;
            if (!ghost) {
                dragging = true;
                ghost = document.createElement('div');
                ghost.className = 'ol-ghost';
                ghost.style.setProperty('--ol-dept', source.color);
                ghost.innerHTML = `<span class="ol-avatar">${esc(source.person.initials)}</span><b>${esc(source.person.name)}</b>`;
                root.appendChild(ghost);
                el.classList.add('is-source');
                root.classList.add('is-seating');
            }
            ghost.style.transform = `translate(${e.clientX + 10}px,${e.clientY + 10}px)`;
            const under = document.elementFromPoint(e.clientX, e.clientY);
            const seat = under?.closest('.ol-seat');
            clearTarget();
            if (seat && seat !== el) { target = seat; seat.classList.add('is-target'); } else if (source.seatId && roster && under?.closest('#ol-roster')) { overRoster = true; roster.classList.add('is-target'); }
            const box = floor.getBoundingClientRect();
            if (e.clientY > box.top && e.clientY < box.bottom) {
                if (e.clientX > box.right - 28) floor.scrollLeft += 14; else if (e.clientX < box.left + 28 && e.clientX > box.left) floor.scrollLeft -= 14;
            }
        }, (e, cancelled) => {
            const seatId = target?.dataset.id, toRoster = overRoster;
            el.classList.remove('is-source');
            root.classList.remove('is-seating');
            clearTarget();
            dragging = false;
            if (!ghost) { if (source.seatId) select([source.seatId]); return; }
            if (cancelled || (!seatId && !toRoster)) return fly(el.getBoundingClientRect());
            if (toRoster) {
                const seat = items.get(source.seatId);
                return fly(roster.getBoundingClientRect(), () => commit([{ op: 'upsert', id: seat.id, item: { ...seat, user_id: null, person: null } }]));
            }
            fly(els.get(seatId).querySelector('.ol-chair').getBoundingClientRect(), () => {
                if (source.seatId) moveOccupant(source.seatId, seatId); else seatPerson(seatId, { userId: source.person.userId });
                select([seatId]);
            });
        });
    }

    stage.addEventListener('pointerdown', event => {
        if (event.button !== 0) return;
        const el = event.target.closest('.ol-item');
        if (mode === 'arrange') {
            if (el) event.preventDefault();
            if (el && event.target.closest('.ol-resize')) return startResize(event, el);
            if (el) return startMove(event, el);
            if (event.pointerType === 'mouse') { event.preventDefault(); floor.focus({ preventScroll: true }); startMarquee(event); } else select([]);
            return;
        }
        if (!el || !el.classList.contains('ol-seat')) { select([]); return; }
        const seat = items.get(el.dataset.id), person = who(seat);
        if (mode === 'seat' && person) {
            event.preventDefault();
            el.focus({ preventScroll: true });
            return startPersonDrag(event, { el, seatId: seat.id, person, color: seatDepartment(seat)?.color || '#0D0141' });
        }
        select([seat.id]);
    });
    rosterList?.addEventListener('pointerdown', event => {
        const chip = event.target.closest('[data-ol-person]');
        if (!chip || event.button !== 0 || mode !== 'seat') return;
        const p = people.get(Number(chip.dataset.olPerson));
        event.preventDefault();
        chip.focus({ preventScroll: true });
        startPersonDrag(event, { el: chip, seatId: null, person: { ...p, userId: p.id }, color: chip.style.getPropertyValue('--ol-dept') });
    });
    /* Without dragging: with a seat selected, choosing someone in the list seats them there. */
    rosterList?.addEventListener('click', event => {
        const chip = event.target.closest('[data-ol-person]');
        const seat = selected.size === 1 ? items.get([...selected][0]) : null;
        if (!chip || mode !== 'seat') return;
        if (seat?.type === 'seat') seatPerson(seat.id, { userId: Number(chip.dataset.olPerson) });
        else setStatus('Select a seat first, then choose who sits there. Or drag the person onto a seat.');
    });

    /* ---------- Keyboard ---------- */
    root.addEventListener('keydown', event => {
        if (event.target.matches('input, select, textarea')) return;
        const key = event.key, command = event.metaKey || event.ctrlKey;
        const seatEl = event.target.closest?.('.ol-item');
        if ((key === 'Enter' || key === ' ') && seatEl) {
            event.preventDefault();
            select([seatEl.dataset.id]);
            if (mode === 'seat') inspector.querySelector('[data-ol-field="person"]')?.focus();
            return;
        }
        if (key === 'Escape') { select([]); return; }
        if (!canEdit) return;
        if (command && key.toLowerCase() === 'z') { event.preventDefault(); undo(); return; }
        if (mode !== 'arrange' || !selected.size) return;
        const step = event.shiftKey ? 5 * GRID : GRID;
        const moves = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
        if (moves[key]) { event.preventDefault(); nudge(...moves[key]); } else if (key === 'Delete' || key === 'Backspace') { event.preventDefault(); removeSelected(); } else if (key.toLowerCase() === 'r' && !command) turnSelected();
        else if (command && key.toLowerCase() === 'd') { event.preventDefault(); duplicateSelected(); }
    });

    /* ---------- Toolbar ---------- */
    function setMode(next) {
        mode = next;
        root.dataset.mode = next;
        root.querySelectorAll('[data-ol-mode]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.olMode === next)));
        if (palette) palette.hidden = next !== 'arrange';
        if (roster) roster.hidden = next !== 'seat';
        select([...selected].filter(id => next === 'arrange' || items.get(id)?.type === 'seat'));
    }
    root.querySelectorAll('[data-ol-mode]').forEach(b => b.addEventListener('click', () => setMode(b.dataset.olMode)));
    palette?.addEventListener('click', event => { const kind = event.target.closest('[data-ol-add]')?.dataset.olAdd; if (kind) add(kind); });
    undoBtn?.addEventListener('click', undo);
    legend.addEventListener('click', event => {
        const key = event.target.closest('[data-ol-filter]')?.dataset.olFilter;
        if (!key) return;
        filter = filter === key ? null : key;
        seats().forEach(paint);
        renderLegend();
    });
    function findPerson() {
        const query = find.value.trim().toLowerCase();
        if (!query) return;
        const seat = seats().find(s => who(s)?.name.toLowerCase() === query) || seats().find(s => who(s)?.name.toLowerCase().includes(query));
        if (seat) { locate(seat.id); setStatus(''); return; }
        const waiting = [...people.values()].find(p => p.name.toLowerCase().includes(query));
        const chip = waiting && rosterList?.querySelector(`[data-ol-person="${waiting.id}"]`);
        if (chip) { chip.scrollIntoView({ block: 'nearest' }); animate(chip, 'is-found'); }
        setStatus(waiting ? `${waiting.name} has no seat yet.` : `Nobody called "${find.value.trim()}" is on the plan.`);
    }
    find.addEventListener('change', findPerson);
    find.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); findPerson(); } });

    /* ---------- Zoom ---------- */
    function setZoom(next, anchor) {
        const before = zoom;
        zoom = Math.max(0.2, Math.min(3, next));
        const box = floor.getBoundingClientRect();
        const at = anchor || { x: box.width / 2, y: box.height / 2 };
        const planX = (floor.scrollLeft + at.x) / before, planY = (floor.scrollTop + at.y) / before;
        root.style.setProperty('--ol-k', zoom);
        sizer.style.width = W * zoom + 'px';
        sizer.style.height = H * zoom + 'px';
        root.classList.toggle('is-far', zoom < 0.5);
        floor.scrollLeft = planX * zoom - at.x;
        floor.scrollTop = planY * zoom - at.y;
        $('ol-zoom-value').textContent = Math.round(zoom * 100) + '%';
    }
    function fit() {
        const width = floor.clientWidth;
        if (!width) return;
        const tallest = Math.max(380, window.innerHeight - 190);
        autoFit = true;
        setZoom(Math.min(width / W, tallest / H));
        floor.style.height = Math.min(H * zoom, tallest) + 2 + 'px';
    }
    $('ol-zoom-in').addEventListener('click', () => { autoFit = false; setZoom(zoom * 1.25); });
    $('ol-zoom-out').addEventListener('click', () => { autoFit = false; setZoom(zoom / 1.25); });
    $('ol-zoom-fit').addEventListener('click', fit);
    floor.addEventListener('wheel', event => {
        if (!event.ctrlKey && !event.metaKey) return;
        event.preventDefault();
        autoFit = false;
        const box = floor.getBoundingClientRect();
        setZoom(zoom * Math.exp(-event.deltaY / 300), { x: event.clientX - box.left, y: event.clientY - box.top });
    }, { passive: false });
    new ResizeObserver(() => { if (autoFit) fit(); }).observe(floor);

    /* ---------- Start ---------- */
    stage.style.width = W + 'px';
    stage.style.height = H + 'px';
    adoptLists(D);
    D.items.forEach(item => { items.set(item.id, item); paint(item); });
    refreshPanels();
    renderInspector();
    if (canEdit) setMode(mode);
    fit();
    requestAnimationFrame(() => root.classList.add('is-ready'));
    setInterval(poll, POLL_MS);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
})();
