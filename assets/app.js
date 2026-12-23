// ลูกเล่นกลางของทุกหน้า: โหมดมืด ซูมสลิป พลุกระดาษ และอัปเดตข้อมูลอัตโนมัติ
(() => {
    const root = document.documentElement;
    const systemDark = matchMedia('(prefers-color-scheme: dark)');
    const calm = matchMedia('(prefers-reduced-motion: reduce)');

    /* ---------- เพิ่งออกจากระบบ ---------- */
    // คลุมจอขาวไว้ก่อนวาดหน้า แล้ว scene.js เล่นฉากถอยออกจากตึก
    if (new URLSearchParams(location.search).has('out')) {
        history.replaceState(null, '', location.pathname); // รีเฟรชแล้วไม่เล่นซ้ำ
        if (!calm.matches && matchMedia('(min-width: 861px)').matches) root.classList.add('is-leaving');
    }

    /* ---------- โหมดมืด ---------- */
    // ถ้ายังไม่เคยกดเลือก จะใช้ตามการตั้งค่าของเครื่อง
    const savedTheme = () => { try { return localStorage.getItem('theme'); } catch { return null; } };
    const isDark = () => root.dataset.theme === 'dark';

    function applyTheme() {
        root.dataset.theme = savedTheme() || (systemDark.matches ? 'dark' : 'light');
        document.querySelector('.theme-toggle')?.setAttribute('aria-pressed', isDark());
    }
    applyTheme(); // ทำก่อนวาดหน้า หน้าจอจะได้ไม่แวบขาว
    systemDark.addEventListener('change', applyTheme);
    addEventListener('storage', applyTheme);
    addEventListener('pageshow', applyTheme);

    function addThemeToggle() {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'theme-toggle';
        button.title = 'สลับโหมดมืด';
        button.setAttribute('aria-label', 'โหมดมืด');
        button.innerHTML = '<svg class="moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z"/></svg>'
            + '<svg class="sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4.5"/><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8"/></svg>';
        button.addEventListener('click', () => {
            const next = isDark() ? 'light' : 'dark';
            const change = () => {
                try { localStorage.setItem('theme', next); } catch {}
                applyTheme();
                root.dataset.theme = next;
                button.setAttribute('aria-pressed', next === 'dark');
            };
            if (document.startViewTransition && !calm.matches) document.startViewTransition(change);
            else change();
        });
        const logout = document.querySelector('.nav-links .btn-logout');
        if (logout) logout.before(button);
        else document.body.append(button);
        applyTheme();
    }

    /* ---------- ซูมสลิป ---------- */
    let viewer;

    // ขยับรูปจากตำแหน่งที่กด ไปยังตำแหน่งเต็มจอ
    function flight(image, source) {
        const from = source.getBoundingClientRect(), to = image.getBoundingClientRect();
        if (!from.width || !to.width) return { opacity: 0 };
        const x = from.left + from.width / 2 - to.left - to.width / 2;
        const y = from.top + from.height / 2 - to.top - to.height / 2;
        return { transform: `translate(${x}px, ${y}px) scale(${Math.max(from.width / to.width, 0.05)})`, opacity: 0.3 };
    }

    function openSlip(url, source) {
        if (!viewer) {
            viewer = document.createElement('dialog');
            viewer.className = 'slip-viewer';
            viewer.setAttribute('aria-label', 'รูปขนาดเต็ม');
            viewer.innerHTML = '<button type="button" class="slip-close" aria-label="ปิด">✕</button><img alt="รูปขนาดเต็ม"><p hidden>เปิดรูปไม่ได้</p>';
            viewer.addEventListener('click', e => { if (e.target.tagName !== 'IMG') closeSlip(); });
            viewer.addEventListener('cancel', e => { e.preventDefault(); closeSlip(); });
            document.body.append(viewer);
        }
        const image = viewer.querySelector('img'), message = viewer.querySelector('p');
        viewer.source = source;
        image.hidden = false;
        message.hidden = true;
        image.onload = () => { if (!calm.matches) image.animate([flight(image, source), {}], { duration: 380, easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)' }); };
        image.onerror = () => { image.hidden = true; message.hidden = false; };
        image.removeAttribute('src');
        viewer.classList.remove('closing');
        viewer.showModal();
        image.src = url;
    }

    function closeSlip() {
        if (!viewer.open || viewer.classList.contains('closing')) return;
        const image = viewer.querySelector('img');
        if (calm.matches || image.hidden) return viewer.close();
        viewer.classList.add('closing');
        image.animate([{}, flight(image, viewer.source)], { duration: 240, easing: 'ease-in', fill: 'forwards' }).onfinish = e => {
            viewer.close();
            viewer.classList.remove('closing');
            e.target.cancel();
        };
    }

    document.addEventListener('click', e => {
        if (e.ctrlKey || e.metaKey || e.shiftKey) return; // ยังเปิดแท็บใหม่ได้ตามปกติ
        const link = e.target.closest('a[href^="slip_image.php"], a[href^="repair_image.php"]');
        const preview = e.target.closest('.slip-preview') || e.target.closest('.slip-zoom')?.closest('form').querySelector('.slip-preview');
        if (!link && !preview) return;
        e.preventDefault();
        if (link) openSlip(link.href, link.querySelector('img') || link);
        else openSlip(preview.src, preview);
    });

    /* ---------- พลุกระดาษ ---------- */
    function confetti(origin) {
        if (calm.matches) return;
        const canvas = document.createElement('canvas');
        canvas.className = 'confetti';
        const ratio = Math.min(devicePixelRatio || 1, 2);
        canvas.width = innerWidth * ratio;
        canvas.height = innerHeight * ratio;
        document.body.append(canvas);
        const pen = canvas.getContext('2d');
        pen.scale(ratio, ratio);

        const box = origin.getBoundingClientRect();
        const colors = ['#8b5cf6', '#c026d3', '#ec4899', '#fbbf24', '#34d399'];
        const pieces = Array.from({ length: 90 }, (_, i) => {
            const angle = -Math.PI / 2 + (Math.random() - 0.5) * 2.2, speed = 260 + Math.random() * 420;
            return { x: box.left + box.width / 2, y: box.top + box.height / 2, vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed,
                w: 6 + Math.random() * 5, h: 4 + Math.random() * 4, turn: Math.random() * 6, spin: (Math.random() - 0.5) * 14, color: colors[i % colors.length] };
        });
        const start = performance.now(), life = 2200;
        let last = start;
        (function frame(now) {
            const step = Math.min(Math.max(now - last, 0) / 1000, 0.04), age = now - start;
            last = now;
            pen.clearRect(0, 0, innerWidth, innerHeight);
            pen.globalAlpha = Math.max(0, Math.min(1, (life - age) / 600));
            for (const p of pieces) {
                p.vx *= 1 - 1.4 * step;
                p.vy = p.vy * (1 - 1.4 * step) + 900 * step;
                p.x += p.vx * step;
                p.y += p.vy * step;
                p.turn += p.spin * step;
                pen.save();
                pen.translate(p.x, p.y);
                pen.rotate(p.turn);
                pen.scale(1, Math.cos(p.turn * 1.7));
                pen.fillStyle = p.color;
                pen.fillRect(-p.w / 2, -p.h / 2, p.w, p.h);
                pen.restore();
            }
            if (age < life) requestAnimationFrame(frame);
            else canvas.remove();
        })(start);
    }

    /* ---------- กล่องถามยืนยัน ---------- */
    // ใส่ data-confirm ที่ปุ่ม ฟอร์ม หรือลิงก์ บรรทัดแรกเป็นคำถาม บรรทัดต่อไปเป็นคำอธิบาย
    let askBox, asking = false;

    function ask(message, { ok = 'ยืนยัน', danger = false, cancel = true } = {}) {
        if (!askBox) {
            askBox = document.createElement('dialog');
            askBox.className = 'ask';
            askBox.setAttribute('role', 'alertdialog');
            askBox.setAttribute('aria-labelledby', 'ask_title');
            askBox.setAttribute('aria-describedby', 'ask_note');
            askBox.innerHTML = '<div class="ask-body"><span class="ask-icon" aria-hidden="true"></span><h2 id="ask_title"></h2><p id="ask_note"></p>'
                + '<div class="ask-buttons"><button type="button" class="btn-secondary">ไม่ใช่</button><button type="button" class="ask-ok"></button></div></div>';
            const [no, yes] = askBox.querySelectorAll('button');
            no.addEventListener('click', () => askBox.close());
            yes.addEventListener('click', () => askBox.close('ok'));
            askBox.addEventListener('click', event => { if (event.target === askBox) askBox.close(); }); // กดพื้นที่นอกกล่อง
            document.body.append(askBox);
        }
        if (asking) return Promise.resolve(false);
        asking = true;
        const [title, ...note] = message.split('\n');
        const [no, yes] = askBox.querySelectorAll('button');
        askBox.querySelector('h2').textContent = title;
        askBox.querySelector('p').textContent = note.join(' ');
        askBox.querySelector('.ask-icon').textContent = cancel && !danger ? '?' : '!';
        askBox.classList.toggle('is-danger', danger);
        no.hidden = !cancel;
        yes.textContent = ok;
        yes.className = 'ask-ok ' + (danger ? 'btn-danger' : 'btn-primary');
        askBox.returnValue = '';
        askBox.showModal();
        (danger ? no : yes).focus(); // เรื่องลบ ให้กด Enter แล้วไม่ลบ
        return new Promise(resolve => askBox.addEventListener('close', () => {
            asking = false;
            resolve(askBox.returnValue === 'ok');
        }, { once: true }));
    }
    window.ask = ask;
    window.tell = message => ask(message, { ok: 'ตกลง', cancel: false });

    // คำบนปุ่มยืนยันใช้คำเดียวกับปุ่มที่กดมา
    const askFor = (source, message) => ask(message, {
        ok: source?.dataset.ok || source?.textContent.trim() || 'ยืนยัน',
        danger: !!source?.matches('.btn-delete, .btn-danger, .btn-reject'),
    });

    document.addEventListener('click', async event => {
        const link = event.target.closest('a[data-confirm]');
        if (!link) return;
        event.preventDefault();
        if (await askFor(link, link.dataset.confirm)) location.href = link.href;
    });

    /* ---------- เซ็นชื่อ ---------- */
    function startSign() {
        const box = document.getElementById('sign_box');
        if (!box) return;
        const form = box.querySelector('form'), canvas = box.querySelector('canvas'), note = box.querySelector('.sign-error'), pen = canvas.getContext('2d');
        let lines = [], saving = false;

        function draw() {
            pen.clearRect(0, 0, canvas.width, canvas.height);
            pen.strokeStyle = pen.fillStyle = '#1b2a7a';
            pen.lineWidth = 7;
            pen.lineCap = pen.lineJoin = 'round';
            for (const line of lines) {
                pen.beginPath();
                if (line.length === 1) { pen.arc(...line[0], 4, 0, 7); pen.fill(); continue; } // จุด
                pen.moveTo(...line[0]);
                for (let i = 1; i < line.length - 1; i++) pen.quadraticCurveTo(...line[i], (line[i][0] + line[i + 1][0]) / 2, (line[i][1] + line[i + 1][1]) / 2);
                pen.lineTo(...line.at(-1));
                pen.stroke();
            }
        }
        function clear() { lines = []; note.textContent = ''; draw(); }
        const point = event => {
            const area = canvas.getBoundingClientRect();
            return [(event.clientX - area.left) * canvas.width / area.width, (event.clientY - area.top) * canvas.height / area.height];
        };
        // ตัดขอบว่างออก ลายเซ็นจะได้ใหญ่พอดีช่อง
        function picture() {
            const xs = lines.flat().map(p => p[0]), ys = lines.flat().map(p => p[1]), pad = 8;
            const left = Math.max(0, Math.min(...xs) - pad), top = Math.max(0, Math.min(...ys) - pad);
            const cut = document.createElement('canvas');
            cut.width = Math.ceil(Math.min(canvas.width, Math.max(...xs) + pad) - left);
            cut.height = Math.ceil(Math.min(canvas.height, Math.max(...ys) + pad) - top);
            cut.getContext('2d').drawImage(canvas, -left, -top);
            return cut.toDataURL('image/png');
        }
        const drawn = () => lines.reduce((sum, line) => sum + line.slice(1).reduce((s, p, i) => s + Math.hypot(p[0] - line[i][0], p[1] - line[i][1]), 0), 0);

        let current = null;
        canvas.addEventListener('pointerdown', event => {
            if (!event.isPrimary || event.button) return;
            event.preventDefault();
            canvas.setPointerCapture(event.pointerId);
            note.textContent = '';
            lines.push(current = [point(event)]);
            draw();
        });
        canvas.addEventListener('pointermove', event => {
            if (!current || !event.isPrimary) return;
            current.push(point(event));
            draw();
        });
        for (const name of ['pointerup', 'pointercancel']) canvas.addEventListener(name, () => { current = null; });

        document.addEventListener('click', event => { if (event.target.closest('[data-sign-open]')) { clear(); box.showModal(); } });
        box.querySelector('[data-sign-clear]').addEventListener('click', clear);
        box.querySelector('[data-sign-close]').addEventListener('click', () => box.close());

        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (saving) return;
            if (drawn() < 200) { note.textContent = 'กรุณาเซ็นชื่อในกรอบก่อน'; return; }
            saving = true;
            const image = picture(), data = new FormData(form);
            data.set('signature', image);
            try {
                const { error } = await (await fetch(location.href, { method: 'POST', body: data })).json();
                if (error) note.textContent = error;
                else {
                    // หน้าแอดมินไม่โหลดใหม่ วันที่และไฟล์ที่เลือกไว้จะได้ไม่หาย
                    const shown = document.querySelector('[data-sign-img]');
                    if (!shown) return location.reload();
                    shown.src = image;
                    shown.hidden = false;
                    document.querySelector('[data-sign-open]').textContent = 'เปลี่ยนลายเซ็น';
                    box.close();
                }
            } catch { note.textContent = 'บันทึกไม่สำเร็จ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง'; }
            saving = false;
        });
    }

    /* ---------- อัปเดตข้อมูลอัตโนมัติ ---------- */
    // ดึงหน้าเดิมใหม่ทุก 5 วินาที แล้วเปลี่ยนเฉพาะกล่องที่มี data-live และเนื้อหาเปลี่ยนจริง
    const LIVE_EVERY = 5000;
    const LIVE_HIDDEN = 60000; // ตอนเปิดแท็บอื่นอยู่ ดึงนาทีละครั้งพอให้ตัวเลขที่ชื่อแท็บใหม่อยู่เสมอ

    function startLive() {
        const shown = new Map([...document.querySelectorAll('[data-live]')].map(box => [box.dataset.live, box.innerHTML]));
        if (!shown.size) return;
        let timer, busy = false, stopped = false;

        async function update() {
            if (busy || stopped) return;
            clearTimeout(timer);
            busy = true;
            try {
                const response = await fetch(location.href, { headers: { 'X-Live': '1' }, cache: 'no-store', signal: AbortSignal.timeout(10000) });
                if (response.status === 401) return location.reload(); // บัญชีถูกปิด
                if (response.redirected) stopped = true; // ออกจากระบบไปแล้ว
                else if (response.ok && !asking) { // กำลังถามยืนยันอยู่ อย่าเพิ่งเปลี่ยนปุ่มที่กดมา
                    const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
                    for (const box of document.querySelectorAll('[data-live]')) {
                        const html = fresh.querySelector(`[data-live="${box.dataset.live}"]`)?.innerHTML;
                        if (html === undefined || html === shown.get(box.dataset.live)) continue;
                        shown.set(box.dataset.live, html);
                        const top = box.querySelector('.scroll-box')?.scrollTop;
                        box.innerHTML = html;
                        if (top) box.querySelector('.scroll-box')?.scrollTo(0, top); // เลื่อนดูอยู่ ให้อยู่ที่เดิม
                    }
                    if (fresh.title && fresh.title !== document.title) {
                        document.title = fresh.title;
                        syncBadge();
                    }
                }
            } catch { /* เน็ตสะดุด ลองใหม่รอบหน้า */ }
            busy = false;
            if (!stopped) timer = setTimeout(update, document.hidden ? LIVE_HIDDEN : LIVE_EVERY);
        }

        document.addEventListener('visibilitychange', () => { if (!document.hidden) update(); });
        addEventListener('pageshow', event => { if (event.persisted) { busy = false; update(); } }); // กดย้อนกลับมา
        if (performance.getEntriesByType('navigation')[0]?.type === 'back_forward') update();
        else timer = setTimeout(update, LIVE_EVERY);
    }

    // กดปุ่มบันทึกรัวๆ ให้ส่งฟอร์มแค่ครั้งเดียว
    const sent = new Set();
    const agreed = new Set(); // ฟอร์มที่เพิ่งกดยืนยัน
    document.addEventListener('submit', event => {
        const form = event.target, button = event.submitter;
        if (event.defaultPrevented) return;
        const message = button?.dataset.confirm || form.dataset.confirm;
        if (message && !agreed.has(form)) {
            event.preventDefault();
            askFor(button, message).then(yes => {
                if (!yes) return;
                agreed.add(form);
                form.requestSubmit(button);
                agreed.delete(form);
            });
            return;
        }
        if (form.method !== 'post') return;
        if (sent.has(form)) return event.preventDefault();
        sent.add(form);
        setTimeout(() => sent.delete(form), 15000); // เน็ตหลุดหรือกดหยุดโหลด ให้ลองใหม่ได้
    });
    addEventListener('pageshow', () => sent.clear()); // กดย้อนกลับมาแก้แล้วส่งใหม่ได้

    /* ---------- แอปบนหน้าจอโฮม: เลขบนไอคอน และแจ้งเตือนแบบ push ---------- */
    // มือถือใช้ได้เมื่อเปิดเว็บผ่าน HTTPS (คอมใช้ localhost ทดสอบได้)
    const pushMeta = document.querySelector('meta[name="hd-push"]');
    const canPush = isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    const standalone = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const store = { get: key => { try { return localStorage.getItem(key); } catch { return null; } }, set: (key, value) => { try { localStorage.setItem(key, value); } catch {} } };

    // เลขบนไอคอน = ตัวเลขหน้าชื่อแท็บของหน้าแดชบอร์ด เช่น (3) แดชบอร์ดผู้เช่า
    function syncBadge() {
        if (!document.querySelector('meta[name="hd-badge"]') || !('setAppBadge' in navigator)) return;
        const count = parseInt(document.title.match(/^\((\d+)\+?\)/)?.[1] || '0', 10);
        (count ? navigator.setAppBadge(count) : navigator.clearAppBadge()).catch(() => {});
    }

    // ตัวรับแจ้งเตือนเบื้องหลัง (sw.js) ถ้าโหลดไม่ได้ เช่นลืมคัดลอกไฟล์ขึ้นเซิร์ฟเวอร์ จะรู้ภายใน 10 วินาที
    const swReady = isSecureContext && 'serviceWorker' in navigator ? navigator.serviceWorker.register('sw.js').then(() => navigator.serviceWorker.ready) : null;
    swReady?.catch(() => {});
    const pushError = (code, detail = '') => Object.assign(new Error(code), { code, detail });
    const pushPost = async body => {
        let response;
        try {
            response = await fetch('push_subscribe.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-HD-Push': '1' }, body: JSON.stringify(body) });
        } catch {
            throw pushError('network');
        }
        const reply = await response.json().catch(() => ({}));
        if (response.status === 401) throw pushError('login');
        if (response.status === 422) throw pushError('endpoint');
        if (!response.ok && response.status !== 429) throw pushError('server', 'HTTP ' + response.status);
        return reply;
    };
    async function pushRegistration() {
        if (!swReady) throw pushError('sw');
        return Promise.race([swReady, new Promise((_, reject) => setTimeout(reject, 10000))]).catch(() => { throw pushError('sw'); });
    }

    const keyBytes = text => Uint8Array.from(atob(text.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
    const keyText = buffer => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

    // ขอที่อยู่รับแจ้งเตือนของเครื่องนี้ แล้วส่งให้เว็บ (ส่งใหม่เฉพาะตอนล็อกอินใหม่ เปลี่ยนรหัส หรือที่อยู่เปลี่ยน)
    async function syncPush(force = false) {
        const registration = await pushRegistration();
        let subscription = await registration.pushManager.getSubscription();
        if (subscription && keyText(subscription.options.applicationServerKey || new ArrayBuffer(0)) !== pushMeta.content) {
            await subscription.unsubscribe(); // กุญแจของเว็บเปลี่ยน ต้องขอใหม่
            subscription = null;
        }
        try {
            subscription ??= await Promise.race([registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(pushMeta.content) }),
                new Promise((_, reject) => setTimeout(() => reject(new DOMException('หมดเวลา', 'TimeoutError')), 45000))]);
        } catch (error) {
            throw Notification.permission === 'denied' ? pushError('denied') : pushError('subscribe', error.name || '');
        }
        const mark = pushMeta.dataset.sync + ' ' + subscription.endpoint;
        if (!force && store.get('hd-push') === mark) return subscription;
        if ((await pushPost(subscription.toJSON())).ok !== true) throw pushError('server');
        store.set('hd-push', mark);
        return subscription;
    }

    // ปุ่ม "การแจ้งเตือน" บนแถบด้านบนของหน้าแรก กดแล้วเห็นสถานะของเครื่องนี้ สาเหตุที่ใช้ไม่ได้ และปุ่มส่งทดสอบ
    const browserName = /Edg\//.test(navigator.userAgent) ? 'Edge' : /SamsungBrowser/.test(navigator.userAgent) ? 'Samsung Internet' : /Firefox\//.test(navigator.userAgent) ? 'Firefox'
        : /CriOS|Chrome\//.test(navigator.userAgent) ? 'Chrome' : /Safari\//.test(navigator.userAgent) ? 'Safari' : 'เบราว์เซอร์';
    const isMobile = isIos || /Android/.test(navigator.userAgent);
    const unblockSteps = () => isIos
        ? ['เปิดแอปการตั้งค่า (Settings) ของ iPhone', 'แตะการแจ้งเตือน (Notifications) แล้วแตะ HoraDorm', 'เปิดอนุญาตการแจ้งเตือน แล้วกลับมาที่แอปนี้']
        : isMobile
            ? ['แตะไอคอนหน้าช่องที่อยู่เว็บ (แม่กุญแจหรือปุ่มตั้งค่า)', 'แตะสิทธิ์ หรือการอนุญาต แล้วแตะการแจ้งเตือน', 'เลือกอนุญาต แล้วกด "ตรวจอีกครั้ง"']
            : ['คลิกไอคอนหน้าช่องที่อยู่เว็บ (แม่กุญแจหรือปุ่มตั้งค่า)', 'ที่หัวข้อการแจ้งเตือน (Notifications) เลือกอนุญาต (Allow)',
                ...(browserName === 'Edge' || browserName === 'Chrome' ? [`หรือพิมพ์ ${browserName === 'Edge' ? 'edge' : 'chrome'}://settings/content/notifications ในช่องที่อยู่ แล้วเพิ่ม ${location.origin} ในหัวข้อ Allow`] : []),
                'กด "ตรวจอีกครั้ง"'];
    const osTip = () => isIos ? 'การตั้งค่า > การแจ้งเตือน > HoraDorm' : isMobile ? `การตั้งค่าเครื่อง > การแจ้งเตือน > ${browserName}` : `Settings ของ Windows > System > Notifications > ${browserName === 'เบราว์เซอร์' ? 'เบราว์เซอร์ที่ใช้' : browserName === 'Edge' ? 'Microsoft Edge' : browserName}`;

    const PUSH_FAIL = {
        sw: 'โหลดตัวรับแจ้งเตือน (ไฟล์ sw.js) ของเว็บไม่ได้',
        subscribe: `${browserName} ขอที่อยู่รับแจ้งเตือนไม่สำเร็จ อาจเพราะเน็ตกั้นการเชื่อมต่อระบบแจ้งเตือน หรือเบราว์เซอร์ปิดระบบนี้ไว้`,
        network: 'ติดต่อเว็บไม่ได้ ตรวจอินเทอร์เน็ตแล้วลองใหม่',
        login: 'หมดเวลาเข้าสู่ระบบ กรุณาเข้าสู่ระบบใหม่',
        endpoint: `เบราว์เซอร์นี้ใช้ระบบแจ้งเตือนที่เว็บไม่รู้จัก ลองใช้ Chrome, Edge, Firefox หรือ Safari`,
        server: 'เว็บบันทึกเครื่องนี้ไม่สำเร็จ',
        denied: 'เบราว์เซอร์บล็อกการแจ้งเตือนของเว็บนี้',
        missing: 'เว็บยังไม่มีเครื่องนี้ในรายชื่อรับแจ้งเตือน',
        expired: 'ที่อยู่รับแจ้งเตือนของเครื่องนี้หมดอายุ',
        config: 'เซิร์ฟเวอร์ยังไม่มีกุญแจสำหรับส่งแจ้งเตือน',
        php: 'เซิร์ฟเวอร์ยังส่งแจ้งเตือนไม่ได้ (PHP ไม่มี curl หรือ openssl)',
        vapid: 'ระบบแจ้งเตือนไม่ยอมรับกุญแจของเว็บ',
        service: 'ระบบแจ้งเตือนของเบราว์เซอร์ไม่รับข้อความ',
        wait: 'เพิ่งส่งทดสอบไป รอสักครู่แล้วลองใหม่',
    };
    // สิ่งที่ผู้เช่าทำเองไม่ได้ ให้บอกหอพัก ส่วนเจ้าของหอได้คำแนะนำสำหรับแก้ที่เซิร์ฟเวอร์
    const SERVER_FIX = {
        sw: 'ตรวจว่าไฟล์ sw.js อยู่ในโฟลเดอร์เดียวกับหน้าเว็บบนเซิร์ฟเวอร์ และเปิดได้',
        config: 'ตรวจว่า PHP เขียนไฟล์ push_config.php ในโฟลเดอร์เว็บได้ หรือดู error log ของเซิร์ฟเวอร์',
        php: 'เปิด extension curl และ openssl ใน php.ini แล้วรีสตาร์ตเว็บเซิร์ฟเวอร์',
        network: 'ถ้าเว็บเปิดได้ปกติ แปลว่าเซิร์ฟเวอร์ส่งออกไปหาระบบแจ้งเตือนไม่ได้ ตรวจว่าเซิร์ฟเวอร์ออกอินเทอร์เน็ตทาง HTTPS ได้ และดู error log',
        vapid: 'ไฟล์ push_config.php ถูกเปลี่ยน ให้กด "ลงทะเบียนเครื่องนี้ใหม่"',
        service: 'ดูรายละเอียดใน error log ของเซิร์ฟเวอร์ (บรรทัดที่ขึ้นต้นด้วย Push:)',
    };

    function pushPanel() {
        const nav = document.querySelector('.navbar .nav-links');
        const main = document.querySelector('meta[name="hd-push-panel"]') && document.querySelector('main, .container');
        if (!pushMeta || !nav || !main) return;
        const owner = pushMeta.dataset.role === 'owner';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'push-toggle';
        button.setAttribute('aria-expanded', 'false');
        button.setAttribute('aria-controls', 'push-panel');
        button.innerHTML = '<span class="push-bell" aria-hidden="true">🔔</span><span class="push-label">การแจ้งเตือน</span><span class="push-chip"></span>';
        nav.prepend(button);
        const panel = document.createElement('section');
        panel.id = 'push-panel';
        panel.className = 'push-panel';
        panel.hidden = true;
        panel.setAttribute('aria-label', 'การแจ้งเตือนบนเครื่องนี้');
        const after = [...main.children].filter(element => element.matches('.alert')).pop();
        after ? after.after(panel) : main.prepend(panel);

        let busy = false;
        const open = show => {
            panel.hidden = !show;
            button.setAttribute('aria-expanded', String(show));
        };
        button.addEventListener('click', () => {
            open(panel.hidden);
            if (!panel.hidden) panel.querySelector('button')?.focus({ preventScroll: true });
        });

        // tone: on = ใช้ได้, off = ยังไม่เปิด, bad = ติดปัญหา
        function render({ tone, chip, title, text, steps = [], actions = [], note = '' }) {
            button.dataset.tone = tone;
            button.querySelector('.push-chip').textContent = chip;
            button.setAttribute('aria-label', 'การแจ้งเตือน: ' + chip);
            panel.dataset.tone = tone;
            panel.innerHTML = '<div class="push-head"><span class="push-icon" aria-hidden="true"></span><div><strong></strong><p></p></div></div>'
                + (steps.length ? '<ol class="push-steps"></ol>' : '') + '<p class="push-note" role="status"></p><div class="push-actions"></div>';
            panel.querySelector('.push-icon').textContent = tone === 'on' ? '✓' : tone === 'bad' ? '!' : '•';
            panel.querySelector('strong').textContent = title;
            panel.querySelector('.push-head p').textContent = text;
            for (const step of steps) panel.querySelector('ol').append(Object.assign(document.createElement('li'), { textContent: step }));
            panel.querySelector('.push-note').textContent = note;
            for (const [label, run, primary] of actions) {
                const action = Object.assign(document.createElement('button'), { type: 'button', className: primary ? 'btn-primary' : 'btn-secondary', textContent: label });
                action.addEventListener('click', async () => {
                    if (busy) return;
                    busy = true;
                    panel.querySelectorAll('.push-actions button').forEach(b => { b.disabled = true; });
                    panel.querySelector('.push-note').textContent = 'กำลังทำงาน…';
                    try { await run(); } finally { busy = false; }
                    panel.querySelector('.push-actions button')?.focus({ preventScroll: true });
                });
                panel.querySelector('.push-actions').append(action);
            }
        }

        const failText = error => {
            const code = error?.code || 'server';
            const fix = SERVER_FIX[code];
            return (PUSH_FAIL[code] || PUSH_FAIL.server) + (error?.detail ? ` (${error.detail})` : '') + (fix ? (owner ? ' — ' + fix : ' กรุณาแจ้งหอพัก') : '');
        };
        const failState = error => {
            if (error?.code === 'denied') return state();
            if (error?.code === 'login') return render({ tone: 'bad', chip: 'ต้องเข้าสู่ระบบ', title: 'หมดเวลาเข้าสู่ระบบ', text: PUSH_FAIL.login, actions: [['เข้าสู่ระบบใหม่', () => location.reload(), true]] });
            render({ tone: 'bad', chip: 'มีปัญหา', title: 'ลงทะเบียนเครื่องนี้ไม่สำเร็จ', text: failText(error), actions: [['ลองอีกครั้ง', turnOn, true]] });
        };

        async function turnOn() {
            store.set('hd-push-off', '');
            if (Notification.permission === 'default' && await Notification.requestPermission() !== 'granted') return state();
            if (Notification.permission !== 'granted') return state();
            try {
                await syncPush(true);
                showOn('เปิดแล้ว ลองกด "ส่งทดสอบ" ได้เลย');
            } catch (error) {
                failState(error);
            }
        }

        async function turnOff() {
            try {
                const subscription = await (await pushRegistration()).pushManager.getSubscription();
                if (subscription) {
                    await pushPost({ endpoint: subscription.endpoint, remove: true });
                    await subscription.unsubscribe();
                }
                store.set('hd-push-off', '1');
                store.set('hd-push', '');
                state();
            } catch (error) {
                showOn('ปิดไม่สำเร็จ: ' + failText(error));
            }
        }

        async function sendTest() {
            try {
                const subscription = await syncPush();
                let reply = await pushPost({ endpoint: subscription.endpoint, test: true });
                // เว็บไม่มีเครื่องนี้ในรายชื่อ (เช่นถูกลบตอนออกจากระบบที่อื่น) ส่งที่อยู่ให้ใหม่แล้วลองอีกรอบ
                if (reply.reason === 'missing') reply = await pushPost({ endpoint: (await syncPush(true)).endpoint, test: true });
                if (reply.reason === 'expired') {
                    await subscription.unsubscribe();
                    await syncPush(true);
                    return showOn('ที่อยู่รับแจ้งเตือนเดิมหมดอายุ ลงทะเบียนเครื่องนี้ใหม่แล้ว รอ 10 วินาที แล้วกด "ส่งทดสอบ" อีกครั้ง');
                }
                if (reply.ok) return showOn(`ส่งแล้ว แจ้งเตือนควรเด้งภายในไม่กี่วินาที ถ้าไม่เห็น ให้ตรวจว่าเปิดการแจ้งเตือนของ ${browserName} ที่ ${osTip()} และปิดโหมดห้ามรบกวน`);
                showOn('ส่งทดสอบไม่สำเร็จ: ' + failText({ code: reply.reason || 'server', detail: reply.code ? 'รหัส ' + reply.code : '' }), true);
            } catch (error) {
                if (error.code === 'denied' || error.code === 'login') return failState(error);
                showOn('ส่งทดสอบไม่สำเร็จ: ' + failText(error), true);
            }
        }

        function showOn(note = '', trouble = false) {
            const actions = [['ส่งทดสอบ', sendTest, true]];
            if (trouble) actions.push(['ลงทะเบียนเครื่องนี้ใหม่', async () => {
                try {
                    await (await (await pushRegistration()).pushManager.getSubscription())?.unsubscribe();
                    await syncPush(true);
                    showOn('ลงทะเบียนใหม่แล้ว ลองกด "ส่งทดสอบ" อีกครั้ง');
                } catch (error) {
                    failState(error);
                }
            }]);
            actions.push(['ปิดบนเครื่องนี้', turnOff]);
            render({ tone: 'on', chip: 'เปิดอยู่', title: 'เปิดการแจ้งเตือนบนเครื่องนี้แล้ว',
                text: owner ? 'สลิปใหม่ แจ้งซ่อม และลายเซ็นผู้เช่าจะเด้งเตือนที่เครื่องนี้ แม้ไม่ได้เปิดเว็บ' : 'บิลใหม่ ผลตรวจสลิป ประกาศ และบิลใกล้ครบกำหนดจะเด้งเตือนที่เครื่องนี้ แม้ไม่ได้เปิดเว็บ',
                actions, note });
        }

        function state() {
            const recheck = ['ตรวจอีกครั้ง', () => location.reload()];
            if (pushMeta.dataset.error || !pushMeta.content) return render({ tone: 'bad', chip: 'ใช้ไม่ได้', title: 'เว็บยังส่งแจ้งเตือนไม่ได้', text: failText({ code: 'config' }), actions: [recheck] });
            if (!isSecureContext) return render({ tone: 'bad', chip: 'ใช้ไม่ได้', title: 'ต้องเปิดเว็บผ่าน https://',
                text: `ตอนนี้เปิดเว็บที่ ${location.origin} ซึ่งเป็น http:// เบราว์เซอร์ไม่ยอมให้เว็บแบบนี้ส่งแจ้งเตือน`,
                steps: owner ? ['เปิดเว็บด้วยที่อยู่ที่ขึ้นต้นด้วย https:// (เว็บที่ฝากโฮสต์ไว้)', 'ถ้าทดสอบบนคอมเครื่องที่ตั้งเว็บ ใช้ http://localhost/ แทนเลข IP ได้'] : ['เปิดเว็บหอพักด้วยที่อยู่ที่ขึ้นต้นด้วย https:// ถ้าไม่ทราบ ให้สอบถามหอพัก'] });
            if (!canPush && isIos && !standalone) return render({ tone: 'off', chip: 'ยังไม่ติดตั้ง', title: 'ติดตั้งแอปก่อน จึงรับแจ้งเตือนได้',
                text: 'iPhone และ iPad รับแจ้งเตือนจากเว็บได้เมื่อเปิดจากไอคอนบนหน้าจอโฮม (iOS 16.4 ขึ้นไป)',
                steps: ['เปิดเว็บนี้ใน Safari แล้วแตะปุ่มแชร์ (สี่เหลี่ยมมีลูกศรชี้ขึ้น)', 'เลือก "เพิ่มไปยังหน้าจอโฮม"', 'เปิด HoraDorm จากไอคอนบนหน้าจอโฮม แล้วกดปุ่มการแจ้งเตือนอีกครั้ง'] });
            if (!canPush) return render({ tone: 'bad', chip: 'ไม่รองรับ', title: 'เบราว์เซอร์นี้รับแจ้งเตือนจากเว็บไม่ได้',
                text: isIos ? 'อัปเดต iPhone เป็น iOS 16.4 ขึ้นไป แล้วเปิดจากไอคอนบนหน้าจอโฮม' : 'ลองเปิดเว็บด้วย Chrome, Edge, Firefox หรือ Safari รุ่นใหม่' });
            if (Notification.permission === 'denied') return render({ tone: 'bad', chip: 'ถูกบล็อก', title: `${browserName} บล็อกการแจ้งเตือนของเว็บนี้`,
                text: 'เว็บขออนุญาตซ้ำเองไม่ได้ ต้องเปิดในการตั้งค่าของเบราว์เซอร์ตามขั้นตอนนี้', steps: unblockSteps(), actions: [[...recheck, true]] });
            if (Notification.permission === 'default') return render({ tone: 'off', chip: 'ยังไม่เปิด', title: 'รับแจ้งเตือนบนเครื่องนี้',
                text: owner ? 'สลิปใหม่ แจ้งซ่อม และลายเซ็นผู้เช่าจะเด้งเตือนทันที แม้ไม่ได้เปิดเว็บ' : 'บิลใหม่ ผลตรวจสลิป ประกาศ และบิลใกล้ครบกำหนดจะเด้งเตือนทันที แม้ไม่ได้เปิดเว็บ',
                note: 'กดปุ่มด้านล่าง แล้วเลือก "อนุญาต" (Allow) ที่เบราว์เซอร์ถาม',
                actions: [['เปิดการแจ้งเตือน', turnOn, true], ['ไว้ทีหลัง', () => { store.set('hd-push-later', Date.now()); open(false); button.focus(); }]] });
            if (store.get('hd-push-off') === '1') return render({ tone: 'off', chip: 'ปิดอยู่', title: 'ปิดการแจ้งเตือนบนเครื่องนี้ไว้',
                text: 'เครื่องนี้จะไม่ได้รับแจ้งเตือนจนกว่าจะเปิดอีกครั้ง', actions: [['เปิดการแจ้งเตือน', turnOn, true]] });
            render({ tone: 'off', chip: 'กำลังตรวจ', title: 'กำลังตรวจการแจ้งเตือนบนเครื่องนี้', text: 'รอสักครู่…' });
            syncPush().then(() => showOn(), failState);
        }

        state();
        // ยังไม่เคยถาม: เปิดกล่องไว้ให้เห็น (ปิดได้ 7 วันด้วย "ไว้ทีหลัง")
        if (button.dataset.tone === 'off' && (window.Notification?.permission === 'default' || (!canPush && isIos)) && Date.now() - Number(store.get('hd-push-later') || 0) > 7 * 86400000) open(true);
    }

    function startApp() {
        syncBadge();
        const panelPage = document.querySelector('meta[name="hd-push-panel"]');
        // หน้าแรกตรวจเองผ่านปุ่มการแจ้งเตือน หน้าอื่นส่งที่อยู่ให้เงียบๆ ถ้าอนุญาตไว้แล้ว
        if (!panelPage && pushMeta?.content && canPush && Notification.permission === 'granted' && store.get('hd-push-off') !== '1') syncPush().catch(() => {});
        pushPanel();
    }

    document.addEventListener('DOMContentLoaded', () => {
        addThemeToggle();
        startApp();
        startLive();
        startSign();
        const paid = document.querySelector('[data-confetti]');
        if (paid) setTimeout(() => confetti(paid), 350);
    });
})();
