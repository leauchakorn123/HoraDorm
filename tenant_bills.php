<?php
require 'config.php';
require 'ui.php';
require_once 'push.php';
require 'slip_check.php';
requireTenant();
updateLateFees($pdo);

// ดึงข้อมูลผู้เช่าที่ล็อกอินอยู่
$stmt = $pdo->prepare("SELECT UserID, Username FROM users WHERE UserID = ?");
$stmt->execute([$_SESSION['user_id']]);
$tenant = $stmt->fetch();
if (!$tenant) redirect('logout.php');

// ---------------------------------------------------------
// ผู้เช่าส่งสลิปการโอนเงิน
// ---------------------------------------------------------
const MAX_SLIP_BYTES = 5 * 1024 * 1024;

function submitSlip($pdo, $userId, &$paymentId) {
    $file = $_FILES['slip'] ?? null;
    if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) return 'กรุณาเลือกรูปสลิปก่อนส่ง';
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['size'] > MAX_SLIP_BYTES) return 'รูปมีขนาดใหญ่เกิน 5 MB';
    if ($file['error'] !== UPLOAD_ERR_OK) return 'อัปโหลดรูปไม่สำเร็จ กรุณาลองใหม่';

    // ตรวจจากเนื้อไฟล์จริง ไม่เชื่อนามสกุลไฟล์
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset($extensions[$mime]) || !@getimagesize($file['tmp_name'])) return 'รองรับเฉพาะรูป JPG, PNG หรือ WEBP';

    $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    $path = __DIR__ . '/uploads/slips/' . $fileName;
    $moved = false;

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT BillID, TotalAmount, Status FROM bills WHERE BillID = ? AND UserID = ? FOR UPDATE");
        $stmt->execute([(int)($_POST['bill_id'] ?? 0), $userId]);
        $bill = $stmt->fetch();
        if (!$bill || $bill['Status'] !== 'Unpaid') {
            $pdo->rollBack();
            return 'บิลนี้ส่งสลิปหรือชำระไปแล้ว';
        }

        $moved = move_uploaded_file($file['tmp_name'], $path);
        if (!$moved) throw new RuntimeException('move_uploaded_file failed');

        $pdo->prepare("INSERT INTO payments (BillID, UserID, AmountPaid, SlipFile) VALUES (?, ?, ?, ?)")
            ->execute([$bill['BillID'], $userId, $bill['TotalAmount'], $fileName]);
        $paymentId = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE bills SET Status = 'Pending' WHERE BillID = ?")->execute([$bill['BillID']]);
        $pdo->commit();
        return '';
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($moved) unlink($path);
        error_log('Slip upload: ' . $e->getMessage());
        return 'ส่งสลิปไม่สำเร็จ กรุณาลองใหม่';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $recheck = isset($_POST['recheck_slip']);
    $paymentId = $recheck ? (int)$_POST['recheck_slip'] : 0;
    $slipError = $recheck ? '' : submitSlip($pdo, $tenant['UserID'], $paymentId);
    if ($slipError) {
        $_SESSION['flash_error'] = $slipError;
    } elseif (autoCheckSlip($pdo, $paymentId, $tenant['UserID'])) {
        $_SESSION['flash_success'] = 'ตรวจสลิปผ่านแล้ว บิลนี้ชำระเรียบร้อย';
        $_SESSION['flash_confetti'] = true;
        notifySlip($pdo, $paymentId, true);
    } elseif ($recheck) {
        $_SESSION['flash_error'] = 'ยังยืนยันอัตโนมัติไม่ได้ ถ้าจะตรวจอีกครั้ง กรุณารออย่างน้อย 1 นาที';
    } else {
        $_SESSION['flash_success'] = 'ส่งสลิปแล้ว รอหอพักตรวจสอบ';
        notifySlip($pdo, $paymentId, false);
    }
    redirect('tenant_bills.php');
}

$flashSuccess = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';
$celebrate = isset($_SESSION['flash_confetti']); // ระบบเพิ่งตรวจสลิปผ่าน
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['flash_confetti']);

// บิลที่แอดมินออกให้ผู้เช่าคนนี้
$stmt = $pdo->prepare("SELECT * FROM bills WHERE UserID = ? ORDER BY BillMonth DESC, BillID DESC");
$stmt->execute([$tenant['UserID']]);
$bills = $stmt->fetchAll();

// สลิปล่าสุดของแต่ละบิล
$stmt = $pdo->prepare("SELECT * FROM payments WHERE UserID = ? ORDER BY PaymentID");
$stmt->execute([$tenant['UserID']]);
$slipByBill = array_column($stmt->fetchAll(), null, 'BillID');

// บัญชีธนาคารของเจ้าของหอพัก สำหรับโอนค่าเช่า
$stmt = $pdo->prepare("SELECT a.BankName, a.BankAccountName, a.BankAccount FROM users u JOIN admin a ON a.AdminID = u.AdminID WHERE u.UserID = ? AND a.BankAccount IS NOT NULL");
$stmt->execute([$tenant['UserID']]);
$bank = $stmt->fetch();

// ประวัติมิเตอร์ของผู้เช่าคนนี้
$stmt = $pdo->prepare("SELECT * FROM meter_readings WHERE UserID = ? ORDER BY ReadingDate DESC, ReadingID DESC");
$stmt->execute([$tenant['UserID']]);
$meterHistory = $stmt->fetchAll();

// บิลค้างชำระ (เรียงเดือนล่าสุดก่อนอยู่แล้ว)
$unpaidBills = array_values(array_filter($bills, fn($b) => $b['Status'] === 'Unpaid'));
$dueBill = $unpaidBills[0] ?? null;
$pendingBill = array_values(array_filter($bills, fn($b) => $b['Status'] === 'Pending'))[0] ?? null;
$openBillId = $flashSuccess ? 0 : ($dueBill ?? $pendingBill)['BillID'] ?? 0; // เปิดเฉพาะบิลที่ยังไม่จบ บิลที่ชำระแล้วพับไว้
$latestMeter = $meterHistory[0] ?? null;

?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>บิลและมิเตอร์ของฉัน | HoraDorm</title>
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
            <h1>บิลและมิเตอร์ของฉัน</h1>
            <p>ห้อง <strong><?= htmlspecialchars($tenant['Username']) ?></strong></p>
        </div>

        <?php if ($flashSuccess): ?><p class="alert alert-success" role="status"<?= $celebrate ? ' data-confetti' : '' ?>><?= htmlspecialchars($flashSuccess) ?></p><?php endif; ?>
        <?php if ($flashError): ?><p class="alert alert-error" role="alert"><?= htmlspecialchars($flashError) ?></p><?php endif; ?>

        <!-- ยอดที่ต้องชำระ -->
        <section class="due">
            <?php if ($dueBill): ?>
                <p class="due-label">ยอดที่ต้องชำระ เดือน<?= thaiMonth($dueBill['BillMonth']) ?></p>
                <p class="due-amount"><?= baht($dueBill['TotalAmount']) ?><small>บาท</small></p>
                <?php if ($dueBill['DueDate']): ?><p class="due-note"><?= dueText($dueBill) ?></p><?php endif; ?>
                <?php if (count($unpaidBills) > 1): ?>
                    <p class="due-note">ค้างชำระทั้งหมด <?= count($unpaidBills) ?> ใบ รวม <?= baht(array_sum(array_column($unpaidBills, 'TotalAmount'))) ?> บาท ดูรายละเอียดด้านล่าง</p>
                <?php endif; ?>
            <?php elseif ($pendingBill): ?>
                <p class="due-label">รอหอพักตรวจสอบสลิป เดือน<?= thaiMonth($pendingBill['BillMonth']) ?></p>
                <p class="due-amount"><?= baht($pendingBill['TotalAmount']) ?><small>บาท</small></p>
                <p class="due-note">ส่งสลิปแล้ว ไม่ต้องโอนซ้ำ</p>
            <?php elseif ($bills): ?>
                <p class="due-label">ยอดที่ต้องชำระ</p>
                <p class="due-amount">0.00<small>บาท</small></p>
                <p class="due-note">ชำระครบทุกบิลแล้ว ขอบคุณครับ</p>
            <?php else: ?>
                <p class="due-label">ยอดที่ต้องชำระ</p>
                <p class="due-amount is-text">ยังไม่มีบิล</p>
            <?php endif; ?>

            <?php if ($bank): ?>
                <div class="due-meter">
                    <span>โอนเข้าบัญชี</span>
                    <span>ธนาคาร <strong><?= htmlspecialchars($bank['BankName']) ?></strong></span>
                    <span>เลขที่บัญชี <strong><?= htmlspecialchars(bankAccountText($bank['BankAccount'])) ?></strong></span>
                    <?php if ($bank['BankAccountName']): ?><span>ชื่อบัญชี <strong><?= htmlspecialchars($bank['BankAccountName']) ?></strong></span><?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($latestMeter): ?>
                <div class="due-meter">
                    <span>จดมิเตอร์ล่าสุด <?= thaiDate($latestMeter['ReadingDate']) ?></span>
                    <span>💧 น้ำ <strong><?= units($latestMeter['WaterUsed']) ?></strong> หน่วย</span>
                    <span>⚡ ไฟ <strong><?= units($latestMeter['ElectricUsed']) ?></strong> หน่วย</span>
                </div>
            <?php endif; ?>
        </section>

        <!-- บิล -->
        <section class="section">
            <div class="section-head">
                <h2>บิลค่าใช้จ่าย</h2>
                <?php if ($bills): ?><span><?= count($bills) ?> ใบ</span><?php endif; ?>
            </div>

            <?php if (empty($bills)): ?>
                <div class="empty"><strong>ยังไม่มีบิล</strong>เมื่อหอพักออกบิลแล้ว จะแสดงที่นี่</div>
            <?php endif; ?>

            <?php foreach ($bills as $b): ?>
            <details class="bill" <?= $b['BillID'] === $openBillId ? 'open' : '' ?>>
                <summary>
                    <span class="bill-month"><?= thaiMonth($b['BillMonth']) ?></span>
                    <?= billBadge($b['Status']) ?>
                    <span class="bill-total"><?= baht($b['TotalAmount']) ?> ฿</span>
                    <span class="chevron" aria-hidden="true"></span>
                </summary>
                <dl class="bill-detail">
                    <?php foreach (billLines($b) as [$label, $note, $amount]): ?>
                    <div class="line"><dt><?= htmlspecialchars($label) ?><?php if ($note): ?><small><?= $note ?></small><?php endif; ?></dt><dd><?= baht($amount) ?></dd></div>
                    <?php endforeach; ?>
                    <div class="line total"><dt>ยอดรวม</dt><dd><?= baht($b['TotalAmount']) ?> บาท</dd></div>
                </dl>
                <div class="bill-foot">
                    <p><?php if ($b['DueDate']): ?><span class="<?= isOverdue($b) ? 'overdue' : '' ?>"><?= dueText($b) ?></span><?php endif; ?>
                    <?php if ($b['Status'] === 'Unpaid' && lateFeeText($b)): ?><small><?= lateFeeText($b) ?></small><?php endif; ?></p>
                    <a href="bill_pdf.php?id=<?= (int)$b['BillID'] ?>" class="btn-secondary">บิล PDF</a>
                </div>

                <?php $slip = $slipByBill[$b['BillID']] ?? null; ?>
                <?php if ($b['Status'] === 'Unpaid'): ?>
                <form class="slip" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="bill_id" value="<?= (int)$b['BillID'] ?>">
                    <?php if ($slip && $slip['Status'] === 'Rejected'): ?>
                        <p class="slip-rejected">สลิปที่ส่งก่อนหน้าไม่ผ่านการตรวจสอบ กรุณาส่งใหม่ <a href="slip_image.php?id=<?= (int)$slip['PaymentID'] ?>" target="_blank">ดูสลิปเดิม</a></p>
                    <?php endif; ?>
                    <label class="slip-picker">
                        <input type="file" name="slip" accept="image/jpeg,image/png,image/webp" required>
                        <img class="slip-preview" alt="ตัวอย่างสลิปที่เลือก" hidden>
                        <span class="slip-text"><strong>เลือกรูปสลิปโอนเงิน</strong><small>JPG, PNG หรือ WEBP ไม่เกิน 5 MB</small></span>
                    </label>
                    <button type="button" class="btn-secondary slip-zoom" hidden>ดูรูปเต็มก่อนส่ง</button>
                    <?php if (slipCheckEnabled()): ?><p class="form-note">ระบบจะส่งรูปสลิปให้ EasySlip ตรวจกับธนาคาร ถ้าผ่าน บิลจะเป็นชำระแล้วทันที</p><?php endif; ?>
                    <button type="submit" class="slip-submit">ส่งสลิป</button>
                </form>
                <?php elseif ($slip): ?>
                <div class="slip slip-sent">
                    <a href="slip_image.php?id=<?= (int)$slip['PaymentID'] ?>" target="_blank"><img src="slip_image.php?id=<?= (int)$slip['PaymentID'] ?>" alt="สลิปที่ส่ง" loading="lazy"></a>
                    <p><strong><?= $b['Status'] === 'Pending' ? 'รอหอพักตรวจสอบสลิป' : (slipAutoApproved($slip) ? 'ระบบตรวจสลิปผ่านแล้ว' : 'หอพักยืนยันการชำระแล้ว') ?></strong><small>ส่งเมื่อ <?= thaiDate($slip['PaymentDate']) ?> <?= date('H:i', strtotime($slip['PaymentDate'])) ?> น.</small>
                    <?php if ($b['Status'] === 'Pending' && $slip['CheckNote']): ?><small><?= $slip['CheckRetry'] ? 'ยังตรวจอัตโนมัติไม่ได้ ถ้าเพิ่งโอน รอประมาณ 5 นาทีแล้วลองใหม่' : htmlspecialchars($slip['CheckNote']) ?></small><?php endif; ?></p>
                </div>
                <?php if ($b['Status'] === 'Pending' && canRecheckSlip($slip)): ?>
                <form method="POST" class="slip-recheck"><button type="submit" name="recheck_slip" value="<?= (int)$slip['PaymentID'] ?>" class="btn-secondary">ตรวจสลิปอีกครั้ง</button></form>
                <?php endif; ?>
                <?php endif; ?>
            </details>
            <?php endforeach; ?>
        </section>

        <!-- มิเตอร์ -->
        <section class="section">
            <div class="section-head">
                <h2>ประวัติการจดมิเตอร์</h2>
                <?php if ($meterHistory): ?><span><?= count($meterHistory) ?> ครั้ง</span><?php endif; ?>
            </div>

            <?php meterTable($meterHistory, 'เมื่อหอพักจดมิเตอร์แล้ว จะแสดงที่นี่'); ?>
        </section>
    </main>

    <script>
        document.querySelectorAll('form.slip').forEach(form => {
            const input = form.querySelector('input[type=file]');
            const preview = form.querySelector('.slip-preview');
            const title = form.querySelector('.slip-text strong');
            const hint = form.querySelector('.slip-text small');

            input.addEventListener('change', () => {
                const file = input.files[0];
                const tooBig = file && file.size > 5 * 1024 * 1024;
                input.setCustomValidity(tooBig ? 'รูปมีขนาดใหญ่เกิน 5 MB' : '');
                if (preview.src) URL.revokeObjectURL(preview.src);
                preview.hidden = !file;
                form.querySelector('.slip-zoom').hidden = !file;
                if (file) preview.src = URL.createObjectURL(file);
                title.textContent = file ? file.name : 'เลือกรูปสลิปโอนเงิน';
                hint.textContent = tooBig ? 'รูปใหญ่เกิน 5 MB กรุณาเลือกรูปใหม่' : (file ? 'แตะเพื่อเปลี่ยนรูป' : 'JPG, PNG หรือ WEBP ไม่เกิน 5 MB');
            });
            form.addEventListener('submit', () => {
                const button = form.querySelector('.slip-submit');
                button.disabled = true;
                button.textContent = <?= slipCheckEnabled() ? "'กำลังตรวจสลิป...'" : "'กำลังส่ง...'" ?>;
            });
        });
    </script>
</body>
</html>
