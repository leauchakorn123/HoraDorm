<?php
// ออกบิลทุกห้องในสาขาพร้อมกัน
require 'config.php';
require 'ui.php';
require_once 'push.php';
requireAdmin();

$branch = requireBranch($pdo, isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : null);
$branchId = (int)$branch['BranchID'];
$error = '';

$month = $_GET['month'] ?? '';
if (!is_string($month) || !preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$pageUrl = "bill_all.php?branch_id=$branchId&month=$month";

// ผู้เช่าที่เปิดใช้งาน พร้อมหน่วยมิเตอร์ของเดือน และบิลล่าสุดไว้เป็นค่าตั้งต้น
$stmt = $pdo->prepare("SELECT u.UserID, u.Username, u.RoomNumber, TRIM(CONCAT(COALESCE(u.FirstName, ''), ' ', COALESCE(u.LastName, ''))) AS FullName,
        m.Readings, m.Water, m.Electric, b.BillID, b.TotalAmount, b.Status, l.RoomRent, l.CommonFee, l.InternetFee
    FROM users u
    LEFT JOIN (SELECT UserID, COUNT(*) AS Readings, SUM(WaterUsed) AS Water, SUM(ElectricUsed) AS Electric FROM meter_readings WHERE DATE_FORMAT(ReadingDate, '%Y-%m') = ? GROUP BY UserID) m ON m.UserID = u.UserID
    LEFT JOIN bills b ON b.BillID = (SELECT MAX(BillID) FROM bills WHERE UserID = u.UserID AND BillMonth = ?)
    LEFT JOIN bills l ON l.BillID = (SELECT MAX(BillID) FROM bills WHERE UserID = u.UserID)
    WHERE u.AdminID = ? AND u.BranchID = ? AND u.Role = 'Tenant' AND u.IsActive = 1 ORDER BY u.Username");
$stmt->execute([$month, $month, $_SESSION['admin_id'], $branchId]);
$rooms = array_column($stmt->fetchAll(), null, 'UserID');

$posted = $_SERVER['REQUEST_METHOD'] === 'POST';
$input = fn($name, $id) => is_string($_POST[$name][$id] ?? null) ? trim($_POST[$name][$id]) : '';
$issueDate = $posted ? ($_POST['issue_date'] ?? '') : date('Y-m-d');
$dueDate = $posted ? ($_POST['due_date'] ?? '') : nextDueDate(date('Y-m-d'), $branch['DueDay']);

if ($posted) {
    $bills = [];
    $skipped = 0;
    if (!isDate($issueDate) || !isDate($dueDate)) $error = 'กรุณาเลือกวันออกบิลและวันครบกำหนด';
    elseif ($dueDate < $issueDate) $error = 'วันครบกำหนดต้องไม่อยู่ก่อนวันออกบิล';

    foreach ($rooms as $id => $room) {
        if ($error || $input('pick', $id) !== '1') continue;
        if ($room['BillID']) { // มีคนออกบิลไปก่อนระหว่างที่เปิดหน้านี้ไว้
            $skipped++;
            continue;
        }
        $rent = moneyInput($input('rent', $id));
        $common = moneyInput($input('common', $id));
        $internet = moneyInput($input('internet', $id));
        if ($rent === null || $common === null || $internet === null) {
            $error = 'ห้อง ' . $room['Username'] . ' จำนวนเงินต้องเป็นตัวเลขตั้งแต่ 0 ขึ้นไป';
            continue;
        }
        // ใช้หน่วยจากฐานข้อมูลและอัตราของสาขา ไม่รับค่าจากฟอร์ม
        $total = $rent + round($room['Water'] * $branch['WaterRate'], 2) + round($room['Electric'] * $branch['ElectricRate'], 2) + $common + $internet;
        $bills[] = [$branchId, $id, $room['RoomNumber'] ?: mb_substr($room['Username'], 0, 20), $month, $issueDate, $dueDate, $rent, $room['Water'] ?? 0, $branch['WaterRate'], $room['Electric'] ?? 0, $branch['ElectricRate'], $common, $internet, $branch['LateFeeRate'], $branch['LateFeeDaily'], $total];
    }
    if (!$error && !$bills) $error = $skipped ? 'ห้องที่เลือกมีบิลเดือนนี้แล้ว จึงไม่ได้ออกซ้ำ' : 'กรุณาเลือกอย่างน้อย 1 ห้อง';

    if (!$error) {
        try {
            // บันทึกครบทุกห้อง หรือไม่บันทึกเลย
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO bills (BranchID, UserID, RoomNumber, BillMonth, IssueDate, DueDate, RoomRent, WaterUnit, WaterRate, ElectricUnit, ElectricRate, CommonFee, InternetFee, LateFeeRate, LateFeeDaily, TotalAmount, Status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Unpaid')");
            foreach ($bills as $bill) $stmt->execute($bill);
            $pdo->commit();
            $messages = [];
            foreach ($bills as $bill) $messages[$bill[1]] = ['บิลเดือน' . thaiMonth($month) . ' มาแล้ว', 'ยอด ' . baht($bill[15]) . ' บาท' . ($bill[5] ? ' ครบกำหนด ' . thaiDate($bill[5]) : ''), 'tenant_bills.php', 'bill'];
            notifyEach($pdo, 'Tenant', $messages);
            $_SESSION['flash_success'] = 'ออกบิลเดือน' . thaiMonth($month) . ' แล้ว ' . count($bills) . ' ห้อง รวม ' . baht(array_sum(array_map(fn($bill) => $bill[15], $bills))) . ' บาท' . ($skipped ? " (ข้าม $skipped ห้องที่มีบิลแล้ว)" : '');
            redirect('dashboard.php'); // บันทึกแล้วปิดฟอร์ม
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Bill all: ' . $e->getMessage());
            $error = 'ออกบิลไม่สำเร็จ ยังไม่มีห้องไหนถูกบันทึก กรุณาลองใหม่';
        }
    }
}

$waiting = array_filter($rooms, fn($r) => !$r['BillID']);
$noMeter = count(array_filter($waiting, fn($r) => !$r['Readings']));
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ออกบิลทุกห้อง | HoraDorm</title>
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

    <main class="container">
        <div class="page-title"><h1>ออกบิลทุกห้อง</h1><p>สาขา <strong><?= htmlspecialchars($branch['BranchName']) ?></strong></p></div>
        <?php if ($error): ?><div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="card">
            <form method="GET" class="form-group">
                <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                <label class="form-label" for="month">ประจำเดือน</label>
                <input type="month" name="month" id="month" class="form-input" value="<?= $month ?>" required onchange="if (this.value) this.form.submit()">
            </form>

            <form method="POST" action="<?= htmlspecialchars($pageUrl) ?>" id="bill_form">
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="issue_date">วันออกบิล</label>
                        <input type="date" name="issue_date" id="issue_date" class="form-input" value="<?= htmlspecialchars(is_string($issueDate) ? $issueDate : '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="due_date">วันครบกำหนดชำระ</label>
                        <input type="date" name="due_date" id="due_date" class="form-input" value="<?= htmlspecialchars(is_string($dueDate) ? $dueDate : '') ?>" required>
                    </div>
                </div>
                <p class="form-lead">ค่าน้ำหน่วยละ <?= units($branch['WaterRate']) ?> บาท · ค่าไฟหน่วยละ <?= units($branch['ElectricRate']) ?> บาท · <?= $branch['LateFeeRate'] > 0 ? 'ค่าปรับ' . ($branch['LateFeeDaily'] ? 'วันละ ' : ' ') . units($branch['LateFeeRate']) . ' บาท' : 'ไม่คิดค่าปรับ' ?> <a href="branch_settings.php?branch_id=<?= $branchId ?>">เปลี่ยนในตั้งค่าบิล</a></p>
                <?php if ($noMeter): ?><div class="alert alert-error">มี <?= $noMeter ?> ห้องที่ยังไม่จดมิเตอร์ของเดือนนี้ จึงไม่ได้ติ๊กให้ ถ้าติ๊กเอง ค่าน้ำและค่าไฟจะเป็น 0</div><?php endif; ?>

                <?php if (!$rooms): ?>
                <div class="empty"><strong>ยังไม่มีผู้เช่าที่เปิดใช้งานในสาขานี้</strong></div>
                <?php else: ?>
                <?php if ($waiting): ?><label class="check-line"><input type="checkbox" id="pick_all"> เลือกทุกห้องที่จดมิเตอร์แล้ว</label><?php endif; ?>
                <div class="table-responsive">
                    <table class="bulk-table">
                        <thead><tr><th>ห้อง</th><th class="num">ค่าเช่า</th><th class="num">ค่าน้ำ</th><th class="num">ค่าไฟ</th><th class="num">ส่วนกลาง</th><th class="num">เน็ต</th><th class="num">รวม (บาท)</th></tr></thead>
                        <tbody>
                            <?php foreach ($rooms as $id => $r): ?>
                            <?php if ($r['BillID']): ?>
                            <tr class="is-done">
                                <td><strong><?= htmlspecialchars($r['Username']) ?></strong> <?= billBadge($r['Status']) ?><small><?= htmlspecialchars($r['FullName']) ?></small></td>
                                <td colspan="5">มีบิลเดือนนี้แล้ว <a href="billing.php?branch_id=<?= $branchId ?>&user_id=<?= $id ?>">เปิดดู</a></td>
                                <td class="num" data-label="รวม"><?= baht($r['TotalAmount']) ?></td>
                            </tr>
                            <?php else:
                                $water = round($r['Water'] * $branch['WaterRate'], 2);
                                $electric = round($r['Electric'] * $branch['ElectricRate'], 2);
                                $picked = $posted ? $input('pick', $id) === '1' : (bool)$r['Readings'];
                                $value = fn($name, $default) => htmlspecialchars($posted ? $input($name, $id) : (string)(float)$default);
                            ?>
                            <tr data-fixed="<?= $water + $electric ?>" <?= $r['Readings'] ? 'data-metered' : '' ?>>
                                <td>
                                    <label class="bulk-pick"><input type="checkbox" name="pick[<?= $id ?>]" value="1" <?= $picked ? 'checked' : '' ?>> <strong><?= htmlspecialchars($r['Username']) ?></strong></label>
                                    <small><?= htmlspecialchars($r['FullName']) ?></small>
                                    <?php if (!$r['Readings']): ?><small class="overdue">ยังไม่จดมิเตอร์ <a href="meter_reading.php?branch_id=<?= $branchId ?>&user_id=<?= $id ?>">จดเลย</a></small><?php endif; ?>
                                    <?php if ($r['RoomRent'] === null): ?><small class="overdue">บิลแรก ตรวจค่าเช่าด้วย</small><?php endif; ?>
                                </td>
                                <td class="num" data-label="ค่าเช่า"><input type="number" step="0.01" min="0" name="rent[<?= $id ?>]" class="form-input" value="<?= $value('rent', $r['RoomRent'] ?? 3500) ?>" aria-label="ค่าเช่าห้อง <?= htmlspecialchars($r['Username']) ?>"></td>
                                <td class="num" data-label="ค่าน้ำ"><span><?= baht($water) ?><small><?= units($r['Water']) ?> หน่วย</small></span></td>
                                <td class="num" data-label="ค่าไฟ"><span><?= baht($electric) ?><small><?= units($r['Electric']) ?> หน่วย</small></span></td>
                                <td class="num" data-label="ส่วนกลาง"><input type="number" step="0.01" min="0" name="common[<?= $id ?>]" class="form-input" value="<?= $value('common', $r['CommonFee'] ?? 0) ?>" aria-label="ค่าส่วนกลางห้อง <?= htmlspecialchars($r['Username']) ?>"></td>
                                <td class="num" data-label="เน็ต"><input type="number" step="0.01" min="0" name="internet[<?= $id ?>]" class="form-input" value="<?= $value('internet', $r['InternetFee'] ?? 0) ?>" aria-label="ค่าอินเทอร์เน็ตห้อง <?= htmlspecialchars($r['Username']) ?>"></td>
                                <td class="num" data-label="รวม"><strong class="row-total"></strong></td>
                            </tr>
                            <?php endif; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($waiting): ?>
                <p class="form-note">ค่าเช่า ส่วนกลาง และเน็ต ดึงจากบิลล่าสุดของแต่ละห้อง ถ้ามีค่าใช้จ่ายอื่น เช่น ค่าที่จอดรถ ให้ออกบิลก่อนแล้วกดแก้ไขบิลของห้องนั้น</p>
                <div class="summary-box">
                    <h3>เลือก <span id="picked">0</span> ห้อง</h3>
                    <div class="total-price"><span id="grand_total">0.00</span> ฿</div>
                </div>
                <button type="submit" class="btn-submit" id="save">ออกบิลที่เลือก</button>
                <?php else: ?>
                <div class="empty"><strong>ออกบิลเดือน<?= thaiMonth($month) ?>ครบทุกห้องแล้ว</strong></div>
                <?php endif; ?>
                <?php endif; ?>
            </form>
        </div>
    </main>

    <?php if ($waiting): ?>
    <script>
        const form = document.getElementById('bill_form');
        const rows = [...form.querySelectorAll('tr[data-fixed]')];
        const metered = rows.filter(row => 'metered' in row.dataset);
        const pickAll = document.getElementById('pick_all');
        const box = row => row.querySelector('input[type=checkbox]');
        const baht = n => n.toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        function update() {
            let count = 0, total = 0;
            for (const row of rows) {
                const sum = [...row.querySelectorAll('input[type=number]')].reduce((s, input) => s + (parseFloat(input.value) || 0), parseFloat(row.dataset.fixed));
                row.querySelector('.row-total').textContent = baht(sum);
                row.classList.toggle('is-off', !box(row).checked);
                if (box(row).checked) { count++; total += sum; }
            }
            document.getElementById('picked').textContent = count;
            document.getElementById('grand_total').textContent = baht(total);
            document.getElementById('save').disabled = !count;
            pickAll.checked = metered.length > 0 && metered.every(row => box(row).checked);
            pickAll.disabled = !metered.length;
        }
        form.addEventListener('input', event => {
            if (event.target === pickAll) metered.forEach(row => box(row).checked = pickAll.checked);
            update();
        });
        form.addEventListener('submit', () => {
            form.dataset.confirm = `ออกบิล ${document.getElementById('picked').textContent} ห้อง ใช่ไหม?\nรวม ${document.getElementById('grand_total').textContent} บาท ผู้เช่าจะเห็นบิลทันที`;
        });
        addEventListener('pageshow', update); // กดย้อนกลับมา เบราว์เซอร์อาจจำช่องที่ติ๊กไว้
        update();
    </script>
    <?php endif; ?>
</body>
</html>
