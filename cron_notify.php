<?php
// งานแจ้งเตือนตามเวลา ให้ cron ของโฮสต์รันทุก 15 นาที เช่น
//   */15 * * * * php /home/USER/public_html/cron_notify.php
// ถ้าโฮสต์ไม่มี cron ระบบยังทำงานได้ แต่จะส่งเมื่อมีคนเปิดหน้าแดชบอร์ด
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
const NO_SESSION = true;
require __DIR__ . '/config.php';
require __DIR__ . '/ui.php';
require __DIR__ . '/push.php';

$done = runPushJobs($pdo);
@touch(__DIR__ . '/uploads/.push_tick');
echo date('Y-m-d H:i:s') . " ประกาศ {$done['news']} · ใกล้ครบกำหนด {$done['due']} · เลยกำหนด {$done['late']}\n";
