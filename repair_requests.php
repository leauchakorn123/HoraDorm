<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireAdmin();

$branchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0;
$branch = requireBranch($pdo, $branchId);

// ผู้เช่าในสาขานี้ และคนที่เลือกดูอยู่ (ถ้ามี)
$stmt = $pdo->prepare("SELECT UserID, Username, FirstName, LastName FROM users WHERE AdminID = ? AND BranchID = ? ORDER BY Username");
$stmt->execute([$_SESSION['admin_id'], $branchId]);
$tenants = array_column($stmt->fetchAll(), null, 'UserID');
$tenant = $tenants[(int)($_GET['user_id'] ?? 0)] ?? null;
$pageUrl = "repair_requests.php?branch_id=$branchId" . ($tenant ? '&user_id=' . $tenant['UserID'] : '');

$success = $_SESSION['flash_success'] ?? '';
$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['repair_id'])) {
        // เปลี่ยนสถานะ เฉพาะขั้นตอนที่อนุญาต
        $status = $_POST['status'] ?? '';
        $from = REPAIR_STEPS[$status] ?? [];
        $changed = 0;
        if ($from) {
            $stmt = $pdo->prepare("UPDATE repair_requests SET Status = ? WHERE RepairID = ? AND BranchID = ? AND Status IN (" . implode(',', array_fill(0, count($from), '?')) . ")");
            $stmt->execute([$status, (int)$_POST['repair_id'], $branchId, ...$from]);
            $changed = $stmt->rowCount();
        }
        if ($changed) {
            $stmt = $pdo->prepare("SELECT RepairID, UserID, Category, Detail FROM repair_requests WHERE RepairID = ?");
            $stmt->execute([(int)$_POST['repair_id']]);
            $repair = $stmt->fetch();
            if ($repair && $repair['UserID']) notifyTenants($pdo, $repair['UserID'], 'แจ้งซ่อม: ' . REPAIR_STATUS[$status][1], trim(($repair['Category'] ?? '') . ' · ' . preg_replace('/\s+/u', ' ', $repair['Detail']), ' ·'), 'tenant_repairs.php', 'repair-' . $repair['RepairID']);
        }
        if ($changed) $_SESSION['flash_success'] = 'เปลี่ยนสถานะเป็น "' . REPAIR_STATUS[$status][1] . '" แล้ว';
        else $_SESSION['flash_error'] = 'สถานะของเรื่องนี้ถูกเปลี่ยนไปก่อนแล้ว กรุณาตรวจสอบอีกครั้ง';
        redirect($pageUrl);
    }

    // บันทึกแทนผู้เช่าที่แจ้งทางอื่น
    $chosen = $tenants[(int)($_POST['user_id'] ?? 0)] ?? null;
    $error = $chosen ? saveRepair($pdo, $chosen['UserID']) : 'กรุณาเลือกห้องที่แจ้งซ่อม';
    if (!$error) {
        $_SESSION['flash_success'] = 'บันทึกการแจ้งซ่อมห้อง ' . $chosen['Username'] . ' แล้ว';
        redirect($pageUrl);
    }
}

// ใช้ชื่อห้องล่าสุด ถ้าผู้เช่าถูกลบไปแล้วใช้ชื่อที่จำไว้ตอนแจ้ง
$stmt = $pdo->prepare("SELECT r.*, COALESCE(u.Username, r.RoomName) AS RoomName FROM repair_requests r LEFT JOIN users u ON u.UserID = r.UserID WHERE r.BranchID = ?" . ($tenant ? ' AND r.UserID = ?' : '') . " ORDER BY r.RepairID DESC");
$stmt->execute($tenant ? [$branchId, $tenant['UserID']] : [$branchId]);
$repairs = $stmt->fetchAll();
$selectedId = (int)($_POST['user_id'] ?? $tenant['UserID'] ?? 0);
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
            <a href="room_management.php?id=<?= $branchId ?><?= $tenant ? '&user_id=' . $tenant['UserID'] : '' ?>">← กลับหน้าจัดการห้อง</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <div class="container medium">
        <div class="page-title">
            <h1>แจ้งซ่อม<?= $tenant ? ' ห้อง ' . htmlspecialchars($tenant['Username']) : '' ?></h1>
            <p>สาขา <strong><?= htmlspecialchars($branch['BranchName']) ?></strong><?php if ($tenant): ?> · <a href="repair_requests.php?branch_id=<?= $branchId ?>">ดูทั้งสาขา</a><?php endif; ?></p>
        </div>

        <?php if ($success): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php if ($repairs): ?>
            <?php repairSections($repairs, true); ?>
        <?php else: ?>
            <div class="empty"><strong>ยังไม่มีการแจ้งซ่อม</strong>เมื่อผู้เช่าแจ้งซ่อมเข้ามา จะแสดงที่นี่</div>
        <?php endif; ?>

        <?php if ($tenants): ?>
        <div class="card repair-form">
            <div class="page-header"><h2>บันทึกแทนผู้เช่า</h2></div>
            <?php formFold($success && !$error, 'บันทึกเรื่องใหม่'); ?>
            <form method="POST" enctype="multipart/form-data">
                <div class="form-group">
                    <label class="form-label" for="user_id">ห้องที่แจ้งซ่อม</label>
                    <select name="user_id" id="user_id" class="form-input" required>
                        <option value="">-- เลือกห้อง --</option>
                        <?php foreach ($tenants as $t): ?>
                        <option value="<?= (int)$t['UserID'] ?>" <?= $t['UserID'] == $selectedId ? 'selected' : '' ?>><?= htmlspecialchars(trim($t['Username'] . ' ' . ($t['FirstName'] ?? '') . ' ' . ($t['LastName'] ?? ''))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php repairFields('เช่น ก๊อกน้ำรั่ว, หลอดไฟขาด'); ?>
                <button type="submit" class="btn-submit">บันทึกการแจ้งซ่อม</button>
            </form>
            </details>
        </div>
        <?php endif; ?>
    </div>
</body>
</html>
