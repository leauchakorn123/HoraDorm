<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireAdmin();
pushJobsIfDue($pdo); // ประกาศที่ตั้งเวลาไว้ และเตือนบิลใกล้ครบกำหนด ถ้าโฮสต์ไม่ได้ตั้ง cron

// เลือกสาขาที่จะเข้าไปจัดการ
if (isset($_GET['select'])) {
    requireBranch($pdo, (int)$_GET['select']);
    redirect('dashboard.php');
}

// ลบสาขา: ลบได้เฉพาะสาขาของตัวเองที่ไม่มีผู้เช่าแล้ว
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    $deleteId = (int)$_POST['delete_id'];
    try {
        $stmt = $pdo->prepare("SELECT r.ImageFile FROM repair_requests r JOIN branches b ON b.BranchID = r.BranchID WHERE b.BranchID = ? AND b.AdminID = ? AND r.ImageFile IS NOT NULL");
        $stmt->execute([$deleteId, $_SESSION['admin_id']]);
        $images = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt = $pdo->prepare("DELETE FROM branches WHERE BranchID = ? AND AdminID = ? AND NOT EXISTS (SELECT 1 FROM users WHERE users.BranchID = branches.BranchID)");
        $stmt->execute([$deleteId, $_SESSION['admin_id']]);
        if ($stmt->rowCount() === 1) {
            foreach ($images as $image) @unlink(__DIR__ . '/uploads/repairs/' . basename($image)); // รูปแจ้งซ่อมของสาขานี้
            if (($_SESSION['branch_id'] ?? 0) == $deleteId) unset($_SESSION['branch_id']);
            $_SESSION['flash_success'] = 'ลบสาขาแล้ว';
        } else {
            $_SESSION['flash_error'] = 'ลบไม่ได้ ไม่พบสาขานี้ หรือยังมีผู้เช่าอยู่ในสาขา';
        }
    } catch (Exception $e) {
        error_log('Delete branch: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'ลบสาขาไม่สำเร็จ กรุณาลองใหม่';
    }
    redirect('branches.php');
}

$stmt = $pdo->prepare("
    SELECT b.*,
           (SELECT COUNT(*) FROM users u WHERE u.BranchID = b.BranchID) AS TotalUsers,
           (SELECT COUNT(*) FROM users u WHERE u.BranchID = b.BranchID AND u.IsActive = 1) AS ActiveUsers,
           (SELECT COUNT(*) FROM payments p JOIN users u ON p.UserID = u.UserID WHERE u.BranchID = b.BranchID AND p.Status = 'Pending') AS PendingSlips,
           (SELECT COUNT(*) FROM repair_requests r WHERE r.BranchID = b.BranchID AND r.UserID IS NOT NULL AND r.Status IN ('New', 'Doing')) AS OpenRepairs,
           (SELECT COUNT(*) FROM rental_contracts c JOIN users u ON u.UserID = c.UserID WHERE u.BranchID = b.BranchID AND " . SIGN_WAITING . ") AS WaitingSigns
    FROM branches b WHERE b.AdminID = ? ORDER BY b.BranchID
");
$stmt->execute([$_SESSION['admin_id']]);
$branches = $stmt->fetchAll();
$todoOf = fn($b) => $b['PendingSlips'] + $b['OpenRepairs'] + $b['WaitingSigns'];

// ยังไม่มีสาขา ให้สร้างสาขาแรกก่อน
if (!$branches) redirect('create_branch.php');

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= titleCount(array_sum(array_map($todoOf, $branches))) ?>เลือกสาขา | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead(true) ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <span>สวัสดี, <?= htmlspecialchars(currentUserName()) ?></span>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <main class="container">
        <?php if ($flash_success): ?><div class="alert alert-success"><?= htmlspecialchars($flash_success) ?></div><?php endif; ?>
        <?php if ($flash_error): ?><div class="alert alert-error"><?= htmlspecialchars($flash_error) ?></div><?php endif; ?>

        <div class="header-section">
            <div class="page-title-group">
                <h1>สาขาของคุณ</h1>
                <p>เลือกสาขาที่ต้องการจัดการ หรือสร้างสาขาเพิ่มได้ไม่จำกัด</p>
            </div>
            <div class="btn-row">
                <a href="report.php" class="btn-secondary">รายงานรวมทุกสาขา</a>
                <a href="create_branch.php" class="btn-primary">สร้างสาขาใหม่</a>
            </div>
        </div>

        <div class="branch-grid">
            <?php foreach ($branches as $b): ?>
            <div class="branch-card">
            <span data-live="dot-<?= (int)$b['BranchID'] ?>"><?= redDot($todoOf($b)) ?></span>
            <a class="branch-link" href="branches.php?select=<?= (int)$b['BranchID'] ?>">
                <span class="branch-art" aria-hidden="true"></span>
                <span class="branch-body">
                    <strong><?= htmlspecialchars($b['BranchName']) ?></strong>
                    <small><?= htmlspecialchars($b['Address'] ?: 'ยังไม่ได้ระบุที่อยู่') ?></small>
                    <span class="branch-meta" data-live="branch-<?= (int)$b['BranchID'] ?>">
                        ผู้เช่าที่เปิดใช้งาน <?= (int)$b['ActiveUsers'] ?> คน
                        <?php if ($b['PendingSlips'] > 0): ?><span class="badge badge-pending">สลิปรอตรวจ <?= (int)$b['PendingSlips'] ?></span><?php endif; ?>
                        <?php if ($b['OpenRepairs'] > 0): ?><span class="slip-badge repair-badge">แจ้งซ่อม <?= (int)$b['OpenRepairs'] ?></span><?php endif; ?>
                        <?php if ($b['WaitingSigns'] > 0): ?><span class="slip-badge sign-badge">ลายเซ็นผู้เช่า <?= (int)$b['WaitingSigns'] ?></span><?php endif; ?>
                    </span>
                </span>
            </a>
            <div class="branch-foot">
                <a href="branch_settings.php?branch_id=<?= (int)$b['BranchID'] ?>" class="btn-action btn-manage">ตั้งค่าบิล</a>
                <?php if ($b['TotalUsers'] > 0): ?>
                    <small>มีผู้เช่า <?= (int)$b['TotalUsers'] ?> คน ต้องลบผู้เช่าก่อนจึงลบสาขาได้</small>
                <?php else: ?>
                    <form method="POST">
                        <button type="submit" name="delete_id" value="<?= (int)$b['BranchID'] ?>" class="btn-action btn-delete" data-confirm="ลบสาขา <?= htmlspecialchars($b['BranchName']) ?> ใช่ไหม?&#10;ลบแล้วกู้คืนไม่ได้">ลบสาขา</button>
                    </form>
                <?php endif; ?>
            </div>
            </div>
            <?php endforeach; ?>
        </div>
    </main>
</body>
</html>
