/**
 * The Live office characters: how one is drawn, the choices a person has for their own (Settings, My character), and
 * the look suggested for anyone who has not chosen. Shared by the Live office page and the Settings preview.
 */
window.HrcOfficeSprite = (function () {
    'use strict';

    const hash = text => { let n = 2166136261; for (const ch of String(text)) { n ^= ch.charCodeAt(0); n = Math.imul(n, 16777619); } return n >>> 0; };
    const seeded = seed => () => { seed = (seed + 0x6D2B79F5) | 0; let t = Math.imul(seed ^ (seed >>> 15), 1 | seed); t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t; return ((t ^ (t >>> 14)) >>> 0) / 4294967296; };
    /** Mixes a colour towards another by a share (0 to 1), for a face that flushes red or goes pale. */
    const tint = (colour, towards, share) => '#' + [1, 3, 5].map(i => Math.round(parseInt(colour.slice(i, i + 2), 16) * (1 - share) + parseInt(towards.slice(i, i + 2), 16) * share).toString(16).padStart(2, '0')).join('');

    /**
     * Every choice, by the index or code that is saved. A colour is saved either as the index of one of these swatches
     * or as any '#rrggbb' picked freely; new swatches are only ever added at the end, so a saved index keeps its colour.
     * Labels are for the Settings form.
     */
    const OPTIONS = {
        skin: ['#f3cfae', '#d9a477', '#bf8556', '#9a6338', '#6b4024', '#fbe3cf', '#e8bd96', '#ad7449', '#87512d', '#4f2e1a'],
        skinLabels: ['Light', 'Medium', 'Tan', 'Brown', 'Deep', 'Fair', 'Warm beige', 'Caramel', 'Chestnut', 'Espresso'],
        styles: { S: 'Short', N: 'Shaved', C: 'Curly', L: 'Long', B: 'Top knot', P: 'Ponytail', O: 'Bob', A: 'Afro', K: 'Spiky', M: 'Mohawk', H: 'Hijab', T: 'Turban' },
        hair: ['#1d1626', '#4a2c1a', '#8a5a2b', '#b9b4c4', '#a8321f', '#f2f0ea', '#1f2a5c', '#3f6bff', '#ff6fb1', '#2f9e8f', '#e8c26a', '#d97a4a', '#7a4fd0', '#9fd8ff', '#7ed957', '#c9506b'],
        hairLabels: ['Black', 'Dark brown', 'Brown', 'Grey', 'Red', 'White', 'Navy', 'Blue', 'Pink', 'Teal', 'Blonde', 'Copper', 'Purple', 'Ice blue', 'Lime', 'Rose'],
        top: ['#5b7cfa', '#e9e4d8', '#2f9e8f', '#c9506b', '#f2b84b', '#7a5cc7', '#3c4a6b', '#8fbf6a', '#d9d4e8', '#1f2a44', '#ffffff', '#111111',
            '#ff6b6b', '#ff9f1c', '#ffe066', '#2ec4b6', '#0051ff', '#5429ff', '#f15bb5', '#00bbf9', '#00a35c', '#8b5e3c', '#b5179e', '#0d0141'],
        outfits: ['T-shirt', 'Shirt and tie', 'Smart top', 'Long robe', 'Hoodie', 'Blazer', 'Polo', 'Striped jumper', 'Puffer jacket', 'Hi-vis vest', 'Kurta', 'Sari', 'Football jersey', 'Dungarees', 'Cardigan', 'Superhero cape'],
        pants: ['#5b5470', '#2c3350', '#7a6a55', '#111111', '#3a5a8c', '#e9e4d8', '#8b2c2c', '#4b6b3a', '#c9c5dc', '#d97a4a', '#f15bb5', '#ffffff'],
        pantsLabels: ['Grey', 'Navy', 'Khaki', 'Black', 'Denim', 'Cream', 'Maroon', 'Olive', 'Light grey', 'Rust', 'Pink', 'White'],
        legs: { trousers: 'Trousers', skirt: 'Skirt', shorts: 'Shorts (brave, in this cold)' },
        shoes: ['#1a1330', '#5a3b1c', '#f2f0ea', '#e8302a', '#3f6bff', '#f5c542'],
        shoesLabels: ['Black', 'Brown', 'White trainers', 'Red', 'Blue', 'Gold'],
        beards: { none: 'None', stubble: 'Stubble', moustache: 'Moustache', goatee: 'Goatee', beard: 'Beard' },
        hats: { none: 'None', cap: 'Cap', beanie: 'Beanie', earmuffs: 'Earmuffs', party: 'Party hat', crown: 'Crown' },
        accents: ['#5429ff', '#0051ff', '#00a3a1', '#3f3669', '#c9506b', '#b9791f', '#ff6b6b', '#ffe066', '#2ec4b6', '#f15bb5', '#111111', '#ffffff'],
    };

    /** A saved colour: any '#rrggbb' as it is, or the swatch at that index, or the first swatch. */
    const isHex = value => typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value);
    const colourOf = (list, value, fallback = 0) => isHex(value) ? value.toLowerCase() : list[value] ?? list[fallback];

    /**
     * The look suggested for a person, from a number seeded by their id so it stays the same every day; the hair follows
     * the gender set on the Team page. Nothing about a real person's appearance is known or guessed. Skin tones lean
     * medium to brown, as most of the office is.
     */
    const suggested = person => {
        const random = seeded(hash('person-' + person.id));
        const styles = person.gender === 'female' ? ['L', 'B', 'L', 'C', 'B', 'L', 'C'] : person.gender === 'male' ? ['S', 'N', 'S', 'S', 'N', 'S', 'S'] : ['S', 'C', 'L', 'B', 'N', 'S', 'L'];
        return {
            skin: [1, 2, 2, 2, 3, 3, 3, 4][Math.floor(random() * 8)], style: styles[Math.floor(random() * 7)], hair: Math.floor(random() * 5), outfit: Math.floor(random() * 3),
            top: Math.floor(random() * 10), glasses: random() < 0.25, scarf: random() < 0.42, pants: Math.floor(random() * 2),
            beard: person.gender === 'male' && random() < 0.35 ? 'beard' : 'none', headphones: false,
            legs: 'trousers', shoes: 0, hat: 'none', accent: null, shades: false, lanyard: false, earrings: false,
        };
    };

    /** The office is kept cold, so many wear a scarf, in their department's colour. */
    const departmentColours = ['#5429ff', '#0051ff', '#00a3a1', '#3f3669', '#c9506b', '#b9791f'];
    const departmentColour = department => departmentColours[hash(department || 'none') % departmentColours.length];

    /** A person's character: what they chose in Settings, over the suggested look for anything they left alone. */
    const lookFor = person => {
        const look = { ...suggested(person), ...(person.avatar || {}), cache: {} };
        // The accent (tie, scarf, hat, cape) is the person's own pick, or else their department's colour.
        look.colour = isHex(look.accent) ? look.accent.toLowerCase() : departmentColour(person.department);
        return look;
    };

    /** One character as box-shadow pixels on a 12 x 19 grid. pose: idle, walk, type, mug, sitback, sitside. frame: 0 or 1. */
    const sprite = (look, pose, frame, mood, scale) => {
        const key = [pose, frame, mood, scale].join('|');
        if (look.cache[key]) return look.cache[key];
        const baseSkin = colourOf(OPTIONS.skin, look.skin), hair = colourOf(OPTIONS.hair, look.hair), top = colourOf(OPTIONS.top, look.top);
        // Angry goes red in the face; worried goes pale.
        const skin = mood === 'annoyed' ? tint(baseSkin, '#e8302a', 0.5) : mood === 'worried' ? tint(baseSkin, '#dfe6f2', 0.3) : baseSkin;
        const dark = '#1a1330', pants = colourOf(OPTIONS.pants, look.pants), shoe = colourOf(OPTIONS.shoes, look.shoes), accent = look.colour;
        const outfit = Number(look.outfit) || 0, legs = look.legs || 'trousers', hat = look.hat || 'none';
        const shade = tint(top, '#000000', 0.28), light = tint(top, '#ffffff', 0.55);
        // Back and side views draw the newer hairstyles as their nearest older one, with a mohawk's stripe added.
        const style = look.style, near = { P: 'B', O: 'L', A: 'C', K: 'S', M: 'N' }[look.style] || look.style;
        const grid = {};
        const px = (x, y, c) => { grid[x + ',' + y] = c; };
        const row = (y, a, b, c) => { for (let x = a; x <= b; x++) px(x, y, c); };
        const finish = () => {
            const out = Object.keys(grid).map(k => { const xy = k.split(','); return ((+xy[0] + 1) * scale) + 'px ' + ((+xy[1] + 1) * scale) + 'px 0 0 ' + grid[k]; }).join(',');
            look.cache[key] = out;
            return out;
        };
        /** Shorts and a skirt show the shins: the trouser pixels on the shin rows turn to skin. */
        const clear = (x, y) => { delete grid[x + ',' + y]; };
        const shins = (rows) => Object.keys(grid).forEach(k => { const y = +k.split(',')[1]; if (rows.includes(y) && grid[k] === pants) grid[k] = skin; });
        /** A hat over whatever hair is drawn; the same for every pose, as only its outline shows. */
        const drawHat = (left, right) => {
            if (hat === 'cap') { row(0, left + 1, right - 1, accent); row(1, left, right, accent); row(2, left, right + 2, tint(accent, '#000000', 0.3)); }
            else if (hat === 'beanie') { row(-1, left + 1, right - 1, accent); row(0, left, right, accent); row(1, left, right, accent); row(2, left, right, tint(accent, '#ffffff', 0.35)); px(5, -2, '#ffffff'); px(6, -2, '#ffffff'); }
            else if (hat === 'earmuffs') { row(0, 3, 8, dark); for (let y = 3; y <= 5; y++) { px(0, y, accent); px(1, y, accent); px(10, y, accent); px(11, y, accent); } }
            else if (hat === 'party') { px(5, -3, '#ffe066'); px(6, -3, '#ffe066'); row(-2, 5, 6, accent); row(-1, 4, 7, accent); row(0, 4, 7, accent); row(1, 3, 8, accent); px(5, -1, '#ffe066'); px(6, 1, '#ffffff'); px(4, 1, '#ffe066'); }
            else if (hat === 'crown') { row(0, 3, 8, '#f5c542'); px(3, -1, '#f5c542'); px(5, -1, '#f5c542'); px(6, -1, '#f5c542'); px(8, -1, '#f5c542'); px(5, 0, '#e8302a'); px(6, 0, '#e8302a'); }
        };
        const crown = style === 'N' || style === 'M' ? skin : hair;
        // A hijab or a turban is drawn in the hair colour the person picked for it.
        const wrapped = style === 'H' || style === 'T';
        // Under a turban or a hijab, a beard keeps its own dark colour rather than the cloth's.
        const whiskers = wrapped ? OPTIONS.hair[0] : hair;
        if (pose === 'sitback') {
            // Seated with their back to us: back of the head and shoulders; the chair covers the rest.
            row(1, 3, 8, crown); row(2, 2, 9, crown); for (let y = 3; y <= 5; y++) row(y, 2, 9, crown);
            row(6, 3, 8, style === 'L' || style === 'C' ? hair : skin); row(7, 4, 7, skin); row(8, 5, 6, skin);
            if (near === 'C') { row(0, 2, 9, hair); for (let y = 1; y <= 4; y++) { px(1, y, hair); px(10, y, hair); } }
            if (style === 'A') { row(-1, 2, 9, hair); for (let y = 0; y <= 5; y++) { px(0, y, hair); px(11, y, hair); } }
            if (near === 'L') { for (let y = 2; y <= (style === 'O' ? 7 : 10); y++) { px(1, y, hair); px(10, y, hair); } row(7, 3, 8, hair); }
            if (near === 'B') row(0, 5, 6, hair);
            if (style === 'P') for (let y = 6; y <= 10; y++) row(y, 5, 6, hair);
            if (style === 'M') for (let y = -1; y <= 6; y++) row(y, 5, 6, hair);
            if (style === 'H') { row(0, 3, 8, hair); for (let y = 6; y <= 9; y++) row(y, 2, 9, hair); }
            if (style === 'T') { row(-1, 3, 8, hair); row(0, 2, 9, hair); }
            drawHat(2, 9);
            if (look.headphones) { row(0, 3, 8, dark); px(1, 4, dark); px(10, 4, dark); }
            const back = outfit === 15 ? accent : outfit === 9 ? '#d7ff3a' : top;
            for (let y = 9; y <= 14; y++) row(y, 2, 9, back);
            if (outfit === 9) row(12, 2, 9, '#e8e8f0');
            if (outfit === 7) { row(10, 2, 9, light); row(12, 2, 9, light); row(14, 2, 9, light); }
            if (outfit === 4) { row(9, 3, 8, shade); row(10, 4, 7, shade); }
            if (outfit === 13) { row(9, 3, 3, pants); row(9, 8, 8, pants); for (let y = 11; y <= 14; y++) row(y, 3, 8, pants); }
            if (style === 'H') row(9, 3, 8, hair);
            if (look.scarf) row(8, 3, 8, accent);
            for (let y = 9; y <= 12; y++) { px(1, y, top); px(10, y, top); }
            px(frame ? 1 : 10, 8, top);
            return finish();
        }
        if (pose === 'sitside') {
            // Seated side-on, facing right: profile, arm out to the keyboard, thighs level, feet under the desk.
            for (let y = 3; y <= 6; y++) row(y, 3, 9, skin);
            row(7, 4, 8, skin); row(8, 5, 6, skin); px(10, 5, skin);
            row(1, 3, 8, crown); row(2, 2, 9, crown); px(2, 3, crown); px(3, 3, crown); px(2, 4, crown); px(2, 5, crown);
            if (near === 'C') { row(0, 3, 8, hair); for (let y = 1; y <= 4; y++) px(1, y, hair); }
            if (style === 'A') { row(-1, 2, 9, hair); for (let y = 0; y <= 5; y++) px(0, y, hair); }
            if (near === 'L') { for (let y = 3; y <= (style === 'O' ? 7 : 10); y++) { px(2, y, hair); px(1, y, hair); } px(3, 4, hair); }
            if (near === 'B') { px(1, 2, hair); px(0, 2, hair); px(0, 1, hair); px(1, 1, hair); }
            if (style === 'P') { for (let y = 3; y <= 8; y++) px(1, y, hair); }
            if (style === 'M') { row(-1, 4, 7, hair); row(0, 3, 8, hair); }
            if (style === 'K') { px(3, 0, hair); px(5, 0, hair); px(7, 0, hair); }
            if (style === 'H') { row(0, 3, 8, hair); for (let y = 3; y <= 8; y++) { px(2, y, hair); px(3, y, hair); px(4, y, hair); } row(8, 4, 8, hair); px(9, 2, hair); }
            if (style === 'T') { row(-1, 3, 8, hair); row(0, 2, 9, hair); }
            if (look.beard === 'beard') { row(7, 5, 9, whiskers); px(9, 6, whiskers); px(5, 6, whiskers); }
            if (look.beard === 'goatee') { px(8, 7, whiskers); px(9, 7, whiskers); }
            if (look.beard === 'stubble') { row(7, 5, 9, tint(skin, whiskers, 0.35)); px(5, 6, tint(skin, whiskers, 0.35)); }
            if (look.beard === 'beard' || look.beard === 'moustache' || look.beard === 'goatee') px(9, 5, whiskers);
            drawHat(2, 9);
            if (look.headphones) { row(0, 3, 8, dark); px(5, 3, dark); px(5, 4, dark); px(5, 5, dark); }
            px(8, 4, dark);
            if (look.glasses) { px(7, 4, dark); px(9, 4, dark); px(8, 4, '#bfe3ff'); px(6, 4, dark); }
            if (look.shades) { px(7, 4, '#111111'); px(8, 4, '#111111'); px(9, 4, '#111111'); px(6, 4, dark); }
            if (look.earrings) px(4, 6, '#f5c542');
            if (mood === 'annoyed') { px(7, 3, dark); px(8, 3, dark); px(8, 6, dark); px(9, 6, dark); }
            else if (mood === 'happy') { px(8, 6, '#ffffff'); px(9, 6, '#ffffff'); px(7, 5, '#e2788a'); }
            else if (mood === 'worried') { px(9, 6, dark); px(11, 2, '#39a0ff'); px(11, 3, '#39a0ff'); }
            else px(9, 6, '#8a3b3b');
            for (let y = 9; y <= 14; y++) row(y, 3, 8, outfit === 9 ? '#d7ff3a' : top);
            if (outfit === 9) { row(12, 3, 8, '#e8e8f0'); row(10, 7, 8, top); }
            if (outfit === 7) { row(10, 3, 8, light); row(12, 3, 8, light); row(14, 3, 8, light); }
            if (outfit === 1) { px(8, 9, '#ffffff'); px(8, 10, accent); px(8, 11, accent); }
            if (outfit === 13) for (let y = 11; y <= 14; y++) row(y, 4, 8, pants);
            if (outfit === 15) for (let y = 9; y <= 16; y++) { px(2, y, accent); px(1, y, accent); }
            if (look.lanyard) { px(7, 9, accent); px(8, 10, '#ffffff'); }
            if (look.scarf) { row(8, 4, 8, accent); px(4, 9, accent); px(4, 10, accent); }
            row(11, 7, 10, top); px(11, frame ? 12 : 11, skin);
            row(15, 4, 10, pants); row(16, 4, 10, pants); px(9, 17, pants); px(10, 17, pants); row(18, 9, 11, shoe);
            if (legs === 'shorts') { px(9, 17, skin); px(10, 17, skin); px(10, 16, skin); }
            if (legs === 'skirt') { px(9, 17, skin); px(10, 17, skin); px(3, 15, pants); px(3, 16, pants); }
            // A robe, a sari or a kurta falls over the lap.
            if (outfit === 3 || outfit === 11) { row(15, 4, 10, top); row(16, 4, 10, top); px(9, 17, top); px(10, 17, top); }
            if (outfit === 10) row(15, 4, 10, top);
            if (outfit === 11) { px(4, 9, accent); px(5, 10, accent); px(6, 11, accent); px(7, 12, accent); }
            return finish();
        }
        for (let y = 3; y <= 6; y++) row(y, 2, 9, skin);
        row(7, 3, 8, skin); row(8, 5, 6, skin);
        if (style === 'N' || style === 'M') { row(1, 3, 8, skin); row(2, 2, 9, skin); } else { row(1, 3, 8, hair); row(2, 2, 9, hair); }
        if (style === 'S' || style === 'B' || style === 'P' || style === 'K') { px(2, 3, hair); px(9, 3, hair); }
        if (style === 'P') { px(10, 2, accent); px(10, 3, hair); px(11, 4, hair); px(11, 5, hair); px(11, 6, hair); px(10, 7, hair); }
        if (style === 'O') { row(3, 2, 9, hair); for (let y = 3; y <= 7; y++) { px(1, y, hair); px(2, y, hair); px(9, y, hair); px(10, y, hair); } px(3, 4, skin); }
        if (style === 'A') { row(-1, 3, 8, hair); row(0, 1, 10, hair); row(1, 0, 11, hair); row(2, 0, 11, hair); for (let y = 3; y <= 5; y++) { px(0, y, hair); px(1, y, hair); px(10, y, hair); px(11, y, hair); } }
        if (style === 'K') { [3, 5, 7, 9].forEach(x => px(x, 0, hair)); [2, 4, 6, 8].forEach(x => px(x, 0, hair)); [3, 6, 8].forEach(x => px(x, -1, hair)); }
        if (style === 'M') { for (let y = -2; y <= 2; y++) row(y, 5, 6, hair); }
        if (style === 'C') { row(0, 2, 9, hair); [[1, 1], [2, 1], [9, 1], [10, 1], [1, 2], [10, 2], [1, 3], [10, 3], [2, 3], [9, 3]].forEach(p => px(p[0], p[1], hair)); }
        if (style === 'L') { for (let y = 2; y <= 10; y++) { px(1, y, hair); px(10, y, hair); } px(2, 3, hair); px(9, 3, hair); }
        if (style === 'B') row(0, 5, 6, hair);
        if (style === 'H') {
            row(0, 3, 8, hair); row(1, 2, 9, hair); row(2, 1, 10, hair);
            for (let y = 3; y <= 7; y++) { px(1, y, hair); px(2, y, hair); px(9, y, hair); px(10, y, hair); }
            row(8, 2, 9, hair);
        }
        if (style === 'T') { row(-1, 3, 8, hair); row(0, 2, 9, hair); row(1, 2, 9, hair); row(2, 2, 9, hair); px(5, 0, tint(hair, '#000000', 0.25)); px(6, 1, tint(hair, '#000000', 0.25)); }
        drawHat(2, 9);
        if (look.headphones) { row(wrapped || hat === 'beanie' ? -2 : 0, 3, 8, dark); for (let y = 3; y <= 5; y++) { px(1, y, dark); px(10, y, dark); } }
        if (look.beard === 'stubble') { const stubble = tint(skin, whiskers, 0.35); row(7, 3, 8, stubble); px(3, 6, stubble); px(8, 6, stubble); row(5, 4, 7, stubble); }
        if (look.beard === 'beard') { px(2, 5, whiskers); px(9, 5, whiskers); px(2, 6, whiskers); px(9, 6, whiskers); row(7, 3, 8, whiskers); px(4, 6, whiskers); px(7, 6, whiskers); }
        if (look.beard === 'goatee') { row(7, 5, 6, whiskers); px(4, 6, whiskers); px(7, 6, whiskers); }
        if (look.beard === 'beard' || look.beard === 'moustache' || look.beard === 'goatee') row(5, 4, 7, whiskers);
        if (look.earrings) { px(1, 6, '#f5c542'); px(10, 6, '#f5c542'); }
        px(4, 4, dark); px(7, 4, dark);
        if (look.glasses) { px(3, 4, dark); px(5, 4, dark); px(6, 4, dark); px(8, 4, dark); px(4, 4, '#bfe3ff'); px(7, 4, '#bfe3ff'); }
        if (look.shades) { row(4, 3, 8, '#111111'); px(4, 3, '#111111'); px(7, 3, '#111111'); px(3, 4, '#3a3360'); px(6, 4, '#3a3360'); }
        if (mood === 'annoyed') { px(3, 2, dark); px(4, 3, dark); px(8, 2, dark); px(7, 3, dark); row(6, 4, 7, dark); px(4, 7, dark); px(7, 7, dark); }
        else if (mood === 'happy') { px(3, 5, dark); px(8, 5, dark); row(6, 4, 7, dark); row(7, 5, 6, '#e2788a'); px(2, 5, '#f08a9a'); px(9, 5, '#f08a9a'); }
        else if (mood === 'worried') { px(3, 3, dark); px(8, 3, dark); row(6, 5, 6, dark); px(4, 7, dark); px(7, 7, dark); px(10, 2, '#39a0ff'); px(11, 3, '#39a0ff'); px(11, 4, '#39a0ff'); px(1, 4, '#39a0ff'); }
        else { px(5, 6, '#8a3b3b'); px(6, 6, '#8a3b3b'); }
        // A cape hangs behind the body, so it goes down first.
        if (outfit === 15) { for (let y = 9; y <= 17; y++) { px(0, y, accent); px(11, y, accent); } for (let y = 13; y <= 17; y++) { px(1, y, accent); px(10, y, accent); } }
        for (let y = 9; y <= 14; y++) row(y, 2, 9, top);
        if (outfit === 1) { for (let y = 9; y <= 14; y++) { px(5, y, '#ffffff'); px(6, y, '#ffffff'); } px(5, 10, accent); px(5, 11, accent); px(5, 12, accent); }
        if (outfit === 2) { row(9, 4, 7, '#ffffff'); row(14, 2, 9, dark); }
        if (outfit === 4) { row(8, 2, 9, shade); px(4, 10, '#ffffff'); px(7, 10, '#ffffff'); row(12, 4, 7, shade); row(13, 4, 7, shade); }
        if (outfit === 5) { row(9, 4, 7, '#ffffff'); for (let y = 10; y <= 14; y++) { px(5, y, '#ffffff'); px(6, y, '#ffffff'); } px(4, 10, shade); px(7, 10, shade); px(4, 11, shade); px(7, 11, shade); px(5, 11, accent); px(5, 12, accent); px(4, 13, dark); }
        if (outfit === 6) { px(3, 9, light); px(4, 9, light); px(7, 9, light); px(8, 9, light); px(5, 10, shade); px(5, 11, shade); }
        if (outfit === 7) { row(10, 2, 9, light); row(12, 2, 9, light); row(14, 2, 9, light); }
        if (outfit === 8) { row(8, 3, 8, top); row(10, 2, 9, shade); row(12, 2, 9, shade); for (let y = 9; y <= 14; y++) px(5, y, light); }
        if (outfit === 9) { for (let y = 9; y <= 14; y++) { row(y, 2, 4, '#d7ff3a'); row(y, 7, 9, '#d7ff3a'); } row(12, 2, 4, '#e8e8f0'); row(12, 7, 9, '#e8e8f0'); }
        if (outfit === 10) { row(9, 4, 7, accent); px(5, 10, accent); px(6, 10, accent); row(15, 2, 9, top); row(16, 2, 9, top); }
        if (outfit === 11) { for (let k = 0; k <= 6; k++) { px(9 - k, 9 + k, accent); px(8 - k, 9 + k, accent); } }
        if (outfit === 12) { row(9, 4, 7, accent); for (let y = 9; y <= 14; y++) { px(2, y, accent); px(9, y, accent); } px(5, 11, '#ffffff'); px(6, 11, '#ffffff'); px(6, 12, '#ffffff'); px(5, 13, '#ffffff'); px(6, 13, '#ffffff'); }
        if (outfit === 13) { px(3, 9, pants); px(3, 10, pants); px(8, 9, pants); px(8, 10, pants); for (let y = 11; y <= 14; y++) row(y, 3, 8, pants); px(3, 11, '#f5c542'); px(8, 11, '#f5c542'); }
        if (outfit === 14) { for (let y = 9; y <= 14; y++) { px(5, y, light); px(6, y, light); } px(4, 10, dark); px(4, 12, dark); }
        if (outfit === 15) { px(5, 10, '#f5c542'); px(6, 10, '#f5c542'); px(5, 11, '#f5c542'); px(6, 11, '#f5c542'); }
        if (look.lanyard) { px(3, 9, accent); px(4, 10, accent); px(8, 9, accent); px(7, 10, accent); row(11, 5, 6, '#ffffff'); row(12, 5, 6, '#ffffff'); }
        // The office is kept cold, so a good part of the team wears a scarf, in their department's colour.
        if (look.scarf) { row(8, 3, 8, accent); px(4, 9, accent); px(4, 10, accent); }
        // A polo and a football jersey have short sleeves: the forearms show.
        const shortSleeves = outfit === 6 || outfit === 12;
        for (let y = 9; y <= 12; y++) { const arm = shortSleeves && y >= 11 ? skin : top; px(1, y, arm); px(10, y, arm); }
        const lowerArm = shortSleeves ? skin : top;
        if (pose === 'type') { px(2, 12, lowerArm); px(9, 12, lowerArm); px(3, frame ? 13 : 12, skin); px(8, frame ? 12 : 13, skin); }
        else if (pose === 'mug') { px(1, 13, lowerArm); px(1, 14, skin); px(10, 11, skin); px(10, 9, '#ffffff'); px(11, 9, '#ffffff'); px(10, 10, '#ffffff'); px(11, 10, '#ffffff'); }
        else { px(1, 13, lowerArm); px(10, 13, lowerArm); px(1, 14, skin); px(10, 14, skin); }
        if (pose === 'walk' && frame) {
            // A step: one leg planted and the other lifted; frames 1 and 2 swap them.
            const left = frame === 1;
            for (let y = 15; y <= 17; y++) row(y, left ? 2 : 7, left ? 4 : 9, pants);
            row(18, left ? 1 : 7, left ? 4 : 10, shoe);
            row(15, left ? 7 : 2, left ? 9 : 4, pants); row(16, left ? 7 : 2, left ? 9 : 4, pants);
            row(17, left ? 7 : 1, left ? 10 : 4, shoe);
            if (legs !== 'trousers') shins(legs === 'skirt' ? [16, 17] : [17]);
        } else {
            for (let y = 15; y <= 17; y++) row(y, 3, 8, pants);
            row(18, 2, 5, shoe); row(18, 6, 9, shoe);
            if (legs === 'shorts') { row(17, 3, 4, skin); row(17, 7, 8, skin); clear(5, 17); clear(6, 17); }
        }
        // A skirt flares out over the knees.
        if (legs === 'skirt') { row(15, 2, 9, pants); row(16, 2, 9, pants); if (!(pose === 'walk' && frame)) { row(17, 3, 4, skin); row(17, 7, 8, skin); clear(5, 17); clear(6, 17); } }
        // A long robe (kandura, abaya or dress) or a sari falls to the ankles over the legs.
        if (outfit === 3 || outfit === 11) { for (let y = 15; y <= 17; y++) row(y, 2, 9, top); }
        if (outfit === 11) { px(3, 15, accent); px(2, 16, accent); row(17, 2, 9, accent); }
        if (outfit === 3 && style === 'H') { for (let y = 9; y <= 17; y++) { px(1, y, top); px(10, y, top); } }
        return finish();
    };

    return { OPTIONS, suggested, lookFor, sprite, hash, tint, departmentColour, colourOf, isHex };
}());
