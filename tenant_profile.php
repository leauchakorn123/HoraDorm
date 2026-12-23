<?php
require 'config.php';
require 'ui.php';
requireTenant();

$stmt = $pdo->prepare("SELECT Username, RoomNumber, FirstName, LastName, NationalID, Address FROM users WHERE UserID = ?");
$stmt->execute([$_SESSION['user_id']]);
$userInfo = $stmt->fetch();
$contract = sentContract($pdo, $_SESSION['user_id']);
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ข้อมูลบัญชีของฉัน | HoraDorm</title>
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
        <div class="card">
            <h2>ข้อมูลบัญชีของฉัน</h2>
            <div class="info-row"><strong>ชื่อผู้เช่า:</strong><span><?= htmlspecialchars(trim($userInfo['FirstName'] . ' ' . $userInfo['LastName']) ?: '-') ?></span></div>
            <div class="info-row"><strong>ชื่อผู้ใช้:</strong><span><?= htmlspecialchars($userInfo['Username']) ?></span></div>
            <div class="info-row"><strong>ห้องพัก:</strong><span><?= htmlspecialchars($userInfo['RoomNumber'] ?: $userInfo['Username']) ?></span></div>
            <div class="info-row"><strong>เลขบัตรประชาชน:</strong><span><?= htmlspecialchars(nationalIdText($userInfo['NationalID'], true) ?: '-') ?></span></div>
            <div class="info-row"><strong>ที่อยู่:</strong><span><?= htmlspecialchars($userInfo['Address'] ?: '-') ?></span></div>
            <div class="info-row"><strong>สัญญาเช่า:</strong><span><?= $contract ? thaiDate($contract['StartDate']) . ' ถึง ' . thaiDate($contract['EndDate']) . ' ' . contractBadge($contract['EndDate']) : '-' ?></span></div>
            <p><a href="tenant_password.php" class="btn-secondary">เปลี่ยนรหัสผ่าน</a></p>
            <p class="form-note">ถ้าข้อมูลไม่ถูกต้อง กรุณาแจ้งเจ้าของหอพักให้แก้ไข</p>
        </div>
    </main>
</body>
</html>
