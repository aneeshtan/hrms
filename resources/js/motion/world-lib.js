// The People area's world map engine, bundled into public/assets/js/vendor/world-globe.min.js by
// `npm run build:world`. It draws the Earth from NASA's Blue Marble picture with Natural Earth's borders over it,
// lit by where the sun is this minute, and unrolls the globe into a flat map and back. The page (hr-world.js) owns
// the people: it asks this engine where a longitude and latitude fall on screen and draws its own pins and routes.
import {
    AdditiveBlending, BackSide, BufferAttribute, BufferGeometry, Color, LinearFilter, LinearMipmapLinearFilter,
    LineSegments, Mesh, PerspectiveCamera, PlaneGeometry, Points, Scene, ShaderMaterial, SphereGeometry, TextureLoader,
    Vector3, WebGLRenderer,
} from 'three';

const RAD = Math.PI / 180;
const FOV = 32;
const TAN = Math.tan((FOV / 2) * RAD);
const MAX_LAT = 78 * RAD;

// The surface point of a longitude and latitude while the globe is `flat` of the way to a map (0 globe, 1 map): the
// sphere's radius grows as its angles shrink, so it opens like a sheet of paper let go, around 0°, 0°.
const UNROLL = `
    uniform float uFlat;
    vec3 surfaceNormal(vec2 lonLat) {
        float k = 1.0 - uFlat;
        float a = lonLat.x * k;
        float b = lonLat.y * k;
        return vec3(cos(b) * sin(a), sin(b), cos(b) * cos(a));
    }
    vec3 unroll(vec2 lonLat, float lift) {
        float k = 1.0 - uFlat;
        if (k < 0.0005) { return vec3(lonLat.x, lonLat.y, lift); }
        vec3 n = surfaceNormal(lonLat);
        float r = 1.0 / k;
        return n * (r + lift) - vec3(0.0, 0.0, r - k);
    }
    vec3 sphereNormal(vec2 lonLat) {
        return vec3(cos(lonLat.y) * sin(lonLat.x), sin(lonLat.y), cos(lonLat.y) * cos(lonLat.x));
    }
`;

function unroll(lon, lat, flat, lift, out) {
    const k = 1 - flat;
    if (k < 0.0005) { return out.set(lon, lat, lift); }
    const a = lon * k;
    const b = lat * k;
    const r = 1 / k;
    return out.set(Math.cos(b) * Math.sin(a) * (r + lift), Math.sin(b) * (r + lift), Math.cos(b) * Math.cos(a) * (r + lift) - (r - k));
}

/** Where the sun is overhead at a moment: good to a degree, which is all a picture of day and night needs. */
function subsolar(date) {
    const start = Date.UTC(date.getUTCFullYear(), 0, 0);
    const day = (date.getTime() - start) / 86400000;
    const hours = date.getUTCHours() + date.getUTCMinutes() / 60 + date.getUTCSeconds() / 3600;
    const g = (2 * Math.PI / 365.24) * (day - 81);
    const equationOfTime = 9.87 * Math.sin(2 * g) - 7.53 * Math.cos(g) - 1.5 * Math.sin(g);
    return {
        lat: -23.44 * RAD * Math.cos((2 * Math.PI / 365.24) * (day + 10)),
        lon: (12 - hours - equationOfTime / 60) * 15 * RAD,
    };
}

const ease = (t) => (t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2);
const clamp = (value, low, high) => Math.min(high, Math.max(low, value));
const wrap = (lon) => lon - 2 * Math.PI * Math.round(lon / (2 * Math.PI));

function create(options) {
    const canvas = options.canvas;
    const still = !!options.reducedMotion;
    const renderer = new WebGLRenderer({ canvas, antialias: true, alpha: false, powerPreference: 'high-performance' });
    renderer.setClearColor(options.space ?? 0x05031a, 1);
    const scene = new Scene();
    const camera = new PerspectiveCamera(FOV, 1, 0.01, 60);
    const uniforms = { uFlat: { value: 0 }, uSun: { value: new Vector3(0, 0, 1) }, uPixel: { value: 1 }, uReach: { value: 3 } };
    const loader = new TextureLoader();

    // ── The Earth ─────────────────────────────────────────────────────────────────────────────────────────────────
    const earthMaterial = new ShaderMaterial({
        uniforms: { ...uniforms, uMap: { value: null }, uReady: { value: 0 } },
        vertexShader: `${UNROLL}
            varying vec2 vUv; varying vec3 vSphere; varying vec3 vView; varying vec3 vNormalNow;
            void main() {
                vUv = uv;
                vec2 lonLat = vec2((uv.x - 0.5) * 6.28318530718, (uv.y - 0.5) * 3.14159265359);
                vSphere = sphereNormal(lonLat);
                vNormalNow = surfaceNormal(lonLat);
                vec3 p = unroll(lonLat, 0.0);
                vView = cameraPosition - p;
                gl_Position = projectionMatrix * viewMatrix * vec4(p, 1.0);
            }`,
        fragmentShader: `
            uniform sampler2D uMap; uniform vec3 uSun; uniform float uReady; uniform float uFlat;
            varying vec2 vUv; varying vec3 vSphere; varying vec3 vView; varying vec3 vNormalNow;
            void main() {
                vec3 land = texture2D(uMap, vUv).rgb;
                float light = dot(normalize(vSphere), uSun);
                float day = smoothstep(-0.16, 0.22, light);
                float grey = dot(land, vec3(0.299, 0.587, 0.114));
                vec3 lit = mix(vec3(grey), land, 1.12) * 1.06;
                vec3 night = mix(vec3(grey), land, 0.55) * vec3(0.20, 0.24, 0.42) + vec3(0.012, 0.014, 0.05);
                vec3 colour = mix(night, lit, day);
                // The low sun warms the edge of the day.
                colour += vec3(0.20, 0.09, 0.02) * (1.0 - abs(day * 2.0 - 1.0)) * 0.35;
                // On the globe the limb fades into the air around it.
                float rim = 1.0 - max(dot(normalize(vNormalNow), normalize(vView)), 0.0);
                colour += vec3(0.30, 0.48, 0.95) * pow(rim, 3.2) * 0.55 * (1.0 - uFlat);
                gl_FragColor = vec4(mix(vec3(0.03, 0.02, 0.12), colour, uReady), 1.0);
            }`,
    });
    const earth = new Mesh(new PlaneGeometry(1, 1, 360, 180), earthMaterial);
    earth.frustumCulled = false;
    scene.add(earth);

    const applyTexture = (texture) => {
        texture.minFilter = LinearMipmapLinearFilter;
        texture.magFilter = LinearFilter;
        texture.anisotropy = Math.min(8, renderer.capabilities.getMaxAnisotropy());
        const previous = earthMaterial.uniforms.uMap.value;
        earthMaterial.uniforms.uMap.value = texture;
        earthMaterial.uniforms.uReady.value = 1;
        if (previous) { previous.dispose(); }
        dirty = true;
    };
    loader.load(options.textures.low, (texture) => {
        applyTexture(texture);
        if (options.onReady) { options.onReady(); }
        // The sharp picture is 5400 pixels wide: only for a graphics card that takes it whole.
        if (options.textures.high && renderer.capabilities.maxTextureSize >= 8192) {
            loader.load(options.textures.high, applyTexture);
        }
    }, undefined, () => { if (options.onError) { options.onError(); } });

    // ── The air around the globe ──────────────────────────────────────────────────────────────────────────────────
    const air = new Mesh(new SphereGeometry(1.14, 96, 48), new ShaderMaterial({
        uniforms,
        transparent: true, depthWrite: false, side: BackSide, blending: AdditiveBlending,
        vertexShader: `
            varying vec3 vNormal; varying vec3 vView;
            void main() { vNormal = normal; vView = cameraPosition - position; gl_Position = projectionMatrix * viewMatrix * vec4(position, 1.0); }`,
        fragmentShader: `
            uniform float uFlat; uniform vec3 uSun; varying vec3 vNormal; varying vec3 vView;
            void main() {
                float edge = pow(clamp(dot(normalize(vNormal), -normalize(vView)) * 2.3, 0.0, 1.0), 2.4);
                float sunward = 0.45 + 0.55 * smoothstep(-0.5, 0.6, dot(normalize(vNormal), uSun));
                gl_FragColor = vec4(vec3(0.26, 0.46, 1.0) * edge * sunward * (1.0 - smoothstep(0.0, 0.35, uFlat)), 1.0);
            }`,
    }));
    scene.add(air);

    // ── Borders and coasts ────────────────────────────────────────────────────────────────────────────────────────
    const lineMaterial = new ShaderMaterial({
        uniforms: { ...uniforms, uColour: { value: new Color(0xffffff) }, uAlpha: { value: 0.58 } },
        transparent: true, depthWrite: false,
        vertexShader: `${UNROLL}
            attribute vec2 lonLat; varying float vFacing;
            void main() {
                vec3 p = unroll(lonLat, 0.0012);
                vFacing = mix(dot(surfaceNormal(lonLat), normalize(cameraPosition - p)), 1.0, uFlat);
                gl_Position = projectionMatrix * viewMatrix * vec4(p, 1.0);
            }`,
        fragmentShader: `
            uniform vec3 uColour; uniform float uAlpha; varying float vFacing;
            void main() { gl_FragColor = vec4(uColour, uAlpha * smoothstep(0.0, 0.25, vFacing)); }`,
    });
    if (options.bordersUrl) {
        fetch(options.bordersUrl, { credentials: 'same-origin' }).then((response) => response.json()).then((topology) => {
            const [sx, sy] = topology.transform.scale;
            const [tx, ty] = topology.transform.translate;
            let count = 0;
            topology.arcs.forEach((arc) => { count += (arc.length - 1) * 2; });
            const lonLat = new Float32Array(count * 2);
            let at = 0;
            topology.arcs.forEach((arc) => {
                let x = 0; let y = 0; let lastLon = 0; let lastLat = 0;
                arc.forEach((step, index) => {
                    x += step[0]; y += step[1];
                    const lon = (x * sx + tx) * RAD; const lat = (y * sy + ty) * RAD;
                    // A step across the date line would be drawn right across the flat map: left out.
                    if (index > 0 && Math.abs(lon - lastLon) < 1.5) { lonLat[at++] = lastLon; lonLat[at++] = lastLat; lonLat[at++] = lon; lonLat[at++] = lat; }
                    lastLon = lon; lastLat = lat;
                });
            });
            const geometry = new BufferGeometry();
            geometry.setAttribute('lonLat', new BufferAttribute(lonLat, 2));
            geometry.setAttribute('position', new BufferAttribute(new Float32Array(count * 3), 3));
            geometry.setDrawRange(0, at / 2);
            const lines = new LineSegments(geometry, lineMaterial);
            lines.frustumCulled = false;
            scene.add(lines);
            dirty = true;
        }).catch((error) => { console.warn('World map layer not drawn', error); });
    }

    // ── City lights on the night side ─────────────────────────────────────────────────────────────────────────────
    if (options.lightsUrl) {
        fetch(options.lightsUrl, { credentials: 'same-origin' }).then((response) => response.json()).then((flat) => {
            const count = flat.length / 3;
            const lonLat = new Float32Array(count * 2);
            const weight = new Float32Array(count);
            for (let i = 0; i < count; i++) {
                lonLat[i * 2] = flat[i * 3] * RAD; lonLat[i * 2 + 1] = flat[i * 3 + 1] * RAD; weight[i] = flat[i * 3 + 2];
            }
            const geometry = new BufferGeometry();
            geometry.setAttribute('lonLat', new BufferAttribute(lonLat, 2));
            geometry.setAttribute('weight', new BufferAttribute(weight, 1));
            geometry.setAttribute('position', new BufferAttribute(new Float32Array(count * 3), 3));
            const lights = new Points(geometry, new ShaderMaterial({
                uniforms,
                transparent: true, depthWrite: false, blending: AdditiveBlending,
                vertexShader: `${UNROLL}
                    uniform vec3 uSun; uniform float uPixel; uniform float uReach;
                    attribute vec2 lonLat; attribute float weight; varying float vGlow;
                    void main() {
                        vec3 p = unroll(lonLat, 0.002);
                        float facing = mix(dot(surfaceNormal(lonLat), normalize(cameraPosition - p)), 1.0, uFlat);
                        float dark = 1.0 - smoothstep(-0.2, 0.05, dot(sphereNormal(lonLat), uSun));
                        vGlow = dark * smoothstep(0.0, 0.3, facing) * (0.35 + weight * 0.07);
                        gl_PointSize = uPixel * (1.6 + weight * 0.42) * clamp(2.2 / uReach, 0.8, 3.2);
                        gl_Position = projectionMatrix * viewMatrix * vec4(p, 1.0);
                    }`,
                fragmentShader: `
                    varying float vGlow;
                    void main() {
                        float d = length(gl_PointCoord - 0.5) * 2.0;
                        gl_FragColor = vec4(vec3(1.0, 0.80, 0.52) * vGlow * pow(max(1.0 - d, 0.0), 1.6), 1.0);
                    }`,
            }));
            lights.frustumCulled = false;
            scene.add(lights);
            dirty = true;
        }).catch((error) => { console.warn('World map layer not drawn', error); });
    }

    // ── The view: one longitude, latitude and zoom for the globe and the map alike ───────────────────────────────
    const view = { lon: (options.start?.lon ?? 45) * RAD, lat: (options.start?.lat ?? 18) * RAD, zoom: options.start?.zoom ?? 0.12 };
    let flat = 0;
    let flatGoal = 0;
    let width = 1;
    let height = 1;
    let dirty = true;
    let flight = null;
    let spin = { on: !still, idleSince: performance.now() };
    const drift = { lon: 0, lat: 0 };
    const position = new Vector3();
    const target = new Vector3();
    const scratch = new Vector3();
    const normal = new Vector3();
    const listeners = [];

    const fit = () => Math.max((Math.PI / 2) / TAN, Math.PI / (TAN * (width / height))) * 1.02;
    // Far enough at zoom 0 for the whole globe to sit inside the stage's short side.
    const farthest = () => Math.max(3.1, 1.2 / (TAN * Math.min(1, width / height)) - 1);
    const globeReach = (zoom) => farthest() * Math.pow(0.155 / farthest(), zoom);
    const flatReach = (zoom) => fit() * Math.pow(0.16 / fit(), zoom);
    const reach = () => globeReach(view.zoom) * (1 - flat) + flatReach(view.zoom) * flat;

    const settle = () => {
        view.zoom = clamp(view.zoom, 0, 1);
        if (flatGoal === 1) {
            const halfHeight = flatReach(view.zoom) * TAN;
            const halfWidth = halfHeight * (width / height);
            view.lat = clamp(view.lat, -Math.max(0, Math.PI / 2 - halfHeight), Math.max(0, Math.PI / 2 - halfHeight));
            view.lon = clamp(view.lon, -Math.max(0, Math.PI - halfWidth), Math.max(0, Math.PI - halfWidth));
        } else {
            view.lat = clamp(view.lat, -MAX_LAT, MAX_LAT);
        }
    };

    const place = () => {
        const globe = 1 + globeReach(view.zoom);
        const cosLat = Math.cos(view.lat);
        position.set(cosLat * Math.sin(view.lon) * globe, Math.sin(view.lat) * globe, cosLat * Math.cos(view.lon) * globe);
        scratch.set(wrap(view.lon), view.lat, flatReach(view.zoom));
        position.lerp(scratch, flat);
        target.set(0, 0, 0).lerp(scratch.set(wrap(view.lon), view.lat, 0), flat);
        camera.position.copy(position);
        camera.up.set(0, 1, 0);
        camera.lookAt(target);
        camera.updateMatrixWorld();
        camera.updateProjectionMatrix();
        uniforms.uFlat.value = flat;
        uniforms.uReach.value = reach();
        air.visible = flat < 0.35;
    };

    const resize = () => {
        const box = canvas.getBoundingClientRect();
        width = Math.max(1, Math.round(box.width));
        height = Math.max(1, Math.round(box.height));
        const ratio = Math.min(window.devicePixelRatio || 1, 2);
        renderer.setPixelRatio(ratio);
        renderer.setSize(width, height, false);
        uniforms.uPixel.value = ratio;
        camera.aspect = width / height;
        settle();
        dirty = true;
    };

    /** Where a place falls on the canvas, in CSS pixels, and whether it is on the side facing the viewer. */
    const project = (lonDeg, latDeg, lift = 0) => {
        const lon = lonDeg * RAD;
        const lat = latDeg * RAD;
        unroll(lon, lat, flat, lift, scratch);
        const k = 1 - flat;
        normal.set(Math.cos(lat * k) * Math.sin(lon * k), Math.sin(lat * k), Math.cos(lat * k) * Math.cos(lon * k));
        const facing = normal.dot(position.clone().sub(scratch).normalize());
        scratch.project(camera);
        return {
            x: (scratch.x + 1) / 2 * width,
            y: (1 - scratch.y) / 2 * height,
            front: scratch.z < 1 && (flat > 0.6 || facing > 0.02 - lift * 2),
            facing: flat > 0.6 ? 1 : facing,
        };
    };

    const touched = () => { spin.idleSince = performance.now(); };

    const flyTo = (to, seconds = 1.4) => {
        const goal = { lon: (to.lon ?? view.lon / RAD) * RAD, lat: (to.lat ?? view.lat / RAD) * RAD, zoom: to.zoom ?? view.zoom };
        const from = { ...view };
        let deltaLon = goal.lon - from.lon;
        if (flatGoal === 0) { deltaLon = wrap(deltaLon); } else { from.lon = wrap(from.lon); deltaLon = wrap(goal.lon) - from.lon; }
        const far = Math.min(1, Math.hypot(deltaLon, goal.lat - from.lat) / 2.2);
        drift.lon = 0; drift.lat = 0;
        if (still || seconds === 0) {
            view.lon = from.lon + deltaLon; view.lat = goal.lat; view.zoom = goal.zoom;
            settle(); dirty = true;
            return;
        }
        flight = { from, deltaLon, goal, far, start: performance.now(), length: seconds * 1000 * (0.7 + far * 0.6) };
        touched();
    };

    const setFlat = (on) => {
        flatGoal = on ? 1 : 0;
        if (on) { view.lon = wrap(view.lon); }
        if (still) { flat = flatGoal; }
        settle();
        dirty = true;
        touched();
    };

    const zoomBy = (amount, around) => {
        flight = null;
        const before = around ? unproject(around.x, around.y) : null;
        view.zoom = clamp(view.zoom + amount, 0, 1);
        if (before && flatGoal === 1) {
            // Keep the place under the pointer where it is while the map grows.
            const half = flatReach(view.zoom) * TAN;
            view.lon = before.lon - ((around.x / width) * 2 - 1) * half * (width / height);
            view.lat = before.lat + ((around.y / height) * 2 - 1) * half;
        }
        settle();
        dirty = true;
        touched();
    };

    const unproject = (x, y) => {
        const half = flatReach(view.zoom) * TAN;
        return { lon: view.lon + ((x / width) * 2 - 1) * half * (width / height), lat: view.lat - ((y / height) * 2 - 1) * half };
    };

    // ── Dragging, the wheel, pinching and the keyboard ────────────────────────────────────────────────────────────
    const pointers = new Map();
    let pinch = 0;
    let moved = 0;
    const perPixel = () => (2 * TAN * (flatGoal === 1 ? flatReach(view.zoom) : Math.min(globeReach(view.zoom), 1.6) * 0.92)) / height;

    const onDown = (event) => {
        canvas.setPointerCapture(event.pointerId);
        pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        flight = null; drift.lon = 0; drift.lat = 0; moved = 0;
        if (pointers.size === 2) { const [a, b] = [...pointers.values()]; pinch = Math.hypot(a.x - b.x, a.y - b.y); }
        touched();
    };
    const onMove = (event) => {
        const last = pointers.get(event.pointerId);
        if (!last) { return; }
        const dx = event.clientX - last.x;
        const dy = event.clientY - last.y;
        last.x = event.clientX; last.y = event.clientY;
        if (pointers.size === 2) {
            const [a, b] = [...pointers.values()];
            const span = Math.hypot(a.x - b.x, a.y - b.y);
            if (pinch > 0) { zoomBy((span - pinch) / 420); }
            pinch = span;
            return;
        }
        const scale = perPixel();
        drift.lon = -dx * scale; drift.lat = dy * scale;
        view.lon += drift.lon; view.lat += drift.lat;
        moved += Math.abs(dx) + Math.abs(dy);
        settle(); dirty = true; touched();
        if (moved > 4) { canvas.classList.add('is-dragging'); }
    };
    const onUp = (event) => {
        pointers.delete(event.pointerId);
        pinch = 0;
        canvas.classList.remove('is-dragging');
        if (still) { drift.lon = 0; drift.lat = 0; }
        touched();
    };
    const onWheel = (event) => {
        event.preventDefault();
        const box = canvas.getBoundingClientRect();
        zoomBy(-event.deltaY * (event.ctrlKey ? 0.006 : 0.0011), { x: event.clientX - box.left, y: event.clientY - box.top });
    };
    const onDouble = (event) => {
        const box = canvas.getBoundingClientRect();
        const x = event.clientX - box.left; const y = event.clientY - box.top;
        if (flatGoal === 1) {
            const spot = unproject(x, y);
            flyTo({ lon: spot.lon / RAD, lat: spot.lat / RAD, zoom: clamp(view.zoom + 0.18, 0, 1) }, 0.7);
        } else {
            flyTo({ zoom: clamp(view.zoom + 0.18, 0, 1) }, 0.7);
        }
    };
    const onKey = (event) => {
        const step = perPixel() * 60;
        const moves = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, step], ArrowDown: [0, -step] };
        if (moves[event.key]) {
            flight = null; view.lon += moves[event.key][0]; view.lat += moves[event.key][1];
        } else if (event.key === '+' || event.key === '=') {
            view.zoom += 0.08;
        } else if (event.key === '-' || event.key === '_') {
            view.zoom -= 0.08;
        } else {
            return;
        }
        event.preventDefault();
        settle(); dirty = true; touched();
    };
    canvas.addEventListener('pointerdown', onDown);
    canvas.addEventListener('pointermove', onMove);
    canvas.addEventListener('pointerup', onUp);
    canvas.addEventListener('pointercancel', onUp);
    canvas.addEventListener('wheel', onWheel, { passive: false });
    canvas.addEventListener('dblclick', onDouble);
    canvas.addEventListener('keydown', onKey);

    // ── The loop ──────────────────────────────────────────────────────────────────────────────────────────────────
    let frame = 0;
    let lastSun = 0;
    let last = performance.now();
    let stopped = false;

    const setSun = (now) => {
        const sun = subsolar(new Date(now));
        uniforms.uSun.value.set(Math.cos(sun.lat) * Math.sin(sun.lon), Math.sin(sun.lat), Math.cos(sun.lat) * Math.cos(sun.lon));
    };
    setSun(options.now ? options.now() : Date.now());

    const tick = (now) => {
        if (stopped) { return; }
        frame = requestAnimationFrame(tick);
        const elapsed = Math.min(64, now - last);
        last = now;
        let moving = dirty;

        if (now - lastSun > 20000) { setSun(options.now ? options.now() : Date.now()); lastSun = now; moving = true; }

        if (flat !== flatGoal) {
            const stepSize = elapsed / 900;
            flat = flatGoal > flat ? Math.min(1, flat + stepSize) : Math.max(0, flat - stepSize);
            moving = true;
        }

        if (flight) {
            const t = clamp((now - flight.start) / flight.length, 0, 1);
            const e = ease(t);
            view.lon = flight.from.lon + flight.deltaLon * e;
            view.lat = flight.from.lat + (flight.goal.lat - flight.from.lat) * e;
            // A long hop climbs first, like the flight it stands for.
            view.zoom = flight.from.zoom + (flight.goal.zoom - flight.from.zoom) * e - Math.sin(Math.PI * t) * flight.far * 0.2 * Math.max(flight.from.zoom, flight.goal.zoom);
            if (t === 1) { flight = null; }
            settle();
            moving = true;
        } else if (pointers.size === 0 && (Math.abs(drift.lon) > 0.00002 || Math.abs(drift.lat) > 0.00002)) {
            view.lon += drift.lon; view.lat += drift.lat;
            drift.lon *= 0.92; drift.lat *= 0.92;
            settle();
            moving = true;
        } else if (spin.on && flatGoal === 0 && view.zoom < 0.14 && pointers.size === 0 && now - spin.idleSince > 5000) {
            // Only the whole Earth turns by itself: a view someone closed in on stays where they left it.
            view.lon += (elapsed / 1000) * 0.03;
            moving = true;
        }

        const eased = ease(flat);
        const shown = uniforms.uFlat.value;
        if (moving || shown !== eased) {
            const keep = flat;
            flat = eased;
            place();
            renderer.render(scene, camera);
            listeners.forEach((listener) => listener(now));
            flat = keep;
            dirty = false;
        } else {
            listeners.forEach((listener) => listener(now, true));
        }
    };

    const start = () => { if (!stopped && !frame) { last = performance.now(); frame = requestAnimationFrame(tick); } };
    const pause = () => { cancelAnimationFrame(frame); frame = 0; };
    const onVisibility = () => (document.hidden ? pause() : start());
    document.addEventListener('visibilitychange', onVisibility);
    const observer = new ResizeObserver(resize);
    observer.observe(canvas);
    resize();
    place();
    start();

    return {
        project,
        flyTo,
        setFlat,
        zoomBy: (amount) => { flyTo({ zoom: clamp(view.zoom + amount, 0, 1) }, 0.45); },
        isFlat: () => flatGoal === 1,
        isMorphing: () => flat !== flatGoal,
        view: () => ({ lon: wrap(view.lon) / RAD, lat: view.lat / RAD, zoom: view.zoom }),
        size: () => ({ width, height }),
        onFrame: (listener) => { listeners.push(listener); },
        setSpin: (on) => { spin.on = on && !still; touched(); },
        touched,
        wasDragged: () => moved > 4,
        /** The picture as it stands, drawn again at the asked width for a download. */
        snapshot: (pixelWidth) => {
            const ratio = pixelWidth / width;
            renderer.setPixelRatio(ratio);
            renderer.setSize(width, height, false);
            const keep = flat;
            flat = ease(flat);
            place();
            renderer.render(scene, camera);
            const copy = document.createElement('canvas');
            copy.width = canvas.width; copy.height = canvas.height;
            copy.getContext('2d').drawImage(canvas, 0, 0);
            flat = keep;
            resize();
            place();
            renderer.render(scene, camera);
            return copy;
        },
        destroy: () => {
            stopped = true;
            pause();
            observer.disconnect();
            document.removeEventListener('visibilitychange', onVisibility);
            renderer.dispose();
        },
    };
}

window.HrWorldGlobe = { create, supported: () => { try { return !!document.createElement('canvas').getContext('webgl2'); } catch (error) { return false; } } };
