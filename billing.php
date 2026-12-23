<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
require 'slip_check.php';
requireAdmin();

$branchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0;
$userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

$branch = requireBranch($pdo, $branchId);
updateLateFees($pdo);

$success = $_SESSION['flash_success'] ?? ''; // ข้อความหลังบันทึกบิล
$error = '';
$celebrate = isset($_SESSION['flash_confetti']); // เพิ่งยืนยันว่าจ่ายแล้ว
unset($_SESSION['flash_success'], $_SESSION['flash_confetti']);

// ดึงผู้เช่าที่เลือก (ต้องเป็นผู้เช่าของ Admin คนนี้เท่านั้น)
$tenant = null;
if ($userId > 0) {
    $stmt = $pdo->prepare("SELECT UserID, Username, RoomNumber FROM users WHERE UserID = ? AND AdminID = ? AND BranchID = ?");
    $stmt->execute([$userId, $_SESSION['admin_id'], $branchId]);
    $tenant = $stmt->fetch() ?: null;
    if (!$tenant) $error = 'ไม่พบผู้เช่าที่เลือก กรุณาเลือกใหม่';
}

// Username คือหมายเลขห้องที่แสดงบนหน้าจอ ส่วน RoomNumber ใช้บันทึกลงบิล (วิธีเดียวกับหน้ามิเตอร์)
$roomLabel = $tenant['Username'] ?? '';
$roomNumber = $tenant ? ($tenant['RoomNumber'] ?: mb_substr($tenant['Username'], 0, 20)) : '';

// หน่วยน้ำ/ไฟที่ใช้ของผู้เช่าคนนี้ รวมทุกครั้งที่จดในแต่ละเดือน
$meterByMonth = [];
if ($tenant) {
    $stmt = $pdo->prepare("SELECT DATE_FORMAT(ReadingDate, '%Y-%m') AS ReadingMonth, SUM(WaterUsed) AS WaterUsed, SUM(ElectricUsed) AS ElectricUsed, COUNT(*) AS ReadingCount FROM meter_readings WHERE UserID = ? GROUP BY ReadingMonth");
    $stmt->execute([$tenant['UserID']]);
    foreach ($stmt->fetchAll() as $m) {
        $meterByMonth[$m['ReadingMonth']] = [
            'water_used' => (float)$m['WaterUsed'],
            'electric_used' => (float)$m['ElectricUsed'],
            'count' => (int)$m['ReadingCount'],
        ];
    }
}

// บิลที่กำลังแก้ไข แก้ได้เฉพาะบิลที่ยังไม่ส่งสลิป เพื่อไม่ให้ยอดต่างจากที่ผู้เช่าโอน
$editId = (int)($_GET['edit'] ?? 0);
$editBill = null;
$needConfirm = false;
if ($tenant && $editId) {
    $stmt = $pdo->prepare("SELECT * FROM bills WHERE BillID = ? AND UserID = ? AND Status = 'Unpaid'");
    $stmt->execute([$editId, $tenant['UserID']]);
    $editBill = $stmt->fetch() ?: null;
    if (!$editBill) $error = 'แก้ไขบิลนี้ไม่ได้ เพราะผู้เช่าส่งสลิปหรือชำระแล้ว ถ้ายอดผิดให้กด “สลิปไม่ถูกต้อง” ก่อน';
    // บิลที่ไม่มีประวัติมิเตอร์ของเดือนนั้น ใช้หน่วยเดิมในบิล
    else $meterByMonth += [$editBill['BillMonth'] => ['water_used' => (float)$editBill['WaterUnit'], 'electric_used' => (float)$editBill['ElectricUnit'], 'count' => 0]];
}

// รายการค่าใช้จ่ายอื่นจากฟอร์ม ข้ามแถวที่เว้นว่างทั้งแถว
function postedFees() {
    $amounts = (array)($_POST['other_amount'] ?? []);
    $fees = [];
    foreach ((array)($_POST['other_name'] ?? []) as $i => $name) {
        $amount = $amounts[$i] ?? '';
        if (!is_string($name) || !is_string($amount)) continue;
        $fee = ['name' => trim($name), 'amount' => trim($amount)];
        if ($fee['name'] !== '' || $fee['amount'] !== '') $fees[] = $fee;
    }
    return $fees;
}

// บันทึกบิลใหม่ หรือบิลที่แก้ไข คืนข้อความผิดพลาด
function saveBill($pdo, $branch, $tenant, $roomNumber, $meterByMonth, $editBill, &$needConfirm) {
    $month = $_POST['bill_month'] ?? '';
    $issueDate = $_POST['issue_date'] ?? '';
    $dueDate = $_POST['due_date'] ?? '';
    if (!is_string($month) || !preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $month)) return 'กรุณาเลือกเดือนของบิล';
    if (!isDate($issueDate) || !isDate($dueDate)) return 'กรุณาเลือกวันออกบิลและวันครบกำหนด';
    if ($dueDate < $issueDate) return 'วันครบกำหนดต้องไม่อยู่ก่อนวันออกบิล';

    $money = [];
    foreach (['room_rent', 'water_rate', 'electric_rate', 'common_fee', 'internet_fee', 'penalty', 'late_fee'] as $field) {
        $money[$field] = moneyInput($_POST[$field] ?? null);
        if ($money[$field] === null) return 'จำนวนเงินต้องเป็นตัวเลขตั้งแต่ 0 ขึ้นไป';
    }
    $items = [];
    foreach (postedFees() as $fee) {
        $amount = moneyInput($fee['amount']);
        if ($fee['name'] === '' || !$amount) return 'ค่าใช้จ่ายอื่นต้องมีทั้งชื่อรายการและจำนวนเงิน';
        $items[] = ['name' => mb_substr($fee['name'], 0, 60, 'UTF-8'), 'amount' => $amount];
    }
    if (count($items) > 10) return 'ค่าใช้จ่ายอื่นใส่ได้ไม่เกิน 10 รายการ';

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM bills WHERE UserID = ? AND BillMonth = ? AND BillID <> ?");
    $stmt->execute([$tenant['UserID'], $month, $editBill['BillID'] ?? 0]);
    if ($stmt->fetchColumn() > 0 && empty($_POST['allow_duplicate']) && $month !== ($editBill['BillMonth'] ?? '')) {
        $needConfirm = true;
        return 'ห้องนี้มีบิลเดือน' . thaiMonth($month) . 'แล้ว ถ้าต้องการออกเพิ่มอีกใบ ให้ติ๊กยืนยันท้ายฟอร์ม';
    }

    // ใช้หน่วยจากฐานข้อมูลโดยตรง ไม่รับค่าจากฟอร์ม
    $waterUnit = $meterByMonth[$month]['water_used'] ?? 0;
    $electricUnit = $meterByMonth[$month]['electric_used'] ?? 0;
    $otherFee = array_sum(array_column($items, 'amount'));
    $total = $money['room_rent'] + round($waterUnit * $money['water_rate'], 2) + round($electricUnit * $money['electric_rate'], 2)
        + $money['common_fee'] + $money['internet_fee'] + $otherFee + $money['penalty'];
    $values = [
        'BillMonth' => $month, 'IssueDate' => $issueDate, 'DueDate' => $dueDate, 'RoomRent' => $money['room_rent'],
        'WaterUnit' => $waterUnit, 'WaterRate' => $money['water_rate'], 'ElectricUnit' => $electricUnit, 'ElectricRate' => $money['electric_rate'],
        'CommonFee' => $money['common_fee'], 'InternetFee' => $money['internet_fee'],
        'OtherFee' => $otherFee, 'OtherFeeItems' => $items ? json_encode($items, JSON_UNESCAPED_UNICODE) : null, 'Penalty' => $money['penalty'],
        'LateFeeRate' => $money['late_fee'], 'LateFeeDaily' => ($_POST['late_type'] ?? '') === 'daily' ? 1 : 0, 'LateFee' => 0, 'TotalAmount' => $total,
        'Reminded' => 0, // วันครบกำหนดอาจเปลี่ยน เตือนใหม่ได้
    ];

    try {
        if ($editBill) {
            // ล็อกบิลไว้ กันผู้เช่าส่งสลิปพอดีกับตอนแก้ยอด
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT Status FROM bills WHERE BillID = ? FOR UPDATE");
            $stmt->execute([$editBill['BillID']]);
            if ($stmt->fetchColumn() !== 'Unpaid') {
                $pdo->rollBack();
                return 'ผู้เช่าเพิ่งส่งสลิปของบิลนี้ จึงยังไม่ได้บันทึกการแก้ไข';
            }
            $pdo->prepare('UPDATE bills SET ' . implode(' = ?, ', array_keys($values)) . ' = ? WHERE BillID = ?')->execute([...array_values($values), $editBill['BillID']]);
            $pdo->commit();
        } else {
            $values += ['BranchID' => $branch['BranchID'], 'UserID' => $tenant['UserID'], 'RoomNumber' => $roomNumber, 'Status' => 'Unpaid'];
            $pdo->prepare('INSERT INTO bills (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Save bill: ' . $e->getMessage());
        return 'บันทึกบิลไม่สำเร็จ กรุณาลองใหม่';
    }
    $_SESSION['flash_success'] = ($editBill ? 'แก้ไขบิล' : 'สร้างบิล') . 'ห้อง ' . $tenant['Username'] . ' เดือน' . thaiMonth($month) . ' แล้ว ยอดรวม ' . baht($total) . ' บาท';
    notifyTenants($pdo, $tenant['UserID'], ($editBill ? 'แก้ไขบิลเดือน' : 'บิลเดือน') . thaiMonth($month) . ($editBill ? '' : ' มาแล้ว'),
        ($editBill ? 'ยอดใหม่ ' : 'ยอด ') . baht($total) . ' บาท' . ($dueDate ? ' ครบกำหนด ' . thaiDate($dueDate) : ''), 'tenant_bills.php', 'bill');
    return '';
}

// ลบบิลที่ออกผิด ลบได้เฉพาะบิลที่ยังไม่ชำระและไม่มีสลิปรอตรวจ คืนข้อความผิดพลาด
function deleteBill($pdo, $userId, $billId) {
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT BillMonth, TotalAmount, Status FROM bills WHERE BillID = ? AND UserID = ? FOR UPDATE");
        $stmt->execute([$billId, $userId]);
        $bill = $stmt->fetch();
        if (!$bill || $bill['Status'] !== 'Unpaid') {
            $pdo->rollBack();
            return $bill ? 'ลบบิลนี้ไม่ได้ เพราะผู้เช่าส่งสลิปหรือชำระแล้ว' : 'ไม่พบบิลนี้ อาจถูกลบไปแล้ว';
        }
        $stmt = $pdo->prepare("SELECT SlipFile FROM payments WHERE BillID = ?"); // สลิปเก่าที่ไม่ผ่าน
        $stmt->execute([$billId]);
        $slips = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $pdo->prepare("DELETE FROM bills WHERE BillID = ?")->execute([$billId]); // ฐานข้อมูลลบรายการสลิปตามให้
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Delete bill: ' . $e->getMessage());
        return 'ลบบิลไม่สำเร็จ กรุณาลองใหม่';
    }
    foreach ($slips as $slip) @unlink(__DIR__ . '/uploads/slips/' . basename($slip));
    $_SESSION['flash_success'] = 'ลบบิลเดือน' . thaiMonth($bill['BillMonth']) . ' ยอด ' . baht($bill['TotalAmount']) . ' บาท แล้ว';
    return '';
}

// ตรวจสลิปที่ผู้เช่าส่งมา: ยืนยันว่าจ่ายแล้ว หรือไม่ผ่าน
$reviewAction = $_POST['review_action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tenant && isset($_POST['delete_bill'])) {
    $error = deleteBill($pdo, $tenant['UserID'], (int)$_POST['delete_bill']);
    if (!$error) redirect("billing.php?branch_id=$branchId&user_id=" . $tenant['UserID']);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $tenant && isset($_POST['recheck_slip'])) {
    if (autoCheckSlip($pdo, (int)$_POST['recheck_slip'], $tenant['UserID'])) {
        $_SESSION['flash_success'] = 'ตรวจสลิปกับธนาคารผ่านแล้ว บิลนี้ชำระเรียบร้อย';
        $_SESSION['flash_confetti'] = true;
        notifyTenants($pdo, $tenant['UserID'], 'ชำระเงินเรียบร้อย', 'ระบบตรวจสลิปกับธนาคารผ่านแล้ว', 'tenant_bills.php', 'slip');
        redirect("billing.php?branch_id=$branchId&user_id=" . $tenant['UserID']);
    }
    $error = 'ยังยืนยันอัตโนมัติไม่ได้ ถ้าจะตรวจอีกครั้ง กรุณารออย่างน้อย 1 นาที';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $tenant && in_array($reviewAction, ['approve', 'reject'], true)) {
    $approved = $reviewAction === 'approve';
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE payments SET Status = ?, ReceivedByAdminID = ?, ReviewedAt = NOW() WHERE PaymentID = ? AND UserID = ? AND Status = 'Pending'");
        $stmt->execute([$approved ? 'Approved' : 'Rejected', $_SESSION['admin_id'], (int)($_POST['payment_id'] ?? 0), $tenant['UserID']]);
        if ($stmt->rowCount() === 1) {
            $stmt = $pdo->prepare("UPDATE bills b JOIN payments p ON p.BillID = b.BillID SET b.Status = ? WHERE p.PaymentID = ?");
            $stmt->execute([$approved ? 'Paid' : 'Unpaid', (int)$_POST['payment_id']]);
            $success = $approved ? 'ยืนยันการชำระเงินแล้ว' : 'แจ้งสลิปไม่ผ่านแล้ว ผู้เช่าสามารถส่งสลิปใหม่ได้';
        } else {
            $error = 'สลิปนี้ถูกตรวจไปแล้ว';
        }
        $pdo->commit();
        if (!$error) {
            notifyTenants($pdo, $tenant['UserID'], $approved ? 'หอพักยืนยันการชำระเงินแล้ว' : 'สลิปไม่ผ่านการตรวจ', $approved ? 'บิลนี้ชำระเรียบร้อย ขอบคุณที่ชำระตรงเวลา' : 'กรุณาตรวจสอบยอดเงินและบัญชีปลายทาง แล้วส่งสลิปใหม่', 'tenant_bills.php', 'slip');
            $_SESSION['flash_success'] = $success;
            if ($approved) $_SESSION['flash_confetti'] = true;
            redirect("billing.php?branch_id=$branchId&user_id=" . $tenant['UserID']);
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = errorText($e);
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $tenant && (!$editId || $editBill)) {
    $error = saveBill($pdo, $branch, $tenant, $roomNumber, $meterByMonth, $editBill, $needConfirm);
    if (!$error) redirect("billing.php?branch_id=$branchId&user_id=" . $tenant['UserID']);
}

// ดึงประวัติบิล หรือดึงรายชื่อให้เลือกถ้ายังไม่ได้เลือกผู้เช่า
$bills = [];
$meterHistory = [];
$tenants = [];
if ($tenant) {
    $stmt = $pdo->prepare("SELECT * FROM bills WHERE UserID = ? ORDER BY BillID DESC");
    $stmt->execute([$tenant['UserID']]);
    $bills = $stmt->fetchAll();

    // สลิปล่าสุดของแต่ละบิล
    $stmt = $pdo->prepare("SELECT * FROM payments WHERE UserID = ? ORDER BY PaymentID");
    $stmt->execute([$tenant['UserID']]);
    $slipByBill = array_column($stmt->fetchAll(), null, 'BillID');

    $stmt = $pdo->prepare("SELECT * FROM meter_readings WHERE UserID = ? ORDER BY ReadingDate DESC, ReadingID DESC");
    $stmt->execute([$tenant['UserID']]);
    $meterHistory = $stmt->fetchAll();

    // ค่าในฟอร์ม: ที่เพิ่งกรอก หรือบิลที่แก้ หรือค่าเช่าจากบิลล่าสุดกับอัตราของสาขา
    $last = $bills[0] ?? null;
    $form = $editBill ? [
        'bill_month' => $editBill['BillMonth'], 'issue_date' => $editBill['IssueDate'] ?? substr($editBill['CreatedAt'], 0, 10),
        'due_date' => $editBill['DueDate'] ?? '', 'water_rate' => $editBill['WaterRate'], 'electric_rate' => $editBill['ElectricRate'],
        'room_rent' => $editBill['RoomRent'], 'common_fee' => $editBill['CommonFee'], 'internet_fee' => $editBill['InternetFee'], 'penalty' => $editBill['Penalty'],
        'late_fee' => $editBill['LateFeeRate'], 'late_type' => $editBill['LateFeeDaily'] ? 'daily' : 'once',
    ] : [
        'bill_month' => date('Y-m'), 'issue_date' => date('Y-m-d'), 'due_date' => nextDueDate(date('Y-m-d'), $branch['DueDay']),
        'water_rate' => $branch['WaterRate'], 'electric_rate' => $branch['ElectricRate'],
        'room_rent' => $last['RoomRent'] ?? 3500, 'common_fee' => $last['CommonFee'] ?? 0, 'internet_fee' => $last['InternetFee'] ?? 0, 'penalty' => 0,
        'late_fee' => $branch['LateFeeRate'], 'late_type' => $branch['LateFeeDaily'] ? 'daily' : 'once',
    ];
    $fees = $editBill ? otherFees($editBill) : [];
    if (isset($_POST['bill_month'])) {
        foreach ($form as $key => $value) if (isset($_POST[$key]) && is_string($_POST[$key])) $form[$key] = $_POST[$key];
        $fees = postedFees();
    }
    $form = array_map(fn($value) => htmlspecialchars((string)$value), $form);
    $unpaidBills = array_filter($bills, fn($b) => $b['Status'] === 'Unpaid');
} else {
    $stmt = $pdo->prepare("SELECT UserID, Username, FirstName, LastName FROM users WHERE AdminID = ? AND BranchID = ? AND Role = 'Tenant' ORDER BY Username");
    $stmt->execute([$_SESSION['admin_id'], $branchId]);
    $tenants = $stmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สร้างบิล<?= $tenant ? 'ห้อง ' . htmlspecialchars($roomLabel) : '' ?> | HoraDorm</title>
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
        <?php if ($success): ?><div class="alert alert-success"<?= $celebrate ? ' data-confetti' : '' ?>><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php if (!$tenant): ?>
        <div class="card">
            <div class="page-header"><h2>เลือกห้องที่ต้องการสร้างบิล</h2></div>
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
        <?php $pendingBills = array_filter($bills, fn($b) => $b['Status'] === 'Pending' && isset($slipByBill[$b['BillID']])); ?>
        <?php if ($pendingBills): ?>
        <div class="card">
            <div class="page-header"><h2>สลิปรอตรวจสอบ (ห้อง <?= htmlspecialchars($roomLabel) ?>)</h2></div>
            <?php foreach ($pendingBills as $b): $slip = $slipByBill[$b['BillID']]; ?>
            <div class="slip-review">
                <a href="slip_image.php?id=<?= (int)$slip['PaymentID'] ?>" target="_blank" title="เปิดรูปเต็ม"><img src="slip_image.php?id=<?= (int)$slip['PaymentID'] ?>" alt="สลิปบิลเดือน <?= htmlspecialchars($b['BillMonth']) ?>"></a>
                <div class="slip-info">
                    บิลเดือน<?= thaiMonth($b['BillMonth']) ?>
                    <div class="amount"><?= number_format($b['TotalAmount'], 2) ?> ฿</div>
                    ส่งเมื่อ <?= thaiDate($slip['PaymentDate']) ?> <?= date('H:i', strtotime($slip['PaymentDate'])) ?> น.<br>
                    <?php if ($slip['CheckNote']): ?><p class="slip-rejected">ระบบยังไม่ยืนยันให้: <?= htmlspecialchars($slip['CheckNote']) ?></p><?php endif; ?>
                    ตรวจยอดเงินในสลิปให้ตรงกับยอดบิลก่อนยืนยัน
                    <form method="POST">
                        <input type="hidden" name="payment_id" value="<?= (int)$slip['PaymentID'] ?>">
                        <button type="submit" name="review_action" value="approve" class="btn-approve">ยืนยันว่าจ่ายแล้ว</button>
                        <button type="submit" name="review_action" value="reject" class="btn-reject" data-confirm="สลิปนี้ไม่ถูกต้องใช่ไหม?&#10;ระบบจะแจ้งผู้เช่าให้ส่งสลิปใหม่" data-ok="แจ้งผู้เช่า">สลิปไม่ถูกต้อง</button>
                        <?php if (canRecheckSlip($slip)): ?><button type="submit" name="recheck_slip" value="<?= (int)$slip['PaymentID'] ?>" class="btn-secondary">ให้ระบบตรวจอีกครั้ง</button><?php endif; ?>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="header-section">
                <h2><?= $editBill ? 'แก้ไขบิลเดือน' . thaiMonth($editBill['BillMonth']) : 'สร้างบิลค่าใช้จ่าย' ?> (ห้อง <?= htmlspecialchars($roomLabel) ?>)</h2>
                <?php if ($editBill): ?><a href="billing.php?branch_id=<?= $branchId ?>&user_id=<?= (int)$tenant['UserID'] ?>" class="btn-secondary">ยกเลิกการแก้ไข</a>
                <?php else: ?><a href="branch_settings.php?branch_id=<?= $branchId ?>" class="btn-secondary">ตั้งค่าบิลของสาขา</a><?php endif; ?>
            </div>

            <?php formFold($success && !$error, 'สร้างบิลใหม่'); ?>
            <form method="POST">
                <div class="form-group">
                    <label class="form-label" for="bill_month">ประจำเดือน (เลือกเพื่อดึงข้อมูลมิเตอร์อัตโนมัติ)</label>
                    <!-- เรียกใช้ fetchMeterData() เมื่อเปลี่ยนเดือน -->
                    <input type="month" name="bill_month" id="bill_month" class="form-input" value="<?= $form['bill_month'] ?>" required onchange="fetchMeterData()">
                    <p id="meter_note" class="form-note"></p>
                </div>
                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="issue_date">วันออกบิล</label>
                        <input type="date" name="issue_date" id="issue_date" class="form-input" value="<?= $form['issue_date'] ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="due_date">วันครบกำหนดชำระ</label>
                        <input type="date" name="due_date" id="due_date" class="form-input" value="<?= $form['due_date'] ?>" required>
                    </div>
                </div>

                <div class="form-grid utility">
                    <div>
                        <h4 class="water">💧 ค่าน้ำประปา</h4>
                        <div class="form-group">
                            <label class="form-label" for="water_unit">หน่วยน้ำที่ใช้ (จากมิเตอร์)</label>
                            <input type="number" step="0.01" name="water_unit" id="water_unit" class="form-input" value="0" readonly>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="water_rate">อัตราค่าน้ำ (บาท/หน่วย)</label>
                            <input type="number" step="0.01" name="water_rate" id="water_rate" class="form-input" min="0" value="<?= $form['water_rate'] ?>" required oninput="calculateTotal()">
                        </div>
                        <div class="calc-box">
                            <span id="water_formula"></span>
                            <div>= <span id="water_cost">0.00</span> บาท</div>
                        </div>
                    </div>
                    <div>
                        <h4 class="electric">⚡ ค่าไฟฟ้า</h4>
                        <div class="form-group">
                            <label class="form-label" for="electric_unit">หน่วยไฟที่ใช้ (จากมิเตอร์)</label>
                            <input type="number" step="0.01" name="electric_unit" id="electric_unit" class="form-input" value="0" readonly>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="electric_rate">อัตราค่าไฟ (บาท/หน่วย)</label>
                            <input type="number" step="0.01" name="electric_rate" id="electric_rate" class="form-input" min="0" value="<?= $form['electric_rate'] ?>" required oninput="calculateTotal()">
                        </div>
                        <div class="calc-box">
                            <span id="electric_formula"></span>
                            <div>= <span id="electric_cost">0.00</span> บาท</div>
                        </div>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="room_rent">ค่าเช่าห้อง (บาท)</label>
                        <input type="number" step="0.01" min="0" name="room_rent" id="room_rent" class="form-input" value="<?= $form['room_rent'] ?>" required oninput="calculateTotal()">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="common_fee">ค่าส่วนกลาง (บาท)</label>
                        <input type="number" step="0.01" min="0" name="common_fee" id="common_fee" class="form-input" value="<?= $form['common_fee'] ?>" oninput="calculateTotal()">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="internet_fee">ค่าอินเทอร์เน็ต (บาท)</label>
                        <input type="number" step="0.01" min="0" name="internet_fee" id="internet_fee" class="form-input" value="<?= $form['internet_fee'] ?>" oninput="calculateTotal()">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="penalty">ยอดค้างชำระ/ค่าปรับอื่น (บาท)</label>
                        <input type="number" step="0.01" min="0" name="penalty" id="penalty" class="form-input" value="<?= $form['penalty'] ?>" oninput="calculateTotal()">
                    </div>
                </div>

                <fieldset class="other-fees">
                    <legend class="form-label">ค่าใช้จ่ายอื่นๆ</legend>
                    <div id="other_fees">
                        <?php foreach ([...$fees, null] as $fee): ?>
                        <?php if ($fee === null): ?><template id="fee_row"><?php endif; ?>
                        <div class="other-fee">
                            <input type="text" name="other_name[]" class="form-input" maxlength="60" placeholder="ชื่อรายการ เช่น ค่าที่จอดรถ" aria-label="ชื่อค่าใช้จ่าย" value="<?= htmlspecialchars($fee['name'] ?? '') ?>">
                            <input type="number" step="0.01" min="0" name="other_amount[]" class="form-input" placeholder="บาท" aria-label="จำนวนเงิน" value="<?= htmlspecialchars((string)($fee['amount'] ?? '')) ?>" oninput="calculateTotal()">
                            <button type="button" class="btn-action btn-delete" onclick="this.parentElement.remove(); calculateTotal();">ลบ</button>
                        </div>
                        <?php if ($fee === null): ?></template><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="btn-secondary" onclick="addFee()">+ เพิ่มรายการ</button>
                </fieldset>

                <div class="form-grid">
                    <div class="form-group">
                        <label class="form-label" for="late_fee">ค่าปรับถ้าชำระเกินกำหนด (บาท)</label>
                        <input type="number" step="0.01" min="0" name="late_fee" id="late_fee" class="form-input" value="<?= $form['late_fee'] ?>">
                        <p class="form-note">ระบบบวกให้เองเมื่อเลยกำหนด ใส่ 0 ถ้าไม่คิดหรือยกเว้นให้</p>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="late_type">วิธีคิดค่าปรับ</label>
                        <select name="late_type" id="late_type" class="form-input">
                            <option value="once">ครั้งเดียวต่อบิล</option>
                            <option value="daily" <?= $form['late_type'] === 'daily' ? 'selected' : '' ?>>คิดทุกวันที่เกินกำหนด</option>
                        </select>
                    </div>
                </div>

                <div class="summary-box">
                    <h3>ยอดรวมที่ต้องชำระ</h3>
                    <div class="total-price"><span id="display_total">0.00</span> ฿</div>
                </div>

                <?php if ($needConfirm): ?><label class="check-line"><input type="checkbox" name="allow_duplicate" value="1" required> ยืนยันออกบิลเดือนนี้เพิ่มอีกใบ</label><?php endif; ?>
                <button type="submit" class="btn-submit" data-confirm="<?= $editBill ? 'บันทึกการแก้ไขบิลใช่ไหม?' : 'สร้างบิลนี้ใช่ไหม?' ?>&#10;ผู้เช่าจะเห็นบิลทันที" data-ok="<?= $editBill ? 'บันทึก' : 'สร้างบิล' ?>"><?= $editBill ? 'บันทึกการแก้ไขบิล' : 'สร้างบิลและบันทึกข้อมูล' ?></button>
            </form>
            </details>
        </div>

        <div class="card">
            <div class="page-header">
                <h2>ประวัติการจดมิเตอร์ (ห้อง <?= htmlspecialchars($roomLabel) ?>)</h2>
            </div>

            <?php meterTable($meterHistory, 'กด “บันทึกมิเตอร์น้ำ/ไฟ” ในหน้าจัดการห้องเพื่อเริ่มจด', "meter_reading.php?branch_id=$branchId&user_id=" . $tenant['UserID']); ?>
        </div>

        <div class="card">
            <div class="page-header">
                <h2>ประวัติการออกบิล (ห้อง <?= htmlspecialchars($roomLabel) ?>)</h2>
                <?php if ($unpaidBills): ?><p>ค้างชำระ <?= count($unpaidBills) ?> บิล รวม <strong><?= baht(array_sum(array_column($unpaidBills, 'TotalAmount'))) ?> บาท</strong></p><?php endif; ?>
            </div>
            
            <?php if (empty($bills)): ?>
                <div class="empty">ยังไม่มีประวัติการออกบิลสำหรับห้องนี้</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>ประจำเดือน</th>
                                <th>ยอดรวม</th>
                                <th>สถานะ</th>
                                <th>สลิป</th>
                                <th>วันออกบิล</th>
                                <th>จัดการ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($bills as $b): ?>
                            <tr>
                                <td><?= thaiMonth($b['BillMonth']) ?></td>
                                <td><span class="money"><?= baht($b['TotalAmount']) ?> ฿</span></td>
                                <td><?= billBadge($b['Status']) ?><?php if (isOverdue($b)): ?><small class="overdue">เกินกำหนด</small><?php endif; ?></td>
                                <td><?php if (isset($slipByBill[$b['BillID']])): ?><a href="slip_image.php?id=<?= (int)$slipByBill[$b['BillID']]['PaymentID'] ?>" target="_blank">ดูสลิป</a><?php if (slipAutoApproved($slipByBill[$b['BillID']])): ?><small>ระบบตรวจผ่าน</small><?php endif; ?><?php else: ?>-<?php endif; ?></td>
                                <td class="nowrap"><?= thaiDate($b['IssueDate'] ?? $b['CreatedAt']) ?><?php if ($b['DueDate']): ?><small class="due-date">ครบกำหนด <?= thaiDate($b['DueDate']) ?></small><?php endif; ?></td>
                                <td class="nowrap">
                                    <a href="bill_pdf.php?id=<?= (int)$b['BillID'] ?>" class="btn-action btn-manage">PDF</a>
                                    <?php if ($b['Status'] === 'Unpaid'): ?><a href="billing.php?branch_id=<?= $branchId ?>&user_id=<?= (int)$tenant['UserID'] ?>&edit=<?= (int)$b['BillID'] ?>" class="btn-action btn-edit">แก้ไข</a>
                                    <button type="submit" form="delete_bill" name="delete_bill" value="<?= (int)$b['BillID'] ?>" class="btn-action btn-delete" data-confirm="ลบบิลเดือน<?= thaiMonth($b['BillMonth']) ?> ใช่ไหม?&#10;ยอด <?= baht($b['TotalAmount']) ?> บาท ลบแล้วกู้คืนไม่ได้">ลบ</button><?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <form method="POST" id="delete_bill"></form>
                <p class="form-note">แก้ไขหรือลบได้เฉพาะบิลที่ยังค้างชำระ ถ้าผู้เช่าส่งสลิปแล้ว ให้กด “สลิปไม่ถูกต้อง” ก่อน</p>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($tenant): ?>
    <script>
        // ดึงข้อมูลมิเตอร์จาก Database (แปลงเป็น JSON ให้ Javascript ใช้งาน)
        const meterData = <?= json_encode((object)$meterByMonth) ?>;

        // 1. ฟังก์ชันดึงข้อมูลมิเตอร์เมื่อเปลี่ยนเดือน
        function fetchMeterData() {
            const selectedMonth = document.getElementById('bill_month').value; // เช่น "2026-12"
            const waterInput = document.getElementById('water_unit');
            const electricInput = document.getElementById('electric_unit');

            const note = document.getElementById('meter_note');
            const record = meterData[selectedMonth];

            if (record) {
                waterInput.value = record.water_used;
                electricInput.value = record.electric_used;
                note.textContent = record.count ? `ดึงจากการจดมิเตอร์ ${record.count} ครั้งในเดือนนี้` : 'ไม่มีประวัติมิเตอร์ของเดือนนี้ ใช้หน่วยเดิมในบิล';
                note.style.color = 'var(--ok-ink)';
            } else {
                waterInput.value = 0;
                electricInput.value = 0;
                note.textContent = 'ยังไม่ได้จดมิเตอร์ของเดือนนี้ ค่าน้ำและค่าไฟจะเป็น 0';
                note.style.color = 'var(--red)';
            }
            
            // อัปเดตยอดเงิน
            calculateTotal();
        }

        // 2. ฟังก์ชันคำนวณยอดรวม (Real-time)
        function calculateTotal() {
            const waterUnit = parseFloat(document.getElementById('water_unit').value) || 0;
            const electricUnit = parseFloat(document.getElementById('electric_unit').value) || 0;
            const waterRate = parseFloat(document.getElementById('water_rate').value) || 0;
            const electricRate = parseFloat(document.getElementById('electric_rate').value) || 0;
            const roomRent = parseFloat(document.getElementById('room_rent').value) || 0;
            const commonFee = parseFloat(document.getElementById('common_fee').value) || 0;
            const internetFee = parseFloat(document.getElementById('internet_fee').value) || 0;
            const penalty = parseFloat(document.getElementById('penalty').value) || 0;

            const otherFee = [...document.querySelectorAll('#other_fees input[type=number]')].reduce((sum, input) => sum + (parseFloat(input.value) || 0), 0);

            const waterCost = waterUnit * waterRate;
            const electricCost = electricUnit * electricRate;
            const total = roomRent + waterCost + electricCost + commonFee + internetFee + otherFee + penalty;

            const baht = n => n.toLocaleString('th-TH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            document.getElementById('water_formula').textContent = `${waterUnit.toLocaleString('th-TH')} หน่วย × ${waterRate.toLocaleString('th-TH')} บาท`;
            document.getElementById('water_cost').textContent = baht(waterCost);
            document.getElementById('electric_formula').textContent = `${electricUnit.toLocaleString('th-TH')} หน่วย × ${electricRate.toLocaleString('th-TH')} บาท`;
            document.getElementById('electric_cost').textContent = baht(electricCost);
            document.getElementById('display_total').textContent = baht(total);
        }

        function addFee() {
            const list = document.getElementById('other_fees');
            list.append(document.getElementById('fee_row').content.cloneNode(true));
            list.lastElementChild.querySelector('input').focus();
        }

        // เรียกใช้ฟังก์ชันครั้งแรกเมื่อโหลดหน้าเว็บ
        document.addEventListener('DOMContentLoaded', fetchMeterData);
    </script>
    <?php endif; ?>
</body>
</html>