/**
 * Live office, a page of its own under People: one site's floor plan with what the HR records say about the day (door
 * scans, leave, travel, new joiners, birthdays and thanks), on #office-today. Positions away from a desk are
 * illustrative.
 */
(function () {
    'use strict';
    const root = document.getElementById('office-today');
    const page = document.getElementById('view-live-office');
    const Sprite = window.HrcOfficeSprite;
    if (!root || !page || !Sprite) return;

    const el = id => document.getElementById(id);
    const stage = el('lo-stage');
    const wrap = el('lo-stage-wrap');
    const WALL = 44;
    const POLL_MS = 30000;
    const TICK_MS = 450;
    const SCALE = 3;
    const state = { data: null, fetchedAt: 0, selected: null, timer: null, ticker: null, frame: 0, loading: false, figures: new Map(), previous: new Map(), built: '', date: null, today: null };
    const reducedMotion = () => Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches);
    const moodLabels = { happy: 'Happy', worried: 'Worried', annoyed: 'Annoyed' };
    const moodMarks = { happy: '+', worried: '!', annoyed: '#!' };

    const h = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    };
    const box = (className, x, y, w, hgt, z) => {
        const node = h('div', className);
        node.style.cssText = `left:${x}px;top:${y}px;width:${w}px;height:${hgt}px;` + (z === undefined ? '' : `z-index:${Math.round(z)};`);
        return node;
    };
    /**
     * A block with height for the 3D view: a front and two sides standing up from its footprint, and a lid unless the
     * thing itself is lifted to sit on top. Hidden on the flat plan.
     */
    const solid = (tone, x, y, w, d, height, lid = true) => {
        const node = box('hrc-lo-solid is-' + tone, x, y, w, d);
        node.style.setProperty('--lo-height', height + 'px');
        if (lid) node.append(h('i', 'is-lid'));
        node.append(h('i', 'is-front'), h('i', 'is-left'), h('i', 'is-right'));
        return node;
    };
    const clock = minutes => String(Math.floor(minutes / 60) % 24).padStart(2, '0') + ':' + String(Math.floor(minutes % 60)).padStart(2, '0');
    const hash = text => { let n = 2166136261; for (const ch of String(text)) { n ^= ch.charCodeAt(0); n = Math.imul(n, 16777619); } return n >>> 0; };

    /** Minutes after midnight in Dubai now: the snapshot's own clock plus the time since it arrived. */
    const nowMinutes = () => state.replay ? replayMinute() : state.data ? state.data.now_minutes + (state.data.live ? (Date.now() - state.fetchedAt) / 60000 : 0) : 0;
    /**
     * Writes a number that counts up or down from the one shown before, so a change is seen happening and not found
     * afterwards. The first showing, a change of day and reduced motion write it straight.
     */
    const shown = new Map();
    const counted = (node, key, value, format) => {
        const from = shown.get(key);
        shown.set(key, value);
        node.textContent = format(value);
        if (from === undefined || from === value || reducedMotion()) return node;
        const began = performance.now();
        node.textContent = format(from);
        node.classList.add('is-changing');
        const step = now => {
            const t = Math.min(1, (now - began) / 800);
            node.textContent = format(Math.round(from + (value - from) * (1 - Math.pow(1 - t, 3))));
            if (t < 1 && node.isConnected) requestAnimationFrame(step); else node.classList.remove('is-changing');
        };
        requestAnimationFrame(step);
        return node;
    };
    const plural = (n, word) => n + ' ' + word + (n === 1 ? '' : 's');
    const firstName = name => String(name || '').split(' ')[0];
    const waitingOn = person => state.data.attention?.by_owner?.[person.id] || null;

    /** A person's character as they chose it in Settings, or the suggested one, scarf in their department's colour. */
    const lookFor = person => Sprite.lookFor(person);

    /**
     * Where the desk, chair and person go inside a 60 x 60 seat. The Team page's rotation says which side the chair
     * is on: 0 below the desk (back to us), 180 above it (facing us), 90 left of it, 270 right of it (side-on).
     */
    const seatLayout = seat => {
        const x = seat.x, y = seat.y + WALL;
        if (seat.r === 0) return { view: 'back', home: [x + 12, y + 3], desk: [x + 2, y, 56, 26], chairs: [[x + 13, y + 40, 34, 15, y + 62], [x + 25, y + 55, 10, 5, y + 62]], z: y + 60, plate: y + 47 };
        if (seat.r === 90) return { view: 'side', home: [x, y + 3], desk: [x + 34, y + 6, 24, 48], chairs: [[x - 2, y + 24, 8, 30, y + 40], [x - 2, y + 46, 28, 8, y + 40]], z: y + 58, plate: y + 49 };
        if (seat.r === 270) return { view: 'side', flip: true, home: [x + 24, y + 3], desk: [x + 2, y + 6, 24, 48], chairs: [[x + 54, y + 24, 8, 30, y + 40], [x + 34, y + 46, 28, 8, y + 40]], z: y + 58, plate: y + 49 };
        return { view: 'front', home: [x + 18, y], desk: [x + 2, y + 34, 56, 26], chairs: [[x + 10, y + 14, 44, 38, y + 20]], z: y + 34, plate: y + 49 };
    };

    /**
     * A room with one desk in it is somebody's own office and gets the wooden office floor. Everything inside it stays
     * exactly as the Team page's office layout has it: where the seat is, which way it faces and the furniture.
     */
    /**
     * The building ends at the board meeting room: its left wall is the outer wall, with tall windows onto the street.
     * The big meeting room is the one named board or big, else the largest meeting room. Null when there is none.
     */
    const streetSide = items => {
        const meetings = items.filter(item => item.type === 'room' && item.kind === 'meeting');
        const board = meetings.find(room => /board|big|main/i.test(room.label || '')) || [...meetings].sort((a, b) => b.w * b.h - a.w * a.h)[0];
        return board && board.x > 0 ? board : null;
    };

    /**
     * How deep the floor is. The office also ends along the bottom of the board room's row of rooms: that line is the
     * concrete outer wall, so the floor stops there, unless something on the saved plan stands below it.
     */
    const floorHeight = data => {
        const street = streetSide(data.items);
        if (!street) return data.size.height;
        const edge = street.y + street.h;
        const below = data.items.some(item => item.y + (item.h || 60) > edge + 4);
        return below ? data.size.height : Math.min(data.size.height, edge + 8);
    };

    /**
     * The meeting room by the TV is drawn on the plan as an open zone; in the office it has concrete walls on its top,
     * left and right, and stands open along the bottom. Returns those wall pieces, in floor coordinates.
     */
    const concreteWalls = items => items
        .filter(item => item.type === 'room' && item.kind === 'zone' && /meeting/i.test(item.label || '') && !/board|big|main/i.test(item.label || ''))
        .flatMap(room => [[room.x, room.y, room.w, 6], [room.x, room.y, 6, room.h], [room.x + room.w - 6, room.y, 6, room.h]]);

    /**
     * The entrance hall: the strip down the right-hand side, below reception and past the server room. It has a white
     * floor and a wall on its left; its top wall, onto reception, holds the entrance door with the eye scanner beside
     * it. Null when the plan has no reception near the right-hand edge (within 80 px) or no server room below it.
     */
    const entranceHall = data => {
        const width = data.size.width;
        const reception = data.items.find(item => item.type === 'room' && /reception/i.test(item.label || ''));
        const server = data.items.find(item => item.type === 'room' && /server/i.test(item.label || ''));
        if (!reception || !server || reception.x + reception.w < width - 80 || server.x + server.w <= reception.x) return null;
        const x = server.x + server.w, top = reception.y + reception.h, bottom = floorHeight(data);
        if (width - x < 60 || width - x > 200 || bottom - top < 120) return null;
        const doorFrom = x + Math.round((width - x - 40) / 2), doorTo = doorFrom + 40;
        // Along the right-hand wall: a run of white lockers, then the water cooler with spare bottles beside it.
        const lockers = [width - 22, top + 30, 20, Math.min(120, bottom - top - 110)];
        const cooler = [width - 20, lockers[1] + lockers[3] + 14, 16, 16];
        return {
            x, top, bottom, width: width - x, door: [doorFrom, doorTo], lockers, cooler,
            walls: [[x - 3, top, 6, bottom - top], [x, top - 3, doorFrom - x, 6], [doorTo, top - 3, width - doorTo, 6]],
        };
    };

    /** Marks a rectangle of the floor, in stage pixels, as solid for the walking paths. */
    const closeOnGrid = ([x, y, w, hgt]) => {
        for (let cy = Math.floor(y / CELL); cy < Math.ceil((y + hgt) / CELL); cy++) {
            for (let cx = Math.floor(x / CELL); cx < Math.ceil((x + w) / CELL); cx++) {
                if (cx >= 0 && cy >= 0 && cx < state.grid.cols && cy < state.grid.rows) state.grid.closed[cy * state.grid.cols + cx] = 1;
            }
        }
    };

    const ownOffices = items => {
        const seats = items.filter(item => item.type === 'seat');
        const found = { rooms: new Set() };
        items.filter(item => item.type === 'room' && (item.kind === 'office' || item.kind === 'meeting')).forEach(room => {
            const inside = seats.filter(seat => seat.x + seat.w / 2 > room.x && seat.x + seat.w / 2 < room.x + room.w && seat.y + seat.h / 2 > room.y && seat.y + seat.h / 2 < room.y + room.h);
            if (inside.length === 1) found.rooms.add(room.id);
        });
        return found;
    };
    const layoutFor = seat => seatLayout(seat);

    const CELL = 10;
    const FEET = [18, 54];

    /**
     * The floor as a grid of 10 px cells for finding a way round things: walls, furniture and other people's desks are
     * closed, a closed room is entered by its door, and a person may always cross their own desk.
     */
    const buildGrid = (data, width, height) => {
        const cols = Math.ceil(width / CELL), rows = Math.ceil(height / CELL);
        const grid = { cols, rows, closed: new Uint8Array(cols * rows), seat: new Int16Array(cols * rows), doors: [] };
        const fill = (cells, x, y, w, hgt, value) => {
            for (let cy = Math.max(0, Math.floor(y / CELL)); cy < Math.min(rows, Math.ceil((y + hgt) / CELL)); cy++) {
                for (let cx = Math.max(0, Math.floor(x / CELL)); cx < Math.min(cols, Math.ceil((x + w) / CELL)); cx++) {
                    const midX = cx * CELL + CELL / 2, midY = cy * CELL + CELL / 2;
                    if (midX >= x && midX < x + w && midY >= y && midY < y + hgt) cells[cy * cols + cx] = value;
                }
            }
        };
        fill(grid.closed, 0, 0, width, WALL + 6, 1);
        const street = streetSide(data.items);
        if (street) fill(grid.closed, 0, 0, street.x + 4, height, 1);
        concreteWalls(data.items).forEach(([x, y, w, hgt]) => fill(grid.closed, x - 4, y + WALL - 4, w + 8, hgt + 8, 1));
        const hall = entranceHall(data);
        if (hall) {
            hall.walls.forEach(([x, y, w, hgt]) => fill(grid.closed, x - 4, y + WALL - 4, w + 8, hgt + 8, 1));
            [hall.lockers, hall.cooler].forEach(([x, y, w, hgt]) => fill(grid.closed, x - 2, y + WALL - 2, w + 4, hgt + 14, 1));
        }
        const seats = data.items.filter(item => item.type === 'seat');
        seats.forEach((seat, index) => fill(grid.seat, seat.x, seat.y + WALL, seat.w, seat.h, index + 1));
        data.items.filter(item => item.type === 'fixture').forEach(fixture => fill(grid.closed, fixture.x, fixture.y + WALL, fixture.w, fixture.h, 1));

        const rooms = data.items.filter(item => item.type === 'room' && item.kind !== 'zone');
        const within = (room, x, y) => x > room.x && x < room.x + room.w && y > room.y && y < room.y + room.h;
        rooms.forEach(room => {
            const x = room.x, y = room.y + WALL;
            [[x - 6, y - 6, room.w + 12, 12], [x - 6, y + room.h - 6, room.w + 12, 12], [x - 6, y - 6, 12, room.h + 12], [x + room.w - 6, y - 6, 12, room.h + 12]].forEach(wall => fill(grid.closed, ...wall, 1));
        });
        // One door a room, in the middle of the wall that opens onto free floor nearest the middle of the office.
        rooms.forEach(room => {
            const midX = room.x + room.w / 2, midY = room.y + room.h / 2;
            const sides = [[midX, room.y, 0, -1], [midX, room.y + room.h, 0, 1], [room.x, midY, -1, 0], [room.x + room.w, midY, 1, 0]]
                .map(side => ({ at: side, out: [side[0] + side[2] * 28, side[1] + side[3] * 28] }))
                .filter(side => side.out[0] > 10 && side.out[0] < data.size.width - 10 && side.out[1] > 20 && side.out[1] < floorHeight(data) - 10
                    && !rooms.some(other => other !== room && within(other, ...side.out))
                    && !data.items.some(item => item.type !== 'room' && side.out[0] >= item.x && side.out[0] <= item.x + item.w && side.out[1] >= item.y && side.out[1] <= item.y + item.h))
                .sort((a, b) => Math.hypot(a.out[0] - data.size.width / 2, a.out[1] - floorHeight(data) / 2) - Math.hypot(b.out[0] - data.size.width / 2, b.out[1] - floorHeight(data) / 2));
            if (!sides.length) return;
            const [dx, dy, ax, ay] = sides[0].at;
            const door = ax ? [dx - 10, dy + WALL - 20, 20, 40] : [dx - 20, dy + WALL - 10, 40, 20];
            fill(grid.closed, ...door, 0);
            grid.doors.push(ax ? [dx - 3, dy + WALL - 18, 6, 36] : [dx - 18, dy + WALL - 3, 36, 6]);
        });
        grid.seatIndex = new Map(seats.map((seat, index) => [seat.id, index + 1]));
        return grid;
    };

    /**
     * Where a person can stand: their feet and the floor either side of them and just behind clear of walls, furniture,
     * the back wall and every desk, so nobody is drawn half inside something solid.
     */
    const standable = (grid, cx, cy) => {
        for (let y = cy - 1; y <= cy; y++) {
            for (let x = cx - 1; x <= cx + 1; x++) {
                if (x < 0 || y < 0 || x >= grid.cols || y >= grid.rows) return false;
                const index = y * grid.cols + x;
                if (grid.closed[index] || grid.seat[index]) return false;
            }
        }
        return true;
    };

    /**
     * The nearest clear place to stand to a spot (a figure's top-left corner). With an anchor, only floor reached on
     * foot from the anchor counts, so a spot by a desk in a private office stays inside that office.
     */
    const standSpot = (spot, anchor) => {
        const grid = state.grid;
        if (!grid) return spot;
        const { cols, rows } = grid;
        const cellOf = point => [Math.min(cols - 1, Math.max(0, Math.floor((point[0] + FEET[0]) / CELL))), Math.min(rows - 1, Math.max(0, Math.floor((point[1] + FEET[1]) / CELL)))];
        const [tx, ty] = cellOf(spot);
        if (!anchor && standable(grid, tx, ty)) return spot;
        let reach = null;
        if (anchor) {
            // Floor reachable from the anchor without going through a wall or a piece of furniture; desks can be passed.
            reach = new Uint8Array(cols * rows);
            const [ax, ay] = cellOf(anchor);
            const queue = [ay * cols + ax];
            reach[queue[0]] = 1;
            for (let head = 0; head < queue.length && head < 6000; head++) {
                const index = queue[head], cx = index % cols, cy = (index - cx) / cols;
                [[1, 0], [-1, 0], [0, 1], [0, -1]].forEach(([dx, dy]) => {
                    const nx = cx + dx, ny = cy + dy, next = ny * cols + nx;
                    if (nx < 0 || ny < 0 || nx >= cols || ny >= rows || reach[next] || grid.closed[next]) return;
                    if (Math.abs(nx - ax) + Math.abs(ny - ay) > 24) return;
                    reach[next] = 1;
                    queue.push(next);
                });
            }
            if (reach[ty * cols + tx] && standable(grid, tx, ty)) return spot;
        }
        let best = null, bestGap = Infinity;
        for (let cy = Math.max(1, ty - 14); cy <= Math.min(rows - 1, ty + 14); cy++) {
            for (let cx = Math.max(1, tx - 14); cx <= Math.min(cols - 2, tx + 14); cx++) {
                if (reach && !reach[cy * cols + cx]) continue;
                const gap = Math.hypot(cx - tx, cy - ty);
                if (gap < bestGap && standable(grid, cx, cy)) { bestGap = gap; best = [cx, cy]; }
            }
        }
        // An anchor boxed in by furniture reaches nothing: then any clear floor nearby will do.
        if (!best && anchor) return standSpot(spot, null);
        return best ? [best[0] * CELL + CELL / 2 - FEET[0], best[1] * CELL + CELL / 2 - FEET[1]] : spot;
    };

    /**
     * The way on foot from one point to another, as a few corner points. Falls back to the nearest point a person can
     * reach, then a straight line, so a blocked spot never leaves anyone stuck.
     */
    const pathBetween = (from, to, ownSeat) => {
        const grid = state.grid;
        if (!grid) return [from, to];
        const { cols, rows } = grid;
        const cellOf = point => Math.min(rows - 1, Math.max(0, Math.floor(point[1] / CELL))) * cols + Math.min(cols - 1, Math.max(0, Math.floor(point[0] / CELL)));
        const start = cellOf(from), goal = cellOf(to);
        // People keep a step away from walls and furniture where the floor allows, so nobody brushes through a corner;
        // only where there is no such way do they squeeze past.
        let roomy = true;
        const blocked = index => grid.closed[index] || (grid.seat[index] && grid.seat[index] !== ownSeat);
        const open = index => {
            if (blocked(index)) return false;
            if (!roomy || index === start || index === goal) return true;
            const cx = index % cols;
            return !(cx > 0 && grid.closed[index - 1]) && !(cx < cols - 1 && grid.closed[index + 1]);
        };
        const route = search(start, goal);
        if (route) return straighten(route);
        roomy = false;
        return straighten(search(start, goal, true));

        function search(startCell, goalCell, fallback) {
            const cameFrom = new Int32Array(cols * rows).fill(-1);
            const queue = [startCell];
            cameFrom[startCell] = startCell;
            let best = start, bestGap = Infinity;
            for (let head = 0; head < queue.length; head++) {
                const index = queue[head], cx = index % cols, cy = (index - cx) / cols;
                const gap = Math.hypot(cx - goal % cols, cy - Math.floor(goal / cols));
                if (gap < bestGap) { bestGap = gap; best = index; }
                if (index === goal) break;
                for (let dy = -1; dy <= 1; dy++) {
                    for (let dx = -1; dx <= 1; dx++) {
                        const nx = cx + dx, ny = cy + dy;
                        if ((!dx && !dy) || nx < 0 || ny < 0 || nx >= cols || ny >= rows) continue;
                        const next = ny * cols + nx;
                        if (cameFrom[next] !== -1 || (!open(next) && next !== goal)) continue;
                        // No squeezing diagonally between two closed corners.
                        if (dx && dy && (!open(cy * cols + nx) || !open(ny * cols + cx))) continue;
                        cameFrom[next] = index;
                        queue.push(next);
                    }
                }
        }
            if (cameFrom[goalCell] === -1 && !fallback) return null;
            const cells = [];
            for (let index = cameFrom[goalCell] !== -1 ? goalCell : best; ; index = cameFrom[index]) { cells.unshift(index); if (index === startCell) break; }
            return cells;
        }

        function straighten(cells) {
            const points = [from, ...cells.slice(1, -1).map(index => [(index % cols) * CELL + CELL / 2, Math.floor(index / cols) * CELL + CELL / 2]), to];
            // Straighten: walk towards the furthest point still in clear sight, so nobody zigzags along the grid.
            const clear = (a, b) => {
                const steps = Math.ceil(Math.hypot(b[0] - a[0], b[1] - a[1]) / 4);
                for (let k = 1; k < steps; k++) {
                    const index = cellOf([a[0] + (b[0] - a[0]) * k / steps, a[1] + (b[1] - a[1]) * k / steps]);
                    if (!open(index) && index !== start && index !== goal) return false;
                }
                return true;
            };
            const route = [points[0]];
            for (let i = 0; i < points.length - 1;) {
                let j = points.length - 1;
                while (j > i + 1 && !clear(points[i], points[j])) j--;
                route.push(points[j]);
                i = j;
        }
            return route;
        }
    };

    /** Sends a figure on foot to a new spot: round the furniture, easing out of the chair and into the stop. */
    const walkTo = (figure, target, calm) => {
        const node = figure.node;
        const from = [node.offsetLeft, node.offsetTop];
        figure.walk?.cancel();
        // The eye scanner at the entrance door lets someone in or out: its light goes green for a moment.
        if (state.scanner && !calm && (figure.at === state.entrance || target === state.entrance)) {
            state.scanner.classList.add('is-open');
            clearTimeout(state.scannerTimer);
            state.scannerTimer = setTimeout(() => state.scanner?.classList.remove('is-open'), 2500);
        }
        figure.at = target;
        node.style.left = target[0] + 'px';
        node.style.top = target[1] + 'px';
        figure.walkingUntil = 0;
        if (calm || !node.animate) return;
        const route = pathBetween([from[0] + FEET[0], from[1] + FEET[1]], [target[0] + FEET[0], target[1] + FEET[1]], figure.seat);
        let total = 0;
        const lengths = route.map((point, index) => index ? (total += Math.hypot(point[0] - route[index - 1][0], point[1] - route[index - 1][1])) : 0);
        if (total < 2) return;
        // In a replay the day runs fast, and so do the people in it.
        const duration = total / (state.replay ? 320 : 64) * 1000;
        figure.walk = node.animate(route.map((point, index) => ({ left: (point[0] - FEET[0]) + 'px', top: (point[1] - FEET[1]) + 'px', offset: lengths[index] / total })), { duration, easing: 'cubic-bezier(0.3, 0, 0.3, 1)' });
        figure.walkingUntil = Date.now() + duration;
    };
    const stepFrame = () => [1, 0, 2, 0][Math.floor(Date.now() / 150) % 4];

    const sprite = Sprite.sprite;

    /** What a person is doing, from the door scanner, leave and travel. */
    const statusOf = person => hrStatus(person);

    /**
     * HR mode: what the door scanner, leave and travel say about a person, as the server worked it out for the site's
     * day. Someone in is shown at their desk, typing now and then; that and lunch in the pantry are illustration. A
     * record shows everyone who came in at their desk; a replay brings each in at their first scan and out at their last.
     */
    const hrStatus = person => {
        const data = state.data;
        const scan = person.hr || {};
        const first = minuteOf(scan.in), last = minuteOf(scan.out);
        if (state.replay) {
            const now = nowMinutes();
            if (first === null) return { key: 'absent', text: person.away?.label || person.state_label || 'No door scan' };
            if (now < first) return { key: 'absent', text: 'Not in yet' };
            if (last !== null && now >= last) return { key: 'gone', text: 'Left for the day at ' + scan.out };
            if (last === null && now >= data.hours.closes + 60) return { key: 'gone', text: 'Gone for the day; no scan out recorded' };
            if (atLunch(person, now)) return { key: 'break', text: 'In since ' + scan.in };
            return { key: 'desk', text: 'In since ' + scan.in };
        }
        if (!data.live) return first === null ? { key: 'absent', text: person.state_label || 'No door scan' } : { key: 'desk', text: 'In at ' + scan.in + (scan.out ? ', left at ' + scan.out : '') };
        if (person.state === 'gone') return { key: 'gone', text: person.state_label };
        if (person.state !== 'in') return { key: 'absent', text: person.state_label };
        if (atLunch(person, nowMinutes())) return { key: 'break', text: person.state_label };
        // Typing or sitting back on each person's own clock: an illustration, not a measure of work.
        return (Math.floor(Date.now() / 45000) + hash('type-' + person.id)) % 3 === 0 ? { key: 'desk', text: person.state_label } : { key: 'working', text: person.state_label };
    };

    /**
     * People stay at their desk most of the day. The pantry is used for lunch, between 12:30
     * and 14:00, and each person gets their own half hour in it so it fills a few at a time.
     */
    const atLunch = (person, now) => {
        const begins = 750 + hash('lunch-' + person.id + '-' + state.data.date) % 60;
        return now >= begins && now < begins + 30;
    };

    /*
     * Replay: a past day played fast, from 07:00 to 18:30 in a minute. Everyone arrives with their first door scan,
     * has lunch, and leaves at their last scan or at closing time.
     */
    const REPLAY_FROM = 420, REPLAY_TO = 1110, REPLAY_MS = 60000;
    const minuteOf = text => text ? Number(text.slice(0, 2)) * 60 + Number(text.slice(3, 5)) : null;
    const replayMinute = () => Math.min(REPLAY_TO, REPLAY_FROM + (Date.now() - state.replay.began) / REPLAY_MS * (REPLAY_TO - REPLAY_FROM));

    /**
     * Office sound, off until someone turns it on: a low room hum, key taps while people work, a ring when a call is
     * logged and a chime when a quote is won. All made in the browser; no sound files.
     */
    const audio = { ctx: null, on: false };
    const sound = kind => {
        if (!audio.on || !audio.ctx) return;
        const ctx = audio.ctx, t = ctx.currentTime;
        const tone = (frequency, at, length, type, level) => {
            const osc = ctx.createOscillator(), gain = ctx.createGain();
            osc.type = type;
            osc.frequency.value = frequency;
            gain.gain.setValueAtTime(0.0001, t + at);
            gain.gain.linearRampToValueAtTime(level, t + at + 0.01);
            gain.gain.exponentialRampToValueAtTime(0.0001, t + at + length);
            osc.connect(gain).connect(ctx.destination);
            osc.start(t + at);
            osc.stop(t + at + length + 0.05);
        };
        if (kind === 'ring') [0, 0.13, 0.55, 0.68].forEach(at => { tone(1400, at, 0.1, 'square', 0.02); tone(1750, at, 0.1, 'square', 0.02); });
        else if (kind === 'win') [523, 659, 784, 1047].forEach((frequency, k) => tone(frequency, k * 0.12, 0.4, 'triangle', 0.06));
        else if (kind === 'tap') tone(1700 + Math.random() * 900, Math.random() * 0.4, 0.03, 'square', 0.006);
    };
    const toggleSound = () => {
        audio.on = !audio.on;
        if (audio.on && !audio.ctx) {
            const Context = window.AudioContext || window.webkitAudioContext;
            if (!Context) { audio.on = false; return; }
            audio.ctx = new Context();
            // The room hum: soft noise with everything above a low rumble taken out.
            const buffer = audio.ctx.createBuffer(1, audio.ctx.sampleRate * 2, audio.ctx.sampleRate);
            const samples = buffer.getChannelData(0);
            let last = 0;
            for (let k = 0; k < samples.length; k++) { last = (last + 0.02 * (Math.random() * 2 - 1)) / 1.02; samples[k] = last * 3; }
            const source = audio.ctx.createBufferSource(), filter = audio.ctx.createBiquadFilter(), gain = audio.ctx.createGain();
            source.buffer = buffer;
            source.loop = true;
            filter.type = 'lowpass';
            filter.frequency.value = 220;
            gain.gain.value = 0.05;
            source.connect(filter).connect(gain).connect(audio.ctx.destination);
            source.start();
        }
        if (audio.ctx) audio.ctx[audio.on ? 'resume' : 'suspend']();
        const button = el('lo-sound');
        if (button) { button.setAttribute('aria-pressed', String(audio.on)); button.textContent = audio.on ? 'Sound on' : 'Sound off'; }
    };

    /** A short-lived picture on the floor: a paper plane, a sheet of paper, an envelope or confetti. */
    const effect = (className, x, y, life, pieces = 0) => {
        const node = box('hrc-lo-fx ' + className, x, y, 0, 0, 9200);
        for (let k = 0; k < pieces; k++) {
            const piece = h('i');
            piece.style.setProperty('--dx', (((k * 53) % 90) - 45) + 'px');
            piece.style.setProperty('--dy', (-20 - (k * 31) % 50) + 'px');
            piece.style.background = ['#ffd23f', '#5429ff', '#00d0ce', '#ff6fa3', '#39c46a'][k % 5];
            piece.style.animationDelay = ((k % 4) * 0.08) + 's';
            node.append(piece);
        }
        stage.append(node);
        setTimeout(() => node.remove(), life);
    };

    /**
     * Acts out one recorded action at the person's desk: the phone rings for a logged call, a sent quote leaves as a
     * paper plane, a new enquiry lands as a sheet of paper, a sent email flies off as an envelope, and a won quote is
     * celebrated with confetti while the people nearby clap.
     */
    const fire = (person, kind) => {
        const figure = state.figures.get(person.id);
        if (!figure || !figure.at || figure.node.hidden || reducedMotion()) return;
        const now = Date.now();
        const x = figure.home[0] + 18, y = figure.home[1] + 14;
        if (kind === 'calls') { figure.ringUntil = now + 2600; figure.callUntil = now + (state.replay ? 3000 : 8000); sound('ring'); }
        else if (kind === 'quotes') effect('is-plane', x, y, 2400);
        else if (kind === 'enquiries') effect('is-paper', x, y - 44, 1800);
        else if (kind === 'emails') effect('is-mail', x, y, 1500);
        else if (kind === 'won') {
            figure.celebrateUntil = now + (state.replay ? 4000 : 8000);
            effect('is-confetti', figure.at[0] + 18, figure.at[1] + 6, 3200, 18);
            state.figures.forEach(other => {
                if (other !== figure && other.at && !other.node.hidden && Math.hypot(other.at[0] - figure.at[0], other.at[1] - figure.at[1]) < 160) other.clapUntil = now + (state.replay ? 3500 : 6000);
            });
            sound('win');
        }
    };

    /** In a replay, acts out each person's recorded actions and wins as the clock passes them. */
    const playEvents = () => {
        const now = nowMinutes();
        state.data.people.forEach(person => {
            const figure = state.figures.get(person.id);
            if (!figure) return;
            figure.script ??= [...(person.beats || []).map(beat => [beat[0], beat[1]]), ...(person.wins || []).map(minute => [minute, 'won'])].sort((a, b) => a[0] - b[0]);
            figure.cursor ??= 0;
            let fired = 0;
            while (figure.cursor < figure.script.length && figure.script[figure.cursor][0] <= now) {
                if (fired++ < 2) fire(person, figure.script[figure.cursor][1]);
                figure.cursor++;
            }
        });
    };

    /**
     * The tea round and the evening clean: two helpers who are not on the team walk the aisles at set times, mid
     * morning and mid afternoon with the tea trolley, and after hours with a mop. Decoration only.
     */
    const helperDue = (kind, now) => kind === 'tea' ? (now >= 630 && now < 650) || (now >= 930 && now < 950) : now >= 1050 && now < 1130;
    const helperStops = kind => {
        const aisles = [...state.figures.values()].map(figure => figure.visit);
        const stops = kind === 'tea' ? aisles.filter((spot, k) => k % 2 === 0) : [...state.strollSpots, ...aisles.filter((spot, k) => k % 3 === 0)];
        return stops.length ? stops : [state.entrance];
    };
    const renderHelpers = () => {
        const now = nowMinutes();
        const running = state.data.working_day && (state.data.live || Boolean(state.replay)) && !reducedMotion();
        (state.helpers || []).forEach(helper => {
            const due = running && helperDue(helper.kind, now);
            let walking = Date.now() < helper.walkingUntil;
            if (!due) {
                if (helper.at && helper.at !== state.entrance && !walking) walkTo(helper, state.entrance, false);
                else if (!walking) { helper.node.hidden = true; helper.at = null; }
            } else {
                if (!helper.at) {
                    helper.at = state.entrance;
                    helper.node.style.left = helper.at[0] + 'px';
                    helper.node.style.top = helper.at[1] + 'px';
                    helper.node.hidden = false;
                    helper.stop = 0;
                    helper.restUntil = 0;
                }
                if (!walking && Date.now() >= helper.restUntil) {
                    const stops = helperStops(helper.kind);
                    walkTo(helper, stops[helper.stop++ % stops.length], false);
                    helper.restUntil = helper.walkingUntil + (state.replay ? 300 : 3500);
                }
            }
            walking = Date.now() < helper.walkingUntil;
            helper.node.classList.toggle('is-walking', walking);
            helper.node.firstChild.style.boxShadow = sprite(helper.look, walking ? 'walk' : 'idle', walking ? stepFrame() : 0, 'neutral', SCALE);
            helper.node.style.zIndex = String((walking ? helper.node.offsetTop : helper.at ? helper.at[1] : 0) + 57);
        });
    };

    /**
     * Everything with a time on a past day, oldest first: each person's first action, every action they recorded and
     * every mail that changed their mood. Built once for a day.
     */
    const dayEvents = data => {
        if (state.events?.key === data.date + '|' + data.generated_at) return state.events.list;
        const list = [];
        data.people.forEach(person => {
            const who = firstName(person.name);
            const scan = person.hr || {};
            if (scan.in) list.push({ minute: minuteOf(scan.in) - 0.5, id: person.id, who, label: person.started_late ? 'In: first door scan, a late start' : 'In: first door scan', tone: 'in' });
            if (scan.out) list.push({ minute: minuteOf(scan.out), id: person.id, who, label: 'Left for the day', tone: '' });
        });
        list.sort((a, b) => a.minute - b.minute);
        state.events = { key: data.date + '|' + data.generated_at, list };
        return list;
    };

    /** The day's events under the office on a past day. In a replay the list fills as the clock runs, newest on top. */
    const renderEvents = data => {
        const node = el('lo-events');
        if (!node) return;
        node.hidden = data.live;
        if (data.live) { state.eventsShown = null; return; }
        const all = dayEvents(data);
        const now = nowMinutes();
        const list = state.replay ? all.filter(event => event.minute <= now) : all;
        const mark = (state.replay ? 'r' : 's') + list.length + '|' + state.events.key;
        if (state.eventsShown === mark) return;
        state.eventsShown = mark;
        node.replaceChildren();
        const head = h('h3', '', 'Everything on this day');
        head.append(h('span', 'hrc-lo-events-count', state.replay ? list.length + ' of ' + all.length + ' so far' : plural(all.length, 'event')));
        node.append(head);
        // People who were away all day, and what was counted without a time, belong to the day too.
        const away = data.people.filter(person => person.away);
        if (away.length) node.append(h('p', 'hrc-lo-line', 'All day: ' + away.map(person => firstName(person.name) + ' (' + person.away.label.toLowerCase() + ')').join(', ') + '.'));
        if (!list.length) { node.append(h('p', 'hrc-lo-empty', state.replay ? 'Nothing yet.' : 'No door scans were recorded on this day.')); return; }
        const rows = h('ol', 'hrc-lo-events-list');
        (state.replay ? list.slice(-80).reverse() : list).forEach(event => {
            const row = h('li', event.tone ? 'is-' + event.tone : '');
            const who = h('button', '', event.who);
            who.type = 'button';
            who.addEventListener('click', () => { state.selected = event.id; renderPeople(); });
            row.append(h('time', '', clock(Math.ceil(event.minute))), who, h('span', '', event.label));
            rows.append(row);
        });
        node.append(rows);
    };

    /** A date and time stamp over the office while a day is replayed, so a recording says which day and minute it shows. */
    const renderStamp = () => {
        const stamp = el('lo-stamp');
        if (!stamp) return;
        stamp.hidden = !state.replay;
        if (state.replay) stamp.textContent = new Date(state.data.date + 'T12:00:00Z').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }) + ' \u00B7 ' + clock(Math.floor(nowMinutes()));
    };

    /**
     * Records a replay of the day as a video file, for administrators. The browser asks which tab to record; the
     * picture is trimmed to the office where the browser can do that. The file is made on this computer and nothing
     * is uploaded.
     */
    const videoNote = text => {
        const note = el('lo-state');
        note.textContent = text;
        note.hidden = false;
        setTimeout(() => { if (note.textContent === text) note.hidden = true; }, 7000);
    };
    const finishRecording = () => {
        const recording = state.recording;
        if (recording && recording.recorder.state !== 'inactive') recording.recorder.stop();
    };
    const recordReplay = async () => {
        if (state.recording) { stopReplay(); return; }
        if (!navigator.mediaDevices?.getDisplayMedia || !window.MediaRecorder) { videoNote('This browser cannot record the page. Use Chrome or Edge on a computer.'); return; }
        let stream;
        try {
            stream = await navigator.mediaDevices.getDisplayMedia({ video: { frameRate: 30, displaySurface: 'browser' }, audio: false, preferCurrentTab: true, selfBrowserSurface: 'include' });
        } catch (error) {
            videoNote('Recording was not allowed, so no video was made.');
            return;
        }
        const track = stream.getVideoTracks()[0];
        try { if (window.CropTarget && track.cropTo) await track.cropTo(await window.CropTarget.fromElement(wrap)); } catch (error) { /* the whole tab is recorded instead */ }
        const type = ['video/mp4;codecs=avc1', 'video/webm;codecs=vp9', 'video/webm'].find(candidate => MediaRecorder.isTypeSupported(candidate)) || '';
        const recorder = new MediaRecorder(stream, { ...(type ? { mimeType: type } : {}), videoBitsPerSecond: 8000000 });
        const chunks = [];
        const date = state.data.date;
        recorder.ondataavailable = event => { if (event.data.size) chunks.push(event.data); };
        recorder.onstop = () => {
            stream.getTracks().forEach(each => each.stop());
            state.recording = null;
            renderReplayButton();
            if (!chunks.length) { videoNote('The recording came out empty. Try again and choose this tab.'); return; }
            const link = document.createElement('a');
            link.href = URL.createObjectURL(new Blob(chunks, { type: recorder.mimeType || 'video/webm' }));
            link.download = 'live-office-' + date + ((recorder.mimeType || '').includes('mp4') ? '.mp4' : '.webm');
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            videoNote('Video saved to your downloads.');
        };
        // Stopping the share from the browser's own bar ends the recording too.
        track.addEventListener('ended', () => { if (state.replay) stopReplay(); else finishRecording(); });
        state.recording = { recorder };
        startReplay();
        recorder.start(1000);
    };

    const startReplay = () => {
        state.replay = { began: Date.now() };
        state.figures.forEach(figure => { figure.at = null; figure.gain = null; figure.script = null; figure.cursor = null; });
        root.classList.add('is-replaying');
        renderReplayButton();
    };
    const stopReplay = () => {
        if (!state.replay) return;
        state.replay = null;
        state.figures.forEach(figure => { figure.at = null; });
        root.classList.remove('is-replaying');
        // A recording keeps the last picture for a moment, then becomes the file.
        if (state.recording) setTimeout(finishRecording, 600);
        renderReplayButton();
        if (state.data) { renderHrTiles(state.data); renderSky(); renderPeople(); renderEvents(state.data); renderStamp(); }
    };
    const renderReplayButton = () => {
        const button = el('lo-replay');
        if (!button) return;
        button.hidden = !state.data || state.data.live || !state.data.people.some(person => person.hr?.in != null);
        button.setAttribute('aria-pressed', String(Boolean(state.replay)));
        button.textContent = state.replay ? '\u25A0 Stop replay' : '\u25B6 Replay the day';
        const video = el('lo-video');
        if (!video) return;
        video.hidden = button.hidden || (Boolean(state.replay) && !state.recording);
        video.setAttribute('aria-pressed', String(Boolean(state.recording)));
        video.textContent = state.recording ? '\u25CF Recording\u2026 stop and save' : '\u2B07 Download video';
    };

    /** The mood showing now: today's live one, or in a replay the latest mail of the day so far that still lingers. */
    const currentMood = person => {
        if (!state.replay) return person.mood || null;
        const now = nowMinutes(), lasts = state.data?.mood_lasts ?? 120;
        let found = null;
        (person.moods || []).forEach(mood => { if (mood.minute <= now && now - mood.minute <= lasts) found = mood; });
        return found;
    };
    const moodOf = person => currentMood(person)?.state || 'neutral';

    const renderDay = data => {
        const day = new Date(data.date + 'T12:00:00');
        el('lo-day-label').textContent = day.toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' }) + (data.live ? ' \u00B7 live' : ' \u00B7 day record') + (data.working_day ? '' : ' \u00B7 not a working day');
        el('lo-day-next').disabled = data.live;
        el('lo-day-today').hidden = data.live;
        root.classList.toggle('is-record', !data.live);
    };

    /**
     * HR mode: the site's day as one slim row of counts over everyone placed at the site, seated or not. In a replay,
     * how many of the people listed are in at the replay's minute.
     */
    const renderHrTiles = data => {
        const tiles = el('lo-tiles');
        tiles.replaceChildren();
        const sums = data.summary || {};
        const add = (key, label, value, tone) => {
            const tile = h('div', 'hrc-lo-tile' + (tone ? ' is-' + tone : ''));
            tile.append(counted(h('strong'), 'count-' + key, value || 0, String), h('span', 'hrc-lo-tile-label', label));
            tiles.append(tile);
        };
        if (state.replay) {
            const present = data.people.filter(person => !['absent', 'gone'].includes(statusOf(person).key)).length;
            add('replay-in', 'in at this minute, of ' + data.people.length + ' shown', present);
            add('headcount', 'people at this site', data.headcount, 'minor');
            return;
        }
        if (data.live) {
            add('in', 'in now', sums.in);
            add('left', 'left for the day', sums.left);
        } else {
            add('in', 'came in', (sums.in || 0) + (sums.left || 0));
        }
        if (data.hours.counts_lateness) add('late', 'started late', sums.late, sums.late ? 'warn' : '');
        add('leave', 'on leave', sums.leave);
        add('trip', 'travelling', sums.trip);
        if (data.working_day) add('not_in', data.live ? 'not in yet' : 'no door scan', sums.not_in);
        add('headcount', 'people at this site', data.headcount, 'minor');
    };

    /** A card under the office: a heading, a one-line summary, then rows. */
    const card = (id, title, summary) => {
        const node = el(id);
        node.replaceChildren(h('h3', '', title));
        if (summary) node.append(h('p', 'hrc-lo-card-sum', summary));
        return node;
    };

    /** One row of a card: a bold lead and a quieter line under it; a button when it leads somewhere. */
    const cardRow = (lead, text, tone, onClick) => {
        const row = h('li', tone ? 'is-' + tone : '');
        const line = h(onClick ? 'button' : 'div');
        if (onClick) { line.type = 'button'; line.addEventListener('click', onClick); }
        line.append(h('strong', '', lead), h('span', '', text));
        row.append(line);
        return row;
    };

    /**
     * HR mode: the day in a few lines, from the door scanner and the HR records. Names are of the people shown; the
     * counts are of everyone at the site.
     */
    const renderHrReport = data => {
        const node = card('lo-report', data.live ? 'The day so far' : 'The day in short', '');
        const rows = h('ul', 'hrc-lo-rows');
        const sums = data.summary || {};
        const names = (people, total) => {
            const count = total ?? people.length;
            const shown = people.slice(0, 4).map(person => firstName(person.name)).join(', ');
            const more = count - Math.min(4, people.length);
            return (shown || plural(count, 'person')) + (shown && more > 0 ? ' +' + more : '');
        };
        const scanned = data.people.filter(person => person.hr?.in);
        if (scanned.length) {
            const first = scanned.reduce((a, b) => a.hr.in <= b.hr.in ? a : b);
            rows.append(cardRow('First in', firstName(first.name) + ' at ' + first.hr.in));
            const left = scanned.filter(person => person.hr.out);
            if (!data.live && left.length) {
                const last = left.reduce((a, b) => a.hr.out >= b.hr.out ? a : b);
                rows.append(cardRow('Last out', firstName(last.name) + ' at ' + last.hr.out));
            }
        }
        const among = test => data.people.filter(test);
        if (sums.late) rows.append(cardRow('Started after ' + clock(data.hours.late_after), names(among(person => person.started_late), sums.late), 'warn'));
        if (sums.leave) rows.append(cardRow('On leave', names(among(person => person.state === 'leave'), sums.leave)));
        if (sums.trip) rows.append(cardRow('Travelling for work', names(among(person => person.state === 'trip'), sums.trip)));
        if (sums.new) rows.append(cardRow('New this fortnight', names(among(person => person.hr?.new), sums.new)));
        if (sums.birthdays) rows.append(cardRow('Birthday today', names(among(person => person.hr?.birthday), sums.birthdays)));
        if (sums.anniversaries) rows.append(cardRow('Work anniversary', among(person => person.hr?.years).map(person => firstName(person.name) + ' (' + plural(person.hr.years, 'year') + ')').join(', ') || plural(sums.anniversaries, 'person')));
        if (sums.thanked) rows.append(cardRow('Thanked today', names(among(person => person.hr?.thanks?.length), sums.thanked)));
        if (data.working_day && sums.not_in) rows.append(cardRow(data.live ? 'Not in yet' : 'No door scan', names(among(person => person.state === 'not_in'), sums.not_in), data.live && nowMinutes() < data.hours.late_after ? '' : 'warn'));
        if (!data.working_day) rows.append(cardRow('Not a working day', 'A weekend or public holiday at this site: nobody is late or missing.'));
        if (!rows.childElementCount) rows.append(cardRow('Nothing yet', data.live ? 'No door scan today so far.' : 'No door scan on this day.'));
        if (data.unseated_total) rows.append(cardRow('Not on the floor plan', plural(data.unseated_total, 'person') + ' at this site without a seat'));
        node.append(rows);
    };

    /**
     * A little life for the toilets. Each one has two cubicles, one against the left wall and one against the right,
     * with a hall between them holding the basin. The locks flip between vacant and engaged, someone whistles behind a
     * door, the tap drips, a rubber duck sits in the basin and a wet-floor sign stands in the hall. It is all
     * decoration on its own timers. Nobody on the team is ever shown or implied to be in there.
     */
    const decorateToilets = (node, room) => {
        node.classList.add('is-toilets');
        const part = (className, x, y, w, hgt) => { const item = box(className, x, y, w, hgt); node.append(item); return item; };
        const stallWidth = Math.max(30, Math.min(48, Math.floor((room.w - 60) / 2)));
        const stallHeight = Math.max(30, Math.min(64, room.h - 40));
        const hallFrom = 8 + stallWidth + 4, hallTo = room.w - 8 - stallWidth - 4;
        part('hrc-lo-hall', hallFrom, 22, Math.max(0, hallTo - hallFrom), room.h - 26);
        [8, room.w - 8 - stallWidth].forEach((x, k) => {
            const stall = part('hrc-lo-stall' + (k === 1 ? ' is-right' : ''), x, 26, stallWidth, stallHeight);
            const seed = hash(room.id + '-stall-' + k);
            stall.style.setProperty('--lo-turn', (41 + seed % 37) + 's');
            stall.style.setProperty('--lo-from', '-' + (seed % 60) + 's');
            stall.append(h('i'), h('b'));
            if (k === 0) stall.append(h('span', '', '\u266A'));
        });
        const hall = hallTo - hallFrom;
        if (hall >= 34) {
            const basin = part('hrc-lo-basin is-dripping', hallFrom + Math.round((hall - 30) / 2), 34, 30, 18);
            basin.append(h('i'), h('b'));
        }
        if (hall >= 30 && room.h > 110) part('hrc-lo-wet', hallFrom + Math.round((hall - 22) / 2), room.h - 40, 22, 30).title = 'Wet floor';
    };

    /**
     * Reception as it is in the office: a wall of oak slats along the back with the blue company sign on it. The name
     * is the brand's short name.
     */
    const decorateReception = (node, room, floorWidth, items = []) => {
        node.classList.add('is-reception');
        const slats = box('hrc-lo-slatwall', 6, 6, Math.max(40, Math.min(room.w, floorWidth - room.x) - 12), 16);
        // In HR mode the sign carries the brand's own short name, and the head office's flag and tree stay there.
        const signText = (root.dataset.brand || '').toUpperCase();
        if (room.w >= 200 && signText) {
            const sign = h('span', 'hrc-lo-brand', signText);
            slats.append(sign);
        }
        node.append(slats);
    };

    /**
     * The library corner: oak slats behind a black metal bookshelf with books and small plants on it, and the three
     * framed portraits on the side wall. Decoration only.
     */
    const decorateLibrary = (node, room) => {
        node.classList.add('is-library');
        const shelf = box('hrc-lo-bookshelf', 10, 8, Math.max(40, Math.min(room.w - 20, 120)), 14);
        shelf.append(h('i'), h('i'), h('i'));
        node.append(shelf);
        const frames = box('hrc-lo-frames', 6, 28, 6, 40);
        node.append(frames);
    };

    /** How tall things stand in the 3D view, in plan pixels. Room walls are cut away low so nobody hides behind them. */
    const ROOM_WALL_HEIGHT = 22;
    const FIXTURE_HEIGHTS = { desk: 9, table: 12, counter: 18, storage: 34, sofa: 10, other: 10 };

    /** The room walls as straight pieces, leaving a gap where each door is. */
    const buildWalls = (data, doors) => {
        const pieces = [];
        const thick = 4;
        data.items.filter(item => item.type === 'room' && item.kind !== 'zone').forEach(room => {
            const x = room.x, y = room.y + WALL;
            // Offices and meeting rooms are glass partitions with a black frame, as in the office; the rest is plaster.
            const glass = room.kind === 'office' || room.kind === 'meeting';
            const sides = [[x, y, room.w, true], [x, y + room.h - thick, room.w, true], [x, y, room.h, false], [x + room.w - thick, y, room.h, false]];
            sides.forEach(([sx, sy, length, across]) => {
                const gaps = doors
                    .filter(door => across ? door[1] <= sy + thick && door[1] + door[3] >= sy && door[0] < sx + length && door[0] + door[2] > sx
                        : door[0] <= sx + thick && door[0] + door[2] >= sx && door[1] < sy + length && door[1] + door[3] > sy)
                    .map(door => across ? [door[0] - sx, door[0] + door[2] - sx] : [door[1] - sy, door[1] + door[3] - sy])
                    .sort((a, b) => a[0] - b[0]);
                let from = 0;
                [...gaps, [length, length]].forEach(([gapFrom, gapTo]) => {
                    if (gapFrom - from > 2) pieces.push(across ? [sx + from, sy, gapFrom - from, thick, glass] : [sx, sy + from, thick, gapFrom - from, glass]);
                    from = Math.max(from, gapTo);
                });
            });
        });
        return pieces;
    };

    /** Rooms, furniture, desks, wall and windows: rebuilt only when the saved plan changes. */
    const buildFloor = data => {
        const width = data.size.width, height = floorHeight(data) + WALL;
        stage.replaceChildren();
        stage.style.width = width + 'px';
        stage.style.height = height + 'px';
        state.figures.clear();
        state.breakSpots = [];
        state.strollSpots = [];
        state.entrance = null;
        state.scanner = null;
        state.blocks = [];
        state.december = /^\d{4}-12-/.test(data.date || '');
        state.meetingSpots = [];
        state.offices = ownOffices(data.items);

        const wall = box('hrc-lo-wall', 0, 0, width, WALL, 1);
        const windows = [];
        for (let x = (streetSide(data.items)?.x ?? 0) + 40; x + 110 < width - 330; x += 190) {
            const win = box('hrc-lo-window', x, 8, 110, 26);
            win.append(h('i', 'hrc-lo-frost'), h('b', 'hrc-lo-icicles'));
            wall.append(win);
            windows.push(x);
        }
        const time = box('hrc-lo-chip hrc-lo-clock', width - 138, 9, 96, 24);
        time.id = 'lo-clock';
        wall.append(time);
        // The vents sit in the gaps between windows.
        const vents = windows.length >= 3 ? [windows[0] + 128, windows[2] + 128] : [0.3, 0.62].map(at => Math.round(width * at));
        vents.forEach(x => { const vent = box('hrc-lo-vent', x, 14, 44, 12); vent.append(h('i'), h('i'), h('i')); wall.append(vent); });
        stage.append(wall);

        windows.forEach(x => { const light = box('hrc-lo-sun', x - 60, WALL, 230, 260, 2); light.dataset.window = String(x); stage.append(light); });
        // A look out of the window is one of the places people stretch their legs to.
        windows.forEach(x => state.strollSpots.push([x + 40, WALL + 6]));
        // Ceiling lights: pools of warm light that come up as the daylight goes.
        for (let lampY = WALL + 90; lampY < height - 80; lampY += 240) {
            for (let lampX = 110; lampX < width - 120; lampX += 280) stage.append(box('hrc-lo-lamp', lampX, lampY, 220, 150, 9501));
        }

        data.items.filter(item => item.type === 'room').forEach(room => {
            const node = box('hrc-lo-room is-' + (state.offices.rooms.has(room.id) ? 'office' : room.kind), room.x, room.y + WALL, room.w, room.h, 3);
            stage.append(node);
            if (/toilet|wash ?room|restroom|\bwc\b/i.test(room.label || '')) decorateToilets(node, room);
            if (/pantry|kitchen|canteen/i.test(room.label || '')) node.classList.add('is-pantry');
            if (room.kind === 'zone' && concreteWalls([room]).length) node.classList.add('is-walled');
            if (room.kind === 'office' || room.kind === 'meeting') node.classList.add('is-glass');
            if (/reception|lobby/i.test(room.label || '')) decorateReception(node, room, width, data.items);
            if (/library|reading|book/i.test(room.label || '')) decorateLibrary(node, room);
            // A meeting room nobody sits in: people with a calendar meeting stand round its table.
            if (room.kind === 'meeting' && !state.offices.rooms.has(room.id)) {
                for (let k = 0; k < Math.floor((room.w - 30) / 42); k++) {
                    state.meetingSpots.push([room.x + 12 + k * 42, k % 2 ? room.y + WALL + 4 : room.y + WALL + room.h - 64]);
                }
            }
            if (room.label) {
                const title = box('hrc-lo-room-title', room.x + 4, room.y + WALL + 4, 0, 0, 9000);
                title.style.width = title.style.height = 'auto';
                title.textContent = room.label;
                stage.append(title);
            }
            // People come in and go home through reception; without one, through the bottom left corner.
            if (/reception|entrance|lobby/i.test(room.label || '')) state.entrance = [room.x + Math.round(room.w / 2) - 18, room.y + WALL + room.h - 62];
            if (/pantry|kitchen|coffee|canteen|break/i.test(room.label || '') && !/toilet|wash/i.test(room.label || '')) {
                for (let k = 0; k < 12; k++) {
                    state.breakSpots.push([room.x + 14 + (k % 4) * Math.max(30, (room.w - 60) / 4), room.y + WALL + room.h - 70 - Math.floor(k / 4) * 34]);
                }
            }
        });

        const seats = data.items.filter(item => item.type === 'seat');
        state.tv = null;
        state.tvSpots = [];
        /** The leaderboard TV: a big screen on a stand whose foot is at (centre, base); the sales team come to look at it. */
        const placeTv = (centre, base) => {
            if (state.tv) return;
            // A slab standing north to south: its back to the wall on its right, its screen facing the desks on its
            // left. Seen from above it is a thin bar; the screen itself shows when the view is turned.
            const node = box('hrc-lo-tv', centre - 4, base - 84, 8, 84, base);
            const slab = solid('tv', centre - 4, base - 84, 8, 84, 88);
            const screen = h('span', 'hrc-lo-tv-screen');
            slab.querySelector('.is-left').append(screen);
            // Behind the screen, the open frame of oak slats it stands in front of.
            stage.append(box('hrc-lo-slats', centre + 4, base - 100, 10, 98, base), solid('slats', centre + 4, base - 100, 10, 98, 96));
            stage.append(node, slab, box('hrc-lo-tv-glow', centre - 134, base - 104, 130, 124, 2));
            // The big Canon copier stands just past the slat frame, with the paper shredder beside it.
            const copier = [centre - 16, base - 136, 30, 26], shredder = [centre - 32, base - 126, 12, 12];
            if (copier[1] > WALL + 10) {
                const machine = box('hrc-lo-copier', ...copier, copier[1] + copier[3]);
                machine.title = 'Copier';
                machine.append(h('i'), h('b'));
                const bin = box('hrc-lo-shredder', ...shredder, shredder[1] + shredder[3]);
                bin.title = 'Shredder';
                stage.append(solid('copier', ...copier, 30), machine, solid('shredder', ...shredder, 14), bin);
                state.blocks.push(copier, shredder);
            }
            state.tv = { node, screen, shown: '' };
            for (let k = 0; k < 4; k++) state.tvSpots.push([Math.max(4, Math.min(width - 40, centre - 58 - (k % 2) * 34)), Math.min(height - 60, base - 118 + k * 22)]);
        };
        data.items.filter(item => item.type === 'fixture').forEach(fixture => {
            const y = fixture.y + WALL;
            if (fixture.kind === 'tv') { placeTv(fixture.x + Math.round(fixture.w / 2), y + fixture.h); return; }
            // A table drawn under a seat on the Team page is that person's desk: white like the others, and under the seat.
            const underSeat = fixture.kind === 'table' && seats.some(seat => seat.x < fixture.x + fixture.w && seat.x + seat.w > fixture.x && seat.y < fixture.y + fixture.h && seat.y + seat.h > fixture.y);
            const node = box('hrc-lo-fixture is-' + fixture.kind + (underSeat ? ' is-desk-top' : ''), fixture.x, y, fixture.w, fixture.h, underSeat ? 4 : y + fixture.h);
            if (fixture.label) node.title = fixture.label;
            const rise = FIXTURE_HEIGHTS[underSeat ? 'desk' : fixture.kind];
            if (rise) {
                node.style.setProperty('--lo-rise', rise + 'px');
                stage.append(solid(underSeat ? 'desk' : 'fixture is-' + fixture.kind, fixture.x, y, fixture.w, fixture.h, rise, false));
            }
            if (fixture.kind === 'plant') node.append(h('i'), h('b'));
            // A meeting table is ringed by black mesh chairs: up to four along each long side and one at each end, so
            // the board table seats ten as in the office.
            if (fixture.kind === 'table' && !underSeat) {
                const along = Math.max(1, Math.min(4, Math.round((fixture.w - 20) / 40)));
                const chair = (cx, cy) => { stage.append(box('hrc-lo-mchair', cx - 7, cy - 6, 14, 12, cy + 6), solid('chair', cx - 7, cy - 6, 14, 12, 14)); };
                for (let k = 0; k < along; k++) {
                    const cx = fixture.x + Math.round((k + 0.5) * fixture.w / along);
                    chair(cx, y - 9);
                    chair(cx, y + fixture.h + 9);
                }
                if (fixture.h >= 40) {
                    chair(fixture.x - 10, y + Math.round(fixture.h / 2));
                    chair(fixture.x + fixture.w + 10, y + Math.round(fixture.h / 2));
                }
            }
            if (fixture.kind === 'plant') state.strollSpots.push([fixture.x + fixture.w + 2, y + fixture.h - 57]);
            if (fixture.kind === 'sofa' || fixture.kind === 'storage') state.strollSpots.push([fixture.x + Math.round(fixture.w / 2) - 18, y + fixture.h + 2]);
            if (fixture.kind === 'counter' && !state.breakSpots.length) {
                for (let k = 0; k < 6; k++) state.breakSpots.push([fixture.x + k * 34, y + fixture.h + 4]);
            }
            stage.append(node);
        });

        // No TV drawn on the Team page yet: it stands against the reception wall, where the floor in front of its
        // screen is clear, so the walkway stays open and people have room to stand and look.
        const reception = data.items.find(item => item.type === 'room' && /reception/i.test(item.label || ''));

        const people = new Map(data.people.map(person => [person.id, person]));
        data.items.filter(item => item.type === 'seat').forEach(seat => {
            const y = seat.y + WALL;
            const person = seat.user_id === null ? null : people.get(seat.user_id);
            const layout = layoutFor(seat);
            layout.chairs.forEach(part => stage.append(box('hrc-lo-chair', ...part)));
            stage.append(solid('desk', ...layout.desk.slice(0, 4), FIXTURE_HEIGHTS.desk, false));
            const desk = box('hrc-lo-desk is-' + layout.view + (layout.flip ? ' is-flipped' : ''), ...layout.desk, layout.desk[1] + layout.desk[3] + 1);
            desk.dataset.seat = seat.id;
            desk.append(h('span', 'hrc-lo-monitor'), h('span', 'hrc-lo-mug'), h('span', 'hrc-lo-pile'), h('span', 'hrc-lo-sign'), h('span', 'hrc-lo-phone'));
            stage.append(desk);
            // Name plates sit above everything that moves, so nobody walking past hides a name.
            // An empty desk carries no plate: a cut-off department label says less than the bare desk does.
            if (!person && !seat.person) return;
            const plate = box('hrc-lo-plate', seat.x + 2, layout.plate, 56, 11, 8900);
            plate.textContent = person ? person.name.split(' ')[0] : seat.person;
            if (!person) plate.classList.add('is-empty');
            // From the HR records: a new joiner's plate is marked, a work anniversary gets a balloon, a thank-you a star.
            if (person?.hr?.new) plate.classList.add('is-new');
            if (person?.hr?.years || person?.hr?.birthday) desk.append(h('span', 'hrc-lo-balloon'));
            if (person?.hr?.birthday) desk.append(h('span', 'hrc-lo-cake'));
            if (person?.hr?.thanks?.length) desk.append(h('span', 'hrc-lo-star', '\u2605'));
            stage.append(plate);
        });

        data.people.forEach((person, index) => {
            if (person.seat_id === null) return;
            const seat = data.items.find(item => item.id === person.seat_id);
            if (!seat) return;
            const button = h('button', 'hrc-lo-figure');
            button.type = 'button';
            // Cold-office touches: a puff of breath now and then, and a "brr" when the person shivers.
            const breath = h('span', 'hrc-lo-breath');
            breath.style.animationDelay = (-(hash('breath-' + person.id) % 60) / 10).toFixed(1) + 's';
            button.append(h('span', 'hrc-lo-sprite'), h('span', 'hrc-lo-badge'), breath, h('span', 'hrc-lo-brr', 'brr'), h('span', 'hrc-lo-shadow'), h('span', 'hrc-lo-shawl'), h('span', 'hrc-lo-handset'));
            button.addEventListener('click', () => { state.selected = person.id; renderPeople(); });
            stage.append(button);
            const spot = state.breakSpots.length ? state.breakSpots[index % state.breakSpots.length] : null;
            const layout = layoutFor(seat);
            const home = layout.home;
            // Where a colleague stands to talk to this person: in the aisle behind their chair, never on the next desk.
            const visit = layout.view === 'front' ? [home[0] + 10, home[1] - 40]
                : layout.view === 'back' ? [home[0] + 10, home[1] + 46]
                    : [home[0] + (layout.flip ? 34 : -34), home[1] + 2];
            visit[0] = Math.max(4, Math.min(width - 40, visit[0]));
            visit[1] = Math.max(WALL + 2, Math.min(height - 60, visit[1]));
            state.figures.set(person.id, { node: button, look: lookFor(person), layout: layoutFor(seat), home, visit, away: spot, at: null, walkingUntil: 0, gain: null, seat: 0, seatId: seat.id, due: 0, department: person.department });
        });
        // With an entrance hall, people come in at the far end of the hall and walk up it to the door.
        const hall = entranceHall(data);
        if (hall) {
            stage.append(box('hrc-lo-hallfloor', hall.x, hall.top + WALL, hall.width, hall.bottom - hall.top, 2));
            hall.walls.forEach(([x, y, w, d]) => stage.append(box('hrc-lo-hallwall', x, y + WALL, w, d, 3), solid('wall', x, y + WALL, w, d, ROOM_WALL_HEIGHT + 18)));
            const door = box('hrc-lo-entrydoor', hall.door[0], hall.top + WALL - 3, hall.door[1] - hall.door[0], 6, 4);
            door.title = 'Entrance';
            const scanner = box('hrc-lo-scanner', hall.door[1] + 3, hall.top + WALL + 4, 8, 10, 9000);
            scanner.title = 'Eye scanner';
            scanner.append(h('i'));
            const [lx, ly, lw, lh] = hall.lockers;
            const lockers = box('hrc-lo-fixture is-storage is-lockers', lx, ly + WALL, lw, lh, ly + WALL + lh);
            lockers.title = 'Lockers';
            lockers.style.setProperty('--lo-rise', '34px');
            const [cx, cy, cw, ch] = hall.cooler;
            const cooler = box('hrc-lo-cooler', cx, cy + WALL, cw, ch, cy + WALL + ch);
            cooler.title = 'Water cooler';
            cooler.append(h('i'));
            const bottles = box('hrc-lo-bottles', cx - 2, cy + WALL + ch + 4, 18, 9, cy + WALL + ch + 13);
            bottles.title = 'Spare water bottles';
            stage.append(solid('fixture is-storage', lx, ly + WALL, lw, lh, 34, false), lockers, solid('cooler', cx, cy + WALL, cw, ch, 18), cooler, bottles, door, scanner);
            state.scanner = scanner;
            state.strollSpots.push([cx - 40, cy + WALL - 30]);
            state.entrance = [hall.x + Math.round(hall.width / 2) - 18, WALL + hall.bottom - 70];
        }
        // Without a reception, people come in at the bottom left corner of the floor, inside the outer wall.
        state.entrance ??= [(streetSide(data.items)?.x ?? 0) + 20, height - 70];
        state.strollSpots.push(...state.breakSpots.slice(0, 2));

        state.grid = buildGrid(data, width, height);
        // Things the script places itself (the copier and shredder) are solid too.
        state.blocks.forEach(closeOnGrid);
        state.figures.forEach(figure => { figure.seat = state.grid.seatIndex.get(figure.seatId) || 0; });
        // Walls, desks, furniture and the back wall are solid: every place a person stops to stand is moved, if need be,
        // to the nearest clear floor. A spot by someone's desk stays on that desk's side of any wall.
        const stand = (spot, anchor) => { if (spot) { const clear = standSpot(spot, anchor); spot[0] = clear[0]; spot[1] = clear[1]; } };
        [...state.strollSpots, ...state.breakSpots, ...state.meetingSpots, ...state.tvSpots].forEach(spot => stand(spot));
        stand(state.entrance);
        state.figures.forEach(figure => stand(figure.visit, figure.home));
        state.grid.doors.forEach(door => stage.append(box('hrc-lo-door', ...door, 3)));
        buildWalls(data, state.grid.doors).forEach(([x, y, w, d, glass]) => stage.append(solid('wall' + (glass ? ' is-glass' : ''), x, y, w, d, glass ? ROOM_WALL_HEIGHT + 8 : ROOM_WALL_HEIGHT)));

        // Past the board room's left wall is the street: the building's outer wall runs down that edge, and the board
        // room's stretch of it is floor-to-ceiling glass.
        const street = streetSide(data.items);
        if (street) {
            const edge = street.x, top = street.y + WALL;
            stage.append(box('hrc-lo-street', 0, 0, edge - 4, height, 2));
            stage.append(box('hrc-lo-outerwall', edge - 6, WALL, 6, height - WALL, 3), solid('wall', edge - 6, WALL, 6, top - WALL, 40), solid('wall', edge - 6, top + street.h, 6, Math.max(0, height - top - street.h), 40));
            const glass = box('hrc-lo-window hrc-lo-streetwindow', edge - 6, top, 8, street.h, 4);
            glass.title = 'Windows to the street';
            stage.append(glass, solid('streetglass', edge - 6, top, 6, street.h, 40));
            if (floorHeight(data) < data.size.height) {
                stage.append(box('hrc-lo-outerwall is-bottom', edge - 6, height - 8, width - edge + 6, 8, 3), solid('concrete', edge - 6, height - 8, width - edge + 6, 8, 40));
            }
            // The flipchart stands in the board room's far corner, its first sheet full of notes from the last meeting.
            const chartAt = [edge + street.w - 38, top + 12];
            const chart = box('hrc-lo-flipchart', ...chartAt, 24, 34, chartAt[1] + 34);
            chart.title = 'Flipchart';
            chart.append(h('i'), h('b'));
            stage.append(chart);
            closeOnGrid([chartAt[0], chartAt[1] + 20, 24, 14]);
            // The big screen hangs on the board room's end wall, facing down the table, with the shredder by it.
            const screenAt = [edge + street.w - 11, top + Math.round(street.h / 2) - 36, 5, 72];
            const wallScreen = box('hrc-lo-wallscreen', ...screenAt, screenAt[1] + screenAt[3]);
            wallScreen.title = 'Wall screen';
            const screenSlab = solid('wallscreen', ...screenAt, 46);
            screenSlab.querySelector('.is-left').append(h('span', 'hrc-lo-wallscreen-face'));
            const shredAt = [edge + street.w - 22, top + street.h - 26, 12, 12];
            const shred = box('hrc-lo-shredder', ...shredAt, shredAt[1] + shredAt[3]);
            shred.title = 'Shredder';
            stage.append(screenSlab, wallScreen, solid('shredder', ...shredAt, 14), shred);
            closeOnGrid(shredAt);
            const light = box('hrc-lo-sun is-street', edge, top, Math.min(220, street.w), street.h, 2);
            light.dataset.window = String(edge);
            stage.append(light);
        }
        concreteWalls(data.items).forEach(([x, y, w, d]) => stage.append(box('hrc-lo-outerwall is-bottom', x, y + WALL, w, d, 3), solid('concrete', x, y + WALL, w, d, 40)));
        stage.append(box('hrc-lo-dusk', 0, 0, width, height, 9500));
        state.helpers = ['tea', 'cleaner'].map((kind, k) => {
            const node = h('div', 'hrc-lo-figure hrc-lo-helper is-' + kind);
            node.append(h('span', 'hrc-lo-sprite'), h('span', 'hrc-lo-prop'), h('span', 'hrc-lo-shadow'));
            node.title = kind === 'tea' ? 'Tea round' : 'Evening clean';
            node.hidden = true;
            stage.append(node);
            return { kind, node, look: { ...Sprite.lookFor({ id: 900001 + k, gender: 'male', department: null, avatar: null }), top: k ? 6 : 1, outfit: 0, scarf: false, headphones: false, glasses: false }, at: null, walkingUntil: 0, seat: 0, stop: 0, restUntil: 0 };
        });
        fit();
    };

    /** How far the floor leans back in the 3D view, how far away the eye is, and how the viewer has turned it. */
    const TILT_DEGREES = 30, TILT_EYE = 1700, FOLLOW_ZOOM = 1.9;
    const TILT_KEY = 'hrc.liveOffice.flat';
    const camera = { turn: 0, tilt: TILT_DEGREES };

    /**
     * Scales the plan to the width it has; the plan keeps its own units. In the 3D view the floor also leans back from
     * its front edge, so the far side of the office looks further away, and the people stand up off the floor; the
     * viewer can turn and tip it by dragging. With Follow on, the view closes in on the selected person and stays
     * with them as they walk.
     */
    const fit = () => {
        if (!state.data) return;
        const tilted = !root.classList.contains('is-flat');
        const scale = Math.min(1, wrap.clientWidth / state.data.size.width);
        const width = state.data.size.width * scale, height = (floorHeight(state.data) + WALL) * scale;
        const titles = stage.querySelectorAll('.hrc-lo-room-title');
        const followed = state.follow ? state.figures.get(state.selected) : null;
        const focus = followed && !followed.node.hidden ? [followed.node.offsetLeft + 18, followed.node.offsetTop + 40] : null;
        const zoomed = scale * (focus ? FOLLOW_ZOOM : 1);
        if (!tilted) {
            const frame = wrap.clientWidth;
            const left = focus ? Math.min(0, Math.max(frame - width * FOLLOW_ZOOM, frame / 2 - focus[0] * zoomed)) : 0;
            const top = focus ? Math.min(0, Math.max(height - height * FOLLOW_ZOOM, height / 2 - focus[1] * zoomed)) : 0;
            stage.style.transform = 'translate(' + left + 'px, ' + top + 'px) scale(' + zoomed + ')';
            wrap.style.height = Math.ceil(height) + 'px';
            titles.forEach(title => { title.style.transform = ''; });
            return;
        }
        const angle = camera.tilt * Math.PI / 180;
        const shown = height * Math.cos(angle) * TILT_EYE / (TILT_EYE + height * Math.sin(angle));
        const margin = 24, wallRoom = Math.ceil(WALL * scale);
        const frameHeight = Math.ceil(shown + margin * 2 + wallRoom);
        const lens = 'perspective(' + TILT_EYE + 'px) rotateX(' + camera.tilt + 'deg) ';
        stage.style.transform = focus
            ? 'translate(' + (wrap.clientWidth / 2) + 'px, ' + Math.round(frameHeight * 0.62) + 'px) ' + lens + 'rotateZ(' + camera.turn + 'deg) translate(' + (-focus[0] * zoomed) + 'px, ' + (-focus[1] * zoomed) + 'px) scale(' + zoomed + ')'
            : 'translate(' + (wrap.clientWidth / 2) + 'px, ' + (shown + margin + wallRoom) + 'px) ' + lens + 'translate(0px, ' + (-height / 2) + 'px) rotateZ(' + camera.turn + 'deg) translate(' + (-width / 2) + 'px, ' + (-height / 2) + 'px) scale(' + scale + ')';
        wrap.style.height = frameHeight + 'px';
        // People, plates and plants stand facing the viewer whichever way the floor is turned.
        root.style.setProperty('--lo-turn', camera.turn + 'deg');
        root.style.setProperty('--lo-tilt', camera.tilt + 'deg');
        liftTitles(titles, new DOMMatrix(stage.style.transform), zoomed * Math.cos(angle));
    };

    /**
     * Room names float a little above the floor so a person standing in front never hides them. Lifting something
     * towards the eye also shifts where it appears, so each name is nudged back until it lands on its room's corner.
     */
    const TITLE_LIFT = 30;
    const liftTitles = (titles, matrix, pixelsPerUnit) => {
        const project = (x, y, z) => { const point = matrix.transformPoint(new DOMPoint(x, y, z, 1)); return [point.x / point.w, point.y / point.w]; };
        const turn = camera.turn * Math.PI / 180, cos = Math.cos(turn), sin = Math.sin(turn);
        titles.forEach(title => {
            const x = parseFloat(title.style.left) || 0, y = parseFloat(title.style.top) || 0;
            const target = project(x, y, 0);
            let dx = 0, dy = 0;
            for (let step = 0; step < 6; step++) {
                const seen = project(x + dx, y + dy, TITLE_LIFT);
                const offX = (seen[0] - target[0]) / pixelsPerUnit, offY = (seen[1] - target[1]) / pixelsPerUnit;
                // The miss is measured on the screen; turned back, it is a step along the floor.
                dx -= offX * cos + offY * sin;
                dy -= -offX * sin + offY * cos;
            }
            title.style.transform = 'translate3d(' + dx.toFixed(1) + 'px, ' + dy.toFixed(1) + 'px, ' + TITLE_LIFT + 'px)';
        });
    };

    /**
     * Dragging the 3D office with the mouse turns it and tips it; a double click puts it back. A drag never starts on
     * a person, so clicking someone still selects them.
     */
    let drag = null;
    wrap.addEventListener('pointerdown', event => {
        if (root.classList.contains('is-flat') || event.pointerType === 'touch' || event.button !== 0 || event.target.closest('.hrc-lo-figure')) return;
        drag = { x: event.clientX, y: event.clientY, turn: camera.turn, tilt: camera.tilt, moved: false };
    });
    window.addEventListener('pointermove', event => {
        if (!drag) return;
        const dx = event.clientX - drag.x, dy = event.clientY - drag.y;
        if (!drag.moved && Math.hypot(dx, dy) < 5) return;
        drag.moved = true;
        root.classList.add('is-dragging');
        camera.turn = Math.max(-40, Math.min(40, drag.turn + dx * 0.2));
        camera.tilt = Math.max(12, Math.min(55, drag.tilt - dy * 0.15));
        fit();
    });
    window.addEventListener('pointerup', () => { drag = null; root.classList.remove('is-dragging'); });
    wrap.addEventListener('dblclick', event => {
        if (event.target.closest('.hrc-lo-figure')) return;
        camera.turn = 0;
        camera.tilt = TILT_DEGREES;
        fit();
    });

    const renderFollowButton = () => {
        const button = el('lo-follow');
        if (!button) return;
        button.setAttribute('aria-pressed', String(Boolean(state.follow)));
        button.textContent = state.follow ? 'Whole office' : 'Follow person';
    };
    el('lo-follow')?.addEventListener('click', () => { state.follow = !state.follow; renderFollowButton(); fit(); });

    const renderTiltButton = () => {
        const button = el('lo-tilt');
        if (!button) return;
        const flat = root.classList.contains('is-flat');
        button.setAttribute('aria-pressed', flat ? 'false' : 'true');
        button.textContent = flat ? '3D view' : 'Flat plan';
    };

    root.classList.toggle('is-flat', window.localStorage?.getItem(TILT_KEY) === '1');
    el('lo-tilt')?.addEventListener('click', () => {
        const flat = !root.classList.contains('is-flat');
        root.classList.toggle('is-flat', flat);
        try { window.localStorage.setItem(TILT_KEY, flat ? '1' : '0'); } catch (error) { /* private browsing */ }
        renderTiltButton();
        fit();
    });
    renderTiltButton();

    const renderSky = () => {
        const now = nowMinutes();
        const clockNode = el('lo-clock');
        if (clockNode) clockNode.textContent = state.data.live || state.replay ? clock(Math.floor(now)) : 'Record';
        // The sun crosses from one side of the windows to the other between 06:30 and 18:00.
        const day = Math.max(0, Math.min(1, (now - 390) / 690));
        const strength = now < 390 || now > 1080 ? 0 : Math.sin(day * Math.PI);
        const lean = Math.round((day - 0.5) * -120);
        stage.querySelectorAll('.hrc-lo-sun').forEach(light => {
            light.style.opacity = String(0.5 * strength);
            light.style.clipPath = light.classList.contains('is-street') ? 'none' : `polygon(60px 0, 170px 0, ${170 + lean}px 100%, ${60 + lean}px 100%)`;
        });
        const dusk = stage.querySelector('.hrc-lo-dusk');
        if (dusk) dusk.style.opacity = String(now >= 1050 ? Math.min(0.4, (now - 1050) / 300) : now < 390 ? 0.4 : 0);
        stage.querySelectorAll('.hrc-lo-window').forEach(win => win.classList.toggle('is-night', now >= 1110 || now < 370));
        // The ceiling lights come up as the daylight goes.
        stage.style.setProperty('--lo-lamps', String(now >= 1020 ? Math.min(1, (now - 1020) / 60) : now < 400 ? 1 : 0));
    };

    const renderPeople = (withPanel = true) => {
        const data = state.data;
        if (!data) return;
        const calm = reducedMotion();
        const statuses = new Map(data.people.map(person => [person.id, statusOf(person)]));
        const chatting = new Set();
        const tick = Date.now();
        // People in a calendar meeting share the meeting room, one spot each round the table.
        const meeting = new Map();
        data.people.filter(person => statuses.get(person.id).key === 'meeting' && state.figures.has(person.id))
            .forEach((person, k) => meeting.set(person.id, state.meetingSpots.length ? state.meetingSpots[k % state.meetingSpots.length] : null));
        // A complaint nobody has answered brings the person's manager over to their desk for a while.
        const escalations = new Map();
        if (!calm && (data.live || state.replay)) {
            data.people.forEach(person => {
                const mood = currentMood(person);
                const figure = state.figures.get(person.id);
                if (!figure || !mood || mood.state !== 'annoyed' || mood.answered || !person.manager_id || escalations.has(person.manager_id)) return;
                const since = nowMinutes() - minuteOf(mood.at);
                if (since >= 1 && since < (state.replay ? 45 : 6) && ['desk', 'working'].includes(statuses.get(person.id).key)) escalations.set(person.manager_id, { spot: figure.visit, host: person.id });
            });
        }
        let working = 0, nagging = false;
        data.people.forEach(person => {
            const figure = state.figures.get(person.id);
            if (!figure) return;
            const status = statuses.get(person.id);
            const mood = moodOf(person);
            figure.mood = mood;
            const outing = calm ? null : (['desk', 'working'].includes(status.key) && escalations.get(person.id)) || strollFor(person, figure, status, statuses);
            figure.visiting = outing?.host ?? null;
            const present = !['absent', 'gone', 'out'].includes(status.key);
            const target = !present ? state.entrance : status.key === 'meeting' && meeting.get(person.id) ? meeting.get(person.id) : status.key === 'break' && figure.away ? figure.away : outing ? outing.spot : figure.home;
            if (figure.at === null) {
                figure.walk?.cancel();
                figure.walkingUntil = 0;
                figure.due = 0;
                figure.at = target;
            } else if (figure.at !== target) {
                // Nobody gets up on the same tick: each person leaves a few seconds apart, and heads back a little sooner.
                if (!figure.due) figure.due = Date.now() + (calm ? 0 : hash('go-' + person.id + '-' + target[0]) % (state.replay ? 400 : target === figure.home ? 2500 : 7000));
                if (Date.now() >= figure.due) { walkTo(figure, target, calm); figure.due = 0; }
            } else {
                figure.due = 0;
            }
            const walking = Date.now() < figure.walkingUntil;
            const atDesk = !walking && figure.at === figure.home;
            const view = figure.layout.view;
            const pose = walking ? 'walk' : atDesk && view === 'back' ? 'sitback' : atDesk && view === 'side' ? 'sitside' : status.key === 'working' ? 'type' : status.key === 'break' ? 'mug' : 'idle';
            const frame = calm ? 0 : pose === 'walk' ? stepFrame() : atDesk && status.key === 'working' ? state.frame : 0;
            const node = figure.node;
            node.style.left = figure.at[0] + 'px';
            node.style.top = figure.at[1] + 'px';
            node.style.zIndex = String(Math.round(atDesk ? figure.layout.z : (walking ? node.offsetTop : figure.at[1]) + 57));
            node.classList.toggle('is-walking', walking && !calm);
            ['happy', 'worried', 'annoyed'].forEach(name => node.classList.toggle('is-' + name, mood === name));
            node.classList.toggle('is-flipped', atDesk && Boolean(figure.layout.flip));
            // Someone arriving or going home is seen walking through reception; once there they are out of sight.
            node.hidden = !present && !walking;
            // Everyone shivers for a few seconds now and then, each on their own clock, and a quiet desk has its small
            // habits: a stretch, a sip of tea, a yawn late in the day. Decoration only.
            const settled = !calm && present && !walking && mood === 'neutral';
            const coldClock = Math.floor(tick / 1000) + hash('brr-' + person.id) % 31;
            const shivering = false;
            const habitClock = Math.floor(tick / 1000) + hash('habit-' + person.id) % 53;
            const habit = settled && atDesk && !shivering && habitClock % 53 < 5 ? ['stretch', 'yawn', 'sip', null, null][hash('habit-' + person.id + '-' + Math.floor(habitClock / 53)) % 5] : null;
            const yawning = habit === 'yawn' && nowMinutes() >= 870;
            const celebrating = tick < (figure.celebrateUntil || 0);
            const clapping = !celebrating && present && tick < (figure.clapUntil || 0);
            const onCall = present && !walking && tick < (figure.callUntil || 0);
            const atPanel = present && !walking && figure.at === state.acSpot;
            if (atPanel) nagging = true;
            if (status.key === 'working') working++;
            node.classList.toggle('is-shivering', shivering);
            node.classList.toggle('is-stretching', habit === 'stretch');
            node.classList.toggle('is-celebrating', celebrating && present);
            node.classList.toggle('is-clapping', clapping);
            node.classList.toggle('is-on-call', onCall);
            const emote = celebrating && present ? 'won!' : clapping ? 'clap' : atPanel ? 'too cold!' : shivering ? 'brr' : yawning ? 'yawn' : habit === 'stretch' ? 'aah' : '';
            const bubble = node.querySelector('.hrc-lo-brr');
            if (bubble.textContent !== emote && emote) bubble.textContent = emote;
            node.classList.toggle('has-emote', Boolean(emote));
            node.classList.toggle('is-cheering', celebrating || clapping);
            if (status.key === 'meeting' && !walking && meeting.size > 1 && figure.at === meeting.get(person.id)) chatting.add(person.id);
            if (figure.visiting && !walking && figure.at === outing.spot) chatting.add(person.id).add(figure.visiting);
            node.classList.toggle('is-selected', state.selected === person.id);
            node.setAttribute('aria-label', person.name + ': ' + status.text + (mood === 'neutral' ? '' : ', ' + moodLabels[mood].toLowerCase()));
            node.firstChild.style.boxShadow = sprite(figure.look, pose, frame, mood, SCALE);
            const badge = node.querySelector('.hrc-lo-badge');
            const gain = figure.gain && Date.now() < figure.gain.until ? figure.gain : null;
            badge.className = 'hrc-lo-badge' + (gain ? ' is-gain' : mood === 'neutral' ? '' : ' is-' + mood);
            badge.textContent = gain ? '+' + gain.count : mood === 'neutral' ? '' : moodMarks[mood];
            badge.title = gain ? '+' + gain.count + ' ' + gain.label : mood === 'neutral' ? '' : moodLabels[mood];
            badge.hidden = !gain && mood === 'neutral';
            const desk = stage.querySelector('.hrc-lo-desk[data-seat="' + CSS.escape(person.seat_id) + '"]');
            if (desk) {
                desk.classList.toggle('is-on', present);
                desk.classList.toggle('is-busy', status.key === 'working' && atDesk && !calm);
                desk.classList.toggle('is-sipping', habit === 'sip');
                desk.classList.toggle('is-ringing', tick < (figure.ringUntil || 0));
                // The in-tray: a pile of paper that grows with the deals waiting on this person, red on top when one is urgent.
                const waiting = data.live ? waitingOn(person) : null;
                const pile = desk.querySelector('.hrc-lo-pile');
                pile.dataset.level = waiting ? String(waiting.deals >= 6 ? 3 : waiting.deals >= 3 ? 2 : 1) : '0';
                pile.classList.toggle('is-urgent', Boolean(waiting?.urgent));
                pile.title = waiting ? plural(waiting.deals, 'deal') + ' waiting, ' + waiting.urgent + ' urgent' : '';
                // An empty desk says why: a palm tree for leave, a tag for a customer meeting.
                const sign = desk.querySelector('.hrc-lo-sign');
                const away = status.key === 'absent' ? person.away : status.key === 'out' ? { kind: 'meeting', label: status.text } : null;
                sign.className = 'hrc-lo-sign' + (away ? ' is-' + away.kind : '');
                sign.textContent = away ? ({ leave: 'LEAVE', meeting: 'OUT', trip: 'TRIP' }[away.kind] || '') : '';
                sign.title = away ? away.label : '';
            }
        });
        state.figures.forEach((figure, id) => figure.node.classList.toggle('is-chatting', chatting.has(id) && !figure.node.hidden));
        // Heads turn: someone settled leans a little towards whoever is walking past.
        const walkers = [];
        state.figures.forEach(figure => { if (!calm && !figure.node.hidden && tick < figure.walkingUntil) walkers.push([figure.node.offsetLeft, figure.node.offsetTop]); });
        state.figures.forEach(figure => {
            let lean = '';
            if (walkers.length && figure.at && !figure.node.hidden && tick >= figure.walkingUntil) {
                const near = walkers.find(spot => Math.abs(spot[1] - figure.at[1]) < 70 && Math.abs(spot[0] - figure.at[0]) < 90 && Math.abs(spot[0] - figure.at[0]) > 14);
                if (near) lean = near[0] < figure.at[0] ? 'left' : 'right';
            }
            figure.node.classList.toggle('is-leaning-left', lean === 'left');
            figure.node.classList.toggle('is-leaning-right', lean === 'right');
        });
        stage.querySelector('.hrc-lo-chip')?.classList.toggle('is-nagged', nagging);
        state.working = working;
        renderHelpers();
        renderTv();
        if (state.follow) fit();
        if (withPanel) renderHrPanel();
    };

    /** A TV a site's own plan may have: a plain screen. */
    const renderTv = () => {
        const tv = state.tv;
        if (!tv) return;
        tv.node.title = tv.screen.title = 'TV screen';
    };

    /**
     * Now and then someone at a quiet desk gets up: to stop by a colleague's desk for a word (mostly someone in their
     * own team), or to stretch their legs by a window, a plant or the pantry. It runs on its own clock, a short outing
     * every minute or two for some of the people at a quiet desk, so the floor is never frozen. It is an illustration:
     * nothing records who talks to whom. Busy people and anyone in a record stay put.
     */
    const strollFor = (person, figure, status, statuses) => {
        const data = state.data;
        if (status.key !== 'desk' || (!data.live && !state.replay) || ['worried', 'annoyed'].includes(moodOf(person))) return null;
        const seed = hash('stroll-' + person.id);
        const cycle = 70000 + seed % 80000;
        const t = Date.now() + seed % cycle;
        if (t % cycle > 26000) return null;
        const pick = hash('outing-' + person.id + '-' + Math.floor(t / cycle));
        if (pick % 100 >= 45) return null;
        const hosts = data.people.filter(other => other.id !== person.id && state.figures.has(other.id) && ['desk', 'working'].includes(statuses.get(other.id)?.key));
        const team = hosts.filter(other => other.department && other.department === person.department);
        const pool = pick % 4 === 0 || !hosts.length ? null : team.length && pick % 3 ? team : hosts;
        if (pool) {
            const host = pool[pick % pool.length];
            return { spot: state.figures.get(host.id).visit, host: host.id };
        }
        return state.strollSpots.length ? { spot: state.strollSpots[pick % state.strollSpots.length], host: null } : null;
    };

    /** HR mode: the selected person's day from the HR records, and who at the site has no seat on the plan. */
    const renderHrPanel = () => {
        const data = state.data;
        const panel = el('lo-panel');
        const person = data.people.find(candidate => candidate.id === state.selected);
        panel.replaceChildren();
        if (!person) {
            panel.append(h('p', 'hrc-lo-empty', data.people.length ? 'Choose a person on the floor to see their day.' : 'Nobody is placed at this site yet.'));
        } else {
            const look = state.figures.get(person.id)?.look || lookFor(person);
            const status = statusOf(person);
            const head = h('div', 'hrc-lo-who');
            const portrait = h('span', 'hrc-lo-portrait');
            const face = h('span', 'hrc-lo-sprite');
            face.style.boxShadow = sprite(look, 'idle', 0, 'neutral', 5);
            portrait.append(face);
            const names = h('div');
            names.append(h('span', 'hrc-lo-dept', person.department || 'No department'), h('strong', '', person.name), h('span', 'hrc-lo-title', person.title || ''));
            head.append(portrait, names);
            const figure = state.figures.get(person.id);
            const strolling = figure && ['desk', 'working'].includes(status.key) && !figure.node.hidden && figure.at !== figure.home;
            panel.append(head, h('p', 'hrc-lo-status', status.text + (strolling ? ' (shown up from the desk for a moment)' : '')));
            const record = person.hr || {};
            if (person.away && status.key !== 'absent') panel.append(h('p', 'hrc-lo-line', person.away.label + '.'));
            if (record.in) panel.append(h('p', 'hrc-lo-line', 'Door scan: in ' + record.in + (record.out ? ', out ' + record.out : '') + '.'));
            if (person.started_late) panel.append(h('p', 'hrc-lo-line', 'A late start: after ' + clock(data.hours.late_after) + ', the start time with its grace minutes.'));
            if (record.new) panel.append(h('p', 'hrc-lo-line', 'New here: joined in the last two weeks.'));
            if (record.birthday) panel.append(h('p', 'hrc-lo-line', 'Birthday today.'));
            if (record.years) panel.append(h('p', 'hrc-lo-line', 'Work anniversary today: ' + plural(record.years, 'year') + ' with the company.'));
            if (record.thanks?.length) panel.append(h('p', 'hrc-lo-line', 'Thanked by a colleague today for ' + record.thanks.join(', ').toLowerCase() + '.'));
            if (person.seat_id === null) panel.append(h('p', 'hrc-lo-empty', 'No seat on the floor plan yet.'));
        }
        const unseated = data.people.filter(candidate => candidate.seat_id === null);
        if (unseated.length) {
            panel.append(h('h3', '', 'Not on the floor plan (' + (data.unseated_total || unseated.length) + ')'));
            const list = h('div', 'hrc-lo-unseated');
            unseated.forEach(candidate => {
                const button = h('button', candidate.id === state.selected ? 'is-selected' : '', candidate.name);
                button.type = 'button';
                button.addEventListener('click', () => { state.selected = candidate.id; renderHrPanel(); });
                list.append(button);
            });
            panel.append(list);
            if ((data.unseated_total || 0) > unseated.length) panel.append(h('p', 'hrc-lo-empty', 'And ' + (data.unseated_total - unseated.length) + ' more. Seat them on the Office layout tab.'));
        }
    };

    /**
     * The rooms along the top stand against the back wall, which is the building's concrete outer wall: the empty
     * strip the saved plan leaves above them is not floor, so the whole plan moves up to close it.
     */
    const againstBackWall = data => {
        const ys = (data.items || []).map(item => item.y);
        const roomYs = (data.items || []).filter(item => item.type === 'room').map(item => item.y);
        const shift = roomYs.length ? Math.max(0, Math.min(...ys, ...roomYs)) : 0;
        if (!shift) return data;
        return { ...data, size: { ...data.size, height: data.size.height - shift }, items: data.items.map(item => ({ ...item, y: item.y - shift })) };
    };

    const apply = raw => {
        const data = againstBackWall(raw);
        if (state.replay && data.date !== state.data?.date) stopReplay();
        const before = state.previous;
        state.data = data;
        state.fetchedAt = Date.now();
        if (data.live) state.today = data.date;
        const signature = JSON.stringify([/^\d{4}-12-/.test(data.date || ''), data.size, data.items, data.people.map(person => [person.id, person.seat_id, person.name, person.department, person.gender])]);
        if (signature !== state.built) { buildFloor(data); state.built = signature; }
        data.people.forEach(person => {
            const old = before.get(person.id);
            const figure = state.figures.get(person.id);
        });
        if (!data.people.some(person => person.id === state.selected)) {
            state.selected = (data.people.find(person => person.seat_id !== null && person.hr?.in != null) || data.people.find(person => person.seat_id !== null) || data.people[0])?.id ?? null;
        }
        el('lo-state').hidden = true;
        renderDay(data);
        renderHrTiles(data);
        renderHrReport(data);
        renderSky();
        renderPeople();
        renderEvents(data);
        renderStamp();
        renderReplayButton();
    };

    const load = async () => {
        if (state.loading) return;
        state.loading = true;
        try {
            const asked = state.date;
            const response = await fetch(root.dataset.url + (asked ? '?date=' + encodeURIComponent(asked) : ''), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!response.ok) throw new Error(String(response.status));
            const data = (await response.json()).data;
            // A slow answer for a day the viewer has already left is dropped.
            if (asked === state.date) apply(data);
        } catch (error) {
            const note = el('lo-state');
            note.textContent = state.data ? 'Could not refresh the office. Showing the last picture.' : 'Could not load the office. Try again in a moment.';
            note.hidden = false;
        } finally {
            state.loading = false;
        }
    };

    const visible = () => !document.hidden && page.style.display !== 'none' && !page.hidden && root.offsetParent !== null;

    const start = () => {
        stop();
        load();
        state.timer = setInterval(() => { if (visible() && !state.date) load(); }, POLL_MS);
        // People on the move get their own, quicker beat: four steps a cycle, and their depth follows their feet.
        state.stepper = setInterval(() => {
            if (!visible() || !state.data || reducedMotion()) return;
            [...state.figures.values(), ...(state.helpers || [])].forEach(figure => {
                if (Date.now() >= figure.walkingUntil) return;
                figure.node.firstChild.style.boxShadow = sprite(figure.look, 'walk', stepFrame(), figure.mood || 'neutral', SCALE);
                figure.node.style.zIndex = String(figure.node.offsetTop + 57);
            });
        }, 150);
        state.ticker = setInterval(() => {
            if (!visible() || !state.data) return;
            state.frame = state.frame ? 0 : 1;
            renderSky();
            if (state.replay) {
                renderHrTiles(state.data);
                renderEvents(state.data);
                renderStamp();
                playEvents();
                if (nowMinutes() >= REPLAY_TO) stopReplay();
            }
            // In a replay the selected person's card follows the clock too.
            renderPeople(Boolean(state.replay));
            // Key taps for whoever is working, when the sound is on.
            for (let k = 0; k < Math.min(3, state.working || 0); k++) sound('tap');
        }, TICK_MS);
    };
    const stop = () => { clearInterval(state.timer); clearInterval(state.ticker); clearInterval(state.stepper); state.timer = state.ticker = state.stepper = null; };

    /** Steps to another day: a past one is read as a record, today is live again. */
    const goToDay = step => {
        stopReplay();
        const onShow = state.data?.date;
        if (!onShow) return;
        let target = null;
        if (step !== 0) {
            const day = new Date(onShow + 'T12:00:00Z');
            day.setUTCDate(day.getUTCDate() + step);
            target = day.toISOString().slice(0, 10);
            if (target >= state.today) target = null;
        }
        state.date = target;
        state.previous.clear();
        shown.clear();
        // Another day is another picture: everyone is placed afresh, nobody walks between the two.
        state.figures.forEach(figure => { figure.at = null; figure.gain = null; });
        state.loading = false;
        load();
    };
    el('lo-day-back').addEventListener('click', () => goToDay(-1));
    el('lo-day-next').addEventListener('click', () => goToDay(1));
    el('lo-day-today').addEventListener('click', () => goToDay(0));
    el('lo-replay')?.addEventListener('click', () => (state.replay ? stopReplay() : startReplay()));
    el('lo-video')?.addEventListener('click', recordReplay);
    el('lo-sound')?.addEventListener('click', toggleSound);

    const layout = document.getElementById('office-layout-workspace');
    const tabs = page.querySelectorAll('[data-office-tab]');

    /** Today's floor, or who sits where: the live office stops asking for news while its tab is not on show. */
    const show = tab => {
        const onLayout = tab === 'layout' && layout !== null;
        root.hidden = onLayout;
        if (layout) layout.hidden = !onLayout;
        tabs.forEach(button => button.setAttribute('aria-pressed', String((button.dataset.officeTab === 'layout') === onLayout)));
        if (onLayout) stop(); else { start(); fit(); }
    };
    const open = () => {
        const asked = window.hrcOfficeTab || (root.hidden ? 'layout' : 'live');
        window.hrcOfficeTab = null;
        show(asked);
    };
    tabs.forEach(button => button.addEventListener('click', () => show(button.dataset.officeTab)));
    document.addEventListener('hrc:viewchange', event => { if (event.detail?.view === 'live-office') open(); else stop(); });
    // When the portal opens straight on this page it may be on show before this script listens.
    if (visible()) open();
    // Opened in a background tab, nothing has started yet: start then, rather than load one still picture.
    document.addEventListener('visibilitychange', () => { if (!document.hidden && visible()) { if (state.timer) load(); else open(); } });
    if (window.ResizeObserver) new ResizeObserver(fit).observe(wrap);
    else window.addEventListener('resize', fit);
})();
