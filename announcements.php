<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireAdmin();

$branchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0;
$branch = requireBranch($pdo, $branchId);

$stmt = $pdo->prepare("SELECT UserID, Username, FirstName, LastName FROM users WHERE AdminID = ? AND BranchID = ? ORDER BY Username");
$stmt->execute([$_SESSION['admin_id'], $branchId]);
$tenants = array_column($stmt->fetchAll(), null, 'UserID');
$tenant = $tenants[(int)($_GET['user_id'] ?? 0)] ?? null; // เข้ามาจากหน้าจัดการห้องของผู้เช่าคนนี้
$pageUrl = "announcements.php?branch_id=$branchId" . ($tenant ? '&user_id=' . $tenant['UserID'] : '');

$success = $_SESSION['flash_success'] ?? '';
$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ข้อความสำเร็จรูป กดแล้วเติมลงฟอร์มให้แก้ต่อ
$templates = [
    'ปิดน้ำซ่อมบำรุง' => ['แจ้งปิดน้ำเพื่อซ่อมบำรุง', "หอพักจะปิดน้ำในวันที่ ... เวลา ... ถึง ... น.\nกรุณาสำรองน้ำไว้ใช้ล่วงหน้า ขออภัยในความไม่สะดวก"],
    'ปิดไฟซ่อมบำรุง' => ['แจ้งปิดไฟเพื่อซ่อมบำรุง', "หอพักจะปิดไฟในวันที่ ... เวลา ... ถึง ... น.\nกรุณาปิดเครื่องใช้ไฟฟ้าก่อนเวลาดังกล่าว"],
    'ครบกำหนดค่าเช่า' => ['แจ้งกำหนดชำระค่าเช่าประจำเดือน', "กรุณาชำระค่าเช่าและส่งสลิปในระบบภายในวันที่ ...\nดูยอดได้ที่เมนูบิล หากชำระแล้วขออภัยมา ณ ที่นี้"],
    'ทำความสะอาด' => ['แจ้งทำความสะอาดพื้นที่ส่วนกลาง', "หอพักจะทำความสะอาดพื้นที่ส่วนกลางในวันที่ ... เวลา ... น.\nกรุณาเก็บของส่วนตัวออกจากทางเดิน"],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['delete_id'])) {
        $stmt = $pdo->prepare("DELETE FROM announcements WHERE AnnouncementID = ? AND BranchID = ?");
        $stmt->execute([(int)$_POST['delete_id'], $branchId]);
        if ($stmt->rowCount()) $_SESSION['flash_success'] = 'ลบประกาศแล้ว';
        else $_SESSION['flash_error'] = 'ไม่พบประกาศที่ต้องการลบ';
        redirect($pageUrl);
    }

    $title = trim($_POST['title'] ?? '');
    $content = trim(str_replace("\r\n", "\n", $_POST['content'] ?? ''));
    $target = $_POST['target'] ?? '';
    $publish = trim($_POST['publish_at'] ?? '');
    $room = $tenants[(int)$target] ?? null;
    $time = $publish === '' ? null : DateTime::createFromFormat('!Y-m-d\TH:i', $publish);

    if ($title === '' || $content === '') $error = 'กรุณากรอกหัวข้อและรายละเอียด';
    elseif (mb_strlen($title, 'UTF-8') > MAX_NEWS_TITLE) $error = 'หัวข้อยาวเกิน ' . MAX_NEWS_TITLE . ' ตัวอักษร';
    elseif (mb_strlen($content, 'UTF-8') > MAX_NEWS_CONTENT) $error = 'รายละเอียดยาวเกิน ' . MAX_NEWS_CONTENT . ' ตัวอักษร';
    elseif ($target !== 'all' && !$room) $error = 'กรุณาเลือกว่าจะส่งถึงใคร';
    elseif ($publish !== '' && (!$time || $time->format('Y-m-d\TH:i') !== $publish)) $error = 'วันและเวลาไม่ถูกต้อง';
    elseif ($time && $time->getTimestamp() < time() - 60) $error = 'เวลาที่ตั้งไว้ผ่านไปแล้ว ถ้าต้องการส่งทันทีให้เว้นว่าง';
    else {
        // เวลาที่ตรงกับนาทีปัจจุบันถือว่าส่งทันที
        $later = $time && $time->getTimestamp() > time();
        $pdo->prepare("INSERT INTO announcements (BranchID, UserID, Title, Content, PublishAt) VALUES (?, ?, ?, ?, COALESCE(?, NOW()))")
            ->execute([$branchId, $target === 'all' ? null : $room['UserID'], $title, $content, $later ? $time->format('Y-m-d H:i:s') : null]);
        if (!$later) notifyAnnouncement($pdo, (int)$pdo->lastInsertId()); // ที่ตั้งเวลาไว้ ส่งตอนถึงเวลา
        $to = $target === 'all' ? 'ผู้เช่าทั้งสาขา' : 'ห้อง ' . $room['Username'];
        $_SESSION['flash_success'] = $later ? "ตั้งเวลาส่งประกาศถึง{$to}แล้ว จะแสดงวันที่ " . newsTime($publish) : "ส่งประกาศถึง{$to}แล้ว";
        redirect($pageUrl);
    }
}

$stmt = $pdo->prepare("SELECT a.*, u.Username, a.PublishAt > NOW() AS Waiting FROM announcements a LEFT JOIN users u ON u.UserID = a.UserID WHERE a.BranchID = ? ORDER BY a.PublishAt DESC, a.AnnouncementID DESC");
$stmt->execute([$branchId]);
$announcements = $stmt->fetchAll();
$chosen = $_POST['target'] ?? ($tenant['UserID'] ?? 'all');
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
            <a href="room_management.php?id=<?= $branchId ?><?= $tenant ? '&user_id=' . $tenant['UserID'] : '' ?>">← กลับหน้าจัดการห้อง</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <div class="container medium">
        <div class="page-title">
            <h1>ประกาศถึงผู้เช่า</h1>
            <p>สาขา <strong><?= htmlspecialchars($branch['BranchName']) ?></strong></p>
        </div>

        <?php if ($success): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="card">
            <?php formFold($success && !$error, 'สร้างประกาศใหม่'); ?>
            <div class="form-group btn-row">
                <?php foreach ($templates as $name => [$sampleTitle, $sampleContent]): ?>
                <button type="button" class="btn-action btn-manage" data-title="<?= htmlspecialchars($sampleTitle) ?>" data-content="<?= htmlspecialchars($sampleContent) ?>"><?= $name ?></button>
                <?php endforeach; ?>
            </div>
            <form method="POST">
                <div class="form-group">
                    <label class="form-label" for="title">หัวข้อ</label>
                    <input type="text" name="title" id="title" class="form-input" maxlength="<?= MAX_NEWS_TITLE ?>" placeholder="เช่น แจ้งปิดน้ำเพื่อซ่อมบำรุง" value="<?= htmlspecialchars($_POST['title'] ?? '') ?>" required>
                </div>
                <div class="form-group">
                    <label class="form-label" for="content">รายละเอียด</label>
                    <textarea name="content" id="content" class="form-input" rows="4" maxlength="<?= MAX_NEWS_CONTENT ?>" placeholder="พิมพ์รายละเอียดประกาศ" required><?= htmlspecialchars($_POST['content'] ?? '') ?></textarea>
                </div>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="target">ส่งถึง</label>
                        <select name="target" id="target" class="form-input" required>
                            <option value="all">ผู้เช่าทั้งสาขา</option>
                            <?php foreach ($tenants as $t): ?>
                            <option value="<?= (int)$t['UserID'] ?>" <?= (string)$chosen === (string)$t['UserID'] ? 'selected' : '' ?>>ห้อง <?= htmlspecialchars(trim($t['Username'] . ' ' . ($t['FirstName'] ?? '') . ' ' . ($t['LastName'] ?? ''))) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="publish_at">วันและเวลาที่ประกาศ (เว้นว่าง = ส่งทันที)</label>
                        <input type="datetime-local" name="publish_at" id="publish_at" class="form-input" value="<?= htmlspecialchars($_POST['publish_at'] ?? '') ?>">
                    </div>
                </div>
                <button type="submit" class="btn-submit">ส่งประกาศ</button>
            </form>
            </details>
        </div>

        <?php if ($announcements): ?>
        <div class="card">
            <div class="section-head"><h2>ประกาศของสาขานี้</h2><span><?= count($announcements) ?> รายการ</span></div>
            <ul class="doc-list">
                <?php foreach ($announcements as $a): ?>
                <li class="doc-row">
                    <span class="doc-icon" aria-hidden="true">📢</span>
                    <div class="doc-info">
                        <div class="repair-head"><strong><?= htmlspecialchars($a['Title']) ?></strong><?php if ($a['Waiting']): ?><span class="badge status-doing">ตั้งเวลาไว้</span><?php endif; ?></div>
                        <span class="repair-detail"><?= htmlspecialchars($a['Content']) ?></span>
                        <small>ส่งถึง<?= $a['UserID'] ? 'ห้อง ' . htmlspecialchars($a['Username']) : 'ผู้เช่าทั้งสาขา' ?> · <?= $a['Waiting'] ? 'จะแสดง' : 'ประกาศเมื่อ' ?> <?= newsTime($a['PublishAt']) ?></small>
                    </div>
                    <form method="POST" class="doc-actions" data-confirm="ลบประกาศนี้ใช่ไหม?&#10;ผู้เช่าจะไม่เห็นอีก">
                        <button type="submit" name="delete_id" value="<?= (int)$a['AnnouncementID'] ?>" class="btn-action btn-delete">ลบ</button>
                    </form>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php else: ?>
        <div class="empty"><strong>ยังไม่มีประกาศ</strong>ประกาศที่ส่งหรือตั้งเวลาไว้จะแสดงที่นี่</div>
        <?php endif; ?>
    </div>

    <script>
        document.querySelectorAll('[data-title]').forEach(button => button.addEventListener('click', async () => {
            const title = document.getElementById('title'), content = document.getElementById('content');
            const typed = content.value.trim() && ![...document.querySelectorAll('[data-content]')].some(b => b.dataset.content === content.value);
            if (typed && !await ask('แทนที่ข้อความที่พิมพ์ไว้ใช่ไหม?', { ok: 'แทนที่' })) return;
            title.value = button.dataset.title;
            content.value = button.dataset.content;
            content.focus();
        }));
        document.getElementById('content').form.addEventListener('submit', event => {
            event.target.dataset.confirm = document.getElementById('content').value.includes(' ... ') ? 'ส่งประกาศเลยใช่ไหม?\nยังมีช่อง "..." ที่ไม่ได้เติมวันหรือเวลา' : '';
        });
    </script>
</body>
</html>
