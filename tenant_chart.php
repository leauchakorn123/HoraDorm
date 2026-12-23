<?php
require 'config.php';
require 'ui.php';
requireTenant();
updateLateFees($pdo);

// ยอดบิล 6 เดือนล่าสุด แยกตามสถานะ
$thisMonth = date('Y-m');
$months = array_map(fn($i) => date('Y-m', strtotime("first day of -$i months")), range(5, 0));
$stmt = $pdo->prepare("SELECT BillMonth, Status, SUM(TotalAmount) AS Amount FROM bills WHERE UserID = ? AND BillMonth BETWEEN ? AND ? GROUP BY BillMonth, Status");
$stmt->execute([$_SESSION['user_id'], $months[0], $thisMonth]);
$billAmounts = [];
foreach ($stmt->fetchAll() as $r) $billAmounts[$r['BillMonth']][$r['Status']] = (float)$r['Amount'];
$amounts = fn($m) => ['Paid' => $billAmounts[$m]['Paid'] ?? 0, 'Pending' => $billAmounts[$m]['Pending'] ?? 0, 'Unpaid' => $billAmounts[$m]['Unpaid'] ?? 0];
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>กราฟ | HoraDorm</title>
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
            <h1>กราฟ</h1>
            <p>ห้อง <strong><?= htmlspecialchars($_SESSION['username'] ?? '-') ?></strong></p>
        </div>

        <section class="card" data-live="chart">
            <div class="section-head"><h2>ยอดบิล 6 เดือนล่าสุด</h2><span>บาท</span></div>
            <?php if ($billAmounts): ?>
            <div class="legend"><?php foreach (MONEY_SERIES as $key => [$class, $label]): ?><span><i class="key seg-<?= $class ?>"></i><?= $key === 'Paid' ? 'ชำระแล้ว' : $label ?></span><?php endforeach; ?></div>
            <?php monthChart('ยอดบิล 6 เดือนล่าสุด', $months, ['Paid' => ['paid', 'ชำระแล้ว']] + MONEY_SERIES, $amounts, 'บาท', $thisMonth, null, true); ?>
            <?php else: ?>
            <div class="empty"><strong>ยังไม่มีบิลใน 6 เดือนนี้</strong>กราฟจะแสดงเมื่อหอพักออกบิลแล้ว</div>
            <?php endif; ?>
        </section>
    </main>

    <?php chartTip(); ?>
</body>
</html>
