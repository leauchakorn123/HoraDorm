// ฉากหน้าเข้าสู่ระบบ: จอใหญ่ใช้เมือง 3 มิติ (scene3d.js) ส่วนมือถือหรือเครื่องที่ไม่มีการ์ดจอใช้ฉาก 2 มิติในไฟล์นี้
(() => {
    const art = document.querySelector('.auth-art');
    if (!art) return;

    const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const { skip, city } = document.currentScript.dataset;
    const leaving = document.documentElement.classList.contains('is-leaving'); // เพิ่งออกจากระบบ
    const skipBuild = calm || !!skip || leaving; // กรอกรหัสผิดแล้วไม่ต้องก่อใหม่
    const random = (min, max) => min + Math.random() * (max - min);
    const pick = list => list[Math.floor(Math.random() * list.length)];
    const ROAD = 64; // ความสูงถนน พื้นดินอยู่ที่ y = 0 ขึ้นไปเป็นค่าลบ

    /* ---------- เลือกฉาก ---------- */
    function canUse3d() {
        if (calm || !matchMedia('(min-width: 861px)').matches) return false;
        try {
            return !!document.createElement('canvas').getContext('webgl2', { failIfMajorPerformanceCaveat: true });
        } catch {
            return false;
        }
    }
    if (canUse3d()) {
        art.classList.add('has-scene');
        import(`./scene3d.js?v=${city}`)
            .then(module => {
                const scene = module.start(art, { skipBuild });
                if (leaving) scene.leave();
                flyAfterLogin(scene);
            })
            .catch(error => { console.error(error); flatScene(); })
            .finally(() => document.documentElement.classList.remove('is-leaving'));
    } else {
        flatScene();
        document.documentElement.classList.remove('is-leaving');
    }

    /* ---------- ล็อกอินสำเร็จแล้วบินเข้าประตู ---------- */
    function flyAfterLogin(scene) {
        const form = document.querySelector('.login-card form');
        if (!form) return;
        const button = form.querySelector('[type=submit]');
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (button.disabled) return;
            button.disabled = true;
            try {
                const response = await fetch(location.href, { method: 'POST', body: new FormData(form), redirect: 'manual' });
                if (response.type === 'opaqueredirect') { // เซิร์ฟเวอร์ให้ผ่านแล้ว
                    await scene.fly();
                    location.href = 'login.php'; // ล็อกอินอยู่แล้ว หน้านี้จะพาไปหน้าแรกของแต่ละบทบาทเอง
                    return;
                }
                const message = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('.login-card .alert');
                if (!message) throw new Error('unexpected login response');
                document.querySelector('.login-card .alert')?.remove();
                form.before(message);
                button.disabled = false;
                form.querySelector('[name=password]').select();
            } catch {
                form.submit(); // มีปัญหา ใช้การส่งฟอร์มแบบปกติ
            }
        });
        addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
    }

    function flatScene() {
        const NS = 'http://www.w3.org/2000/svg';
        const el = (name, attrs, parent) => {
            const node = document.createElementNS(NS, name);
            for (const key in attrs) node.setAttribute(key, attrs[key]);
            return parent.appendChild(node);
        };
        const later = (node, seconds) => { node.style.animationDelay = seconds.toFixed(2) + 's'; return node; };

        const svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('class', 'scene' + (skipBuild ? ' is-built' : ''));
        svg.setAttribute('aria-hidden', 'true');
        const windows = [];

        /* ---------- ตึก ---------- */
        const BRICK_W = 30, BRICK_H = 16, ROW_TIME = 0.1;

        function tower(x, cols, rows, colors, start) {
            const width = cols * BRICK_W, height = rows * BRICK_H;
            const group = el('g', {}, svg);
            // ปูนระหว่างอิฐ สูงตามแถวที่ก่อ
            const wall = later(el('rect', { class: 'wall', x, y: -height, width, height, fill: colors[0] }, group), start + 0.35);
            wall.style.animationDuration = rows * ROW_TIME + 's';
            for (let row = 0; row < rows; row++) {
                const shift = row % 2 ? BRICK_W / 2 : 0;
                for (let left = -shift; left < width; left += BRICK_W) {
                    const from = Math.max(left, 0), to = Math.min(left + BRICK_W, width);
                    const brick = el('rect', { class: 'brick', x: x + from + 0.6, y: -(row + 1) * BRICK_H + 0.6, width: to - from - 1.2, height: BRICK_H - 1.2, rx: 1.5, fill: pick(colors.slice(1)) }, group);
                    later(brick, start + row * ROW_TIME + random(0, 0.28));
                }
            }
            return { group, done: start + rows * ROW_TIME + 0.5 };
        }

        function windowsOn(group, xs, ys, start) {
            ys.forEach((y, row) => xs.forEach(x => {
                const item = later(el('g', { class: 'pop' }, group), start + row * 0.07 + random(0, 0.2));
                el('rect', { x: x - 3, y: y + 34, width: 36, height: 4, fill: '#7c4fd0' }, item);
                windows.push(el('rect', { class: 'window', x, y, width: 30, height: 34, rx: 2 }, item));
            }));
        }

        const ground = el('g', {}, svg);
        el('rect', { x: -4000, y: 0, width: 8000, height: ROAD + 400, fill: '#1d1036' }, ground);
        el('rect', { x: -4000, y: 0, width: 8000, height: 9, fill: '#5b3a94' }, ground);
        el('line', { x1: -4000, x2: 4000, y1: 38, y2: 38, stroke: '#d9c8f5', 'stroke-opacity': 0.55, 'stroke-width': 2.5, 'stroke-dasharray': '26 22' }, ground);

        const side = tower(-230, 4, 17, ['#2b1063', '#3a1780', '#3f1a8a', '#351477'], 0.5);
        windowsOn(side.group, [-212, -158], [-246, -190, -134, -78], side.done);

        const main = tower(-110, 10, 25, ['#33147a', '#4a1f9c', '#5324ab', '#441b91', '#4f22a4'], 0.1);
        const roof = later(el('g', { class: 'drop' }, main.group), main.done);
        el('rect', { x: 92, y: -440, width: 54, height: 30, fill: '#4a1f9c' }, roof);
        el('rect', { x: -122, y: -412, width: 324, height: 14, rx: 2, fill: '#7c4fd0' }, roof);
        windowsOn(main.group, [-84, -30, 24, 78, 132], [-378, -322, -266, -210, -154], main.done + 0.15);
        const door = later(el('g', { class: 'pop' }, main.group), main.done + 0.5);
        el('rect', { x: -2, y: -84, width: 84, height: 9, rx: 2, fill: '#7c4fd0' }, door);
        el('rect', { x: 11, y: -75, width: 28, height: 75, fill: '#fde68a' }, door);
        el('rect', { x: 41, y: -75, width: 28, height: 75, fill: '#fde68a' }, door);

        /* ---------- ต้นไม้ ---------- */
        function tree(x, size, start) {
            const place = el('g', { transform: `translate(${x} 0) scale(${size})` }, svg);
            const grow = later(el('g', { class: 'grow' }, place), start);
            const sway = el('g', { class: 'sway' }, grow);
            sway.style.animationDelay = random(-4, 0) + 's';
            el('path', { d: 'M-4 0 L-2.5 -62 L2.5 -62 L4 0 Z', fill: '#2a1150' }, sway);
            for (const [cx, cy, r, fill] of [[-17, -66, 21, '#5b2aa8'], [17, -68, 22, '#6b34bd'], [0, -90, 27, '#7a3fce'], [-7, -97, 12, '#9055de']]) el('circle', { cx, cy, r, fill }, sway);
        }
        [[-290, 1.15], [-352, 0.8], [238, 1.2], [300, 0.85], [-470, 1], [420, 1.05], [520, 0.8], [-580, 0.85]].forEach(([x, size], i) => tree(x, size, main.done + 0.3 + i * 0.12));

        /* ---------- ไฟห้อง ---------- */
        const LIGHTS = ['#fde68a', '#fde68a', '#fcd34d', '#fbcfe8'];
        const setLight = (room, on) => { room.dataset.on = on ? '1' : ''; room.style.fill = on ? pick(LIGHTS) : '#210a4d'; };
        windows.forEach(room => setLight(room, Math.random() < 0.4));

        function flicker() {
            const lit = windows.filter(room => room.dataset.on);
            // คุมให้มีห้องเปิดไฟราวหนึ่งในสามถึงครึ่งตึกเสมอ
            const turnOn = lit.length < windows.length * 0.3 || (lit.length < windows.length * 0.55 && Math.random() < 0.5);
            setLight(pick(turnOn ? windows.filter(room => !room.dataset.on) : lit), turnOn);
            setTimeout(flicker, random(250, 1100));
        }

        /* ---------- รถ ---------- */
        const CAR_COLORS = ['#ec4899', '#f59e0b', '#22d3ee', '#f3f0ff', '#a78bfa', '#34d399'];
        const lanes = { far: el('g', {}, svg), near: el('g', {}, svg) };

        function drive(lane) {
            const { x, width } = svg.viewBox.baseVal;
            const toLeft = lane === 'near'; // ขับชิดซ้าย: เลนใกล้วิ่งไปทางซ้าย เลนไกลวิ่งไปทางขวา
            const size = toLeft ? 1 : 0.82;
            const car = el('g', {}, lanes[lane]);
            const body = el('g', { transform: `translate(0 ${toLeft ? 60 : 31}) scale(${toLeft ? -size : size} ${size})` }, car);
            el('path', { d: 'M46 -15 L150 -30 L150 2 L46 -9 Z', fill: '#fff3c4', 'fill-opacity': 0.2 }, body);
            el('path', { d: 'M-48 -6 V-18 Q-47 -23 -38 -24 L-27 -38 Q-25 -41 -20 -41 H10 Q15 -41 19 -37 L31 -25 L43 -22 Q49 -20 49 -14 V-6 Z', fill: pick(CAR_COLORS) }, body);
            el('path', { d: 'M-31 -25 L-22 -36 H-7 V-25 Z M-3 -25 V-36 H9 Q12 -36 15 -33 L23 -25 Z', fill: '#2a1150' }, body);
            el('rect', { x: 44, y: -19, width: 5, height: 6, rx: 1.5, fill: '#fff3c4' }, body);
            el('rect', { x: -48, y: -19, width: 4, height: 6, rx: 1, fill: '#ef4444' }, body);
            const speed = random(190, 320);
            for (const cx of [-28, 29]) {
                const wheel = el('g', { transform: `translate(${cx} -6)` }, body);
                const spin = el('g', { class: 'spin' }, wheel);
                spin.style.animationDuration = (52 / speed).toFixed(2) + 's';
                el('circle', { r: 8.5, fill: '#120726' }, spin);
                el('path', { d: 'M-5 0 H5 M0 -5 V5', stroke: '#b8a6d9', 'stroke-width': 2 }, spin);
            }
            const left = x - 170, right = x + width + 170;
            const path = toLeft ? [right, left] : [left, right];
            car.animate(path.map(at => ({ transform: `translateX(${at}px)` })), { duration: (right - left) / speed * 1000, fill: 'both' }).onfinish = () => {
                car.remove();
                setTimeout(drive, random(800, 5000), lane);
            };
        }

        /* ---------- ขนาดฉากตามหน้าจอ ---------- */
        function fit() {
            const { clientWidth: w, clientHeight: h } = art;
            if (!w || !h) return;
            const banner = h < 300; // แถบบนมือถือ
            const scale = banner ? h * 0.8 / 505 : Math.min(w / 660, h * 0.72 / 505);
            const width = w / scale, height = h / scale;
            svg.setAttribute('viewBox', `${banner ? 370 - width : -15 - width / 2} ${ROAD - height} ${width} ${height}`);
        }

        art.prepend(svg);
        art.classList.add('has-scene');
        fit();
        new ResizeObserver(fit).observe(art);

        if (!calm) {
            const ready = skipBuild ? 600 : (main.done + 1.2) * 1000;
            setTimeout(flicker, ready);
            setTimeout(drive, ready, 'far');
            setTimeout(drive, ready + 1300, 'near');
        }
    }
})();
