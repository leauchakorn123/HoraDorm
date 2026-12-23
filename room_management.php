<?php
require 'config.php';
require 'ui.php';
requireAdmin();

$branchId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$branch = requireBranch($pdo, $branchId);

// ผู้เช่าที่กดเข้ามา (ต้องเป็นผู้เช่าของ Admin คนนี้เท่านั้น)
$userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$stmt = $pdo->prepare("SELECT u.*, c.StartDate, c.EndDate FROM users u LEFT JOIN rental_contracts c ON c.UserID = u.UserID WHERE u.UserID = ? AND u.AdminID = ? AND u.BranchID = ?");
$stmt->execute([$userId, $_SESSION['admin_id'], $branchId]);
$tenant = $stmt->fetch();

// เรื่องซ่อมที่ยังไม่ปิด ของผู้เช่าคนนี้ หรือทั้งสาขาถ้าไม่ได้เลือกใคร
$repairCount = openRepairs($pdo, $branchId);
$openRepairCount = $tenant ? (int)($repairCount[$tenant['UserID']] ?? 0) : array_sum($repairCount);

// ลายเซ็นผู้เช่าที่รอส่งสัญญาฉบับครบ
$signedUsers = waitingSigns($pdo, $branchId);
$signCount = $tenant ? (int)in_array($tenant['UserID'], $signedUsers) : count($signedUsers);

// สลิปที่รอตรวจ
$stmt = $pdo->prepare("SELECT COUNT(*) FROM payments p JOIN users u ON u.UserID = p.UserID WHERE p.Status = 'Pending' AND u.BranchID = ? AND (? = 0 OR u.UserID = ?)");
$stmt->execute([$branchId, $tenant ? $tenant['UserID'] : 0, $tenant ? $tenant['UserID'] : 0]);
$slipCount = (int)$stmt->fetchColumn();

// จำลองรายชื่อห้องพัก (หรือดึงจาก DB ก็ได้ แต่โจทย์บอกให้ Admin Input เอง)
$rooms = $_SESSION['mock_rooms'][$branchId] ?? ['101', '102', '103', '201', '202'];

$flash_success = $_SESSION['flash_success'] ?? '';
$flash_error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= titleCount($slipCount + $signCount + $openRepairCount) ?>จัดการห้องพัก | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <a href="dashboard.php">← กลับแดชบอร์ด</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <div class="container medium">
        <?php if ($tenant): ?>
        <div class="card">
            <div class="header-section">
                <h2>ข้อมูลผู้เช่า</h2>
                <a href="edit_user.php?id=<?= (int)$tenant['UserID'] ?>&from=room" class="btn-secondary">แก้ไขข้อมูล</a>
            </div>
            <div class="info-row"><strong>ชื่อ-นามสกุล:</strong><span><?= htmlspecialchars(trim($tenant['FirstName'] . ' ' . $tenant['LastName'])) ?: '-' ?></span></div>
            <div class="info-row"><strong>เลขห้อง:</strong><span><?= htmlspecialchars($tenant['RoomNumber'] ?: '-') ?></span></div>
            <div class="info-row"><strong>เบอร์โทรศัพท์:</strong><span><?= htmlspecialchars($tenant['Phone'] ?: '-') ?></span></div>
            <div class="info-row"><strong>อีเมล:</strong><span><?= htmlspecialchars($tenant['Email'] ?: '-') ?></span></div>
            <div class="info-row"><strong>เลขบัตรประชาชน:</strong><span><?= htmlspecialchars(nationalIdText($tenant['NationalID'], true) ?: '-') ?></span></div>
            <div class="info-row"><strong>ที่อยู่:</strong><span><?= htmlspecialchars($tenant['Address'] ?: '-') ?></span></div>
            <div class="info-row"><strong>สัญญาเช่า:</strong><span><?= $tenant['StartDate'] ? thaiDate($tenant['StartDate']) . ' ถึง ' . thaiDate($tenant['EndDate']) . ' ' . contractBadge($tenant['EndDate']) : 'ยังไม่ได้กำหนด' ?></span></div>
        </div>
        <?php endif; ?>
        <?php if ($flash_success): ?><div class="alert alert-success"><?= htmlspecialchars($flash_success) ?></div><?php endif; ?>
        <?php if ($flash_error): ?><div class="alert alert-error"><?= htmlspecialchars($flash_error) ?></div><?php endif; ?>

        <div class="card">
            <div class="header-section">
                <div>
                    <h2>
                        ศูนย์จัดการห้องพัก - สาขา <?= htmlspecialchars($branch['BranchName']) ?><?= $tenant ? ' (ห้อง ' . htmlspecialchars($tenant['Username']) . ')' : '' ?>
                    </h2>
                    <p>เลือกเมนูที่ต้องการจัดการด้านล่าง</p>
                </div>
            </div>

            <div class="grid-menu">
                <a href="meter_reading.php?branch_id=<?= $branchId ?><?= $tenant ? '&user_id=' . $tenant['UserID'] : '' ?>" class="menu-item">
                    <div class="icon">📝</div>
                    <h3>บันทึกมิเตอร์น้ำ/ไฟ</h3>
                    <p>กรอกเลขมิเตอร์, คำนวณหน่วย, ดูประวัติย้อนหลัง</p>
                </a>

                <a href="billing.php?branch_id=<?= $branchId ?><?= $tenant ? '&user_id=' . $tenant['UserID'] : '' ?>" class="menu-item" data-live="slips">
                    <div class="icon">🧾<?= redDot($slipCount) ?></div>
                    <h3>สร้างบิลค่าใช้จ่าย</h3>
                    <p<?= $slipCount ? ' class="why"' : '' ?>><?= $slipCount ? "สลิปรอตรวจ $slipCount ใบ" : 'ออกบิลอัตโนมัติ, แก้ไขบิล, ตรวจสอบยอดค้างชำระ' ?></p>
                </a>

                <a href="documents.php?branch_id=<?= $branchId ?><?= $tenant ? '&user_id=' . $tenant['UserID'] : '' ?>" class="menu-item" data-live="signs">
                    <div class="icon">📄<?= redDot($signCount) ?></div>
                    <h3>จัดการเอกสารและสัญญา</h3>
                    <p<?= $signCount ? ' class="why"' : '' ?>><?= $signCount ? "ลายเซ็นผู้เช่า $signCount" : 'กำหนดวันสัญญาเช่า, อัปโหลด PDF, แจ้งเตือนหมดอายุ' ?></p>
                </a>

                <a href="repair_requests.php?branch_id=<?= $branchId ?><?= $tenant ? '&user_id=' . $tenant['UserID'] : '' ?>" class="menu-item" data-live="repairs">
                    <div class="icon">🔧<?= redDot($openRepairCount) ?></div>
                    <h3>แจ้งซ่อมบำรุง</h3>
                    <p<?= $openRepairCount ? ' class="why"' : '' ?>><?= $openRepairCount ? "แจ้งซ่อม $openRepairCount รายการ" : 'รับเรื่องซ่อม, อัปเดตสถานะ, ดูประวัติการซ่อม' ?></p>
                </a>

                <a href="announcements.php?branch_id=<?= $branchId ?><?= $tenant ? '&user_id=' . $tenant['UserID'] : '' ?>" class="menu-item">
                    <div class="icon">📢</div>
                    <h3>ประกาศข่าวสาร</h3>
                    <p>ส่งประกาศถึงผู้เช่า, กำหนดวันเวลา, แจ้งเตือนค่าเช่า</p>
                </a>
            </div>
        </div>
    </div>
</body>
</html>