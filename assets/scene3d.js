// เมือง 3 มิติหน้าเข้าสู่ระบบ: เครนก่อตึก นั่งร้าน คนงาน รถ เวลากลางวันกลางคืน และกล้องบินเข้าประตูเมื่อล็อกอินสำเร็จ
// ทดลองดูเวลาอื่นได้ที่ login.php?time=7 (0-24)
import * as THREE from './vendor/three.module.min.js';

const { PI, sin, cos, min, max, floor, random, abs } = Math;
const clamp = (v, a = 0, b = 1) => min(max(v, a), b);
const lerp = (a, b, k) => a + (b - a) * k;
const smooth = (a, b, v) => { const k = clamp((v - a) / (b - a)); return k * k * (3 - 2 * k); };
const back = k => 1 + 2.7 * (k - 1) ** 3 + 1.7 * (k - 1) ** 2; // เด้งเล็กน้อยตอนจบ
const rand = (a, b) => a + random() * (b - a);
const pick = list => list[floor(random() * list.length)];

/* ---------- ท้องฟ้าตามเวลา ---------- */
// [ชั่วโมง, ฟ้าบน, ฟ้าล่าง, สีแสง, ความแรงแสง, แสงรอบข้าง, ความมืด 0-1]
const SKY = [
    [0, '#120a33', '#3a2372', '#9fb0ff', 0.7, 0.95, 1],
    [5, '#1d1450', '#5b3a94', '#b9a8ff', 0.7, 1, 0.9],
    [6.5, '#4a3aa8', '#ffb199', '#ffc199', 2, 1.5, 0.25],
    [9, '#3f55c8', '#b9d4ff', '#fff1dc', 2.9, 1.9, 0],
    [15, '#3f55c8', '#bcd6ff', '#fff1dc', 2.9, 1.9, 0],
    [17.5, '#4a2f9e', '#f58fb8', '#ffb08a', 2.2, 1.5, 0.25],
    [19, '#2e0a66', '#c2419a', '#d9a0ff', 1, 1.15, 0.8],
    [21, '#150b3d', '#4b2a8a', '#9fb0ff', 0.75, 1, 1],
    [24, '#120a33', '#3a2372', '#9fb0ff', 0.7, 0.95, 1]
];

function skyAt(hour) {
    const i = SKY.findIndex(s => s[0] > hour), a = SKY[i - 1], b = SKY[i], k = (hour - a[0]) / (b[0] - a[0]);
    const mix = n => new THREE.Color(a[n]).lerp(new THREE.Color(b[n]), k);
    return { top: mix(1), bottom: mix(2), light: mix(3), sun: lerp(a[4], b[4], k), ambient: lerp(a[5], b[5], k), night: lerp(a[6], b[6], k) };
}

export function start(art, { skipBuild }) {
    const forced = new URLSearchParams(location.search).get('time');
    const hourNow = () => {
        if (forced && !isNaN(forced)) return clamp(Number(forced), 0, 23.99);
        const now = new Date();
        return now.getHours() + now.getMinutes() / 60;
    };

    /* ---------- ชั้นภาพ: ฟ้า > ดาว > ดวงอาทิตย์/จันทร์ > เมือง ---------- */
    const stage = document.createElement('div');
    stage.className = 'city';
    stage.setAttribute('aria-hidden', 'true');
    stage.innerHTML = '<canvas class="city-stars"></canvas><div class="city-sun"></div><div class="city-moon"></div>';
    const [stars, sunDisc, moonDisc] = stage.children;
    const renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
    renderer.shadowMap.enabled = true;
    renderer.shadowMap.type = THREE.PCFSoftShadowMap;
    renderer.domElement.className = 'city-view';
    stage.append(renderer.domElement);

    const scene = new THREE.Scene();
    const camera = new THREE.PerspectiveCamera(22, 1, 1, 400);
    const sun = new THREE.DirectionalLight('#fff', 3);
    sun.castShadow = true;
    sun.shadow.mapSize.set(2048, 2048);
    Object.assign(sun.shadow.camera, { left: -34, right: 34, top: 34, bottom: -34, near: 1, far: 120 });
    sun.shadow.bias = -0.0006;
    sun.shadow.normalBias = 0.04;
    const ambient = new THREE.HemisphereLight('#ffffff', '#8f7bc4', 1.5);
    scene.add(sun, ambient);

    /* ---------- เครื่องมือสร้างของ ---------- */
    const unit = new THREE.BoxGeometry(1, 1, 1), materials = {};
    const paint = color => materials[color] ??= new THREE.MeshLambertMaterial({ color });
    function add(geometry, material, x, y, z, parent = scene) {
        const mesh = new THREE.Mesh(geometry, material);
        mesh.position.set(x, y, z);
        mesh.castShadow = mesh.receiveShadow = true;
        parent.add(mesh);
        return mesh;
    }
    // กล่อง: y คือฐานของกล่อง
    function box(w, h, d, color, x, y, z, parent) {
        const mesh = add(unit, paint(color), x, y + h / 2, z, parent);
        mesh.scale.set(w, h, d);
        return mesh;
    }
    function group(x, y, z, parent = scene) {
        const g = new THREE.Group();
        g.position.set(x, y, z);
        parent.add(g);
        return g;
    }
    const glowTexture = (() => {
        const c = document.createElement('canvas');
        c.width = c.height = 64;
        const pen = c.getContext('2d'), g = pen.createRadialGradient(32, 32, 0, 32, 32, 32);
        g.addColorStop(0, 'rgba(255,236,180,1)');
        g.addColorStop(1, 'rgba(255,200,120,0)');
        pen.fillStyle = g;
        pen.fillRect(0, 0, 64, 64);
        return new THREE.CanvasTexture(c);
    })();
    const glowPaint = () => new THREE.MeshBasicMaterial({ map: glowTexture, transparent: true, blending: THREE.AdditiveBlending, depthWrite: false });
    const lampGlow = glowPaint(), beamGlow = glowPaint();
    const flat = new THREE.PlaneGeometry(1, 1).rotateX(-PI / 2);
    function glow(material, w, d, x, y, z, parent) {
        const mesh = add(flat, material, x, y, z, parent);
        mesh.scale.set(w, 1, d);
        mesh.castShadow = mesh.receiveShadow = false;
        return mesh;
    }
    function sign(text, w, h, background, x, y, z, parent) {
        const c = document.createElement('canvas');
        c.width = 512;
        c.height = Math.round(512 * h / w);
        const texture = new THREE.CanvasTexture(c);
        texture.colorSpace = THREE.SRGBColorSpace;
        const draw = () => {
            const pen = c.getContext('2d');
            pen.fillStyle = background;
            pen.fillRect(0, 0, c.width, c.height);
            pen.fillStyle = '#fff';
            pen.font = `600 ${c.height * 0.62}px Kanit, sans-serif`;
            pen.textAlign = 'center';
            pen.textBaseline = 'middle';
            pen.fillText(text, c.width / 2, c.height * 0.54);
            texture.needsUpdate = true;
        };
        draw();
        document.fonts?.load('600 40px Kanit', text).then(draw).catch(() => {});
        add(unit, new THREE.MeshBasicMaterial({ map: texture }), x, y, z, parent).scale.set(w, h, 0.18);
    }

    /* ---------- พื้นและถนน ---------- */
    const ROAD_Z = 8, ROAD_X = 11, HALF = 24;
    box(48, 2, 48, '#7cc4a4', 0, -2, 0);
    box(47, 2.4, 47, '#7a5aa8', 0, -4.4, 0);
    box(44, 1.6, 44, '#5a3f8a', 0, -6, 0);
    box(48, 0.06, 7, '#d9cdec', 0, 0, ROAD_Z);
    box(7, 0.065, 48, '#d9cdec', ROAD_X, 0, 0);
    box(48, 0.08, 5, '#3d3456', 0, 0, ROAD_Z);
    box(5, 0.085, 48, '#3d3456', ROAD_X, 0, 0);
    for (let at = -23; at < 24; at += 2.4) {
        if (abs(at - ROAD_X) > 4.4) box(1.2, 0.02, 0.14, '#f3ecff', at, 0.08, ROAD_Z);
        if (abs(at - ROAD_Z) > 4.4) box(0.14, 0.02, 1.2, '#f3ecff', ROAD_X, 0.085, at);
    }
    for (let i = -2; i <= 2; i++) { // ทางม้าลาย
        box(1.1, 0.02, 0.45, '#f3ecff', ROAD_X - 3.4, 0.08, ROAD_Z + i * 0.95);
        box(0.45, 0.02, 1.1, '#f3ecff', ROAD_X + i * 0.95, 0.085, ROAD_Z - 3.4);
    }
    box(3, 0.07, 3, '#d9cdec', 0, 0, 4);

    /* ---------- หน้าต่างทั้งเมือง ---------- */
    const rooms = [];
    const addRoom = (x, y, z, turn, floorNo = -1) => rooms.push({
        x, y, z, turn, floorNo, on: false, glow: 0, size: floorNo < 0 ? 1 : 0,
        color: new THREE.Color(pick(['#ffdf8a', '#ffd166', '#ffe9ad', '#ffc4e1']))
    });

    /* ---------- ตึกสาขาอื่น ---------- */
    function branch(x, z, w, d, floors, color, trim, name) {
        const g = group(x, 0, z), h = floors * 1.9 + 0.6;
        box(w, h, d, color, 0, 0, 0, g);
        box(w + 0.5, 0.4, d + 0.5, trim, 0, h, 0, g);
        box(w + 0.16, 0.16, d + 0.16, trim, 0, 2.2, 0, g);
        box(1.5, 1.2, 1.3, trim, -w / 4, h + 0.4, -d / 5, g);
        box(1.4, 1.7, 0.2, '#ffe7a8', 0, 0, d / 2, g);
        sign(name, 3.8, 1.1, '#7c3aed', 0, h + 1, d / 2 - 0.3, g);
        const across = floor(w / 1.7), deep = floor(d / 1.7);
        for (let f = 0; f < floors; f++) {
            const y = f * 1.9 + 1.5;
            for (let i = 0; i < across; i++) {
                const at = (i - (across - 1) / 2) * 1.6;
                if (f > 0 || abs(at) > 1.3) addRoom(x + at, y, z + d / 2, 0);
                addRoom(x + at, y, z - d / 2, 0);
            }
            for (let i = 0; i < deep; i++) for (const side of [-1, 1]) addRoom(x + side * w / 2, y, z + (i - (deep - 1) / 2) * 1.6, PI / 2);
        }
    }
    branch(-17, -6, 7, 8, 5, '#f0a3c8', '#fff0f8', 'สาขา 2');
    branch(-5, -17.5, 9, 6, 7, '#8f9cf0', '#eef0ff', 'สาขา 3');
    branch(18.8, -5, 6.5, 8, 4, '#f7c98b', '#fff6e6', 'สาขา 4');
    branch(19, -17.5, 6.5, 6, 6, '#b79af2', '#f5efff', 'สาขา 5');
    branch(-16.5, 17, 8, 6.5, 2, '#9ad7d2', '#effffd', 'สาขา 6');

    /* ---------- หอพักหลัก ก่อด้วยอิฐ ---------- */
    const W = 9, D = 7, FLOORS = 8, FLOOR_H = 2, ROW_H = 0.5, TOP = FLOORS * FLOOR_H;
    const STEP = 1.15, FIRST = 0.3; // STEP คือวินาทีต่อชั้น
    const DOOR = 1.25; // ครึ่งความกว้างประตู
    const releaseAt = f => FIRST + (f + 0.6) * STEP; // เวลาที่เครนปล่อยอิฐของแต่ละชั้น
    const DONE = releaseAt(FLOORS - 1) + STEP;
    const tower = group(0, 0, 0);

    const bricks = [];
    function layRow(row, shifted, fromX, fromZ, toX, toZ, alongX) {
        const a = alongX ? fromX : fromZ, b = alongX ? toX : toZ, f = floor(row * ROW_H / FLOOR_H);
        for (let left = a - (shifted ? 0.5 : 0); left < b; left++) {
            const s = max(left, a), e = min(left + 1, b), mid = (s + e) / 2;
            if (e - s < 0.1) continue;
            bricks.push({
                x: alongX ? mid : fromX, y: row * ROW_H + ROW_H / 2, z: alongX ? fromZ : mid,
                length: e - s - 0.05, turn: alongX ? 0 : PI / 2, fromY: f * FLOOR_H + 4.2,
                at: releaseAt(f) + (row * ROW_H % FLOOR_H) / FLOOR_H * STEP * 0.55 + rand(0, 0.18),
                dx: rand(-0.9, 0.9), dz: rand(-0.9, 0.9), spin: rand(-3, 3), settled: false
            });
        }
    }
    for (let row = 0; row < TOP / ROW_H; row++) {
        const z = D / 2 - 0.25, x = W / 2 - 0.25, odd = row % 2 === 1;
        if (row < 6) { // เว้นช่องประตู
            layRow(row, odd, -W / 2, z, -DOOR, z, true);
            layRow(row, odd, DOOR, z, W / 2, z, true);
        } else {
            layRow(row, odd, -W / 2, z, W / 2, z, true);
        }
        layRow(row, odd, -W / 2, -z, W / 2, -z, true);
        layRow(row, !odd, x, -D / 2 + 0.5, x, D / 2 - 0.5, false);
        layRow(row, !odd, -x, -D / 2 + 0.5, -x, D / 2 - 0.5, false);
    }
    const brickMesh = new THREE.InstancedMesh(unit, new THREE.MeshLambertMaterial({ color: '#fff' }), bricks.length);
    brickMesh.castShadow = brickMesh.receiveShadow = true;
    brickMesh.frustumCulled = false;
    bricks.forEach((b, i) => brickMesh.setColorAt(i, new THREE.Color(pick(['#a47cf0', '#9a70ea', '#ae88f4', '#9468e4', '#b592f6']))));
    tower.add(brickMesh);

    const cores = Array.from({ length: FLOORS }, (_, f) => box(W - 0.9, FLOOR_H, D - 0.9, '#5b36a3', 0, f * FLOOR_H, 0, tower));
    const roof = group(0, TOP, 0, tower);
    box(W + 0.7, 0.45, D + 0.7, '#f3eaff', 0, 0, 0, roof);
    box(W + 0.2, 0.2, D + 0.2, '#8b5cf6', 0, 0.45, 0, roof);
    box(2.2, 1.6, 2, '#f3eaff', -2, 0.6, -1.2, roof);
    add(new THREE.CylinderGeometry(0.8, 0.8, 1.5, 18), paint('#f0a3c8'), 2.2, 1.4, -1.2, roof);
    sign('HoraDorm', 6.4, 1.5, '#6d28d9', 0, 1.5, D / 2 - 0.1, roof);

    const entry = group(0, 0, D / 2, tower);
    add(new THREE.PlaneGeometry(DOOR * 2, 3), new THREE.MeshBasicMaterial({ color: '#fff6da' }), 0, 1.5, -0.43, entry);
    box(DOOR * 2 + 1.2, 0.25, 1.6, '#f3eaff', 0, 3.05, 0.6, entry);
    for (const side of [-1, 1]) box(0.2, 3.05, 0.2, '#f3eaff', side * (DOOR + 0.35), 0, 1.2, entry);
    const doors = [-1, 1].map(side => {
        const hinge = group(side * DOOR, 0, -0.15, entry);
        box(DOOR - 0.04, 2.95, 0.12, '#7c3aed', -side * DOOR / 2, 0, 0, hinge);
        add(unit, new THREE.MeshBasicMaterial({ color: '#ffe9a8' }), -side * DOOR / 2, 1.75, 0.02, hinge).scale.set(DOOR - 0.5, 1.9, 0.12);
        return hinge;
    });

    for (let f = 0; f < FLOORS; f++) {
        const y = f * FLOOR_H + 1.15, all = [-3.1, -1.05, 1.05, 3.1];
        for (const x of f < 2 ? [-3.1, 3.1] : all) addRoom(x, y, D / 2, 0, f);
        for (const x of all) addRoom(x, y, -D / 2, 0, f);
        for (const z of [-2, 0, 2]) for (const side of [-1, 1]) addRoom(side * W / 2, y, z, PI / 2, f);
    }
    const frameMesh = new THREE.InstancedMesh(unit, paint('#f6f0ff'), rooms.length);
    const glassMesh = new THREE.InstancedMesh(unit, new THREE.MeshBasicMaterial({ color: '#fff' }), rooms.length);
    frameMesh.frustumCulled = glassMesh.frustumCulled = false;
    scene.add(frameMesh, glassMesh);

    /* ---------- นั่งร้านและคนงาน ---------- */
    const FRONT = D / 2 + 1.1, RIGHT = W / 2 + 1.1;
    const levels = Array.from({ length: FLOORS }, (_, f) => {
        const g = group(0, f * FLOOR_H, 0);
        box(W + 3.2, 0.12, 1, '#e0a458', 0.5, 0, FRONT, g);
        box(1, 0.12, D + 1, '#e0a458', RIGHT, 0, 0, g);
        for (const x of [-5, -1.7, 1.7, RIGHT + 0.45]) box(0.12, FLOOR_H, 0.12, '#f59e0b', x, 0, FRONT + 0.45, g);
        for (const z of [-D / 2 - 0.2, 0]) box(0.12, FLOOR_H, 0.12, '#f59e0b', RIGHT + 0.45, 0, z, g);
        box(W + 3.2, 0.08, 0.08, '#f59e0b', 0.5, 1, FRONT + 0.45, g);
        box(0.08, 0.08, D + 1, '#f59e0b', RIGHT + 0.45, 1, 0, g);
        return g;
    });
    const workers = Array.from({ length: 6 }, (_, i) => {
        const g = group(0, 0, 0);
        const legs = [-1, 1].map(side => {
            const hip = group(0, 0.5, side * 0.12, g);
            box(0.16, 0.5, 0.16, '#3b2a66', 0, -0.5, 0, hip);
            return hip;
        });
        box(0.32, 0.55, 0.46, pick(['#f97316', '#fb7185', '#22d3ee']), 0, 0.5, 0, g);
        add(new THREE.SphereGeometry(0.2, 12, 10), paint('#f6c9a0'), 0, 1.24, 0, g);
        add(new THREE.SphereGeometry(0.24, 12, 8, 0, PI * 2, 0, PI / 2), paint('#fde047'), 0, 1.28, 0, g);
        return { g, legs, front: i % 3 !== 2, below: i % 3, at: rand(-3, 3), dir: pick([-1, 1]), speed: rand(1, 1.8), y: 0, leave: rand(0, 1.2) };
    });

    /* ---------- เครน ---------- */
    const MAST = 22, crane = group(-7.8, 0, -1.2);
    for (const x of [-0.4, 0.4]) for (const z of [-0.4, 0.4]) box(0.14, MAST, 0.14, '#fbbf24', x, 0, z, crane);
    for (let y = 1; y < MAST; y += 1.5) box(0.9, 0.1, 0.9, '#f59e0b', 0, y, 0, crane);
    box(2.2, 0.5, 2.2, '#8b7aa8', 0, 0, 0, crane);
    const jib = group(0, MAST, 0, crane);
    box(13, 0.25, 0.5, '#fbbf24', 6, 0.5, 0, jib);
    box(13, 0.12, 0.12, '#f59e0b', 6, 1.4, 0, jib);
    for (let x = 0; x < 13; x += 1.3) box(0.1, 0.95, 0.1, '#f59e0b', x, 0.6, 0, jib);
    box(4.5, 0.25, 0.5, '#fbbf24', -2.6, 0.5, 0, jib);
    box(1.6, 1.3, 1, '#7c3aed', -4.2, -0.5, 0, jib);
    box(1, 1.1, 1, '#f3eaff', 0.5, -0.8, 0.7, jib);
    const trolley = group(6, 0.3, 0, jib);
    box(0.7, 0.25, 0.7, '#3b2a66', 0, 0, 0, trolley);
    const cable = box(0.05, 1, 0.05, '#3b2a66', 0, 0, 0, trolley);
    const load = group(0, 0, 0, trolley), pile = group(-7, 0.02, 4.2);
    for (const pallet of [load, pile]) {
        box(1.7, 0.15, 1.3, '#b7793a', 0, 0, 0, pallet);
        for (let y = 0; y < 3; y++) for (let x = -1; x <= 1; x++) box(0.5, 0.28, 1.15, (x + y) % 2 ? '#a47cf0' : '#9468e4', x * 0.54, 0.16 + y * 0.31, 0, pallet);
    }
    const PICK = { angle: -Math.atan2(5.4, 0.8), reach: 5.46 }, DROP = { angle: -Math.atan2(1.2, 7.8), reach: 7.89 };

    /* ---------- ต้นไม้ โคมไฟ บ่อน้ำ เมฆ ---------- */
    const trees = [], leaf = new THREE.IcosahedronGeometry(1, 1), trunk = new THREE.CylinderGeometry(0.12, 0.2, 1.6, 7);
    function tree(x, z, size, pink, late = 0) {
        const g = group(x, 0, z), color = pick(pink ? ['#f29ac0', '#f7b4d2'] : ['#4fae8a', '#5fbf98', '#3f9a7c']);
        add(trunk, paint('#7a4f3a'), 0, 0.8, 0, g);
        for (const [a, b, c, r] of [[0, 2.3, 0, 1.05], [0.5, 1.8, 0.3, 0.7], [-0.5, 1.9, -0.2, 0.75]]) add(leaf, paint(color), a, b, c, g).scale.setScalar(r);
        trees.push({ g, size, late, sway: rand(0, 6) });
    }
    [[-9.5, 4.2, 1], [7, 4.2, 0.85], [-6.6, -5.8, 1.1], [6.8, -5.5, 1.05], [3, -6.4, 0.9]].forEach(([x, z, s], i) => tree(x, z, s, i % 2, 1 + i * 0.15));
    [[-21.5, 3, 1], [-13, 3.4, 0.8], [-21, -13, 1.2], [-13.5, -13, 1], [-21, -20, 1.1], [3.5, -21, 1], [6, -14, 1.1], [22, 2.8, 0.9],
        [15.8, 2.5, 0.8], [22, -11.5, 1], [15.5, -11.5, 0.9], [17, 14, 1.1], [21, 17, 1.2], [17.5, 20.5, 1], [21.5, 21.8, 0.8],
        [15.8, 17.2, 0.8], [-8.5, 13.5, 0.8], [-9, 21, 1], [5.6, 14, 0.75], [6, 20.5, 1], [-22, 13, 0.9]].forEach(([x, z, s]) => tree(x, z, s, random() < 0.3));
    add(new THREE.CylinderGeometry(2, 2.2, 0.35, 28), paint('#e9defa'), -1, 0.17, 17);
    add(new THREE.CylinderGeometry(1.7, 1.7, 0.1, 28), paint('#7cc7f5'), -1, 0.33, 17);

    const bulbs = new THREE.MeshBasicMaterial({ color: '#fff' }), bulb = new THREE.SphereGeometry(0.24, 12, 10);
    for (const [x, z] of [[-20, 4.9], [-12, 4.9], [-4.3, 4.9], [5.2, 4.9], [-16, 11.1], [-4, 11.1], [5, 11.1], [18, 11.1], [14.1, -3], [14.1, -13], [7.9, -10], [7.9, -20], [14.1, 19], [18, 4.9]]) {
        box(0.12, 2.8, 0.12, '#4b3a72', x, 0, z);
        add(bulb, bulbs, x, 2.95, z).castShadow = false;
        glow(lampGlow, 6, 6, x, 0.13, z);
    }
    glow(lampGlow, 9, 7, 0, 0.14, 2.6, entry);

    const cloudPaint = new THREE.MeshLambertMaterial({ color: '#fff', transparent: true }), puffShape = new THREE.IcosahedronGeometry(1, 2);
    const clouds = [[-16, 13, -25, 1.1], [14, 16, -24, 0.9], [2, 17, -27, 1.2]].map(([x, y, z, s]) => {
        const g = group(x, y, z);
        for (const [a, b, r] of [[0, 0, 1.5], [1.6, -0.2, 1.1], [-1.6, -0.25, 1.2], [0.6, 0.6, 1]]) {
            const puff = add(puffShape, cloudPaint, a, b, 0, g);
            puff.scale.set(r, r * 0.7, r);
            puff.castShadow = false;
        }
        g.scale.setScalar(s);
        return g;
    });

    /* ---------- รถ: ขับชิดซ้าย หยุดไฟแดง ไม่ชนกัน ---------- */
    const headlight = new THREE.MeshBasicMaterial({ color: '#fff6cf' }), taillight = new THREE.MeshBasicMaterial({ color: '#ff4d5e' });
    const wheel = new THREE.CylinderGeometry(0.27, 0.27, 0.18, 14).rotateX(PI / 2);
    const lanes = [
        { axis: 'x', turn: 0, cross: ROAD_X, place: s => [s, ROAD_Z - 1.25] },
        { axis: 'x', turn: PI, cross: -ROAD_X, place: s => [-s, ROAD_Z + 1.25] },
        { axis: 'z', turn: -PI / 2, cross: ROAD_Z, place: s => [ROAD_X + 1.25, s] },
        { axis: 'z', turn: PI / 2, cross: -ROAD_Z, place: s => [ROAD_X - 1.25, -s] }
    ].map(lane => ({ ...lane, stop: lane.cross - 4.2, cars: [], next: rand(0, 2) }));

    function addCar(lane) {
        const g = group(0, 0.08, 0), bus = random() < 0.15, front = bus ? 1.5 : 1.1;
        const color = pick(['#ec4899', '#f59e0b', '#22d3ee', '#ffffff', '#7c3aed', '#34d399', '#ef4444']);
        box(front * 2, bus ? 1.2 : 0.5, 1.05, color, 0, 0.22, 0, g);
        if (bus) {
            box(2.7, 0.42, 1.09, '#2d2350', 0, 0.82, 0, g);
        } else {
            box(1.25, 0.42, 0.92, '#2d2350', -0.12, 0.72, 0, g);
            box(1.15, 0.08, 0.94, color, -0.12, 1.13, 0, g);
        }
        for (const x of [-0.68, 0.68]) for (const z of [-0.5, 0.5]) add(wheel, paint('#1f1736'), x, 0.27, z, g);
        for (const z of [-0.34, 0.34]) {
            add(unit, headlight, front, 0.5, z, g).scale.set(0.06, 0.16, 0.22);
            add(unit, taillight, -front, 0.5, z, g).scale.set(0.06, 0.16, 0.22);
        }
        glow(beamGlow, 4.6, 2.2, front + 1.9, 0.07, 0, g);
        g.rotation.y = lane.turn;
        lane.cars.push({ g, s: -HALF, v: 4, top: rand(4.5, 7.5), half: front });
    }
    function traffic(dt, time) {
        const phase = time % 14, green = phase < 6 ? 'x' : phase > 8 && phase < 12 ? 'z' : '';
        for (const lane of lanes) {
            const last = lane.cars[lane.cars.length - 1];
            lane.next -= dt;
            if (lane.next < 0 && lane.cars.length < 4 && (!last || last.s > -HALF + 5)) {
                addCar(lane);
                lane.next = rand(1.5, 5.5);
            }
            lane.cars.forEach((car, i) => {
                const ahead = lane.cars[i - 1], stop = lane.stop - car.half;
                let room = ahead ? ahead.s - ahead.half - car.s - car.half - 0.7 : 99;
                if (green !== lane.axis && car.s <= stop + 0.15) room = min(room, stop - car.s);
                car.v += (clamp(room * 1.7, 0, car.top) - car.v) * min(dt * 5, 1);
                car.s += max(car.v, 0) * dt;
                const [x, z] = lane.place(car.s);
                car.g.position.set(x, 0.08, z);
                car.g.scale.setScalar(clamp((HALF - abs(car.s)) * 0.8, 0.001, 1));
            });
            if (lane.cars[0]?.s >= HALF) scene.remove(lane.cars.shift().g);
        }
    }

    /* ---------- เวลาและแสง ---------- */
    let night = 0;
    const roomOff = new THREE.Color();
    function applyTime() {
        const hour = hourNow(), sky = skyAt(hour), day = (hour - 6) / 12, isDay = day > 0 && day < 1;
        night = sky.night;
        stage.style.background = `linear-gradient(180deg, ${sky.top.getStyle()}, ${sky.bottom.getStyle()})`;
        stars.style.opacity = smooth(0.3, 0.9, night);
        const put = (disc, show, k) => {
            disc.style.opacity = show ? 1 : 0;
            disc.style.left = `${lerp(10, 90, clamp(k))}%`;
            disc.style.top = `${42 - sin(PI * clamp(k)) ** 0.5 * 17}%`;
        };
        put(sunDisc, isDay, day);
        put(moonDisc, !isDay, ((hour + 6) % 24) / 12); // พระจันทร์ขึ้น 18:00 ตก 06:00
        sun.color.copy(sky.light);
        sun.intensity = sky.sun;
        if (isDay) sun.position.set(-cos(PI * day) * 32, 14 + sin(PI * day) * 30, 22);
        else sun.position.set(-20, 34, 22);
        ambient.intensity = sky.ambient;
        ambient.color.set('#ffffff').lerp(new THREE.Color('#9d8cff'), night * 0.6);
        lampGlow.opacity = night * 0.55;
        beamGlow.opacity = night * 0.6;
        bulbs.color.set('#cfc4e6').lerp(new THREE.Color('#ffe7a0'), night);
        cloudPaint.opacity = lerp(0.92, 0.28, night);
        roomOff.set('#8ab4ec').lerp(new THREE.Color('#2a1a56'), smooth(0.1, 0.8, night));
    }
    // ค่ำเปิดไฟเยอะ ดึกเหลือน้อย กลางวันแทบไม่เปิด
    function litShare() {
        const hour = hourNow();
        return hour < 5 || hour >= 23.5 ? 0.22 : lerp(0.06, 0.62, smooth(0.15, 0.85, night));
    }
    let flickIn = 1;
    function flickLights(dt) {
        if ((flickIn -= dt) > 0) return;
        flickIn = rand(0.12, 0.55);
        const lit = rooms.filter(room => room.on).length / rooms.length;
        const wantOn = random() < clamp(0.5 + (litShare() - lit) * 6, 0.02, 0.98);
        const choices = rooms.filter(room => room.on !== wantOn);
        if (choices.length) pick(choices).on = wantOn;
    }
    function drawStars(w, h) {
        stars.width = w;
        stars.height = h;
        const pen = stars.getContext('2d');
        for (let i = 0; i < w * h / 5200; i++) {
            pen.globalAlpha = rand(0.25, 1);
            pen.fillStyle = pick(['#fff', '#fff', '#ffe3f4', '#dcd6ff']);
            pen.beginPath();
            pen.arc(random() * w, random() * h * 0.75, rand(0.4, 1.5), 0, 7);
            pen.fill();
        }
    }

    /* ---------- การก่อสร้าง ณ วินาทีที่ t ---------- */
    const dummy = new THREE.Object3D();
    let laying = true;
    function layBricks(t) {
        if (!laying) return;
        laying = false;
        bricks.forEach((b, i) => {
            if (b.settled) return;
            const k = clamp((t - b.at) / 0.42), e = k * k * (3 - 2 * k);
            if (k >= 1) b.settled = true; else laying = true;
            dummy.position.set(lerp(b.dx, b.x, e), lerp(b.fromY, b.y, k * k) + sin(PI * k) * 0.8, lerp(b.dz, b.z, e));
            dummy.rotation.set(b.spin * (1 - k), b.turn, 0);
            dummy.scale.set(b.length, 0.46, 0.5).multiplyScalar(k <= 0 ? 0.0001 : min(1, 0.5 + k));
            dummy.updateMatrix();
            brickMesh.setMatrixAt(i, dummy.matrix);
        });
        brickMesh.instanceMatrix.needsUpdate = true;
    }
    function moveCrane(t) {
        const cycle = (t - FIRST) / STEP, f = clamp(floor(cycle), 0, FLOORS - 1), p = cycle >= FLOORS ? 1 : clamp(cycle - f);
        const swing = p < 0.6 ? smooth(0.12, 0.55, p) : 1 - smooth(0.66, 1, p);
        const lift = p < 0.6 ? smooth(0, 0.35, p) : 1 - smooth(0.75, 1, p);
        jib.rotation.y = lerp(PICK.angle, DROP.angle, swing);
        trolley.position.x = lerp(PICK.reach, DROP.reach, swing);
        const length = MAST - 0.9 - lerp(1.2, f * FLOOR_H + 4.6, lift);
        cable.scale.y = length;
        cable.position.y = -length / 2;
        load.position.y = -length - 1.1;
        load.visible = p < 0.6 && cycle > 0;
        pile.visible = cycle < FLOORS - 1;
        const size = 1 - smooth(DONE + 1, DONE + 2.4, t); // เสร็จแล้วหดเก็บ
        crane.visible = size > 0.01;
        crane.scale.y = max(size, 0.001);
    }
    function moveCrew(t, dt) {
        // นั่งร้านขึ้นทีละชั้น แล้วพับเก็บจากบนลงล่าง
        const foldStart = DONE + 0.7, foldEnd = foldStart + FLOORS * 0.16;
        levels.forEach((level, f) => {
            const up = back(clamp((t - FIRST - f * STEP * 0.97) / 0.4)), away = smooth(0, 0.35, t - foldStart - (FLOORS - 1 - f) * 0.16);
            level.visible = t > FIRST + f * STEP * 0.97 && away < 1;
            level.scale.y = max(up * (1 - away), 0.001);
            level.position.y = f * FLOOR_H - away * 1.2;
        });
        const working = clamp(floor((t - FIRST) / STEP), 0, FLOORS - 1);
        const highest = t < foldStart ? working : clamp(FLOORS - 1 - (t - foldStart) / 0.16, 0, FLOORS - 1);
        for (const w of workers) {
            const leaving = t > foldEnd + w.leave, gone = clamp((t - foldEnd - w.leave - 2.4) / 0.4);
            w.g.visible = gone < 1;
            if (gone >= 1) continue;
            if (leaving) { w.front = true; w.dir = -1; } // ลงมาแล้วเดินออกไปทางซ้าย
            w.y += (max(min(highest, working - w.below), 0) * FLOOR_H + 0.12 - w.y) * min(dt * 9, 1);
            w.at += w.dir * w.speed * (leaving ? 2 : 1) * dt;
            const limit = w.front ? 4.6 : 3;
            if (!leaving && abs(w.at) > limit) { w.at = limit * Math.sign(w.at); w.dir *= -1; }
            w.g.position.set(w.front ? w.at : RIGHT, w.y, w.front ? FRONT : w.at);
            w.g.rotation.y = w.front ? (w.dir > 0 ? 0 : PI) : -w.dir * PI / 2;
            w.g.scale.setScalar(max(1 - gone, 0.001));
            const stride = sin(t * 9 * w.speed) * 0.6;
            w.legs[0].rotation.z = stride;
            w.legs[1].rotation.z = -stride;
        }
    }
    function build(t, dt) {
        layBricks(t);
        moveCrane(t);
        moveCrew(t, dt);
        cores.forEach((core, f) => {
            const k = clamp((t - releaseAt(f) - 0.45) / (STEP * 0.6));
            core.visible = k > 0;
            core.scale.y = max(k * FLOOR_H, 0.001);
            core.position.y = f * FLOOR_H + core.scale.y / 2;
        });
        const top = clamp((t - DONE) / 0.6), open = clamp((t - DONE - 0.3) / 0.5);
        roof.visible = top > 0;
        roof.position.y = TOP + (1 - back(top)) * 6;
        entry.visible = open > 0;
        entry.scale.setScalar(max(back(open), 0.001));
        for (const room of rooms) if (room.floorNo >= 0) room.size = back(clamp((t - releaseAt(room.floorNo) - STEP * 1.05) / 0.35));
        for (const item of trees) item.g.scale.setScalar(max(item.late ? back(clamp((t - DONE - item.late) / 0.7)) : 1, 0.001) * item.size);
    }
    const shade = new THREE.Color();
    function paintRooms(dt) {
        rooms.forEach((room, i) => {
            const s = max(room.size, 0.0001);
            room.glow += ((room.on ? 1 : 0) - room.glow) * min(dt * 7, 1);
            dummy.position.set(room.x, room.y, room.z);
            dummy.rotation.set(0, room.turn, 0);
            dummy.scale.set(1.02 * s, 1.22 * s, 0.14 * s);
            dummy.updateMatrix();
            frameMesh.setMatrixAt(i, dummy.matrix);
            dummy.scale.set(0.82 * s, 1.02 * s, 0.2 * s);
            dummy.updateMatrix();
            glassMesh.setMatrixAt(i, dummy.matrix);
            glassMesh.setColorAt(i, shade.copy(roomOff).lerp(room.color, room.glow));
        });
        frameMesh.instanceMatrix.needsUpdate = glassMesh.instanceMatrix.needsUpdate = glassMesh.instanceColor.needsUpdate = true;
    }

    /* ---------- กล้อง: หมุนตามเมาส์ หรือลากเพื่อหมุนรอบเมือง ---------- */
    const mouse = { x: 0, y: 0 }, target = new THREE.Vector3(1, 7.6, 1), doorway = new THREE.Vector3(0, 1.55, D / 2 - 0.2), look = new THREE.Vector3();
    let baseYaw = 0.62, yaw = 0.62, pitch = 0.5, distance = 120, drag = null, flight = null, panelWidth = 0;
    addEventListener('pointermove', e => {
        if (drag !== null) {
            baseYaw -= (e.clientX - drag) * 0.007;
            drag = e.clientX;
            return;
        }
        mouse.x = e.clientX / innerWidth - 0.5;
        mouse.y = e.clientY / innerHeight - 0.5;
    });
    art.addEventListener('pointerdown', e => {
        if (flight) return;
        drag = e.clientX;
        art.classList.add('is-dragging');
    });
    for (const type of ['pointerup', 'pointercancel', 'blur']) addEventListener(type, () => { drag = null; art.classList.remove('is-dragging'); });

    function fit() {
        const w = flight ? innerWidth : art.clientWidth, h = flight ? innerHeight : art.clientHeight;
        if (!w || !h) return;
        renderer.setSize(w, h, false);
        camera.aspect = w / h;
        distance = max(50 * h / (flight ? panelWidth : w), 50) / (2 * Math.tan(11 * PI / 180));
        camera.updateProjectionMatrix();
        drawStars(w, h);
    }

    /* ---------- กล้องบินเข้าประตู ---------- */
    function fly() {
        flight?.finish(); // ยังถอยออกจากตึกไม่เสร็จ
        return new Promise(resolve => {
            panelWidth = art.clientWidth;
            clock = max(clock, DONE + 4); // ถ้ายังก่อไม่เสร็จ ให้เสร็จทันที
            const white = document.createElement('div');
            white.className = 'city-white';
            document.body.append(white);
            document.body.classList.add('is-flying');
            flight = { time: 0, yaw, pitch, white, finish() { white.style.opacity = 1; resolve(); } };
            fit();
            setTimeout(() => { for (const type of ['pointerdown', 'keydown']) addEventListener(type, flight.finish); }, 250); // กดเพื่อข้าม
            setTimeout(flight.finish, 4000); // กันค้างถ้าแท็บถูกพัก
        });
    }
    // ออกจากระบบ: เล่นเส้นทางเดิมย้อนกลับ จากในประตูถอยออกมาที่มุมเดิม
    function leave() {
        panelWidth = art.clientWidth;
        yaw = baseYaw;
        pitch = 0.5;
        const white = document.createElement('div');
        white.className = 'city-white';
        white.style.opacity = 1;
        document.body.append(white);
        document.body.classList.add('is-flying');
        const skip = () => flight?.finish();
        flight = { time: 0, yaw, pitch, white, reverse: true, finish() {
            flight = null;
            for (const type of ['pointerdown', 'keydown']) removeEventListener(type, skip);
            clearTimeout(limit);
            white.remove();
            document.body.classList.remove('is-flying', 'is-back');
            stage.style.clipPath = '';
            yaw = baseYaw;
            pitch = 0.5;
            camera.fov = 22;
            camera.clearViewOffset();
            doors.forEach(door => { door.rotation.y = 0; });
            fit();
            for (const item of [stars, sunDisc, moonDisc]) item.animate([{ opacity: 0 }, {}], 700); // ย้ายที่ตามขนาดฉาก ให้ค่อยๆ โผล่
        } };
        fit();
        for (const type of ['pointerdown', 'keydown']) addEventListener(type, skip); // กดหรือพิมพ์เพื่อข้าม
        const limit = setTimeout(skip, 7000); // กันค้างถ้าแท็บถูกพัก
    }
    function moveCamera(dt) {
        let d = distance;
        look.copy(target);
        if (flight) {
            flight.time += dt;
            const done = clamp(flight.time / 2.3), k = flight.reverse ? 1 - done : done, e = k < 0.5 ? 4 * k ** 3 : 1 - (-2 * k + 2) ** 3 / 2, hidden = innerWidth - panelWidth;
            yaw = lerp(flight.yaw, Math.round(flight.yaw / (PI * 2)) * PI * 2, smooth(0, 0.7, k));
            pitch = lerp(flight.pitch, 0.02, smooth(0.15, 0.85, k));
            d = distance * (1.2 / distance) ** e;
            look.lerp(doorway, smooth(0, 0.6, k));
            camera.fov = lerp(22, 58, smooth(0.35, 1, k));
            camera.setViewOffset(innerWidth, innerHeight, hidden / 2 * (1 - smooth(0, 0.45, k)), 0, innerWidth, innerHeight);
            stage.style.clipPath = `inset(0 ${(1 - smooth(0, 0.4, k)) * hidden}px 0 0)`;
            doors.forEach((door, i) => { door.rotation.y = (i ? 1 : -1) * smooth(0.45, 0.8, k) * 1.75; });
            flight.white.style.opacity = max(flight.reverse ? 0 : flight.white.style.opacity, smooth(0.8, 0.98, k));
            if (flight.reverse && k < 0.28) document.body.classList.add('is-back'); // ฟอร์มค่อยๆ กลับมา
            if (done >= 1) flight.finish();
        } else {
            yaw += (baseYaw + mouse.x * 0.75 - yaw) * min(dt * 3.5, 1);
            pitch += (0.5 + mouse.y * 0.22 - pitch) * min(dt * 3.5, 1);
        }
        camera.position.set(look.x + d * sin(yaw) * cos(pitch), look.y + d * sin(pitch), look.z + d * cos(yaw) * cos(pitch));
        camera.lookAt(look);
        camera.near = max(d * 0.04, 0.05);
        camera.updateProjectionMatrix();
    }

    /* ---------- เครื่องช้า: ลดความละเอียดก่อน แล้วค่อยปิดเงา ---------- */
    let quality = min(devicePixelRatio || 1, 2), spent = 0, frames = 0;
    function keepSmooth(real) {
        if (real > 0.5) return; // เพิ่งกลับมาจากแท็บอื่น
        spent += real;
        if (++frames && spent < 2) return;
        const fps = frames / spent;
        stage.dataset.fps = Math.round(fps);
        spent = frames = 0;
        if (fps > 32 || flight) return;
        if (quality <= 1 && sun.castShadow) { sun.castShadow = false; return; }
        if (quality <= 0.6) return;
        quality = quality > 1 ? 1 : 0.6;
        renderer.setPixelRatio(quality);
        fit();
    }

    /* ---------- เริ่มวาด ---------- */
    let clock = skipBuild ? DONE + 8 : 0, life = 0, last = 0, sinceTime = 0;
    renderer.setPixelRatio(quality);
    applyTime();
    rooms.forEach(room => { room.on = random() < litShare(); });
    art.prepend(stage);
    art.classList.add('has-scene', 'has-city');
    fit();
    new ResizeObserver(() => { if (!flight) fit(); }).observe(art);

    renderer.setAnimationLoop(now => {
        const real = last ? (now - last) / 1000 : 0.016, dt = min(real, 0.05);
        last = now;
        clock += dt;
        life += dt;
        if ((sinceTime += dt) > 20) { sinceTime = 0; applyTime(); }
        build(clock, dt);
        traffic(dt, life);
        flickLights(dt);
        paintRooms(dt);
        for (const item of trees) item.g.rotation.z = sin(life * 1.3 + item.sway) * 0.03;
        clouds.forEach((cloud, i) => {
            cloud.position.x += dt * (0.35 + i * 0.12);
            if (cloud.position.x > 27) cloud.position.x = -27;
        });
        moveCamera(dt);
        renderer.render(scene, camera);
        keepSmooth(real);
    });

    return { fly, leave };
}
