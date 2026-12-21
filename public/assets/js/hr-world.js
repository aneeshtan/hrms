/* The People area's world map (resources/views/hr/world/index.blade.php). The engine in vendor/world-globe.min.js
   draws the Earth; this script places the cities, filters the people, draws today's trips over the picture, keeps the
   panel beside it and makes the picture to download. A person is shown at the city of their company or branch. */
(function () {
    'use strict';

    var root = document.getElementById('world-map');
    var source = document.getElementById('wm-data');
    if (!root || !source) { return; }

    var payload = JSON.parse(source.textContent);
    var data = payload.snapshot;
    var labels = payload.labels;
    var $ = function (id) { return document.getElementById(id); };
    var stage = $('wm-stage');
    var canvas = $('wm-canvas');
    var routes = $('wm-routes');
    var pinLayer = $('wm-pins');
    var panel = $('wm-panel');
    var form = $('wm-filters');
    var stateLine = $('wm-state');
    var still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var FILTERS = ['country', 'company', 'department', 'type', 'today', 'gender', 'nationality'];
    var filters = { q: '' };
    var globe = null;
    var selected = null;
    var listBy = 'cities';
    var shown = [];
    var arcs = [];
    var matched = [];
    var pins = {};
    var leads = [];
    var tour = { on: false, at: -1, timer: 0 };
    var failed = false;
    var updatedAt = new Date(data.as_of);

    // ── Small helpers ─────────────────────────────────────────────────────────────────────────────────────────────
    function el(tag, attributes, children) {
        var node = document.createElement(tag);
        Object.keys(attributes || {}).forEach(function (name) {
            if (name === 'text') { node.textContent = attributes[name]; } else if (name === 'on') {
                Object.keys(attributes.on).forEach(function (type) { node.addEventListener(type, attributes.on[type]); });
            } else if (attributes[name] !== null && attributes[name] !== undefined && attributes[name] !== false) {
                node.setAttribute(name, attributes[name] === true ? '' : attributes[name]);
            }
        });
        (children || []).forEach(function (child) { if (child) { node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child); } });
        return node;
    }
    function count(number, one, many) { return number.toLocaleString('en') + ' ' + (number === 1 ? one : many); }
    function day(date) {
        return new Date(date + 'T00:00:00Z').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' });
    }
    function byId(list) { var map = {}; list.forEach(function (item) { map[item.id] = item; }); return map; }
    function clock(zone, seconds) {
        try {
            return new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', second: seconds ? '2-digit' : undefined, hour12: false, timeZone: zone }).format(new Date());
        } catch (error) { return ''; }
    }
    function offset(zone) {
        try {
            var part = new Intl.DateTimeFormat('en-GB', { timeZone: zone, timeZoneName: 'shortOffset' }).formatToParts(new Date())
                .filter(function (piece) { return piece.type === 'timeZoneName'; })[0];
            return part ? part.value.replace('GMT', 'UTC') : '';
        } catch (error) { return ''; }
    }

    // ── Which people, in which cities ─────────────────────────────────────────────────────────────────────────────
    function companyFamily(id) {
        var family = {};
        var queue = [Number(id)];
        while (queue.length) {
            var next = queue.shift();
            if (family[next]) { continue; }
            family[next] = true;
            data.companies.forEach(function (company) { if (company.parent_id === next) { queue.push(company.id); } });
        }
        return family;
    }

    function compute() {
        var sites = {};
        data.sites.forEach(function (site) { sites[site.key] = site; });
        var family = filters.company ? companyFamily(filters.company) : null;
        var words = filters.q.toLowerCase().split(/\s+/).filter(Boolean);

        matched = data.people.filter(function (person) {
            var site = sites[person.site];
            if (!site) { return false; }
            if (filters.country && site.country !== filters.country) { return false; }
            if (family && !family[person.company_id]) { return false; }
            if (filters.department && String(person.department_id) !== filters.department) { return false; }
            if (filters.type && person.type !== filters.type) { return false; }
            if (filters.today && person.today !== filters.today) { return false; }
            if (filters.gender && person.gender !== filters.gender) { return false; }
            if (filters.nationality && person.nationality !== filters.nationality) { return false; }
            var text = (person.name + ' ' + (person.title || '')).toLowerCase();
            return words.every(function (word) { return text.indexOf(word) !== -1; });
        });

        var groups = {};
        matched.forEach(function (person) {
            var group = groups[person.site] || (groups[person.site] = { site: sites[person.site], people: [], leave: 0, travel: 0 });
            group.people.push(person);
            if (person.today !== 'base') { group[person.today]++; }
        });
        shown = Object.keys(groups).map(function (key) { return groups[key]; }).sort(function (a, b) {
            return b.people.length - a.people.length || a.site.city.localeCompare(b.site.city);
        });
        arcs = matched.filter(function (person) { return person.today === 'travel' && person.trip && person.trip.lat !== null; }).map(function (person, index) {
            var from = sites[person.site];
            return { from: [from.lng, from.lat], to: [person.trip.lng, person.trip.lat], city: person.trip.city, phase: (index * 0.37) % 1 };
        });
        // A trip's city is named once, and not at all where a pin already names it.
        var named = {};
        arcs.forEach(function (arc) {
            var key = arc.to[0].toFixed(1) + ',' + arc.to[1].toFixed(1);
            arc.named = !named[key] && !shown.some(function (group) { return Math.abs(group.site.lng - arc.to[0]) < 0.6 && Math.abs(group.site.lat - arc.to[1]) < 0.6; });
            named[key] = true;
        });
        if (selected && !groups[selected]) { selected = null; }
    }

    function totals() {
        var countries = {};
        var away = { leave: 0, travel: 0 };
        shown.forEach(function (group) { countries[group.site.country] = true; away.leave += group.leave; away.travel += group.travel; });
        return { people: matched.length, cities: shown.length, countries: Object.keys(countries).length, leave: away.leave, travel: away.travel, base: matched.length - away.leave - away.travel };
    }

    function filterWords() {
        var words = [];
        FILTERS.forEach(function (name) {
            var field = form.elements[name];
            if (field && field.value) { words.push(field.options[field.selectedIndex].textContent.trim()); }
        });
        if (filters.q) { words.push('“' + filters.q + '”'); }
        return words;
    }

    // ── The pins: one button per city, gathered into one while they overlap ───────────────────────────────────────
    function radius(people) { return Math.max(9, Math.min(26, 7 + Math.sqrt(people) * 2.6)); }

    function syncPins() {
        var wanted = {};
        shown.forEach(function (group, index) {
            wanted[group.site.key] = true;
            var pin = pins[group.site.key];
            if (!pin) {
                var dot = el('span', { class: 'wm-pin-dot' });
                var name = el('span', { class: 'wm-pin-name' });
                var button = el('button', { type: 'button', class: 'wm-pin', on: { click: function () { choosePin(group.site.key); } } }, [el('span', { class: 'wm-pin-pulse', 'aria-hidden': 'true' }), dot, name]);
                pinLayer.appendChild(button);
                pin = pins[group.site.key] = { button: button, dot: dot, name: name };
            }
            pin.group = group;
            pin.button.style.setProperty('--wm-beat', (index % 7) * 0.4 + 's');
        });
        Object.keys(pins).forEach(function (key) {
            if (!wanted[key]) { pins[key].button.remove(); delete pins[key]; }
        });
        // In the order of the list, so the Tab key walks the biggest cities first.
        shown.forEach(function (group) { pinLayer.appendChild(pins[group.site.key].button); });
    }

    function layoutPins() {
        if (!globe) { return; }
        var size = globe.size();
        leads = [];
        shown.forEach(function (group) {
            var pin = pins[group.site.key];
            var spot = globe.project(group.site.lng, group.site.lat, 0);
            pin.x = spot.x; pin.y = spot.y;
            pin.front = spot.front && spot.x > -40 && spot.y > -40 && spot.x < size.width + 40 && spot.y < size.height + 40;
            pin.lead = null; pin.total = group.people.length; pin.members = [group];
            if (!pin.front) { return; }
            for (var i = 0; i < leads.length; i++) {
                var lead = leads[i];
                if (Math.hypot(lead.x - pin.x, lead.y - pin.y) < radius(lead.total) + 12) {
                    pin.lead = lead; lead.total += group.people.length; lead.members.push(group);
                    return;
                }
            }
            leads.push(pin);
        });

        var taken = [];
        shown.forEach(function (group) {
            var pin = pins[group.site.key];
            var visible = pin.front && !pin.lead;
            pin.button.hidden = !visible;
            if (!visible) { return; }
            var r = radius(pin.total);
            var isSelected = pin.members.some(function (member) { return member.site.key === selected; });
            var title = pin.group.site.city + (pin.members.length > 1 ? ' and ' + (pin.members.length - 1) + ' nearby' : '');
            var box = { left: pin.x - title.length * 3.6 - 10, right: pin.x + title.length * 3.6 + 10, top: pin.y + r + 2, bottom: pin.y + r + 26 };
            var clear = isSelected || taken.every(function (other) { return box.right < other.left || box.left > other.right || box.bottom < other.top || box.top > other.bottom; });
            if (clear) { taken.push(box); }
            taken.push({ left: pin.x - r, right: pin.x + r, top: pin.y - r, bottom: pin.y + r });
            pin.labelled = clear;
            pin.title = title;
            pin.button.style.transform = 'translate(' + pin.x.toFixed(1) + 'px,' + pin.y.toFixed(1) + 'px)';
            pin.button.style.setProperty('--wm-size', (r * 2).toFixed(1) + 'px');
            pin.button.classList.toggle('is-selected', isSelected);
            pin.button.classList.toggle('is-labelled', clear);
            pin.button.classList.toggle('is-away', pin.members.some(function (member) { return member.leave + member.travel > 0; }));
            var shownCount = pin.total > 999 ? Math.round(pin.total / 100) / 10 + 'k' : String(pin.total);
            if (pin.dot.textContent !== shownCount) { pin.dot.textContent = shownCount; }
            if (pin.name.textContent !== title) {
                pin.name.textContent = title;
                pin.button.setAttribute('aria-label', pin.members.map(function (member) { return member.site.city; }).join(', ') + ': ' + count(pin.total, 'person', 'people'));
            }
        });
    }

    function choosePin(key) {
        var pin = pins[key];
        stopTour();
        if (pin && pin.members.length > 1 && globe.view().zoom < 0.9) {
            // Several cities under one pin: go closer until they come apart.
            var lng = 0; var lat = 0; var all = 0;
            pin.members.forEach(function (member) { lng += member.site.lng * member.people.length; lat += member.site.lat * member.people.length; all += member.people.length; });
            globe.flyTo({ lon: lng / all, lat: lat / all, zoom: Math.min(1, globe.view().zoom + 0.26) }, 0.9);
            return;
        }
        select(key, true);
    }

    function select(key, fly) {
        selected = key;
        var group = shown.filter(function (candidate) { return candidate.site.key === key; })[0];
        if (globe) {
            globe.setSpin(!selected && !tour.on);
            if (group && fly) { globe.flyTo({ lon: group.site.lng, lat: group.site.lat, zoom: Math.max(globe.view().zoom, 0.5) }); }
        }
        renderPanel();
        layoutPins();
    }

    // ── Today's trips, drawn over the Earth ───────────────────────────────────────────────────────────────────────
    var RAD = Math.PI / 180;
    function unit(lng, lat) { return [Math.cos(lat * RAD) * Math.sin(lng * RAD), Math.sin(lat * RAD), Math.cos(lat * RAD) * Math.cos(lng * RAD)]; }
    function along(arc) {
        if (arc.points) { return arc.points; }
        var a = unit(arc.from[0], arc.from[1]);
        var b = unit(arc.to[0], arc.to[1]);
        var angle = Math.acos(Math.max(-1, Math.min(1, a[0] * b[0] + a[1] * b[1] + a[2] * b[2])));
        var steps = 56;
        arc.points = [];
        for (var i = 0; i <= steps; i++) {
            var t = i / steps;
            var p = angle < 0.0005 ? a : [0, 1, 2].map(function (axis) { return (Math.sin((1 - t) * angle) * a[axis] + Math.sin(t * angle) * b[axis]) / Math.sin(angle); });
            arc.points.push({ lng: Math.atan2(p[0], p[2]) / RAD, lat: Math.asin(Math.max(-1, Math.min(1, p[1]))) / RAD, lift: Math.sin(Math.PI * t) * (0.03 + 0.2 * angle / Math.PI), t: t });
        }
        return arc.points;
    }

    function trace(context, arc, scale) {
        var size = globe.size();
        var path = [];
        var last = null;
        along(arc).forEach(function (point) {
            var spot = globe.project(point.lng, point.lat, globe.isFlat() ? 0 : point.lift);
            // A route that leaves one edge of the flat map and comes back on the other is two strokes, not one across it.
            var broken = last && Math.abs(spot.x - last.x) > size.width * 0.5;
            path.push({ x: spot.x * scale, y: spot.y * scale, t: point.t, shown: spot.front, start: !last || broken || !last.front || !spot.front });
            last = spot;
        });
        context.beginPath();
        path.forEach(function (point) { if (point.shown) { if (point.start) { context.moveTo(point.x, point.y); } else { context.lineTo(point.x, point.y); } } });
        return path;
    }

    function drawRoutes(context, scale, now, forPicture) {
        var accent = getComputedStyle(root).getPropertyValue('--wm-accent').trim() || '#00d0ce';
        context.lineCap = 'round';
        context.lineJoin = 'round';
        arcs.forEach(function (arc) {
            var path = trace(context, arc, scale);
            context.strokeStyle = forPicture || still ? 'rgba(255,255,255,0.78)' : 'rgba(255,255,255,0.34)';
            context.lineWidth = 1.4 * scale;
            context.stroke();

            var end = path[path.length - 1];
            if (end.shown) {
                context.beginPath();
                context.arc(end.x, end.y, 4 * scale, 0, Math.PI * 2);
                context.strokeStyle = '#ffffff';
                context.lineWidth = 1.6 * scale;
                context.stroke();
                if (arc.named && !leads.some(function (pin) { return Math.hypot(pin.x * scale - end.x, pin.y * scale - end.y) < (radius(pin.total) + 46) * scale; })) {
                    context.font = '500 ' + 12 * scale + 'px ' + getComputedStyle(root).fontFamily;
                    context.fillStyle = 'rgba(255,255,255,0.92)';
                    context.shadowColor = 'rgba(5,3,26,0.9)'; context.shadowBlur = 4 * scale;
                    context.fillText(arc.city, end.x + 8 * scale, end.y + 4 * scale);
                    context.shadowBlur = 0;
                }
            }
            if (forPicture || still) { return; }

            // The traveller: a short bright stroke that leaves the base, reaches the city and rests there a moment.
            var head = Math.min(1, ((now / 4200 + arc.phase) % 1) * 1.25);
            var tail = Math.max(0, head - 0.22);
            for (var i = 1; i < path.length; i++) {
                var a = path[i - 1]; var b = path[i];
                if (b.t < tail || a.t > head || !a.shown || !b.shown || b.start) { continue; }
                var strength = (b.t - tail) / 0.22;
                context.beginPath(); context.moveTo(a.x, a.y); context.lineTo(b.x, b.y);
                context.strokeStyle = accent; context.globalAlpha = Math.max(0, Math.min(1, strength));
                context.lineWidth = (1.2 + 2.2 * strength) * scale;
                context.stroke();
            }
            context.globalAlpha = 1;
        });
    }

    function sizeRoutes() {
        var size = globe.size();
        var ratio = Math.min(window.devicePixelRatio || 1, 2);
        if (routes.width !== Math.round(size.width * ratio) || routes.height !== Math.round(size.height * ratio)) {
            routes.width = Math.round(size.width * ratio); routes.height = Math.round(size.height * ratio);
        }
        return ratio;
    }

    // ── The panel beside the map ──────────────────────────────────────────────────────────────────────────────────
    var TODAY_PILL = { base: 'pill-green', leave: 'pill-amber', travel: 'pill-blue' };

    function todayButtons(sum) {
        return el('div', { class: 'wm-today', role: 'group', 'aria-label': 'Today' }, ['base', 'leave', 'travel'].map(function (key) {
            return el('button', {
                type: 'button', class: 'wm-today-item', 'aria-pressed': filters.today === key ? 'true' : 'false', 'data-today': key,
                on: { click: function () { setFilter('today', filters.today === key ? '' : key); } },
            }, [el('strong', { text: sum[key].toLocaleString('en') }), el('span', { text: labels.today[key] })]);
        }));
    }

    function rows(items, most) {
        return el('ol', { class: 'wm-rows' }, items.map(function (item) {
            return el('li', {}, [el('button', { type: 'button', class: 'wm-row', on: { click: item.go } }, [
                el('span', { class: 'wm-row-name' }, [el('strong', { text: item.name }), item.about ? el('span', { text: item.about }) : null]),
                el('span', { class: 'wm-row-count', text: item.people.toLocaleString('en') }),
                el('span', { class: 'wm-row-bar', 'aria-hidden': 'true', style: '--wm-share:' + (item.people / most * 100).toFixed(1) + '%' }),
            ])]);
        }));
    }

    function away(group) {
        var parts = [];
        if (group.leave) { parts.push(group.leave + ' on leave'); }
        if (group.travel) { parts.push(group.travel + ' travelling'); }
        return parts.join(', ');
    }

    function renderOverview() {
        var sum = totals();
        var words = filterWords();
        panel.replaceChildren();

        if (!data.sites.length) {
            panel.appendChild(el('div', { class: 'wm-empty' }, [
                el('h2', { text: 'Nobody is on the map yet' }),
                el('p', { text: 'A person appears once their employee file names a company or branch, and that company has a country and a city.' }),
                el('a', { href: root.dataset.organisationUrl, text: 'Open Organisation' }),
            ]));
            return;
        }

        panel.appendChild(el('h2', { class: 'wm-sum', text: count(sum.people, 'person', 'people') }));
        panel.appendChild(el('p', { class: 'wm-sum-about', text: sum.people
            ? 'in ' + count(sum.cities, 'city', 'cities') + ' across ' + count(sum.countries, 'country', 'countries') + (words.length ? ', filtered by ' + words.join(', ') : '')
            : 'match ' + words.join(', ') }));

        if (!sum.people) {
            panel.appendChild(el('div', { class: 'wm-empty' }, [
                el('p', { text: 'No one matches these filters. Take one off, or clear them to see everyone.' }),
                el('button', { type: 'button', text: 'Clear filters', on: { click: function () { form.reset(); } } }),
            ]));
            return;
        }

        panel.appendChild(todayButtons(sum));
        panel.appendChild(el('div', { class: 'wm-tabs', role: 'group', 'aria-label': 'List by' }, ['cities', 'countries'].map(function (kind) {
            return el('button', { type: 'button', 'aria-pressed': listBy === kind ? 'true' : 'false', text: kind === 'cities' ? 'Cities' : 'Countries', on: { click: function () { listBy = kind; renderPanel(); } } });
        })));

        if (listBy === 'cities') {
            panel.appendChild(rows(shown.map(function (group) {
                return { name: group.site.city, about: [group.site.country_name, away(group)].filter(Boolean).join(' · '), people: group.people.length, go: function () { stopTour(); select(group.site.key, true); } };
            }), shown[0].people.length));
            return;
        }

        var nations = {};
        shown.forEach(function (group) {
            var nation = nations[group.site.country] || (nations[group.site.country] = { name: group.site.country_name, people: 0, cities: [], code: group.site.country });
            nation.people += group.people.length; nation.cities.push(group);
        });
        var list = Object.keys(nations).map(function (code) { return nations[code]; }).sort(function (a, b) { return b.people - a.people; });
        panel.appendChild(rows(list.map(function (nation) {
            return { name: nation.name, about: count(nation.cities.length, 'city', 'cities'), people: nation.people, go: function () { stopTour(); frame(nation.cities); } };
        }), list[0].people));
    }

    function renderCity(group) {
        var site = group.site;
        var companies = byId(data.companies);
        var departments = byId(data.departments);
        var perCompany = {};
        group.people.forEach(function (person) { perCompany[person.company_id] = (perCompany[person.company_id] || 0) + 1; });
        var sum = { base: group.people.length - group.leave - group.travel, leave: group.leave, travel: group.travel };

        panel.replaceChildren.apply(panel, [
            el('button', { type: 'button', class: 'wm-back', on: { click: function () { stopTour(); select(null); } } }, [
                el('span', { 'aria-hidden': 'true', text: '←' }), ' All ' + (listBy === 'cities' ? 'cities' : 'countries'),
            ]),
            el('h2', { class: 'wm-city', text: site.city }),
            el('p', { class: 'wm-city-about' }, [
                site.country_name + ' · ',
                el('time', { id: 'wm-local', text: clock(site.timezone) }),
                ' local time' + (offset(site.timezone) ? ' (' + offset(site.timezone) + ')' : ''),
            ]),
            site.exact ? null : el('p', { class: 'wm-approx', text: 'Shown at the capital: the city on this company is missing or not one the map knows. Correct it on Organisation.' }),
            el('p', { class: 'wm-sum-about', text: count(group.people.length, 'person is', 'people are') + ' based here' }),
            todayButtons(sum),
            el('ul', { class: 'wm-companies' }, Object.keys(perCompany).map(function (id) {
                return el('li', {}, [el('span', { text: companies[id] ? companies[id].name : 'Company' }), el('strong', { text: String(perCompany[id]) })]);
            })),
            el('ul', { class: 'wm-people' }, group.people.map(function (person) {
                var note = person.today === 'travel' ? 'In ' + person.trip.city + ' until ' + day(person.until) : person.today === 'leave' ? 'On leave until ' + day(person.until) : null;
                return el('li', {}, [
                    el('a', { href: root.dataset.fileUrl.replace('__ID__', person.id), text: person.name }),
                    el('span', { class: 'wm-person-about', text: [person.title, departments[person.department_id] ? departments[person.department_id].name : null].filter(Boolean).join(' · ') }),
                    note ? el('span', { class: 'pill ' + TODAY_PILL[person.today], text: note }) : null,
                ]);
            })),
        ].filter(Boolean));
    }

    function renderPanel() {
        var group = selected ? shown.filter(function (candidate) { return candidate.site.key === selected; })[0] : null;
        if (group) { renderCity(group); } else { renderOverview(); }
        panel.scrollTop = 0;
    }

    function renderNote() {
        var parts = ['People are shown at the city of the company or branch on their employee file. Nothing here tracks where anyone is.'];
        var rough = data.sites.filter(function (site) { return !site.exact; }).length;
        if (rough) { parts.push(count(rough, 'city is', 'cities are') + ' shown at the country’s capital because the city is missing or not recognised.'); }
        if (data.unplaced) { parts.push(count(data.unplaced, 'person has', 'people have') + ' no company on their file yet and cannot be placed.'); }
        parts.push('Leave shows once approved; a trip once it is approved or booked.');
        $('wm-note').textContent = parts.join(' ');
    }

    // ── Moving the view ───────────────────────────────────────────────────────────────────────────────────────────
    function frame(groups, quick) {
        if (!globe || !groups.length) { return; }
        var lng = 0; var lat = 0; var x = 0; var z = 0; var all = 0;
        groups.forEach(function (group) {
            var weight = group.people.length;
            x += Math.sin(group.site.lng * RAD) * weight; z += Math.cos(group.site.lng * RAD) * weight; lat += group.site.lat * weight; all += weight;
        });
        lng = Math.atan2(x, z) / RAD; lat /= all;
        var spread = 0;
        groups.forEach(function (group) {
            var east = Math.abs(((group.site.lng - lng + 540) % 360) - 180);
            spread = Math.max(spread, Math.hypot(east * Math.cos(lat * RAD), group.site.lat - lat));
        });
        var zoom = spread < 1 ? 0.5 : Math.max(0.05, Math.min(0.62, 0.74 - Math.log(spread + 2) * 0.17));
        globe.flyTo({ lon: lng, lat: Math.max(-60, Math.min(60, lat)), zoom: globe.isFlat() && spread > 70 ? 0 : zoom }, quick ? 0 : 1.4);
    }

    function stopTour() {
        if (!tour.on) { return; }
        tour.on = false;
        clearTimeout(tour.timer);
        $('wm-tour').setAttribute('aria-pressed', 'false');
        $('wm-tour-word').textContent = 'Play tour';
        if (globe) { globe.setSpin(!selected); }
    }

    function stepTour() {
        if (!tour.on || !shown.length) { stopTour(); return; }
        tour.at = (tour.at + 1) % shown.length;
        select(shown[tour.at].site.key, true);
        tour.timer = setTimeout(stepTour, 6500);
    }

    // ── Filters and the address ───────────────────────────────────────────────────────────────────────────────────
    function readFilters() {
        FILTERS.forEach(function (name) { filters[name] = form.elements[name] ? form.elements[name].value : ''; });
        filters.q = form.elements.q.value.trim();
        $('wm-clear').hidden = !FILTERS.some(function (name) { return filters[name]; }) && !filters.q;
    }

    function setFilter(name, value) {
        if (form.elements[name]) { form.elements[name].value = value; }
        applyFilters(true);
    }

    function applyFilters(reframe) {
        readFilters();
        // The name search stays out of the address: an address is kept in history and shared.
        var query = FILTERS.filter(function (name) { return filters[name]; }).map(function (name) { return name + '=' + encodeURIComponent(filters[name]); }).join('&');
        history.replaceState(null, '', location.pathname + (query ? '?' + query : ''));
        refresh();
        if (reframe && !selected) { frame(shown); }
    }

    function refresh() {
        compute();
        syncPins();
        renderPanel();
        renderNote();
        layoutPins();
    }

    // ── The picture to download ───────────────────────────────────────────────────────────────────────────────────
    function picture() {
        var size = globe.size();
        var width = 2400;
        var scale = width / size.width;
        var mapHeight = Math.round(size.height * scale);
        var head = 210;
        var listed = shown.slice(0, 12);
        var foot = listed.length ? 130 + Math.ceil(listed.length / 4) * 74 : 120;
        var sheet = document.createElement('canvas');
        sheet.width = width; sheet.height = head + mapHeight + foot;
        var context = sheet.getContext('2d');
        var family = getComputedStyle(root).fontFamily;
        var sum = totals();
        var words = filterWords();
        var font = function (weight, px) { context.font = weight + ' ' + px + 'px ' + family; };

        context.fillStyle = '#0d0141';
        context.fillRect(0, 0, sheet.width, sheet.height);
        context.textBaseline = 'alphabetic';
        context.fillStyle = '#ffffff';
        font(700, 60); context.fillText('Where our people are', 72, 104);
        font(400, 30); context.fillStyle = '#c9c4ea';
        var focus = selected && shown.filter(function (group) { return group.site.key === selected; })[0];
        context.fillText((words.length ? 'Filtered by ' + words.join(' · ') : 'Everyone in the group') + (focus ? ' · the map shows ' + focus.site.city : ''), 72, 158);
        context.textAlign = 'right';
        font(700, 44); context.fillStyle = '#ffffff';
        context.fillText(count(sum.people, 'person', 'people') + ' · ' + count(sum.cities, 'city', 'cities') + ' · ' + count(sum.countries, 'country', 'countries'), width - 72, 100);
        font(400, 28); context.fillStyle = '#c9c4ea';
        context.fillText(labels.today.base + ' ' + sum.base + '   ' + labels.today.leave + ' ' + sum.leave + '   ' + labels.today.travel + ' ' + sum.travel, width - 72, 152);
        context.textAlign = 'left';

        context.drawImage(globe.snapshot(width), 0, head, width, mapHeight);
        context.save();
        context.translate(0, head);
        context.beginPath(); context.rect(0, 0, width, mapHeight); context.clip();
        layoutPins();
        drawRoutes(context, scale, 0, true);
        leads.forEach(function (pin) {
            var r = radius(pin.total) * scale;
            var x = pin.x * scale; var y = pin.y * scale;
            context.beginPath(); context.arc(x, y, r + 3 * scale, 0, Math.PI * 2); context.fillStyle = 'rgba(5,3,26,0.55)'; context.fill();
            context.beginPath(); context.arc(x, y, r, 0, Math.PI * 2); context.fillStyle = getComputedStyle(root).getPropertyValue('--wm-accent').trim() || '#00d0ce'; context.fill();
            context.fillStyle = '#0d0141'; context.textAlign = 'center'; context.textBaseline = 'middle';
            font(700, Math.max(20, r * 0.82)); context.fillText(String(pin.total), x, y + 1);
            if (pin.labelled) {
                font(600, 26);
                var w = context.measureText(pin.title).width + 28;
                context.fillStyle = 'rgba(13,1,65,0.86)'; context.fillRect(x - w / 2, y + r + 8, w, 40);
                context.fillStyle = '#ffffff'; context.fillText(pin.title, x, y + r + 29);
            }
            context.textAlign = 'left'; context.textBaseline = 'alphabetic';
        });
        context.restore();

        var top = head + mapHeight;
        var column = (width - 144) / 4;
        listed.forEach(function (group, index) {
            var x = 72 + (index % 4) * column;
            var y = top + 78 + Math.floor(index / 4) * 74;
            font(700, 30); context.fillStyle = '#ffffff';
            context.fillText(String(group.people.length), x, y);
            var gap = context.measureText(String(group.people.length)).width + 16;
            font(600, 28); context.fillText(group.site.city, x + gap, y);
            font(400, 22); context.fillStyle = '#a9a3d1';
            context.fillText([group.site.country_name, away(group)].filter(Boolean).join(' · '), x + gap, y + 30);
        });
        font(400, 22); context.fillStyle = '#a9a3d1';
        var made = new Date().toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZoneName: 'short' });
        context.fillText((shown.length > listed.length ? 'The ' + listed.length + ' largest of ' + shown.length + ' cities. ' : '') + 'People are shown at the city of their company or branch. ' + root.dataset.brand + ' HR, ' + made + '.', 72, sheet.height - 48);
        return sheet;
    }

    function fileName() {
        var words = filterWords().join(' ').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60);
        return 'world-map-' + data.today + (words ? '-' + words : '') + '.jpg';
    }

    var previewUrl = null;
    function openPreview() {
        if (!globe) { return; }
        stopTour();
        var button = $('wm-download');
        button.disabled = true;
        var sheet = picture();
        var sheetSize = sheet.width + ' × ' + sheet.height;
        sheet.toBlob(function (blob) {
            button.disabled = false;
            if (!blob) { return; }
            if (previewUrl) { URL.revokeObjectURL(previewUrl); }
            previewUrl = URL.createObjectURL(blob);
            var words = filterWords();
            $('wm-preview-image').src = previewUrl;
            $('wm-preview-save').href = previewUrl;
            $('wm-preview-save').download = fileName();
            $('wm-preview-about').textContent = (words.length ? 'Filtered by ' + words.join(', ') : 'Everyone in the group') + '. JPEG picture, ' + sheetSize + ', ' + Math.max(1, Math.round(blob.size / 1024)).toLocaleString('en') + ' KB.';
            $('wm-preview').showModal();
        }, 'image/jpeg', 0.92);
    }

    // ── Keeping it live ───────────────────────────────────────────────────────────────────────────────────────────
    function reload() {
        fetch(root.dataset.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (response) { if (!response.ok) { throw new Error(String(response.status)); } return response.json(); })
            .then(function (body) { data = body.data; updatedAt = new Date(data.as_of); failed = false; refresh(); })
            .catch(function () { failed = true; })
            .then(tickClock);
    }

    function tickClock() {
        $('wm-live').classList.toggle('is-stale', failed);
        $('wm-live-word').textContent = failed ? 'Not updating, figures from ' + updatedAt.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' }) : 'Live';
        $('wm-clock').textContent = failed ? '' : clock('UTC', true) + ' UTC';
        var local = $('wm-local');
        var group = selected && shown.filter(function (candidate) { return candidate.site.key === selected; })[0];
        if (local && group) { local.textContent = clock(group.site.timezone); }
    }

    // ── Start ─────────────────────────────────────────────────────────────────────────────────────────────────────
    function startGlobe() {
        if (!window.HrWorldGlobe || !window.HrWorldGlobe.supported()) {
            stateLine.textContent = 'This browser cannot draw the globe. The list beside it still shows everyone.';
            stage.classList.add('is-plain');
            return;
        }
        var first = shown[0] ? shown[0].site : { lng: 45, lat: 20 };
        globe = window.HrWorldGlobe.create({
            canvas: canvas,
            reducedMotion: still,
            textures: { low: root.dataset.earthLow, high: root.dataset.earthHigh },
            bordersUrl: root.dataset.borders,
            lightsUrl: root.dataset.lights,
            start: { lon: first.lng - 18, lat: Math.max(-40, Math.min(40, first.lat)), zoom: 0 },
            onReady: function () { stateLine.hidden = true; stage.classList.add('is-ready'); },
            onError: function () { stateLine.textContent = 'The picture of the Earth did not load. Reload the page to try again.'; },
        });
        globe.onFrame(function (now, idle) {
            if (!idle) { layoutPins(); }
            var ratio = sizeRoutes();
            var context = routes.getContext('2d');
            context.clearRect(0, 0, routes.width, routes.height);
            if (arcs.length) { drawRoutes(context, ratio, now, false); }
        });
        frame(shown);
    }

    function bind() {
        form.addEventListener('change', function () { stopTour(); applyFilters(true); });
        form.addEventListener('input', function (event) { if (event.target.name === 'q') { stopTour(); applyFilters(false); } });
        form.addEventListener('submit', function (event) { event.preventDefault(); });
        form.addEventListener('reset', function () { setTimeout(function () { stopTour(); selected = null; applyFilters(true); }, 0); });

        $('wm-globe').addEventListener('click', function () { setFlat(false); });
        $('wm-flat').addEventListener('click', function () { setFlat(true); });
        $('wm-zoom-in').addEventListener('click', function () { if (globe) { stopTour(); globe.zoomBy(0.14); } });
        $('wm-zoom-out').addEventListener('click', function () { if (globe) { stopTour(); globe.zoomBy(-0.14); } });
        $('wm-home').addEventListener('click', function () { stopTour(); select(null); frame(shown); });
        $('wm-tour').addEventListener('click', function () {
            if (tour.on) { stopTour(); return; }
            if (!globe || !shown.length) { return; }
            tour.on = true; tour.at = -1;
            this.setAttribute('aria-pressed', 'true');
            $('wm-tour-word').textContent = 'Stop tour';
            stepTour();
        });
        $('wm-full').addEventListener('click', function () {
            if (document.fullscreenElement) { document.exitFullscreen(); } else if ($('wm-main').requestFullscreen) { $('wm-main').requestFullscreen(); }
        });
        document.addEventListener('fullscreenchange', function () {
            var on = document.fullscreenElement === $('wm-main');
            $('wm-full').setAttribute('aria-pressed', on ? 'true' : 'false');
            $('wm-full-word').textContent = on ? 'Leave full screen' : 'Full screen';
        });
        canvas.addEventListener('pointerdown', stopTour);
        canvas.addEventListener('wheel', stopTour, { passive: true });
        $('wm-download').addEventListener('click', openPreview);
        $('wm-preview-close').addEventListener('click', function () { $('wm-preview').close(); });
        $('wm-preview').addEventListener('click', function (event) { if (event.target === this) { this.close(); } });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && selected && !$('wm-preview').open && !document.fullscreenElement) { stopTour(); select(null); }
        });
    }

    function setFlat(on) {
        if (!globe) { return; }
        stopTour();
        globe.setFlat(on);
        $('wm-globe').setAttribute('aria-pressed', on ? 'false' : 'true');
        $('wm-flat').setAttribute('aria-pressed', on ? 'true' : 'false');
        if (!selected) { frame(shown); }
    }

    function begin() {
        var query = new URLSearchParams(location.search);
        FILTERS.forEach(function (name) {
            var field = form.elements[name];
            if (field && query.get(name) && [].some.call(field.options, function (option) { return option.value === query.get(name); })) { field.value = query.get(name); }
        });
        readFilters();
        bind();
        refresh();
        tickClock();
        setInterval(tickClock, 1000);
        setInterval(function () { if (!document.hidden) { reload(); } }, 60000);

        var engine = document.createElement('script');
        engine.src = root.dataset.engine;
        engine.onload = startGlobe;
        engine.onerror = startGlobe;
        document.head.appendChild(engine);
    }

    begin();
})();
