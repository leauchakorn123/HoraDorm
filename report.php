<?php
require 'config.php';
require 'ui.php';
requireAdmin();
updateLateFees($pdo);


// ---------- ตัวกรอง: สาขา และเดือน ----------
$stmt = $pdo->prepare("SELECT BranchID, BranchName FROM branches WHERE AdminID = ? ORDER BY BranchID");
$stmt->execute([$_SESSION['admin_id']]);
$branches = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
if (!$branches) redirect('branches.php');

$branchId = (int)($_GET['branch'] ?? 0); // 0 = ทุกสาขา
if (!isset($branches[$branchId])) $branchId = 0;
$scope = $branchId ? [$branchId] : array_keys($branches);
$in = implode(',', array_fill(0, count($scope), '?'));

function rows($pdo, $sql, $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// เดือนที่เลือกได้: ตั้งแต่ข้อมูลแรกสุด (อย่างน้อย 12 เดือนย้อนหลัง) ถึงเดือนล่าสุด
$thisMonth = date('Y-m');
$range = rows($pdo, "SELECT MIN(m) AS first, MAX(m) AS last FROM (
        SELECT BillMonth AS m FROM bills WHERE BranchID IN ($in) AND BillMonth REGEXP '^20[0-9]{2}-(0[1-9]|1[0-2])$'
        UNION ALL SELECT DATE_FORMAT(ReadingDate, '%Y-%m') FROM meter_readings WHERE BranchID IN ($in) AND ReadingDate >= '2000-01-01'
    ) x", [...$scope, ...$scope])[0];
$firstMonth = min($range['first'] ?? $thisMonth, date('Y-m', strtotime('first day of -11 months')));
$lastMonth = max($range['last'] ?? $thisMonth, $thisMonth);

$month = $_GET['month'] ?? '';
if (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month < $firstMonth || $month > $lastMonth) $month = $thisMonth;
$year = substr($month, 0, 4);
$shift = fn($m, $by) => date('Y-m', strtotime("$m-01 $by month"));
$prevMonth = $shift($month, '-1');
$nextMonth = $shift($month, '+1');
$url = fn($m, $b = null) => 'report.php?month=' . $m . '&branch=' . ($b ?? $branchId);

$barUrl = fn($m) => $m >= $firstMonth && $m <= $lastMonth ? $url($m) : null; // แท่งกราฟกดได้เฉพาะเดือนที่เลือกดูได้

// ---------- ข้อมูล ----------
// ยอดบิลแยกตามสถานะ ทั้งปีที่เลือก และเดือนก่อนหน้าไว้เทียบ
$money = [];
foreach (rows($pdo, "SELECT BillMonth, Status, SUM(TotalAmount) AS Amount FROM bills WHERE BranchID IN ($in) AND (BillMonth LIKE ? OR BillMonth = ?) GROUP BY BillMonth, Status", [...$scope, "$year-%", $prevMonth]) as $r) {
    $money[$r['BillMonth']][$r['Status']] = (float)$r['Amount'];
}
$amounts = fn($m) => ['Paid' => $money[$m]['Paid'] ?? 0, 'Pending' => $money[$m]['Pending'] ?? 0, 'Unpaid' => $money[$m]['Unpaid'] ?? 0];

$usage = [];
foreach (rows($pdo, "SELECT DATE_FORMAT(ReadingDate, '%Y-%m') AS m, SUM(WaterUsed) AS Water, SUM(ElectricUsed) AS Electric FROM meter_readings WHERE BranchID IN ($in) AND ReadingDate BETWEEN ? AND ? GROUP BY m", [...$scope, "$year-01-01", "$year-12-31"]) as $r) {
    $usage[$r['m']] = ['Water' => (float)$r['Water'], 'Electric' => (float)$r['Electric']];
}

// บิลทุกใบของเดือนที่เลือก (ผู้เช่าที่ถูกลบไปแล้วใช้เลขห้องในบิล)
$bills = rows($pdo, "SELECT b.*, u.Username, COALESCE(u.Username, b.RoomNumber, '-') AS Room FROM bills b LEFT JOIN users u ON u.UserID = b.UserID WHERE b.BranchID IN ($in) AND b.BillMonth = ? ORDER BY Room, b.BillID", [...$scope, $month]);
$parts = ['ค่าเช่าห้อง' => 0, 'ค่าไฟ' => 0, 'ค่าน้ำ' => 0, 'ค่าส่วนกลาง' => 0, 'ค่าอินเทอร์เน็ต' => 0, 'ค่าใช้จ่ายอื่นๆ' => 0, 'ค่าปรับ/ยอดค้างชำระ' => 0];
$electricByRoom = $byBranch = $owing = [];
foreach ($bills as $b) {
    $electric = $b['ElectricUnit'] * $b['ElectricRate'];
    $parts['ค่าเช่าห้อง'] += $b['RoomRent'];
    $parts['ค่าไฟ'] += $electric;
    $parts['ค่าน้ำ'] += $b['WaterUnit'] * $b['WaterRate'];
    $parts['ค่าส่วนกลาง'] += $b['CommonFee'];
    $parts['ค่าอินเทอร์เน็ต'] += $b['InternetFee'];
    $parts['ค่าปรับ/ยอดค้างชำระ'] += $b['Penalty'] + $b['LateFee'];
    $parts['ค่าใช้จ่ายอื่นๆ'] += $b['OtherFee'];
    $room = ($branchId ? '' : $branches[$b['BranchID']] . ' · ') . $b['Room'];
    $electricByRoom[$room] = ($electricByRoom[$room] ?? 0) + $electric;
    $byBranch[$b['BranchID']][$b['Status']] = ($byBranch[$b['BranchID']][$b['Status']] ?? 0) + $b['TotalAmount'];
    if ($b['Status'] !== 'Paid') $owing[] = $b;
}
$parts = array_filter($parts);
arsort($parts);
$electricByRoom = array_filter($electricByRoom);
arsort($electricByRoom);
usort($owing, fn($a, $b) => [$b['Status'], $b['TotalAmount']] <=> [$a['Status'], $a['TotalAmount']]); // ค้างชำระมาก่อนรอยืนยัน

$now = $amounts($month);
$total = array_sum($now);
$previous = array_sum($amounts($prevMonth));
$change = $previous > 0 ? ($total - $previous) / $previous * 100 : null;
$months = array_map(fn($i) => sprintf('%s-%02d', $year, $i), range(1, 12));

// ---------- ตัวช่วยวาดกราฟ ----------
// กราฟแท่งแนวนอน เรียงจากมากไปน้อย ($sum = ยอดรวมทั้งหมด ไว้คิดสัดส่วนเมื่อแสดงแค่บางรายการ)
function rankBars($items, $class, $sum = null) {
    $max = max($items);
    $sum ??= array_sum($items);
    echo '<ul class="rank">';
    foreach ($items as $label => $amount) {
        $tip = ['title' => $label, 'rows' => [[$class, 'จำนวน', baht($amount) . ' บาท'], ['', 'สัดส่วน', number_format($amount / $sum * 100, 1) . '%']]];
        echo '<li tabindex="0" data-tip="' . htmlspecialchars(json_encode($tip, JSON_UNESCAPED_UNICODE)) . '"><span class="rank-name">' . htmlspecialchars($label) . '</span><span class="rank-track"><i class="seg-' . $class . '" style="width: ' . round(max($amount / $max * 100, 0.5), 2) . '%"></i></span><span class="rank-value">' . baht($amount) . '</span></li>';
    }
    echo '</ul>';
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>รายงานเดือน<?= thaiMonth($month) ?> | HoraDorm</title>
    <link rel="stylesheet" href="assets/app.css?v=<?= filemtime('assets/app.css') ?>">
    <?= pwaHead() ?>
    <script src="assets/app.js?v=<?= filemtime('assets/app.js') ?>"></script>
</head>
<body>
    <nav class="navbar">
        <div class="nav-brand">HoraDorm</div>
        <div class="nav-links">
            <a href="dashboard.php">← แดชบอร์ด</a>
            <a href="logout.php" class="btn-logout">ออกจากระบบ</a>
        </div>
    </nav>

    <main class="container report">
        <div class="page-title">
            <h1>รายงานเดือน<?= thaiMonth($month) ?></h1>
            <p><strong><?= $branchId ? 'สาขา ' . htmlspecialchars($branches[$branchId]) : 'ทุกสาขา' ?></strong></p>
        </div>

        <!-- ตัวกรอง มีผลกับทุกกราฟในหน้า -->
        <form class="report-filter" method="GET">
            <?php if ($prevMonth >= $firstMonth): ?><a href="<?= htmlspecialchars($url($prevMonth)) ?>" class="btn-secondary" aria-label="เดือนก่อนหน้า">‹</a><?php else: ?><span class="btn-secondary is-disabled" aria-hidden="true">‹</span><?php endif; ?>
            <select name="month" class="form-input" aria-label="เลือกเดือน" autocomplete="off" onchange="this.form.submit()">
                <?php for ($m = $lastMonth; $m >= $firstMonth; $m = $shift($m, '-1')): ?>
                <option value="<?= $m ?>" <?= $m === $month ? 'selected' : '' ?>><?= thaiMonth($m) ?></option>
                <?php endfor; ?>
            </select>
            <?php if ($nextMonth <= $lastMonth): ?><a href="<?= htmlspecialchars($url($nextMonth)) ?>" class="btn-secondary" aria-label="เดือนถัดไป">›</a><?php else: ?><span class="btn-secondary is-disabled" aria-hidden="true">›</span><?php endif; ?>
            <select name="branch" class="form-input" aria-label="เลือกสาขา" autocomplete="off" onchange="this.form.submit()">
                <option value="0">ทุกสาขา</option>
                <?php foreach ($branches as $id => $name): ?>
                <option value="<?= (int)$id ?>" <?= $id === $branchId ? 'selected' : '' ?>>สาขา <?= htmlspecialchars($name) ?></option>
                <?php endforeach; ?>
            </select>
        </form>

        <!-- สรุปเดือนที่เลือก -->
        <div class="stats" data-live="stats">
            <div class="card stat">
                <p>ยอดเรียกเก็บ</p>
                <strong><?= baht($total) ?></strong>
                <small><?= count($bills) ?> บิล<?php if ($change !== null): ?> · <?= abs($change) < 0.05 ? 'เท่ากับ' : ($change > 0 ? '▲ เพิ่มขึ้น ' : '▼ ลดลง ') . number_format(abs($change), 1) . '% จาก' ?>เดือนก่อน<?php endif; ?></small>
            </div>
            <?php foreach (MONEY_SERIES as $key => [$class, $label]): ?>
            <div class="card stat">
                <p><i class="key seg-<?= $class ?>"></i><?= $label ?></p>
                <strong><?= baht($now[$key]) ?></strong>
                <small><?= $total > 0 ? number_format($now[$key] / $total * 100, 1) . '% ของยอดเรียกเก็บ' : 'ยังไม่มีบิล' ?></small>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- รายได้และยอดค้างทั้งปี -->
        <section class="card" data-live="money">
            <div class="section-head"><h2>รายได้และยอดค้าง ปี <?= $year ?></h2><span>บาท</span></div>
            <p class="chart-note">นับตามเดือนของบิล กดที่แท่งเพื่อดูเดือนนั้น</p>
            <div class="legend"><?php foreach (MONEY_SERIES as [$class, $label]): ?><span><i class="key seg-<?= $class ?>"></i><?= $label ?></span><?php endforeach; ?></div>
            <?php monthChart("รายได้และยอดค้าง ปี $year", $months, MONEY_SERIES, $amounts, 'บาท', $month, $barUrl); ?>
        </section>

        <div class="grid-2">
            <section class="card">
                <h2>เงินเดือนนี้มาจากอะไร</h2>
                <?php if ($parts): rankBars($parts, 'paid'); else: ?><div class="empty"><strong>ยังไม่มีบิลในเดือนนี้</strong>เลือกเดือนอื่นด้านบนได้</div><?php endif; ?>
            </section>
            <section class="card">
                <h2>ค่าไฟแต่ละห้อง</h2>
                <?php if ($electricByRoom): ?>
                    <?php rankBars(array_slice($electricByRoom, 0, 8, true), 'electric', array_sum($electricByRoom)); ?>
                    <?php if (count($electricByRoom) > 8): ?>
                    <details class="report-more"><summary>ดูอีก <?= count($electricByRoom) - 8 ?> ห้อง</summary>
                        <div class="table-responsive scroll-box" tabindex="0" role="region" aria-label="ค่าไฟห้องที่เหลือ"><table><thead><tr><th>ห้อง</th><th class="num">ค่าไฟ (บาท)</th></tr></thead><tbody>
                            <?php foreach (array_slice($electricByRoom, 8, null, true) as $room => $amount): ?><tr><td><?= htmlspecialchars($room) ?></td><td class="num"><?= baht($amount) ?></td></tr><?php endforeach; ?>
                        </tbody></table></div>
                    </details>
                    <?php endif; ?>
                <?php else: ?><div class="empty"><strong>ยังไม่มีค่าไฟในเดือนนี้</strong>จะแสดงเมื่อออกบิลแล้ว</div><?php endif; ?>
            </section>
        </div>

        <!-- การใช้น้ำไฟ คนละหน่วยจึงแยกเป็นสองกราฟ -->
        <div class="grid-2">
            <?php foreach (['Electric' => ['electric', 'ใช้ไฟฟ้า'], 'Water' => ['water', 'ใช้น้ำ']] as $key => $item): ?>
            <section class="card">
                <div class="section-head"><h2><?= $item[1] ?> ปี <?= $year ?></h2><span>หน่วย</span></div>
                <?php monthChart("$item[1] ปี $year", $months, [$key => $item], fn($m) => [$key => $usage[$m][$key] ?? 0], 'หน่วย', $month, $barUrl); ?>
            </section>
            <?php endforeach; ?>
        </div>

        <!-- บิลที่ยังเก็บเงินไม่ได้ -->
        <section class="card" data-live="owing">
            <div class="section-head"><h2>บิลที่ยังไม่ได้รับเงิน เดือน<?= thaiMonth($month) ?></h2><span><?= count($owing) ?> บิล</span></div>
            <?php if ($owing): ?>
            <div class="table-responsive scroll-box" tabindex="0" role="region" aria-label="บิลที่ยังไม่ได้รับเงิน"><table>
                <thead><tr><?php if (!$branchId): ?><th>สาขา</th><?php endif; ?><th>ห้อง</th><th>สถานะ</th><th>ครบกำหนด</th><th class="num">ยอด (บาท)</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($owing as $b): ?>
                    <tr>
                        <?php if (!$branchId): ?><td><?= htmlspecialchars($branches[$b['BranchID']]) ?></td><?php endif; ?>
                        <td><strong><?= htmlspecialchars($b['Room']) ?></strong></td>
                        <td><?= $b['Status'] === 'Pending' ? '<span class="badge badge-pending">รอยืนยันสลิป</span>' : billBadge($b['Status']) ?></td>
                        <td class="nowrap <?= isOverdue($b) ? 'overdue' : '' ?>"><?= $b['DueDate'] ? thaiDate($b['DueDate']) : '-' ?></td>
                        <td class="num"><?= baht($b['TotalAmount']) ?></td>
                        <td><?php if ($b['Username'] !== null): ?><a class="btn-action btn-manage" href="billing.php?branch_id=<?= (int)$b['BranchID'] ?>&user_id=<?= (int)$b['UserID'] ?>">เปิดบิล</a><?php endif; ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php else: ?>
            <div class="empty"><strong><?= $bills ? 'เก็บเงินครบทุกบิลแล้ว' : 'ยังไม่มีบิลในเดือนนี้' ?></strong></div>
            <?php endif; ?>
        </section>

        <?php if (!$branchId && count($branches) > 1): ?>
        <section class="card">
            <h2>เปรียบเทียบสาขา เดือน<?= thaiMonth($month) ?></h2>
            <div class="table-responsive"><table>
                <thead><tr><th>สาขา</th><th class="num">เรียกเก็บ</th><?php foreach (MONEY_SERIES as [, $label]): ?><th class="num"><?= $label ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                    <?php foreach ($branches as $id => $name): $row = $byBranch[$id] ?? []; ?>
                    <tr><td><a href="<?= htmlspecialchars($url($month, $id)) ?>"><?= htmlspecialchars($name) ?></a></td><td class="num"><strong><?= baht(array_sum($row)) ?></strong></td><?php foreach (MONEY_SERIES as $key => $_): ?><td class="num"><?= baht($row[$key] ?? 0) ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
        <?php endif; ?>

        <section class="card">
            <details class="report-more"><summary>ดูตัวเลขทั้งปี <?= $year ?> เป็นตาราง</summary>
                <div class="table-responsive"><table>
                    <thead><tr><th>เดือน</th><th class="num">เรียกเก็บ</th><?php foreach (MONEY_SERIES as [, $label]): ?><th class="num"><?= $label ?></th><?php endforeach; ?><th class="num">ไฟ (หน่วย)</th><th class="num">น้ำ (หน่วย)</th></tr></thead>
                    <tbody>
                        <?php foreach ($months as $m): $row = $amounts($m); ?>
                        <tr><td class="nowrap"><?= thaiMonth($m) ?></td><td class="num"><strong><?= baht(array_sum($row)) ?></strong></td><?php foreach ($row as $amount): ?><td class="num"><?= baht($amount) ?></td><?php endforeach; ?><td class="num"><?= units($usage[$m]['Electric'] ?? 0) ?></td><td class="num"><?= units($usage[$m]['Water'] ?? 0) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
            </details>
        </section>
    </main>

    <?php chartTip(); ?>

</body>
</html>
