<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireTenant();
pushJobsIfDue($pdo); // ประกาศที่ตั้งเวลาไว้ และเตือนบิลใกล้ครบกำหนด ถ้าโฮสต์ไม่ได้ตั้ง cron
updateLateFees($pdo);

$stmt = $pdo->prepare("SELECT b.BranchName, b.Address, b.Phone FROM users u JOIN branches b ON u.BranchID = b.BranchID WHERE u.UserID = ?");
$stmt->execute([$_SESSION['user_id']]);
$branch = $stmt->fetch();

// ดึง RoomNumber ของผู้เช่ามาโชว์ที่หน้าแรกด้วย (ถ้ามี)
$stmt = $pdo->prepare("SELECT RoomNumber FROM users WHERE UserID = ?");
$stmt->execute([$_SESSION['user_id']]);
$userInfo = $stmt->fetch();
$roomNumber = $userInfo['RoomNumber'] ?: ($_SESSION['username'] ?? '-');

$flashSuccess = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

// สัญญาเช่าของผู้เช่าคนนี้ แสดงเมื่อเจ้าของหอส่งไฟล์สัญญาของวันที่นี้มาแล้ว
$contract = sentContract($pdo, $_SESSION['user_id']);

// ยอดบิลเดือนนี้และเดือนก่อน แยกตามสถานะ
$thisMonth = date('Y-m');
$lastMonth = date('Y-m', strtotime('first day of -1 month'));
$stmt = $pdo->prepare("SELECT BillMonth, Status, SUM(TotalAmount) AS Amount FROM bills WHERE UserID = ? AND BillMonth IN (?, ?) GROUP BY BillMonth, Status");
$stmt->execute([$_SESSION['user_id'], $lastMonth, $thisMonth]);
$billAmounts = [];
foreach ($stmt->fetchAll() as $r) $billAmounts[$r['BillMonth']][$r['Status']] = (float)$r['Amount'];
$nowTotal = array_sum($billAmounts[$thisMonth] ?? []);
$nowStatus = isset($billAmounts[$thisMonth]['Unpaid']) ? 'Unpaid' : (isset($billAmounts[$thisMonth]['Pending']) ? 'Pending' : 'Paid');
$lastTotal = array_sum($billAmounts[$lastMonth] ?? []);
$difference = $nowTotal - $lastTotal;

// บิลเดือนนี้มาจากค่าอะไรบ้าง
$stmt = $pdo->prepare("SELECT SUM(RoomRent) AS 'ค่าเช่าห้อง', SUM(WaterUnit * WaterRate) AS 'ค่าน้ำ', SUM(ElectricUnit * ElectricRate) AS 'ค่าไฟ', SUM(CommonFee + InternetFee) AS 'ค่าส่วนกลางและอินเทอร์เน็ต', SUM(OtherFee) AS 'ค่าใช้จ่ายอื่นๆ', SUM(Penalty) AS 'ค่าปรับ/ยอดค้างชำระ', SUM(LateFee) AS 'ค่าปรับชำระล่าช้า' FROM bills WHERE UserID = ? AND BillMonth = ?");
$stmt->execute([$_SESSION['user_id'], $thisMonth]);
$billParts = array_filter($stmt->fetch(), fn($amount) => (float)$amount != 0);

// ป้ายเตือนบนเมนูบิล: แดง = ยังไม่ส่งสลิป, ส้ม = รอแอดมินยืนยัน, ยืนยันครบแล้วไม่แสดง
$stmt = $pdo->prepare("SELECT Status, COUNT(*) FROM bills WHERE UserID = ? GROUP BY Status");
$stmt->execute([$_SESSION['user_id']]);
$billCount = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
$unpaidCount = (int)($billCount['Unpaid'] ?? 0);
$pendingCount = (int)($billCount['Pending'] ?? 0);

// บิลที่ต้องจ่ายก่อน และจำนวนบิลที่เลยกำหนด
$stmt = $pdo->prepare("SELECT * FROM bills WHERE UserID = ? AND Status = 'Unpaid' AND DueDate IS NOT NULL ORDER BY DueDate");
$stmt->execute([$_SESSION['user_id']]);
$dueBills = $stmt->fetchAll();
$overdueCount = count(array_filter($dueBills, 'isOverdue'));
$nowDue = array_values(array_filter($dueBills, fn($b) => $b['BillMonth'] === $thisMonth))[0] ?? null;

// เอกสารทั้งหมด และที่ส่งมาหลังจากเปิดหน้าเอกสารครั้งล่าสุด
$stmt = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(d.DocumentID > u.SeenDocumentID), 0) FROM documents d JOIN users u ON u.UserID = d.UserID WHERE d.UserID = ?");
$stmt->execute([$_SESSION['user_id']]);
[$documentCount, $newDocumentCount] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
$needSign = $contract && !$contract['TenantSignature'];

$stmt = $pdo->prepare("SELECT COUNT(*) FROM repair_requests WHERE UserID = ? AND Status IN ('New', 'Doing')");
$stmt->execute([$_SESSION['user_id']]);
$repairCount = (int)$stmt->fetchColumn();

// ประกาศที่ยังไม่ได้อ่าน และหัวข้อล่าสุด
$stmt = $pdo->prepare("SELECT COUNT(*) " . NEWS_FOR_TENANT . " AND " . NEWS_UNREAD);
$stmt->execute([$_SESSION['user_id']]);
$newsCount = (int)$stmt->fetchColumn();
$stmt = $pdo->prepare("SELECT a.Title " . NEWS_FOR_TENANT . " ORDER BY a.PublishAt DESC, a.AnnouncementID DESC LIMIT 1");
$stmt->execute([$_SESSION['user_id']]);
$latestNews = $stmt->fetchColumn();

// เรื่องที่ผู้เช่าต้องจ่าย เซ็น หรืออ่าน ส่วนแจ้งซ่อมรอหอพักทำ จึงไม่นับ
$todoCount = $unpaidCount + $newDocumentCount + $newsCount;
$contractAlert = $contract ? strip_tags(contractBadge($contract['EndDate'])) : '';
$billHint = $unpaidCount ? ($overdueCount ? "เกินกำหนด $overdueCount บิล" : "ค้างชำระ $unpaidCount บิล") : ($pendingCount ? "รอหอพักยืนยัน $pendingCount บิล" : 'ตรวจสอบยอดชำระและประวัติมิเตอร์');
$newsTitle = $latestNews !== false ? htmlspecialchars(mb_strimwidth($latestNews, 0, 60, '…', 'UTF-8')) : '';
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= titleCount($todoCount) ?>แดชบอร์ดผู้เช่า | HoraDorm</title>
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

    <div class="container">
        <?php if ($flashSuccess): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($flashSuccess) ?></div><?php endif; ?>
        <div class="welcome-banner">
            <h2>หอพักสาขา <?= htmlspecialchars($branch['BranchName'] ?? '-') ?></h2>
            <p>ห้องพัก <strong><?= htmlspecialchars($roomNumber) ?></strong></p>
            <?php if (!empty($branch['Address']) || !empty($branch['Phone'])): ?>
            <p class="banner-contact"><?php if (!empty($branch['Address'])): ?><span>📍 <?= htmlspecialchars($branch['Address']) ?></span><?php endif; ?><?php if (!empty($branch['Phone'])): ?><span>📞 <?= htmlspecialchars($branch['Phone']) ?></span><?php endif; ?></p>
            <?php endif; ?>
        </div>

        <section class="card bill-now" data-live="bill">
            <h2>บิลเดือน<?= thaiMonth($thisMonth) ?></h2>
            <?php if (isset($billAmounts[$thisMonth])): ?>
                <p class="amount"><?= baht($nowTotal) ?> <small>บาท</small></p>
                <?= billBadge($nowStatus) ?>
                <?php if ($nowDue): ?><p class="bill-due <?= isOverdue($nowDue) ? 'overdue' : '' ?>"><?= dueText($nowDue) ?></p><?php endif; ?>
                <p class="bill-hint"><?php if ($lastTotal > 0): ?><?= abs($difference) < 0.005 ? 'เท่ากับเดือนก่อน' : ($difference > 0 ? '▲ มากกว่า' : '▼ น้อยกว่า') . 'เดือนก่อน ' . baht(abs($difference)) . ' บาท' ?><?php else: ?>เดือนก่อนไม่มีบิล<?php endif; ?></p>
                <div class="bill-parts"><?php foreach ($billParts as $label => $amount): ?><div class="info-row"><strong><?= $label ?></strong><span><?= baht($amount) ?></span></div><?php endforeach; ?></div>
                <a href="tenant_bills.php" class="btn-primary"><?= $nowStatus === 'Unpaid' ? 'ดูบิลและส่งสลิป' : 'ดูรายละเอียดบิล' ?></a>
            <?php else: ?>
                <p class="amount is-text">ยังไม่ออกบิล</p>
                <p class="bill-hint">เมื่อหอพักออกบิลแล้ว ยอดจะแสดงที่นี่</p>
                <a href="tenant_bills.php" class="btn-primary">ดูบิลที่ผ่านมา</a>
            <?php endif; ?>
        </section>

        <div class="card">
            <h2>เมนูของผู้เช่า</h2>
            <div class="grid-menu" data-live="menu">
                <a href="tenant_profile.php" class="menu-card">
                    <div class="icon">📇<?= redDot($contractAlert ? '!' : 0) ?></div>
                    <p>ข้อมูลบัญชีของฉัน</p>
                    <small<?= $contractAlert ? ' class="why"' : '' ?>><?= $contractAlert ? 'สัญญาเช่า' . $contractAlert : 'ข้อมูลส่วนตัว วันสัญญา และรหัสผ่าน' ?></small>
                </a>
                <a href="tenant_bills.php" class="menu-card">
                    <div class="icon">🧾<?= redDot($unpaidCount) ?></div>
                    <p>ดูบิลค่าเช่า ค่าน้ำ ค่าไฟ</p>
                    <small<?= $unpaidCount ? ' class="why"' : '' ?>><?= $billHint ?></small>
                </a>
                <a href="tenant_documents.php" class="menu-card">
                    <div class="icon">📄<?= redDot($newDocumentCount) ?></div>
                    <p>เอกสารของฉัน</p>
                    <small<?= $newDocumentCount ? ' class="why"' : '' ?>><?= $needSign ? ($newDocumentCount ? 'รอเซ็นสัญญา' : 'ยังไม่ได้เซ็นสัญญาเช่า') : ($newDocumentCount ? "เอกสารใหม่ $newDocumentCount ฉบับ" : ($documentCount ? "มี $documentCount ฉบับ เปิดดูหรือดาวน์โหลดได้" : 'สัญญาเช่าและเอกสารจากหอพัก')) ?></small>
                </a>
                <a href="tenant_repairs.php" class="menu-card">
                    <div class="icon">🔧</div>
                    <p>แจ้งซ่อม</p>
                    <small><?= $repairCount ? "กำลังดำเนินการ $repairCount รายการ" : 'แจ้งปัญหาในห้องและติดตามสถานะ' ?></small>
                </a>
                <a href="tenant_announcements.php" class="menu-card">
                    <div class="icon">📢<?= redDot($newsCount) ?></div>
                    <p>ประกาศจากหอพัก</p>
                    <small<?= $newsCount ? ' class="why"' : '' ?>><?= $newsTitle !== '' ? ($newsCount ? 'ประกาศใหม่: ' : 'ล่าสุด: ') . $newsTitle : 'ข่าวสารและแจ้งเตือนจากหอพัก' ?></small>
                </a>
                <a href="tenant_chart.php" class="menu-card">
                    <div class="icon">📊</div>
                    <p>กราฟ</p>
                    <small>ยอดบิล 6 เดือนล่าสุด</small>
                </a>
            </div>
        </div>
    </div>
</body>
</html>