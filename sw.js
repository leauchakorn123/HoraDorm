// ตัวรับแจ้งเตือนของ HoraDorm ทำงานเบื้องหลังแม้ปิดแอปอยู่: แสดงแจ้งเตือนและเลขบนไอคอนแอป
const SCOPE = self.registration.scope;

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));

// เปิดได้เฉพาะหน้าในเว็บนี้
const pageUrl = url => {
    try {
        const target = new URL(url || './', SCOPE);
        return target.origin === self.location.origin ? target.href : SCOPE;
    } catch {
        return SCOPE;
    }
};

self.addEventListener('push', event => {
    let data = {};
    try { data = event.data ? event.data.json() : {}; } catch { /* ข้อความเสีย ก็ยังต้องแสดงแจ้งเตือน */ }
    const jobs = [self.registration.showNotification(data.title || 'HoraDorm', {
        body: data.body || 'มีเรื่องใหม่ แตะเพื่อดู',
        icon: 'assets/icons/icon-192.png',
        badge: 'assets/icons/badge-96.png',
        tag: data.tag || undefined,
        renotify: !!data.tag,
        lang: 'th',
        data: { url: pageUrl(data.url) },
    })];
    if ('setAppBadge' in navigator && Number.isInteger(data.badge)) {
        jobs.push((data.badge > 0 ? navigator.setAppBadge(data.badge) : navigator.clearAppBadge()).catch(() => {}));
    }
    event.waitUntil(Promise.all(jobs));
});

// แตะแจ้งเตือน: ใช้หน้าต่างที่เปิดอยู่แล้วถ้ามี
self.addEventListener('notificationclick', event => {
    event.notification.close();
    const url = pageUrl(event.notification.data?.url);
    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const open = windows.find(client => client.url.startsWith(SCOPE));
        if (open) {
            await open.focus();
            try { return await open.navigate(url); } catch { /* หน้าเก่ายังไม่อยู่ในการดูแลของตัวนี้ */ }
        }
        return self.clients.openWindow(url);
    })());
});

// เบราว์เซอร์เปลี่ยนที่อยู่รับแจ้งเตือนเอง ส่งที่อยู่ใหม่ไปให้เว็บ
self.addEventListener('pushsubscriptionchange', event => {
    event.waitUntil((async () => {
        const key = event.oldSubscription?.options?.applicationServerKey;
        const subscription = event.newSubscription || (key && await self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }));
        if (!subscription) return;
        await fetch('push_subscribe.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-HD-Push': '1' }, body: JSON.stringify(subscription) });
    })().catch(() => {}));
});
