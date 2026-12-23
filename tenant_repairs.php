<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireTenant();

$error = $_SESSION['flash_error'] ?? '';
$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['repair_id'])) {
        // ยกเลิกได้เฉพาะเรื่องของตัวเองที่หอพักยังไม่รับ
        $stmt = $pdo->prepare("UPDATE repair_requests SET Status = 'Cancelled' WHERE RepairID = ? AND UserID = ? AND Status = 'New'");
        $stmt->execute([(int)$_POST['repair_id'], $_SESSION['user_id']]);
        if ($stmt->rowCount()) $_SESSION['flash_success'] = 'ยกเลิกคำร้องแล้ว';
        else $_SESSION['flash_error'] = 'ยกเลิกไม่ได้ เพราะหอพักรับเรื่องหรือปิดเรื่องนี้ไปแล้ว';
        redirect('tenant_repairs.php');
    }
    $error = saveRepair($pdo, $_SESSION['user_id']);
    if (!$error) {
        $_SESSION['flash_success'] = 'แจ้งซ่อมแล้ว รอหอพักรับเรื่อง';
        $owner = tenantOwner($pdo, $_SESSION['user_id']);
        if ($owner) notifyOwner($pdo, $owner['AdminID'], 'แจ้งซ่อมใหม่ ห้อง ' . $owner['Username'], (string)$_POST['category'] . ' · ' . preg_replace('/\s+/u', ' ', (string)$_POST['detail']), 'repair_requests.php?branch_id=' . $owner['BranchID'], 'repair');
        redirect('tenant_repairs.php');
    }
}

$stmt = $pdo->prepare("SELECT * FROM repair_requests WHERE UserID = ? ORDER BY RepairID DESC");
$stmt->execute([$_SESSION['user_id']]);
$repairs = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>แจ้งซ่อม | HoraDorm</title>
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
            <h1>แจ้งซ่อม</h1>
            <p>ห้อง <strong><?= htmlspecialchars($_SESSION['username'] ?? '-') ?></strong></p>
        </div>

        <?php if ($success): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="card">
            <?php formFold($success && !$error, 'แจ้งซ่อมเรื่องใหม่'); ?>
            <form method="POST" enctype="multipart/form-data">
                <?php repairFields('เช่น ก๊อกน้ำในห้องน้ำรั่ว สะดวกให้เข้าซ่อมหลัง 17.00 น.'); ?>
                <button type="submit" class="btn-submit">ส่งเรื่องแจ้งซ่อม</button>
            </form>
            </details>
        </div>

        <?php repairSections($repairs); ?>
    </main>
</body>
</html>
