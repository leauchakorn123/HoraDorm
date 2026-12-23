<?php
require 'config.php';
require 'ui.php';
requireTenant();

$stmt = $pdo->prepare("SELECT a.*, " . NEWS_UNREAD . " AS IsNew " . NEWS_FOR_TENANT . " ORDER BY a.PublishAt DESC, a.AnnouncementID DESC");
$stmt->execute([$_SESSION['user_id']]);
$announcements = $stmt->fetchAll();

// เปิดอ่านแล้ว ป้ายเขียวบนแดชบอร์ดจะหายไป (จำถึงประกาศล่าสุดที่แสดงในหน้านี้)
if (array_filter($announcements, fn($a) => $a['IsNew'])) {
    $pdo->prepare("UPDATE users SET AnnouncementsSeenAt = ? WHERE UserID = ?")->execute([$announcements[0]['PublishAt'], $_SESSION['user_id']]);
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ประกาศ | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <a href="tenant_dashboard.php">← แดชบอร์ด</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <main class="container medium">
        <div class="page-title">
            <h1>ประกาศจากหอพัก</h1>
            <p>ห้อง <strong><?= htmlspecialchars($_SESSION['username'] ?? '-') ?></strong></p>
        </div>

        <?php if ($announcements): ?>
        <div class="card">
            <ul class="doc-list">
                <?php foreach ($announcements as $a): ?>
                <li class="doc-row">
                    <span class="doc-icon" aria-hidden="true">📢</span>
                    <div class="doc-info">
                        <div class="repair-head"><strong><?= htmlspecialchars($a['Title']) ?></strong><?php if ($a['IsNew']): ?><span class="badge status-done">ใหม่</span><?php endif; ?></div>
                        <span class="repair-detail"><?= htmlspecialchars($a['Content']) ?></span>
                        <small><?= newsTime($a['PublishAt']) ?><?= $a['UserID'] ? ' · ส่งถึงห้องของคุณ' : '' ?></small>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php else: ?>
        <div class="empty"><strong>ยังไม่มีประกาศ</strong>เมื่อหอพักส่งประกาศ จะแสดงที่นี่</div>
        <?php endif; ?>
    </main>
</body>
</html>
