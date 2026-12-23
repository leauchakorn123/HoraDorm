<?php
require 'config.php';
require 'ui.php';
requireAdmin();

$branchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0;
$userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

requireBranch($pdo, $branchId);

$success = $_SESSION['flash_success'] ?? '';
$error = '';
unset($_SESSION['flash_success']);

// ดึงผู้เช่าที่เลือก (ต้องเป็นผู้เช่าของ Admin คนนี้เท่านั้น)
$tenant = null;
if ($userId > 0) {
    $stmt = $pdo->prepare("SELECT UserID, Username, RoomNumber, FirstName, LastName FROM users WHERE UserID = ? AND AdminID = ? AND BranchID = ?");
    $stmt->execute([$userId, $_SESSION['admin_id'], $branchId]);
    $tenant = $stmt->fetch() ?: null;
    if (!$tenant) $error = 'ไม่พบผู้เช่าที่เลือก กรุณาเลือกใหม่';
}

// Username คือหมายเลขห้อง จึงใช้เป็นชื่อห้องที่แสดงบนหน้าจอ
$roomLabel = $tenant['Username'] ?? '';
$tenantName = $tenant ? trim(($tenant['FirstName'] ?? '') . ' ' . ($tenant['LastName'] ?? '')) : '';

// รายการที่กำลังแก้ไข
$editId = (int)($_GET['edit'] ?? 0);
$editReading = null;
if ($tenant && $editId) {
    $stmt = $pdo->prepare("SELECT * FROM meter_readings WHERE ReadingID = ? AND UserID = ?");
    $stmt->execute([$editId, $tenant['UserID']]);
    $editReading = $stmt->fetch() ?: null;
    if (!$editReading) $error = 'ไม่พบรายการมิเตอร์ที่ต้องการแก้ไข';
}

// หน่วยที่ใช้ มิเตอร์วนจาก 9999 กลับไป 0000
function meterUsed($prev, $curr) {
    return round($curr >= $prev ? $curr - $prev : 10000 - $prev + $curr, 2);
}

// หน่วยรวมของเดือน ใช้วิธีเดียวกับหน้าสร้างบิล
function monthUnits($pdo, $userId, $month) {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(WaterUsed), 0) AS Water, COALESCE(SUM(ElectricUsed), 0) AS Electric FROM meter_readings WHERE UserID = ? AND DATE_FORMAT(ReadingDate, '%Y-%m') = ?");
    $stmt->execute([$userId, $month]);
    return array_map('floatval', $stmt->fetch());
}

// แก้รายการมิเตอร์ พร้อมรายการถัดไปที่ใช้เลขนี้เป็นเลขครั้งก่อน และบิลที่ยังค้างชำระ คืนข้อความสรุป
function updateReading($pdo, $tenant, $reading, $date, $meter) {
    // รายการก่อนหน้าและถัดไป เรียงตามวันที่จด
    $near = function ($sign, $order) use ($pdo, $tenant, $reading) {
        $stmt = $pdo->prepare("SELECT * FROM meter_readings WHERE UserID = ? AND (ReadingDate $sign ? OR (ReadingDate = ? AND ReadingID $sign ?)) ORDER BY ReadingDate $order, ReadingID $order LIMIT 1 FOR UPDATE");
        $stmt->execute([$tenant['UserID'], $reading['ReadingDate'], $reading['ReadingDate'], $reading['ReadingID']]);
        return $stmt->fetch();
    };
    $before = $near('<', 'DESC');
    $next = $near('>', 'ASC');
    if ($before && $date < $before['ReadingDate']) throw new DomainException('วันที่จดต้องไม่อยู่ก่อนรายการก่อนหน้า (' . thaiDate($before['ReadingDate']) . ')');
    if ($next && $date > $next['ReadingDate']) throw new DomainException('วันที่จดต้องไม่อยู่หลังรายการถัดไป (' . thaiDate($next['ReadingDate']) . ')');

    $months = array_unique(array_map(fn($d) => substr($d, 0, 7), array_filter([$reading['ReadingDate'], $date, $next['ReadingDate'] ?? null])));
    $oldUnits = [];
    foreach ($months as $month) $oldUnits[$month] = monthUnits($pdo, $tenant['UserID'], $month);

    $pdo->prepare("UPDATE meter_readings SET ReadingDate = ?, PrevWater = ?, CurrWater = ?, WaterUsed = ?, PrevElectric = ?, CurrElectric = ?, ElectricUsed = ? WHERE ReadingID = ?")
        ->execute([$date, $meter['prev_water'], $meter['curr_water'], meterUsed($meter['prev_water'], $meter['curr_water']), $meter['prev_electric'], $meter['curr_electric'], meterUsed($meter['prev_electric'], $meter['curr_electric']), $reading['ReadingID']]);

    $notes = [];
    if ($next) {
        $changed = false;
        foreach (['Water' => 'curr_water', 'Electric' => 'curr_electric'] as $kind => $field) {
            if ($next["Prev$kind"] != $reading["Curr$kind"] || $next["Prev$kind"] == $meter[$field]) continue;
            $pdo->prepare("UPDATE meter_readings SET Prev$kind = ?, {$kind}Used = ? WHERE ReadingID = ?")
                ->execute([$meter[$field], meterUsed($meter[$field], (float)$next["Curr$kind"]), $next['ReadingID']]);
            $changed = true;
        }
        if ($changed) $notes[] = 'ปรับเลขครั้งก่อนของรายการวันที่ ' . thaiDate($next['ReadingDate']) . ' ให้ตรงกันแล้ว';
    }

    foreach ($months as $month) {
        $units = monthUnits($pdo, $tenant['UserID'], $month);
        if ($units == $oldUnits[$month]) continue;
        $stmt = $pdo->prepare("SELECT * FROM bills WHERE UserID = ? AND BillMonth = ? FOR UPDATE");
        $stmt->execute([$tenant['UserID'], $month]);
        foreach ($stmt->fetchAll() as $bill) {
            if ($bill['Status'] !== 'Unpaid') {
                $notes[] = 'บิลเดือน' . thaiMonth($month) . ($bill['Status'] === 'Paid' ? ' ชำระแล้ว' : ' มีสลิปรอตรวจ') . ' จึงคงยอดเดิม ' . baht($bill['TotalAmount']) . ' บาท';
                continue;
            }
            $cost = fn($water, $electric) => round($water * $bill['WaterRate'], 2) + round($electric * $bill['ElectricRate'], 2);
            $total = $bill['TotalAmount'] - $cost($bill['WaterUnit'], $bill['ElectricUnit']) + $cost($units['Water'], $units['Electric']);
            $pdo->prepare("UPDATE bills SET WaterUnit = ?, ElectricUnit = ?, TotalAmount = ? WHERE BillID = ?")->execute([$units['Water'], $units['Electric'], $total, $bill['BillID']]);
            $notes[] = 'ปรับยอดบิลเดือน' . thaiMonth($month) . ' จาก ' . baht($bill['TotalAmount']) . ' เป็น ' . baht($total) . ' บาท';
        }
    }
    return implode(' · ', ['แก้ไขมิเตอร์ห้อง ' . $tenant['Username'] . ' แล้ว', ...$notes]);
}

// ---------------------------------------------------------
// ส่วนจัดการเมื่อกดบันทึก (POST)
// ---------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tenant && (!$editId || $editReading)) {
    $readingDate = $_POST['reading_date'] ?? '';
    $meter = [];
    foreach (['prev_water', 'curr_water', 'prev_electric', 'curr_electric'] as $field) {
        $value = $_POST[$field] ?? '';
        if (!is_numeric($value) || $value < 0 || $value >= 10000) $error = 'เลขมิเตอร์ต้องอยู่ระหว่าง 0 ถึง 9999';
        else $meter[$field] = round((float)$value, 2);
    }
    if (!isDate($readingDate)) $error = 'กรุณาเลือกวันที่จดมิเตอร์';

    if (!$error) {
        try {
            $pdo->beginTransaction();
            if ($editReading) {
                $success = updateReading($pdo, $tenant, $editReading, $readingDate, $meter);
            } else {
                // รายการเดิมทุกอย่าง = กดบันทึกซ้ำ
                $stmt = $pdo->prepare("SELECT 1 FROM meter_readings WHERE UserID = ? AND ReadingDate = ? AND PrevWater = ? AND CurrWater = ? AND PrevElectric = ? AND CurrElectric = ?");
                $stmt->execute([$tenant['UserID'], $readingDate, $meter['prev_water'], $meter['curr_water'], $meter['prev_electric'], $meter['curr_electric']]);
                if ($stmt->fetch()) throw new DomainException('รายการนี้บันทึกไว้แล้ว จึงไม่ได้เพิ่มซ้ำ');

                // ยังเก็บ RoomNumber ไว้ด้วย เพื่อให้รู้ห้องแม้ผู้เช่าถูกลบไปแล้ว
                $roomNumber = $tenant['RoomNumber'] ?: mb_substr($tenant['Username'], 0, 20);
                $stmt = $pdo->prepare("INSERT INTO meter_readings (BranchID, UserID, RoomNumber, ReadingDate, PrevWater, CurrWater, WaterUsed, PrevElectric, CurrElectric, ElectricUsed, RecordedBy) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$branchId, $tenant['UserID'], $roomNumber, $readingDate, $meter['prev_water'], $meter['curr_water'], meterUsed($meter['prev_water'], $meter['curr_water']), $meter['prev_electric'], $meter['curr_electric'], meterUsed($meter['prev_electric'], $meter['curr_electric']), $_SESSION['admin_id']]);
                $success = "บันทึกมิเตอร์ห้อง $roomLabel สำเร็จ!";
            }
            $pdo->commit();
            $_SESSION['flash_success'] = $success;
            redirect("meter_reading.php?branch_id=$branchId&user_id=" . $tenant['UserID']); // กันบันทึกซ้ำเมื่อรีเฟรช
        } catch (DomainException $e) {
            $pdo->rollBack();
            $error = $e->getMessage();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Save meter: ' . $e->getMessage());
            $error = 'บันทึกมิเตอร์ไม่สำเร็จ กรุณาลองใหม่';
        }
    }
}

// ดึงประวัติเฉพาะผู้เช่าคนนี้ หรือดึงรายชื่อให้เลือกถ้ายังไม่ได้เลือกผู้เช่า
$meterHistory = [];
$tenants = [];
if ($tenant) {
    $stmt = $pdo->prepare("SELECT * FROM meter_readings WHERE UserID = ? ORDER BY ReadingDate DESC, ReadingID DESC");
    $stmt->execute([$tenant['UserID']]);
    $meterHistory = $stmt->fetchAll();
} else {
    $stmt = $pdo->prepare("SELECT UserID, Username, FirstName, LastName FROM users WHERE AdminID = ? AND BranchID = ? AND Role = 'Tenant' ORDER BY Username");
    $stmt->execute([$_SESSION['admin_id'], $branchId]);
    $tenants = $stmt->fetchAll();
}

// ค่าในฟอร์ม: ที่เพิ่งกรอก หรือรายการที่แก้ หรือเลขปัจจุบันของการจดครั้งล่าสุดเป็นเลขครั้งก่อน
$form = $editReading
    ? ['reading_date' => $editReading['ReadingDate'], 'prev_water' => (float)$editReading['PrevWater'], 'curr_water' => (float)$editReading['CurrWater'], 'prev_electric' => (float)$editReading['PrevElectric'], 'curr_electric' => (float)$editReading['CurrElectric']]
    : ['reading_date' => date('Y-m-d'), 'prev_water' => $meterHistory[0]['CurrWater'] ?? '0', 'curr_water' => '', 'prev_electric' => $meterHistory[0]['CurrElectric'] ?? '0', 'curr_electric' => ''];
foreach ($form as $key => $value) $form[$key] = htmlspecialchars((string)(is_string($_POST[$key] ?? null) ? $_POST[$key] : $value));
$pageUrl = $tenant ? "meter_reading.php?branch_id=$branchId&user_id=" . $tenant['UserID'] : '';
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>บันทึกมิเตอร์<?= $tenant ? 'ห้อง ' . htmlspecialchars($roomLabel) : '' ?> | HoraDorm</title>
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
        <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php if (!$tenant): ?>
        <div class="card">
            <div class="page-header"><h2>เลือกห้องที่ต้องการจดมิเตอร์</h2></div>
            <?php if (empty($tenants)): ?>
                <div class="empty">ยังไม่มีผู้เช่าในระบบ</div>
            <?php else: ?>
                <form method="GET">
                    <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                    <div class="form-group">
                        <label class="form-label" for="user_id">ห้อง / ผู้เช่า</label>
                        <select name="user_id" id="user_id" class="form-input" required>
                            <option value="">-- เลือกห้อง --</option>
                            <?php foreach ($tenants as $t): ?>
                            <option value="<?= (int)$t['UserID'] ?>"><?= htmlspecialchars(trim($t['Username'] . ' ' . ($t['FirstName'] ?? '') . ' ' . ($t['LastName'] ?? ''))) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn-submit">ถัดไป</button>
                </form>
            <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="card">
            <div class="header-section">
                <div class="page-header">
                    <h2><?= $editReading ? 'แก้ไขมิเตอร์วันที่ ' . thaiDate($editReading['ReadingDate']) : 'บันทึกมิเตอร์น้ำและไฟฟ้า' ?> (ห้อง <?= htmlspecialchars($roomLabel) ?>)</h2>
                    <?php if ($tenantName !== ''): ?><p>ผู้เช่า: <?= htmlspecialchars($tenantName) ?></p><?php endif; ?>
                </div>
                <?php if ($editReading): ?><a href="<?= htmlspecialchars($pageUrl) ?>" class="btn-secondary">ยกเลิกการแก้ไข</a><?php endif; ?>
            </div>
            <?php if ($editReading): ?><p class="form-lead">บิลของเดือนนี้ที่ยังค้างชำระจะปรับยอดให้อัตโนมัติ บิลที่ส่งสลิปหรือชำระแล้วจะไม่เปลี่ยน</p><?php endif; ?>

            <?php formFold($success && !$error, 'จดมิเตอร์เพิ่ม'); ?>
            <form method="POST">
                <div class="form-group">
                    <label class="form-label" for="reading_date">วันที่จดมิเตอร์</label>
                    <input type="date" name="reading_date" id="reading_date" class="form-input" value="<?= $form['reading_date'] ?>" required>
                </div>

                <div class="form-grid utility">
                    <div>
                        <h4 class="water">💧 ค่าน้ำประปา</h4>
                        <div class="form-group">
                            <label class="form-label" for="prev_water">เลขมิเตอร์ครั้งก่อน</label>
                            <input type="number" step="0.01" name="prev_water" id="prev_water" class="form-input" min="0" max="9999.99" value="<?= $form['prev_water'] ?>" required oninput="calculateUsage()">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="curr_water">เลขมิเตอร์ครั้งปัจจุบัน</label>
                            <input type="number" step="0.01" name="curr_water" id="curr_water" class="form-input" min="0" max="9999.99" value="<?= $form['curr_water'] ?>" required oninput="calculateUsage()">
                        </div>
                        <div class="calc-box">
                            น้ำที่ใช้
                            <div><span id="display_water_used">0</span> หน่วย</div>
                        </div>
                        <p class="form-note overdue" id="water_wrapped" hidden>เลขปัจจุบันน้อยกว่าครั้งก่อน คิดเป็นมิเตอร์วนรอบ ถ้าไม่ใช่ให้ตรวจเลขอีกครั้ง</p>
                    </div>

                    <div>
                        <h4 class="electric">⚡ ค่าไฟฟ้า</h4>
                        <div class="form-group">
                            <label class="form-label" for="prev_electric">เลขมิเตอร์ครั้งก่อน</label>
                            <input type="number" step="0.01" name="prev_electric" id="prev_electric" class="form-input" min="0" max="9999.99" value="<?= $form['prev_electric'] ?>" required oninput="calculateUsage()">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="curr_electric">เลขมิเตอร์ครั้งปัจจุบัน</label>
                            <input type="number" step="0.01" name="curr_electric" id="curr_electric" class="form-input" min="0" max="9999.99" value="<?= $form['curr_electric'] ?>" required oninput="calculateUsage()">
                        </div>
                        <div class="calc-box">
                            ไฟที่ใช้
                            <div><span id="display_electric_used">0</span> หน่วย</div>
                        </div>
                        <p class="form-note overdue" id="electric_wrapped" hidden>เลขปัจจุบันน้อยกว่าครั้งก่อน คิดเป็นมิเตอร์วนรอบ ถ้าไม่ใช่ให้ตรวจเลขอีกครั้ง</p>
                    </div>
                </div>

                <button type="submit" class="btn-submit"><?= $editReading ? 'บันทึกการแก้ไข' : 'บันทึกข้อมูลมิเตอร์' ?></button>
            </form>
            </details>
        </div>

        <div class="card">
            <div class="page-header"><h2>ประวัติการจดมิเตอร์ (ห้อง <?= htmlspecialchars($roomLabel) ?>)</h2></div>
            
            <?php meterTable($meterHistory, 'บันทึกเลขมิเตอร์ครั้งแรกจากฟอร์มด้านบน', $pageUrl); ?>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($tenant): ?>
    <script>
        function calculateUsage() {
            for (const kind of ['water', 'electric']) {
                const prev = parseFloat(document.getElementById('prev_' + kind).value) || 0;
                const input = document.getElementById('curr_' + kind).value;
                const curr = parseFloat(input) || 0;
                const wrapped = input !== '' && curr < prev;
                const used = input === '' ? 0 : (wrapped ? 10000 - prev + curr : curr - prev);
                document.getElementById('display_' + kind + '_used').textContent = used.toLocaleString('th-TH', { maximumFractionDigits: 2 });
                document.getElementById(kind + '_wrapped').hidden = !wrapped;
            }
        }
        calculateUsage();
    </script>
    <?php endif; ?>
</body>
</html>